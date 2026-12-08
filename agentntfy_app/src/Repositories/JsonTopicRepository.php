<?php
declare(strict_types=1);

namespace AgentNtfy\Repositories;

use AgentNtfy\Models\Message;
use RuntimeException;

/**
 * One JSON file per topic (storage/topics/{topic}.json), PHP 8.0.10 compatible.
 *
 * The file is a topic document: {topic, updated_at, messages[]} plus the optional
 * coordination keys state, state_version, state_updated_at and presence[]. Old
 * files without those keys read fine.
 *
 * - Every write goes through mutate(): flock(LOCK_EX) on storage/locks/{topic}.lock,
 *   read the whole document, change it, replace the file atomically (temp file +
 *   fflush + fclose + rename; fsync() does not exist in 8.0). So a publish never
 *   drops state or presence, and claims/sequence updates/idempotency are race-free.
 * - Creating a topic additionally holds storage/locks/.create.lock so MAX_TOPICS
 *   cannot be overshot and rejected topics leave no files behind.
 * - Reads take no lock: rename() means readers see a whole old or whole new file.
 * - Lock files can be deleted safely: after locking, lock() checks the file it
 *   holds is still the one on disk (device + inode) and retries otherwise. Deleting
 *   or purging a topic removes its lock file, and occasional GC removes orphans.
 * - There is no global index; topics are discovered with glob().
 * - With MESSAGE_TTL > 0, messages older than the TTL are never returned, are
 *   pruned on the next write, and fully expired topics are hidden from the list
 *   and purged when a new topic needs their MAX_TOPICS slot.
 */
class JsonTopicRepository implements TopicRepositoryInterface
{
    private const JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    private const CREATE_LOCK = '.create.lock';
    private const LOCK_RETRIES = 50;
    private const ORPHAN_LOCK_AGE = 3600; // seconds before a topic-less lock file is collected
    private const DURATION_SECONDS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];

    private string $topicsDir;
    private string $locksDir;
    private string $corruptDir;
    private int $maxTopics;
    private int $maxMessagesPerTopic;
    private int $messageTtl;
    /** @var callable */
    private $clock;

    public function __construct(
        string $storagePath,
        int $maxTopics = 100,
        int $maxMessagesPerTopic = 500,
        int $messageTtl = 0,
        ?callable $clock = null
    ) {
        $storagePath = rtrim($storagePath, '/');
        $this->topicsDir = $storagePath . '/topics';
        $this->locksDir = $storagePath . '/locks';
        $this->corruptDir = $storagePath . '/corrupt';
        $this->maxTopics = $maxTopics;
        $this->maxMessagesPerTopic = $maxMessagesPerTopic;
        $this->messageTtl = max(0, $messageTtl);
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    /** Unix time before which messages are expired, or null when MESSAGE_TTL is off. */
    private function expiryCutoff(): ?int
    {
        return $this->messageTtl > 0 ? $this->now() - $this->messageTtl : null;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function dropExpired(array $messages): array
    {
        $cutoff = $this->expiryCutoff();
        if ($cutoff === null) {
            return $messages;
        }
        return array_values(array_filter($messages, static function (array $msg) use ($cutoff): bool {
            return (int) ($msg['time'] ?? 0) >= $cutoff;
        }));
    }

    /** True when every message in the topic file is expired (its last write is older than the TTL). */
    private function isFullyExpired(string $file): bool
    {
        $cutoff = $this->expiryCutoff();
        if ($cutoff === null) {
            return false;
        }
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        return $mtime !== false && $mtime < $cutoff;
    }

    /** Deletes fully expired topic files, each under its own topic lock. Caller holds the create lock. */
    private function purgeExpiredTopics(): void
    {
        foreach (glob($this->topicsDir . '/*.json') ?: [] as $file) {
            if (!$this->isFullyExpired($file)) {
                continue;
            }
            $topic = basename($file, '.json');
            $topicLock = $this->lock($topic . '.lock');
            try {
                if (is_file($file) && $this->isFullyExpired($file) && @unlink($file)) {
                    $this->removeLockFile($topic);
                }
            } finally {
                $this->unlock($topicLock);
            }
        }
    }

    public function isWritable(): bool
    {
        foreach ([$this->topicsDir, $this->locksDir, $this->corruptDir] as $dir) {
            if (!is_dir($dir) || !is_writable($dir)) {
                return false;
            }
        }
        return true;
    }

    public function exists(string $topic): bool
    {
        return is_file($this->topicFile($topic));
    }

    /**
     * Locked read-modify-write of one topic document. $fn receives the document
     * (messages already stripped of expired ones) and returns [result, newDocument];
     * a null newDocument means "nothing to write". With $create = false a missing
     * topic throws TopicNotFoundException; with true it is created under the create
     * lock and MAX_TOPICS (TopicLimitException).
     *
     * @return mixed the result $fn returned
     */
    private function mutate(string $topic, bool $create, callable $fn)
    {
        $topicFile = $this->topicFile($topic);
        for ($attempt = 0; ; $attempt++) {
            $needsCreate = !is_file($topicFile);
            if ($needsCreate && !$create) {
                throw new TopicNotFoundException('Topic not found: ' . $topic);
            }
            $createLock = $needsCreate ? $this->lock(self::CREATE_LOCK) : null;
            try {
                if ($needsCreate && !is_file($topicFile)) {
                    if ($this->countTopics() >= $this->maxTopics && $this->messageTtl > 0) {
                        $this->purgeExpiredTopics();
                    }
                    if (!is_file($topicFile) && $this->countTopics() >= $this->maxTopics) {
                        throw new TopicLimitException('Maximum topic limit reached');
                    }
                }

                $topicLock = $this->lock($topic . '.lock');
                try {
                    if (!is_file($topicFile) && $createLock === null) {
                        // Deleted between our check and the lock: start over so creation
                        // goes through the create lock (or report it missing).
                        if (!$create) {
                            throw new TopicNotFoundException('Topic not found: ' . $topic);
                        }
                        if ($attempt < 3) {
                            continue;
                        }
                    }
                    $doc = $this->readDocument($topic, true) ?? self::emptyDocument();
                    $doc['messages'] = $this->dropExpired($doc['messages']);
                    [$result, $newDoc] = $fn($doc);
                    if (is_array($newDoc)) {
                        $newDoc['topic'] = $topic;
                        $newDoc['updated_at'] = time();
                        $newDoc['messages'] = array_values($newDoc['messages']);
                        $this->writeAtomically($topic, $newDoc);
                    }
                } finally {
                    $this->unlock($topicLock);
                }
            } finally {
                if ($createLock !== null) {
                    $this->unlock($createLock);
                }
            }
            $this->maybeCollectOrphanedLocks();
            return $result;
        }
    }

    /**
     * Publish pipeline (under the topic lock): an idempotency key already stored
     * returns that message unchanged; a known sequence_id replaces its message
     * (same id and claim, moved to the end); otherwise append and trim.
     */
    public function append(string $topic, Message $message): array
    {
        $record = $message->toArray();
        $max = $this->maxMessagesPerTopic;
        return $this->mutate($topic, true, static function (array $doc) use ($record, $max): array {
            $messages = $doc['messages'];
            $key = $record['idempotency_key'] ?? null;
            if ($key !== null) {
                foreach ($messages as $existing) {
                    if (($existing['idempotency_key'] ?? null) === $key) {
                        return [$existing, null];
                    }
                }
            }
            $sequence = $record['sequence_id'] ?? null;
            if ($sequence !== null) {
                foreach ($messages as $idx => $existing) {
                    if (($existing['sequence_id'] ?? null) !== $sequence) {
                        continue;
                    }
                    $updated = $record;
                    $updated['id'] = $existing['id'];
                    foreach (['idempotency_key', 'claimed_by', 'claim_expires_at'] as $keep) {
                        if (!isset($updated[$keep]) && isset($existing[$keep])) {
                            $updated[$keep] = $existing[$keep];
                        }
                    }
                    unset($messages[$idx]);
                    $messages[] = $updated;
                    $doc['messages'] = array_values($messages);
                    return [$updated, $doc];
                }
            }
            $messages[] = $record;
            if (count($messages) > $max) {
                $messages = array_slice($messages, -$max);
            }
            $doc['messages'] = $messages;
            return [$record, $doc];
        });
    }

    public function getMessages(string $topic, string $since = 'all', array $filters = [], ?int $limit = null): array
    {
        return $this->getMessagesForTopics([$topic], $since, $filters, $limit);
    }

    /**
     * One topic keeps storage order; several are merged by (time, id). Then: id
     * cursor (unknown id = everything) or 1-11 digit timestamp or duration
     * (30s/10m/2h/1d) -> filters -> 'latest' -> limit (last N).
     */
    public function getMessagesForTopics(array $topics, string $since = 'all', array $filters = [], ?int $limit = null): array
    {
        return $this->getMessagePage($topics, $since, $filters, $limit, null, false)['messages'];
    }

    /**
     * A page of a poll. Both id cursors (`since`, `before`) are located in the full
     * merged list first, so neither hides the other; then time `since`, filters,
     * 'latest', `limit` (newest N; next_before = oldest returned when it cut older
     * matches) and finally the order.
     */
    public function getMessagePage(array $topics, string $since, array $filters, ?int $limit, ?string $before, bool $newestFirst): array
    {
        // Merge by time; equal times keep each topic's storage (publish) order, and
        // ties across topics follow the order the topics were listed in.
        $keyed = [];
        foreach (array_values($topics) as $topicIdx => $topic) {
            foreach ($this->readRetained($topic) as $pos => $msg) {
                $keyed[] = [(int) ($msg['time'] ?? 0), $topicIdx, $pos, $msg];
            }
        }
        if (count($topics) > 1) {
            usort($keyed, static function (array $a, array $b): int {
                return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]];
            });
        }
        $messages = array_column($keyed, 3);

        // Window [from, to) in the full list, from the id cursors.
        $from = 0;
        $to = count($messages);
        if ($before !== null) {
            $at = self::indexOfId($messages, $before);
            // Not retained = evicted, and eviction drops the oldest: nothing older is left.
            $to = $at ?? 0;
        }
        $since = trim($since);
        $minTime = null;
        if ($since !== '' && $since !== 'all' && $since !== 'latest') {
            if (preg_match('/^\d{1,11}$/', $since) === 1) {
                $minTime = (int) $since;
            } else {
                $at = self::indexOfId($messages, $since);
                if ($at !== null) {
                    $from = $at + 1;
                } elseif (preg_match('/^([0-9]{1,9})([smhd])$/', $since, $m) === 1) {
                    $minTime = $this->now() - (int) $m[1] * self::DURATION_SECONDS[$m[2]];
                }
                // Unknown (e.g. evicted) id: keep the whole retained window so agents never stall.
            }
        }
        $messages = $to > $from ? array_slice($messages, $from, $to - $from) : [];
        if ($minTime !== null) {
            $messages = self::filterFromTime($messages, $minTime);
        }

        $messages = $this->applyFilters($messages, $filters);

        if ($since === 'latest') {
            $messages = $messages === [] ? [] : [end($messages)];
        }
        $nextBefore = null;
        if ($limit !== null && $limit > 0 && count($messages) > $limit) {
            $messages = array_slice($messages, -$limit);
            $nextBefore = (string) ($messages[0]['id'] ?? '');
        }
        $messages = array_values($messages);
        if ($newestFirst) {
            $messages = array_reverse($messages);
        }
        return ['messages' => $messages, 'next_before' => $nextBefore];
    }

    /** @param array<int, array<string, mixed>> $messages */
    private static function indexOfId(array $messages, string $id): ?int
    {
        foreach ($messages as $idx => $msg) {
            if ((string) ($msg['id'] ?? '') === $id) {
                return $idx;
            }
        }
        return null;
    }

    public function claim(string $topic, string $id, string $agent, int $ttl): array
    {
        $now = $this->now();
        return $this->mutate($topic, false, static function (array $doc) use ($id, $agent, $ttl, $now): array {
            foreach ($doc['messages'] as $idx => $msg) {
                if ((string) ($msg['id'] ?? '') !== $id) {
                    continue;
                }
                $holder = $msg['claimed_by'] ?? null;
                $expires = (int) ($msg['claim_expires_at'] ?? 0);
                if (is_string($holder) && $holder !== $agent && $expires >= $now) {
                    return [['status' => 'conflict', 'claimed_by' => $holder, 'claim_expires_at' => $expires], null];
                }
                $msg['claimed_by'] = $agent;
                $msg['claim_expires_at'] = $now + $ttl;
                $doc['messages'][$idx] = $msg;
                return [['status' => 'ok', 'message' => $msg], $doc];
            }
            return [['status' => 'message_not_found'], null];
        });
    }

    public function getState(string $topic): array
    {
        $doc = $this->readDocumentForRead($topic);
        return self::stateView($doc);
    }

    public function putState(string $topic, array $state, ?string $expectedVersion): array
    {
        $now = $this->now();
        return $this->mutate($topic, true, static function (array $doc) use ($state, $expectedVersion, $now): array {
            $version = (int) ($doc['state_version'] ?? 0);
            if ($expectedVersion !== null && $expectedVersion !== (string) $version) {
                return [['status' => 'mismatch'] + self::stateView($doc), null];
            }
            $doc['state'] = $state;
            $doc['state_version'] = $version + 1;
            $doc['state_updated_at'] = $now;
            return [['status' => 'ok'] + self::stateView($doc), $doc];
        });
    }

    public function getPresence(string $topic, int $ttl): array
    {
        $doc = $this->readDocumentForRead($topic);
        return self::activePresence($doc, $this->now() - $ttl);
    }

    public function putPresence(string $topic, string $agent, string $status, ?string $task, int $ttl, int $maxAgents): array
    {
        $now = $this->now();
        return $this->mutate($topic, true, static function (array $doc) use ($agent, $status, $task, $ttl, $maxAgents, $now): array {
            $active = self::activePresence($doc, $now - $ttl);
            $isNew = true;
            foreach ($active as $idx => $entry) {
                if ($entry['agent'] === $agent) {
                    unset($active[$idx]);
                    $isNew = false;
                }
            }
            if ($isNew && count($active) >= $maxAgents) {
                return [['status' => 'full'], null];
            }
            $entry = ['agent' => $agent, 'status' => $status, 'last_seen' => $now];
            if ($task !== null && $task !== '') {
                $entry['task'] = $task;
            }
            $active[] = $entry;
            $doc['presence'] = array_values($active);
            return [['status' => 'ok', 'agents' => $doc['presence']], $doc];
        });
    }

    /** @return array{version: int, updated_at: ?int, state: array} */
    private static function stateView(array $doc): array
    {
        return [
            'version'    => (int) ($doc['state_version'] ?? 0),
            'updated_at' => isset($doc['state_updated_at']) ? (int) $doc['state_updated_at'] : null,
            'state'      => is_array($doc['state'] ?? null) ? $doc['state'] : [],
        ];
    }

    /** @return array<int, array<string, mixed>> presence entries seen at or after $cutoff */
    private static function activePresence(array $doc, int $cutoff): array
    {
        $out = [];
        foreach (is_array($doc['presence'] ?? null) ? $doc['presence'] : [] as $entry) {
            if (is_array($entry) && isset($entry['agent']) && is_string($entry['agent'])
                && (int) ($entry['last_seen'] ?? 0) >= $cutoff) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private static function filterFromTime(array $messages, int $minTime): array
    {
        return array_values(array_filter($messages, static function (array $msg) use ($minTime): bool {
            return (int) ($msg['time'] ?? 0) >= $minTime;
        }));
    }

    public function listTopics(): array
    {
        $topics = [];
        foreach (glob($this->topicsDir . '/*.json') ?: [] as $file) {
            clearstatcache(true, $file);
            $mtime = @filemtime($file);
            if ($mtime === false || $this->isFullyExpired($file)) {
                continue; // deleted between glob() and stat, or every message expired
            }
            $topics[] = ['topic' => basename($file, '.json'), 'updated_at' => (int) $mtime];
        }
        usort($topics, static function (array $a, array $b): int {
            return [$b['updated_at'], $a['topic']] <=> [$a['updated_at'], $b['topic']];
        });
        return $topics;
    }

    public function deleteTopic(string $topic): bool
    {
        if (!is_file($this->topicFile($topic))) {
            return false;
        }
        $topicLock = $this->lock($topic . '.lock');
        try {
            $deleted = @unlink($this->topicFile($topic));
            if ($deleted) {
                $this->removeLockFile($topic);
            }
        } finally {
            $this->unlock($topicLock);
        }
        $this->maybeCollectOrphanedLocks();
        return $deleted;
    }

    /** Removes a topic's lock file. The caller holds that lock and has removed the topic file. */
    private function removeLockFile(string $topic): void
    {
        @unlink($this->locksDir . '/' . $topic . '.lock');
    }

    /** Test seam: true on about 1% of writes and deletes. */
    protected function shouldCollectLocks(): bool
    {
        return random_int(1, 100) === 1;
    }

    /** Test seam: runs between opening a lock file and locking it. */
    protected function afterLockOpen(string $path): void
    {
    }

    private function maybeCollectOrphanedLocks(): void
    {
        if ($this->shouldCollectLocks()) {
            $this->collectOrphanedLocks();
        }
    }

    /**
     * Deletes lock files whose topic file is gone and that are older than
     * ORPHAN_LOCK_AGE. The glob skips dotfiles (.create.lock, .tokens.lock). Busy
     * locks are skipped; r+ never recreates a file and gives NFS a writable handle.
     */
    private function collectOrphanedLocks(): void
    {
        $cutoff = time() - self::ORPHAN_LOCK_AGE;
        foreach (glob($this->locksDir . '/*.lock') ?: [] as $path) {
            $topic = basename($path, '.lock');
            $mtime = @filemtime($path);
            if ($mtime === false || $mtime >= $cutoff || is_file($this->topicFile($topic))) {
                continue;
            }
            $fp = @fopen($path, 'r+');
            if ($fp === false) {
                continue;
            }
            if (!flock($fp, LOCK_EX | LOCK_NB)) {
                fclose($fp);
                continue;
            }
            if ($this->isCurrentLockFile($fp, $path) && !is_file($this->topicFile($topic))) {
                @unlink($path);
            }
            $this->unlock($fp);
        }
    }

    /** @param resource $fp True when $fp is still the file at $path (same device and inode). */
    private function isCurrentLockFile($fp, string $path): bool
    {
        clearstatcache(true, $path);
        $onDisk = @stat($path);
        $held = fstat($fp);
        return $onDisk !== false && $held !== false
            && $onDisk['ino'] === $held['ino'] && $onDisk['dev'] === $held['dev'];
    }

    private function topicFile(string $topic): string
    {
        return $this->topicsDir . '/' . $topic . '.json';
    }

    private function countTopics(): int
    {
        return count(glob($this->topicsDir . '/*.json') ?: []);
    }

    /** @return resource */
    private function lock(string $lockName)
    {
        $path = $this->locksDir . '/' . $lockName;
        for ($attempt = 0; $attempt < self::LOCK_RETRIES; $attempt++) {
            // On network or shared-folder storage, creating a file that another process
            // is unlinking at that instant can fail with ENOENT: treat it like a lost race.
            $fp = @fopen($path, 'c');
            if ($fp === false) {
                usleep(1000 * ($attempt + 1));
                continue;
            }
            $this->afterLockOpen($path);
            if (!flock($fp, LOCK_EX)) {
                fclose($fp);
                throw new RuntimeException('Unable to acquire lock ' . $lockName);
            }
            // Another holder may have deleted this lock file while we waited: retry on the new one.
            if ($this->isCurrentLockFile($fp, $path)) {
                return $fp;
            }
            $this->unlock($fp);
        }
        throw new RuntimeException('Unable to open or keep lock file ' . $lockName);
    }

    /** @param resource $fp */
    private function unlock($fp): void
    {
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /** @return array{messages: array} */
    private static function emptyDocument(): array
    {
        return ['messages' => []];
    }

    /** Messages of one topic with expired ones dropped ([] when the topic does not exist). */
    private function readRetained(string $topic): array
    {
        if (!is_file($this->topicFile($topic))) {
            return [];
        }
        return $this->dropExpired($this->readDocumentForRead($topic)['messages']);
    }

    /** Lock-free read; an unparseable file is re-checked (and quarantined) under the topic lock. */
    private function readDocumentForRead(string $topic): array
    {
        $doc = $this->readDocument($topic, false);
        if ($doc === null) {
            // Possibly corrupt: re-check under the topic lock before quarantining,
            // so a file a writer just replaced is never moved aside.
            $topicLock = $this->lock($topic . '.lock');
            try {
                $doc = $this->readDocument($topic, true) ?? self::emptyDocument();
            } finally {
                $this->unlock($topicLock);
            }
        }
        return $doc;
    }

    /**
     * Returns the topic document (messages always a list; empty document for a
     * missing file), or null when the file is unparseable and $locked is false.
     * When $locked is true (caller holds the topic lock) an unparseable file is
     * quarantined and an empty document is returned.
     */
    private function readDocument(string $topic, bool $locked): ?array
    {
        $file = $this->topicFile($topic);
        if (!is_file($file)) {
            return self::emptyDocument();
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            if (!is_file($file)) {
                return self::emptyDocument();
            }
            throw new RuntimeException('Unable to read topic file for ' . $topic);
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['messages']) && is_array($decoded['messages'])) {
            $decoded['messages'] = array_values($decoded['messages']);
            return $decoded;
        }
        if (!$locked) {
            return null;
        }
        $this->quarantine($topic, $file);
        return self::emptyDocument();
    }

    private function quarantine(string $topic, string $file): void
    {
        $dest = $this->corruptDir . '/' . $topic . '.' . time() . '.' . bin2hex(random_bytes(3)) . '.json';
        if (!@rename($file, $dest)) {
            throw new RuntimeException('Unable to quarantine corrupt topic file for ' . $topic);
        }
        error_log('[AgentNtfy] Quarantined corrupt topic file "' . $topic . '" to ' . $dest);
    }

    private function writeAtomically(string $topic, array $payload): void
    {
        $encoded = json_encode($payload, self::JSON_FLAGS);
        $tmpFile = $this->topicsDir . '/.' . $topic . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

        $fp = fopen($tmpFile, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Unable to create temp file for topic ' . $topic);
        }
        $written = fwrite($fp, $encoded);
        $flushed = fflush($fp);
        fclose($fp);

        if ($written !== strlen($encoded) || !$flushed) {
            @unlink($tmpFile);
            throw new RuntimeException('Incomplete write for topic ' . $topic);
        }
        if (!rename($tmpFile, $this->topicFile($topic))) {
            @unlink($tmpFile);
            throw new RuntimeException('Atomic rename failed for topic ' . $topic);
        }
    }

    /**
     * Filters: tags (all must match, case-insensitive), priorities (any), and exact
     * title, sender and reply_to.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function applyFilters(array $messages, array $filters): array
    {
        $reqTags = $filters['tags'] ?? [];
        $reqPriorities = $filters['priorities'] ?? [];
        $exact = [];
        foreach (['title', 'sender', 'reply_to'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== null) {
                $exact[$field] = (string) $filters[$field];
            }
        }

        if ($reqTags === [] && $reqPriorities === [] && $exact === []) {
            return $messages;
        }

        return array_values(array_filter($messages, static function (array $msg) use ($reqTags, $reqPriorities, $exact): bool {
            foreach ($exact as $field => $value) {
                if ((string) ($msg[$field] ?? '') !== $value) {
                    return false;
                }
            }
            if ($reqPriorities !== [] && !in_array((int) ($msg['priority'] ?? 3), $reqPriorities, true)) {
                return false;
            }
            if ($reqTags !== []) {
                $msgTags = array_map(static function ($t): string {
                    return strtolower((string) $t);
                }, is_array($msg['tags'] ?? null) ? $msg['tags'] : []);
                foreach ($reqTags as $needed) {
                    if (!in_array(strtolower((string) $needed), $msgTags, true)) {
                        return false;
                    }
                }
            }
            return true;
        }));
    }
}
