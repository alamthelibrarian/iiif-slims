<?php
/**
 * Public route of the plugin. Included by SLiMS\Opac.
 */
if (!defined('INDEX_AUTH') || INDEX_AUTH != 1) {
    die('can not access this file directly');
}

require_once __DIR__ . '/src/ManifestBuilder.php';
require_once __DIR__ . '/src/ExternalManifest.php';

(function ($dbs) {
    $send = function (int $status, string $type, string $body) {
        while (ob_get_level() > 0) ob_end_clean();
        http_response_code($status);
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        echo $body;
        exit;
    };
    $fail = function (int $status, string $message) use ($send) {
        header('Access-Control-Allow-Origin: *');
        $send($status, 'application/json; charset=utf-8', json_encode(['error' => $message]));
    };

    // Serve Mirador compressed and cacheable, whatever the web server is configured to do.
    if (($_GET['asset'] ?? '') === 'mirador') {
        $js = file_get_contents(__DIR__ . '/assets/mirador.min.js');
        if ($js === false) $fail(404, 'Viewer script not found.');
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        while (ob_get_level() > 0) ob_end_clean();
        ini_set('zlib.output_compression', '0');
        header_remove('Pragma');
        header_remove('Expires');
        header('Cache-Control: private, max-age=31536000, immutable');
        header('Vary: Accept-Encoding');
        // Some reverse proxies strip Accept-Encoding. Every browser that can run Mirador accepts gzip,
        // so only skip compression when the client names other encodings.
        $accept = $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '';
        if (function_exists('gzencode') && ($accept === '' || stripos($accept, 'gzip') !== false)) {
            $js = gzencode($js, 9);
            header('Content-Encoding: gzip');
        }
        header('Content-Length: ' . strlen($js));
        $send(200, 'application/javascript; charset=utf-8', $js);
    }

    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    if ($id < 1) $fail(400, 'The id parameter is required.');

    $query = $dbs->query('SELECT b.title, b.edition, b.isbn_issn, b.publish_year, b.call_number, b.notes, b.opac_hide,
            p.publisher_name, pl.place_name, l.language_name
        FROM biblio AS b
        LEFT JOIN mst_publisher AS p ON p.publisher_id = b.publisher_id
        LEFT JOIN mst_place AS pl ON pl.place_id = b.publish_place_id
        LEFT JOIN mst_language AS l ON l.language_id = b.language_id
        WHERE b.biblio_id = ' . $id);
    $biblio = $query ? $query->fetch_assoc() : null;

    // Records hidden from the OPAC are treated as nonexistent.
    if (!$biblio || (int) $biblio['opac_hide'] === 1) $fail(404, 'Record not found.');

    $config = is_file(__DIR__ . '/config.php') ? (array) require __DIR__ . '/config.php' : [];
    $pages = IiifManifestBuilder::scanPages(SB . 'images' . DIRECTORY_SEPARATOR . 'iiif' . DIRECTORY_SEPARATOR . $id);

    // Without local tiles, a public URL attachment may point to a manifest on an allowed host.
    $hosts = IiifExternalManifest::hosts($config);
    $external = null;
    if (!$pages && $hosts) {
        $urls = [];
        $result = $dbs->query("SELECT f.file_url FROM biblio_attachment AS ba
            INNER JOIN files AS f ON f.file_id = ba.file_id
            WHERE ba.biblio_id = " . $id . " AND ba.access_type = 'public'
                AND (ba.access_limit IS NULL OR ba.access_limit = '')
                AND f.mime_type = 'text/uri-list'
            ORDER BY f.file_id");
        while ($result && ($row = $result->fetch_assoc())) $urls[] = $row['file_url'];
        $external = IiifExternalManifest::pick($urls, $hosts);
    }
    if (!$pages && !$external) $fail(404, 'No image tiles or allowed external manifest for this record.');

    $base = trim((string) ($config['base_url'] ?? ''));
    if ($base === '') {
        if (preg_match('@^https?://@i', SWB)) {
            $base = SWB;
        } else {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
            $port = (int) ($_SERVER['SERVER_PORT'] ?? 80);
            $host = $_SERVER['SERVER_NAME'] . (in_array($port, [80, 443]) ? '' : ':' . $port);
            $base = ($https ? 'https' : 'http') . '://' . $host . SWB;
        }
    }
    $base = rtrim($base, '/') . '/';
    $manifestUrl = $base . 'index.php?p=iiif&id=' . $id;

    // The manifest route of an external record points to the owner's manifest.
    if ($external && empty($_GET['view'])) {
        header('Access-Control-Allow-Origin: *');
        header('Location: ' . $external);
        $send(302, 'text/plain; charset=utf-8', '');
    }

    if (!empty($_GET['view'])) {
        if ($external) {
            header('Content-Security-Policy: ' . IiifExternalManifest::contentSecurityPolicy($hosts));
        }
        $title = htmlspecialchars(IiifManifestBuilder::plain($biblio['title']), ENT_QUOTES, 'UTF-8');
        $json = json_encode($external ?: $manifestUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        // Mirador is bundled because the default SLiMS CSP blocks CDNs.
        // The version parameter changes with the file, so the long cache never serves a stale copy.
        $version = (int) filemtime(__DIR__ . '/assets/mirador.min.js');
        $script = json_encode($base . 'index.php?p=iiif&asset=mirador&v=' . $version, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $send(200, 'text/html; charset=utf-8', <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
<style>html,body{margin:0;height:100%}#viewer{position:absolute;inset:0}.status{font:16px sans-serif;text-align:center;margin-top:40vh;color:#444}</style>
</head>
<body>
<div id="viewer"><p class="status" id="status">Loading viewer&hellip;</p></div>
<script>
(function () {
  var script = document.createElement('script');
  script.src = {$script};
  script.onload = function () {
    document.getElementById('viewer').textContent = '';
    Mirador.viewer({
      id: 'viewer',
      windows: [{ manifestId: {$json} }],
      workspaceControlPanel: { enabled: false }
    });
  };
  script.onerror = function () {
    document.getElementById('status').textContent = 'The viewer could not be loaded. Please reload the page.';
  };
  document.body.appendChild(script);
})();
</script>
</body>
</html>
HTML);
    }

    $authors = [];
    $result = $dbs->query('SELECT a.author_name FROM biblio_author AS ba
        INNER JOIN mst_author AS a ON a.author_id = ba.author_id
        WHERE ba.biblio_id = ' . $id . ' ORDER BY ba.level, a.author_name');
    while ($result && ($row = $result->fetch_assoc())) $authors[] = $row['author_name'];

    $manifest = IiifManifestBuilder::build([
        'title' => $biblio['title'],
        'authors' => $authors,
        'publisher' => $biblio['publisher_name'],
        'place' => $biblio['place_name'],
        'year' => $biblio['publish_year'],
        'edition' => $biblio['edition'],
        'isbn_issn' => $biblio['isbn_issn'],
        'language' => $biblio['language_name'],
        'call_number' => $biblio['call_number'],
        'notes' => $biblio['notes'],
    ], $pages, $manifestUrl, [
        'homepage' => $base . 'index.php?p=show_detail&id=' . $id,
        'rights' => $config['rights'] ?? '',
        'attribution' => $config['attribution'] ?? '',
    ]);

    header('Access-Control-Allow-Origin: *');
    $send(200, 'application/ld+json;profile="http://iiif.io/api/presentation/3/context.json"; charset=utf-8',
        json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
})($dbs);
