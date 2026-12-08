<?php
declare(strict_types=1);

namespace AgentNtfy\Controllers;

use AgentNtfy\Core\Auth;
use AgentNtfy\Core\Request;
use AgentNtfy\Core\Response;
use AgentNtfy\Core\Router;
use AgentNtfy\Core\WriteLimits;
use AgentNtfy\Deploy\Swapper;
use AgentNtfy\Models\InvalidParameterException;
use AgentNtfy\Models\InvalidPriorityException;
use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\TopicLimitException;
use AgentNtfy\Repositories\TopicRepositoryInterface;

/** ntfy-compatible publish/poll API plus health, delete, topic listing and the OpenAPI document. */
class MessageController
{
    /** Routes whose security becomes optional in the served document when ALLOW_ANONYMOUS is on. */
    private const OPEN_OPERATIONS = [
        ['/', 'post'], ['/{topic}', 'post'], ['/{topic}', 'put'], ['/{topic}/json', 'get'], ['/{topic}/raw', 'get'],
        ['/{topic}/claim/{id}', 'post'], ['/{topic}/state', 'get'], ['/{topic}/state', 'put'],
        ['/{topic}/presence', 'get'], ['/{topic}/presence', 'put'], ['/api/tokens', 'post'],
    ];

    private TopicRepositoryInterface $repo;
    private string $basePath;
    private string $openApiPath;
    private ?WriteLimits $writeLimits;
    private bool $allowAnonymous;
    private int $maxMessages;
    private string $deployStateFile;

    public function __construct(
        TopicRepositoryInterface $repo,
        string $basePath = '',
        string $openApiPath = '',
        ?WriteLimits $writeLimits = null,
        bool $allowAnonymous = false,
        int $maxMessages = 500,
        string $deployStateFile = ''
    ) {
        $this->repo = $repo;
        $this->basePath = $basePath;
        $this->openApiPath = $openApiPath;
        $this->writeLimits = $writeLimits;
        $this->allowAnonymous = $allowAnonymous;
        $this->maxMessages = max(1, $maxMessages);
        $this->deployStateFile = $deployStateFile;
    }

    private function allowWrite(bool $isAdmin, string $topic): bool
    {
        return $this->writeLimits === null || $this->writeLimits->allow($isAdmin, $topic);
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
            // Open topics: no credentials needed (unless the topic is claimed); list/delete stay admin-only.
            foreach (self::OPEN_OPERATIONS as [$path, $method]) {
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
        $current = $this->deployStateFile !== '' ? Swapper::readCurrent($this->deployStateFile) : null;
        Response::json([
            'status'           => $writable ? 'ok' : 'error',
            'storage_writable' => $writable,
            'version'          => $current['sha'] ?? 'unknown',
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

        try {
            $extra = [
                'sender'          => Message::validateName($request->header('x-sender') ?? $request->query('sender')),
                'reply_to'        => Message::validateReplyTo($request->header('x-reply-to') ?? $request->query('reply_to')),
                'sequence_id'     => Message::validateSequenceId($request->header('x-sequence-id') ?? $request->query('sequence_id')),
                'idempotency_key' => Message::validateIdempotencyKey($request->header('x-idempotency-key')),
                'data'            => Message::dataFromJson($request->header('x-data')),
            ];
        } catch (InvalidParameterException $e) {
            Response::error('invalid_parameter', 400);
            return;
        }

        $this->store($topic, new Message($topic, $body, $title, $priority, Message::parseTagsFromString($rawTags), null, null, $extra));
    }

    /**
     * POST / with a JSON body: {"topic","message", optional "title","priority","tags",
     * "sender","reply_to","sequence_id","idempotency_key","data"}. $authorize(topics)
     * runs once the topic is known and returns the caller, or null after answering.
     */
    public function publishJsonRoot(Request $request, callable $authorize): void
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
        $caller = $authorize([$topic]);
        if ($caller === null) {
            return;
        }
        if (!$this->allowWrite($caller['kind'] === Auth::ADMIN, $topic)) {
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

        try {
            $object = json_decode($raw);
            $extra = [
                'sender'          => Message::validateName(self::jsonString($data, 'sender') ?? $request->header('x-sender')),
                'reply_to'        => Message::validateReplyTo(self::jsonString($data, 'reply_to') ?? $request->header('x-reply-to')),
                'sequence_id'     => Message::validateSequenceId(self::jsonString($data, 'sequence_id') ?? $request->header('x-sequence-id')),
                'idempotency_key' => Message::validateIdempotencyKey(self::jsonString($data, 'idempotency_key') ?? $request->header('x-idempotency-key')),
                'data'            => $object instanceof \stdClass && property_exists($object, 'data') && $object->data !== null
                    ? Message::normalizeData($object->data)
                    : Message::dataFromJson($request->header('x-data')),
            ];
        } catch (InvalidParameterException $e) {
            Response::error('invalid_parameter', 400);
            return;
        }

        $this->store($topic, new Message($topic, $data['message'], $title, $priority, $tags, null, null, $extra));
    }

    /** A JSON string field, null when absent; any non-string value is invalid. */
    private static function jsonString(array $data, string $field): ?string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return null;
        }
        if (!is_string($data[$field])) {
            throw new InvalidParameterException($field . ' must be a string');
        }
        return $data[$field];
    }

    /** @param array<int, string> $topics */
    public function pollJson(Request $request, array $topics): void
    {
        $messages = $this->poll($request, $topics);
        if ($messages !== null) {
            Response::ndjson($messages);
        }
    }

    /** @param array<int, string> $topics */
    public function pollRaw(Request $request, array $topics): void
    {
        $messages = $this->poll($request, $topics);
        if ($messages === null) {
            return;
        }
        $out = '';
        foreach ($messages as $msg) {
            $out .= str_replace(["\r\n", "\r", "\n"], ' ', (string) ($msg['message'] ?? '')) . "\n";
        }
        Response::text($out);
    }

    /**
     * Messages for a poll, or null after sending 400 for a bad limit, order or before.
     * Sends X-Next-Before when limit left older matching messages out.
     */
    private function poll(Request $request, array $topics): ?array
    {
        $limit = null;
        $rawLimit = $request->query('limit');
        if ($rawLimit !== null) {
            $limit = ctype_digit($rawLimit) && strlen($rawLimit) <= 6 ? (int) $rawLimit : 0;
            if ($limit < 1 || $limit > $this->maxMessages) {
                Response::error('invalid_parameter', 400);
                return null;
            }
        }
        $order = $request->query('order') ?? 'asc';
        $before = $request->query('before');
        if (($order !== 'asc' && $order !== 'desc')
            || ($before !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $before) !== 1)) {
            Response::error('invalid_parameter', 400);
            return null;
        }
        $page = $this->repo->getMessagePage($topics, $request->query('since') ?? 'all', $this->parseFilters($request), $limit, $before, $order === 'desc');
        if ($page['next_before'] !== null) {
            header('X-Next-Before: ' . $page['next_before']);
        }
        return $page['messages'];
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
        $filters = ['tags' => [], 'priorities' => [], 'title' => null, 'sender' => null, 'reply_to' => null];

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
        foreach (['sender', 'reply_to'] as $field) {
            $value = $request->query($field);
            if ($value !== null && trim($value) !== '') {
                $filters[$field] = trim($value);
            }
        }

        return $filters;
    }
}
