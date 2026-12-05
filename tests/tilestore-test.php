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
check('unknown kind is refused', throws(function () use ($store, $job, $jpeg) { $store->savePart($job, 1, 600, 800, 'evil', [], $jpeg(1, 1)); }));
check('non-JPEG content is refused', throws(function () use ($store, $job) { $store->savePart($job, 1, 600, 800, 'preview', [], '<?php echo 1;'); }));
check('wrong dimensions are refused', throws(function () use ($store, $job, $jpeg) { $store->savePart($job, 1, 600, 800, 'preview', [], $jpeg(10, 10)); }));
check('bad job name is refused', throws(function () use ($store, $jpeg) { $store->savePart('../..', 1, 600, 800, 'preview', [], $jpeg(600, 800)); }));
check('unmatched tile region is refused', throws(function () use ($store, $job, $jpeg) { $store->savePart($job, 1, 600, 800, 'tile', [9999, 9999, 9999, 9999, 1, 1], $jpeg(1, 1)); }));
check('region without a matching output size is refused', throws(function () use ($store, $job, $jpeg) { $store->savePart($job, 1, 600, 800, 'tile', [0, 0, 512, 512, 999, 999], $jpeg(999, 999)); }));
check('incomplete page cannot be finished', throws(function () use ($store, $job) { $store->finishPage($job, 1, 600, 800); }));

foreach (IiifTileStore::parts(600, 800) as $name => [$w, $h]) {
    if ($name === 'preview.jpg') { $store->savePart($job, 1, 600, 800, 'preview', [], $jpeg($w, $h)); continue; }
    if ($name === 'thumb.jpg') { $store->savePart($job, 1, 600, 800, 'thumb', [], $jpeg($w, $h)); continue; }
    [$x, $y, $rw, $rh] = array_map('intval', explode(',', explode('/', $name)[0]));
    $store->savePart($job, 1, 600, 800, 'tile', [$x, $y, $rw, $rh, $w, $h], $jpeg($w, $h));
}
$store->finishPage($job, 1, 600, 800);
check('one page published', $store->publish($job, 5, 'https://library.example.org/') === 1 && $store->pageCount(5) === 1);
$info = json_decode(file_get_contents($root . '5/p0001/info.json'), true);
check('info.json address and size', $info['id'] === 'https://library.example.org/images/iiif/5/p0001' && $info['width'] === 600 && $info['height'] === 800);

$job = $store->start();
foreach (IiifTileStore::parts(600, 800) as $name => [$w, $h]) {
    if ($name === 'preview.jpg') { $store->savePart($job, 1, 600, 800, 'preview', [], $jpeg($w, $h)); continue; }
    if ($name === 'thumb.jpg') { $store->savePart($job, 1, 600, 800, 'thumb', [], $jpeg($w, $h)); continue; }
    [$x, $y, $rw, $rh] = array_map('intval', explode(',', explode('/', $name)[0]));
    $store->savePart($job, 1, 600, 800, 'tile', [$x, $y, $rw, $rh, $w, $h], $jpeg($w, $h));
}
$store->finishPage($job, 1, 600, 800);
$store->publish($job, 5, 'https://library.example.org');
check('later uploads are appended', is_file($root . '5/p0002/info.json') && $store->pageCount(5) === 2);
$store->deletePages(5);
check('pages can be deleted', !is_dir($root . '5'));

// Three pages of different sizes (A 600x800, B 700x900, C 800x1000) tell the pages apart.
$publish = function (int $w, int $h) use ($store, $jpeg) {
    $job = $store->start();
    foreach (IiifTileStore::parts($w, $h) as $name => [$pw, $ph]) {
        if ($name === 'preview.jpg' || $name === 'thumb.jpg') { $store->savePart($job, 1, $w, $h, substr($name, 0, -4), [], $jpeg($pw, $ph)); continue; }
        [$x, $y, $rw, $rh] = array_map('intval', explode(',', explode('/', $name)[0]));
        $store->savePart($job, 1, $w, $h, 'tile', [$x, $y, $rw, $rh, $pw, $ph], $jpeg($pw, $ph));
    }
    $store->finishPage($job, 1, $w, $h);
    $store->publish($job, 7, 'https://library.example.org');
};
$sizes = function () use ($root, $store) {
    $list = [];
    foreach ($store->pages(7) as $n) {
        $info = json_decode(file_get_contents($root . '7/' . sprintf('p%04d', $n) . '/info.json'), true);
        $list[] = $n . ':' . $info['width'] . ':' . basename($info['id']);
    }
    return implode(' ', $list);
};
$publish(600, 800); $publish(700, 900); $publish(800, 1000);
check('three pages in order', $sizes() === '1:600:p0001 2:700:p0002 3:800:p0003');
$store->movePage(7, 3, -1);
check('a page moves earlier and its address follows', $sizes() === '1:600:p0001 2:800:p0002 3:700:p0003');
$thumb = getimagesize($root . '7/p0002/thumb.jpg');
check('the files moved with the page', $thumb[0] === 160 && $thumb[1] === 200);
check('the first page cannot move earlier', throws(function () use ($store) { $store->movePage(7, 1, -1); }));
check('the last page cannot move later', throws(function () use ($store) { $store->movePage(7, 3, 1); }));
check('a missing page is refused', throws(function () use ($store) { $store->removePage(7, 9); }));
check('a step other than one is refused', throws(function () use ($store) { $store->movePage(7, 2, 2); }));
$store->removePage(7, 1);
check('later pages move up after a delete', $sizes() === '1:800:p0001 2:700:p0002');
$store->removePage(7, 2);
check('the last page can be deleted', $sizes() === '1:800:p0001' && !is_dir($root . '7/p0002'));
check('no staging copy is left behind', glob($root . '.staging/reorder-*') === []);
check('.htaccess asks caches to revalidate', strpos(file_get_contents($root . '.htaccess'), 'Cache-Control "no-cache"') !== false);
file_put_contents($root . '.htaccess', 'old');
$store->start();
check('an old .htaccess is replaced', file_get_contents($root . '.htaccess') === IiifTileStore::HTACCESS);
$store->deletePages(7);
exec('rm -rf ' . escapeshellarg($root));
exit($failed ? 1 : 0);
