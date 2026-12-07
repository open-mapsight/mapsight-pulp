# Changelog

All notable changes to `mapsight/pulp-pdo` are documented here.

## 1.1.0 - 2026-12-07

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later.

## 1.0.0 - 2026-10-27

### Added

- Add `PulpPdo::write()` to insert each file's rows into a table, one transaction per file, optionally replacing all or matching rows first.
- Add `PulpPdo::transaction()` to run custom writes per file in a transaction.
- Add `PulpPdo::query()` to emit the rows of a query as a file.
- Add the `setUp` option to prepare a connection, for example create tables, before the first write.
