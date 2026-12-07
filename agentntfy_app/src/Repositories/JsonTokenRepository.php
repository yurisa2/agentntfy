<?php
declare(strict_types=1);

namespace AgentNtfy\Repositories;

use AgentNtfy\Models\Message;
use RuntimeException;

/**
 * Topic-scoped tokens in storage/tokens.json: {"tokens":[{id, hash, topic, created_at}]}.
 *
 * - Only hash('sha256', token) is stored; the plaintext is returned once by issue().
 * - Writes hold flock(LOCK_EX) on storage/locks/.tokens.lock (a dotfile, so the
 *   orphaned-lock GC never touches it) and replace the file atomically.
 * - Reads take no lock (rename() makes them atomic). An unreadable or corrupt file
 *   throws: failing open would expose every claimed topic.
 */
class JsonTokenRepository
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES;

    private string $file;
    private string $lockFile;
    private int $maxTokens;
    /** @var array<int, array<string, mixed>>|null per-request cache of the token list */
    private ?array $cache = null;

    public function __construct(string $storagePath, int $maxTokens = 1000)
    {
        $storagePath = rtrim($storagePath, '/');
        $this->file = $storagePath . '/tokens.json';
        $this->lockFile = $storagePath . '/locks/.tokens.lock';
        $this->maxTokens = max(1, $maxTokens);
    }

    /** Topic the token is bound to, or null when no stored token matches. */
    public function topicForToken(string $token): ?string
    {
        $hash = hash('sha256', $token);
        foreach ($this->all() as $record) {
            if (hash_equals((string) $record['hash'], $hash)) {
                return (string) $record['topic'];
            }
        }
        return null;
    }

    public function isClaimed(string $topic): bool
    {
        foreach ($this->all() as $record) {
            if ($record['topic'] === $topic) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null the record (without hash) for $id */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $record) {
            if ($record['id'] === $id) {
                return ['id' => $record['id'], 'topic' => $record['topic'], 'created_at' => $record['created_at']];
            }
        }
        return null;
    }

    /**
     * Issues a token for $topic. With $onlyIfUnclaimed the topic must have no token
     * and $topicExists() must return false, both checked under the token lock.
     *
     * @return array{status: string, id?: string, token?: string, topic?: string, created_at?: int}
     *         status 'ok' | 'taken' | 'full'
     */
    public function issue(string $topic, bool $onlyIfUnclaimed, ?callable $topicExists = null): array
    {
        return $this->withLock(function (array $tokens) use ($topic, $onlyIfUnclaimed, $topicExists): array {
            if ($onlyIfUnclaimed) {
                foreach ($tokens as $record) {
                    if ($record['topic'] === $topic) {
                        return [['status' => 'taken'], null];
                    }
                }
                if ($topicExists !== null && $topicExists($topic)) {
                    return [['status' => 'taken'], null];
                }
            }
            if (count($tokens) >= $this->maxTokens) {
                return [['status' => 'full'], null];
            }
            $token = 'tk_' . bin2hex(random_bytes(24));
            $record = [
                'id'         => 'tok_' . Message::generateId(12),
                'hash'       => hash('sha256', $token),
                'topic'      => $topic,
                'created_at' => time(),
            ];
            $tokens[] = $record;
            return [[
                'status'     => 'ok',
                'id'         => $record['id'],
                'token'      => $token,
                'topic'      => $topic,
                'created_at' => $record['created_at'],
            ], $tokens];
        });
    }

    /** Removes token $id; returns false when it does not exist. */
    public function revoke(string $id): bool
    {
        return $this->withLock(static function (array $tokens) use ($id): array {
            foreach ($tokens as $idx => $record) {
                if ($record['id'] === $id) {
                    unset($tokens[$idx]);
                    return [true, array_values($tokens)];
                }
            }
            return [false, null];
        });
    }

    /** @return array<int, array<string, mixed>> */
    private function all(): array
    {
        if ($this->cache === null) {
            $this->cache = $this->read();
        }
        return $this->cache;
    }

    /** @return array<int, array<string, mixed>> */
    private function read(): array
    {
        clearstatcache(true, $this->file);
        if (!is_file($this->file)) {
            return [];
        }
        $raw = @file_get_contents($this->file);
        if ($raw === false) {
            if (!is_file($this->file)) {
                return [];
            }
            throw new RuntimeException('Unable to read token store');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['tokens']) || !is_array($decoded['tokens'])) {
            throw new RuntimeException('Token store is corrupt: ' . $this->file);
        }
        $out = [];
        foreach ($decoded['tokens'] as $record) {
            if (is_array($record) && isset($record['id'], $record['hash'], $record['topic'], $record['created_at'])) {
                $out[] = $record;
            }
        }
        return $out;
    }

    /**
     * Locked read-modify-write. $fn gets the token list and returns [result, newList|null].
     *
     * @return mixed
     */
    private function withLock(callable $fn)
    {
        $fp = @fopen($this->lockFile, 'c');
        if ($fp === false) {
            throw new RuntimeException('Unable to open token lock');
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                throw new RuntimeException('Unable to lock token store');
            }
            [$result, $tokens] = $fn($this->read());
            if (is_array($tokens)) {
                $this->write($tokens);
                $this->cache = $tokens;
            }
            flock($fp, LOCK_UN);
            return $result;
        } finally {
            fclose($fp);
        }
    }

    /** @param array<int, array<string, mixed>> $tokens */
    private function write(array $tokens): void
    {
        $encoded = json_encode(['tokens' => array_values($tokens)], self::JSON_FLAGS);
        $tmp = $this->file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Unable to write token store');
        }
        $written = fwrite($fp, $encoded);
        $flushed = fflush($fp);
        fclose($fp);
        if ($written !== strlen($encoded) || !$flushed || !rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write token store');
        }
    }
}
