<?php
declare(strict_types=1);

namespace AgentNtfy\Deploy;

/**
 * HMAC-SHA256 deploy signatures over "<timestamp>.<raw body>", valid for 300 seconds
 * either side of the server clock. Every signature that passes is remembered for
 * 10 minutes (longer than the window) and never passes again, whatever the deploy
 * did next, so each attempt must be signed afresh.
 */
class Signature
{
    public const WINDOW_SECONDS = 300;
    public const SEEN_SECONDS = 600;

    private string $secret;
    private string $seenFile;
    /** @var callable */
    private $clock;

    public function __construct(string $secret, string $seenFile, ?callable $clock = null)
    {
        $this->secret = $secret;
        $this->seenFile = $seenFile;
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }

    /** The X-Deploy-Signature value for a body signed at $timestamp. */
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** True only for a fresh, correct, never-seen signature (which is then recorded). */
    public function verify(?string $timestampHeader, ?string $signatureHeader, string $body): bool
    {
        $timestampHeader = trim((string) $timestampHeader);
        $signatureHeader = strtolower(trim((string) $signatureHeader));
        if (preg_match('/^[0-9]{1,12}$/', $timestampHeader) !== 1) {
            return false;
        }
        if (preg_match('/^sha256=[0-9a-f]{64}$/', $signatureHeader) !== 1) {
            return false;
        }
        $timestamp = (int) $timestampHeader;
        $now = (int) ($this->clock)();
        if (abs($now - $timestamp) > self::WINDOW_SECONDS) {
            return false;
        }
        if (!hash_equals(self::sign($this->secret, $timestamp, $body), $signatureHeader)) {
            return false;
        }
        return $this->remember($signatureHeader, $now);
    }

    /** Records the signature; false when it was already recorded (a replay) or storage fails. */
    private function remember(string $signature, int $now): bool
    {
        $dir = dirname($this->seenFile);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            error_log('AgentNtfy: deploy state directory unavailable at ' . $dir);
            return false;
        }
        $fh = @fopen($this->seenFile, 'c+');
        if ($fh === false) {
            error_log('AgentNtfy: cannot open ' . $this->seenFile);
            return false;
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return false;
            }
            $seen = json_decode((string) stream_get_contents($fh), true);
            $seen = is_array($seen) ? $seen : [];
            $key = hash('sha256', $signature);
            $kept = [];
            foreach ($seen as $k => $at) {
                if (is_string($k) && is_int($at) && $at > $now - self::SEEN_SECONDS) {
                    $kept[$k] = $at;
                }
            }
            if (isset($kept[$key])) {
                flock($fh, LOCK_UN);
                return false;
            }
            $kept[$key] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($kept));
            fflush($fh);
            flock($fh, LOCK_UN);
            return true;
        } finally {
            fclose($fh);
        }
    }
}
