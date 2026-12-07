<?php
declare(strict_types=1);

namespace AgentNtfy\Controllers;

use AgentNtfy\Core\RateLimiter;
use AgentNtfy\Core\Request;
use AgentNtfy\Core\Response;
use AgentNtfy\Core\Router;
use AgentNtfy\Models\InvalidPriorityException;
use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\TopicLimitException;
use AgentNtfy\Repositories\TopicRepositoryInterface;

/** ntfy-compatible publish/poll API plus health, delete and topic listing. */
class MessageController
{
    private TopicRepositoryInterface $repo;
    private string $basePath;
    private string $openApiPath;
    private ?RateLimiter $writeLimiter;
    private string $clientIp;
    private bool $allowAnonymous;
    private ?RateLimiter $topicLimiter;

    public function __construct(
        TopicRepositoryInterface $repo,
        string $basePath = '',
        string $openApiPath = '',
        ?RateLimiter $writeLimiter = null,
        string $clientIp = '',
        bool $allowAnonymous = false,
        ?RateLimiter $topicLimiter = null
    ) {
        $this->repo = $repo;
        $this->basePath = $basePath;
        $this->openApiPath = $openApiPath;
        $this->writeLimiter = $writeLimiter;
        $this->clientIp = $clientIp;
        $this->allowAnonymous = $allowAnonymous;
        $this->topicLimiter = $topicLimiter;
    }

    /**
     * Write limits for non-admin publishes: first the bucket per client IP and topic,
     * then (only if that allowed) the per-topic ceiling shared by all clients, which
     * forged client IPs can't dodge. Reports the tighter bucket in X-RateLimit-*
     * headers; sends 429 and returns false when a bucket refuses.
     */
    private function allowWrite(bool $isAdmin, string $topic): bool
    {
        if ($isAdmin) {
            return true;
        }
        $state = null;
        if ($this->writeLimiter !== null) {
            $state = $this->writeLimiter->consume('write:' . $this->clientIp . ':' . $topic);
        }
        if ($this->topicLimiter !== null && ($state === null || $state['retry'] === 0)) {
            $topicState = $this->topicLimiter->consume('topic:' . $topic);
            if ($state === null || $topicState['retry'] > 0 || $topicState['remaining'] < $state['remaining']) {
                $state = $topicState;
            }
        }
        if ($state === null) {
            return true;
        }
        header('X-RateLimit-Limit: ' . $state['limit']);
        header('X-RateLimit-Remaining: ' . $state['remaining']);
        header('X-RateLimit-Reset: ' . $state['reset']);
        if ($state['retry'] > 0) {
            header('Retry-After: ' . $state['retry']);
            Response::error('rate_limited', 429);
            return false;
        }
        return true;
    }

    /** GET /openapi.json: the static document with servers[0].url set to BASE_PATH (never Host). */
    public function openApi(): void
    {
        $raw = $this->openApiPath !== '' ? @file_get_contents($this->openApiPath) : false;
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($doc)) {
            error_log('AgentNtfy: OpenAPI document missing or invalid at ' . $this->openApiPath);
            Response::error('internal_error', 500);
            return;
        }
        $base = rtrim($this->basePath, '/');
        $doc['servers'] = [['url' => $base === '' ? '/' : $base]];
        if ($this->allowAnonymous) {
            // Open topics: publish and poll need no credentials; list/delete stay admin-only.
            $open = [['/', 'post'], ['/{topic}', 'post'], ['/{topic}', 'put'], ['/{topic}/json', 'get'], ['/{topic}/raw', 'get']];
            foreach ($open as [$path, $method]) {
                if (isset($doc['paths'][$path][$method])) {
                    $doc['paths'][$path][$method]['security'] = [new \stdClass(), ['bearerAuth' => []], ['apiKeyAuth' => []]];
                }
            }
        }
        Response::json($doc);
    }

    public function health(): void
    {
        $writable = $this->repo->isWritable();
        Response::json([
            'status'           => $writable ? 'ok' : 'error',
            'storage_writable' => $writable,
        ], $writable ? 200 : 503);
    }

    public function listTopics(): void
    {
        Response::json(['topics' => $this->repo->listTopics()]);
    }

    /** POST|PUT /{topic} with a plain-text body; metadata from headers, then query params. */
    public function publishTopic(Request $request, string $topic, bool $isAdmin = false): void
    {
        if (!$this->allowWrite($isAdmin, $topic)) {
            return;
        }
        $body = $this->readBody($request);
        if ($body === null) {
            return;
        }
        if ($body === '') {
            Response::error('empty_message', 400);
            return;
        }

        $title = $request->header('title') ?? $request->header('x-title')
            ?? $request->query('title') ?? $request->query('t');
        $rawTags = $request->header('tags') ?? $request->header('x-tags')
            ?? $request->query('tags') ?? $request->query('ta');

        try {
            $priority = Message::resolvePriority([
                [$request->header('x-priority'), true],
                [$request->header('priority'), false],
                [$request->query('priority') ?? $request->query('p'), true],
            ]);
        } catch (InvalidPriorityException $e) {
            Response::error('invalid_priority', 400);
            return;
        }

        $this->store($topic, new Message($topic, $body, $title, $priority, Message::parseTagsFromString($rawTags)));
    }

    /** POST / with a JSON body: {"topic","message", optional "title","priority","tags"}. */
    public function publishJsonRoot(Request $request, bool $isAdmin = false): void
    {
        $raw = $this->readBody($request);
        if ($raw === null) {
            return;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)
            || !isset($data['topic'], $data['message'])
            || !is_string($data['topic'])
            || !is_string($data['message'])
            || $data['message'] === ''
        ) {
            Response::error('invalid_request', 400);
            return;
        }

        $topic = Router::validateTopic($data['topic']);
        if ($topic === null) {
            Response::error('invalid_topic', 400);
            return;
        }
        if (!$this->allowWrite($isAdmin, $topic)) {
            return;
        }

        try {
            $priority = Message::resolvePriority([
                [$data['priority'] ?? null, true],
                [$request->header('x-priority'), true],
                [$request->header('priority'), false],
            ]);
        } catch (InvalidPriorityException $e) {
            Response::error('invalid_priority', 400);
            return;
        }

        $tags = [];
        if (isset($data['tags']) && is_array($data['tags'])) {
            $tags = Message::sanitizeTags($data['tags']);
        } elseif (isset($data['tags']) && is_string($data['tags'])) {
            $tags = Message::parseTagsFromString($data['tags']);
        }
        $title = isset($data['title']) && is_string($data['title']) ? $data['title'] : null;

        $this->store($topic, new Message($topic, $data['message'], $title, $priority, $tags));
    }

    public function pollJson(Request $request, string $topic): void
    {
        Response::ndjson($this->repo->getMessages($topic, $request->query('since') ?? 'all', $this->parseFilters($request)));
    }

    public function pollRaw(Request $request, string $topic): void
    {
        $messages = $this->repo->getMessages($topic, $request->query('since') ?? 'all', $this->parseFilters($request));
        $out = '';
        foreach ($messages as $msg) {
            $out .= str_replace(["\r\n", "\r", "\n"], ' ', (string) ($msg['message'] ?? '')) . "\n";
        }
        Response::text($out);
    }

    public function deleteTopic(string $topic): void
    {
        if (!$this->repo->deleteTopic($topic)) {
            Response::error('topic_not_found', 404);
            return;
        }
        Response::json(['deleted' => $topic]);
    }

    /** Returns the body, or null after sending 413 when it exceeds MAX_BODY_BYTES. */
    private function readBody(Request $request): ?string
    {
        if ($request->isContentLengthTooLarge()) {
            Response::error('payload_too_large', 413);
            return null;
        }
        $body = $request->rawBody();
        if ($request->isContentLengthTooLarge()) {
            Response::error('payload_too_large', 413);
            return null;
        }
        return $body;
    }

    private function store(string $topic, Message $message): void
    {
        try {
            Response::json($this->repo->append($topic, $message));
        } catch (TopicLimitException $e) {
            Response::error('topic_limit_reached', 507);
        }
    }

    private function parseFilters(Request $request): array
    {
        $filters = ['tags' => [], 'priorities' => [], 'title' => null];

        $rawTags = $request->query('tags') ?? $request->query('ta');
        if ($rawTags !== null && trim($rawTags) !== '') {
            $filters['tags'] = Message::parseTagsFromString($rawTags);
        }

        $rawPriority = $request->query('priority') ?? $request->query('p');
        if ($rawPriority !== null && trim($rawPriority) !== '') {
            foreach (explode(',', $rawPriority) as $part) {
                $mapped = Message::mapPriorityValue($part);
                if ($mapped !== null) {
                    $filters['priorities'][] = $mapped;
                }
            }
            $filters['priorities'] = array_values(array_unique($filters['priorities']));
        }

        $rawTitle = $request->query('title') ?? $request->query('t');
        if ($rawTitle !== null && $rawTitle !== '') {
            $filters['title'] = $rawTitle;
        }

        return $filters;
    }
}
