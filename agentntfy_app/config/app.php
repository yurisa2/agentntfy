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
        // Rate limiting (topic-access / abuse-limits)
        'TRUSTED_PROXIES'        => '',   // comma-separated CIDRs, e.g. Cloudflare ranges
        'CLIENT_IP_HEADER'       => '',   // e.g. CF-Connecting-IP; used only from TRUSTED_PROXIES
        'WRITE_LIMIT_BURST'      => 1000, // generous: no daily cap, unlike ntfy.sh
        'WRITE_LIMIT_REFILL_SECONDS' => 0.1, // 10 publishes/s per client IP and topic
        'TOPIC_LIMIT_BURST'      => 5000, // per-topic ceiling shared by all clients (forged IPs can't dodge it)
        'TOPIC_LIMIT_REFILL_SECONDS' => 0.02, // 50 publishes/s per topic
        'MESSAGE_TTL'            => 0,    // seconds; 0 keeps messages until evicted by MAX_MESSAGES_PER_TOPIC
        'PRESENCE_TTL'           => 300,  // seconds a presence heartbeat stays listed
        'MAX_TOKENS'             => 1000, // topic tokens in storage/tokens.json
        'TOKEN_ISSUE_BURST'      => 10,   // anonymous token claims per client IP...
        'TOKEN_ISSUE_REFILL_SECONDS' => 360, // ...then one every 6 minutes (10/hour)
        // Self-deploy (self-deploy spec): off unless DEPLOY_SECRET has 32+ characters.
        'DEPLOY_SECRET'          => '',   // openssl rand -hex 32; the same value as GitHub's DEPLOY_SECRET
        'DEPLOY_REPO'            => 'yurisa2/agentntfy',
        'DEPLOY_BRANCH'          => 'main',
        'DEPLOY_REQUIRED_CHECKS' => 'OpenSpec,Front end and API docs,PHP 8.0.10 on Docker + Varnish',
        'DEPLOY_GITHUB_TOKEN'    => '',   // optional, read-only: lifts GitHub's shared-IP rate limit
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
        'TRUSTED_PROXIES'        => array_values(array_filter(array_map('trim',
            is_array($config['TRUSTED_PROXIES']) ? $config['TRUSTED_PROXIES'] : explode(',', (string) $config['TRUSTED_PROXIES'])
        ), static function ($v): bool {
            return $v !== '';
        })),
        'CLIENT_IP_HEADER'       => trim((string) $config['CLIENT_IP_HEADER']),
        'WRITE_LIMIT_BURST'      => max(1, (int) $config['WRITE_LIMIT_BURST']),
        'WRITE_LIMIT_REFILL_SECONDS' => max(0.001, (float) $config['WRITE_LIMIT_REFILL_SECONDS']),
        'TOPIC_LIMIT_BURST'      => max(1, (int) $config['TOPIC_LIMIT_BURST']),
        'TOPIC_LIMIT_REFILL_SECONDS' => max(0.001, (float) $config['TOPIC_LIMIT_REFILL_SECONDS']),
        'MESSAGE_TTL'            => max(0, (int) $config['MESSAGE_TTL']),
        'PRESENCE_TTL'           => max(1, (int) $config['PRESENCE_TTL']),
        'MAX_TOKENS'             => max(1, (int) $config['MAX_TOKENS']),
        'TOKEN_ISSUE_BURST'      => max(1, (int) $config['TOKEN_ISSUE_BURST']),
        'TOKEN_ISSUE_REFILL_SECONDS' => max(0.001, (float) $config['TOKEN_ISSUE_REFILL_SECONDS']),
        'DEPLOY_SECRET'          => trim((string) $config['DEPLOY_SECRET']),
        'DEPLOY_REPO'            => preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', (string) $config['DEPLOY_REPO']) === 1
            ? (string) $config['DEPLOY_REPO'] : 'yurisa2/agentntfy',
        'DEPLOY_BRANCH'          => trim((string) $config['DEPLOY_BRANCH']) !== '' ? trim((string) $config['DEPLOY_BRANCH']) : 'main',
        'DEPLOY_REQUIRED_CHECKS' => array_values(array_filter(array_map('trim',
            is_array($config['DEPLOY_REQUIRED_CHECKS']) ? $config['DEPLOY_REQUIRED_CHECKS'] : explode(',', (string) $config['DEPLOY_REQUIRED_CHECKS'])
        ), static function ($v): bool {
            return $v !== '';
        })),
        'DEPLOY_GITHUB_TOKEN'    => trim((string) $config['DEPLOY_GITHUB_TOKEN']),
    ];
})();
