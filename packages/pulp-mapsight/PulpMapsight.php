<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulpmapsight\ConfigFeatureSourcesHandler;

class PulpMapsight
{
    /**
     * Reads the feature sources of Mapsight configs, the JSON object passed to
     * `create()` or `browserEmbed()`. Expects decoded content, as
     * `PulpJSON::decodeJSON()` produces, and replaces the incoming files with
     * one file per source path. Each file is named by the source's path (with
     * query) and holds `['url' => …, 'path' => …, 'featureSourceIds' => […], 'titles' => […]]`,
     * where `titles` are the `metaData.title` of the map layers showing the
     * source, plus `'file' => ?string` when `localPaths` is set. Sources found
     * in several configs are emitted once; without any, nothing is emitted.
     *
     * Relative URLs resolve against `$origin`; only sources with the same
     * scheme, host and effective port are included.
     *
     * ## Options
     * * `extractConfigs`: callable `fn(array $data, File $file): iterable<array<string, mixed>>`
     *   that returns the Mapsight configs inside a wrapper document, such as a CMS export
     *   (default: the file's content is one config)
     * * `types`: source type prefixes to include, e.g. `["xhr-json"]` (default: every source with a URL)
     * * `localPaths`: map of URL path prefix => local directory to populate the `file` key
     *
     * @param array{
     *     extractConfigs?: callable,
     *     types?: list<string>,
     *     localPaths?: array<string, string>,
     * } $options
     */
    public static function configFeatureSources(string $origin, array $options = []): ConfigFeatureSourcesHandler
    {
        return new ConfigFeatureSourcesHandler($origin, $options);
    }
}
