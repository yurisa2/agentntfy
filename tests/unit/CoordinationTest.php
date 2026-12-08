<?php
declare(strict_types=1);

/*
 * agent-coordination-pack, coordination side: claims, shared state with ETag /
 * If-Match, presence heartbeats, and the /llms.txt guide.
 */

use AgentNtfy\Models\Message;
use AgentNtfy\Repositories\JsonTopicRepository;

$auth = ['Authorization' => 'Bearer unit-token', 'Content-Type' => 'application/json'];
$err = static function (array $res): ?string {
    return json_decode($res['body'], true)['error'] ?? null;
};
/** A shared storage dir plus a repository whose clock the test controls. */
$fixture = static function (callable $fn): void {
    $dir = tmp_storage();
    $now = 1000000;
    $repo = new JsonTopicRepository($dir, 100, 500, 0, static function () use (&$now): int { return $now; });
    try {
        $fn($dir, $repo, $now);
    } finally {
        rm_tree($dir);
    }
};

return [
    'exactly one agent wins a claim' => function () use ($fixture, $auth, $err): void {
        $fixture(function (string $dir, JsonTopicRepository $repo, int &$now) use ($auth, $err): void {
            $repo->append('jobs', new Message('jobs', 'task', null, 3, [], 'JOB1', $now));
            $o = ['storage' => $dir, 'repo' => $repo];
            $a = dispatch_request('POST', '/agentntfy/jobs/claim/JOB1', $auth, $o + ['body' => '{"agent":"alpha","ttl":60}']);
            assert_same(200, $a['status']);
            $msg = json_decode($a['body'], true);
            assert_same(['alpha', $now + 60], [$msg['claimed_by'], $msg['claim_expires_at']]);

            $b = dispatch_request('POST', '/agentntfy/jobs/claim/JOB1', $auth, $o + ['body' => '{"agent":"beta"}']);
            assert_same([409, 'already_claimed'], [$b['status'], $err($b)]);
            assert_same(['alpha', $now + 60], [json_decode($b['body'], true)['claimed_by'], json_decode($b['body'], true)['claim_expires_at']]);

            $now += 30;
            $renew = dispatch_request('POST', '/agentntfy/jobs/claim/JOB1', $auth, $o + ['body' => '{"agent":"alpha","ttl":60}']);
            assert_same([200, $now + 60], [$renew['status'], json_decode($renew['body'], true)['claim_expires_at']], 'holder renews');

            $now += 61;
            $c = dispatch_request('POST', '/agentntfy/jobs/claim/JOB1', $auth, $o + ['body' => '{"agent":"beta"}']);
            assert_same([200, 'beta', $now + 300], [$c['status'], json_decode($c['body'], true)['claimed_by'], json_decode($c['body'], true)['claim_expires_at']], 'expired claim is taken, default ttl');

            $polled = json_decode(trim(dispatch_request('GET', '/agentntfy/jobs/json?poll=1', $auth, $o)['body']), true);
            assert_same('beta', $polled['claimed_by'], 'claim is visible when polling');
        });
    },
    'claim ttl is clamped and the request validated' => function () use ($fixture, $auth, $err): void {
        $fixture(function (string $dir, JsonTopicRepository $repo, int &$now) use ($auth, $err): void {
            $repo->append('jobs', new Message('jobs', 'a', null, 3, [], 'J1', $now));
            $repo->append('jobs', new Message('jobs', 'b', null, 3, [], 'J2', $now));
            $o = ['storage' => $dir, 'repo' => $repo];
            $big = json_decode(dispatch_request('POST', '/agentntfy/jobs/claim/J1', $auth, $o + ['body' => '{"agent":"a","ttl":99999}'])['body'], true);
            assert_same($now + 3600, $big['claim_expires_at']);
            $small = json_decode(dispatch_request('POST', '/agentntfy/jobs/claim/J2', $auth, $o + ['body' => '{"agent":"a","ttl":0}'])['body'], true);
            assert_same($now + 1, $small['claim_expires_at']);
            foreach (['{}', '{"agent":""}', '{"agent":"a","ttl":"10"}', '[]', 'nope'] as $bad) {
                $res = dispatch_request('POST', '/agentntfy/jobs/claim/J1', $auth, $o + ['body' => $bad]);
                assert_same(400, $res['status'], "body $bad");
            }
            $res = dispatch_request('POST', '/agentntfy/jobs/claim/MISSING', $auth, $o + ['body' => '{"agent":"a"}']);
            assert_same([404, 'message_not_found'], [$res['status'], $err($res)]);
            $res = dispatch_request('POST', '/agentntfy/nojobs/claim/J1', $auth, $o + ['body' => '{"agent":"a"}']);
            assert_same([404, 'topic_not_found'], [$res['status'], $err($res)]);
            $res = dispatch_request('POST', '/agentntfy/jobs/claim/bad.id', $auth, $o + ['body' => '{"agent":"a"}']);
            assert_same([400, 'invalid_parameter'], [$res['status'], $err($res)]);
            assert_same(405, dispatch_request('GET', '/agentntfy/jobs/claim/J1', $auth, $o)['status']);
            assert_same(401, dispatch_request('POST', '/agentntfy/jobs/claim/J1', [], $o + ['body' => '{"agent":"a"}'])['status']);
        });
    },
    'claim survives a sequence update' => function () use ($fixture): void {
        $fixture(function (string $dir, JsonTopicRepository $repo, int &$now): void {
            $first = $repo->append('jobs', new Message('jobs', 'v1', null, 3, [], null, $now, ['sequence_id' => 'seq']));
            $repo->claim('jobs', $first['id'], 'alpha', 60);
            $repo->append('jobs', new Message('jobs', 'v2', null, 3, [], null, $now, ['sequence_id' => 'seq']));
            $msg = $repo->getMessages('jobs')[0];
            assert_same(['v2', 'alpha'], [$msg['message'], $msg['claimed_by']]);
        });
    },
    'state versions, ETag and If-Match' => function () use ($fixture, $auth, $err): void {
        $fixture(function (string $dir, JsonTopicRepository $repo) use ($auth, $err): void {
            $o = ['storage' => $dir, 'repo' => $repo];
            $empty = dispatch_request('GET', '/agentntfy/plan/state', $auth, $o);
            assert_same(200, $empty['status']);
            assert_same('{"topic":"plan","version":0,"updated_at":null,"state":{}}', trim($empty['body']));

            $v1 = json_decode(dispatch_request('PUT', '/agentntfy/plan/state', $auth, $o + ['body' => '{"step":1}'])['body'], true);
            assert_same([1, ['step' => 1]], [$v1['version'], $v1['state']]);
            foreach (['"1"', '1', 'W/"1"', '*'] as $i => $match) {
                $res = dispatch_request('PUT', '/agentntfy/plan/state', $auth + ['If-Match' => $match], $o + ['body' => '{"step":' . ($i + 2) . '}']);
                if ($match === '*') {
                    assert_same(200, $res['status'], 'If-Match *');
                    continue;
                }
                assert_same(200, $res['status'], "If-Match $match");
                $res = dispatch_request('PUT', '/agentntfy/plan/state', $auth + ['If-Match' => $match], $o + ['body' => '{"stale":true}']);
                assert_same([412, 'version_mismatch'], [$res['status'], $err($res)], "stale If-Match $match");
                break;
            }
            $now = json_decode(dispatch_request('GET', '/agentntfy/plan/state', $auth, $o)['body'], true);
            assert_same([2, ['step' => 2]], [$now['version'], $now['state']], 'a failed write changes nothing');
        });
    },
    'state body must be a JSON object within the size limit' => function () use ($auth, $err): void {
        foreach (['[1,2]', '"text"', 'not json', '1'] as $bad) {
            $res = dispatch_request('PUT', '/agentntfy/plan/state', $auth, ['body' => $bad]);
            assert_same(400, $res['status'], "body $bad");
        }
        $res = dispatch_request('PUT', '/agentntfy/plan/state', $auth, ['body' => '{"big":"' . str_repeat('x', 16400) . '"}']);
        assert_same(413, $res['status']);
        $res = dispatch_request('PUT', '/agentntfy/plan/state', $auth, ['body' => '{}']);
        assert_same([200, '{}'], [$res['status'], json_encode(json_decode($res['body'])->state)], 'empty object stays an object');
        assert_same(405, dispatch_request('POST', '/agentntfy/plan/state', $auth, ['body' => '{}'])['status']);
    },
    'state and messages share the topic file' => function () use ($fixture, $auth): void {
        $fixture(function (string $dir, JsonTopicRepository $repo) use ($auth): void {
            $o = ['storage' => $dir, 'repo' => $repo];
            dispatch_request('POST', '/agentntfy/shared', $auth, $o + ['body' => 'hello']);
            dispatch_request('PUT', '/agentntfy/shared/state', $auth, $o + ['body' => '{"k":"v"}']);
            dispatch_request('PUT', '/agentntfy/shared/presence', $auth, $o + ['body' => '{"agent":"a","status":"idle"}']);
            $file = json_decode((string) file_get_contents("$dir/topics/shared.json"), true);
            assert_same(['hello', ['k' => 'v'], 'a'], [$file['messages'][0]['message'], $file['state'], $file['presence'][0]['agent']]);
            assert_same(200, dispatch_request('DELETE', '/agentntfy/shared', $auth, $o)['status']);
            $res = json_decode(dispatch_request('GET', '/agentntfy/shared/state', $auth, $o)['body'], true);
            assert_same(0, $res['version'], 'deleting the topic drops its state');
        });
    },
    'presence heartbeats expire after the TTL' => function () use ($fixture, $auth): void {
        $fixture(function (string $dir, JsonTopicRepository $repo, int &$now) use ($auth): void {
            $o = ['storage' => $dir, 'repo' => $repo, 'presence_ttl' => 300];
            $res = dispatch_request('PUT', '/agentntfy/team/presence', $auth, $o + ['body' => '{"agent":"builder","status":"working","task":"PR 42"}']);
            assert_same(200, $res['status']);
            $now += 200;
            dispatch_request('PUT', '/agentntfy/team/presence', $auth, $o + ['body' => '{"agent":"tester","status":"idle"}']);
            $agents = json_decode(dispatch_request('GET', '/agentntfy/team/presence', $auth, $o)['body'], true)['agents'];
            assert_same(['builder', 'tester'], array_keys($agents));
            assert_same(['status' => 'working', 'task' => 'PR 42', 'last_seen' => $now - 200], $agents['builder']);

            $now += 101;
            $agents = json_decode(dispatch_request('GET', '/agentntfy/team/presence', $auth, $o)['body'], true)['agents'];
            assert_same(['tester'], array_keys($agents), 'builder expired');

            $now += 1000;
            assert_same('{"topic":"team","agents":{}}', trim(dispatch_request('GET', '/agentntfy/team/presence', $auth, $o)['body']));
        });
    },
    'presence is validated and capped at 50 agents' => function () use ($fixture, $auth, $err): void {
        $fixture(function (string $dir, JsonTopicRepository $repo) use ($auth, $err): void {
            $o = ['storage' => $dir, 'repo' => $repo];
            foreach (['{"agent":"a"}', '{"agent":"a","status":"sleeping"}', '{"status":"idle"}', '{"agent":"a","status":"idle","task":"' . str_repeat('t', 257) . '"}', '[]'] as $bad) {
                assert_same(400, dispatch_request('PUT', '/agentntfy/crowd/presence', $auth, $o + ['body' => $bad])['status'], "body $bad");
            }
            foreach (range(1, 50) as $i) {
                $repo->putPresence('crowd', "agent$i", 'idle', null, 300, 50);
            }
            $res = dispatch_request('PUT', '/agentntfy/crowd/presence', $auth, $o + ['body' => '{"agent":"agent51","status":"idle"}']);
            assert_same([507, 'presence_limit_reached'], [$res['status'], $err($res)]);
            $res = dispatch_request('PUT', '/agentntfy/crowd/presence', $auth, $o + ['body' => '{"agent":"agent7","status":"blocked"}']);
            assert_same(200, $res['status'], 'a known agent can still heartbeat');
        });
    },
    'llms.txt is public plain text with this server URL' => function (): void {
        $res = dispatch_request('GET', '/agentntfy/llms.txt', [], ['token' => '']);
        assert_same(200, $res['status']);
        foreach (['/agentntfy/api/tokens', 'X-Sender', 'X-Idempotency-Key', '/claim/', '/state', 'If-Match', '/presence', 'since=10m', 'before=', 'X-Next-Before', 'order=desc'] as $needle) {
            assert_true(strpos($res['body'], $needle) !== false, "mentions $needle");
        }
        assert_true(strlen($res['body']) < 4096, 'stays short');
        assert_same(400, dispatch_request('POST', '/agentntfy/llms.txt', ['Authorization' => 'Bearer unit-token'], ['body' => 'x'])['status'], 'reserved as a topic');
    },
];
