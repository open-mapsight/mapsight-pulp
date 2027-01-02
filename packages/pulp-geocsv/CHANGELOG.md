# Changelog

All notable changes to `mapsight/pulp-geocsv` are documented here.

## 1.1.0 - 2026-12-07

### Added

- Add `PulpGeoCSV::reprojectStream()` and `ReprojectStreamHandler::reprojectStream()` for constant-memory row-by-row GeoCSV reprojection.

### Changed

- Conflict with `mapsight/pulp` before 1.5: the streaming handlers use the path-backed `File` API added there.
- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.
