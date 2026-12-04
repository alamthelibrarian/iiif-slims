<?php
require __DIR__ . '/../src/ManifestBuilder.php';

$failed = 0;
function check(string $name, bool $ok) { global $failed; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $failed++; }

// 1x1 PNG; getimagesize() reads the content, not the extension.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
$root = sys_get_temp_dir() . '/iiif-test-' . getmypid();
foreach (['p10', 'p2', 'broken'] as $name) {
    mkdir("$root/$name", 0777, true);
    file_put_contents("$root/$name/preview.jpg", $png);
    if ($name !== 'broken') {
        file_put_contents("$root/$name/info.json", json_encode(['id' => "https://x.test/images/iiif/1/$name", 'width' => 3000, 'height' => 4200, 'profile' => 'level0']));
    }
}

$pages = IiifManifestBuilder::scanPages($root);
check('incomplete pages are skipped', count($pages) === 2);
check('natural order puts p2 before p10', substr($pages[0]['service'], -2) === 'p2');
check('missing folder returns an empty list', IiifManifestBuilder::scanPages("$root/missing") === []);

$m = IiifManifestBuilder::build(['title' => 'News &amp; <b>Archives</b>', 'authors' => ['A', 'B'], 'publisher' => null], $pages, 'https://x.test/index.php?p=iiif&id=1');
check('type is Manifest', $m['type'] === 'Manifest');
check('title becomes plain text', $m['label']['none'][0] === 'News & Archives');
check('empty metadata is omitted', count($m['metadata']) === 1);
check('two canvases', count($m['items']) === 2);
check('annotation target equals canvas id', $m['items'][0]['items'][0]['items'][0]['target'] === $m['items'][0]['id']);
check('image service is correct', $m['items'][0]['items'][0]['items'][0]['body']['service'][0]['id'] === 'https://x.test/images/iiif/1/p2');
check('no thumbnail without thumb.jpg', !isset($m['thumbnail']));

foreach (glob("$root/*/*") as $file) unlink($file);
foreach (glob("$root/*") as $dir) rmdir($dir);
rmdir($root);
exit($failed ? 1 : 0);
