<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

class Auth
{
    private string $apiToken;
    private bool $allowAnonymous;

    public function __construct(string $apiToken, bool $allowAnonymous)
    {
        $this->apiToken = $apiToken;
        $this->allowAnonymous = $allowAnonymous;
    }

    public const ADMIN = 'admin';
    public const ANONYMOUS = 'anonymous';
    public const INVALID = 'invalid';

    /**
     * Who is calling: ADMIN (token matches API_TOKEN), ANONYMOUS (no credentials)
     * or INVALID (credentials present but wrong). Never falls back to anonymous.
     */
    public function resolve(Request $request): string
    {
        $provided = $this->extractToken($request);
        if ($provided === null) {
            return self::ANONYMOUS;
        }
        if ($this->apiToken !== '' && hash_equals($this->apiToken, $provided)) {
            return self::ADMIN;
        }
        return self::INVALID;
    }

    public function allowsAnonymous(): bool
    {
        return $this->allowAnonymous;
    }

    /**
     * Guard for publish and poll. Returns the caller (ADMIN or ANONYMOUS), or null
     * after sending 503 (unconfigured) or 401.
     */
    public function allowPublishPoll(Request $request): ?string
    {
        if ($this->apiToken === '' && !$this->allowAnonymous) {
            Response::error('server_misconfigured', 503);
            return null;
        }
        $caller = $this->resolve($request);
        if ($caller === self::ADMIN || ($caller === self::ANONYMOUS && $this->allowAnonymous)) {
            return $caller;
        }
        $this->unauthorized();
        return null;
    }

    /** Guard for admin-only routes (list and delete topics). Sends 503/401 and returns false when refused. */
    public function allowAdmin(Request $request): bool
    {
        if ($this->apiToken === '') {
            Response::error('server_misconfigured', 503);
            return false;
        }
        if ($this->resolve($request) === self::ADMIN) {
            return true;
        }
        $this->unauthorized();
        return false;
    }

    private function unauthorized(): void
    {
        header('WWW-Authenticate: Bearer realm="AgentNtfy"');
        Response::error('unauthorized', 401);
    }

    private function extractToken(Request $request): ?string
    {
        $authHeader = $request->header('authorization');
        if ($authHeader !== null && preg_match('/^\s*Bearer\s+(.+?)\s*$/i', $authHeader, $matches) === 1) {
            return $matches[1];
        }

        $apiKey = $request->header('x-api-key');
        if ($apiKey !== null && trim($apiKey) !== '') {
            return trim($apiKey);
        }

        return null;
    }
}
