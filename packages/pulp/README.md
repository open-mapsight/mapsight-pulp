# Pulp

Stream-like file processing for PHP, inspired by Gulp.

Pulp moves `File` objects through a chain of handlers. Source handlers create files, transform handlers edit or replace them, branching handlers fan work out, and destination/result handlers write or collect the final output.

## Features

- **Pipeline API:** Compose file processing as `Pulp::start()->pipe(...)->run()`.
- **Virtual files:** Handlers pass `OpenMapsight\pulp\File` objects with `fileName`, `srcFileName`, and dynamic metadata.
- **Lazy file content:** Files from disk are not read until `$file->content` is accessed.
- **Stream access:** Large-file handlers can call `$file->stream()` to read without loading full content.
- **Branching:** Use `split`, `merge`, `shadow`, `fileSwitch`, and `when` for common flow-control patterns.
- **Extensible:** Implement handlers directly or build package-level helpers around them.

## Quick Start

```php
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;

Pulp::start()
    ->pipe(Pulp::src('.*\.txt', __DIR__ . '/input'))
    ->pipe(Pulp::map(static function (File $file): File {
        $file->content = strtoupper($file->content);

        return $file;
    }))
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

## Core Concepts

### Pipelines

A pipeline is a chain of handlers:

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.json', __DIR__ . '/data'))
    ->pipe(/* handler */)
    ->pipe(Pulp::dest(__DIR__ . '/result'))
    ->run();
```

`run()` starts the chain. If no source handler is present, you can pass files directly:

```php
$file = new File('example.txt');
$file->content = 'Hello';

$results = Pulp::start()
    ->pipe(Pulp::map(static fn(File $file): File => $file))
    ->run($file);
```

### Files

`OpenMapsight\pulp\File` represents a virtual file.

- `$file->fileName`: the pipeline-relative file name.
- `$file->srcFileName`: the original source name/path.
- `$file->content`: dynamic content property. For files sourced from disk, this lazy-loads the full file on first access.
- `$file->stream()`: returns a readable stream. For path-backed files this opens the source file directly; for generated string content it creates a temporary stream.
- `$file->isPathBacked()` / `$file->getContentPath()` / `$file->setContentPath($path, $unlinkOnDestruct = false)`: inspect or replace a file's backing path on disk without loading its contents into memory.
- Additional properties can be attached dynamically, for example `$file->stats` or `$file->isLogicallyEmpty`.

Use `$file->content` for normal transforms. Use `$file->stream()` in handlers that need to process large files without loading them completely.

## API

### Pulp::start()

Creates an empty pipeline.

```php
$pulp = Pulp::start();
```

### Pulp::src($patterns, $directory = '.')

Creates files from matching paths.

- `$patterns`: a string, array of strings, file path, or `File`.
- `$directory`: base directory for recursive matching.

Patterns are regular expressions matched against relative file names.

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.csv', __DIR__ . '/data'))
    ->run();
```

### Pulp::srcFile($fileName, $aliasFileName = null, array $options = [])

Creates one file from a path. If `$aliasFileName` is provided, it becomes the virtual `fileName`.

### Pulp::srcHttp($method, $uri, array $guzzleOptions, $aliasFileName, array $options = [])

Creates one file from an HTTP response body.

```php
Pulp::start()
    ->pipe(Pulp::srcHttp(
        method: 'GET',
        uri: 'https://example.com/large.json',
        guzzleOptions: ['timeout' => 180],
        aliasFileName: 'large.json',
        options: ['sink' => true, 'successStatuses' => [200, 304, 204]],
    ))
    ->run();
```

- `sink => true` writes the body to a temp file and emits a path-backed `File`, so a ~100 MB response does not have to live as a PHP string. The temp file is removed when the last `File` that shares it is released, including clones from `split`, `shadow`, and `results`. Pass a path string to keep the body at a path you manage.
- `client` injects a Guzzle `Client` (tests use a mock handler).
- `successStatuses` throws unless the status is in the list. Pair with Guzzle `http_errors => false` when 304/204 are first-class.
- The file also carries `httpStatus`, `httpLastModified`, `httpEtag`, and `httpType`.

### Pulp::ensureDirectory($directory, $permissions = 0775)

Create `$directory` and its parents if needed, then return the path. Jobs use this for `pulp/cache` before writing sidecar files; `dest` uses the same helper internally.

```php
$cacheDir = Pulp::ensureDirectory(__DIR__ . '/cache');
```

### Pulp::dest($directory, array $options = [])

Writes incoming files atomically into `$directory` using each file's `fileName`. Each file is written to a unique temporary file in the destination directory and moved into place with `rename()`, cleaning up the temporary file on error so readers never observe partial or truncated output. Path-backed files are streamed in chunks without loading their full contents into memory.

The replacement keeps the permissions of the file it replaces and writes through a symlinked target. It needs write access to the destination directory and does not keep the replaced file's owner or hard links.

```php
->pipe(Pulp::dest(__DIR__ . '/result'))
```

Common options:

- `flush`: call `fflush()` (and `fsync()` on local files) before renaming into place.
- `onWrite`: optional callback `fn(string $destPath, File $file): void` invoked after each file has been renamed into place. `$destPath` is the path that was written (the resolved target when the destination is a symlink). It is not called when `handleLogicallyEmpty` skips an unchanged file.
- `skipExceptions`: log write errors and continue.
- `logSkipExceptions`: `stderr`, `stdout`, or `false`.

### Pulp::map($callback)

Transforms or drops files in plain PHP: one file in, at most one file out. For work that needs other handlers per file, use [`Pulp::each`](#pulpeachcallback-array-options--).

```php
->pipe(Pulp::map(static function (File $file): ?File {
    if ($file->fileName === 'skip.txt') {
        return null;
    }

    $file->content .= "\n";

    return $file;
}))
```

### Pulp::filter($callback)

Keeps only files where the callback returns truthy.

```php
->pipe(Pulp::filter(static fn(File $file): bool => str_ends_with($file->fileName, '.json')))
```

### Pulp::results($callback)

Collects all files that reach this handler and calls the callback at the end.

```php
->pipe(Pulp::results(static function (array $files): void {
    // inspect results
}))
```

### Pulp::manifest($fileName, ?callable $entryMapper = null, ?callable $documentMapper = null)

Passes every file through unchanged and, when the stream ends, pushes one more file named `$fileName` that lists them, for example an index of generated feeds.

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.json', __DIR__ . '/build/feeds'))
    ->pipe(Pulp::dest(__DIR__ . '/public/feeds'))
    ->pipe(Pulp::manifest(
        'index.json',
        static fn(File $file): array => ['href' => $file->fileName, 'bytes' => strlen($file->content)],
        static fn(array $entries): array => ['version' => 1, 'feeds' => $entries],
    ))
    ->pipe(Pulp::filter(static fn(File $file): bool => $file->fileName === 'index.json'))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/public/feeds'))
    ->run();
```

- `$entryMapper(File $file): ?array` returns the entry for a file, or `null` to leave the file out of the manifest (it still passes). Default: `['fileName' => $file->fileName]`. It runs when the file reaches `manifest`, so later renames do not change the entry.
- `$documentMapper(array $entries): array` builds the manifest content from the list of entries. Default: `['files' => $entries]`.
- Entries keep the order of the files. Without files the manifest is still pushed, with an empty list.
- The manifest's `content` is an array. Encode it before writing, for example with `PulpJSON::encodeJSON()` from `mapsight/pulp-json`.

### Pulp::split(...$pipelines)

Feeds the same incoming files into multiple branch pipelines and merges each branch's results back into the main pipeline.

Use this when one source should produce several outputs.

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.txt', __DIR__ . '/input'))
    ->pipe(Pulp::split(
        static fn(Pulp $p): Pulp => $p->pipe(Pulp::map(static function (File $file): File {
            $file->fileName = 'upper-' . $file->fileName;
            $file->content = strtoupper($file->content);

            return $file;
        })),
        static fn(Pulp $p): Pulp => $p->pipe(Pulp::map(static function (File $file): File {
            $file->fileName = 'lower-' . $file->fileName;
            $file->content = strtolower($file->content);

            return $file;
        })),
    ))
    ->pipe(Pulp::dest(__DIR__ . '/result'))
    ->run();
```

Branches may be `Pulp` instances or callbacks receiving a new `Pulp` instance.

### Pulp::merge(...$pulps)

Runs independent pipelines and merges their output.

```php
$a = Pulp::start()->pipe(Pulp::src('.*\.json', __DIR__ . '/a'));
$b = Pulp::start()->pipe(Pulp::src('.*\.json', __DIR__ . '/b'));

Pulp::start()
    ->pipe(Pulp::merge($a, $b))
    ->pipe(Pulp::dest(__DIR__ . '/result'))
    ->run();
```

Use `merge` for independent sources. Use `split` when you already have one incoming stream and want multiple outputs from it.

### Pulp::shadow($callback)

Taps the stream into a side pipeline without changing the main stream.

```php
->pipe(Pulp::shadow(static fn(Pulp $p): Pulp => $p
    ->pipe(Pulp::debug())
))
```

`shadow` is useful for diagnostics or side effects. Its branch results are not merged back. Use `split` if branch output should continue downstream.

### Pulp::fileSwitch(array $patterns, ?callable $defaultCb = null)

Routes files into different sub-pipelines by file name.

```php
->pipe(Pulp::fileSwitch([
    '.*\.json' => static fn(Pulp $p): Pulp => $p->pipe(/* JSON handlers */),
    '.*\.xml' => static fn(Pulp $p): Pulp => $p->pipe(/* XML handlers */),
], static fn(Pulp $p): Pulp => $p))
```

### Pulp::when($condition, $branch, array $options = [])

Runs a branch pipeline for some files only, or not at all, without leaving the pipeline. Files that match `$condition` go through `$branch`, and the branch output continues downstream in place of them. The other files pass unchanged.

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.geojson', __DIR__ . '/input'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(Pulp::when($verbose, static fn(Pulp $p): Pulp => $p->pipe(Pulp::debug())))
    ->pipe(Pulp::when(
        static fn(File $file): bool => str_starts_with($file->fileName, 'stops/'),
        static fn(Pulp $p): Pulp => $p->pipe(PulpGeoJSON::merge('stops.geojson')),
        ['skipExceptions' => true],
    ))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

Here `stops/*.geojson` become one `stops.geojson` and the other files are written as they are. If the merge fails, for example on a stop file that is not GeoJSON, nothing is pushed for the stops and the `stops.geojson` from the last good run stays in place.

- `$condition` is `true`, `false`, or a callback that gets each file and returns a bool; any other return value is an error. With `false` the branch is never built or run, so its callback has no side effects.
- `$branch` is a `Pulp`, or a callback that gets a new `Pulp` and returns it, as in `split`.
- The branch is built once, when the stream starts, and gets all matching files as one stream. Handlers that collect files (`results`, `PulpGeoJSON::merge`, …) see every matching file, unlike inside `each` or `fileSwitch`. If no file matches, the branch still ends, so a collecting handler may push an empty result.

Order: files that do not match are pushed downstream at once. Matching files are streamed into the branch as they arrive, but the branch output is pushed when the stream ends, after the other files, as with `split`.

Options:

- `keepInput`: also pass the matching files through unchanged, so the branch adds files instead of replacing them. The branch works on copies. Kept files are pushed at once, like files that do not match.
- `skipExceptions`: if building the branch or any branch handler throws, at a file or at the end of the stream, log the error and push none of the branch output. The matching files are dropped, unless `keepInput` is set; the other files still pass. Errors in `$condition` and in handlers after `when` still fail the run.
- `logSkipExceptions`: `stderr`, `stdout`, or `false`.

Without `skipExceptions`, a branch error fails the run.

Together the two options make an optional extra output that cannot break the main one:

```php
->pipe(Pulp::when(
    $withReport,
    static fn(Pulp $p): Pulp => $p->pipe(new ReportHandler('report.json')),
    ['keepInput' => true, 'skipExceptions' => true],
))
```

All files continue to the next step. With `$withReport`, `report.json` follows them, unless building it fails.

### Pulp::each($callback, array $options = [])

Runs a pipeline for each incoming file and pushes its results instead of the file. The callback receives the file and returns the pipeline, which runs without input files. Use it when the work depends on the file, for example fetching a URL it names:

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.url', __DIR__ . '/feeds'))
    ->pipe(Pulp::each(
        static fn(File $feed): Pulp => Pulp::start()
            ->pipe(Pulp::srcHttp(
                method: 'GET',
                uri: trim($feed->content),
                guzzleOptions: ['timeout' => 30],
                aliasFileName: basename($feed->fileName, '.url') . '.json',
            )),
        ['skipExceptions' => true],
    ))
    ->pipe(Pulp::dest(__DIR__ . '/result'))
    ->run();
```

Start the pipeline with `Pulp::src($file)` to work on the file itself. Wrap a source in `PulpCache::remember()` inside the callback to keep the last good copy per file.

`each` or `map`?

- **`map`** changes a file with plain PHP and returns it, another file, or `null`. It is cheap and runs inline.
- **`each`** builds and runs a whole pipeline per file. Use it when that work needs handlers (`srcHttp`, `PulpCache::remember`, package handlers), may emit several files, or should fail per file (`skipExceptions`). `map` has no `skipExceptions`; an exception stops the run.
- The pipeline of `each` starts empty. Without a source handler or `Pulp::src($file)` it emits nothing.
- Handlers that collect files (`results`, `PulpGeoJSON::merge`, …) inside `each` see one file's results only. Put them after `each` to collect across files.

Options:

- `skipExceptions`: log a failing pipeline and continue with the next file.
- `logSkipExceptions`: `stderr`, `stdout`, or `false`.

### Pulp::debug($length = 30)

Prints a short preview for each file.

### Pulp::delete()

Deletes each file's `srcFileName` from disk.

### Pulp::utf8encode() / Pulp::utf8decode()

Converts string content between ISO-8859-1 and UTF-8.

### Pulp::repairDoubleEncodedUtf8()

Repairs text that a source encoded as UTF-8 twice, such as `Ã¶` for `ö`. This happens
when a server reads UTF-8 data as ISO-8859-1 and writes it out as UTF-8 again. String
content is repaired as a whole; array content, such as decoded JSON, has every string
value repaired at any depth, while keys stay unchanged.

A string is only changed if all of it converts back losslessly and the result is valid
UTF-8. Correct text, ASCII and strings mixing both forms stay as they are.
`Utils::repairDoubleEncodedUtf8($string)` repairs a single string.

```php
Pulp::start()
    ->pipe(Pulp::srcHttp('GET', $url, [], 'places.json'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(Pulp::repairDoubleEncodedUtf8())
    ->pipe(Pulp::dest($outputDirectory))
    ->run();
```

### Pulp::serveHttp(array $options = [])

Sends the first incoming file as the HTTP response and ignores later files. Supports both in-memory strings and path-backed `File` instances (path-backed content is read into memory before it is sent).

```php
->pipe(Pulp::serveHttp([
    'contentType' => 'application/geo+json; charset=utf-8',
    'cacheControl' => 'public, max-age=60',
    'etag' => true,
    'headers' => ['X-Source' => 'pulp'],
]))
```

Options:

- `contentType`: `Content-Type` header string (default: not sent).
- `cacheControl`: `Cache-Control` header string (default: not sent).
- `disposition`: `inline` (default), `attachment`, or `false` / `null` to omit `Content-Disposition`.
- `etag`: `true` to compute a SHA-256 ETag and reply `304 Not Modified` when `If-None-Match` matches (strong or weak `W/`, or `*`) (default `false`).
- `headers`: associative array of extra response headers.
- `exit`: set to `false` to return after sending the response instead of terminating the PHP process (default `true`, as before). The file is not passed downstream.

### Pulp::purgeWebhook($endpointUrl, $urlsForFile, array $options = [])

Sends a JSON `POST` request (`{"urls": [...]}`) to an external cache-invalidation webhook after files pass through (typically right after `Pulp::dest()`). Files always pass downstream unchanged and webhook errors are fail-open by default so an unreachable CDN or reverse proxy never fails the pipeline.

`$urlsForFile` returns the list of URLs to purge for a file. Return an empty array to skip the file, or `null` to send an empty `{}` body (purge everything).

```php
->pipe(Pulp::dest(__DIR__ . '/public/feeds'))
->pipe(Pulp::purgeWebhook(
    'https://cdn.example.com/purge',
    static fn(File $file): array => ['https://example.com/feeds/' . $file->fileName],
    [
        'batch' => true,
        'headers' => ['Authorization' => 'Bearer ' . $token],
    ],
))
```

Options:

- `batch`: collect mapped URLs and send one deduplicated request on stream end (`false` sends one request per file).
- `headers`: extra HTTP request headers (e.g. `Authorization`).
- `timeout`: request timeout in seconds (default `2.0`).
- `connectTimeout`: connect timeout in seconds (default `0.5`).
- `failOpen`: log transport errors and non-2xx responses instead of throwing (default `true`).
- `logErrors`: where fail-open errors are logged: `stderr` (default), `stdout`, or `false`.
- `client`: injectable Guzzle `ClientInterface`, for example in tests.

## Common Patterns

### Read, Transform, Write

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.txt', __DIR__ . '/input'))
    ->pipe(Pulp::map(static function (File $file): File {
        $file->content = trim($file->content) . "\n";

        return $file;
    }))
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

### Fan Out One Source Into Multiple Outputs

```php
Pulp::start()
    ->pipe(Pulp::src('.*\.txt', __DIR__ . '/input'))
    ->pipe(Pulp::split(
        static fn(Pulp $p): Pulp => $p->pipe(/* branch A */),
        static fn(Pulp $p): Pulp => $p->pipe(/* branch B */),
    ))
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

### Choose a Per-File Handler

| Handler | The callback gets | It returns | Files out per file | Use it for |
| --- | --- | --- | --- | --- |
| `map` | the file | the file, another file, or `null` | 0 or 1 | changing content, name or properties in plain PHP |
| `filter` | the file | `true` to keep it | 0 or 1 | dropping files |
| `each` | the file | a pipeline, run without input | any | work that needs handlers per file, such as fetching what a file names |
| `fileSwitch` | a pipeline with the file as input | the pipeline | any | different handlers by file name |
| `when` | the file, then a pipeline with every matching file as input | `true` to send the file into the branch, then the pipeline | 1 if it does not match, any from the branch | optional steps, or steps for some files only |
| `split` | a pipeline with every file as input | the pipeline | any, per branch | several outputs from the same files |

Prefer `map` and `filter` when plain PHP does the job. Reach for `each` when the work depends on the file and needs other handlers.

### Process Large Files With Streams

```php
->pipe(Pulp::map(static function (File $file): File {
    $stream = $file->stream();

    try {
        while (($line = fgets($stream)) !== false) {
            // Process without loading the full file.
        }
    } finally {
        fclose($stream);
    }

    return $file;
}))
```

## Writing Custom Handlers

Most handlers extend `OpenMapsight\pulp\AbstractHandler`.

```php
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

class UppercaseHandler extends AbstractHandler
{
    public function onFile(File $file): void
    {
        $file->content = strtoupper($file->content);
        $this->pushFile($file);
    }
}
```

Handlers can override:

- `onStart()`: called before the first file.
- `onFile(File $file)`: called for each file.
- `onEnd()`: called when the stream ends.

Use `$this->pushFile($file)` to pass output to the next handler. A handler may emit zero, one, or many files.

Constructor arguments are declared with `getConstructorParamDefs()` and accessed via `$this->cp`.

```php
class PrefixHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['prefix'];
    }

    public function onFile(File $file): void
    {
        $file->content = $this->cp->prefix . $file->content;
        $this->pushFile($file);
    }
}
```
