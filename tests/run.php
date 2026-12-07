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
