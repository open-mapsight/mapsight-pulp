<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmapsight;

/**
 * Feature sources in Mapsight config: the JSON object passed to `create()` or `browserEmbed()`.
 */
final class FeatureSources
{
    /**
     * Sources of a decoded Mapsight config on `$host` (or relative), keyed by
     * path with query, with their feature source ids and the titles of the
     * map layers showing them.
     *
     * Reads the `url` of each entry in `featureSources`, and the
     * `metaData.title` of each entry in `map.layers` whose
     * `options.source.options.featureSourceId` names one of those sources.
     *
     * @param array<string, mixed> $config
     * @param ?list<string> $types Type prefixes to include, e.g. `['xhr-json']`; null includes every source with a URL
     * @return array<string, array{featureSourceIds: list<string>, titles: list<string>}>
     */
    public static function fromConfig(array $config, string $host, ?array $types = null): array
    {
        $found = [];
        $paths = [];
        foreach (is_array($config['featureSources'] ?? null) ? $config['featureSources'] : [] as $id => $source) {
            $type = is_array($source) ? ($source['type'] ?? null) : null;
            $url = is_array($source) ? ($source['url'] ?? null) : null;
            if (!is_string($url) || $url === '') {
                continue;
            }
            if ($types !== null && (!is_string($type) || !self::hasType($type, $types))) {
                continue;
            }
            $path = self::path($url, $host);
            if ($path === null) {
                continue;
            }
            $paths[(string) $id] = $path;
            $found[$path] ??= ['featureSourceIds' => [], 'titles' => []];
            $found[$path]['featureSourceIds'][] = (string) $id;
        }

        foreach (is_array($config['map']['layers'] ?? null) ? $config['map']['layers'] : [] as $layer) {
            $id = is_array($layer) ? ($layer['options']['source']['options']['featureSourceId'] ?? null) : null;
            $title = is_array($layer) ? ($layer['metaData']['title'] ?? null) : null;
            if (is_string($id) && isset($paths[$id]) && is_string($title) && trim($title) !== '') {
                $found[$paths[$id]]['titles'][] = trim($title);
            }
        }

        return array_map(static fn(array $source): array => [
            'featureSourceIds' => array_values(array_unique($source['featureSourceIds'])),
            'titles' => array_values(array_unique($source['titles'])),
        ], $found);
    }

    /**
     * Resolve a public URL path against a map of `[urlPrefix => localDirectory]`.
     *
     * Returns null when no prefix matches or when the relative path contains
     * unsafe segments (such as `..`, hidden files, or non-portable characters).
     *
     * @param array<string, string> $localPaths
     */
    public static function resolveLocalPath(string $path, array $localPaths): ?string
    {
        $cleanPath = parse_url($path, PHP_URL_PATH);
        if (!is_string($cleanPath) || $cleanPath === '') {
            return null;
        }

        foreach ($localPaths as $prefix => $directory) {
            $normalizedPrefix = rtrim((string) $prefix, '/') . '/';
            if (!str_starts_with($cleanPath, $normalizedPrefix)) {
                continue;
            }
            $relative = substr($cleanPath, strlen($normalizedPrefix));
            if (preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$/D', $relative) === 1) {
                return rtrim((string) $directory, '/') . '/' . $relative;
            }

            return null;
        }

        return null;
    }

    /**
     * Path with query of a URL on `$host`, or of a relative URL; null for
     * other hosts and schemes.
     */
    public static function path(string $url, string $host): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !str_starts_with((string) ($parts['path'] ?? ''), '/')) {
            return null;
        }
        if (isset($parts['host']) && strcasecmp($parts['host'], $host) !== 0) {
            return null;
        }
        if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        return $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * @param list<string> $types
     */
    private static function hasType(string $type, array $types): bool
    {
        foreach ($types as $prefix) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
