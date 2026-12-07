# Changelog

All notable changes to `mapsight/pulp-geojson` are documented here.

## Unreleased

### Added

- Add constant-memory streaming GeoJSON handlers: `PulpGeoJSON::reprojectStream()`, `PulpGeoJSON::mapStream()`, `PulpGeoJSON::filterStream()`, and `PulpGeoJSON::fromCsvStream()`.
- Add `FeatureCollectionStreamReader`, `FeatureCollectionStreamWriter`, and `GeoJsonStreamHelper` under `OpenMapsight\pulpgeojson\Streaming` for incremental GeoJSON `FeatureCollection` processing.

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.
