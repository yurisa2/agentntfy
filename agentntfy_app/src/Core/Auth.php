<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

use AgentNtfy\Repositories\JsonTokenRepository;

/**
 * Callers: ADMIN (API_TOKEN), TOPIC (a token from storage/tokens.json, bound to one
 * topic), ANONYMOUS (no credentials) or INVALID (credentials that match nothing,
 * never treated as anonymous). Topic access matrix:
 *   INVALID -> 401; ADMIN -> any topic; TOPIC -> its own topic only, else 403;
 *   ANONYMOUS -> only with ALLOW_ANONYMOUS and only on unclaimed topics, else 401.
 */
class Auth
{
    public const ADMIN = 'admin';
    public const TOPIC = 'topic';
    public const ANONYMOUS = 'anonymous';
    public const INVALID = 'invalid';

    private string $apiToken;
    private bool $allowAnonymous;
    private ?JsonTokenRepository $tokens;

    public function __construct(string $apiToken, bool $allowAnonymous, ?JsonTokenRepository $tokens = null)
    {
        $this->apiToken = $apiToken;
        $this->allowAnonymous = $allowAnonymous;
        $this->tokens = $tokens;
    }

    /** @return array{kind: string, topic: ?string} */
    public function caller(Request $request): array
    {
        $provided = $this->extractToken($request);
        if ($provided === null) {
            return ['kind' => self::ANONYMOUS, 'topic' => null];
        }
        if ($this->apiToken !== '' && hash_equals($this->apiToken, $provided)) {
            return ['kind' => self::ADMIN, 'topic' => null];
        }
        $topic = $this->tokens !== null ? $this->tokens->topicForToken($provided) : null;
        if ($topic !== null) {
            return ['kind' => self::TOPIC, 'topic' => $topic];
        }
        return ['kind' => self::INVALID, 'topic' => null];
    }

    public function resolve(Request $request): string
    {
        return $this->caller($request)['kind'];
    }

    public function allowsAnonymous(): bool
    {
        return $this->allowAnonymous;
    }

    private function unconfigured(): bool
    {
        return $this->apiToken === '' && !$this->allowAnonymous;
    }

    /**
     * Cheap pre-check for routes whose topic is only known after parsing the body
     * (POST /): refuses callers that could not write to any topic. Returns the caller
     * or null after sending 503/401.
     */
    public function allowSomeTopic(Request $request): ?array
    {
        if ($this->unconfigured()) {
            Response::error('server_misconfigured', 503);
            return null;
        }
        $caller = $this->caller($request);
        if ($caller['kind'] === self::INVALID || ($caller['kind'] === self::ANONYMOUS && !$this->allowAnonymous)) {
            $this->unauthorized();
            return null;
        }
        return $caller;
    }

    /**
     * Guard for publish, poll, claim, state and presence on $topics (all must be
     * allowed). Returns the caller, or null after sending 503, 401 or 403.
     *
     * @param array<int, string> $topics
     */
    public function allowTopics(Request $request, array $topics): ?array
    {
        $caller = $this->allowSomeTopic($request);
        if ($caller === null) {
            return null;
        }
        if ($caller['kind'] === self::TOPIC) {
            foreach ($topics as $topic) {
                if ($topic !== $caller['topic']) {
                    Response::error('forbidden', 403);
                    return null;
                }
            }
        } elseif ($caller['kind'] === self::ANONYMOUS && $this->tokens !== null) {
            foreach ($topics as $topic) {
                if ($this->tokens->isClaimed($topic)) {
                    $this->unauthorized();
                    return null;
                }
            }
        }
        return $caller;
    }

    /** Guard for admin-only routes (list and delete topics). Sends 503/401/403 and returns false when refused. */
    public function allowAdmin(Request $request): bool
    {
        if ($this->apiToken === '') {
            Response::error('server_misconfigured', 503);
            return false;
        }
        $kind = $this->resolve($request);
        if ($kind === self::ADMIN) {
            return true;
        }
        if ($kind === self::TOPIC) {
            Response::error('forbidden', 403);
            return false;
        }
        $this->unauthorized();
        return false;
    }

    public function unauthorized(): void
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
