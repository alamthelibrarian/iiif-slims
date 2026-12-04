<?php
require __DIR__ . '/../src/ManifestBuilder.php';

$failed = 0;
function check(string $name, bool $ok) { global $failed; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $failed++; }

// PNG 1x1; getimagesize() membaca isi, bukan ekstensi.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
$root = sys_get_temp_dir() . '/iiif-test-' . getmypid();
foreach (['p10', 'p2', 'rusak'] as $name) {
    mkdir("$root/$name", 0777, true);
    file_put_contents("$root/$name/preview.jpg", $png);
    if ($name !== 'rusak') {
        file_put_contents("$root/$name/info.json", json_encode(['id' => "https://x.test/images/iiif/1/$name", 'width' => 3000, 'height' => 4200, 'profile' => 'level0']));
    }
}

$pages = IiifManifestBuilder::scanPages($root);
check('halaman tidak lengkap dilewati', count($pages) === 2);
check('urutan alami p2 sebelum p10', substr($pages[0]['service'], -2) === 'p2');
check('folder tidak ada menghasilkan kosong', IiifManifestBuilder::scanPages("$root/nihil") === []);

$m = IiifManifestBuilder::build(['title' => 'Koran &amp; <b>Arsip</b>', 'authors' => ['A', 'B'], 'publisher' => null], $pages, 'https://x.test/index.php?p=iiif&id=1');
check('tipe Manifest', $m['type'] === 'Manifest');
check('judul menjadi teks polos', $m['label']['none'][0] === 'Koran & Arsip');
check('metadata kosong tidak ditulis', count($m['metadata']) === 1);
check('dua canvas', count($m['items']) === 2);
check('target anotasi = id canvas', $m['items'][0]['items'][0]['items'][0]['target'] === $m['items'][0]['id']);
check('layanan gambar benar', $m['items'][0]['items'][0]['items'][0]['body']['service'][0]['id'] === 'https://x.test/images/iiif/1/p2');
check('tanpa thumb.jpg tidak ada thumbnail', !isset($m['thumbnail']));

foreach (glob("$root/*/*") as $file) unlink($file);
foreach (glob("$root/*") as $dir) rmdir($dir);
rmdir($root);
exit($failed ? 1 : 0);
