<?php
declare(strict_types=1);

use AgentNtfy\Core\RateLimiter;

/* abuse-limits: Per-topic write ceiling (IP-independent). */

/** Frozen-clock limiter so refills never happen mid-test. */
function frozen_limiter(string $dir, int $burst): RateLimiter
{
    return new RateLimiter($dir, $burst, 30, static function (): float {
        return 1000.0;
    });
}

/** Anonymous publish of $body to $topic as $ip, sharing storage and limiters. */
function ceiling_publish(array $ctx, string $topic, string $ip, string $body = 'x', array $headers = []): int
{
    return dispatch_request('POST', '/agentntfy/' . $topic, $headers + ['Content-Type' => 'text/plain'], [
        'storage'       => $ctx['storage'],
        'anonymous'     => true,
        'limiter'       => $ctx['client'],
        'topic_limiter' => $ctx['topic'],
        'client_ip'     => $ip,
        'body'          => $body,
    ])['status'];
}

function ceiling_ctx(int $clientBurst, int $topicBurst): array
{
    $storage = tmp_storage();
    return [
        'storage' => $storage,
        'client'  => frozen_limiter($storage . '/ratelimit', $clientBurst),
        'topic'   => frozen_limiter($storage . '/ratelimit', $topicBurst),
    ];
}

return [
    'forged client IPs cannot flood a topic' => function (): void {
        $ctx = ceiling_ctx(1000, 5);
        for ($i = 1; $i <= 5; $i++) {
            assert_same(200, ceiling_publish($ctx, 'dev-chat', "198.51.100.$i"), "publish $i from its own IP");
        }
        assert_same(429, ceiling_publish($ctx, 'dev-chat', '198.51.100.6'), '6th distinct IP hits the topic ceiling');
        rm_tree($ctx['storage']);
    },
    'throttled client cannot drain the topic ceiling' => function (): void {
        $ctx = ceiling_ctx(1, 3);
        assert_same(200, ceiling_publish($ctx, 'dev-chat', '203.0.113.1'), "A's first publish");
        for ($i = 2; $i <= 5; $i++) {
            assert_same(429, ceiling_publish($ctx, 'dev-chat', '203.0.113.1'), "A's publish $i refused by its own bucket");
        }
        assert_same(200, ceiling_publish($ctx, 'dev-chat', '203.0.113.2'), 'B still gets through');
        assert_same(200, ceiling_publish($ctx, 'dev-chat', '203.0.113.3'), 'and C: A spent only one ceiling token');
        rm_tree($ctx['storage']);
    },
    'other topics unaffected by a full ceiling' => function (): void {
        $ctx = ceiling_ctx(1000, 1);
        assert_same(200, ceiling_publish($ctx, 'a', '198.51.100.1'));
        assert_same(429, ceiling_publish($ctx, 'a', '198.51.100.2'), 'ceiling of a used up');
        assert_same(200, ceiling_publish($ctx, 'b', '198.51.100.2'), 'topic b has its own ceiling');
        rm_tree($ctx['storage']);
    },
    'admin token bypasses the ceiling' => function (): void {
        $ctx = ceiling_ctx(1000, 1);
        assert_same(200, ceiling_publish($ctx, 'a', '198.51.100.1'));
        assert_same(429, ceiling_publish($ctx, 'a', '198.51.100.2'));
        assert_same(200, ceiling_publish($ctx, 'a', '198.51.100.2', 'x', ['Authorization' => 'Bearer unit-token']), 'admin publish');
        rm_tree($ctx['storage']);
    },
    'refused publish is not stored' => function (): void {
        $ctx = ceiling_ctx(1000, 1);
        ceiling_publish($ctx, 'dev-chat', '198.51.100.1', 'kept');
        assert_same(429, ceiling_publish($ctx, 'dev-chat', '198.51.100.2', 'dropped'));
        $poll = dispatch_request('GET', '/agentntfy/dev-chat/json?poll=1', [], ['storage' => $ctx['storage'], 'anonymous' => true]);
        assert_true(strpos($poll['body'], 'kept') !== false, 'first message stored');
        assert_true(strpos($poll['body'], 'dropped') === false, 'refused message absent');
        rm_tree($ctx['storage']);
    },
    'JSON root publish shares the topic ceiling' => function (): void {
        $ctx = ceiling_ctx(1000, 1);
        assert_same(200, ceiling_publish($ctx, 'dev-chat', '198.51.100.1'));
        $status = dispatch_request('POST', '/agentntfy/', ['Content-Type' => 'application/json'], [
            'storage' => $ctx['storage'], 'anonymous' => true, 'limiter' => $ctx['client'],
            'topic_limiter' => $ctx['topic'], 'client_ip' => '198.51.100.2',
            'body' => '{"topic":"dev-chat","message":"y"}',
        ])['status'];
        assert_same(429, $status, 'JSON publish to the same topic refused');
        rm_tree($ctx['storage']);
    },
];
