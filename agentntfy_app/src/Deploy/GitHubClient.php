<?php
declare(strict_types=1);

namespace AgentNtfy\Deploy;

/**
 * GitHub over HTTPS with the curl extension: certificate checks on, no redirects,
 * 30-second timeout. Works without a token for public repositories; an optional
 * read-only token lifts the shared-IP API rate limit.
 */
class GitHubClient implements GitHubApi
{
    public const MAX_ARCHIVE_BYTES = 20 * 1024 * 1024;
    private const API = 'https://api.github.com';
    private const CODELOAD = 'https://codeload.github.com';
    private const MAX_JSON_BYTES = 2 * 1024 * 1024;
    private const MAX_CHECK_PAGES = 5;

    private string $repo;
    private string $branch;
    /** @var array<int, string> */
    private array $requiredChecks;
    private string $token;

    /** @param array<int, string> $requiredChecks */
    public function __construct(string $repo, string $branch, array $requiredChecks, string $token = '')
    {
        $this->repo = $repo;
        $this->branch = $branch;
        $this->requiredChecks = $requiredChecks;
        $this->token = $token;
    }

    public function isOnBranch(string $sha): bool
    {
        $status = $this->compare(rawurlencode($this->branch), $sha);
        return $status === 'behind' || $status === 'identical';
    }

    public function checksPassed(string $sha): bool
    {
        $runs = [];
        for ($page = 1; $page <= self::MAX_CHECK_PAGES; $page++) {
            [$status, $body] = $this->getJson('/repos/' . $this->repo . '/commits/' . $sha . '/check-runs?filter=all&per_page=100&page=' . $page);
            if ($status === 404 || $status === 422) {
                return false;
            }
            if ($status !== 200 || !isset($body['check_runs']) || !is_array($body['check_runs'])) {
                throw DeployError::upstream('check-runs answered HTTP ' . $status);
            }
            $runs = array_merge($runs, $body['check_runs']);
            if (count($body['check_runs']) < 100 || count($runs) >= (int) ($body['total_count'] ?? 0)) {
                break;
            }
        }
        return self::checksPassedIn($runs, $this->requiredChecks);
    }

    public function relation(string $base, string $head): string
    {
        $status = $this->compare($base, $head);
        // A commit GitHub no longer knows cannot be proven older or newer.
        return $status ?? 'diverged';
    }

    public function downloadArchive(string $sha, string $destination): void
    {
        $out = @fopen($destination, 'wb');
        if ($out === false) {
            throw new DeployError('deploy_failed', 500, 'cannot write ' . $destination);
        }
        $written = 0;
        $tooBig = false;
        $handle = $this->handle(self::CODELOAD . '/' . $this->repo . '/tar.gz/' . $sha, false);
        // libcurl 7.29 does not stop chunked downloads with CURLOPT_MAXFILESIZE: count here.
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use ($out, &$written, &$tooBig): int {
            $written += strlen($chunk);
            if ($written > self::MAX_ARCHIVE_BYTES) {
                $tooBig = true;
                return 0;
            }
            return (int) fwrite($out, $chunk);
        });
        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        curl_close($handle);
        fclose($out);
        if ($tooBig) {
            throw DeployError::invalidRelease('archive larger than ' . self::MAX_ARCHIVE_BYTES . ' bytes');
        }
        if ($errno !== 0) {
            throw DeployError::upstream('archive download failed: ' . $error);
        }
        if ($status !== 200) {
            throw DeployError::upstream('archive download answered HTTP ' . $status);
        }
    }

    /**
     * The compare status of $head against $base ("ahead", "behind", "identical",
     * "diverged"), or null when GitHub does not know one of them.
     */
    private function compare(string $base, string $head): ?string
    {
        [$status, $body] = $this->getJson('/repos/' . $this->repo . '/compare/' . $base . '...' . $head . '?per_page=1');
        if ($status === 404 || $status === 422) {
            return null;
        }
        if ($status !== 200) {
            throw DeployError::upstream('compare answered HTTP ' . $status);
        }
        return self::compareStatus($body);
    }

    /** @param mixed $body */
    public static function compareStatus($body): ?string
    {
        $status = is_array($body) ? ($body['status'] ?? null) : null;
        return in_array($status, ['ahead', 'behind', 'identical', 'diverged'], true) ? $status : null;
    }

    /**
     * True when, for every required name, the most recent run (latest started_at,
     * then highest id) is completed with conclusion "success". Earlier runs of a name,
     * such as a failed first attempt or a pull-request run, do not count.
     *
     * @param array<int, mixed> $runs
     * @param array<int, string> $required
     */
    public static function checksPassedIn(array $runs, array $required): bool
    {
        $latest = [];
        foreach ($runs as $run) {
            if (!is_array($run) || !isset($run['name']) || !is_string($run['name'])) {
                continue;
            }
            $key = [(string) ($run['started_at'] ?? ''), (int) ($run['id'] ?? 0)];
            $name = $run['name'];
            if (!isset($latest[$name]) || $key > $latest[$name]['key']) {
                $latest[$name] = ['key' => $key, 'run' => $run];
            }
        }
        if ($required === []) {
            return false;
        }
        foreach ($required as $name) {
            $run = $latest[$name]['run'] ?? null;
            if ($run === null || ($run['status'] ?? '') !== 'completed' || ($run['conclusion'] ?? '') !== 'success') {
                return false;
            }
        }
        return true;
    }

    /** @return array{0: int, 1: mixed} HTTP status and decoded JSON body */
    private function getJson(string $path): array
    {
        $body = '';
        $tooBig = false;
        $handle = $this->handle(self::API . $path, true);
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use (&$body, &$tooBig): int {
            if (strlen($body) + strlen($chunk) > self::MAX_JSON_BYTES) {
                $tooBig = true;
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        });
        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        curl_close($handle);
        if ($tooBig) {
            throw DeployError::upstream('GitHub answer too large');
        }
        if ($errno !== 0) {
            throw DeployError::upstream('GitHub request failed: ' . $error);
        }
        return [$status, json_decode($body, true)];
    }

    /** @return resource|\CurlHandle */
    private function handle(string $url, bool $api)
    {
        if (!function_exists('curl_init')) {
            throw DeployError::upstream('the curl extension is not loaded');
        }
        $handle = curl_init($url);
        $headers = ['User-Agent: agentntfy-deploy'];
        if ($api) {
            $headers[] = 'Accept: application/vnd.github+json';
            $headers[] = 'X-GitHub-Api-Version: 2022-11-28';
            if ($this->token !== '') {
                $headers[] = 'Authorization: Bearer ' . $this->token;
            }
        }
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
        ]);
        return $handle;
    }
}
