# Changelog

All notable changes to `mapsight/pulp` are documented here.

## Unreleased

### Added

- Add `File::isPathBacked()`, `File::hasStringContent()`, `File::getContentPath()`, and `File::setContentPath()` so streaming handlers can swap temporary backing files without loading contents into memory.

### Changed

- Write files atomically in `Pulp::dest()` via a unique temporary file in the destination directory followed by `rename()`, cleaning up temporary files on failure and streaming path-backed `File` instances in chunks. When `flush => true` is set, local files are also `fsync()`ed before renaming.

## 1.4.0 - 2026-11-20

### Added

- Add `Pulp::repairDoubleEncodedUtf8()` and `Utils::repairDoubleEncodedUtf8()` to repair text a source encoded as UTF-8 twice (`Ã¶` → `ö`). Only strings that convert back losslessly change.

## 1.3.0 - 2026-10-27

### Added

- Add `Pulp::each()` to run a pipeline per incoming file, for work that depends on the file, such as fetching the URL it names.

### Fixed

- Remove the temp file created by `srcHttp` `sink => true` when the last path-backed `File` is released, including clones. A failed request removes it immediately. A caller-supplied sink path is left in place.

## 1.2.0 - 2026-09-02

### Added

- Add `Pulp::ensureDirectory()` for the race-free mkdir used by dest and cache jobs.
- Add `srcHttp` disk sink (`sink => true` or a path) so large responses stay path-backed `File`s.
- Attach `httpStatus`, `httpLastModified`, `httpEtag`, and `httpType` on files from `srcHttp`.
- Add `srcHttp` options `client` (injectable Guzzle client) and `successStatuses`.

## 1.1.0 - 2026-06-18

### Added

- Add lazy path-backed `File` instances via `File::fromPath()`.
- Add `File::stream()` for streaming file content without eagerly loading large files into memory.
- Add `Pulp::split()` to fan out one input stream into multiple branch pipelines and merge their results.
- Expand README examples and cover them with tests.
