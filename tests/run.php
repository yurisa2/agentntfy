<?php
declare(strict_types=1);

/*
 * Dependency-free unit test runner (PHP 8.0).
 * Each tests/unit/*Test.php returns an array of 'test name' => callable.
 * Usage (inside the app container): php /var/www/tests/run.php [filter]
 */

$appRoot = getenv('APP_ROOT') ?: dirname(__DIR__) . '/agentntfy_app';
if (!is_dir($appRoot)) {
    $appRoot = '/var/www/agentntfy_app';
}
require $appRoot . '/src/autoload.php';
define('APP_ROOT', $appRoot);

final class AssertionFailed extends \Exception
{
}

function fail(string $message): void
{
    throw new AssertionFailed($message);
}

/** @param mixed $expected @param mixed $actual */
function assert_same($expected, $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        fail(($message !== '' ? $message . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** @param mixed $actual */
function assert_true($actual, string $message = 'expected true'): void
{
    if ($actual !== true) {
        fail($message . ' (got ' . var_export($actual, true) . ')');
    }
}

function assert_throws(string $class, callable $fn, string $message = ''): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        fail(($message !== '' ? $message . ': ' : '') . 'expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
    }
    fail(($message !== '' ? $message . ': ' : '') . 'expected ' . $class . ' to be thrown');
    throw new \LogicException('unreachable');
}

/** Creates an isolated storage directory with topics/locks/corrupt/logs. */
function tmp_storage(): string
{
    $dir = sys_get_temp_dir() . '/agentntfy-test-' . bin2hex(random_bytes(6));
    foreach (['topics', 'locks', 'corrupt', 'logs'] as $sub) {
        mkdir($dir . '/' . $sub, 0777, true);
    }
    return $dir;
}

function rm_tree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? rm_tree($path) : unlink($path);
    }
    rmdir($dir);
}

/**
 * Dispatches one request through the real Router (fresh storage per call unless
 * $storage is given) and returns ['status' => int, 'body' => string].
 * Header values are not observable in the CLI SAPI; status and body are.
 */
function dispatch_request(string $method, string $uri, array $headers = [], array $opts = []): array
{
    $storage = $opts['storage'] ?? tmp_storage();
    $basePath = $opts['base_path'] ?? '/agentntfy';
    $token = $opts['token'] ?? 'unit-token';

    $saved = $_SERVER;
    $savedGet = $_GET;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    foreach ($headers as $name => $value) {
        $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);

    $anonymous = (bool) ($opts['anonymous'] ?? false);
    $clientIp = (string) ($opts['client_ip'] ?? '127.0.0.1');
    $repo = $opts['repo'] ?? new \AgentNtfy\Repositories\JsonTopicRepository($storage, 100, $opts['max_messages'] ?? 500);
    $tokens = new \AgentNtfy\Repositories\JsonTokenRepository($storage, $opts['max_tokens'] ?? 1000);
    $writeLimits = new \AgentNtfy\Core\WriteLimits($opts['limiter'] ?? null, $opts['topic_limiter'] ?? null, $clientIp);
    $router = new \AgentNtfy\Core\Router(
        new \AgentNtfy\Core\Auth($token, $anonymous, $tokens),
        new \AgentNtfy\Controllers\MessageController($repo, $basePath, APP_ROOT . '/openapi/openapi.json', $writeLimits, $anonymous, $opts['max_messages'] ?? 500, $opts['deploy_state'] ?? ''),
        new \AgentNtfy\Controllers\UiController($basePath, APP_ROOT . '/src/Views', $opts['assets_dir'] ?? null),
        new \AgentNtfy\Controllers\CoordinationController($repo, $tokens, $writeLimits, $opts['token_limiter'] ?? null, $clientIp, $anonymous, $opts['presence_ttl'] ?? 300),
        $opts['deploy'] ?? null
    );

    $bodyFile = null;
    if (isset($opts['body'])) {
        $bodyFile = tempnam(sys_get_temp_dir(), 'agentntfy-body');
        file_put_contents($bodyFile, (string) $opts['body']);
    }

    http_response_code(200);
    ob_start();
    try {
        $router->dispatch(new \AgentNtfy\Core\Request($basePath, 65536, $bodyFile ?? 'php://input'));
    } finally {
        if ($bodyFile !== null) {
            @unlink($bodyFile);
        }
        $body = (string) ob_get_clean();
        $status = (int) http_response_code();
        $_SERVER = $saved;
        $_GET = $savedGet;
        if (!isset($opts['storage'])) {
            rm_tree($storage);
        }
    }
    return ['status' => $status, 'body' => $body];
}

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/unit/*Test.php') ?: [];
sort($files);
ini_set('error_log', sys_get_temp_dir() . '/agentntfy-test-errors.log');

$passed = 0;
$failed = 0;
foreach ($files as $file) {
    $suite = basename($file, '.php');
    $tests = require $file;
    foreach ($tests as $name => $test) {
        $label = $suite . ' :: ' . $name;
        if ($filter !== '' && stripos($label, $filter) === false) {
            continue;
        }
        try {
            $test();
            $passed++;
            echo "  ok   {$label}\n";
        } catch (\Throwable $e) {
            $failed++;
            echo "  FAIL {$label}\n       " . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
    }
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
