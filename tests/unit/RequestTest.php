<?php
declare(strict_types=1);

use AgentNtfy\Core\Request;

$make = static function (string $uri, array $server = [], string $base = '/agentntfy', int $max = 65536): Request {
    $_SERVER = array_merge(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri], $server);
    $_GET = [];
    return new Request($base, $max);
};

return [
    'subpath root with and without slash maps to /' => function () use ($make): void {
        assert_same('/', $make('/agentntfy')->path());
        assert_same('/', $make('/agentntfy/')->path());
        assert_same('/', $make('/agentntfy/?since=all')->path());
    },
    'topic paths strip base and trailing slash' => function () use ($make): void {
        assert_same('/repo-sync', $make('/agentntfy/repo-sync')->path());
        assert_same('/repo-sync', $make('/agentntfy/repo-sync/')->path());
        assert_same('/repo-sync/json', $make('/agentntfy/repo-sync/json?poll=1')->path());
    },
    'base path prefix must end at a segment boundary' => function () use ($make): void {
        assert_same('/agentntfyx/foo', $make('/agentntfyx/foo')->path());
    },
    'empty base path keeps the URI path' => function () use ($make): void {
        assert_same('/x', $make('/x', [], '')->path());
    },
    'headers come from $_SERVER including CGI-forwarded Authorization' => function () use ($make): void {
        $r = $make('/agentntfy/x', ['HTTP_X_PRIORITY' => '4', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer abc', 'CONTENT_TYPE' => 'application/json']);
        assert_same('4', $r->header('X-Priority'));
        assert_same('Bearer abc', $r->header('authorization'));
        assert_same('application/json', $r->header('content-type'));
    },
    'direct Authorization wins over redirected copy' => function () use ($make): void {
        $r = $make('/agentntfy/x', ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer old', 'HTTP_AUTHORIZATION' => 'Bearer new']);
        assert_same('Bearer new', $r->header('authorization'));
    },
    'declared Content-Length over the limit is detected before reading' => function () use ($make): void {
        assert_true($make('/agentntfy/x', ['CONTENT_LENGTH' => '100000'])->isContentLengthTooLarge());
        assert_same(false, $make('/agentntfy/x', ['CONTENT_LENGTH' => '65536'])->isContentLengthTooLarge());
    },
];
