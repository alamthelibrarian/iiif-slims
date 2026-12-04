<?php
/**
 * Rules for showing manifests hosted elsewhere. Does not depend on SLiMS.
 */
class IiifExternalManifest
{
    /** Host names from the "external_hosts" setting; anything that is not a bare host name is dropped. */
    public static function hosts(array $config): array
    {
        $hosts = [];
        foreach ((array) ($config['external_hosts'] ?? []) as $host) {
            if (!is_string($host)) continue;
            $host = strtolower(trim($host));
            if (preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/D', $host)) $hosts[] = $host;
        }
        return array_values(array_unique($hosts));
    }

    /** The first URL that is an https manifest on an allowed host, or null. */
    public static function pick(array $urls, array $hosts): ?string
    {
        foreach ($urls as $url) {
            $url = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            // No spaces, control characters or backslashes: browsers and PHP read those differently.
            if (!preg_match('/^[\x21-\x5B\x5D-\x7E]+$/D', $url)) continue;

            $parts = parse_url($url);
            if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https') continue;
            if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) continue;
            if (!in_array(strtolower($parts['host'] ?? ''), $hosts, true)) continue;
            if (!preg_match('@(/manifest|\.json)/?$@i', $parts['path'] ?? '')) continue;

            return $url;
        }
        return null;
    }

    /** Policy for the viewer page only: the listed hosts may supply data and images, never scripts. */
    public static function contentSecurityPolicy(array $hosts): string
    {
        $sources = implode('', array_map(function ($host) {
            return ' https://' . $host;
        }, $hosts));

        return implode(';', [
            "default-src 'self'",
            "base-uri 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:" . $sources,
            "connect-src 'self'" . $sources,
            "font-src 'self' data:",
            "object-src 'none'",
            "frame-ancestors 'self'",
        ]) . ';';
    }
}
