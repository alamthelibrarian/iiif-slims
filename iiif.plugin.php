<?php
/**
 * Plugin Name: IIIF SLiMS
 * Plugin URI: https://github.com/alamthelibrarian/iiif-slims
 * Description: Manifest IIIF Presentation 3.0 dan penampil Mirador untuk ubin gambar statis (Image API level 0)
 * Version: 0.1.0
 * Author: Muhammad Saiful Alam
 * Author URI: https://alam.web.id
 */

// Rute publik: index.php?p=iiif&id={biblio_id}[&view=1]
\SLiMS\Plugins::getInstance()->registerMenu('opac', 'iiif', __DIR__ . '/opac.php');
