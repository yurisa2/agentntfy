<?php
declare(strict_types=1);

namespace AgentNtfy\Controllers;

use AgentNtfy\Core\Auth;
use AgentNtfy\Core\RateLimiter;
use AgentNtfy\Core\Request;
use AgentNtfy\Core\Response;
use AgentNtfy\Core\Router;
use AgentNtfy\Core\WriteLimits;
use AgentNtfy\Models\InvalidParameterException;
use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\JsonTokenRepository;
use AgentNtfy\Repositories\TopicLimitException;
use AgentNtfy\Repositories\TopicNotFoundException;
use AgentNtfy\Repositories\TopicRepositoryInterface;

/**
 * Multi-agent coordination: task claims, the shared topic state (blackboard),
 * presence heartbeats, and self-issued topic tokens. Callers are already
 * authorized for the topic by the router (see Auth::allowTopics).
 */
class CoordinationController
{
    public const STATE_MAX_BYTES = 16384;
    public const CLAIM_DEFAULT_TTL = 300;
    public const CLAIM_MAX_TTL = 3600;
    public const PRESENCE_MAX_AGENTS = 50;
    public const PRESENCE_STATUSES = ['working', 'idle', 'blocked'];
    private const TASK_MAX_CHARS = 256;

    private TopicRepositoryInterface $repo;
    private ?JsonTokenRepository $tokens;
    private ?WriteLimits $writeLimits;
    private ?RateLimiter $tokenLimiter;
    private string $clientIp;
    private bool $allowAnonymous;
    private int $presenceTtl;

    public function __construct(
        TopicRepositoryInterface $repo,
        ?JsonTokenRepository $tokens = null,
        ?WriteLimits $writeLimits = null,
        ?RateLimiter $tokenLimiter = null,
        string $clientIp = '',
        bool $allowAnonymous = false,
        int $presenceTtl = 300
    ) {
        $this->repo = $repo;
        $this->tokens = $tokens;
        $this->writeLimits = $writeLimits;
        $this->tokenLimiter = $tokenLimiter;
        $this->clientIp = $clientIp;
        $this->allowAnonymous = $allowAnonymous;
        $this->presenceTtl = max(1, $presenceTtl);
    }

    private function allowWrite(bool $isAdmin, string $topic): bool
    {
        return $this->writeLimits === null || $this->writeLimits->allow($isAdmin, $topic);
    }

    /** POST /{topic}/claim/{id} with {"agent","ttl"}. */
    public function claim(Request $request, string $topic, string $id, bool $isAdmin): void
    {
        if (!$this->allowWrite($isAdmin, $topic)) {
            return;
        }
        $body = $this->jsonObject($request);
        if ($body === null) {
            return;
        }
        try {
            $agent = Message::validateName(self::stringField($body, 'agent'));
            if ($agent === null) {
                throw new InvalidParameterException('agent is required');
            }
            $ttl = self::CLAIM_DEFAULT_TTL;
            if (array_key_exists('ttl', $body) && $body['ttl'] !== null) {
                if (!is_int($body['ttl'])) {
                    throw new InvalidParameterException('ttl must be an integer');
                }
                $ttl = max(1, min(self::CLAIM_MAX_TTL, $body['ttl']));
            }
        } catch (InvalidParameterException $e) {
            Response::error('invalid_parameter', 400);
            return;
        }

        try {
            $result = $this->repo->claim($topic, $id, $agent, $ttl);
        } catch (TopicNotFoundException $e) {
            Response::error('topic_not_found', 404);
            return;
        }
        if ($result['status'] === 'message_not_found') {
            Response::error('message_not_found', 404);
            return;
        }
        if ($result['status'] === 'conflict') {
            // The one error body with extra fields: the loser learns who holds the task.
            Response::json([
                'error'            => 'already_claimed',
                'claimed_by'       => $result['claimed_by'],
                'claim_expires_at' => $result['claim_expires_at'],
            ], 409);
            return;
        }
        Response::json($result['message']);
    }

    /** GET /{topic}/state */
    public function getState(string $topic): void
    {
        $this->sendState($topic, $this->repo->getState($topic));
    }

    /** PUT /{topic}/state with a JSON object; If-Match for optimistic locking. */
    public function putState(Request $request, string $topic, bool $isAdmin): void
    {
        if (!$this->allowWrite($isAdmin, $topic)) {
            return;
        }
        $raw = $this->body($request);
        if ($raw === null) {
            return;
        }
        $object = json_decode($raw);
        if (!$object instanceof \stdClass) {
            Response::error('invalid_parameter', 400);
            return;
        }
        $encoded = json_encode($object, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false || strlen($encoded) > self::STATE_MAX_BYTES) {
            Response::error('payload_too_large', 413);
            return;
        }
        $state = json_decode($encoded, true);

        try {
            $result = $this->repo->putState($topic, is_array($state) ? $state : [], self::expectedVersion($request->header('if-match')));
        } catch (TopicLimitException $e) {
            Response::error('topic_limit_reached', 507);
            return;
        }
        if ($result['status'] === 'mismatch') {
            header('ETag: "' . $result['version'] . '"');
            Response::error('version_mismatch', 412);
            return;
        }
        $this->sendState($topic, $result);
    }

    /** GET /{topic}/presence */
    public function getPresence(string $topic): void
    {
        $this->sendPresence($topic, $this->repo->getPresence($topic, $this->presenceTtl));
    }

    /** PUT /{topic}/presence with {"agent","status","task"}. */
    public function putPresence(Request $request, string $topic, bool $isAdmin): void
    {
        if (!$this->allowWrite($isAdmin, $topic)) {
            return;
        }
        $body = $this->jsonObject($request);
        if ($body === null) {
            return;
        }
        try {
            $agent = Message::validateName(self::stringField($body, 'agent'));
            $status = self::stringField($body, 'status');
            $task = self::stringField($body, 'task');
            if ($agent === null || !in_array($status, self::PRESENCE_STATUSES, true)) {
                throw new InvalidParameterException('agent and a valid status are required');
            }
            if ($task !== null) {
                $task = trim($task);
                $length = function_exists('mb_strlen') ? mb_strlen($task, 'UTF-8') : strlen($task);
                if ($length > self::TASK_MAX_CHARS || preg_match('//u', $task) !== 1) {
                    throw new InvalidParameterException('task too long');
                }
            }
        } catch (InvalidParameterException $e) {
            Response::error('invalid_parameter', 400);
            return;
        }

        try {
            $result = $this->repo->putPresence($topic, $agent, $status, $task, $this->presenceTtl, self::PRESENCE_MAX_AGENTS);
        } catch (TopicLimitException $e) {
            Response::error('topic_limit_reached', 507);
            return;
        }
        if ($result['status'] === 'full') {
            Response::error('presence_limit_reached', 507);
            return;
        }
        $this->sendPresence($topic, $result['agents']);
    }

    /**
     * POST /api/tokens with {"topic"}. $caller comes from Auth::caller():
     * admin -> any topic; topic token -> its own topic; anonymous -> only an
     * unclaimed, nonexistent topic when ALLOW_ANONYMOUS is on.
     */
    public function issueToken(Request $request, array $caller): void
    {
        if ($this->tokens === null) {
            Response::error('not_found', 404);
            return;
        }
        $kind = $caller['kind'];
        if ($kind === Auth::ANONYMOUS && !$this->allowAnonymous) {
            header('WWW-Authenticate: Bearer realm="AgentNtfy"');
            Response::error('unauthorized', 401);
            return;
        }
        $body = $this->jsonObject($request);
        if ($body === null) {
            return;
        }
        $rawTopic = $body['topic'] ?? null;
        $topic = is_string($rawTopic) ? Router::validateTopic($rawTopic) : null;
        if ($topic === null) {
            Response::error('invalid_topic', 400);
            return;
        }
        if ($kind === Auth::TOPIC && $caller['topic'] !== $topic) {
            Response::error('forbidden', 403);
            return;
        }
        if ($kind !== Auth::ADMIN && $this->tokenLimiter !== null) { // anonymous and topic tokens alike
            $state = $this->tokenLimiter->consume('token:' . $this->clientIp);
            if ($state['retry'] > 0) {
                header('Retry-After: ' . $state['retry']);
                Response::error('rate_limited', 429);
                return;
            }
        }

        $repo = $this->repo;
        $result = $this->tokens->issue($topic, $kind === Auth::ANONYMOUS, static function (string $t) use ($repo): bool {
            return $repo->exists($t);
        });
        if ($result['status'] === 'taken') {
            Response::error('topic_taken', 409);
            return;
        }
        if ($result['status'] === 'full') {
            Response::error('token_limit_reached', 507);
            return;
        }
        unset($result['status']);
        Response::json($result, 201);
    }

    /** DELETE /api/tokens/{id}: admin any token, topic token only its own topic's tokens. */
    public function revokeToken(string $id, array $caller): void
    {
        if ($this->tokens === null) {
            Response::error('not_found', 404);
            return;
        }
        $record = $this->tokens->find($id);
        if ($record === null) {
            Response::error('token_not_found', 404);
            return;
        }
        if ($caller['kind'] === Auth::TOPIC && $record['topic'] !== $caller['topic']) {
            Response::error('forbidden', 403);
            return;
        }
        if (!$this->tokens->revoke($id)) {
            Response::error('token_not_found', 404);
            return;
        }
        Response::json(['revoked' => $id]);
    }

    /** "*" or absent -> null (unconditional); otherwise the first entity tag without W/ and quotes. */
    private static function expectedVersion(?string $ifMatch): ?string
    {
        if ($ifMatch === null || trim($ifMatch) === '' || trim($ifMatch) === '*') {
            return null;
        }
        $first = trim(explode(',', $ifMatch)[0]);
        if (stripos($first, 'W/') === 0) {
            $first = substr($first, 2);
        }
        return trim($first, " \t\"");
    }

    private function sendState(string $topic, array $view): void
    {
        header('ETag: "' . $view['version'] . '"');
        Response::json([
            'topic'      => $topic,
            'version'    => $view['version'],
            'updated_at' => $view['updated_at'],
            'state'      => $view['state'] === [] ? new \stdClass() : $view['state'],
        ]);
    }

    /** @param array<int, array<string, mixed>> $entries */
    private function sendPresence(string $topic, array $entries): void
    {
        $agents = new \stdClass();
        foreach ($entries as $entry) {
            $info = ['status' => $entry['status']];
            if (isset($entry['task'])) {
                $info['task'] = $entry['task'];
            }
            $info['last_seen'] = $entry['last_seen'];
            $agents->{$entry['agent']} = $info;
        }
        Response::json(['topic' => $topic, 'agents' => $agents]);
    }

    /** Body as a decoded JSON object (assoc array), or null after sending 400/413. */
    private function jsonObject(Request $request): ?array
    {
        $raw = $this->body($request);
        if ($raw === null) {
            return null;
        }
        $object = json_decode($raw);
        if (!$object instanceof \stdClass) {
            Response::error('invalid_parameter', 400);
            return null;
        }
        $assoc = json_decode($raw, true);
        return is_array($assoc) ? $assoc : [];
    }

    private function body(Request $request): ?string
    {
        if ($request->isContentLengthTooLarge()) {
            Response::error('payload_too_large', 413);
            return null;
        }
        $raw = $request->rawBody();
        if ($request->isContentLengthTooLarge()) {
            Response::error('payload_too_large', 413);
            return null;
        }
        return $raw;
    }

    private static function stringField(array $body, string $field): ?string
    {
        if (!array_key_exists($field, $body) || $body[$field] === null) {
            return null;
        }
        if (!is_string($body[$field])) {
            throw new InvalidParameterException($field . ' must be a string');
        }
        return $body[$field];
    }
}
