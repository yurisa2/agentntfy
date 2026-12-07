<?php
declare(strict_types=1);

// Front controller. Everything private lives two levels up, outside public_html.
header_remove('X-Powered-By');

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
$auth = new \AgentNtfy\Core\Auth($config['API_TOKEN'], $config['ALLOW_ANONYMOUS']);
$repo = new \AgentNtfy\Repositories\JsonTopicRepository(
    $config['STORAGE_PATH'],
    $config['MAX_TOPICS'],
    $config['MAX_MESSAGES_PER_TOPIC']
);

$router = new \AgentNtfy\Core\Router(
    $auth,
    new \AgentNtfy\Controllers\MessageController($repo, $config['BASE_PATH'], $appRoot . '/openapi/openapi.json'),
    new \AgentNtfy\Controllers\UiController($config['BASE_PATH'], $appRoot . '/src/Views')
);
$router->dispatch($request);
