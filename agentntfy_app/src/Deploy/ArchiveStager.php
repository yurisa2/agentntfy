<?php
declare(strict_types=1);

namespace AgentNtfy\Deploy;

/**
 * Unpacks a GitHub commit archive (.tar.gz) into a private staging folder.
 *
 * A small tar reader rather than PharData, so every entry type and name is decided
 * here: only regular files under agentntfy_app/ and public_html/agentntfy/ are
 * written; links, devices, absolute paths, "." or ".." segments, the server's
 * config/local.php and anything under storage/ are skipped.
 */
class ArchiveStager
{
    public const PREFIXES = ['agentntfy_app/', 'public_html/agentntfy/'];
    public const REQUIRED = ['public_html/agentntfy/index.php', 'agentntfy_app/src/autoload.php'];
    private const MAX_UNPACKED_BYTES = 100 * 1024 * 1024;
    private const MAX_ENTRIES = 20000;

    /** @var array<int, string> skipped entry names, for tests and the log */
    private array $skipped = [];

    /**
     * Stages $archive into $stagingDir (which must not exist yet) and returns the
     * staged paths relative to the repository root, sorted.
     *
     * @return array<int, string>
     */
    public function stage(string $archive, string $stagingDir): array
    {
        $this->skipped = [];
        if (file_exists($stagingDir)) {
            throw new DeployError('deploy_failed', 500, 'staging folder already exists');
        }
        if (!@mkdir($stagingDir, 0750, true)) {
            throw new DeployError('deploy_failed', 500, 'cannot create staging folder');
        }
        $in = @gzopen($archive, 'rb');
        if ($in === false) {
            throw DeployError::invalidRelease('archive cannot be opened');
        }
        $files = [];
        $unpacked = 0;
        $entries = 0;
        $longName = null;
        try {
            while (true) {
                $header = $this->read($in, 512);
                if ($header === '' || trim($header, "\0") === '') {
                    break; // end-of-archive marker (or clean end of stream)
                }
                if (strlen($header) !== 512 || !self::checksumOk($header)) {
                    throw DeployError::invalidRelease('corrupt tar header');
                }
                if (++$entries > self::MAX_ENTRIES) {
                    throw DeployError::invalidRelease('too many archive entries');
                }
                $type = $header[156];
                $size = self::octal(substr($header, 124, 12));
                if ($size < 0) {
                    throw DeployError::invalidRelease('bad entry size');
                }
                $unpacked += $size;
                if ($unpacked > self::MAX_UNPACKED_BYTES) {
                    throw DeployError::invalidRelease('archive unpacks to more than ' . self::MAX_UNPACKED_BYTES . ' bytes');
                }
                $name = self::cString(substr($header, 0, 100));
                $prefix = self::cString(substr($header, 345, 155));
                if (substr($header, 257, 5) === 'ustar' && $prefix !== '') {
                    $name = $prefix . '/' . $name;
                }

                // Metadata entries describe the next entry (pax "x", GNU "L") or nothing ("g").
                if ($type === 'x' || $type === 'g' || $type === 'L') {
                    $data = $this->readData($in, $size);
                    if ($type === 'x') {
                        $path = self::paxPath($data);
                        $longName = $path ?? $longName;
                    } elseif ($type === 'L') {
                        $longName = self::cString($data);
                    }
                    continue;
                }
                if ($longName !== null) {
                    $name = $longName;
                    $longName = null;
                }

                $relative = self::stagedPath($name);
                $isFile = $type === '0' || $type === "\0" || $type === '7';
                if (!$isFile || $relative === null) {
                    if ($isFile || ($type !== '5')) {
                        $this->skipped[] = $name;
                    }
                    $this->skipData($in, $size);
                    continue;
                }

                $target = $stagingDir . '/' . $relative;
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                    throw new DeployError('deploy_failed', 500, 'cannot create ' . $relative);
                }
                $out = @fopen($target, 'xb');
                if ($out === false) {
                    throw new DeployError('deploy_failed', 500, 'cannot write ' . $relative);
                }
                try {
                    $this->copyData($in, $out, $size);
                } finally {
                    fclose($out);
                }
                $files[] = $relative;
            }
        } finally {
            gzclose($in);
        }

        foreach (self::REQUIRED as $required) {
            if (!in_array($required, $files, true)) {
                throw DeployError::invalidRelease('release lacks ' . $required);
            }
        }
        sort($files);
        return $files;
    }

    /** @return array<int, string> */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * The path to stage for an archive entry name, or null to skip it. The first
     * segment (GitHub's "<repo>-<sha>/" folder) is dropped.
     */
    public static function stagedPath(string $name): ?string
    {
        if ($name === '' || $name[0] === '/' || strpos($name, '\\') !== false || strpos($name, "\0") !== false) {
            return null;
        }
        $segments = explode('/', $name);
        array_shift($segments);
        if ($segments === []) {
            return null;
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }
        $relative = implode('/', $segments);
        $allowed = false;
        foreach (self::PREFIXES as $prefix) {
            if (strpos($relative, $prefix) === 0) {
                $allowed = true;
            }
        }
        if (!$allowed || $relative === 'agentntfy_app/config/local.php' || strpos($relative, 'agentntfy_app/storage/') === 0) {
            return null;
        }
        return $relative;
    }

    private static function checksumOk(string $header): bool
    {
        $stored = self::octal(substr($header, 148, 8));
        $sum = 0;
        for ($i = 0; $i < 512; $i++) {
            $sum += ($i >= 148 && $i < 156) ? 32 : ord($header[$i]);
        }
        return $stored === $sum;
    }

    /** Octal tar number; -1 when not a plain octal number (base-256 sizes are refused). */
    private static function octal(string $field): int
    {
        $field = trim($field, " \0");
        if ($field === '') {
            return 0;
        }
        return preg_match('/^[0-7]{1,12}$/', $field) === 1 ? (int) octdec($field) : -1;
    }

    private static function cString(string $field): string
    {
        $nul = strpos($field, "\0");
        return $nul === false ? $field : substr($field, 0, $nul);
    }

    /** The "path" record of a pax extended header, if any. */
    private static function paxPath(string $data): ?string
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $space = strpos($data, ' ', $offset);
            if ($space === false) {
                break;
            }
            $recordLength = (int) substr($data, $offset, $space - $offset);
            if ($recordLength <= 0 || $offset + $recordLength > $length) {
                break;
            }
            $record = substr($data, $space + 1, $recordLength - ($space - $offset) - 2);
            if (strpos($record, 'path=') === 0) {
                return substr($record, 5);
            }
            $offset += $recordLength;
        }
        return null;
    }

    /** @param resource $in */
    private function read($in, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = gzread($in, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /** @param resource $in */
    private function readData($in, int $size): string
    {
        if ($size > 1024 * 1024) {
            throw DeployError::invalidRelease('metadata entry too large');
        }
        $data = $this->read($in, $size);
        if (strlen($data) !== $size) {
            throw DeployError::invalidRelease('archive ends early');
        }
        $this->skipPadding($in, $size);
        return $data;
    }

    /** @param resource $in */
    private function skipData($in, int $size): void
    {
        $left = $size;
        while ($left > 0) {
            $chunk = $this->read($in, min(65536, $left));
            if ($chunk === '') {
                throw DeployError::invalidRelease('archive ends early');
            }
            $left -= strlen($chunk);
        }
        $this->skipPadding($in, $size);
    }

    /**
     * @param resource $in
     * @param resource $out
     */
    private function copyData($in, $out, int $size): void
    {
        $left = $size;
        while ($left > 0) {
            $chunk = $this->read($in, min(65536, $left));
            if ($chunk === '') {
                throw DeployError::invalidRelease('archive ends early');
            }
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                throw new DeployError('deploy_failed', 500, 'short write while staging');
            }
            $left -= strlen($chunk);
        }
        $this->skipPadding($in, $size);
    }

    /** @param resource $in */
    private function skipPadding($in, int $size): void
    {
        $padding = (512 - $size % 512) % 512;
        if ($padding > 0 && strlen($this->read($in, $padding)) !== $padding) {
            throw DeployError::invalidRelease('archive ends early');
        }
    }
}
