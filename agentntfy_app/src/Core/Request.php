<?php
declare(strict_types=1);

namespace AgentNtfy\Core;

class Request
{
    private string $method;
    private string $path;
    private array $headers;
    private array $query;
    private int $maxBodyBytes;
    private ?string $rawBody = null;
    private bool $bodyTooLarge = false;
    private string $inputStream;

    /** $inputStream is php://input in production; tests pass a file path instead. */
    public function __construct(string $basePath = '', int $maxBodyBytes = 65536, string $inputStream = 'php://input')
    {
        $this->inputStream = $inputStream;
        $this->method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->maxBodyBytes = $maxBodyBytes;
        $this->query = $_GET;
        $this->headers = $this->extractHeadersFromServer();
        $this->path = $this->normalizePath((string) ($_SERVER['REQUEST_URI'] ?? '/'), $basePath);
    }

    private function extractHeadersFromServer(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (strpos($key, 'HTTP_') === 0) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            } elseif ($key === 'REDIRECT_HTTP_AUTHORIZATION' && !isset($headers['authorization'])) {
                $headers['authorization'] = $value;
            }
        }
        return $headers;
    }

    private function normalizePath(string $requestUri, string $basePath): string
    {
        $uriPath = (string) (parse_url($requestUri, PHP_URL_PATH) ?? '/');
        $basePath = rtrim($basePath, '/');

        if ($basePath !== '' && strpos($uriPath, $basePath) === 0) {
            $after = substr($uriPath, strlen($basePath));
            if ($after === '' || $after === false || $after[0] === '/') {
                $uriPath = ($after === '' || $after === false) ? '/' : $after;
            }
        }

        if ($uriPath === '') {
            return '/';
        }

        if ($uriPath !== '/' && substr($uriPath, -1) === '/') {
            $uriPath = rtrim($uriPath, '/');
        }

        return $uriPath;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $key = strtolower($name);
        return $this->headers[$key] ?? $default;
    }

    public function query(string $name, ?string $default = null): ?string
    {
        if (!isset($this->query[$name]) || is_array($this->query[$name])) {
            return $default;
        }
        return (string) $this->query[$name];
    }

    public function isContentLengthTooLarge(): bool
    {
        $cl = $this->header('content-length');
        if ($cl !== null && ctype_digit(trim($cl))) {
            return ((int) trim($cl)) > $this->maxBodyBytes;
        }
        return $this->bodyTooLarge;
    }

    public function rawBody(): string
    {
        if ($this->rawBody !== null) {
            return $this->rawBody;
        }
        if ($this->isContentLengthTooLarge()) {
            $this->bodyTooLarge = true;
            $this->rawBody = '';
            return '';
        }

        $stream = @fopen($this->inputStream, 'rb');
        if ($stream === false) {
            $this->rawBody = '';
            return '';
        }

        $data = stream_get_contents($stream, $this->maxBodyBytes + 1);
        fclose($stream);

        if ($data === false) {
            $this->rawBody = '';
            return '';
        }

        if (strlen($data) > $this->maxBodyBytes) {
            $this->bodyTooLarge = true;
            $this->rawBody = '';
            return '';
        }

        $this->rawBody = $data;
        return $this->rawBody;
    }

    public function jsonBody(): ?array
    {
        $raw = $this->rawBody();
        if ($raw === '' || $this->bodyTooLarge) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function schemeAndHost(): string
    {
        $proto = 'http';
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO']);
            $proto = strtolower(trim($parts[0])) === 'https' ? 'https' : 'http';
        } elseif (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            $proto = 'https';
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $proto . '://' . $host;
    }
}
