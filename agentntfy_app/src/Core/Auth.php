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

    /**
     * Returns true if authorized; otherwise sends 503 or 401 and returns false.
     */
    public function enforce(Request $request): bool
    {
        if ($this->apiToken === '') {
            if ($this->allowAnonymous) {
                return true;
            }
            Response::error('server_misconfigured', 503);
            return false;
        }

        $provided = $this->extractToken($request);
        if ($provided === null || !hash_equals($this->apiToken, $provided)) {
            header('WWW-Authenticate: Bearer realm="AgentNtfy"');
            Response::error('unauthorized', 401);
            return false;
        }

        return true;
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
