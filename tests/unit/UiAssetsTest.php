<?php
declare(strict_types=1);

// Asset URLs carry ?v=<mtime> so a deploy is not hidden by browser or Cloudflare caches.

return [
    'pages version every asset URL by modification time' => function (): void {
        $dir = sys_get_temp_dir() . '/agentntfy-assets-' . bin2hex(random_bytes(4));
        mkdir($dir);
        foreach (['app.js' => 1700000001, 'style.css' => 1700000002, 'ct1.js' => 1700000003] as $name => $mtime) {
            file_put_contents("$dir/$name", '/* test */');
            touch("$dir/$name", $mtime);
        }
        foreach (['/agentntfy/', '/agentntfy/build-status'] as $uri) {
            $html = dispatch_request('GET', $uri, [], ['assets_dir' => $dir])['body'];
            assert_true(strpos($html, 'src="/agentntfy/assets/app.js?v=1700000001"') !== false, "$uri app.js");
            assert_true(strpos($html, 'href="/agentntfy/assets/style.css?v=1700000002"') !== false, "$uri style.css");
            assert_true(strpos($html, 'data-ct1-src="/agentntfy/assets/ct1.js?v=1700000003"') !== false, "$uri ct1.js");
        }
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    },
    'a missing asset falls back to the plain URL' => function (): void {
        $html = dispatch_request('GET', '/agentntfy/', [], ['assets_dir' => '/nonexistent'])['body'];
        assert_true(strpos($html, 'src="/agentntfy/assets/app.js"') !== false, 'plain app.js');
        $html = dispatch_request('GET', '/agentntfy/')['body'];
        assert_true(strpos($html, 'href="/agentntfy/assets/style.css"') !== false, 'no assets dir: plain style.css');
    },
];
