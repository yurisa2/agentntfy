<?php
declare(strict_types=1);

/*
 * agent-coordination-pack, messaging side: multi-topic poll, relative since,
 * limit, sender/reply_to/data, X-Sequence-ID updates and X-Idempotency-Key.
 */

use AgentNtfy\Models\InvalidParameterException;
use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\JsonTopicRepository;

$withRepo = static function (callable $fn, ?callable $clock = null): void {
    $dir = tmp_storage();
    try {
        $fn(new JsonTopicRepository($dir, 100, 500, 0, $clock), $dir);
    } finally {
        rm_tree($dir);
    }
};
$m = static function (string $topic, string $body, ?string $id = null, ?int $time = null, array $extra = []): Message {
    return new Message($topic, $body, null, 3, [], $id, $time, $extra);
};
$ids = static function (array $messages): array {
    return array_map(static function (array $msg): string { return $msg['id']; }, $messages);
};
$lines = static function (string $ndjson): array {
    $out = [];
    foreach (preg_split('/\n/', trim($ndjson)) ?: [] as $line) {
        if ($line !== '') {
            $out[] = json_decode($line, true);
        }
    }
    return $out;
};
$auth = ['Authorization' => 'Bearer unit-token'];

return [
    'multi-topic poll merges by time then id' => function () use ($withRepo, $m, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($m, $ids): void {
            $repo->append('a', $m('a', 'a1', 'A1', 100));
            $repo->append('b', $m('b', 'b1', 'B1', 50));
            $repo->append('a', $m('a', 'a2', 'A2', 200));
            $repo->append('b', $m('b', 'b2', 'B0', 200));
            assert_same(['B1', 'A1', 'A2', 'B0'], $ids($repo->getMessagesForTopics(['a', 'b'])));
            assert_same(['A1', 'A2'], $ids($repo->getMessagesForTopics(['a', 'missing'])));
        });
    },
    'same-second messages keep publish order across a merge' => function () use ($withRepo, $m, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($m, $ids): void {
            // Ids sort the opposite way to publish order on purpose.
            $repo->append('a', $m('a', 'a1', 'zzz', 500));
            $repo->append('a', $m('a', 'a2', 'aaa', 500));
            $repo->append('b', $m('b', 'b1', 'mmm', 500));
            assert_same(['zzz', 'aaa', 'mmm'], $ids($repo->getMessagesForTopics(['a', 'b'])));
            assert_same(['mmm', 'zzz', 'aaa'], $ids($repo->getMessagesForTopics(['b', 'a'])));
            assert_same(['mmm'], $ids($repo->getMessagesForTopics(['a', 'b'], 'aaa')), 'since=<id> on the merged list');
        });
    },
    'multi-topic poll over HTTP and the 10-topic cap' => function () use ($lines, $auth): void {
        $dir = tmp_storage();
        try {
            $o = ['storage' => $dir];
            dispatch_request('POST', '/agentntfy/t1', $auth + ['Content-Type' => 'text/plain'], $o + ['body' => 'one']);
            dispatch_request('POST', '/agentntfy/t2', $auth, $o + ['body' => 'two']);
            $res = dispatch_request('GET', '/agentntfy/t1,t2/json?poll=1', $auth, $o);
            assert_same(200, $res['status']);
            $topics = array_map(static function (array $x): string { return $x['topic']; }, $lines($res['body']));
            sort($topics);
            assert_same(['t1', 't2'], $topics);
            assert_same(200, dispatch_request('GET', '/agentntfy/t1,t2/raw?poll=1', $auth, $o)['status']);

            $ten = implode(',', array_map(static function (int $i): string { return "t$i"; }, range(1, 10)));
            assert_same(200, dispatch_request('GET', "/agentntfy/$ten/json?poll=1", $auth, $o)['status'], '10 topics');
            assert_same(200, dispatch_request('GET', "/agentntfy/$ten,t1,T2/json?poll=1", $auth, $o)['status'], 'duplicates (any case) do not count');
            $res = dispatch_request('GET', "/agentntfy/$ten,t11/json?poll=1", $auth, $o);
            assert_same([400, 'too_many_topics'], [$res['status'], json_decode($res['body'], true)['error'] ?? null]);
            $res = dispatch_request('GET', '/agentntfy/t1,bad.name/json?poll=1', $auth, $o);
            assert_same([400, 'invalid_topic'], [$res['status'], json_decode($res['body'], true)['error'] ?? null]);
            assert_true(in_array(dispatch_request('POST', '/agentntfy/t1,t2', $auth, $o + ['body' => 'x'])['status'], [400, 404], true), 'no multi-topic publish');
        } finally {
            rm_tree($dir);
        }
    },
    'relative since durations' => function () use ($withRepo, $m, $ids): void {
        $now = 100000;
        $withRepo(function (JsonTopicRepository $repo) use ($m, $ids): void {
            $repo->append('d', $m('d', 'old', 'OLD', 100000 - 7200));
            $repo->append('d', $m('d', 'mid', 'MID', 100000 - 700));
            $repo->append('d', $m('d', 'new', 'NEW', 100000 - 20));
            assert_same(['NEW'], $ids($repo->getMessages('d', '30s')));
            assert_same(['NEW'], $ids($repo->getMessages('d', '10m')));
            assert_same(['MID', 'NEW'], $ids($repo->getMessages('d', '1h')));
            assert_same(['OLD', 'MID', 'NEW'], $ids($repo->getMessages('d', '2h')));
            assert_same(['OLD', 'MID', 'NEW'], $ids($repo->getMessages('d', '1d')));
        }, static function () use ($now): int { return $now; });
    },
    'a retained id that looks like a duration wins' => function () use ($withRepo, $m, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($m, $ids): void {
            $repo->append('d', $m('d', 'x', '10m', 1000));
            $repo->append('d', $m('d', 'y', 'AFTER', 1001));
            assert_same(['AFTER'], $ids($repo->getMessages('d', '10m')));
        }, static function (): int { return 1002; });
    },
    'limit keeps the last N after filters' => function () use ($withRepo, $m, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($m, $ids): void {
            foreach (range(1, 5) as $i) {
                $repo->append('l', $m('l', "b$i", "M$i", 1000 + $i, $i % 2 ? ['sender' => 'odd'] : []));
            }
            assert_same(['M4', 'M5'], $ids($repo->getMessages('l', 'all', [], 2)));
            assert_same(['M3', 'M5'], $ids($repo->getMessages('l', 'all', ['sender' => 'odd'], 2)));
            assert_same(['M1', 'M2', 'M3', 'M4', 'M5'], $ids($repo->getMessages('l', 'all', [], 50)));
        });
    },
    'limit is validated over HTTP' => function () use ($auth, $lines): void {
        $dir = tmp_storage();
        try {
            $o = ['storage' => $dir];
            foreach (range(1, 3) as $i) {
                dispatch_request('POST', '/agentntfy/lim', $auth, $o + ['body' => "m$i"]);
            }
            $res = dispatch_request('GET', '/agentntfy/lim/json?poll=1&limit=2', $auth, $o);
            assert_same(['m2', 'm3'], array_map(static function (array $x): string { return $x['message']; }, $lines($res['body'])));
            foreach (['0', '-1', 'abc', '501', '1.5'] as $bad) {
                $res = dispatch_request('GET', "/agentntfy/lim/json?poll=1&limit=$bad", $auth, $o);
                assert_same([400, 'invalid_parameter'], [$res['status'], json_decode($res['body'], true)['error'] ?? null], "limit=$bad");
            }
        } finally {
            rm_tree($dir);
        }
    },
    'sender, reply_to and data are stored and filterable' => function () use ($auth, $lines): void {
        $dir = tmp_storage();
        try {
            $o = ['storage' => $dir];
            $first = json_decode(dispatch_request('POST', '/agentntfy/chat', $auth + ['X-Sender' => 'builder', 'X-Data' => '{"pr":42,"ok":true}'], $o + ['body' => 'built'])['body'], true);
            assert_same('builder', $first['sender']);
            assert_same(['pr' => 42, 'ok' => true], $first['data']);
            $reply = json_decode(dispatch_request('POST', '/agentntfy/chat?sender=tester&reply_to=' . $first['id'], $auth, $o + ['body' => 'tested'])['body'], true);
            assert_same($first['id'], $reply['reply_to']);
            assert_same('tester', $reply['sender']);

            $bySender = $lines(dispatch_request('GET', '/agentntfy/chat/json?poll=1&sender=builder', $auth, $o)['body']);
            assert_same(['built'], array_column($bySender, 'message'));
            $byReply = $lines(dispatch_request('GET', '/agentntfy/chat/json?poll=1&reply_to=' . $first['id'], $auth, $o)['body']);
            assert_same(['tested'], array_column($byReply, 'message'));

            $plain = json_decode(dispatch_request('POST', '/agentntfy/chat', $auth, $o + ['body' => 'plain'])['body'], true);
            foreach (['sender', 'reply_to', 'data', 'sequence_id', 'idempotency_key'] as $field) {
                assert_true(!array_key_exists($field, $plain), "$field omitted when absent");
            }
        } finally {
            rm_tree($dir);
        }
    },
    'invalid extras are rejected with invalid_parameter' => function () use ($auth): void {
        $cases = [
            ['X-Sender' => "bad\x01name"],
            ['X-Sender' => str_repeat('s', 65)],
            ['X-Reply-To' => 'has space'],
            ['X-Data' => '[1,2]'],
            ['X-Data' => 'not json'],
            ['X-Data' => '{"big":"' . str_repeat('x', 8200) . '"}'],
            ['X-Sequence-ID' => 'bad/seq'],
            ['X-Idempotency-Key' => str_repeat('k', 65)],
        ];
        foreach ($cases as $headers) {
            $res = dispatch_request('POST', '/agentntfy/bad-extras', $auth + $headers, ['body' => 'x']);
            assert_same([400, 'invalid_parameter'], [$res['status'], json_decode($res['body'], true)['error'] ?? null], (string) key($headers));
        }
        $res = dispatch_request('POST', '/agentntfy/', $auth + ['Content-Type' => 'application/json'], ['body' => '{"topic":"j","message":"m","data":[1]}']);
        assert_same([400, 'invalid_parameter'], [$res['status'], json_decode($res['body'], true)['error'] ?? null], 'JSON data must be an object');
    },
    'JSON publish carries the new fields' => function () use ($auth): void {
        $body = '{"topic":"jp","message":"m","sender":"bot","reply_to":"abc","sequence_id":"s-1","idempotency_key":"k1","data":{"a":1}}';
        $rec = json_decode(dispatch_request('POST', '/agentntfy/', $auth + ['Content-Type' => 'application/json'], ['body' => $body])['body'], true);
        assert_same(['bot', 'abc', 's-1', 'k1', ['a' => 1]], [$rec['sender'], $rec['reply_to'], $rec['sequence_id'], $rec['idempotency_key'], $rec['data']]);
    },
    'X-Sequence-ID updates the message in place' => function () use ($withRepo, $m, $ids): void {
        $withRepo(function (JsonTopicRepository $repo) use ($m, $ids): void {
            $first = $repo->append('s', $m('s', 'v1', 'FIRST', 100, ['sequence_id' => 'build-7']));
            $repo->append('s', $m('s', 'other', 'OTHER', 101));
            $updated = $repo->append('s', $m('s', 'v2', 'IGNORED', 102, ['sequence_id' => 'build-7']));
            assert_same('FIRST', $updated['id'], 'keeps the id');
            assert_same('v2', $updated['message']);
            $all = $repo->getMessages('s');
            assert_same(['OTHER', 'FIRST'], $ids($all), 'one copy, moved to the end');
            assert_same('v2', $all[1]['message']);
            assert_same($first['id'], $all[1]['id']);
        });
    },
    'X-Idempotency-Key returns the earlier message' => function () use ($withRepo, $m, $ids, $auth): void {
        $withRepo(function (JsonTopicRepository $repo) use ($m, $ids): void {
            $a = $repo->append('i', $m('i', 'once', null, 100, ['idempotency_key' => 'job-1']));
            $b = $repo->append('i', $m('i', 'twice', null, 101, ['idempotency_key' => 'job-1']));
            assert_same($a['id'], $b['id']);
            assert_same('once', $b['message']);
            assert_same([$a['id']], $ids($repo->getMessages('i')));
        });
        $dir = tmp_storage();
        try {
            $h = $auth + ['X-Idempotency-Key' => 'retry:1'];
            $one = dispatch_request('POST', '/agentntfy/idem', $h, ['storage' => $dir, 'body' => 'x']);
            $two = dispatch_request('POST', '/agentntfy/idem', $h, ['storage' => $dir, 'body' => 'x']);
            assert_same(200, $two['status']);
            assert_same(json_decode($one['body'], true)['id'], json_decode($two['body'], true)['id']);
        } finally {
            rm_tree($dir);
        }
    },
    'validators accept and reject boundaries' => function (): void {
        assert_same('ok name', Message::validateName('  ok name '));
        assert_same(str_repeat('é', 64), Message::validateName(str_repeat('é', 64)));
        assert_throws(InvalidParameterException::class, function (): void { Message::validateName(str_repeat('é', 65)); });
        assert_throws(InvalidParameterException::class, function (): void { Message::validateName("\xff"); });
        assert_same(null, Message::normalizeData(new stdClass()));
        assert_throws(InvalidParameterException::class, function (): void { Message::normalizeData([1]); });
        assert_same(['a' => ['b' => 1]], Message::dataFromJson('{"a":{"b":1}}'));
    },
];
