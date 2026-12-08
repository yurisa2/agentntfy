<?php
declare(strict_types=1);

namespace AgentNtfy\Deploy;

/**
 * Replaces live files with a staged release, one atomic rename per file, under a
 * lock and behind a swap marker. Every replaced or deleted file is backed up first;
 * if any step fails, the previous files are put back and new ones removed.
 *
 * Live folders are given per archive prefix (agentntfy_app/ and public_html/agentntfy/),
 * because they need not share a parent (they do not in the Docker stack).
 * config/local.php and storage/ are never touched: they are never staged, and only
 * files listed in the previous manifest (files this class installed) are deleted.
 */
class Swapper
{
    public const MARKER_TTL = 60;

    /** @var array<string, string> archive prefix => live folder */
    private array $roots;
    private string $stateDir;
    private int $settleMicroseconds;
    /** @var callable|null test hook, called with each relative path before it is written */
    private $beforeWrite;
    /** @var resource|null */
    private $lock = null;

    /** @param array<string, string> $roots */
    public function __construct(array $roots, string $stateDir, int $settleMicroseconds = 1000000, ?callable $beforeWrite = null)
    {
        $this->roots = [];
        foreach ($roots as $prefix => $dir) {
            $this->roots[$prefix] = rtrim($dir, '/');
        }
        $this->stateDir = rtrim($stateDir, '/');
        $this->settleMicroseconds = $settleMicroseconds;
        $this->beforeWrite = $beforeWrite;
    }

    public function stateDir(): string
    {
        return $this->stateDir;
    }

    /** Takes the deploy lock without waiting; false when another deploy holds it. */
    public function lock(): bool
    {
        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0750, true) && !is_dir($this->stateDir)) {
            throw new DeployError('deploy_failed', 500, 'deploy state folder unavailable');
        }
        $fh = @fopen($this->stateDir . '/deploy.lock', 'c');
        if ($fh === false) {
            throw new DeployError('deploy_failed', 500, 'cannot open deploy lock');
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return false;
        }
        $this->lock = $fh;
        return true;
    }

    public function unlock(): void
    {
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /** The live deploy record (sha, previous, mode, run_id, deployed_at), or null. */
    public function current(): ?array
    {
        return self::readCurrent($this->stateDir . '/current.json');
    }

    /** Reads a current.json; null when absent or not a valid record. */
    public static function readCurrent(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !is_string($data['sha'] ?? null) || preg_match('/^[0-9a-f]{40}$/', $data['sha']) !== 1) {
            return null;
        }
        return $data;
    }

    /** Whether a swap is under way: the marker exists and is younger than MARKER_TTL. */
    public static function swapping(string $markerFile, ?int $now = null): bool
    {
        $mtime = @filemtime($markerFile);
        return $mtime !== false && (($now ?? time()) - $mtime) <= self::MARKER_TTL;
    }

    /**
     * Swaps in the staged files. $files are paths relative to the repository root.
     * $record is stored as current.json. Throws DeployError deploy_failed after restoring.
     *
     * @param array<int, string> $files
     * @param array<string, mixed> $record
     */
    public function swap(string $stagingDir, array $files, array $record): void
    {
        if ($this->lock === null) {
            throw new DeployError('deploy_failed', 500, 'swap called without the deploy lock');
        }
        $marker = $this->stateDir . '/swapping';
        $backupDir = $this->stateDir . '/backup';
        self::removeTree($backupDir);

        $previous = $this->readManifest();
        $replaced = []; // relative path => backed up
        $added = [];    // relative paths that did not exist
        $deleted = [];  // relative paths removed (backed up)
        $createdDirs = [];
        $manifestWritten = false;

        if (@file_put_contents($marker, (string) time()) === false) {
            throw new DeployError('deploy_failed', 500, 'cannot write the swap marker');
        }
        if ($this->settleMicroseconds > 0) {
            usleep($this->settleMicroseconds); // let requests that started before the marker finish
        }

        try {
            foreach ($files as $relative) {
                $target = $this->livePath($relative);
                $source = $stagingDir . '/' . $relative;
                if ($this->beforeWrite !== null) {
                    ($this->beforeWrite)($relative);
                }
                $public = strpos($relative, 'public_html/') === 0;
                $fileMode = $public ? 0644 : 0640;
                if (is_file($target) && hash_file('sha256', $target) === hash_file('sha256', $source)) {
                    @chmod($target, $fileMode); // same content: leave it, fix the mode
                    continue;
                }
                $this->ensureDir(dirname($target), $public ? 0755 : 0750, $createdDirs);
                if (is_file($target)) {
                    $this->backup($target, $backupDir . '/' . $relative);
                    $replaced[$relative] = true;
                } elseif (file_exists($target)) {
                    throw new \RuntimeException('not a regular file: ' . $relative);
                } else {
                    $added[] = $relative;
                }
                $this->install($source, $target, $fileMode);
            }

            $keep = array_flip($files);
            foreach ($previous as $relative) {
                if (isset($keep[$relative]) || ArchiveStager::stagedPath('x/' . $relative) === null) {
                    continue;
                }
                $target = $this->livePath($relative);
                if (!is_file($target)) {
                    continue;
                }
                if ($this->beforeWrite !== null) {
                    ($this->beforeWrite)($relative);
                }
                $this->backup($target, $backupDir . '/' . $relative);
                if (!@unlink($target)) {
                    throw new \RuntimeException('cannot delete ' . $relative);
                }
                $deleted[] = $relative;
            }

            $this->writeJson($this->stateDir . '/manifest.json', ['files' => array_values($files)]);
            $manifestWritten = true;
            $this->writeJson($this->stateDir . '/current.json', $record);
        } catch (\Throwable $e) {
            $this->restore($backupDir, array_merge(array_keys($replaced), $deleted), $added, $createdDirs);
            if ($manifestWritten) {
                try {
                    $this->writeJson($this->stateDir . '/manifest.json', ['files' => $previous]);
                } catch (\Throwable $ignored) {
                    error_log('AgentNtfy: deploy could not restore manifest.json');
                }
            }
            @unlink($marker);
            throw new DeployError('deploy_failed', 500, $e->getMessage());
        }

        @unlink($marker);
        self::removeTree($backupDir);
    }

    /** @return array<int, string> */
    private function readManifest(): array
    {
        $data = json_decode((string) @file_get_contents($this->stateDir . '/manifest.json'), true);
        $files = is_array($data) && is_array($data['files'] ?? null) ? $data['files'] : [];
        return array_values(array_filter($files, 'is_string'));
    }

    private function livePath(string $relative): string
    {
        foreach ($this->roots as $prefix => $dir) {
            if (strpos($relative, $prefix) === 0) {
                return $dir . '/' . substr($relative, strlen($prefix));
            }
        }
        throw new \RuntimeException('no live folder for ' . $relative);
    }

    /** @param array<int, string> $createdDirs */
    private function ensureDir(string $dir, int $mode, array &$createdDirs): void
    {
        if (is_dir($dir)) {
            return;
        }
        $this->ensureDir(dirname($dir), $mode, $createdDirs);
        if (!@mkdir($dir, $mode) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create folder ' . $dir);
        }
        @chmod($dir, $mode);
        $createdDirs[] = $dir;
    }

    private function backup(string $live, string $backup): void
    {
        $dir = dirname($backup);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create backup folder');
        }
        if (!@copy($live, $backup)) {
            throw new \RuntimeException('cannot back up ' . $live);
        }
        @chmod($backup, (int) (@fileperms($live) & 0777));
    }

    /** Writes $source next to $target, then renames it over $target (atomic per file). */
    private function install(string $source, string $target, int $mode): void
    {
        $tmp = $target . '.deploy-tmp';
        if (!@copy($source, $tmp)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ' . $tmp);
        }
        @chmod($tmp, $mode);
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot replace ' . $target);
        }
    }

    /**
     * @param array<int, string> $backedUp relative paths to put back from the backup
     * @param array<int, string> $added relative paths to remove
     * @param array<int, string> $createdDirs folders to remove if left empty
     */
    private function restore(string $backupDir, array $backedUp, array $added, array $createdDirs): void
    {
        foreach ($backedUp as $relative) {
            $target = $this->livePath($relative);
            $mode = (int) (@fileperms($backupDir . '/' . $relative) & 0777);
            try {
                $this->install($backupDir . '/' . $relative, $target, $mode ?: 0644);
            } catch (\Throwable $e) {
                error_log('AgentNtfy: deploy restore failed for ' . $relative . ': ' . $e->getMessage());
            }
        }
        foreach ($added as $relative) {
            @unlink($this->livePath($relative));
        }
        foreach (array_reverse($createdDirs) as $dir) {
            @rmdir($dir);
        }
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $file, array $data): void
    {
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n") === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ' . basename($file));
        }
    }

    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                self::removeTree($dir . '/' . $item);
            }
        }
        @rmdir($dir);
    }
}
