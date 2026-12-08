<?php
declare(strict_types=1);

namespace AgentNtfy\Controllers;

use AgentNtfy\Core\RateLimiter;
use AgentNtfy\Core\Request;
use AgentNtfy\Core\Response;
use AgentNtfy\Deploy\ArchiveStager;
use AgentNtfy\Deploy\DeployError;
use AgentNtfy\Deploy\DeployLog;
use AgentNtfy\Deploy\GitHubApi;
use AgentNtfy\Deploy\Signature;
use AgentNtfy\Deploy\Swapper;

/**
 * POST /api/deploy: a signed request from GitHub Actions names a commit; the server
 * proves with GitHub that it is a green commit of the deploy branch (and, in auto
 * mode, newer than the live one), downloads and stages exactly that commit, and
 * swaps it in. Only constructed when DEPLOY_SECRET is set; with a secret shorter
 * than MIN_SECRET the route still answers 404, and says why in the deploy log.
 */
class DeployController
{
    public const MIN_SECRET = 32;
    public const RATE_BURST = 5;
    public const RATE_REFILL_SECONDS = 600;
    private const BODY_KEYS = ['sha', 'mode', 'run_id'];

    private string $secret;
    private Signature $signature;
    private GitHubApi $github;
    private ArchiveStager $stager;
    private Swapper $swapper;
    private DeployLog $log;
    private ?RateLimiter $limiter;
    private string $clientIp;

    public function __construct(
        string $secret,
        Signature $signature,
        GitHubApi $github,
        ArchiveStager $stager,
        Swapper $swapper,
        DeployLog $log,
        ?RateLimiter $limiter,
        string $clientIp
    ) {
        $this->secret = $secret;
        $this->signature = $signature;
        $this->github = $github;
        $this->stager = $stager;
        $this->swapper = $swapper;
        $this->log = $log;
        $this->limiter = $limiter;
        $this->clientIp = $clientIp;
    }

    public function route(Request $request, string $method): void
    {
        if (strlen($this->secret) < self::MIN_SECRET) {
            $this->log->write($this->clientIp, null, null, null, 404, 'deploy_secret_too_short');
            Response::error('not_found', 404);
            return;
        }
        if ($method !== 'POST') {
            $this->log->write($this->clientIp, null, null, null, 405, 'method_not_allowed');
            Response::error('method_not_allowed', 405);
            return;
        }
        $this->deploy($request);
    }

    private function deploy(Request $request): void
    {
        $bucket = 'deploy:' . $this->clientIp;
        if ($this->limiter !== null) {
            $retry = $this->limiter->peek($bucket);
            if ($retry > 0) {
                header('Retry-After: ' . $retry);
                Response::error('rate_limited', 429); // not logged: guesses must not fill the disk
                return;
            }
        }

        $raw = $request->rawBody();
        if (!$this->signature->verify($request->header('x-deploy-timestamp'), $request->header('x-deploy-signature'), $raw)) {
            if ($this->limiter !== null) {
                $this->limiter->consume($bucket);
            }
            $this->fail(401, 'unauthorized', null, null, null);
            return;
        }

        $body = self::parseBody($raw);
        if ($body === null) {
            $this->fail(400, 'invalid_request', null, null, null);
            return;
        }
        [$sha, $mode, $runId] = $body;

        // GitHub calls, download and swap must not be cut short by a client timeout.
        ignore_user_abort(true);
        @set_time_limit(120);

        if (!$this->swapper->lock()) {
            $this->fail(409, 'deploy_in_progress', $sha, $mode, $runId);
            return;
        }
        $stateDir = $this->swapper->stateDir();
        $archive = $stateDir . '/tmp/' . $sha . '.tar.gz';
        $staging = $stateDir . '/staging/' . $sha;
        try {
            $current = $this->swapper->current();
            $live = $current['sha'] ?? null;

            if ($mode === 'auto' && $live === $sha) {
                $this->log->write($this->clientIp, $sha, $mode, $runId, 200);
                Response::json(['status' => 'unchanged', 'version' => $sha]);
                return;
            }
            if (!$this->github->isOnBranch($sha) || !$this->github->checksPassed($sha)) {
                $this->fail(412, 'commit_not_deployable', $sha, $mode, $runId);
                return;
            }
            if ($mode === 'auto' && $live !== null && $this->github->relation($live, $sha) !== 'ahead') {
                $this->fail(409, 'older_than_live', $sha, $mode, $runId);
                return;
            }

            foreach ([dirname($archive), dirname($staging)] as $dir) {
                if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                    throw new DeployError('deploy_failed', 500, 'cannot create ' . basename($dir));
                }
            }
            Swapper::removeTree($staging);
            $this->github->downloadArchive($sha, $archive);
            $files = $this->stager->stage($archive, $staging);
            @unlink($archive);

            // The swap may replace this very code: load what the rest of the request needs.
            foreach ([Response::class, DeployLog::class, DeployError::class, Swapper::class] as $class) {
                class_exists($class);
            }
            $this->swapper->swap($staging, $files, [
                'sha'         => $sha,
                'previous'    => $live,
                'mode'        => $mode,
                'run_id'      => $runId,
                'deployed_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            $this->log->write($this->clientIp, $sha, $mode, $runId, 200);
            Response::json(['status' => 'deployed', 'version' => $sha, 'previous' => $live ?? 'unknown']);
        } catch (DeployError $e) {
            $this->fail($e->httpStatus(), $e->errorCode(), $sha, $mode, $runId, $e->getMessage());
        } catch (\Throwable $e) {
            $this->fail(500, 'deploy_failed', $sha, $mode, $runId, get_class($e) . ': ' . $e->getMessage());
        } finally {
            @unlink($archive);
            Swapper::removeTree($staging);
            $this->swapper->unlock();
        }
    }

    /**
     * {"sha":"<40 lowercase hex>","mode":"auto"|"manual","run_id":<positive int>}, mode
     * defaulting to auto and run_id optional; anything else is null.
     *
     * @return array{0: string, 1: string, 2: ?int}|null
     */
    public static function parseBody(string $raw): ?array
    {
        $data = json_decode($raw, true);
        if (!is_array($data) || $data === [] || array_diff(array_keys($data), self::BODY_KEYS) !== []) {
            return null;
        }
        $sha = $data['sha'] ?? null;
        if (!is_string($sha) || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            return null;
        }
        $mode = $data['mode'] ?? 'auto';
        if ($mode !== 'auto' && $mode !== 'manual') {
            return null;
        }
        $runId = $data['run_id'] ?? null;
        if ($runId !== null && (!is_int($runId) || $runId <= 0)) {
            return null;
        }
        return [$sha, $mode, $runId];
    }

    /** @param mixed $sha @param mixed $mode @param mixed $runId */
    private function fail(int $status, string $error, $sha, $mode, $runId, string $cause = ''): void
    {
        $this->log->write($this->clientIp, $sha, $mode, $runId, $status, $error, $cause);
        Response::error($error, $status);
    }
}
