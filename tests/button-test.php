<?php
require __DIR__ . '/../src/ViewerButton.php';

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) $failed++;
}

$page = '<html><body><p>a</p></body></html>';
$out = IiifViewerButton::inject($page, '/index.php?p=iiif&id=5&view=1', 'View');
check('script goes before the closing body tag', strpos($out, '<script>') > strpos($out, '<p>a</p>') && substr($out, -14) === '</body></html>');
$amp = chr(92) . 'u0026'; // how JSON_HEX_AMP writes an ampersand
check('the address is escaped', str_contains($out, 'p=iiif' . $amp . 'id=5' . $amp . 'view=1'));
$out = IiifViewerButton::inject($page, '/x', '</script><b>');
check('a label cannot close the script', substr_count($out, '</script>') === 1);
check('a response without a body tag is unchanged', IiifViewerButton::inject('{"a":1}', '/x', 'View') === '{"a":1}');
exit($failed ? 1 : 0);
