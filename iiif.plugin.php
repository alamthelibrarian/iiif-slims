<?php
/**
 * Plugin Name: IIIF SLiMS
 * Plugin URI: https://github.com/alamthelibrarian/iiif-slims
 * Description: IIIF Presentation 3.0 manifests and a Mirador viewer for static image tiles (Image API level 0)
 * Version: 0.1.0
 * Author: Muhammad Saiful Alam
 * Author URI: https://alam.web.id
 */

// Public route: index.php?p=iiif&id={biblio_id}[&view=1]
\SLiMS\Plugins::getInstance()->registerMenu('opac', 'iiif', __DIR__ . '/opac.php');

// Link to the viewer on the detail page of records it can show.
\SLiMS\Plugins::getInstance()->register(\SLiMS\Plugins::CONTENT_BEFORE_LOAD, function () {
    global $dbs;
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    // XML, JSON-LD and MARC exports share the route and must stay untouched.
    if (($_GET['p'] ?? '') !== 'show_detail' || $id < 1
        || !empty($_GET['inXML']) || !empty($_GET['JSONLD']) || !empty($_GET['MARC'])) return;

    $query = $dbs->query('SELECT opac_hide FROM biblio WHERE biblio_id = ' . $id);
    $biblio = $query ? $query->fetch_assoc() : null;
    if (!$biblio || (int) $biblio['opac_hide'] === 1) return;

    require_once __DIR__ . '/src/RecordSource.php';
    require_once __DIR__ . '/src/ViewerButton.php';
    $config = is_file(__DIR__ . '/config.php') ? (array) require __DIR__ . '/config.php' : [];
    [$pages, $external] = IiifRecordSource::find($dbs, $id, $config, SB . 'images' . DIRECTORY_SEPARATOR . 'iiif' . DIRECTORY_SEPARATOR);
    if (!$pages && !$external) return;

    $url = SWB . 'index.php?p=iiif&id=' . $id . '&view=1';
    $label = trim((string) ($config['button_label'] ?? '')) ?: 'View in IIIF viewer';
    ob_start(function (string $html) use ($url, $label) {
        return IiifViewerButton::inject($html, $url, $label);
    });
});

// Bibliography menu: create a record from an external manifest.
\SLiMS\Plugins::getInstance()->registerMenu('bibliography', 'Import IIIF manifest', __DIR__ . '/admin_import.php');

// Bibliography menu: upload digitised pages; the browser cuts the tiles.
\SLiMS\Plugins::getInstance()->registerMenu('bibliography', 'Upload IIIF pages', __DIR__ . '/admin_upload.php');
