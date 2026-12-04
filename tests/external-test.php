<?php
require __DIR__ . '/../src/ExternalManifest.php';

$failed = 0;
function check(string $name, bool $ok) { global $failed; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $failed++; }

$hosts = IiifExternalManifest::hosts(['external_hosts' => ['IIIF.Library.UCLA.edu', 'https://bad.example', "x.test; script-src *", '', 5, 'x.test']]);
check('only plain host names are kept, lower-cased', $hosts === ['iiif.library.ucla.edu', 'x.test']);
check('no configuration means no hosts', IiifExternalManifest::hosts([]) === []);

$ucla = 'https://iiif.library.ucla.edu/ark%3A%2F21198%2Fz1hz1pv2/manifest';
check('allowed manifest is picked', IiifExternalManifest::pick([$ucla], $hosts) === $ucla);
check('first matching URL wins, others skipped', IiifExternalManifest::pick(['https://youtube.com/watch', 'https://x.test/page.html', 'https://x.test/a/manifest.json'], $hosts) === 'https://x.test/a/manifest.json');
check('HTML-escaped ampersand is decoded', IiifExternalManifest::pick(['https://x.test/m.json?a=1&amp;b=2'], $hosts) === 'https://x.test/m.json?a=1&b=2');
foreach ([
    'unlisted host' => 'https://evil.test/manifest',
    'look-alike host' => 'https://x.test.evil.test/manifest',
    'plain http' => 'http://x.test/manifest',
    'user info' => 'https://x.test@evil.test/manifest',
    'custom port' => 'https://x.test:8443/manifest',
    'backslash trick' => 'https://evil.test\\@x.test/manifest',
    'line break' => "https://x.test/manifest\r\nSet-Cookie: a=1",
    'not a manifest path' => 'https://x.test/index.html',
] as $name => $url) {
    check("rejects $name", IiifExternalManifest::pick([$url], $hosts) === null);
}
$csp = IiifExternalManifest::contentSecurityPolicy(['x.test']);
check('CSP allows listed host for images', strpos($csp, "img-src 'self' data: blob: https://x.test;") !== false);
check('CSP allows listed host for data', strpos($csp, "connect-src 'self' https://x.test;") !== false);
check('CSP does not open scripts to the host', strpos($csp, "script-src 'self' 'unsafe-inline' 'unsafe-eval';") !== false);

exit($failed ? 1 : 0);
