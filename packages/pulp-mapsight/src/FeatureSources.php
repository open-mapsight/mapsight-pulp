<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmapsight;

/**
 * Feature sources in dehydrated Mapsight embed states and Mapsight project definitions.
 */
final class FeatureSources
{
    /**
     * Sources of the given types on `$host` (or relative), by path with
     * query, with the ids they have in the state and the titles of the map
     * layers showing them.
     *
     * @param list<string> $types Type prefixes, e.g. `xhr-json`
     * @return array<string, array{featureSourceIds: list<string>, titles: list<string>}>
     */
    public static function fromHtml(string $html, string $host, string $attribute = 'data-dehydrated-state', array $types = ['xhr-json']): array
    {
        $pattern = '/\s' . preg_quote($attribute, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i';
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER);
        $found = [];
        foreach ($matches as $match) {
            $raw = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
            $state = json_decode(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
            if (!is_array($state)) {
                continue;
            }
            $found = self::mergeFound($found, self::fromState($state, $host, $types));
        }

        return $found;
    }

    /**
     * Sources of the given types from a single decoded dehydrated Mapsight embed state.
     *
     * @param array<string, mixed> $state
     * @param list<string> $types Type prefixes, e.g. `xhr-json`
     * @return array<string, array{featureSourceIds: list<string>, titles: list<string>}>
     */
    public static function fromState(array $state, string $host, array $types = ['xhr-json']): array
    {
        $found = [];
        $paths = [];
        foreach (is_array($state['featureSources'] ?? null) ? $state['featureSources'] : [] as $id => $source) {
            $type = is_array($source) ? ($source['type'] ?? null) : null;
            $url = is_array($source) ? ($source['url'] ?? null) : null;
            if (!is_string($type) || !is_string($url) || !self::hasType($type, $types)) {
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

        foreach (is_array($state['map']['layers'] ?? null) ? $state['map']['layers'] : [] as $layer) {
            $id = is_array($layer) ? ($layer['options']['source']['options']['featureSourceId'] ?? null) : null;
            $title = is_array($layer) ? ($layer['metaData']['title'] ?? null) : null;
            if (is_string($id) && isset($paths[$id]) && is_string($title) && trim($title) !== '') {
                $found[$paths[$id]]['titles'][] = trim($title);
            }
        }

        return self::normalizeFound($found);
    }

    /**
     * Sources of a decoded Mapsight project definition, keyed by path with query.
     *
     * Supports projects whose layers are keyed by feature source id (`layers[id].title`
     * or `layers[id].metaData.title`) as well as dehydrated-style `map.layers`.
     *
     * Options:
     * - `urlBases`: map of symbolic `urlBase` values to URL path prefixes (e.g. `['feeds' => '/feeds']`)
     * - `types`: optional list of source type prefixes to include (`null` includes all sources with a URL)
     *
     * @param array<string, mixed> $project
     * @param array{urlBases?: array<string, string>, types?: ?list<string>} $options
     * @return array<string, array{featureSourceIds: list<string>, titles: list<string>}>
     */
    public static function fromProject(array $project, string $host, array $options = []): array
    {
        $urlBases = is_array($options['urlBases'] ?? null) ? $options['urlBases'] : [];
        $types = isset($options['types']) && is_array($options['types']) ? $options['types'] : null;

        $layers = is_array($project['layers'] ?? null) ? $project['layers'] : [];
        $found = [];
        $paths = [];

        foreach (is_array($project['featureSources'] ?? null) ? $project['featureSources'] : [] as $id => $source) {
            if (!is_array($source)) {
                continue;
            }
            if ($types !== null) {
                $type = $source['type'] ?? null;
                if (!is_string($type) || !self::hasType($type, $types)) {
                    continue;
                }
            }
            $url = $source['url'] ?? null;
            if (!is_string($url) || $url === '') {
                continue;
            }

            $resolvedUrl = self::applyUrlBase($url, $source['urlBase'] ?? null, $urlBases);
            $path = self::path($resolvedUrl, $host);
            if ($path === null) {
                continue;
            }

            $idString = (string) $id;
            $paths[$idString] = $path;
            $found[$path] ??= ['featureSourceIds' => [], 'titles' => []];
            $found[$path]['featureSourceIds'][] = $idString;

            $layer = $layers[$id] ?? $layers[$idString] ?? null;
            if (is_array($layer)) {
                $title = $layer['title'] ?? ($layer['metaData']['title'] ?? null);
                if (is_string($title) && trim($title) !== '') {
                    $found[$path]['titles'][] = trim($title);
                }
            }
        }

        foreach (is_array($project['map']['layers'] ?? null) ? $project['map']['layers'] : [] as $layer) {
            $id = is_array($layer) ? ($layer['options']['source']['options']['featureSourceId'] ?? null) : null;
            $title = is_array($layer) ? ($layer['metaData']['title'] ?? ($layer['title'] ?? null)) : null;
            if (is_string($id) && isset($paths[$id]) && is_string($title) && trim($title) !== '') {
                $found[$paths[$id]]['titles'][] = trim($title);
            }
        }

        return self::normalizeFound($found);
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
     * @param array<string, string> $urlBases
     */
    private static function applyUrlBase(string $url, mixed $urlBase, array $urlBases): string
    {
        if (!is_string($urlBase) || !isset($urlBases[$urlBase])) {
            return $url;
        }

        $prefix = rtrim($urlBases[$urlBase], '/');
        if ($prefix === '') {
            return $url;
        }

        return $prefix . '/' . ltrim($url, '/');
    }

    /**
     * @param array<string, array{featureSourceIds: list<string>, titles: list<string>}> $found
     * @return array<string, array{featureSourceIds: list<string>, titles: list<string>}>
     */
    private static function normalizeFound(array $found): array
    {
        return array_map(static fn(array $source): array => [
            'featureSourceIds' => array_values(array_unique($source['featureSourceIds'])),
            'titles' => array_values(array_unique($source['titles'])),
        ], $found);
    }

    /**
     * @param array<string, array{featureSourceIds: list<string>, titles: list<string>}> $base
     * @param array<string, array{featureSourceIds: list<string>, titles: list<string>}> $incoming
     * @return array<string, array{featureSourceIds: list<string>, titles: list<string>}>
     */
    private static function mergeFound(array $base, array $incoming): array
    {
        foreach ($incoming as $path => $source) {
            $known = $base[$path] ?? ['featureSourceIds' => [], 'titles' => []];
            $known['featureSourceIds'] = array_values(array_unique([...$known['featureSourceIds'], ...$source['featureSourceIds']]));
            $known['titles'] = array_values(array_unique([...$known['titles'], ...$source['titles']]));
            $base[$path] = $known;
        }

        return $base;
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
