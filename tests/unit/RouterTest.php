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
    'rejects reserved names case-insensitively' => function (): void {
        foreach (['api', 'assets', 'health', 'HEALTH', 'index.php', 'favicon.ico', 'robots.txt'] as $reserved) {
            assert_same(null, Router::validateTopic($reserved), $reserved);
        }
    },
];
