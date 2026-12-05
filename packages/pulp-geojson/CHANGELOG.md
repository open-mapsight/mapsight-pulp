# Changelog

All notable changes to `mapsight/pulp-geojson` are documented here.

## Unreleased

### Added

- Add constant-memory streaming GeoJSON handlers: `PulpGeoJSON::reprojectStream()`, `PulpGeoJSON::mapStream()`, `PulpGeoJSON::filterStream()`, and `PulpGeoJSON::fromCsvStream()`.
- Add `FeatureCollectionStreamReader`, `FeatureCollectionStreamWriter`, and `GeoJsonStreamHelper` under `OpenMapsight\pulpgeojson\Streaming` for incremental GeoJSON `FeatureCollection` processing.
