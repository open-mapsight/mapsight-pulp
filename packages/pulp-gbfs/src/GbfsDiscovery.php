<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgbfs;

use RuntimeException;

/**
 * Pure reader for decoded GBFS v2 and v3 discovery documents (`gbfs.json`).
 */
final class GbfsDiscovery
{
    /**
     * Return `[feedName => url]` for the requested feeds, in the order of `$feedNames`.
     * Feeds the discovery does not list are left out. See `PulpGbfs::feedUrls()`.
     *
     * @param array<string, mixed> $discovery
     * @param list<string> $feedNames
     * @return array<string, string>
     */
    public static function feedUrls(array $discovery, array $feedNames, ?string $language = null): array
    {
        $data = $discovery['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('GBFS discovery has no "data" object');
        }

        $feeds = is_array($data['feeds'] ?? null) ? $data['feeds'] : self::languageFeeds($data, $language);
        if ($feeds === null) {
            throw new RuntimeException('GBFS discovery lists no feeds');
        }

        $available = [];
        foreach ($feeds as $feed) {
            if (!is_array($feed) || !is_string($feed['name'] ?? null) || !is_string($feed['url'] ?? null) || $feed['url'] === '') {
                continue;
            }
            $available[$feed['name']] ??= $feed['url'];
        }

        $urls = [];
        foreach ($feedNames as $name) {
            if (isset($available[$name])) {
                $urls[$name] = $available[$name];
            }
        }

        return $urls;
    }

    /**
     * GBFS v2 lists the feeds per language: `data.<language>.feeds`. Picks `$language`
     * (case-insensitive), else the first language.
     *
     * @param array<mixed> $data
     * @return ?array<mixed>
     */
    private static function languageFeeds(array $data, ?string $language): ?array
    {
        $first = null;
        foreach ($data as $key => $entry) {
            if (!is_array($entry) || !is_array($entry['feeds'] ?? null)) {
                continue;
            }
            if ($language !== null && strcasecmp((string) $key, $language) === 0) {
                return $entry['feeds'];
            }
            $first ??= $entry['feeds'];
        }

        return $first;
    }
}
