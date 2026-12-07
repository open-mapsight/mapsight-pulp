# Pulp GeoJSON

Extension for the Pulp library to handle GeoJSON data, providing tools for transformation, filtering, and conversion.

## Features

- **Constant-Memory Streaming:** Reproject, map, filter, and convert CSV to GeoJSON `FeatureCollection` streams one feature at a time without decoding entire documents into PHP arrays.
- **Format Conversion:**
  - Convert KML and KMZ files to GeoJSON.
  - Convert CSV files to GeoJSON (`PulpGeoJSON::fromCsv()` and streaming `PulpGeoJSON::fromCsvStream()`).
  - Export GeoJSON data to CSV.
- **Geometry Manipulation:**
  - **Centroids:** Simplify complex geometries to single points.
  - **Splitting:** Break down multi-geometries (MultiPolygon, MultiLineString, etc.) into individual features.
- **Filtering & Mapping:** Filter and map features in memory or via streaming handlers.
- **Coordinate Re-projection:** Change the coordinate system of your GeoJSON data (`PulpGeoJSON::reproject()` and streaming `PulpGeoJSON::reprojectStream()`).

## Constant-Memory Streaming

For large GeoJSON files, use the streaming handlers directly on raw files (without `PulpJSON::decodeJSON()` / `PulpJSON::encodeJSON()`). Each stage reads from `$file->stream()`, processes one feature at a time, writes to an ephemeral temporary file, and hands a path-backed `File` to the next handler:

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpGeoJSON;

Pulp::start()
    ->pipe(Pulp::src('.*\.geojson', __DIR__ . '/input'))
    ->pipe(PulpGeoJSON::reprojectStream('EPSG:3857', ['includeZCoordinate' => false]))
    ->pipe(PulpGeoJSON::filterStream(static fn(array $feature): bool => ($feature['geometry']['type'] ?? null) === 'Point'))
    ->pipe(PulpGeoJSON::mapStream(static function (array $feature): array {
        $feature['properties']['processed'] = true;

        return $feature;
    }))
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

Convert a large CSV directly into a GeoJSON `FeatureCollection` stream:

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.csv', __DIR__ . '/input'))
    ->pipe(PulpGeoJSON::fromCsvStream())
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

Features are decoded as associative arrays, like `PulpJSON::decodeJSON()` does, so callbacks receive the same arrays as in memory. As with `PulpJSON::encodeJSON()`, empty or list-like nested objects are written as JSON arrays; only an empty top-level `properties` object is kept as `{}`.

`fromCsvStream()` reads CSV like `fromCsv()` (backslash escapes are removed), but a quoted field may contain the line separator, and a UTF-8 BOM is dropped.

Low-level streaming primitives are also available: `FeatureCollectionStreamReader` and `FeatureCollectionStreamWriter` under `OpenMapsight\pulpgeojson\Streaming`, and `ReprojectStreamHandler::reprojectStream()` / `FromCsvStreamHandler::convertStream()` for raw streams.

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

## Spatial Joins

`PulpGeoJSON::joinContaining()` and `PulpGeoJSON::joinWithin()` add features of a side input to each feature: the polygons that contain it, or the features within a distance of it. Point-in-polygon tests and geodesic distances come from [phpgeo](https://github.com/mjaschen/phpgeo).

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\PulpJSON;

$districts = Pulp::start()
    ->pipe(Pulp::src('districts\.geojson', __DIR__ . '/data'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(PulpGeoJSON::reproject('EPSG:4326'));

$benches = Pulp::start()
    ->pipe(Pulp::src('benches\.geojson', __DIR__ . '/data'))
    ->pipe(PulpJSON::decodeJSON());

Pulp::start()
    ->pipe(Pulp::src('stops\.geojson', __DIR__ . '/data'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(PulpGeoJSON::joinContaining(
        $districts,
        'districts',
        static fn(array $district): string => $district['properties']['name'],
    ))
    ->pipe(PulpGeoJSON::joinWithin($benches, 150, 'benches', limit: 3))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/result'))
    ->run();
```

A stop in the district "North" gets `"districts": ["North"]`. `benches` lists the properties of up to three benches within 150 m, nearest first, each with `distance` in whole metres. A mapper that returns `null` leaves that match out.

- A side input is a pipeline, a `SpatialIndex`, a FeatureCollection or a list of features. A pipeline must end with decoded GeoJSON (`PulpJSON::decodeJSON()`). It runs once, on the first file, and not at all if no file arrives. To use one side input in several handlers, build a `SpatialIndex` and pass that.
- All data must be WGS84 lon/lat. A collection with another `crs` throws; reproject it with `PulpGeoJSON::reproject('EPSG:4326')` first.
- `joinContaining()` lists the polygon containing the representative point first, then polygons containing other vertices, in vertex order. The representative point is the Point itself, the first Point of a GeometryCollection, else the first vertex; the `anchor` callable can return another `[lon, lat]`. Holes are respected, and a MultiPolygon contains a position if any part does. A polygon that a line only passes through, without a vertex inside, is not listed.
- Positions exactly on an edge follow phpgeo's PNPOLY test: on an axis-aligned rectangle they are inside on the south and west edges and outside on the north and east edges, so a position on an edge shared by two polygons belongs to one of them.
- `joinWithin()` measures from every vertex and segment of one geometry to every vertex and segment of the other, so a long segment passing near a point matches even if its vertices are far away. The distance is 0 where the geometries cross or one lies inside a polygon of the other.

### SpatialIndex

`SpatialIndex` answers the same questions without a pipeline:

```php
use OpenMapsight\pulpgeojson\SpatialIndex;

$districts = SpatialIndex::fromPulp($districtsPipeline);
$districts->containing($geometry);         // list of district features

$roads = SpatialIndex::fromFeatureCollection($roadCollection);
$roads->within($geometry, 50.0, limit: 5); // [['feature' => [...], 'distance' => 12.345], ...]
$roads->distanceTo($geometry);             // metres to the nearest road, or null

$byName = $roads->groupBy('name');         // or groupBy(static fn(array $road): ?string => ...)
($byName['Some Road'] ?? null)?->distanceTo($geometry);
```

Groups share the converted geometries, so `groupBy()` is cheap and each look-up only measures that group.

Accuracy and cost:

- Distances use phpgeo's sphere (Haversine with the mean Earth radius, rounded to millimetres), within about 0.5 % of ellipsoidal distances.
- Segments are great-circle arcs, as in phpgeo, while GeoJSON defines straight lines in lon/lat. They differ by about L² · tan(latitude) / 8: 2 cm for a 1 km segment at 50°, but about 120 m for a 70 km east-west segment. Add vertices to very long segments if that matters.
- Containment uses straight lon/lat edges. Polygons crossing the antimeridian are not supported.
- Geometries are converted once per index, and a grid over their bounding boxes keeps queries local: joining 200 lines and polygons against 2,000 points within 150 m takes about 35 ms. Containment costs about 50–100 µs per position and candidate polygon of 1,000 vertices.
