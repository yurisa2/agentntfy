<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

class Response
{
    private const JSON_FLAGS = JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public static function sendNoCacheHeaders(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('X-Content-Type-Options: nosniff');
    }

    public static function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        self::sendNoCacheHeaders();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, self::JSON_FLAGS) . "\n";
    }

    public static function ndjson(array $items, int $status = 200): void
    {
        http_response_code($status);
        self::sendNoCacheHeaders();
        header('Content-Type: application/x-ndjson; charset=utf-8');
        foreach ($items as $item) {
            echo json_encode($item, self::JSON_FLAGS) . "\n";
        }
    }

    public static function text(string $body, int $status = 200): void
    {
        http_response_code($status);
        self::sendNoCacheHeaders();
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
    }

    public static function html(string $html, int $status = 200): void
    {
        http_response_code($status);
        self::sendNoCacheHeaders();
        header("Content-Security-Policy: default-src 'self'; script-src 'self'");
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
    }

    /** Errors are always exactly {"error":"<code>"}. */
    public static function error(string $code, int $status = 400): void
    {
        self::json(['error' => $code], $status);
    }
}
