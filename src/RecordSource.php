<?php
/**
 * Decides what the viewer can show for a record.
 */
require_once __DIR__ . '/ManifestBuilder.php';
require_once __DIR__ . '/ExternalManifest.php';

class IiifRecordSource
{
    /**
     * Local tiles take precedence. Without them, a public URL attachment may point
     * to a manifest on an allowed host. The caller checks that the record is visible.
     *
     * @return array{0: array, 1: ?string} local pages, external manifest URL
     */
    public static function find($dbs, int $id, array $config, string $imageRoot): array
    {
        $pages = IiifManifestBuilder::scanPages($imageRoot . $id);
        $hosts = IiifExternalManifest::hosts($config);
        if ($pages || !$hosts) return [$pages, null];

        $urls = [];
        $result = $dbs->query("SELECT f.file_url FROM biblio_attachment AS ba
            INNER JOIN files AS f ON f.file_id = ba.file_id
            WHERE ba.biblio_id = " . $id . " AND ba.access_type = 'public'
                AND (ba.access_limit IS NULL OR ba.access_limit = '')
                AND f.mime_type = 'text/uri-list'
            ORDER BY f.file_id");
        while ($result && ($row = $result->fetch_assoc())) $urls[] = $row['file_url'];

        return [$pages, IiifExternalManifest::pick($urls, $hosts)];
    }
}
