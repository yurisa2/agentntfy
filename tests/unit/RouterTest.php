<?php
declare(strict_types=1);

use AgentNtfy\Core\Router;

return [
    'lowercases valid topics' => function (): void {
        assert_same('repo-sync', Router::validateTopic('Repo-Sync'));
        assert_same('a_b-1', Router::validateTopic('a_b-1'));
    },
    'enforces length 1..64' => function (): void {
        assert_same(str_repeat('a', 64), Router::validateTopic(str_repeat('a', 64)));
        assert_same(null, Router::validateTopic(str_repeat('a', 65)));
        assert_same(null, Router::validateTopic(''));
    },
    'rejects traversal and invalid characters' => function (): void {
        foreach (['..', '../config', 'a/b', 'a\\b', 'a b', 'a.b', 'ação', "a\0b"] as $bad) {
            assert_same(null, Router::validateTopic($bad), $bad);
        }
    },
    'HEAD reaches the same handler as GET' => function (): void {
        $auth = ['Authorization' => 'Bearer unit-token'];
        $cases = [
            ['/agentntfy/health', []],
            ['/agentntfy/', []],
            ['/agentntfy/ci-status', []],
            ['/agentntfy/ci-status/json?poll=1', $auth],
            ['/agentntfy/ci-status/raw?poll=1', $auth],
            ['/agentntfy/ci-status/json?poll=1', []],
            ['/agentntfy/api/topics', $auth],
            ['/agentntfy/api', []],
            ['/agentntfy/nope/extra/segments', []],
        ];
        foreach ($cases as [$uri, $headers]) {
            $get = dispatch_request('GET', $uri, $headers);
            $head = dispatch_request('HEAD', $uri, $headers);
            assert_same($get['status'], $head['status'], "HEAD $uri");
        }
        assert_same(200, dispatch_request('HEAD', '/agentntfy/health')['status'], 'HEAD /health');
        assert_same(401, dispatch_request('HEAD', '/agentntfy/x/json?poll=1')['status'], 'HEAD poll without token');
    },
    'HEAD never writes' => function (): void {
        $storage = tmp_storage();
        dispatch_request('HEAD', '/agentntfy/ghost', ['Authorization' => 'Bearer unit-token'], ['storage' => $storage]);
        dispatch_request('HEAD', '/agentntfy/ghost/json?poll=1', ['Authorization' => 'Bearer unit-token'], ['storage' => $storage]);
        assert_same([], glob($storage . '/topics/*.json') ?: [], 'no topic file created');
        rm_tree($storage);
    },
    'rejects reserved names case-insensitively' => function (): void {
        foreach (['api', 'assets', 'health', 'HEALTH', 'index.php', 'favicon.ico', 'robots.txt'] as $reserved) {
            assert_same(null, Router::validateTopic($reserved), $reserved);
        }
    },
];
