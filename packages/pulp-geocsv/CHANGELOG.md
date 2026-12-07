# Changelog

All notable changes to `mapsight/pulp-geocsv` are documented here.

## Unreleased

### Added

- Add `PulpGeoCSV::reprojectStream()` and `ReprojectStreamHandler::reprojectStream()` for constant-memory row-by-row GeoCSV reprojection.

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.
