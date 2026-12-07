<?php
declare(strict_types=1);

use AgentNtfy\Core\ClientIp;
use AgentNtfy\Core\RateLimiter;

const CF = ['173.245.48.0/20', '2400:cb00::/32'];

return [
    'untrusted peer cannot spoof the client IP header' => function (): void {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1'];
        assert_same('203.0.113.9', ClientIp::resolve($server, CF, 'CF-Connecting-IP'));
    },
    'trusted proxy: header used, first valid address' => function (): void {
        $server = ['REMOTE_ADDR' => '173.245.50.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1, 10.0.0.1'];
        assert_same('198.51.100.1', ClientIp::resolve($server, CF, 'CF-Connecting-IP'));
    },
    'trusted proxy with invalid or missing header falls back to REMOTE_ADDR' => function (): void {
        assert_same('173.245.50.7', ClientIp::resolve(['REMOTE_ADDR' => '173.245.50.7', 'HTTP_CF_CONNECTING_IP' => 'not-an-ip'], CF, 'CF-Connecting-IP'));
        assert_same('173.245.50.7', ClientIp::resolve(['REMOTE_ADDR' => '173.245.50.7'], CF, 'CF-Connecting-IP'));
    },
    'no header configured means REMOTE_ADDR' => function (): void {
        assert_same('173.245.50.7', ClientIp::resolve(['REMOTE_ADDR' => '173.245.50.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1'], CF, ''));
    },
    'CIDR matching for IPv4 and IPv6' => function (): void {
        assert_true(ClientIp::inCidr('173.245.63.255', '173.245.48.0/20'), 'v4 last in range');
        assert_true(!ClientIp::inCidr('173.245.64.0', '173.245.48.0/20'), 'v4 just outside');
        assert_true(ClientIp::inCidr('2400:cb00:1234::1', '2400:cb00::/32'), 'v6 in range');
        assert_true(!ClientIp::inCidr('2400:cb01::1', '2400:cb00::/32'), 'v6 outside');
        assert_true(!ClientIp::inCidr('173.245.50.7', '2400:cb00::/32'), 'family mismatch');
        assert_true(ClientIp::inCidr('10.1.2.3', '10.1.2.3'), 'single address');
        assert_true(!ClientIp::inCidr('10.1.2.3', 'garbage/8'), 'garbage CIDR');
    },
    'bucket allows the burst, then throttles with Retry-After' => function (): void {
        $dir = tmp_storage() . '/ratelimit';
        $now = 1000.0;
        $limiter = new RateLimiter($dir, 3, 5, function () use (&$now): float {
            return $now;
        });
        $first = $limiter->consume('1.2.3.4');
        assert_same(['retry' => 0, 'limit' => 3, 'remaining' => 2, 'reset' => 5], $first, 'first consume');
        assert_same(1, $limiter->consume('1.2.3.4')['remaining'], 'counts down');
        assert_same(0, $limiter->consume('1.2.3.4')['remaining'], 'empty after burst');
        $retry = $limiter->consume('1.2.3.4')['retry'];
        assert_true($retry >= 1 && $retry <= 5, "retry-after in 1..5 (got $retry)");
        assert_same(0, $limiter->consume('5.6.7.8')['retry'], 'other keys have their own bucket');
        $now += 5.0;
        assert_same(0, $limiter->consume('1.2.3.4')['retry'], 'one token refilled after 5 s');
        assert_true($limiter->consume('1.2.3.4')['retry'] > 0, 'and only one');
        $now += 1000.0;
        foreach ([1, 2, 3] as $i) {
            assert_same(0, $limiter->consume('1.2.3.4')['retry'], "refill capped at burst ($i)");
        }
        assert_true($limiter->consume('1.2.3.4')['retry'] > 0, 'cap is the burst');
        rm_tree(dirname($dir));
    },
    'defaults are far beyond ntfy.sh: 1000 burst, 10/s refill' => function (): void {
        $dir = tmp_storage() . '/ratelimit';
        $now = 0.0;
        $limiter = new RateLimiter($dir, 1000, 0.1, function () use (&$now): float {
            return $now;
        });
        for ($i = 0; $i < 1000; $i++) {
            if ($limiter->consume('ip:topic')['retry'] !== 0) {
                fail("throttled at publish $i of the burst");
            }
        }
        assert_true($limiter->consume('ip:topic')['retry'] === 1, '1001st waits about 0.1 s (Retry-After rounds up to 1)');
        $now += 1.0;
        for ($i = 0; $i < 10; $i++) {
            assert_same(0, $limiter->consume('ip:topic')['retry'], "10 per second refill ($i)");
        }
        rm_tree(dirname($dir));
    },
    'raw IPs never written to disk' => function (): void {
        $dir = tmp_storage() . '/ratelimit';
        (new RateLimiter($dir, 3, 5))->consume('198.51.100.77');
        $files = glob($dir . '/*') ?: [];
        assert_same(1, count($files));
        assert_true(strpos(basename($files[0]) . file_get_contents($files[0]), '198.51.100.77') === false, 'IP not in name or content');
        rm_tree(dirname($dir));
    },
];
