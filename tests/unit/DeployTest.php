<?php
declare(strict_types=1);

use AgentNtfy\Deploy\ArchiveStager;
use AgentNtfy\Deploy\DeployError;
use AgentNtfy\Deploy\DeployLog;
use AgentNtfy\Deploy\GitHubClient;
use AgentNtfy\Deploy\Signature;
use AgentNtfy\Deploy\Swapper;

require_once __DIR__ . '/deploy_helpers.php';

return [
    // --- Signature -----------------------------------------------------------
    'signature: valid, then never again (replay), then re-signed accepted' => function (): void {
        $dir = tmp_storage();
        $now = 1700000000;
        $sig = new Signature(DEPLOY_SECRET_T, $dir . '/deploy/seen.json', function () use (&$now): int {
            return $now;
        });
        $body = '{"sha":"' . SHA_B . '","mode":"auto"}';
        $header = Signature::sign(DEPLOY_SECRET_T, $now, $body);
        assert_true($sig->verify((string) $now, $header, $body), 'fresh signature passes');
        assert_true(!$sig->verify((string) $now, $header, $body), 'identical request refused (replay)');
        $now += 20;
        assert_true($sig->verify((string) $now, Signature::sign(DEPLOY_SECRET_T, $now, $body), $body), 'same body, new timestamp and signature passes');
        rm_tree($dir);
    },
    'signature: wrong secret, changed body, malformed headers refused' => function (): void {
        $dir = tmp_storage();
        $now = 1700000000;
        $sig = new Signature(DEPLOY_SECRET_T, $dir . '/deploy/seen.json', function () use ($now): int {
            return $now;
        });
        $body = '{"sha":"' . SHA_B . '","mode":"auto"}';
        assert_true(!$sig->verify((string) $now, Signature::sign(str_repeat('x', 64), $now, $body), $body), 'other secret');
        $signed = Signature::sign(DEPLOY_SECRET_T, $now, $body);
        assert_true(!$sig->verify((string) $now, $signed, '{"sha":"' . SHA_B . '","mode":"manual"}'), 'body changed after signing');
        assert_true(!$sig->verify((string) $now, substr($signed, 7), $body), 'missing sha256= prefix');
        assert_true(!$sig->verify('17e8', $signed, $body), 'non-numeric timestamp');
        assert_true(!$sig->verify(null, null, $body), 'missing headers');
        assert_true($sig->verify((string) $now, strtoupper($signed[0]) . substr($signed, 1), $body), 'header case does not matter');
        rm_tree($dir);
    },
    'signature: 300-second window either side' => function (): void {
        $dir = tmp_storage();
        $now = 1700000000;
        $sig = new Signature(DEPLOY_SECRET_T, $dir . '/deploy/seen.json', function () use ($now): int {
            return $now;
        });
        $body = '{"sha":"' . SHA_B . '"}';
        foreach ([-301, 301] as $offset) {
            $ts = $now + $offset;
            assert_true(!$sig->verify((string) $ts, Signature::sign(DEPLOY_SECRET_T, $ts, $body), $body), "offset $offset refused");
        }
        foreach ([-300, 300] as $offset) {
            $ts = $now + $offset;
            assert_true($sig->verify((string) $ts, Signature::sign(DEPLOY_SECRET_T, $ts, $body), $body), "offset $offset accepted");
        }
        rm_tree($dir);
    },
    'signature: remembered signatures expire after 10 minutes, never stored raw' => function (): void {
        $dir = tmp_storage();
        $now = 1700000000;
        $sig = new Signature(DEPLOY_SECRET_T, $dir . '/deploy/seen.json', function () use (&$now): int {
            return $now;
        });
        $signed = Signature::sign(DEPLOY_SECRET_T, $now, 'x');
        assert_true($sig->verify((string) $now, $signed, 'x'));
        assert_true(strpos((string) file_get_contents($dir . '/deploy/seen.json'), substr($signed, 7)) === false, 'signature hashed on disk');
        $now += 700;
        $sig->verify((string) $now, Signature::sign(DEPLOY_SECRET_T, $now, 'y'), 'y');
        assert_same(1, count(json_decode((string) file_get_contents($dir . '/deploy/seen.json'), true)), 'old entry pruned');
        rm_tree($dir);
    },

    // --- GitHub answers --------------------------------------------------------
    'github: compare statuses' => function (): void {
        foreach (['behind', 'identical', 'diverged', 'ahead'] as $status) {
            assert_same($status, GitHubClient::compareStatus(['status' => $status, 'ahead_by' => 0]));
        }
        assert_same(null, GitHubClient::compareStatus(['message' => 'Not Found']));
        assert_same(null, GitHubClient::compareStatus(null));
    },
    'github: latest run of each required check decides' => function (): void {
        $req = ['OpenSpec', 'Front end and API docs', 'PHP 8.0.10 on Docker + Varnish'];
        $run = static function (int $id, string $name, string $conclusion, string $at = '2026-12-08T10:00:00Z', string $status = 'completed'): array {
            return ['id' => $id, 'name' => $name, 'status' => $status, 'conclusion' => $status === 'completed' ? $conclusion : null, 'started_at' => $at];
        };
        $green = [$run(1, 'OpenSpec', 'success'), $run(2, 'Front end and API docs', 'success'), $run(3, 'PHP 8.0.10 on Docker + Varnish', 'success')];
        assert_true(GitHubClient::checksPassedIn($green, $req), 'all success');
        $oneFailed = $green;
        $oneFailed[2] = $run(3, 'PHP 8.0.10 on Docker + Varnish', 'failure');
        assert_true(!GitHubClient::checksPassedIn($oneFailed, $req), 'one failure');
        assert_true(!GitHubClient::checksPassedIn(array_slice($green, 0, 2), $req), 'one missing');
        $inProgress = $green;
        $inProgress[2] = $run(3, 'PHP 8.0.10 on Docker + Varnish', '', '2026-12-08T10:00:00Z', 'in_progress');
        assert_true(!GitHubClient::checksPassedIn($inProgress, $req), 'one in progress');
        $rerun = array_merge($oneFailed, [$run(9, 'PHP 8.0.10 on Docker + Varnish', 'success', '2026-12-08T11:00:00Z')]);
        assert_true(GitHubClient::checksPassedIn($rerun, $req), 'failed, then re-run green');
        $pushFailedLater = array_merge($green, [$run(10, 'PHP 8.0.10 on Docker + Varnish', 'failure', '2026-12-08T11:00:00Z')]);
        assert_true(!GitHubClient::checksPassedIn($pushFailedLater, $req), 'green PR run, then failed push run');
        $prGreenLater = array_merge($oneFailed, [$run(11, 'PHP 8.0.10 on Docker + Varnish', 'success', '2026-12-08T12:00:00Z')]);
        assert_true(GitHubClient::checksPassedIn($prGreenLater, $req), 'failed push run, then green run');
        assert_true(!GitHubClient::checksPassedIn($green, []), 'no required checks configured never passes');
    },

    // --- Archive staging -------------------------------------------------------
    'stager: keeps only the two app folders, strips the top folder' => function (): void {
        $tgz = make_tgz(release_entries('v1', [['tests/run.php', 'x'], ['.github/workflows/ci.yml', 'x']]));
        $staging = sys_get_temp_dir() . '/agentntfy-stage-' . bin2hex(random_bytes(6));
        $files = (new ArchiveStager())->stage($tgz, $staging);
        assert_same([
            'agentntfy_app/config/app.php',
            'agentntfy_app/src/autoload.php',
            'public_html/agentntfy/.htaccess',
            'public_html/agentntfy/assets/app.js',
            'public_html/agentntfy/index.php',
        ], $files);
        assert_same("// app v1\n", file_get_contents($staging . '/public_html/agentntfy/assets/app.js'));
        assert_true(!file_exists($staging . '/README.md') && !file_exists($staging . '/tests'), 'other folders not staged');
        unlink($tgz);
        Swapper::removeTree($staging);
    },
    'stager: hostile entries skipped, nothing outside staging' => function (): void {
        $base = sys_get_temp_dir() . '/agentntfy-hostile-' . bin2hex(random_bytes(6));
        mkdir($base);
        $staging = $base . '/staging';
        $tgz = make_tgz(release_entries('v1', [
            ['agentntfy_app/../../public_html/other/x.php', 'escape'],
            ['agentntfy_app/../../../escaped.txt', 'escape'],
            ['agentntfy_app/./src/dot.php', 'dot'],
            ['agentntfy_app/src/link.php', '', '2', '/etc/passwd'],
            ['agentntfy_app/src/hard.php', '', '1', 'agentntfy-x/agentntfy_app/config/app.php'],
            ['agentntfy_app/config/local.php', 'secret'],
            ['agentntfy_app/storage/topics/t.json', 'data'],
            ['agentntfy_app/storage/.gitkeep', ''],
            ['public_html/agentntfy/assets/' . str_repeat('long-name-', 12) . '.js', 'long'],
        ]));
        $tgz2 = make_tgz([['/abs/agentntfy_app/src/autoload.php', 'abs']]);
        $stager = new ArchiveStager();
        $files = $stager->stage($tgz, $staging);
        foreach (['link.php', 'hard.php', 'local.php', 't.json', '.gitkeep', 'dot.php', 'x.php'] as $bad) {
            foreach ($files as $f) {
                assert_true(basename($f) !== $bad, "$bad skipped");
            }
        }
        assert_true(in_array('public_html/agentntfy/assets/' . str_repeat('long-name-', 12) . '.js', $files, true), 'pax long name honoured');
        assert_true(!file_exists($base . '/escaped.txt') && !file_exists(dirname($base) . '/escaped.txt'), 'no escape');
        assert_true(count($stager->skipped()) >= 7, 'skips recorded');
        assert_throws(DeployError::class, function () use ($stager, $tgz2, $base): void {
            $stager->stage($tgz2, $base . '/staging2');
        }, 'absolute paths only: no release');
        unlink($tgz);
        unlink($tgz2);
        Swapper::removeTree($base);
    },
    'stager: release without index.php or autoload.php is invalid_release' => function (): void {
        $top = 'agentntfy-' . SHA_B . '/';
        $tgz = make_tgz([[$top . 'agentntfy_app/src/autoload.php', '<?php']]);
        $e = assert_throws(DeployError::class, function () use ($tgz): void {
            (new ArchiveStager())->stage($tgz, sys_get_temp_dir() . '/agentntfy-stage-' . bin2hex(random_bytes(6)));
        });
        assert_same('invalid_release', $e->errorCode());
        assert_same(502, $e->httpStatus());
        unlink($tgz);
    },
    'stager: corrupt archive is invalid_release' => function (): void {
        $file = sys_get_temp_dir() . '/agentntfy-bad-' . bin2hex(random_bytes(6)) . '.tar.gz';
        file_put_contents($file, gzencode(str_repeat('A', 2048)));
        $e = assert_throws(DeployError::class, function () use ($file): void {
            (new ArchiveStager())->stage($file, sys_get_temp_dir() . '/agentntfy-stage-' . bin2hex(random_bytes(6)));
        });
        assert_same('invalid_release', $e->errorCode());
        unlink($file);
    },

    // --- Swap ------------------------------------------------------------------
    'swap: first deploy installs, deletes nothing, keeps local.php and storage' => function (): void {
        $tree = live_tree();
        file_put_contents($tree[2] . '/hand-uploaded.php', 'mine');
        $swapper = swapper_for($tree);
        deploy_entries($swapper, release_entries('v1'), SHA_A);
        assert_same("// app v1\n", file_get_contents($tree[2] . '/assets/app.js'));
        assert_same('mine', file_get_contents($tree[2] . '/hand-uploaded.php'), 'files never installed are never deleted');
        assert_same("<?php return ['API_TOKEN' => 'live-secret'];\n", file_get_contents($tree[1] . '/config/local.php'));
        assert_same('{"messages":[]}', file_get_contents($tree[1] . '/storage/topics/t.json'));
        assert_same(SHA_A, $swapper->current()['sha']);
        assert_true(!file_exists($tree[3] . '/swapping'), 'marker removed');
        assert_true(!file_exists($tree[3] . '/backup'), 'backup removed');
        Swapper::removeTree($tree[0]);
    },
    'swap: changed, added and deleted files; modes' => function (): void {
        $tree = live_tree();
        $swapper = swapper_for($tree);
        deploy_entries($swapper, release_entries('v1', [['public_html/agentntfy/old.php', 'old'], ['agentntfy_app/src/Old.php', 'old']]), SHA_A);
        deploy_entries($swapper, release_entries('v2', [['public_html/agentntfy/assets/new/new.css', 'new'], ['agentntfy_app/src/Deploy/New.php', 'new']]), SHA_B);
        assert_same("// app v2\n", file_get_contents($tree[2] . '/assets/app.js'), 'changed');
        assert_true(!file_exists($tree[2] . '/old.php') && !file_exists($tree[1] . '/src/Old.php'), 'deleted');
        assert_same('new', file_get_contents($tree[2] . '/assets/new/new.css'), 'added');
        clearstatcache();
        assert_same('644', decoct(fileperms($tree[2] . '/assets/app.js') & 0777), 'public file 644');
        assert_same('755', decoct(fileperms($tree[2] . '/assets/new') & 0777), 'new public folder 755');
        assert_same('640', decoct(fileperms($tree[1] . '/src/autoload.php') & 0777), 'private file 640');
        assert_same('750', decoct(fileperms($tree[1] . '/src/Deploy') & 0777), 'new private folder 750');
        assert_true(!file_exists($tree[2] . '/assets/app.js.deploy-tmp'), 'no temp files left');
        assert_same("<?php return ['API_TOKEN' => 'live-secret'];\n", file_get_contents($tree[1] . '/config/local.php'));
        Swapper::removeTree($tree[0]);
    },
    'swap: failure mid-swap restores everything and keeps current.json' => function (): void {
        $tree = live_tree();
        deploy_entries(swapper_for($tree), release_entries('v1', [['public_html/agentntfy/old.php', 'old']]), SHA_A);
        $before = [];
        foreach (['/assets/app.js', '/index.php', '/old.php'] as $f) {
            $before[$f] = file_get_contents($tree[2] . $f);
        }
        $failing = swapper_for($tree, function (string $relative): void {
            if ($relative === 'public_html/agentntfy/index.php') {
                throw new \RuntimeException('disk full');
            }
        });
        $e = assert_throws(DeployError::class, function () use ($failing): void {
            deploy_entries($failing, release_entries('v2', [['public_html/agentntfy/added.js', 'x']]), SHA_B);
        });
        assert_same('deploy_failed', $e->errorCode());
        assert_same(500, $e->httpStatus());
        foreach ($before as $f => $content) {
            assert_same($content, file_get_contents($tree[2] . $f), "$f restored");
        }
        assert_true(!file_exists($tree[2] . '/added.js'), 'new file removed');
        assert_same(SHA_A, $failing->current()['sha'], 'current.json keeps the old commit');
        assert_true(!file_exists($tree[3] . '/swapping'), 'marker removed');
        // The old manifest still drives deletion: a later good deploy removes old.php.
        deploy_entries(swapper_for($tree), release_entries('v3'), SHA_B);
        assert_true(!file_exists($tree[2] . '/old.php'), 'manifest kept after the failure');
        Swapper::removeTree($tree[0]);
    },
    'swap: second deploy cannot take the lock' => function (): void {
        $tree = live_tree();
        $one = swapper_for($tree);
        $two = swapper_for($tree);
        assert_true($one->lock(), 'first lock');
        assert_true(!$two->lock(), 'second lock refused');
        $one->unlock();
        assert_true($two->lock(), 'free again');
        $two->unlock();
        Swapper::removeTree($tree[0]);
    },
    'swap: reinstalling the live commit repairs a hand-edited file' => function (): void {
        $tree = live_tree();
        deploy_entries(swapper_for($tree), release_entries('v1'), SHA_A);
        file_put_contents($tree[2] . '/assets/app.js', 'edited by hand');
        deploy_entries(swapper_for($tree), release_entries('v1'), SHA_A);
        assert_same("// app v1\n", file_get_contents($tree[2] . '/assets/app.js'));
        Swapper::removeTree($tree[0]);
    },
    'swap marker: honoured for 60 seconds only' => function (): void {
        $dir = tmp_storage();
        $marker = $dir . '/swapping';
        assert_true(!Swapper::swapping($marker), 'no marker');
        touch($marker, 1000);
        assert_true(Swapper::swapping($marker, 1060), '60 s old: still swapping');
        assert_true(!Swapper::swapping($marker, 1061), '61 s old: ignored');
        rm_tree($dir);
    },

    // --- Log -------------------------------------------------------------------
    'log: one JSON line, no secret, signature or token' => function (): void {
        $dir = tmp_storage();
        $token = 'github_pat_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $log = new DeployLog($dir . '/logs/deploy.log', [DEPLOY_SECRET_T, $token]);
        $sig = Signature::sign(DEPLOY_SECRET_T, 1, 'x');
        $log->write('203.0.113.5', SHA_B, 'auto', 123, 200);
        $log->write('203.0.113.5', SHA_B, 'manual', 124, 502, 'upstream_unavailable', 'curl said ' . DEPLOY_SECRET_T . ' ' . $sig . ' ' . $token . ' ghp_abc123');
        $log->write('not-an-ip', 'main', 'force', -3, 400, 'invalid_request');
        $text = (string) file_get_contents($dir . '/logs/deploy.log');
        $lines = array_map(static function (string $l): array {
            return json_decode($l, true);
        }, array_filter(explode("\n", $text)));
        assert_same(3, count($lines));
        assert_same(['time', 'ip', 'sha', 'mode', 'run_id', 'status', 'error'], array_keys($lines[0]));
        assert_same([SHA_B, 'auto', 123, 200], [$lines[0]['sha'], $lines[0]['mode'], $lines[0]['run_id'], $lines[0]['status']]);
        assert_same([null, null, null, null], [$lines[2]['ip'], $lines[2]['sha'], $lines[2]['mode'], $lines[2]['run_id']], 'invalid values dropped');
        foreach ([DEPLOY_SECRET_T, substr($sig, 7), $token, 'ghp_abc123'] as $secret) {
            assert_true(strpos($text, $secret) === false, 'secret-like value absent');
        }
        rm_tree($dir);
    },
];
