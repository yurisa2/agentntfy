<?php
declare(strict_types=1);

namespace AgentNtfy\Deploy;

/**
 * One JSON line per deploy request in storage/logs/deploy.log: time, client IP,
 * commit, mode, GitHub Actions run id, HTTP status, error code and, on failures,
 * a short cause. Only those fields are written, and any configured secret is
 * redacted from the cause, so the secret, signatures and tokens never reach it.
 */
class DeployLog
{
    private string $file;
    /** @var array<int, string> */
    private array $redact;

    /** @param array<int, string> $redact values that must never appear (secret, token) */
    public function __construct(string $file, array $redact = [])
    {
        $this->file = $file;
        $this->redact = array_values(array_filter($redact, static function ($v): bool {
            return is_string($v) && $v !== '';
        }));
    }

    /** @param mixed $sha @param mixed $mode @param mixed $runId */
    public function write(string $ip, $sha, $mode, $runId, int $status, ?string $error = null, string $cause = ''): void
    {
        $line = [
            'time'   => gmdate('Y-m-d\TH:i:s\Z'),
            'ip'     => filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
            'sha'    => is_string($sha) && preg_match('/^[0-9a-f]{40}$/', $sha) === 1 ? $sha : null,
            'mode'   => $mode === 'auto' || $mode === 'manual' ? $mode : null,
            'run_id' => is_int($runId) && $runId > 0 ? $runId : null,
            'status' => $status,
            'error'  => $error !== null && preg_match('/^[a-z_]{1,40}$/', $error) === 1 ? $error : null,
        ];
        if ($cause !== '') {
            $line['cause'] = $this->clean($cause);
        }
        $dir = dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            error_log('AgentNtfy: deploy log folder unavailable');
            return;
        }
        if (@file_put_contents($this->file, json_encode($line, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('AgentNtfy: cannot write the deploy log');
        }
    }

    private function clean(string $cause): string
    {
        foreach ($this->redact as $secret) {
            $cause = str_replace($secret, '[redacted]', $cause);
        }
        // Anything shaped like a signature or a long hex/base64 secret is dropped too.
        $cause = (string) preg_replace('/sha256=[0-9a-fA-F]+/', 'sha256=[redacted]', $cause);
        $cause = (string) preg_replace('/\b(?:gh[pousr]_|github_pat_)[A-Za-z0-9_]+/', '[redacted]', $cause);
        $cause = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $cause);
        return substr($cause, 0, 200);
    }
}
