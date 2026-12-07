<?php
declare(strict_types=1);

$load = static function (array $env, ?array $local = null): array {
    $keys = ['STORAGE_PATH', 'BASE_PATH', 'MAX_TOPICS', 'MAX_MESSAGES_PER_TOPIC', 'MAX_BODY_BYTES', 'API_TOKEN', 'ALLOW_ANONYMOUS', 'AGENTNTFY_LOCAL_CONFIG'];
    $saved = [];
    foreach ($keys as $k) {
        $saved[$k] = getenv($k);
        putenv($k);
    }
    $localFile = null;
    if ($local !== null) {
        $localFile = sys_get_temp_dir() . '/agentntfy-local-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($localFile, '<?php return ' . var_export($local, true) . ';');
        $env['AGENTNTFY_LOCAL_CONFIG'] = $localFile;
    } else {
        $env['AGENTNTFY_LOCAL_CONFIG'] = '/nonexistent/local.php';
    }
    foreach ($env as $k => $v) {
        putenv($k . '=' . $v);
    }
    $savedScript = $_SERVER['SCRIPT_NAME'] ?? null;
    $_SERVER['SCRIPT_NAME'] = '/agentntfy/index.php';
    try {
        return require APP_ROOT . '/config/app.php';
    } finally {
        $_SERVER['SCRIPT_NAME'] = $savedScript;
        foreach ($keys as $k) {
            putenv($saved[$k] === false ? $k : $k . '=' . $saved[$k]);
        }
        if ($localFile !== null) {
            unlink($localFile);
        }
    }
};

return [
    'defaults' => function () use ($load): void {
        $c = $load([]);
        assert_same(100, $c['MAX_TOPICS']);
        assert_same(500, $c['MAX_MESSAGES_PER_TOPIC']);
        assert_same(65536, $c['MAX_BODY_BYTES']);
        assert_same(false, $c['ALLOW_ANONYMOUS']);
        assert_same('', $c['API_TOKEN']);
        assert_same('/agentntfy', $c['BASE_PATH'], 'BASE_PATH auto-detected from SCRIPT_NAME');
    },
    'environment overrides defaults' => function () use ($load): void {
        $c = $load(['API_TOKEN' => 'env-token', 'ALLOW_ANONYMOUS' => 'true', 'BASE_PATH' => '/x/', 'MAX_TOPICS' => '7']);
        assert_same('env-token', $c['API_TOKEN']);
        assert_same(true, $c['ALLOW_ANONYMOUS']);
        assert_same('/x', $c['BASE_PATH']);
        assert_same(7, $c['MAX_TOPICS']);
    },
    'local.php overrides environment' => function () use ($load): void {
        $c = $load(['API_TOKEN' => 'env-token'], ['API_TOKEN' => 'local-token', 'MAX_MESSAGES_PER_TOPIC' => 3, 'UNKNOWN_KEY' => 1]);
        assert_same('local-token', $c['API_TOKEN']);
        assert_same(3, $c['MAX_MESSAGES_PER_TOPIC']);
        assert_true(!array_key_exists('UNKNOWN_KEY', $c), 'unknown keys ignored');
    },
];
