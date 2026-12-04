<?php
require __DIR__ . '/../src/TileStore.php';

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) $failed++;
}
function throws(callable $call): bool
{
    try { $call(); } catch (RuntimeException $e) { return true; }
    return false;
}

check('scale factors like libvips', IiifTileStore::scaleFactors(2400, 3400) === [1, 2, 4] && IiifTileStore::scaleFactors(1800, 2600) === [1, 2, 4]);
$parts = IiifTileStore::parts(2400, 3400);
check('edge tile at scale 4', ($parts['2048,2048,352,1352/88,338/0/default.jpg'] ?? null) === [88, 338]);
check('preview and thumb sizes', $parts['preview.jpg'] === [1129, 1600] && $parts['thumb.jpg'] === [141, 200]);
check('tiny images are refused', throws(function () { IiifTileStore::parts(500, 400); }));
check('huge images are refused', throws(function () { IiifTileStore::parts(40000, 400); }));

$root = sys_get_temp_dir() . '/iiif-test-' . bin2hex(random_bytes(4)) . '/';
mkdir($root);
$store = new IiifTileStore($root);
$job = $store->start();
$jpeg = function (int $w, int $h): string {
    // Smallest header getimagesize() accepts as a JPEG of the given size.
    return "\xFF\xD8\xFF\xC0\x00\x11\x08" . pack('nn', $h, $w) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01\xFF\xD9";
};
$part = 'preview.jpg';
check('path outside the page is refused', throws(function () use ($store, $job, $jpeg) { $store->savePart($job, 1, 600, 800, '../../x.php', $jpeg(1, 1)); }));
check('non-JPEG content is refused', throws(function () use ($store, $job) { $store->savePart($job, 1, 600, 800, 'preview.jpg', '<?php echo 1;'); }));
check('wrong dimensions are refused', throws(function () use ($store, $job, $jpeg) { $store->savePart($job, 1, 600, 800, 'preview.jpg', $jpeg(10, 10)); }));
check('bad job name is refused', throws(function () use ($store, $jpeg) { $store->savePart('../..', 1, 600, 800, 'preview.jpg', $jpeg(600, 800)); }));
check('incomplete page cannot be finished', throws(function () use ($store, $job) { $store->finishPage($job, 1, 600, 800); }));

foreach (IiifTileStore::parts(600, 800) as $name => [$w, $h]) $store->savePart($job, 1, 600, 800, $name, $jpeg($w, $h));
$store->finishPage($job, 1, 600, 800);
check('one page published', $store->publish($job, 5, 'https://library.example.org/') === 1 && $store->pageCount(5) === 1);
$info = json_decode(file_get_contents($root . '5/p0001/info.json'), true);
check('info.json address and size', $info['id'] === 'https://library.example.org/images/iiif/5/p0001' && $info['width'] === 600 && $info['height'] === 800);

$job = $store->start();
foreach (IiifTileStore::parts(600, 800) as $name => [$w, $h]) $store->savePart($job, 1, 600, 800, $name, $jpeg($w, $h));
$store->finishPage($job, 1, 600, 800);
$store->publish($job, 5, 'https://library.example.org');
check('later uploads are appended', is_file($root . '5/p0002/info.json') && $store->pageCount(5) === 2);
$store->deletePages(5);
check('pages can be deleted', !is_dir($root . '5'));
exec('rm -rf ' . escapeshellarg($root));
exit($failed ? 1 : 0);
