<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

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
    ];

    private Auth $auth;
    private MessageController $messages;
    private UiController $ui;

    public function __construct(Auth $auth, MessageController $messages, UiController $ui)
    {
        $this->auth = $auth;
        $this->messages = $messages;
        $this->ui = $ui;
    }

    public function dispatch(Request $request): void
    {
        // HEAD mirrors GET: same handler, status and headers. Apache drops the
        // body for HEAD requests, so no controller needs to know about it.
        $method = $request->method() === 'HEAD' ? 'GET' : $request->method();
        $path = $request->path();

        // Unauthenticated health check
        if ($path === '/health' && $method === 'GET') {
            $this->messages->health();
            return;
        }

        // Unauthenticated OpenAPI document
        if ($path === '/openapi.json' && $method === 'GET') {
            $this->messages->openApi();
            return;
        }

        // Root routes (subpath root normalized to '/')
        if ($path === '/') {
            if ($method === 'GET') {
                $this->ui->dashboard($request);
                return;
            }
            if ($method === 'POST') {
                $caller = $this->auth->allowPublishPoll($request);
                if ($caller === null) {
                    return;
                }
                $this->messages->publishJsonRoot($request, $caller === Auth::ADMIN);
                return;
            }
            Response::error('method_not_allowed', 405);
            return;
        }

        // Topic discovery API
        if ($path === '/api/topics' && $method === 'GET') {
            if (!$this->auth->allowAdmin($request)) {
                return;
            }
            $this->messages->listTopics();
            return;
        }

        // Reject raw path traversal indicators before splitting
        if (strpos($path, '..') !== false || strpos($path, '\\') !== false) {
            Response::error('invalid_topic', 400);
            return;
        }

        $segments = explode('/', ltrim($path, '/'));
        $rawTopic = rawurldecode($segments[0]);
        $topic = self::validateTopic($rawTopic);

        if ($topic === null) {
            Response::error('invalid_topic', 400);
            return;
        }

        // Single-segment topic routes: /{topic}
        if (count($segments) === 1) {
            if ($method === 'GET') {
                $this->ui->showTopic($request, $topic);
                return;
            }
            if ($method === 'POST' || $method === 'PUT') {
                $caller = $this->auth->allowPublishPoll($request);
                if ($caller === null) {
                    return;
                }
                $this->messages->publishTopic($request, $topic, $caller === Auth::ADMIN);
                return;
            }
            if ($method === 'DELETE') {
                if (!$this->auth->allowAdmin($request)) {
                    return;
                }
                $this->messages->deleteTopic($topic);
                return;
            }
            Response::error('method_not_allowed', 405);
            return;
        }

        // Two-segment topic poll routes: /{topic}/json and /{topic}/raw
        if (count($segments) === 2 && $method === 'GET') {
            $format = strtolower($segments[1]);
            if ($format === 'json') {
                if ($this->auth->allowPublishPoll($request) === null) {
                    return;
                }
                $this->messages->pollJson($request, $topic);
                return;
            }
            if ($format === 'raw') {
                if ($this->auth->allowPublishPoll($request) === null) {
                    return;
                }
                $this->messages->pollRaw($request, $topic);
                return;
            }
        }

        Response::error('not_found', 404);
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
