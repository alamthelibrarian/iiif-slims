<?php
/**
 * Builds an IIIF Presentation 3.0 manifest. Does not depend on SLiMS.
 */
class IiifManifestBuilder
{
    /**
     * Reads the page folder: each subfolder holds info.json, preview.jpg, thumb.jpg.
     * Incomplete pages are skipped.
     */
    public static function scanPages(string $directory): array
    {
        if (!is_dir($directory)) return [];

        $names = array_values(array_filter(scandir($directory), function ($name) use ($directory) {
            return $name[0] !== '.' && is_dir($directory . '/' . $name);
        }));
        natsort($names);

        $pages = [];
        foreach ($names as $name) {
            $path = $directory . '/' . $name;
            if (!is_file($path . '/info.json') || !is_file($path . '/preview.jpg')) continue;

            $info = json_decode((string) file_get_contents($path . '/info.json'), true);
            if (!is_array($info) || empty($info['id']) || empty($info['width']) || empty($info['height'])) continue;

            $preview = getimagesize($path . '/preview.jpg');
            if (!$preview) continue;

            $thumb = is_file($path . '/thumb.jpg') ? getimagesize($path . '/thumb.jpg') : false;

            $pages[] = [
                'service' => rtrim($info['id'], '/'),
                'profile' => is_string($info['profile'] ?? null) ? $info['profile'] : 'level0',
                'width' => (int) $info['width'],
                'height' => (int) $info['height'],
                'preview' => [$preview[0], $preview[1]],
                'thumb' => $thumb ? [$thumb[0], $thumb[1]] : null,
            ];
        }
        return $pages;
    }

    /** Plain text from a SLiMS database value. */
    public static function plain($value): string
    {
        $text = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(strip_tags($text));
    }

    private static function lang(array $values): array
    {
        return ['none' => array_values($values)];
    }

    /**
     * @param array $record  title, authors[], publisher, place, year, edition, isbn_issn, language, call_number, notes
     * @param array $pages   output of scanPages()
     * @param array $options homepage, rights, attribution
     */
    public static function build(array $record, array $pages, string $manifestUrl, array $options = []): array
    {
        $manifest = [
            '@context' => 'http://iiif.io/api/presentation/3/context.json',
            'id' => $manifestUrl,
            'type' => 'Manifest',
            'label' => self::lang([self::plain($record['title'] ?? '') ?: 'Untitled']),
        ];

        $fields = [
            'authors' => 'Author',
            'publisher' => 'Publisher',
            'place' => 'Place of publication',
            'year' => 'Year of publication',
            'edition' => 'Edition',
            'isbn_issn' => 'ISBN/ISSN',
            'language' => 'Language',
            'call_number' => 'Call number',
        ];
        $metadata = [];
        foreach ($fields as $key => $label) {
            $values = array_filter(array_map([self::class, 'plain'], (array) ($record[$key] ?? [])), 'strlen');
            if ($values) $metadata[] = ['label' => ['en' => [$label]], 'value' => self::lang($values)];
        }
        if ($metadata) $manifest['metadata'] = $metadata;

        $notes = self::plain($record['notes'] ?? '');
        if ($notes !== '') $manifest['summary'] = self::lang([$notes]);

        if (!empty($options['rights'])) $manifest['rights'] = $options['rights'];
        if (!empty($options['attribution'])) {
            $manifest['requiredStatement'] = [
                'label' => ['en' => ['Attribution']],
                'value' => self::lang([$options['attribution']]),
            ];
        }
        if (!empty($options['homepage'])) {
            $manifest['homepage'] = [[
                'id' => $options['homepage'],
                'type' => 'Text',
                'label' => ['en' => ['Catalog']],
                'format' => 'text/html',
            ]];
        }

        $items = [];
        foreach (array_values($pages) as $index => $page) {
            $number = $index + 1;
            $canvasId = $manifestUrl . '&canvas=' . $number;
            $canvas = [
                'id' => $canvasId,
                'type' => 'Canvas',
                'label' => self::lang([(string) $number]),
                'width' => $page['width'],
                'height' => $page['height'],
                'items' => [[
                    'id' => $canvasId . '&part=page',
                    'type' => 'AnnotationPage',
                    'items' => [[
                        'id' => $canvasId . '&part=image',
                        'type' => 'Annotation',
                        'motivation' => 'painting',
                        'target' => $canvasId,
                        'body' => [
                            'id' => $page['service'] . '/preview.jpg',
                            'type' => 'Image',
                            'format' => 'image/jpeg',
                            'width' => $page['preview'][0],
                            'height' => $page['preview'][1],
                            'service' => [[
                                'id' => $page['service'],
                                'type' => 'ImageService3',
                                'profile' => $page['profile'],
                            ]],
                        ],
                    ]],
                ]],
            ];
            if ($page['thumb']) {
                $canvas['thumbnail'] = [[
                    'id' => $page['service'] . '/thumb.jpg',
                    'type' => 'Image',
                    'format' => 'image/jpeg',
                    'width' => $page['thumb'][0],
                    'height' => $page['thumb'][1],
                ]];
            }
            $items[] = $canvas;
        }
        if (!empty($items[0]['thumbnail'])) $manifest['thumbnail'] = $items[0]['thumbnail'];
        $manifest['items'] = $items;

        return $manifest;
    }
}
