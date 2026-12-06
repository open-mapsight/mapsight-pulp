# Pulp GeoJSON

Extension for the Pulp library to handle GeoJSON data, providing tools for transformation, filtering, and conversion.

## Features

- **Format Conversion:**
  - Convert KML and KMZ files to GeoJSON.
  - Export GeoJSON data to CSV.
- **Geometry Manipulation:**
  - **Centroids:** Simplify complex geometries to single points.
  - **Splitting:** Break down multi-geometries (MultiPolygon, MultiLineString, etc.) into individual features.
- **Filtering:** Filter features based on property values or geometry types.
- **Coordinate Re-projection:** Change the coordinate system of your GeoJSON data.

## Requirements

* PHP `zip` extension (optional): needed for extracting KMZ files through the `PulpGeoJson::fromKml` processor.

## Collection Members and Ids

Pulp GeoJSON handlers work on the decoded collection in `$file->content`. These handlers keep top-level members and ids consistent along a pipeline:

```php
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\PulpJSON;

Pulp::start()
    ->pipe(Pulp::src('(current|upcoming)\.geojson', __DIR__ . '/result'))
    ->pipe(PulpJSON::decodeJSON())
    // The callback also receives the file, e.g. to read the collection's buildTimestamp.
    ->pipe(PulpGeoJSON::map(static function (array $feature, File $file): array {
        $feature['properties']['referenceTimestamp'] = $file->content['buildTimestamp'] ?? null;

        return $feature;
    }, ['withFile' => true]))
    // Keep each input's buildTimestamp in a `sources` member of the merged collection.
    ->pipe(PulpGeoJSON::merge('combined.geojson', [
        'includeSourceInformation' => true,
        'sourceMembers' => ['buildTimestamp'],
    ]))
    // Derive metadata from the collection instead of the wall clock.
    ->pipe(PulpGeoJSON::setMembers(static fn(array $collection): array => [
        'buildTimestamp' => $collection['sources'][0]['buildTimestamp'] ?? null,
        'attribution' => ['Example data source'],
    ]))
    // feature.id and properties.id become the same string.
    ->pipe(PulpGeoJSON::syncIds())
    ->pipe(PulpJSON::encodeJSON(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
    ->pipe(Pulp::dest(__DIR__ . '/result'))
    ->run();
```

- `setMembers(array|callable $members)`: a `null` value removes a member; `type` and `features` cannot be set.
- `syncIds(['prefer' => null])`: copies a missing id from the other side and turns integer ids into strings. Two different ids stay untouched unless `prefer` is `"feature"` or `"properties"`. `setIds()` instead invents ids from `title` and suffixes duplicates.
- `split($callback, ['ensure' => [...], 'members' => [...]])`: `ensure` emits the named files even without features, e.g. one feed per area including quiet areas. `members` names top-level members, such as `buildTimestamp`, that every emitted file takes over from the input; without it only `crs` is kept. The callback returns a file name, a list of names, or `null` to drop the feature.

## RSS Feeds

`PulpGeoJSON::toRss()` turns each collection into an RSS 2.0 feed with GeoRSS geometries. Item mappers return arrays (`title`, `link`, `description`, `author`, `categories`, `comments`, `guid`, `guidIsPermaLink`, `pubDate`, `content`, `geometry`); the channel is an array (`title`, `link`, `description`, `language`, `copyright`, `managingEditor`, `webMaster`, `pubDate`, `lastBuildDate`, `categories`, `generator`, `docs`, `ttl`, `selfLink`). Unknown keys throw, so typos do not silently drop elements. Dates default to the collection's `buildTimestamp`, so the same input produces the same feed.

```php
->pipe(PulpGeoJSON::toRss(
    static fn(array $feature): ?array => [
        'title' => $feature['properties']['name'],
        'link' => 'https://example.org/#' . $feature['id'],
        'guid' => $feature['id'],
        'description' => $feature['properties']['summary'] ?? '',
        'geometry' => $feature['geometry'],
    ],
    [
        'title' => 'Example changes',
        'link' => 'https://example.org/',
        'description' => 'Changes in the example area',
        'language' => 'en',
        'selfLink' => 'https://example.org/feeds/example.xml',
    ],
    ['fileName' => static fn(File $file): string => preg_replace('/\.geojson$/', '.xml', $file->fileName)],
))
```

Item mappers may still return pre-rendered `<item>` strings, and a channel callable `(File $file, array $renderedItems)` may return a `<channel>` string; `ToRssHandler::defaultFeatureToItemMapper()` and `defaultChannelMapper()` keep the old output format and are deprecated.
