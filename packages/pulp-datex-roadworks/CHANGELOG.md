# Changelog

All notable changes to `mapsight/pulp-datex-roadworks` are documented here.

## Unreleased

### Added

- Re-exported `PulpDatexRoadworks::srcMobilithekOrFixture()` delegating to `PulpMobilithek::srcOrFixture()`.

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later.

## 1.0.0 - 2026-09-04

### Added

- Add `PulpDatexRoadworks::roadworksGeoJson()` and `DatexRoadworksBuilder` to emit one GeoJSON feature per in-bbox DATEX II `SituationPublication` record.
- Add bounding box filtering and presentation-neutral roadworks properties (record id, validity, maintenance type, duration).
- Read DATEX `<latitude>`/`<longitude>` and GML `posList` / `pos` (EPSG:4326 lat/lon → GeoJSON lon, lat).
- Add `PulpDatexRoadworks::srcMobilithek()` and `mobilithekGuzzleOptions()`, delegated to `mapsight/pulp-mobilithek`.
