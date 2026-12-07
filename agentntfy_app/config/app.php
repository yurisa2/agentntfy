<?php
declare(strict_types=1);

/*
 * Configuration precedence: defaults -> environment variables -> config/local.php.
 * Shared hosts running suPHP rarely expose environment variables, so production
 * secrets (API_TOKEN) belong in config/local.php (gitignored; see local.php.example).
 */
return (static function (): array {
    $detectedBase = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    if ($detectedBase === '.' || $detectedBase === '/') {
        $detectedBase = '';
    }

    $config = [
        'STORAGE_PATH'           => dirname(__DIR__) . '/storage',
        'BASE_PATH'              => $detectedBase,
        'MAX_TOPICS'             => 100,
        'MAX_MESSAGES_PER_TOPIC' => 500,
        'MAX_BODY_BYTES'         => 65536,
        'API_TOKEN'              => '',
        'ALLOW_ANONYMOUS'        => false,
    ];

    foreach (array_keys($config) as $key) {
        $value = getenv($key);
        if ($value !== false) {
            $config[$key] = $value;
        }
    }

    $localFile = getenv('AGENTNTFY_LOCAL_CONFIG') ?: __DIR__ . '/local.php';
    if (is_file($localFile)) {
        $local = require $localFile;
        if (is_array($local)) {
            $config = array_merge($config, array_intersect_key($local, $config));
        }
    }

    $toBool = static function ($value): bool {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    };

    return [
        'STORAGE_PATH'           => rtrim((string) $config['STORAGE_PATH'], '/'),
        'BASE_PATH'              => rtrim((string) $config['BASE_PATH'], '/'),
        'MAX_TOPICS'             => max(1, (int) $config['MAX_TOPICS']),
        'MAX_MESSAGES_PER_TOPIC' => max(1, (int) $config['MAX_MESSAGES_PER_TOPIC']),
        'MAX_BODY_BYTES'         => max(1, (int) $config['MAX_BODY_BYTES']),
        'API_TOKEN'              => trim((string) $config['API_TOKEN']),
        'ALLOW_ANONYMOUS'        => $toBool($config['ALLOW_ANONYMOUS']),
    ];
})();
