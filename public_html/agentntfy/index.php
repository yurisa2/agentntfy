<?php
declare(strict_types=1);

// Front controller. Everything private lives two levels up, outside public_html.
header_remove('X-Powered-By');
// suPHP often runs with umask 000; keep storage files private to the owner (640/750).
umask(0027);

$appRoot = dirname(__DIR__, 2) . '/agentntfy_app';
require $appRoot . '/src/autoload.php';
$config = require $appRoot . '/config/app.php';

// Dedicated error log inside private storage (the host's error_log is unset).
$logsDir = $config['STORAGE_PATH'] . '/logs';
if (is_dir($logsDir) && is_writable($logsDir)) {
    ini_set('error_log', $logsDir . '/php-error.log');
}

set_exception_handler(static function (\Throwable $e): void {
    error_log('[AgentNtfy] Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        \AgentNtfy\Core\Response::error('internal_error', 500);
    }
});

$request = new \AgentNtfy\Core\Request($config['BASE_PATH'], $config['MAX_BODY_BYTES']);
$tokens = new \AgentNtfy\Repositories\JsonTokenRepository($config['STORAGE_PATH'], $config['MAX_TOKENS']);
$auth = new \AgentNtfy\Core\Auth($config['API_TOKEN'], $config['ALLOW_ANONYMOUS'], $tokens);
$repo = new \AgentNtfy\Repositories\JsonTopicRepository(
    $config['STORAGE_PATH'],
    $config['MAX_TOPICS'],
    $config['MAX_MESSAGES_PER_TOPIC'],
    $config['MESSAGE_TTL']
);

$rateDir = $config['STORAGE_PATH'] . '/ratelimit';
$clientIp = \AgentNtfy\Core\ClientIp::resolve($_SERVER, $config['TRUSTED_PROXIES'], $config['CLIENT_IP_HEADER']);
$writeLimits = new \AgentNtfy\Core\WriteLimits(
    new \AgentNtfy\Core\RateLimiter($rateDir, $config['WRITE_LIMIT_BURST'], $config['WRITE_LIMIT_REFILL_SECONDS']),
    new \AgentNtfy\Core\RateLimiter($rateDir, $config['TOPIC_LIMIT_BURST'], $config['TOPIC_LIMIT_REFILL_SECONDS']),
    $clientIp
);

$router = new \AgentNtfy\Core\Router(
    $auth,
    new \AgentNtfy\Controllers\MessageController(
        $repo,
        $config['BASE_PATH'],
        $appRoot . '/openapi/openapi.json',
        $writeLimits,
        $config['ALLOW_ANONYMOUS'],
        $config['MAX_MESSAGES_PER_TOPIC']
    ),
    new \AgentNtfy\Controllers\UiController($config['BASE_PATH'], $appRoot . '/src/Views', __DIR__ . '/assets'),
    new \AgentNtfy\Controllers\CoordinationController(
        $repo,
        $tokens,
        $writeLimits,
        new \AgentNtfy\Core\RateLimiter($rateDir, $config['TOKEN_ISSUE_BURST'], $config['TOKEN_ISSUE_REFILL_SECONDS']),
        $clientIp,
        $config['ALLOW_ANONYMOUS'],
        $config['PRESENCE_TTL']
    )
);
$router->dispatch($request);
