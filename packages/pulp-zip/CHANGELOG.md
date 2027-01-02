# Changelog

All notable changes to `mapsight/pulp-zip` are documented here.

## 1.1.0 - 2026-12-07

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later.

## 1.0.1 - 2026-06-26

### Changed

- License the package under MIT.

## 1.0.0 - 2026-06-18

### Added

- Add `PulpZip::unzip()` to expand matching ZIP archive entries into Pulp files.
- Add `PulpZip::zip()` to collect incoming Pulp files into one ZIP archive.
- Validate ZIP entry paths to reject absolute paths and path traversal segments.
- Stream ZIP input and extracted entries through temporary files to avoid eager archive payload reads.
