<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulpmapsight\FeatureSourcesHandler;
use OpenMapsight\pulpmapsight\ProjectFeatureSourcesHandler;

class PulpMapsight
{
    /**
     * Reads the feature sources of Mapsight pages: replaces the incoming
     * HTML files with one file per source that loads over HTTP (`xhr-json`),
     * found in the dehydrated state of the page's embeds. Each file is named
     * by the source's path (with query) and holds
     * `['url' => …, 'path' => …, 'featureSourceIds' => […], 'titles' => […]]`,
     * where `titles` are the titles of the map layers showing the source.
     * Sources found on several pages are emitted once. Pages without
     * sources add nothing; without any, nothing is emitted.
     *
     * Relative URLs resolve against `$origin`; sources on other hosts are
     * skipped.
     *
     * ## Options
     * * `attribute`: the data attribute holding the state (default: `"data-dehydrated-state"`)
     * * `types`: source type prefixes to read (default: `["xhr-json"]`)
     * * `localPaths`: map of URL path prefix => local directory to populate an extra `file` key
     *
     * @param array{
     *     attribute?: string,
     *     types?: list<string>,
     *     localPaths?: array<string, string>,
     * } $options
     */
    public static function featureSources(string $origin, array $options = []): FeatureSourcesHandler
    {
        return new FeatureSourcesHandler($origin, $options);
    }

    /**
     * Reads the feature sources of Mapsight project JSON documents. Incoming
     * files may contain JSON strings or already-decoded arrays. Each emitted
     * file is named by the source's path (with query) and holds
     * `['url' => …, 'path' => …, 'featureSourceIds' => […], 'titles' => […]]`
     * (plus `'file' => ?string` when `localPaths` is configured).
     *
     * ## Options
     * * `extractProjects`: callable `fn(mixed $data, File $file): iterable<array<string, mixed>>`
     *   to locate one or more Mapsight project arrays inside a wrapper document
     * * `urlBases`: map of symbolic `urlBase` names to URL path prefixes (e.g. `['feeds' => '/feeds']`)
     * * `types`: optional list of source type prefixes to filter by (default: `null`, accepts all sources with a URL)
     * * `localPaths`: map of URL path prefix => local directory to populate an extra `file` key
     *
     * @param array{
     *     extractProjects?: callable,
     *     urlBases?: array<string, string>,
     *     types?: ?list<string>,
     *     localPaths?: array<string, string>,
     * } $options
     */
    public static function projectFeatureSources(string $origin, array $options = []): ProjectFeatureSourcesHandler
    {
        return new ProjectFeatureSourcesHandler($origin, $options);
    }
}
