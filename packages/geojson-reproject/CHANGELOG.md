# Changelog

All notable changes to `mapsight/geojson-reproject` are documented here.

## 1.1.0 - 2026-12-07

### Added

- Add `GeoJsonReproject::reprojectFeature()` to reproject a single GeoJSON feature or geometry without adding a top-level `crs` member.

### Changed

- Cache parsed `Proj` instances across coordinate transformations to avoid repeated re-parsing in large reprojection streams.
- Handle features with missing `geometry` keys and empty coordinate arrays without triggering PHP warnings.
- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.
