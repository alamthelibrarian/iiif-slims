<?php
require __DIR__ . '/../src/ManifestImporter.php';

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

$v3 = IiifManifestImporter::map([
    'type' => 'Manifest',
    'label' => ['en' => ['Gentrika: Genta Tripusaka']],
    'metadata' => [['label' => ['en' => ['Rights contact']], 'value' => ['en' => ['MATAKIN']]]],
]);
check('3.0 title', $v3['title'] === 'Gentrika: Genta Tripusaka');
check('unknown metadata goes to the notes', $v3['notes'] === 'Rights contact: MATAKIN');
check('missing fields stay empty', $v3['author'] === '' && $v3['year'] === '' && $v3['publisher'] === '');

$v2 = IiifManifestImporter::map([
    '@type' => 'sc:Manifest',
    'label' => 'Serat <i>Contoh</i>',
    'description' => [['@value' => 'A description', '@language' => 'en']],
    'metadata' => [
        ['label' => 'Creator', 'value' => ['A. Penulis', 'B. Penulis']],
        ['label' => 'Date:', 'value' => 'circa 1892 (copied)'],
        ['label' => 'Publisher', 'value' => 'Penerbit &amp; Co'],
        ['label' => 'Language', 'value' => 'Javanese'],
    ],
    'attribution' => 'Some Library',
    'license' => 'http://rightsstatements.org/vocab/InC/1.0/',
]);
check('2.x title without markup', $v2['title'] === 'Serat Contoh');
check('2.x authors joined', $v2['author'] === 'A. Penulis; B. Penulis');
check('year taken from the date', $v2['year'] === '1892');
check('entities decoded', $v2['publisher'] === 'Penerbit & Co');
check('language', $v2['language'] === 'Javanese');
check('description, attribution and rights in the notes', $v2['notes'] === "A description\nAttribution: Some Library\nRights: http://rightsstatements.org/vocab/InC/1.0/");

check('other JSON is refused', throws(function () { IiifManifestImporter::decode('{"type":"Collection"}'); }));
check('a host not on the list is refused before any request', throws(function () { IiifManifestImporter::fetch('https://evil.example/manifest', ['iiif.library.ucla.edu']); }));
check('plain http is refused', throws(function () { IiifManifestImporter::fetch('http://iiif.library.ucla.edu/x/manifest', ['iiif.library.ucla.edu']); }));
exit($failed ? 1 : 0);
