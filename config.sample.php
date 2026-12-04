<?php
// Copy to config.php and adjust. Every setting is optional.
return [
    // SLiMS base URL, ending with "/". Set it if the site is behind a proxy
    // (e.g. NGINX or Cloudflare) and the detected address is wrong.
    'base_url' => '',
    // Rights statement URI, e.g. http://rightsstatements.org/vocab/InC/1.0/
    'rights' => '',
    // Attribution text shown in the viewer.
    'attribution' => '',
    // Host names whose IIIF manifests may be shown, e.g. ['iiif.library.ucla.edu'].
    // List the image server too if it differs from the manifest host. Empty = feature off.
    'external_hosts' => [],
    // Text of the button on the record detail page. Empty = "View in IIIF viewer".
    'button_label' => '',
];
