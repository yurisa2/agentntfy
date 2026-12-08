<?php
declare(strict_types=1);

/*
 * add-poll-pagination-sorting: order=asc|desc, before=<id> and the next page cursor
 * (X-Next-Before over HTTP; the header itself is checked in tests/http/poll.sh).
 */

use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\JsonTopicRepository;

$withRepo = static function (callable $fn): void {
    $dir = tmp_storage();
    try {
        $fn(new JsonTopicRepository($dir, 100, 500), $dir);
    } finally {
        rm_tree($dir);
    }
};
$m = static function (string $topic, string $id, int $time = 100, array $tags = []): Message {
    return new Message($topic, 'body ' . $id, null, 3, $tags, $id, $time);
};
$seed = static function (JsonTopicRepository $repo, string $topic, int $n) use ($m): void {
    for ($i = 1; $i <= $n; $i++) {
        $repo->append($topic, $m($topic, 'm' . $i, 100 + $i));
    }
};
$ids = static function (array $messages): array {
    return array_map(static function (array $msg): string { return $msg['id']; }, $messages);
};
$page = static function (JsonTopicRepository $repo, array $topics, array $q = []) use ($ids): array {
    $p = $repo->getMessagePage($topics, $q['since'] ?? 'all', $q['filters'] ?? [], $q['limit'] ?? null, $q['before'] ?? null, $q['desc'] ?? false);
    return [$ids($p['messages']), $p['next_before']];
};
$lines = static function (string $ndjson): array {
    $out = [];
    foreach (preg_split('/\n/', trim($ndjson)) ?: [] as $line) {
        if ($line !== '') {
            $out[] = json_decode($line, true)['id'];
        }
    }
    return $out;
};
$auth = ['Authorization' => 'Bearer unit-token'];

return [
    'before returns only older messages' => function () use ($withRepo, $seed, $page): void {
        $withRepo(function (JsonTopicRepository $repo) use ($seed, $page): void {
            $seed($repo, 't', 5);
            assert_same([['m1', 'm2', 'm3'], null], $page($repo, ['t'], ['before' => 'm4']));
            assert_same([[], null], $page($repo, ['t'], ['before' => 'm1']), 'nothing older than the first');
        });
    },
    'since and before cut the full list in either order' => function () use ($withRepo, $seed, $page): void {
        $withRepo(function (JsonTopicRepository $repo) use ($seed, $page): void {
            $seed($repo, 't', 5);
            assert_same([['m2', 'm3', 'm4'], null], $page($repo, ['t'], ['since' => 'm1', 'before' => 'm5']));
            assert_same([[], null], $page($repo, ['t'], ['since' => 'm5', 'before' => 'm3']), 'crossed cursors: empty, not everything');
            assert_same([['m3', 'm4'], null], $page($repo, ['t'], ['since' => '103', 'before' => 'm5']), 'timestamp since inside the window');
            assert_same([['m4'], null], $page($repo, ['t'], ['since' => 'latest', 'before' => 'm5']), 'latest of the window');
        });
    },
    'an evicted before id gives an empty page' => function () use ($m, $page): void {
        $dir = tmp_storage();
        try {
            $repo = new JsonTopicRepository($dir, 100, 3);
            for ($i = 1; $i <= 6; $i++) {
                $repo->append('t', $m('t', 'm' . $i, 100 + $i));
            }
            assert_same([[], null], $page($repo, ['t'], ['before' => 'm1']));
            assert_same([['m4', 'm5', 'm6'], null], $page($repo, ['t'], ['since' => 'm1']), 'since keeps its fallback');
        } finally {
            rm_tree($dir);
        }
    },
    'desc is asc reversed, for one topic and several' => function () use ($withRepo, $seed, $m, $page): void {
        $withRepo(function (JsonTopicRepository $repo) use ($seed, $m, $page): void {
            $seed($repo, 't', 3);
            assert_same([['m3', 'm2', 'm1'], null], $page($repo, ['t'], ['desc' => true]));
            $repo->append('a', $m('a', 'a1', 100));
            $repo->append('b', $m('b', 'b1', 200));
            $repo->append('a', $m('a', 'a2', 200));
            [$asc] = $page($repo, ['a', 'b']);
            [$desc] = $page($repo, ['a', 'b'], ['desc' => true]);
            assert_same(['a1', 'a2', 'b1'], $asc, 'merge order: equal times follow the listed topics');
            assert_same(array_reverse($asc), $desc);
        });
    },
    'next_before only when limit cut older matches' => function () use ($withRepo, $seed, $page): void {
        $withRepo(function (JsonTopicRepository $repo) use ($seed, $page): void {
            $seed($repo, 't', 2);
            assert_same([['m1', 'm2'], null], $page($repo, ['t'], ['limit' => 5]));
            assert_same([['m1', 'm2'], null], $page($repo, ['t'], ['limit' => 2]), 'exactly full: nothing left out');
            assert_same([['m2'], 'm2'], $page($repo, ['t'], ['limit' => 1]));
            assert_same([['m2'], null], $page($repo, ['t'], ['since' => 'latest']), 'latest is not a limit cut');
        });
    },
    'walking pages back reaches the start with no repeats, even after a publish' => function () use ($withRepo, $seed, $m, $page): void {
        $withRepo(function (JsonTopicRepository $repo) use ($seed, $m, $page): void {
            $seed($repo, 't', 5);
            assert_same([['m4', 'm5'], 'm4'], $page($repo, ['t'], ['limit' => 2]));
            $repo->append('t', $m('t', 'm6', 200));
            assert_same([['m2', 'm3'], 'm2'], $page($repo, ['t'], ['limit' => 2, 'before' => 'm4']));
            assert_same([['m1'], null], $page($repo, ['t'], ['limit' => 2, 'before' => 'm2']));
            assert_same([['m3', 'm2'], 'm2'], $page($repo, ['t'], ['limit' => 2, 'before' => 'm4', 'desc' => true]), 'desc pages too');
        });
    },
    'filters, desc and limit: the cursor is the oldest returned' => function () use ($withRepo, $m, $page): void {
        $withRepo(function (JsonTopicRepository $repo) use ($m, $page): void {
            $repo->append('t', $m('t', 'm1', 101, ['ci']));
            $repo->append('t', $m('t', 'm2', 102));
            $repo->append('t', $m('t', 'm3', 103, ['ci']));
            $repo->append('t', $m('t', 'm4', 104, ['ci']));
            $filters = ['tags' => ['ci']];
            assert_same([['m4', 'm3'], 'm3'], $page($repo, ['t'], ['filters' => $filters, 'limit' => 2, 'desc' => true]));
            assert_same([['m1'], null], $page($repo, ['t'], ['filters' => $filters, 'limit' => 2, 'before' => 'm3']));
        });
    },
    'order and before over HTTP' => function () use ($m, $lines, $auth): void {
        $dir = tmp_storage();
        try {
            $repo = new JsonTopicRepository($dir, 100, 500);
            for ($i = 1; $i <= 5; $i++) {
                $repo->append('t', $m('t', 'm' . $i, 100 + $i));
            }
            $get = static function (string $q) use ($dir, $auth): array {
                return dispatch_request('GET', '/agentntfy/t/json?poll=1' . $q, $auth, ['storage' => $dir]);
            };
            assert_same(['m5', 'm4', 'm3', 'm2', 'm1'], $lines($get('&order=desc')['body']));
            assert_same(['m1', 'm2', 'm3', 'm4', 'm5'], $lines($get('&order=asc')['body']));
            assert_same(['m2', 'm3'], $lines($get('&before=m4&limit=2')['body']));
            assert_same(['m5', 'm4'], $lines($get('&order=desc&limit=2')['body']));
            assert_same('', $get('&before=gone')['body']);
            foreach (['&order=newest', '&order=', '&order=DESC', '&before=a%20b', '&before=', '&before=' . str_repeat('x', 65), '&before=a.b'] as $bad) {
                $res = $get($bad);
                assert_same(400, $res['status'], $bad);
                assert_same('{"error":"invalid_parameter"}', trim($res['body']), $bad);
            }
        } finally {
            rm_tree($dir);
        }
    },
    'raw output follows the order' => function () use ($auth): void {
        $dir = tmp_storage();
        try {
            $repo = new JsonTopicRepository($dir, 100, 500);
            $repo->append('t', new Message('t', 'one', null, 3, [], 'r1', 100));
            $repo->append('t', new Message('t', 'two', null, 3, [], 'r2', 101));
            $res = dispatch_request('GET', '/agentntfy/t/raw?poll=1&order=desc', $auth, ['storage' => $dir]);
            assert_same("two\none\n", $res['body']);
            $res = dispatch_request('GET', '/agentntfy/t/raw?poll=1', $auth, ['storage' => $dir]);
            assert_same("one\ntwo\n", $res['body'], 'default unchanged');
        } finally {
            rm_tree($dir);
        }
    },
];
