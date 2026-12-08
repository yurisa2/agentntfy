<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

/**
 * File-backed token bucket per key (the key is hashed, so raw IPs never hit
 * disk). Each bucket holds up to $burst tokens and regains one every
 * $refillSeconds. Fails open (allows) if storage is unusable, logging why.
 */
class RateLimiter
{
    private string $dir;
    private int $burst;
    private float $refillSeconds;
    /** @var callable */
    private $clock;

    public function __construct(string $dir, int $burst, float $refillSeconds, ?callable $clock = null)
    {
        $this->dir = rtrim($dir, '/');
        $this->burst = max(1, $burst);
        $this->refillSeconds = max(0.001, $refillSeconds);
        $this->clock = $clock ?? static function (): float {
            return microtime(true);
        };
    }

    /**
     * Takes one token for $key. Returns ['retry' => seconds to wait (0 = allowed),
     * 'limit' => bucket size, 'remaining' => whole tokens left, 'reset' => seconds
     * until the bucket is full again].
     */
    public function consume(string $key): array
    {
        $open = ['retry' => 0, 'limit' => $this->burst, 'remaining' => $this->burst, 'reset' => 0];
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            error_log('AgentNtfy: rate limit storage unavailable at ' . $this->dir);
            return $open;
        }
        $file = $this->dir . '/' . hash('sha256', $key) . '.json';
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            error_log('AgentNtfy: cannot open rate limit bucket ' . $file);
            return $open;
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return $open;
            }
            $now = (float) ($this->clock)();
            $state = json_decode((string) stream_get_contents($fh), true);
            $tokens = (float) $this->burst;
            if (is_array($state) && isset($state['tokens'], $state['updated'])) {
                $elapsed = max(0.0, $now - (float) $state['updated']);
                $tokens = min((float) $this->burst, (float) $state['tokens'] + $elapsed / $this->refillSeconds);
            }
            $retry = 0;
            if ($tokens >= 1.0) {
                $tokens -= 1.0;
            } else {
                $retry = max(1, (int) ceil((1.0 - $tokens) * $this->refillSeconds));
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode(['tokens' => $tokens, 'updated' => $now]));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
        if (random_int(1, 100) === 1) {
            $this->collectGarbage();
        }
        return [
            'retry'     => $retry,
            'limit'     => $this->burst,
            'remaining' => max(0, (int) floor($tokens)),
            'reset'     => (int) ceil(($this->burst - $tokens) * $this->refillSeconds),
        ];
    }

    /**
     * Seconds until $key has a whole token again, without taking one (0 = a token is
     * available). For limits that only count failures but refuse before checking.
     */
    public function peek(string $key): int
    {
        $file = $this->dir . '/' . hash('sha256', $key) . '.json';
        $state = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($state) || !isset($state['tokens'], $state['updated'])) {
            return 0;
        }
        $elapsed = max(0.0, (float) ($this->clock)() - (float) $state['updated']);
        $tokens = min((float) $this->burst, (float) $state['tokens'] + $elapsed / $this->refillSeconds);
        return $tokens >= 1.0 ? 0 : max(1, (int) ceil((1.0 - $tokens) * $this->refillSeconds));
    }

    /** Removes buckets idle for over a day (a full bucket refills long before that). */
    private function collectGarbage(): void
    {
        $cutoff = time() - 86400;
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }
}
