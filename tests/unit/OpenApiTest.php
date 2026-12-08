<?php
declare(strict_types=1);

/*
 * Keeps agentntfy_app/openapi/openapi.json in step with the router: every
 * documented operation must be served (not 404/405), every served route must be
 * documented, and probing undocumented methods must be refused.
 */

function openapi_doc(): array
{
    $doc = json_decode((string) file_get_contents(APP_ROOT . '/openapi/openapi.json'), true);
    assert_true(is_array($doc), 'openapi.json parses');
    return $doc;
}

/** Concrete request URI for a documented path template. */
function openapi_uri(string $path): string
{
    $id = strpos($path, '/api/tokens/') === 0 ? 'tok_probe' : 'probeid';
    return '/agentntfy' . str_replace(['{topic}', '{id}'], ['doc-probe', $id], $path);
}

const OPENAPI_EXPECTED = [
    '/'             => ['post'],
    '/health'       => ['get'],
    '/openapi.json' => ['get'],
    '/api/topics'   => ['get'],
    '/{topic}'      => ['post', 'put', 'delete'],
    '/{topic}/json' => ['get'],
    '/{topic}/raw'  => ['get'],
    '/llms.txt'          => ['get'],
    '/api/tokens'        => ['post'],
    '/api/tokens/{id}'   => ['delete'],
    '/{topic}/claim/{id}' => ['post'],
    '/{topic}/state'     => ['get', 'put'],
    '/{topic}/presence'  => ['get', 'put'],
];

const OPENAPI_HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

return [
    'document is OpenAPI 3.0.x' => function (): void {
        $doc = openapi_doc();
        assert_true(strpos((string) $doc['openapi'], '3.0.') === 0, 'openapi version');
    },
    'documented paths and methods match the expected route table' => function (): void {
        $paths = openapi_doc()['paths'];
        $actual = [];
        foreach ($paths as $path => $item) {
            $methods = array_values(array_intersect(OPENAPI_HTTP_METHODS, array_keys($item)));
            sort($methods);
            $actual[$path] = $methods;
        }
        $expected = OPENAPI_EXPECTED;
        foreach ($expected as $path => $methods) {
            sort($methods);
            $expected[$path] = $methods;
        }
        ksort($actual);
        ksort($expected);
        assert_same($expected, $actual);
    },
    'every documented operation is served by the router' => function (): void {
        $auth = ['Authorization' => 'Bearer unit-token', 'Content-Type' => 'application/json'];
        foreach (OPENAPI_EXPECTED as $path => $methods) {
            foreach ($methods as $method) {
                $res = dispatch_request(strtoupper($method), openapi_uri($path), $auth);
                // 404 topic_not_found (DELETE of a missing topic) is a served route; 404 not_found / 405 are not.
                $error = json_decode($res['body'], true)['error'] ?? null;
                assert_true($res['status'] !== 405 && $error !== 'not_found', strtoupper($method) . " $path served (got {$res['status']} {$error})");
            }
        }
    },
    'undocumented methods on documented paths are refused' => function (): void {
        $auth = ['Authorization' => 'Bearer unit-token'];
        foreach (OPENAPI_EXPECTED as $path => $methods) {
            foreach (['get', 'post', 'put', 'delete', 'patch'] as $method) {
                if (in_array($method, $methods, true) || ($path === '/' && $method === 'get') || ($path === '/{topic}' && $method === 'get')) {
                    continue; // GET / and GET /{topic} are the HTML inspector, not API operations
                }
                $res = dispatch_request(strtoupper($method), openapi_uri($path), $auth);
                assert_true(in_array($res['status'], [400, 404, 405], true), strtoupper($method) . " $path refused (got {$res['status']})");
            }
        }
    },
    'served document sets servers from BASE_PATH, not Host' => function (): void {
        foreach (['/agentntfy' => '/agentntfy', '' => '/'] as $base => $expected) {
            $res = dispatch_request('GET', $base . '/openapi.json', ['Host' => 'evil.example'], ['base_path' => $base]);
            assert_same(200, $res['status'], "status for base '$base'");
            $doc = json_decode($res['body'], true);
            assert_same([['url' => $expected]], $doc['servers'], "servers for base '$base'");
        }
    },
    'document is public, even when the server is unconfigured' => function (): void {
        assert_same(200, dispatch_request('GET', '/agentntfy/openapi.json', [], ['token' => ''])['status']);
    },
    'protected operations list both schemes; public ones none' => function (): void {
        $doc = openapi_doc();
        $global = $doc['security'] ?? [];
        foreach (OPENAPI_EXPECTED as $path => $methods) {
            foreach ($methods as $method) {
                $security = $doc['paths'][$path][$method]['security'] ?? $global;
                $names = [];
                foreach ($security as $req) {
                    $names = array_merge($names, array_keys($req));
                }
                sort($names);
                $public = in_array($path, ['/health', '/openapi.json', '/llms.txt'], true);
                assert_same($public ? [] : ['apiKeyAuth', 'bearerAuth'], $names, strtoupper($method) . " $path security");
            }
        }
    },
    'served document marks publish/poll optional only in anonymous mode' => function (): void {
        $open = [['/', 'post'], ['/{topic}', 'post'], ['/{topic}', 'put'], ['/{topic}/json', 'get'], ['/{topic}/raw', 'get'],
            ['/{topic}/claim/{id}', 'post'], ['/{topic}/state', 'get'], ['/{topic}/state', 'put'],
            ['/{topic}/presence', 'get'], ['/{topic}/presence', 'put'], ['/api/tokens', 'post']];
        $adminOnly = [['/api/topics', 'get'], ['/{topic}', 'delete'], ['/api/tokens/{id}', 'delete']];
        foreach ([false, true] as $anon) {
            $doc = json_decode(dispatch_request('GET', '/agentntfy/openapi.json', [], ['anonymous' => $anon])['body'], true);
            foreach ($open as [$path, $method]) {
                $security = $doc['paths'][$path][$method]['security'] ?? $doc['security'];
                assert_same($anon, in_array([], $security, true), strtoupper($method) . " $path optional when anonymous=" . var_export($anon, true));
            }
            foreach ($adminOnly as [$path, $method]) {
                $security = $doc['paths'][$path][$method]['security'] ?? $doc['security'];
                assert_true(!in_array([], $security, true), strtoupper($method) . " $path never optional");
            }
        }
    },
    'publish operations document 429 with Retry-After' => function (): void {
        $doc = openapi_doc();
        assert_true(isset($doc['components']['responses']['RateLimited']['headers']['Retry-After']), 'Retry-After header');
        foreach ([['/', 'post'], ['/{topic}', 'post'], ['/{topic}', 'put'], ['/{topic}/claim/{id}', 'post'],
                  ['/{topic}/state', 'put'], ['/{topic}/presence', 'put'], ['/api/tokens', 'post']] as [$path, $method]) {
            assert_same('#/components/responses/RateLimited', $doc['paths'][$path][$method]['responses']['429']['$ref'] ?? null, strtoupper($method) . " $path 429");
        }
    },
    'poll routes document order, before and X-Next-Before' => function (): void {
        $doc = openapi_doc();
        foreach (['/{topic}/json', '/{topic}/raw'] as $path) {
            $get = $doc['paths'][$path]['get'];
            $refs = array_column($get['parameters'], '$ref');
            assert_true(in_array('#/components/parameters/Order', $refs, true), "$path order");
            assert_true(in_array('#/components/parameters/Before', $refs, true), "$path before");
            assert_same('#/components/headers/NextBefore', $get['responses']['200']['headers']['X-Next-Before']['$ref'] ?? null, "$path X-Next-Before");
        }
        assert_same(['asc', 'desc'], $doc['components']['parameters']['Order']['schema']['enum']);
        assert_same('before', $doc['components']['parameters']['Before']['name']);
    },
    'every emitted error code is documented' => function (): void {
        $documented = openapi_doc()['components']['schemas']['Error']['properties']['error']['enum'];
        $emitted = ['internal_error'];
        foreach (glob(APP_ROOT . '/src/{Core,Controllers}/*.php', GLOB_BRACE) ?: [] as $file) {
            preg_match_all("/Response::error\\('([a-z_]+)'/", (string) file_get_contents($file), $m);
            $emitted = array_merge($emitted, $m[1]);
        }
        foreach (array_unique($emitted) as $code) {
            assert_true(in_array($code, $documented, true), "error code '$code' documented");
        }
    },
];
