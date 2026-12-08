<?php
declare(strict_types=1);

// Shared by DeployTest.php and DeployApiTest.php (not a test file itself).

use AgentNtfy\Deploy\ArchiveStager;
use AgentNtfy\Deploy\Swapper;

const DEPLOY_SECRET_T = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/** One tar header block (ustar) for $name. */
function tar_header(string $name, int $size, string $type = '0', string $link = ''): string
{
    $h = str_pad(substr($name, 0, 100), 100, "\0")
        . str_pad('0000644', 7, '0', STR_PAD_LEFT) . "\0"
        . "0000000\0" . "0000000\0"
        . str_pad(decoct($size), 11, '0', STR_PAD_LEFT) . "\0"
        . str_pad(decoct(1700000000), 11, '0', STR_PAD_LEFT) . "\0"
        . '        '
        . $type
        . str_pad($link, 100, "\0")
        . "ustar\0" . '00'
        . str_pad('', 32, "\0") . str_pad('', 32, "\0")
        . str_pad('', 8, "\0") . str_pad('', 8, "\0")
        . str_pad('', 155, "\0");
    $h = str_pad($h, 512, "\0");
    $sum = 0;
    for ($i = 0; $i < 512; $i++) {
        $sum += ord($h[$i]);
    }
    return substr_replace($h, str_pad(decoct($sum), 6, '0', STR_PAD_LEFT) . "\0 ", 148, 8);
}

function tar_data(string $data): string
{
    return $data . str_repeat("\0", (512 - strlen($data) % 512) % 512);
}

/**
 * Writes a .tar.gz with entries [name, content, type = '0', link = ''] and returns its path.
 * Names longer than 100 bytes get a pax "x" header, as git archive writes them.
 */
function make_tgz(array $entries): string
{
    $tar = tar_header('pax_global_header', 52, 'g') . tar_data("52 comment=" . str_repeat('c', 40) . "\n");
    foreach ($entries as $entry) {
        [$name, $content] = $entry;
        $type = $entry[2] ?? '0';
        $link = $entry[3] ?? '';
        if (strlen($name) > 100) {
            $record = ' path=' . $name . "\n";
            $len = strlen($record) + strlen((string) (strlen($record) + 2));
            $len = strlen($record) + strlen((string) $len);
            $pax = $len . $record;
            $tar .= tar_header('PaxHeader', strlen($pax), 'x') . tar_data($pax);
        }
        $size = $type === '0' ? strlen($content) : 0;
        $tar .= tar_header($name, $size, $type, $link) . ($size > 0 ? tar_data($content) : '');
    }
    $tar .= str_repeat("\0", 1024);
    $file = sys_get_temp_dir() . '/agentntfy-tgz-' . bin2hex(random_bytes(6)) . '.tar.gz';
    file_put_contents($file, gzencode($tar));
    return $file;
}

/** A minimal valid release (top folder "agentntfy-<sha>/") plus $extra entries. */
function release_entries(string $version, array $extra = []): array
{
    $top = 'agentntfy-' . SHA_B . '/';
    return array_merge([
        [$top, '', '5'],
        [$top . 'README.md', 'readme'],
        [$top . 'public_html/agentntfy/index.php', "<?php // $version\n"],
        [$top . 'public_html/agentntfy/.htaccess', "RewriteEngine On\n"],
        [$top . 'public_html/agentntfy/assets/app.js', "// app $version\n"],
        [$top . 'agentntfy_app/src/autoload.php', "<?php // autoload $version\n"],
        [$top . 'agentntfy_app/config/app.php', "<?phpreturn []; // $version\n"],
    ], array_map(static function (array $e) use ($top): array {
        $e[0] = $top . $e[0];
        return $e;
    }, $extra));
}

/** A live tree: [rootDir, appDir, publicDir, stateDir] with local.php and storage files. */
function live_tree(): array
{
    $root = sys_get_temp_dir() . '/agentntfy-live-' . bin2hex(random_bytes(6));
    $app = $root . '/agentntfy_app';
    $public = $root . '/public_html/agentntfy';
    mkdir($app . '/config', 0777, true);
    mkdir($app . '/storage/topics', 0777, true);
    mkdir($public, 0777, true);
    file_put_contents($app . '/config/local.php', "<?php return ['API_TOKEN' => 'live-secret'];\n");
    file_put_contents($app . '/storage/topics/t.json', '{"messages":[]}');
    return [$root, $app, $public, $app . '/storage/deploy'];
}

function swapper_for(array $tree, ?callable $beforeWrite = null): Swapper
{
    return new Swapper(['agentntfy_app/' => $tree[1], 'public_html/agentntfy/' => $tree[2]], $tree[3], 0, $beforeWrite);
}

/** Stages $entries and swaps them in under the lock; returns the staged file list. */
function deploy_entries(Swapper $swapper, array $entries, string $sha): array
{
    $tgz = make_tgz($entries);
    $staging = $swapper->stateDir() . '/staging-' . bin2hex(random_bytes(4));
    $files = (new ArchiveStager())->stage($tgz, $staging);
    unlink($tgz);
    assert_true($swapper->lock(), 'lock taken');
    try {
        $swapper->swap($staging, $files, ['sha' => $sha, 'previous' => null, 'mode' => 'auto', 'run_id' => 1, 'deployed_at' => 'now']);
    } finally {
        $swapper->unlock();
        Swapper::removeTree($staging);
    }
    return $files;
}
