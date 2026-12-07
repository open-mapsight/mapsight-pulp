# Changelog

All notable changes to `mapsight/pulp-json` are documented here.

## 1.1.0 - 2026-12-07

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.

### Fixed

- Name the file in `decodeJSON()` errors. The message said `Decoding json file "" failed` for every file.
