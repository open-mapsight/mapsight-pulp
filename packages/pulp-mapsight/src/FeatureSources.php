<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmapsight;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;

/**
 * Feature sources in Mapsight config: the JSON object passed to `create()` or `browserEmbed()`.
 */
final class FeatureSources
{
    /**
     * Sources of a decoded Mapsight config on the given origin (or relative), keyed by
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
     * Resolve against an HTTP(S) origin. A bare host passed to the low-level
     * helpers defaults to HTTPS.
     */
    public static function path(string $url, string $host): ?string
    {
        try {
            $origin = new Uri(str_contains($host, '://') ? $host : 'https://' . $host);
            $reference = new Uri($url);
            if ($reference->getPath() === '' || $reference->getUserInfo() !== '') {
                return null;
            }
            $resolved = UriResolver::resolve($origin, $reference);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (!in_array($origin->getScheme(), ['http', 'https'], true) || $origin->getHost() === ''
            || $resolved->getScheme() !== $origin->getScheme()
            || $resolved->getHost() !== $origin->getHost()
            || $resolved->getPort() !== $origin->getPort()) {
            return null;
        }

        return $resolved->getPath() . ($resolved->getQuery() !== '' ? '?' . $resolved->getQuery() : '');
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
