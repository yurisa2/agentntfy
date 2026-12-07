<?php
declare(strict_types=1);

/* topic-access + api-auth: who may publish, poll, list and delete. */

const ADMIN_H = ['Authorization' => 'Bearer unit-token'];

function status_of(string $method, string $uri, array $headers, array $opts, string $body = ''): int
{
    return dispatch_request($method, $uri, $headers, $opts)['status'];
}

return [
    'anonymous publish and poll allowed when ALLOW_ANONYMOUS is on, even with a token set' => function (): void {
        $storage = tmp_storage();
        $opts = ['anonymous' => true, 'storage' => $storage];
        // dispatch_request has no body support for POST; publish via the repository path is covered in HTTP tests.
        assert_same(200, status_of('GET', '/agentntfy/k7qp/json?poll=1', [], $opts), 'anonymous poll');
        assert_same(200, status_of('GET', '/agentntfy/k7qp/raw?poll=1', [], $opts), 'anonymous raw poll');
        assert_same(400, status_of('POST', '/agentntfy/k7qp', [], $opts), 'anonymous publish reaches the controller (empty body -> 400)');
        rm_tree($storage);
    },
    'default install requires the token' => function (): void {
        assert_same(401, status_of('GET', '/agentntfy/k7qp/json?poll=1', [], []), 'poll');
        assert_same(401, status_of('POST', '/agentntfy/k7qp', [], []), 'publish');
    },
    'admin token allowed everything in both modes' => function (): void {
        foreach ([false, true] as $anon) {
            $opts = ['anonymous' => $anon];
            assert_same(200, status_of('GET', '/agentntfy/k7qp/json?poll=1', ADMIN_H, $opts), 'poll');
            assert_same(200, status_of('GET', '/agentntfy/api/topics', ADMIN_H, $opts), 'list');
            assert_same(404, status_of('DELETE', '/agentntfy/missing', ADMIN_H, $opts), 'delete reaches controller');
        }
    },
    'listing and deleting are admin-only even in anonymous mode' => function (): void {
        $opts = ['anonymous' => true];
        assert_same(401, status_of('GET', '/agentntfy/api/topics', [], $opts), 'anonymous list');
        assert_same(401, status_of('DELETE', '/agentntfy/team-chat', [], $opts), 'anonymous delete');
    },
    'wrong token never falls back to anonymous' => function (): void {
        $opts = ['anonymous' => true];
        $bad = ['Authorization' => 'Bearer unit-tokem'];
        assert_same(401, status_of('GET', '/agentntfy/k7qp/json?poll=1', $bad, $opts), 'poll');
        assert_same(401, status_of('POST', '/agentntfy/k7qp', $bad, $opts), 'publish');
        assert_same(401, status_of('GET', '/agentntfy/k7qp/json?poll=1', ['X-Api-Key' => 'nope'], $opts), 'x-api-key');
    },
    'unconfigured server: 503 unless anonymous; admin routes 503 without a token configured' => function (): void {
        assert_same(503, status_of('POST', '/agentntfy/k7qp', [], ['token' => '']), 'publish, closed');
        assert_same(503, status_of('GET', '/agentntfy/k7qp/json?poll=1', ADMIN_H, ['token' => '']), 'any token still 503');
        $anon = ['token' => '', 'anonymous' => true];
        assert_same(200, status_of('GET', '/agentntfy/k7qp/json?poll=1', [], $anon), 'anonymous poll, no token configured');
        assert_same(503, status_of('DELETE', '/agentntfy/k7qp', [], $anon), 'delete without admin configured');
        assert_same(503, status_of('GET', '/agentntfy/api/topics', [], $anon), 'list without admin configured');
    },
];
