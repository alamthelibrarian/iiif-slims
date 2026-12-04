<?php
/**
 * Adds a link to the viewer on the record detail page, without editing the OPAC template.
 */
class IiifViewerButton
{
    public static function inject(string $html, string $url, string $label): string
    {
        $end = strripos($html, '</body>');
        if ($end === false) return $html;

        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
        $url = json_encode($url, $flags);
        $label = json_encode($label, $flags);
        $script = <<<HTML
<script>
(function () {
  var link = document.createElement('a');
  link.id = 'iiif-viewer-button';
  link.href = {$url};
  link.textContent = {$label};
  link.target = '_blank';
  link.rel = 'noopener';
  var tools = document.querySelector('.pj-detail__tools');
  if (tools) {
    link.className = 'pj-btn pj-btn--ghost pj-btn--sm';
    tools.appendChild(link);
    return;
  }
  link.className = 'btn btn-primary my-2';
  var attachment = document.getElementById('attachment');
  if (attachment) {
    attachment.parentNode.insertBefore(link, attachment);
    return;
  }
  link.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:1000';
  document.body.appendChild(link);
})();
</script>

HTML;
        return substr($html, 0, $end) . $script . substr($html, $end);
    }
}
