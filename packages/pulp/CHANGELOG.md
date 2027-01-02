# Changelog

All notable changes to `mapsight/pulp` are documented here.

## 1.6.0 - 2026-12-07

### Added

- Add `Pulp::serveHttp()` options (`contentType`, `cacheControl`, `etag` with `If-None-Match` 304 handling, `disposition`, `headers`, and path-backed `File` support).
- Add `Pulp::dest()` `onWrite` callback invoked after each atomic rename completes.
- Add `Pulp::purgeWebhook()` (`PurgeWebhookHandler`) to POST fail-open JSON cache-invalidation webhooks (`{"urls": [...]}`) per file or batched at stream end.

## 1.5.0 - 2026-12-07

### Added

- Add `File::isPathBacked()`, `File::hasStringContent()`, `File::getContentPath()`, and `File::setContentPath()` so streaming handlers can swap temporary backing files without loading contents into memory.
- Add `Pulp::when()` to send the files that match a condition through a branch pipeline while the others pass unchanged. With `false` the branch is never built. The branch gets all matching files as one stream, so collecting handlers work across files; with `skipExceptions` a failing branch pushes none of its output, and with `keepInput` the matching files pass as well, so the branch only adds files.
- Add `Pulp::manifest()` to pass files through and push one more file that lists them, such as a feed index. Its content is an array built by optional entry and document mappers.
- Add `Utils::setLogHandler()` to send Pulp's log messages to a callback instead of STDERR and STDOUT, for example into a job's run log. It returns the previous handler, so it can be restored.

### Changed

- Write files atomically in `Pulp::dest()` via a unique temporary file in the destination directory followed by `rename()`, cleaning up temporary files on failure and streaming path-backed `File` instances in chunks. When `flush => true` is set, local files are also `fsync()`ed before renaming. Temporary files are created owner-only and get the replaced file's permissions (or the umask default) just before the rename; a symlinked target is written through. Because each write creates a new file, the process needs write access to the destination directory, and the replaced file's owner and hard links are not kept.
- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.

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
