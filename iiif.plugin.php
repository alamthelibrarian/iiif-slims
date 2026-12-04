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
