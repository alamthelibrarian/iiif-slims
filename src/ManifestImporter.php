<?php
/**
 * Reads another institution's manifest and suggests bibliographic fields.
 * Handles Presentation 2.x and 3.0. The librarian reviews the result before it is saved.
 */
require_once __DIR__ . '/ExternalManifest.php';

class IiifManifestImporter
{
    const MAX_BYTES = 5242880;

    // Metadata labels differ between institutions; these are the common ones (English and Indonesian).
    const LABELS = [
        'author' => ['author', 'authors', 'creator', 'creators', 'pengarang', 'penulis'],
        'publisher' => ['publisher', 'publishers', 'penerbit'],
        'year' => ['date', 'date created', 'date issued', 'date of publication', 'publication date', 'published', 'year', 'tahun', 'tahun terbit'],
        'language' => ['language', 'languages', 'bahasa'],
    ];

    /** Downloads a manifest from an allowed host. Redirects are refused. */
    public static function fetch(string $url, array $hosts): array
    {
        if (IiifExternalManifest::pick([$url], $hosts) === null) {
            throw new RuntimeException('Use an https manifest address on one of the allowed hosts.');
        }
        if (!function_exists('curl_init')) throw new RuntimeException('The PHP cURL extension is not available.');

        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['Accept: application/ld+json, application/json'],
            CURLOPT_USERAGENT => 'iiif-slims',
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        if ($ok === false) throw new RuntimeException('The manifest could not be downloaded: ' . $error);
        if ($status !== 200) throw new RuntimeException('The server answered with HTTP status ' . $status . '.');

        return self::decode($body);
    }

    public static function decode(string $json): array
    {
        $manifest = json_decode($json, true, 64);
        $type = is_array($manifest) ? ($manifest['type'] ?? $manifest['@type'] ?? '') : '';
        if ($type !== 'Manifest' && $type !== 'sc:Manifest') {
            throw new RuntimeException('This is not a IIIF manifest.');
        }
        return $manifest;
    }

    public static function map(array $manifest): array
    {
        $record = ['title' => self::text($manifest['label'] ?? ''), 'author' => '', 'publisher' => '', 'year' => '', 'language' => '', 'metadata' => []];
        $notes = [self::text($manifest['summary'] ?? $manifest['description'] ?? '')];

        foreach ((array) ($manifest['metadata'] ?? []) as $entry) {
            if (!is_array($entry)) continue;
            $label = self::text($entry['label'] ?? '');
            $value = self::text($entry['value'] ?? '');
            if ($label === '' || $value === '') continue;
            $record['metadata'][] = [$label, $value];
            foreach (self::LABELS as $field => $names) {
                if ($record[$field] === '' && in_array(strtolower(rtrim($label, ' :')), $names, true)) {
                    $record[$field] = $value;
                    continue 2;
                }
            }
            $notes[] = $label . ': ' . $value;
        }

        if (preg_match('/(?<!\d)(1[0-9]{3}|20[0-9]{2})(?!\d)/', $record['year'], $found)) {
            $record['year'] = $found[1];
        }

        $statement = $manifest['requiredStatement'] ?? null;
        if (is_array($statement)) {
            $notes[] = self::text($statement['label'] ?? '') . ': ' . self::text($statement['value'] ?? '');
        }
        $attribution = self::text($manifest['attribution'] ?? '');
        if ($attribution !== '') $notes[] = 'Attribution: ' . $attribution;
        $rights = $manifest['rights'] ?? $manifest['license'] ?? '';
        $rights = is_array($rights) ? implode(', ', array_filter($rights, 'is_string')) : (string) $rights;
        if ($rights !== '') $notes[] = 'Rights: ' . self::clean($rights);

        $record['notes'] = implode("\n", array_filter($notes, function ($line) {
            return trim($line, ' :') !== '';
        }));
        return $record;
    }

    /** Flattens a string, list, 2.x value object or 3.0 language map into plain text. */
    public static function text($value): string
    {
        if (is_string($value) || is_numeric($value)) return self::clean((string) $value);
        if (!is_array($value)) return '';
        if (array_key_exists('@value', $value)) return self::text($value['@value']);
        // For a language map, take one language: Indonesian, English, or the first.
        foreach (['id', 'en', 'none'] as $language) {
            if (isset($value[$language])) return self::text($value[$language]);
        }
        if ($value && array_keys($value) !== range(0, count($value) - 1)) return self::text(reset($value));
        $parts = array_filter(array_map([self::class, 'text'], $value), 'strlen');
        return implode('; ', array_unique($parts));
    }

    private static function clean(string $value): string
    {
        $value = preg_replace('@<(br|/p|/div|/li)\b[^>]*>@i', ' ', $value);
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}
