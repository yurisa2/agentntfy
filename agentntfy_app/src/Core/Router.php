<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

use AgentNtfy\Controllers\CoordinationController;
use AgentNtfy\Controllers\DeployController;
use AgentNtfy\Controllers\MessageController;
use AgentNtfy\Controllers\UiController;

class Router
{
    private const RESERVED = [
        'api',
        'assets',
        'health',
        'index.php',
        'favicon.ico',
        'robots.txt',
        'llms.txt',
    ];
    public const MAX_POLL_TOPICS = 10;

    private Auth $auth;
    private MessageController $messages;
    private UiController $ui;
    private ?CoordinationController $coordination;
    private ?DeployController $deploy;

    public function __construct(
        Auth $auth,
        MessageController $messages,
        UiController $ui,
        ?CoordinationController $coordination = null,
        ?DeployController $deploy = null
    ) {
        $this->auth = $auth;
        $this->messages = $messages;
        $this->ui = $ui;
        $this->coordination = $coordination;
        $this->deploy = $deploy;
    }

    public function dispatch(Request $request): void
    {
        // HEAD mirrors GET: same handler, status and headers. Apache drops the
        // body for HEAD requests, so no controller needs to know about it.
        $method = $request->method() === 'HEAD' ? 'GET' : $request->method();
        $path = $request->path();

        // Unauthenticated documents
        if ($method === 'GET') {
            if ($path === '/health') {
                $this->messages->health();
                return;
            }
            if ($path === '/openapi.json') {
                $this->messages->openApi();
                return;
            }
            if ($path === '/llms.txt') {
                $this->ui->llms($request);
                return;
            }
        }

        // Root routes (subpath root normalized to '/')
        if ($path === '/') {
            if ($method === 'GET') {
                $this->ui->dashboard($request);
                return;
            }
            if ($method === 'POST') {
                if ($this->auth->allowSomeTopic($request) === null) {
                    return;
                }
                $this->messages->publishJsonRoot($request, function (array $topics) use ($request): ?array {
                    return $this->auth->allowTopics($request, $topics);
                });
                return;
            }
            Response::error('method_not_allowed', 405);
            return;
        }

        if (strpos($path, '/api/') === 0) {
            $this->dispatchApi($request, $method, $path);
            return;
        }

        // Reject raw path traversal indicators before splitting
        if (strpos($path, '..') !== false || strpos($path, '\\') !== false) {
            Response::error('invalid_topic', 400);
            return;
        }

        $segments = explode('/', ltrim($path, '/'));
        $topics = self::parseTopicList(rawurldecode($segments[0]));
        if ($topics === 'too_many_topics' || $topics === 'invalid_topic') {
            Response::error($topics, 400);
            return;
        }
        $multi = count($topics) > 1;
        $topic = $topics[0];
        $count = count($segments);
        $action = $count >= 2 ? strtolower($segments[1]) : '';

        // Several topics are only allowed for the two poll formats.
        if ($multi && !($count === 2 && $method === 'GET' && ($action === 'json' || $action === 'raw'))) {
            Response::error('invalid_topic', 400);
            return;
        }

        // Single-segment topic routes: /{topic}
        if ($count === 1) {
            if ($method === 'GET') {
                $this->ui->showTopic($request, $topic);
                return;
            }
            if ($method === 'POST' || $method === 'PUT') {
                $caller = $this->auth->allowTopics($request, [$topic]);
                if ($caller !== null) {
                    $this->messages->publishTopic($request, $topic, $caller['kind'] === Auth::ADMIN);
                }
                return;
            }
            if ($method === 'DELETE') {
                if ($this->auth->allowAdmin($request)) {
                    $this->messages->deleteTopic($topic);
                }
                return;
            }
            Response::error('method_not_allowed', 405);
            return;
        }

        if ($count === 2 && ($action === 'json' || $action === 'raw')) {
            if ($method !== 'GET') {
                Response::error('method_not_allowed', 405);
                return;
            }
            if ($this->auth->allowTopics($request, $topics) === null) {
                return;
            }
            $action === 'json' ? $this->messages->pollJson($request, $topics) : $this->messages->pollRaw($request, $topics);
            return;
        }

        if ($this->coordination !== null && $count === 2 && ($action === 'state' || $action === 'presence')) {
            if ($method !== 'GET' && $method !== 'PUT') {
                Response::error('method_not_allowed', 405);
                return;
            }
            $caller = $this->auth->allowTopics($request, [$topic]);
            if ($caller === null) {
                return;
            }
            $isAdmin = $caller['kind'] === Auth::ADMIN;
            if ($action === 'state') {
                $method === 'GET' ? $this->coordination->getState($topic) : $this->coordination->putState($request, $topic, $isAdmin);
            } else {
                $method === 'GET' ? $this->coordination->getPresence($topic) : $this->coordination->putPresence($request, $topic, $isAdmin);
            }
            return;
        }

        if ($this->coordination !== null && $count === 3 && $action === 'claim') {
            if ($method !== 'POST') {
                Response::error('method_not_allowed', 405);
                return;
            }
            $id = rawurldecode($segments[2]);
            if (preg_match('/^[0-9A-Za-z]{1,64}$/', $id) !== 1) {
                Response::error('invalid_parameter', 400);
                return;
            }
            $caller = $this->auth->allowTopics($request, [$topic]);
            if ($caller !== null) {
                $this->coordination->claim($request, $topic, $id, $caller['kind'] === Auth::ADMIN);
            }
            return;
        }

        Response::error('not_found', 404);
    }

    /** /api/topics (admin), /api/tokens and /api/tokens/{id} (topic tokens), /api/deploy (signed). */
    private function dispatchApi(Request $request, string $method, string $path): void
    {
        // Without DEPLOY_SECRET there is no deploy controller: the path is an unknown route (404).
        if ($path === '/api/deploy' && $this->deploy !== null) {
            $this->deploy->route($request, $method);
            return;
        }

        if ($path === '/api/topics') {
            if ($method !== 'GET') {
                Response::error('method_not_allowed', 405);
                return;
            }
            if ($this->auth->allowAdmin($request)) {
                $this->messages->listTopics();
            }
            return;
        }

        if ($this->coordination !== null && ($path === '/api/tokens' || strpos($path, '/api/tokens/') === 0)) {
            $id = $path === '/api/tokens' ? null : rawurldecode(substr($path, strlen('/api/tokens/')));
            $expected = $id === null ? 'POST' : 'DELETE';
            if ($method !== $expected) {
                Response::error('method_not_allowed', 405);
                return;
            }
            $caller = $this->auth->caller($request);
            if ($caller['kind'] === Auth::INVALID) {
                $this->auth->unauthorized();
                return;
            }
            if ($id === null) {
                $this->coordination->issueToken($request, $caller);
                return;
            }
            if ($caller['kind'] === Auth::ANONYMOUS) {
                $this->auth->unauthorized();
                return;
            }
            if (preg_match('/^tok_[0-9A-Za-z]{1,64}$/', $id) !== 1) {
                Response::error('token_not_found', 404);
                return;
            }
            $this->coordination->revokeToken($id, $caller);
            return;
        }

        Response::error('not_found', 404);
    }

    /**
     * Comma-separated topic list from the first path segment (one topic is the usual
     * case). Returns the validated, de-duplicated names, or an error code.
     *
     * @return array<int, string>|string
     */
    private static function parseTopicList(string $raw)
    {
        $topics = [];
        foreach (explode(',', $raw) as $part) {
            $topic = self::validateTopic($part);
            if ($topic === null) {
                return 'invalid_topic';
            }
            if (!in_array($topic, $topics, true)) {
                $topics[] = $topic;
            }
        }
        // Duplicates do not count (Apache already caps the segment at 255 bytes).
        return count($topics) > self::MAX_POLL_TOPICS ? 'too_many_topics' : $topics;
    }

    /**
     * Lowercases and validates a topic name; returns null when invalid or reserved.
     * Shared by path routes and the JSON publish body (POST /).
     */
    public static function validateTopic(string $raw): ?string
    {
        if (strpos($raw, '..') !== false || strpos($raw, '/') !== false || strpos($raw, '\\') !== false) {
            return null;
        }
        $normalized = strtolower(trim($raw));
        if ($normalized === '' || in_array($normalized, self::RESERVED, true)) {
            return null;
        }
        if (preg_match('/^[a-z0-9_-]{1,64}$/', $normalized) !== 1) {
            return null;
        }
        return $normalized;
    }
}
