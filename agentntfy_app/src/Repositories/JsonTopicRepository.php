<?php
declare(strict_types=1);

namespace AgentNtfy\Repositories;

use AgentNtfy\Models\Message;
use RuntimeException;

/**
 * One JSON file per topic (storage/topics/{topic}.json), PHP 8.0.10 compatible.
 *
 * - Writes hold flock(LOCK_EX) on storage/locks/{topic}.lock and replace the file
 *   atomically (temp file + fflush + fclose + rename; fsync() does not exist in 8.0).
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

    /** Unix time before which messages are expired, or null when MESSAGE_TTL is off. */
    private function expiryCutoff(): ?int
    {
        return $this->messageTtl > 0 ? (int) ($this->clock)() - $this->messageTtl : null;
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

    public function append(string $topic, Message $message): array
    {
        $topicFile = $this->topicFile($topic);
        $createLock = null;

        try {
            if (!is_file($topicFile)) {
                $createLock = $this->lock(self::CREATE_LOCK);
                if (!is_file($topicFile) && $this->countTopics() >= $this->maxTopics && $this->messageTtl > 0) {
                    $this->purgeExpiredTopics();
                }
                if (!is_file($topicFile) && $this->countTopics() >= $this->maxTopics) {
                    throw new TopicLimitException('Maximum topic limit reached');
                }
            }

            $topicLock = $this->lock($topic . '.lock');
            try {
                $messages = $this->dropExpired($this->readMessages($topic, true) ?? []);
                $record = $message->toArray();
                $messages[] = $record;
                if (count($messages) > $this->maxMessagesPerTopic) {
                    $messages = array_slice($messages, -$this->maxMessagesPerTopic);
                }
                $this->writeAtomically($topic, [
                    'topic'      => $topic,
                    'updated_at' => time(),
                    'messages'   => array_values($messages),
                ]);
            } finally {
                $this->unlock($topicLock);
            }
        } finally {
            if ($createLock !== null) {
                $this->unlock($createLock);
            }
        }
        $this->maybeCollectOrphanedLocks();
        return $record;
    }

    public function getMessages(string $topic, string $since = 'all', array $filters = []): array
    {
        if (!is_file($this->topicFile($topic))) {
            return [];
        }

        $messages = $this->readMessages($topic, false);
        if ($messages === null) {
            // Possibly corrupt: re-check under the topic lock before quarantining,
            // so a file a writer just replaced is never moved aside.
            $topicLock = $this->lock($topic . '.lock');
            try {
                $messages = $this->readMessages($topic, true) ?? [];
            } finally {
                $this->unlock($topicLock);
            }
        }

        $messages = $this->dropExpired($messages);

        $since = trim($since);
        if ($since !== '' && $since !== 'all' && $since !== 'latest') {
            if (preg_match('/^\d{1,11}$/', $since) === 1) {
                $minTime = (int) $since;
                $messages = array_values(array_filter($messages, static function (array $msg) use ($minTime): bool {
                    return (int) ($msg['time'] ?? 0) >= $minTime;
                }));
            } else {
                foreach ($messages as $idx => $msg) {
                    if ((string) ($msg['id'] ?? '') === $since) {
                        $messages = array_slice($messages, $idx + 1);
                        break;
                    }
                }
                // Unknown (e.g. evicted) id: keep the whole retained window so agents never stall.
            }
        }

        $messages = $this->applyFilters($messages, $filters);

        if ($since === 'latest') {
            return $messages === [] ? [] : [end($messages)];
        }
        return array_values($messages);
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
     * ORPHAN_LOCK_AGE. The glob skips the dotfile .create.lock. Busy locks are
     * skipped; r+ never recreates a file and gives NFS a writable handle for LOCK_EX.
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

    /**
     * Returns the topic's messages, [] for a missing/empty file, or null when the
     * file is unparseable and $locked is false. When $locked is true (caller holds
     * the topic lock) an unparseable file is quarantined and [] is returned.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function readMessages(string $topic, bool $locked): ?array
    {
        $file = $this->topicFile($topic);
        if (!is_file($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            if (!is_file($file)) {
                return [];
            }
            throw new RuntimeException('Unable to read topic file for ' . $topic);
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['messages']) && is_array($decoded['messages'])) {
            return array_values($decoded['messages']);
        }
        if (!$locked) {
            return null;
        }
        $this->quarantine($topic, $file);
        return [];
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
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function applyFilters(array $messages, array $filters): array
    {
        $reqTags = $filters['tags'] ?? [];
        $reqPriorities = $filters['priorities'] ?? [];
        $reqTitle = $filters['title'] ?? null;

        if ($reqTags === [] && $reqPriorities === [] && $reqTitle === null) {
            return $messages;
        }

        return array_values(array_filter($messages, static function (array $msg) use ($reqTags, $reqPriorities, $reqTitle): bool {
            if ($reqTitle !== null && (string) ($msg['title'] ?? '') !== $reqTitle) {
                return false;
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
