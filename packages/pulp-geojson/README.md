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
