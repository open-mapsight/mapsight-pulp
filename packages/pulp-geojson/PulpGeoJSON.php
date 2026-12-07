<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulpgeojson\BuildInfoHandler;
use OpenMapsight\pulpgeojson\CalculateBBoxesHandler;
use OpenMapsight\pulpgeojson\CalculateCentroidsHandler;
use OpenMapsight\pulpgeojson\FilterDuplicateIdsHandler;
use OpenMapsight\pulpgeojson\FilterGeometryHandler;
use OpenMapsight\pulpgeojson\FilterHandler;
use OpenMapsight\pulpgeojson\FilterStreamHandler;
use OpenMapsight\pulpgeojson\FromArcGisJsonHandler;
use OpenMapsight\pulpgeojson\FromCsvHandler;
use OpenMapsight\pulpgeojson\FromCsvStreamHandler;
use OpenMapsight\pulpgeojson\FromGeoRssHandler;
use OpenMapsight\pulpgeojson\FromKmlHandler;
use OpenMapsight\pulpgeojson\JoinContainingHandler;
use OpenMapsight\pulpgeojson\JoinWithinHandler;
use OpenMapsight\pulpgeojson\MapHandler;
use OpenMapsight\pulpgeojson\MapStreamHandler;
use OpenMapsight\pulpgeojson\MergeHandler;
use OpenMapsight\pulpgeojson\ReprojectHandler;
use OpenMapsight\pulpgeojson\ReprojectStreamHandler;
use OpenMapsight\pulpgeojson\SetIdsHandler;
use OpenMapsight\pulpgeojson\SetMembersHandler;
use OpenMapsight\pulpgeojson\SimplifyGeometriesToSinglePointHandler;
use OpenMapsight\pulpgeojson\SliceHandler;
use OpenMapsight\pulpgeojson\SortHandler;
use OpenMapsight\pulpgeojson\SpatialIndex;
use OpenMapsight\pulpgeojson\SplitHandler;
use OpenMapsight\pulpgeojson\SpreadPointClustersHandler;
use OpenMapsight\pulpgeojson\StatisticsHandler;
use OpenMapsight\pulpgeojson\SyncIdsHandler;
use OpenMapsight\pulpgeojson\ToArcGisJsonHandler;
use OpenMapsight\pulpgeojson\ToCsvHandler;
use OpenMapsight\pulpgeojson\ToRssHandler;
use OpenMapsight\pulpgeojson\ValidateGeometries;

class PulpGeoJSON
{
    public static function reproject(string $destProjection = 'EPSG:4326', ?array $options = null): ReprojectHandler
    {
        return new ReprojectHandler($destProjection, $options);
    }

    /**
     * Stream-reproject a raw GeoJSON FeatureCollection file in constant memory.
     *
     * Operates directly on serialized JSON streams (no `PulpJSON::decodeJSON()` /
     * `PulpJSON::encodeJSON()` needed) and outputs a path-backed `File`.
     */
    public static function reprojectStream(string $destProjection = 'EPSG:4326', array $options = []): ReprojectStreamHandler
    {
        return new ReprojectStreamHandler($destProjection, $options);
    }

    /**
     * Merges all incoming GeoJSON files into one FeatureCollection named `$fileName`.
     *
     * ## Options
     * * `includeSourceInformation`: Sets `properties.source` of every feature to the name of the
     *   file it came from. (default: `false`)
     * * `sourceMembers`: Names of top-level members to keep per input file, e.g.
     *   `['buildTimestamp']`. When set, the result gets a `sources` member listing each input as
     *   `{fileName, features, ...members}` in input order. (default: `[]`)
     *
     * @param {{
     *   includeSourceInformation?: boolean,
     *   sourceMembers?: list<string>,
     * }} [$options]
     */
    public static function merge(string $fileName, array $options = []): MergeHandler
    {
        return new MergeHandler($fileName, $options);
    }

    public static function addBuildInfo(): BuildInfoHandler
    {
        return new BuildInfoHandler();
    }

    /**
     * Sets top-level members, e.g. metadata or attribution, of each FeatureCollection or Feature.
     *
     * `$members` is an array or a callable `(array $geoJson, File $file): array`. Members replace
     * existing members of the same name; `null` removes a member. `type` and `features` cannot be
     * set.
     *
     * @param array<string, mixed>|callable(array, \OpenMapsight\pulp\File): array<string, mixed> $members
     */
    public static function setMembers(array|callable $members): SetMembersHandler
    {
        return new SetMembersHandler($members);
    }

    public static function addStatistics(string|array|null $name = null): StatisticsHandler
    {
        return new StatisticsHandler($name);
    }

    public static function calculateBBoxes(): CalculateBBoxesHandler
    {
        return new CalculateBBoxesHandler();
    }

    public static function calculateCentroids(): CalculateCentroidsHandler
    {
        return new CalculateCentroidsHandler();
    }

    /**
     * ## Options
     * * `skipExceptions`: If an exception is thrown in the handler, the corresponding feature is
     *   replaced with an "error feature". (default: `false`)
     * * `withFile`: Also pass the file to the handler: `$handler($feature, $file)`. The file's
     *   content is still the unfiltered collection, so members such as `buildTimestamp` are
     *   available. (default: `false`)
     *
     * @param {Fn($feature: Feature[, $file: File]) -> boolean} [$handler]
     * @param {{
     *   skipExceptions?: boolean,
     *   withFile?: boolean,
     * }} [$options]
     */
    public static function filter(?callable $handler = null, array $options = []): FilterHandler
    {
        return new FilterHandler($handler, $options);
    }

    /**
     * Stream-filter features in a raw GeoJSON FeatureCollection file in constant memory.
     *
     * Operates directly on serialized JSON streams and outputs a path-backed `File`.
     */
    public static function filterStream(callable $handler, array $options = []): FilterStreamHandler
    {
        return new FilterStreamHandler($handler, $options);
    }

    /**
     * ## Options
     * * `skipExceptions`: If an exception is thrown in the handler, the corresponding geometry is
     *   removed and the exception is printed to stdout. (default: `false`)
     *
     * @param {Fn($feature: Feature) -> bool} [$handler]
     * @param {{
     *   skipExceptions?: boolean,
     * }} [$options]
     */
    public static function filterGeometry(
        ?callable $handler = null,
        array $options = []
    ): FilterGeometryHandler {
        return new FilterGeometryHandler($handler, $options);
    }

    public static function simplifyGeometriesToSinglePoint(): SimplifyGeometriesToSinglePointHandler
    {
        return new SimplifyGeometriesToSinglePointHandler();
    }

    /**
     * ## Options
     * * `skipExceptions`: If an exception is thrown in the handler, the corresponding feature is
     *   replaced with an "error feature". (default: `false`)
     * * `withFile`: Also pass the file to the handler: `$handler($feature, $file)`. The file's
     *   content is still the unmapped collection, so members such as `buildTimestamp` are
     *   available. (default: `false`)
     *
     * @param {Fn($feature: Feature[, $file: File]) -> Feature} [$handler]
     * @param {{
     *   skipExceptions?: boolean,
     *   withFile?: boolean,
     * }} [$options]
     */
    public static function map(?callable $handler = null, array $options = []): MapHandler
    {
        return new MapHandler($handler, $options);
    }

    /**
     * Stream-map features in a raw GeoJSON FeatureCollection file in constant memory.
     *
     * Operates directly on serialized JSON streams and outputs a path-backed `File`.
     */
    public static function mapStream(callable $handler, array $options = []): MapStreamHandler
    {
        return new MapStreamHandler($handler, $options);
    }

    public static function sort(callable $callback): SortHandler
    {
        return new SortHandler($callback);
    }

    public static function slice($start = null, $length = null): SliceHandler
    {
        return new SliceHandler($start, $length);
    }

    /**
     * Distributes features into files by name. `$callback($feature)` returns a file name, a list
     * of file names (the feature is copied into each), or `null` to drop the feature.
     *
     * ## Options
     * * `ensure`: File names that are emitted even when no feature was assigned to them, as empty
     *   FeatureCollections, e.g. one feed per area including quiet areas. (default: `[]`)
     * * `members`: Names of top-level members that every emitted file takes over from the input,
     *   e.g. `['buildTimestamp']`. With several input files, the last one that has the member
     *   wins. (default: `[]`)
     *
     * @param {{
     *   ensure?: list<string>,
     *   members?: list<string>,
     * }} [$options]
     */
    public static function split(callable $callback, array $options = []): SplitHandler
    {
        return new SplitHandler($callback, $options);
    }

    public static function spreadPointClusters(array $options = []): SpreadPointClustersHandler
    {
        return new SpreadPointClustersHandler($options);
    }

    /**
     * ## Options
     * * `skipEmptyInput`: Ignores and logs on empty input file.
     *   (default: `false`)
     * * `logSkipEmptyInput`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *   * `"feature"`: emit a virtual file containing one error feature.
     * * `skipExceptions`: Skips and logs Exceptions when processing geo rss files. No virtual
     *   file is emitted. (default: `false`)
     * * `logSkipExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *   * `"feature"`: emit a virtual file containing one error feature.
     * * `skipItemExceptions`: Skips Exceptions when processing rss items. Skips the whole item
     *   and prints the exception to stdout. (default: `false`)
     * * `logSkipItemExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *   * `"feature"`: emit a virtual file containing one error feature.
     * * `skipGeometryExceptions`: Skips Exceptions when processing geometries. Sets geometry to
     *   `null` and prints the exception to stdout. (default: `false`)
     * * `logSkipGeometryExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     * * `workaroundUnclosed`: Closes unclosed polygons and linestrings by copying the first
     *    coordinate to the end of the coordinate list. (default: `false`)
     * * `logWorkaroundUnclosed`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *
     * @param {Fn($item: \SimpleXMLElement, $feature: Feature) -> Feature} [$handler]
     * @param {{
     *   skipGeometryExceptions?: boolean,
     *   logSkipGeometryExceptions?: false | "stdout" | "stderr",
     *   skipItemExceptions?: boolean,
     *   logSkipItemExceptions?: false | "stdout" | "stderr" | "feature",
     *   workaroundUnclosed?: boolean,
     *   logWorkaroundUnclosed?: false | "stdout" | "stderr",
     * }} [$options]
     */
    public static function fromGeoRss(
        ?callable $handler = null,
        array $options = []
    ): FromGeoRssHandler {
        return new FromGeoRssHandler($handler, $options);
    }

    /**
     * Converts each FeatureCollection into an RSS 2.0 feed (with GeoRSS geometries).
     *
     * `$featureToItemMapper($feature, $file)` returns an item array with the keys in
     * `ToRssHandler::ITEM_KEYS` (`title`, `link`, `description`, `author`, `categories`,
     * `comments`, `guid`, `guidIsPermaLink`, `pubDate`, `content`, `geometry`), a pre-rendered
     * `<item>` string, or `null` to skip the feature. Default: `ToRssHandler::defaultItem()`.
     *
     * `$channel` is an array with the keys in `ToRssHandler::CHANNEL_KEYS` (`title`, `link`,
     * `description`, `language`, `copyright`, `managingEditor`, `webMaster`, `pubDate`,
     * `lastBuildDate`, `categories`, `generator`, `docs`, `ttl`, `selfLink`), or a callable
     * `($file, list<string> $renderedItems)` returning such an array or a `<channel>` string.
     *
     * Dates default to the collection's `buildTimestamp` member, so the same input produces the
     * same feed.
     *
     * ## Options
     * * `fileName`: New file name, or a callable `(File $file): string`. (default: unchanged)
     *
     * @param {{
     *   fileName?: string|callable,
     * }} [$options]
     */
    public static function toRss(
        callable|string|null $featureToItemMapper = null,
        callable|array|string|null $channel = null,
        array $options = []
    ): ToRssHandler {
        return new ToRssHandler($featureToItemMapper, $channel, $options);
    }

    public static function fromCsv(
        string $fieldSeparator = ';',
        string $lineSeparator = "\n",
        string $quoteChar = '"',
        string $rowToFeatureMapper = FromCsvHandler::class . '::defaultRowToFeatureMapper'
    ): FromCsvHandler {
        return new FromCsvHandler($fieldSeparator, $lineSeparator, $quoteChar, $rowToFeatureMapper);
    }

    /**
     * Stream-convert a CSV file directly into a GeoJSON FeatureCollection file in constant memory.
     */
    public static function fromCsvStream(
        string $fieldSeparator = ';',
        string $lineSeparator = "\n",
        string $quoteChar = '"',
        ?callable $rowToFeatureMapper = null,
        array $options = [],
    ): FromCsvStreamHandler {
        return new FromCsvStreamHandler($fieldSeparator, $lineSeparator, $quoteChar, $rowToFeatureMapper, $options);
    }

    public static function toCsv(
        string $fieldSeparator = ';',
        string $lineSeparator = "\n",
        string $quoteChar = '"',
        string $featureToRowMapper = ToCsvHandler::class . '::defaultFeatureToRowMapper'
    ): ToCsvHandler {
        return new ToCsvHandler($fieldSeparator, $lineSeparator, $quoteChar, $featureToRowMapper);
    }

    public static function fromKml(): FromKmlHandler
    {
        return new FromKmlHandler();
    }

    public static function setIds(): SetIdsHandler
    {
        return new SetIdsHandler();
    }

    /**
     * Makes `feature.id` and `properties.id` the same string without losing information: a
     * missing side is copied from the other, integer ids become strings, and two different ids
     * are left untouched unless `prefer` names the side that wins. Unlike `setIds()` it never
     * invents or suffixes ids.
     *
     * ## Options
     * * `prefer`: `"feature"` or `"properties"` to resolve differing ids. (default: `null`, keep both)
     *
     * @param {{
     *   prefer?: "feature"|"properties"|null,
     * }} [$options]
     */
    public static function syncIds(array $options = []): SyncIdsHandler
    {
        return new SyncIdsHandler($options);
    }

    public static function fromArcGisJson(
        ?string $idAttribute = null
    ): FromArcGisJsonHandler {
        return new FromArcGisJsonHandler($idAttribute);
    }

    public static function toArcGisJson(
        string $idAttribute = 'OBJECTID'
    ): ToArcGisJsonHandler {
        return new ToArcGisJsonHandler($idAttribute);
    }

    /**
     * ## Options
     * * `skipExceptions`: Skips Exceptions when processing geometries. Sets the geometry to
     *   `null`. (default: `false`)
     * * `logSkipExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *   * `"feature"`: replaces feature with an error feature
     *
     * @param {{
     *   skipExceptions?: boolean,
     *   logSkipExceptions?: false | "stdout" | "stderr" | "feature",
     * }} [$options]
     */
    public static function validateGeometries(
        array $options = []
    ): ValidateGeometries {
        return new ValidateGeometries($options);
    }

    public static function filterDuplicateIds(): FilterDuplicateIdsHandler
    {
        return new FilterDuplicateIdsHandler();
    }

    /**
     * Sets `properties[$property]` of each feature to the list of polygons that contain it,
     * mapped with `$mapper` (default: the polygon's `properties`; null leaves it out), in the order of
     * `SpatialIndex::containing()`: the polygon containing the representative point first,
     * then those containing other vertices. Features without a match get an empty list.
     *
     * `$polygons` is a pipeline ending with decoded GeoJSON, a `SpatialIndex`, a
     * FeatureCollection or a list of features, in WGS84 lon/lat. A pipeline or array is
     * indexed once, on the first file.
     *
     * @param (callable(array $polygon): mixed)|null $mapper
     * @param (callable(array $geometry): ?array)|null $anchor overrides the representative
     *   point: returns a `[lon, lat]` position, a Point geometry or null
     */
    public static function joinContaining(
        Pulp|SpatialIndex|array $polygons,
        string $property,
        ?callable $mapper = null,
        ?callable $anchor = null,
    ): JoinContainingHandler {
        return new JoinContainingHandler($polygons, $property, $mapper, $anchor);
    }

    /**
     * Sets `properties[$property]` of each feature to the list of features within `$meters`
     * (geodesic) of it, nearest first, mapped with `$mapper` (default: the feature's
     * `properties` plus `distance` in whole metres; null leaves it out). `$limit` keeps
     * the nearest ones only and applies before the mapper.
     *
     * `$features` is a pipeline ending with decoded GeoJSON, a `SpatialIndex`, a
     * FeatureCollection or a list of features, in WGS84 lon/lat. A pipeline or array is
     * indexed once, on the first file.
     *
     * @param (callable(array $feature, float $distance): mixed)|null $mapper
     */
    public static function joinWithin(
        Pulp|SpatialIndex|array $features,
        float $meters,
        string $property,
        ?callable $mapper = null,
        ?int $limit = null,
    ): JoinWithinHandler {
        return new JoinWithinHandler($features, $meters, $property, $mapper, $limit);
    }
}
