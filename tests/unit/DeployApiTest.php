<?php
declare(strict_types=1);

use AgentNtfy\Controllers\DeployController;
use AgentNtfy\Core\RateLimiter;
use AgentNtfy\Deploy\ArchiveStager;
use AgentNtfy\Deploy\DeployError;
use AgentNtfy\Deploy\DeployLog;
use AgentNtfy\Deploy\GitHubApi;
use AgentNtfy\Deploy\Signature;
use AgentNtfy\Deploy\Swapper;

require_once __DIR__ . '/deploy_helpers.php';

const SHA_C = 'cccccccccccccccccccccccccccccccccccccccc';

/** Answers like GitHub would, from in-memory facts; records calls. */
final class FakeGitHub implements GitHubApi
{
    /** @var array<string, bool> */
    public array $onBranch = [];
    /** @var array<string, bool> */
    public array $green = [];
    /** @var array<string, string> "base...head" => status */
    public array $relations = [];
    /** @var array<string, string> sha => .tar.gz path */
    public array $archives = [];
    public ?DeployError $failWith = null;
    public int $downloads = 0;
    public int $calls = 0;

    public function isOnBranch(string $sha): bool
    {
        $this->maybeFail();
        return $this->onBranch[$sha] ?? false;
    }

    public function checksPassed(string $sha): bool
    {
        $this->maybeFail();
        return $this->green[$sha] ?? false;
    }

    public function relation(string $base, string $head): string
    {
        $this->maybeFail();
        return $this->relations[$base . '...' . $head] ?? 'diverged';
    }

    public function downloadArchive(string $sha, string $destination): void
    {
        $this->maybeFail();
        $this->downloads++;
        copy($this->archives[$sha], $destination);
    }

    private function maybeFail(): void
    {
        $this->calls++;
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
    }
}

/** A deploy environment: live tree, storage, fake GitHub where A < B < C are green on main. */
function deploy_env(): array
{
    $tree = live_tree();
    $storage = tmp_storage();
    $gh = new FakeGitHub();
    foreach ([SHA_A => 'v1', SHA_B => 'v2', SHA_C => 'v3'] as $sha => $version) {
        $gh->onBranch[$sha] = true;
        $gh->green[$sha] = true;
        $gh->archives[$sha] = make_tgz(release_entries($version, [['public_html/agentntfy/only-' . $version . '.txt', $version]]));
    }
    $gh->relations = [
        SHA_A . '...' . SHA_B => 'ahead', SHA_A . '...' . SHA_C => 'ahead', SHA_B . '...' . SHA_C => 'ahead',
        SHA_B . '...' . SHA_A => 'behind', SHA_C . '...' . SHA_A => 'behind', SHA_C . '...' . SHA_B => 'behind',
    ];
    return ['tree' => $tree, 'storage' => $storage, 'gh' => $gh, 'limiter' => new RateLimiter($storage . '/ratelimit', 5, 600)];
}

function deploy_controller(array $env, string $secret = DEPLOY_SECRET_T, ?callable $beforeWrite = null): DeployController
{
    $state = $env['tree'][3];
    return new DeployController(
        $secret,
        new Signature($secret, $state . '/seen.json'),
        $env['gh'],
        new ArchiveStager(),
        new Swapper(['agentntfy_app/' => $env['tree'][1], 'public_html/agentntfy/' => $env['tree'][2]], $state, 0, $beforeWrite),
        new DeployLog($env['storage'] . '/logs/deploy.log', [$secret]),
        $env['limiter'],
        '203.0.113.7'
    );
}

/** Sends a deploy request; $body is an array (JSON-encoded) or a raw string. */
function send_deploy(array $env, $body, array $opts = []): array
{
    $raw = is_array($body) ? json_encode($body) : (string) $body;
    // Each request gets its own timestamp: an identical body signed in the same second
    // would carry the same signature, which the server rightly refuses as a replay.
    static $n = 0;
    $ts = $opts['ts'] ?? time() - ($n++ % 250);
    $headers = $opts['headers'] ?? [
        'X-Deploy-Timestamp' => (string) $ts,
        'X-Deploy-Signature' => Signature::sign($opts['secret'] ?? DEPLOY_SECRET_T, $ts, $opts['signed_body'] ?? $raw),
    ];
    return dispatch_request($opts['method'] ?? 'POST', '/agentntfy/api/deploy', $headers, [
        'storage' => $env['storage'],
        'body' => $raw,
        'deploy' => $opts['controller'] ?? deploy_controller($env),
        'deploy_state' => $env['tree'][3] . '/current.json',
    ]);
}

function health_version(array $env): string
{
    $r = dispatch_request('GET', '/agentntfy/health', [], ['storage' => $env['storage'], 'deploy_state' => $env['tree'][3] . '/current.json']);
    return json_decode($r['body'], true)['version'];
}

function log_lines(array $env): array
{
    $file = $env['storage'] . '/logs/deploy.log';
    return is_file($file) ? array_map(static function (string $l): array {
        return json_decode($l, true);
    }, array_values(array_filter(explode("\n", (string) file_get_contents($file))))) : [];
}

function drop_env(array $env): void
{
    foreach ($env['gh']->archives as $file) {
        @unlink($file);
    }
    Swapper::removeTree($env['tree'][0]);
    rm_tree($env['storage']);
}

return [
    'off: no DEPLOY_SECRET means 404 not_found, like an unknown route' => function (): void {
        foreach (['POST', 'GET'] as $method) {
            $r = dispatch_request($method, '/agentntfy/api/deploy', [], ['body' => '{}']);
            assert_same([404, '{"error":"not_found"}'], [$r['status'], trim($r['body'])], $method);
        }
    },
    'off: a short secret is 404 too, and logged as deploy_secret_too_short' => function (): void {
        $env = deploy_env();
        $r = send_deploy($env, ['sha' => SHA_A], ['controller' => deploy_controller($env, str_repeat('s', 20)), 'secret' => str_repeat('s', 20)]);
        assert_same([404, '{"error":"not_found"}'], [$r['status'], trim($r['body'])]);
        assert_same('deploy_secret_too_short', log_lines($env)[0]['error']);
        assert_same(0, $env['gh']->calls, 'nothing asked of GitHub');
        drop_env($env);
    },
    'on: other methods get 405' => function (): void {
        $env = deploy_env();
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $r = send_deploy($env, ['sha' => SHA_A], ['method' => $method]);
            assert_same([405, '{"error":"method_not_allowed"}'], [$r['status'], trim($r['body'])], $method);
        }
        drop_env($env);
    },
    'deploy: first auto deploy, then unchanged, health reports the version' => function (): void {
        $env = deploy_env();
        assert_same('unknown', health_version($env), 'never self-deployed');
        $r = send_deploy($env, ['sha' => SHA_A, 'mode' => 'auto', 'run_id' => 41]);
        assert_same(200, $r['status'], $r['body']);
        assert_same(['status' => 'deployed', 'version' => SHA_A, 'previous' => 'unknown'], json_decode($r['body'], true));
        assert_same(SHA_A, health_version($env));
        assert_same('v1', file_get_contents($env['tree'][2] . '/only-v1.txt'));
        $r = send_deploy($env, ['sha' => SHA_A]);
        assert_same(['status' => 'unchanged', 'version' => SHA_A], json_decode($r['body'], true), 'mode defaults to auto');
        assert_same(1, $env['gh']->downloads, 'unchanged downloads nothing');
        $line = log_lines($env)[0];
        assert_same([SHA_A, 'auto', 41, 200, null], [$line['sha'], $line['mode'], $line['run_id'], $line['status'], $line['error']]);
        drop_env($env);
    },
    'deploy: newer commit replaces files and reports the previous one' => function (): void {
        $env = deploy_env();
        send_deploy($env, ['sha' => SHA_A]);
        $r = send_deploy($env, ['sha' => SHA_B, 'run_id' => 42]);
        assert_same(['status' => 'deployed', 'version' => SHA_B, 'previous' => SHA_A], json_decode($r['body'], true));
        assert_true(!file_exists($env['tree'][2] . '/only-v1.txt') && is_file($env['tree'][2] . '/only-v2.txt'), 'old file gone, new file in');
        assert_same("<?php return ['API_TOKEN' => 'live-secret'];\n", file_get_contents($env['tree'][1] . '/config/local.php'));
        drop_env($env);
    },
    'signature: stale, wrong secret, changed body and replay are 401' => function (): void {
        $env = deploy_env();
        $body = ['sha' => SHA_A, 'mode' => 'auto'];
        assert_same(401, send_deploy($env, $body, ['ts' => time() - 301])['status'], 'stale');
        assert_same(401, send_deploy($env, $body, ['secret' => str_repeat('z', 64)])['status'], 'wrong secret');
        assert_same(401, send_deploy($env, ['sha' => SHA_A, 'mode' => 'manual'], ['signed_body' => json_encode($body)])['status'], 'changed body');
        $env['limiter'] = null; // isolate replay from the guess limit
        $ts = time();
        $headers = ['X-Deploy-Timestamp' => (string) $ts, 'X-Deploy-Signature' => Signature::sign(DEPLOY_SECRET_T, $ts, json_encode($body))];
        assert_same(200, send_deploy($env, $body, ['headers' => $headers])['status'], 'first use');
        $r = send_deploy($env, $body, ['headers' => $headers]);
        assert_same([401, '{"error":"unauthorized"}'], [$r['status'], trim($r['body'])], 'replay');
        assert_same(1, $env['gh']->downloads, 'nothing downloaded for refused requests');
        drop_env($env);
    },
    'body: malformed commit, unknown mode, extra keys and bad run_id are 400' => function (): void {
        $env = deploy_env();
        foreach ([
            ['sha' => 'main'],
            ['sha' => strtoupper(SHA_A)],
            ['sha' => SHA_A, 'mode' => 'force'],
            ['sha' => SHA_A, 'branch' => 'main'],
            ['sha' => SHA_A, 'run_id' => '41'],
            ['sha' => SHA_A, 'run_id' => 0],
            [SHA_A],
        ] as $i => $body) {
            $r = send_deploy($env, $body);
            assert_same([400, '{"error":"invalid_request"}'], [$r['status'], trim($r['body'])], "body $i");
        }
        assert_same(400, send_deploy($env, 'not json')['status'], 'not JSON');
        assert_same(0, $env['gh']->calls);
        drop_env($env);
    },
    'rate limit: sixth wrong signature is 429, even a valid one is then refused unchecked' => function (): void {
        $env = deploy_env();
        for ($i = 1; $i <= 5; $i++) {
            assert_same(401, send_deploy($env, ['sha' => SHA_A], ['secret' => str_repeat('g', 64)])['status'], "guess $i");
        }
        $r = send_deploy($env, ['sha' => SHA_A], ['secret' => str_repeat('g', 64)]);
        assert_same([429, '{"error":"rate_limited"}'], [$r['status'], trim($r['body'])], 'sixth');
        assert_same(429, send_deploy($env, ['sha' => SHA_A])['status'], 'signature not checked while limited');
        assert_same(5, count(log_lines($env)), '429s are not logged');
        drop_env($env);
    },
    'rate limit: successful requests do not use up the bucket' => function (): void {
        $env = deploy_env();
        for ($i = 0; $i < 7; $i++) {
            assert_same(200, send_deploy($env, ['sha' => SHA_A])['status'], "request $i");
        }
        drop_env($env);
    },
    'github: other branch or red commit is 412, unreachable is 502, retry signed afresh works' => function (): void {
        $env = deploy_env();
        $env['gh']->onBranch[SHA_C] = false;
        $r = send_deploy($env, ['sha' => SHA_C]);
        assert_same([412, '{"error":"commit_not_deployable"}'], [$r['status'], trim($r['body'])], 'other branch');
        $env['gh']->onBranch[SHA_C] = true;
        $env['gh']->green[SHA_C] = false;
        assert_same(412, send_deploy($env, ['sha' => SHA_C])['status'], 'red');
        $env['gh']->green[SHA_C] = true;
        $env['gh']->failWith = DeployError::upstream('rate limited by GitHub');
        $r = send_deploy($env, ['sha' => SHA_C], ['ts' => time() - 20]);
        assert_same([502, '{"error":"upstream_unavailable"}'], [$r['status'], trim($r['body'])], 'unreachable');
        $env['gh']->failWith = null;
        assert_same(200, send_deploy($env, ['sha' => SHA_C])['status'], 're-signed retry deploys');
        assert_same('v3', file_get_contents($env['tree'][2] . '/only-v3.txt'), 'C installed');
        drop_env($env);
    },
    'order: auto refuses an older commit, manual rolls back and repairs' => function (): void {
        $env = deploy_env();
        send_deploy($env, ['sha' => SHA_B]);
        $r = send_deploy($env, ['sha' => SHA_A, 'mode' => 'auto']);
        assert_same([409, '{"error":"older_than_live"}'], [$r['status'], trim($r['body'])], 'older run finishing last');
        assert_same(SHA_B, health_version($env), 'B stays live');
        $r = send_deploy($env, ['sha' => SHA_A, 'mode' => 'manual']);
        assert_same(['status' => 'deployed', 'version' => SHA_A, 'previous' => SHA_B], json_decode($r['body'], true), 'manual rollback');
        file_put_contents($env['tree'][2] . '/assets/app.js', 'edited by hand');
        $r = send_deploy($env, ['sha' => SHA_A, 'mode' => 'manual']);
        assert_same('deployed', json_decode($r['body'], true)['status'], 'manual repair of the live commit');
        assert_same("// app v1\n", file_get_contents($env['tree'][2] . '/assets/app.js'));
        drop_env($env);
    },
    'concurrency: a running deploy makes the next one 409 deploy_in_progress' => function (): void {
        $env = deploy_env();
        $holder = new Swapper(['agentntfy_app/' => $env['tree'][1], 'public_html/agentntfy/' => $env['tree'][2]], $env['tree'][3], 0);
        assert_true($holder->lock());
        $r = send_deploy($env, ['sha' => SHA_A]);
        assert_same([409, '{"error":"deploy_in_progress"}'], [$r['status'], trim($r['body'])]);
        $holder->unlock();
        drop_env($env);
    },
    'release: oversized or incomplete archive is 502 invalid_release, live files kept' => function (): void {
        $env = deploy_env();
        send_deploy($env, ['sha' => SHA_A]);
        $env['gh']->failWith = DeployError::invalidRelease('archive larger than 20971520 bytes');
        $r = send_deploy($env, ['sha' => SHA_B]);
        assert_same([502, '{"error":"invalid_release"}'], [$r['status'], trim($r['body'])], 'oversized');
        $env['gh']->failWith = null;
        $env['gh']->archives[SHA_B] = make_tgz([['agentntfy-x/agentntfy_app/src/autoload.php', '<?php']]);
        $r = send_deploy($env, ['sha' => SHA_B]);
        assert_same([502, '{"error":"invalid_release"}'], [$r['status'], trim($r['body'])]);
        assert_same(SHA_A, health_version($env));
        assert_true(is_file($env['tree'][2] . '/only-v1.txt'), 'live files kept');
        assert_true(!is_dir($env['tree'][3] . '/staging/' . SHA_B) && !is_file($env['tree'][3] . '/tmp/' . SHA_B . '.tar.gz'), 'staging and download cleaned up');
        drop_env($env);
    },
    'swap failure: 500 deploy_failed, previous files back, cause logged without secrets' => function (): void {
        $env = deploy_env();
        send_deploy($env, ['sha' => SHA_A]);
        $controller = deploy_controller($env, DEPLOY_SECRET_T, function (string $relative): void {
            if ($relative === 'public_html/agentntfy/index.php') {
                throw new \RuntimeException('disk full near ' . DEPLOY_SECRET_T);
            }
        });
        $r = send_deploy($env, ['sha' => SHA_B, 'run_id' => 77], ['controller' => $controller]);
        assert_same([500, '{"error":"deploy_failed"}'], [$r['status'], trim($r['body'])]);
        assert_same("// app v1\n", file_get_contents($env['tree'][2] . '/assets/app.js'));
        assert_same(SHA_A, health_version($env));
        $last = log_lines($env)[1];
        assert_same([SHA_B, 77, 500, 'deploy_failed'], [$last['sha'], $last['run_id'], $last['status'], $last['error']]);
        assert_true(strpos($last['cause'], 'disk full') !== false && strpos($last['cause'], DEPLOY_SECRET_T) === false, 'cause kept, secret redacted');
        drop_env($env);
    },
];
