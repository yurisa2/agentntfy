<?php
declare(strict_types=1);

/*
 * Self-issued topic tokens: POST /api/tokens, DELETE /api/tokens/{id}, and the
 * access matrix for claimed topics.
 */

use AgentNtfy\Core\RateLimiter;

$admin = ['Authorization' => 'Bearer unit-token'];
$bearer = static function (string $token): array {
    return ['Authorization' => 'Bearer ' . $token];
};
$err = static function (array $res): ?string {
    return json_decode($res['body'], true)['error'] ?? null;
};
$withDir = static function (callable $fn): void {
    $dir = tmp_storage();
    try {
        $fn($dir);
    } finally {
        rm_tree($dir);
    }
};
$issue = static function (string $dir, string $topic, array $headers = [], array $opts = []): array {
    return dispatch_request('POST', '/agentntfy/api/tokens', $headers + ['Content-Type' => 'application/json'],
        $opts + ['storage' => $dir, 'anonymous' => true, 'body' => json_encode(['topic' => $topic])]);
};

return [
    'anonymous caller claims a new topic; only the hash is stored' => function () use ($withDir, $issue): void {
        $withDir(function (string $dir) use ($issue): void {
            $res = $issue($dir, 'Team-K7');
            assert_same(201, $res['status']);
            $tok = json_decode($res['body'], true);
            assert_same('team-k7', $tok['topic']);
            assert_true((bool) preg_match('/^tk_[0-9a-f]{48}$/', $tok['token']), 'token format');
            assert_true((bool) preg_match('/^tok_[0-9A-Za-z]{12}$/', $tok['id']), 'id format');
            $stored = (string) file_get_contents("$dir/tokens.json");
            assert_true(strpos($stored, $tok['token']) === false, 'no plaintext token on disk');
            assert_true(strpos($stored, hash('sha256', $tok['token'])) !== false, 'hash on disk');
            assert_true(!array_key_exists('hash', json_decode($res['body'], true)), 'hash not returned');
        });
    },
    'claimed topic access matrix' => function () use ($withDir, $issue, $bearer, $admin, $err): void {
        $withDir(function (string $dir) use ($issue, $bearer, $admin, $err): void {
            $tok = json_decode($issue($dir, 'private')['body'], true)['token'];
            $o = ['storage' => $dir, 'anonymous' => true];
            $own = $bearer($tok);

            foreach ([['POST', '/agentntfy/private'], ['GET', '/agentntfy/private/json?poll=1'], ['GET', '/agentntfy/private/state'], ['PUT', '/agentntfy/private/presence']] as [$method, $uri]) {
                $res = dispatch_request($method, $uri, [], $o + ['body' => '{"agent":"a","status":"idle"}']);
                assert_same(401, $res['status'], "anonymous $method $uri");
            }
            assert_same(401, dispatch_request('GET', '/agentntfy/open,private/json?poll=1', [], $o)['status'], 'multi-topic includes a claimed one');
            assert_same(401, dispatch_request('POST', '/agentntfy/', ['Content-Type' => 'application/json'], $o + ['body' => '{"topic":"private","message":"x"}'])['status'], 'JSON publish');

            assert_same(200, dispatch_request('POST', '/agentntfy/private', $own, $o + ['body' => 'mine'])['status'], 'token on its topic');
            assert_same(200, dispatch_request('GET', '/agentntfy/private/json?poll=1', $own, $o)['status']);
            assert_same(200, dispatch_request('PUT', '/agentntfy/private/state', $own, $o + ['body' => '{"a":1}'])['status']);
            assert_same(200, dispatch_request('GET', '/agentntfy/private/json?poll=1', $admin, $o)['status'], 'admin reads any topic');

            foreach ([['POST', '/agentntfy/other'], ['GET', '/agentntfy/other/json?poll=1'], ['GET', '/agentntfy/private,other/json?poll=1'], ['GET', '/agentntfy/api/topics'], ['DELETE', '/agentntfy/private']] as [$method, $uri]) {
                $res = dispatch_request($method, $uri, $own, $o + ['body' => 'x']);
                assert_same([403, 'forbidden'], [$res['status'], $err($res)], "topic token $method $uri");
            }
            assert_same(401, dispatch_request('POST', '/agentntfy/private', $bearer('tk_' . str_repeat('0', 48)), $o + ['body' => 'x'])['status'], 'unknown token');
            assert_same(200, dispatch_request('POST', '/agentntfy/open', [], $o + ['body' => 'x'])['status'], 'unclaimed topics stay open');
        });
    },
    'topic tokens work without anonymous mode' => function () use ($withDir, $issue, $bearer): void {
        $withDir(function (string $dir) use ($issue, $bearer, $withDir): void {
            $tok = json_decode($issue($dir, 'team', ['Authorization' => 'Bearer unit-token'], ['anonymous' => false])['body'], true)['token'];
            $o = ['storage' => $dir, 'anonymous' => false];
            assert_same(200, dispatch_request('POST', '/agentntfy/team', $bearer($tok), $o + ['body' => 'x'])['status']);
            assert_same(401, $issue($dir, 'another', [], ['anonymous' => false])['status'], 'anonymous issuance needs ALLOW_ANONYMOUS');
        });
    },
    'who may issue a token' => function () use ($withDir, $issue, $bearer, $admin, $err): void {
        $withDir(function (string $dir) use ($issue, $bearer, $admin, $err): void {
            $o = ['storage' => $dir, 'anonymous' => true];
            dispatch_request('POST', '/agentntfy/existing', [], $o + ['body' => 'x']);
            $res = $issue($dir, 'existing');
            assert_same([409, 'topic_taken'], [$res['status'], $err($res)], 'anonymous cannot claim an existing topic');

            $tok = json_decode($issue($dir, 'mine')['body'], true)['token'];
            $res = $issue($dir, 'mine');
            assert_same([409, 'topic_taken'], [$res['status'], $err($res)], 'second anonymous claim');
            assert_same(201, $issue($dir, 'mine', $bearer($tok))['status'], 'token holder adds a token');
            $res = $issue($dir, 'yours', $bearer($tok));
            assert_same([403, 'forbidden'], [$res['status'], $err($res)], 'token holder for another topic');

            assert_same(201, $issue($dir, 'existing', $admin)['status'], 'admin claims an existing topic');
            assert_same(201, $issue($dir, 'mine', $admin)['status'], 'admin adds to a claimed topic');
            assert_same(400, $issue($dir, 'bad.topic')['status']);
            assert_same(400, $issue($dir, 'api')['status'], 'reserved name');
            $res = dispatch_request('POST', '/agentntfy/api/tokens', ['Content-Type' => 'application/json'], $o + ['body' => '{}']);
            assert_same(400, $res['status'], 'missing topic');
            assert_same(401, $issue($dir, 'x', $bearer('wrong'))['status'], 'invalid token is not anonymous');
        });
    },
    'revoking tokens; the last one reopens the topic' => function () use ($withDir, $issue, $bearer, $admin, $err): void {
        $withDir(function (string $dir) use ($issue, $bearer, $admin, $err): void {
            $o = ['storage' => $dir, 'anonymous' => true];
            $one = json_decode($issue($dir, 'rev')['body'], true);
            $two = json_decode($issue($dir, 'rev', $bearer($one['token']))['body'], true);
            $other = json_decode($issue($dir, 'elsewhere')['body'], true);

            $res = dispatch_request('DELETE', "/agentntfy/api/tokens/{$other['id']}", $bearer($one['token']), $o);
            assert_same([403, 'forbidden'], [$res['status'], $err($res)], 'cannot revoke another topic token');
            assert_same(401, dispatch_request('DELETE', "/agentntfy/api/tokens/{$one['id']}", [], $o)['status'], 'anonymous cannot revoke');

            $res = dispatch_request('DELETE', "/agentntfy/api/tokens/{$one['id']}", $bearer($two['token']), $o);
            assert_same([200, $one['id']], [$res['status'], json_decode($res['body'], true)['revoked'] ?? null]);
            assert_same(401, dispatch_request('POST', '/agentntfy/rev', $bearer($one['token']), $o + ['body' => 'x'])['status'], 'revoked token stops working');
            assert_same(401, dispatch_request('POST', '/agentntfy/rev', [], $o + ['body' => 'x'])['status'], 'still claimed by the second token');

            $res = dispatch_request('DELETE', "/agentntfy/api/tokens/{$one['id']}", $admin, $o);
            assert_same([404, 'token_not_found'], [$res['status'], $err($res)]);
            assert_same(404, dispatch_request('DELETE', '/agentntfy/api/tokens/not-an-id', $admin, $o)['status']);

            assert_same(200, dispatch_request('DELETE', "/agentntfy/api/tokens/{$two['id']}", $admin, $o)['status'], 'admin revokes');
            assert_same(200, dispatch_request('POST', '/agentntfy/rev', [], $o + ['body' => 'x'])['status'], 'topic open again');
        });
    },
    'token store limit and issuance rate limit' => function () use ($withDir, $issue, $admin, $err): void {
        $withDir(function (string $dir) use ($issue, $admin, $err): void {
            assert_same(201, $issue($dir, 'a1', [], ['max_tokens' => 2])['status']);
            assert_same(201, $issue($dir, 'a2', [], ['max_tokens' => 2])['status']);
            $res = $issue($dir, 'a3', $admin, ['max_tokens' => 2]);
            assert_same([507, 'token_limit_reached'], [$res['status'], $err($res)]);
        });
        $withDir(function (string $dir) use ($issue, $admin): void {
            $now = 1000.0;
            $limiter = new RateLimiter("$dir/ratelimit", 2, 360, function () use (&$now): float { return $now; });
            $o = ['token_limiter' => $limiter, 'client_ip' => '198.51.100.7'];
            $r1 = json_decode($issue($dir, 'r1', [], $o)['body'], true)['token'];
            assert_same(409, $issue($dir, 'r1', [], $o)['status'], 'a refused attempt still counts');
            assert_same(429, $issue($dir, 'r3', [], $o)['status'], 'third anonymous attempt');
            assert_same(429, $issue($dir, 'r1', ['Authorization' => 'Bearer ' . $r1], $o)['status'], 'token holders share the per-IP allowance');
            assert_same(201, $issue($dir, 'r4', [], ['token_limiter' => $limiter, 'client_ip' => '198.51.100.8'])['status'], 'per client IP');
            assert_same(201, $issue($dir, 'r5', $admin, $o)['status'], 'admin is not rate limited');
            $now += 361;
            assert_same(201, $issue($dir, 'r6', [], $o)['status'], 'refilled');
        });
    },
    'corrupt token store fails closed' => function () use ($withDir): void {
        $withDir(function (string $dir): void {
            file_put_contents("$dir/tokens.json", '{not json');
            $o = ['storage' => $dir, 'anonymous' => true];
            // The exception reaches index.php's handler, which answers 500 internal_error.
            foreach ([['Authorization' => 'Bearer tk_whatever'], []] as $headers) {
                assert_throws(RuntimeException::class, function () use ($headers, $o): void {
                    dispatch_request('POST', '/agentntfy/anything', $headers, $o + ['body' => 'x']);
                }, 'no access decision from a corrupt store');
            }
            assert_true(!is_dir("$dir/topics") || !is_file("$dir/topics/anything.json"), 'nothing was published');
        });
    },
];
