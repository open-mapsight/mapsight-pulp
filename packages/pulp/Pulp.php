<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulp\DebugHandler;
use OpenMapsight\pulp\DeleteHandler;
use OpenMapsight\pulp\DestHandler;
use OpenMapsight\pulp\EachHandler;
use OpenMapsight\pulp\File;
use OpenMapsight\pulp\FileSwitchHandler;
use OpenMapsight\pulp\FilterHandler;
use OpenMapsight\pulp\Handler;
use OpenMapsight\pulp\ManifestHandler;
use OpenMapsight\pulp\MapHandler;
use OpenMapsight\pulp\MergeHandler;
use OpenMapsight\pulp\PurgeWebhookHandler;
use OpenMapsight\pulp\RepairDoubleEncodedUtf8Handler;
use OpenMapsight\pulp\ResultsHandler;
use OpenMapsight\pulp\ServeHttpHandler;
use OpenMapsight\pulp\ShadowHandler;
use OpenMapsight\pulp\SplitHandler;
use OpenMapsight\pulp\SrcFileHandler;
use OpenMapsight\pulp\SrcHandler;
use OpenMapsight\pulp\SrcHttpHandler;
use OpenMapsight\pulp\Utf8DecodeHandler;
use OpenMapsight\pulp\Utf8EncodeHandler;
use OpenMapsight\pulp\WhenHandler;
use RuntimeException;

class Pulp implements Handler
{
    private ?Handler $firstHandler = null;
    private ?Handler $lastHandler = null;
    private array $result = [];

    public static function start(): Pulp
    {
        return new self();
    }

    public static function src($pattern, $directory = null): SrcHandler
    {
        return new SrcHandler($pattern, $directory);
    }

    /**
     * ## Options
     * * `skipExceptions`: Skips file (no virtual file is emitted) on exception, and logs.
     *   (default: `false`)
     * * `logSkipExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     */
    public static function srcFile(
        $fileName,
        $aliasFileName = null,
        array $options = []
    ): SrcFileHandler {
        return new SrcFileHandler($fileName, $aliasFileName, $options);
    }

    /**
     * ## Options
     * * `sink`: `true` writes the body to a temp file and emits a path-backed
     *   `File` (use this for large responses). The temp file is removed when
     *   the last `File` that shares it is released, including clones. A string
     *   path writes there and is left in place.
     *   (default: `null` — load the body as a string)
     * * `client`: Guzzle `Client` instance. Tests inject a mock handler here.
     *   (default: `new Client()`)
     * * `successStatuses`: when set, any other HTTP status throws.
     *   Useful for `http_errors => false` plus 200/304/204.
     * * `skipExceptions`: Skips file (no virtual file is emitted) on exception, and logs.
     *   (default: `false`)
     * * `logSkipExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *
     * The emitted file also has `httpStatus`, `httpLastModified`, `httpEtag`,
     * and `httpType` (the Mobilithek `Type` header).
     */
    public static function srcHttp(
        $method,
        $uri,
        array $guzzleOptions,
        $aliasFileName,
        array $options = []
    ): SrcHttpHandler {
        return new SrcHttpHandler(
            $method,
            $uri,
            $guzzleOptions,
            $aliasFileName,
            $options
        );
    }

    /**
     * Writes incoming files atomically via a temporary file in the destination directory
     * followed by `rename()`, cleaning up the temporary file on error. Path-backed files
     * are streamed in chunks without loading their full contents into memory.
     *
     * ## Options
     * * `flush`: `fflush`es (and `fsync`s local files) before renaming into place (default: `false`)
     * * `handleLogicallyEmpty`: skips write if the "virtual" file has its `isLogicallyEmpty`
     *   parameter set to `true` and the size of the "physical" destination file has the same
     *   length as the value in `logicallyEmptyContent`, **REGARDLESS OF THE ACTUALL CONTENT**.
     *   If the `isLogicallyEmpty` is set, but the file length is different,
     *   `logicallyEmptyContent` gets written to the file.
     *
     *   **WARNING**: overwrites the "physical" destination file with `logicallyEmptyContent` if
     *   the "virtual" files `isLogicallyEmpty` parameter is set to `true`! So watch out if you're
     *   reusing a `File` object, and set `isLogicallyEmpty` to `false` to be sure, that your file
     *   doesn't get destroyed.
     *
     *   **WARNING**: **DON'T USE THIS OPTION, IT IS A FOOTGUN**
     *
     *   (default: `false`)
     * * `logicallyEmptyContent`: see `handleLogicallyEmpty` option (default: `""`)
     * * `onWrite`: optional callback `fn (string $destPath, File $file): void` invoked right
     *   after each file is atomically renamed into place.
     * * `skipExceptions`: Ignores exceptions and logs them. (default: `false`)
     * * `logSkipExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *
     * @param {string} $directory The path that is used as the base directory path to store the
     * files
     * @param {{
     *    flush?: boolean,
     *    skipWriteOnEmptyFile?: boolean,
     *    logicallyEmptyContent?: [u8],
     * }} [$options]
     */
    public static function dest($directory, array $options = []): DestHandler
    {
        return new DestHandler($directory, $options);
    }

    /**
     * Create `$directory` (and parents) if needed, then return the path.
     */
    public static function ensureDirectory(string $directory, int $permissions = 0o775): string
    {
        return pulp\Utils::ensureDirectory($directory, $permissions);
    }

    public static function delete(): DeleteHandler
    {
        return new DeleteHandler();
    }

    public static function filter($callback): FilterHandler
    {
        return new FilterHandler($callback);
    }

    public static function map($callback): MapHandler
    {
        return new MapHandler($callback);
    }

    public static function utf8encode(): Utf8EncodeHandler
    {
        return new Utf8EncodeHandler();
    }

    public static function utf8decode(): Utf8DecodeHandler
    {
        return new Utf8DecodeHandler();
    }

    /**
     * Repair text that was encoded as UTF-8 twice ("Ã¶" → "ö"). String content is repaired
     * as a whole; array content has every string value repaired. See
     * `Utils::repairDoubleEncodedUtf8()` for when a string is changed.
     */
    public static function repairDoubleEncodedUtf8(): RepairDoubleEncodedUtf8Handler
    {
        return new RepairDoubleEncodedUtf8Handler();
    }

    public static function debug($length = 30): DebugHandler
    {
        return new DebugHandler($length);
    }

    public static function merge(): MergeHandler
    {
        $pulps = func_get_args();
        foreach ($pulps as $p) {
            if (!($p instanceof self)) {
                throw new RuntimeException('Not a Pulp');
            }
        }

        return new MergeHandler($pulps);
    }

    public static function shadow($cb): ShadowHandler
    {
        return new ShadowHandler($cb);
    }

    public static function split(): SplitHandler
    {
        $pipelines = func_get_args();
        if (count($pipelines) === 1 && is_array($pipelines[0])) {
            $pipelines = $pipelines[0];
        }

        return new SplitHandler($pipelines);
    }

    /**
     * Runs a pipeline for each incoming file and pushes its results instead of
     * the file. The callback receives the file and returns the pipeline, which
     * runs without input files: use it for work that depends on a file, such
     * as fetching a URL it names. Start it with `Pulp::src($file)` to work on
     * the file itself. To change a file in plain PHP, `map()` is cheaper.
     *
     * ## Options
     * * `skipExceptions`: logs a failing pipeline and continues with the next file (default: `false`)
     * * `logSkipExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *
     * @param callable(pulp\File): Pulp $cb
     */
    public static function each(callable $cb, array $options = []): EachHandler
    {
        return new EachHandler($cb, $options);
    }

    public static function results($cb): ResultsHandler
    {
        return new ResultsHandler($cb);
    }

    /**
     * Passes every file through unchanged and, at the end of the stream, pushes one more
     * file `$fileName` that lists them, for example `feeds/index.json`.
     *
     * The manifest's `content` is an array: `$documentMapper($entries)` when given, else
     * `['files' => $entries]`. Encode it downstream, for example with
     * `PulpJSON::encodeJSON()`. The manifest is pushed even when no file passed.
     *
     * @param (callable(pulp\File): ?array)|null $entryMapper One entry per file, or `null` to
     *        leave the file out. Entries keep the order of the files.
     *        (default: `['fileName' => $file->fileName]`)
     * @param (callable(list<array>): array)|null $documentMapper Builds the manifest content
     *        from the entries. (default: `['files' => $entries]`)
     */
    public static function manifest(
        string $fileName,
        ?callable $entryMapper = null,
        ?callable $documentMapper = null
    ): ManifestHandler {
        return new ManifestHandler($fileName, $entryMapper, $documentMapper);
    }

    /**
     * Serves the first incoming file over HTTP and ignores later files.
     *
     * ## Options
     * * `contentType`: value for the `Content-Type` header (default: omitted)
     * * `cacheControl`: value for the `Cache-Control` header (default: omitted)
     * * `etag`: compute a SHA-256 `ETag` and answer `304 Not Modified` on matching
     *   `If-None-Match` (strong or weak `W/`) headers (default: `false`)
     * * `disposition`: `'inline'` (default), `'attachment'`, or `false`/`null` to omit
     *   the `Content-Disposition` header
     * * `headers`: extra `name => value` HTTP response headers
     * * `exit`: call `exit` after sending the response (default: `true`)
     *
     * @param array<string, mixed> $options
     */
    public static function serveHttp(array $options = []): ServeHttpHandler
    {
        return new ServeHttpHandler($options);
    }

    /**
     * Passes every file through unchanged and POSTs JSON purge notifications
     * (`{"urls": [...]}`) to `$endpointUrl`.
     *
     * Return an empty array from `$urlsForFile` to skip notification for a file,
     * or `null` to send an empty `{}` body (full purge).
     *
     * ## Options
     * * `batch`: collect URLs across all files and send one deduplicated POST at
     *   stream end (default: `false`)
     * * `failOpen`: log errors instead of failing the pipeline (default: `true`)
     * * `logErrors`: `'stderr'` (default), `'stdout'`, or `false`
     * * `timeout`: request timeout in seconds (default: `2.0`)
     * * `connectTimeout`: connect timeout in seconds (default: `0.5`)
     * * `headers`: extra HTTP request headers (for example `Authorization`)
     * * `client`: injectable Guzzle `ClientInterface` (useful in tests)
     *
     * @param callable(pulp\File): (list<string>|null) $urlsForFile
     * @param array<string, mixed> $options
     */
    public static function purgeWebhook(
        string $endpointUrl,
        callable $urlsForFile,
        array $options = []
    ): PurgeWebhookHandler {
        return new PurgeWebhookHandler($endpointUrl, $urlsForFile, $options);
    }

    /**
     * @param array $patterns
     * @param callable $defaultCb
     *
     * @return pulp\FileSwitchHandler
     */
    public static function fileSwitch(array $patterns, ?callable $defaultCb = null): FileSwitchHandler
    {
        return new FileSwitchHandler($patterns, $defaultCb);
    }

    /**
     * Sends the files that match `$condition` through `$branch` and passes the others
     * through unchanged. The branch output continues downstream in place of the matching
     * files.
     *
     * `$condition` is a bool or a callback that gets each file and returns a bool (any other
     * return value is an error). With `false` the branch is never built or run. Otherwise
     * the branch is built once when the stream starts and gets all matching files as one
     * stream, so handlers that collect files (`results`, `PulpGeoJSON::merge`, …) see every
     * matching file. A branch that runs without input, because no file matched, still ends
     * normally.
     *
     * Matching files are streamed into the branch as they arrive. Files that do not match
     * are pushed downstream immediately; the branch output follows when the stream ends.
     *
     * ## Options
     * * `keepInput`: also passes the matching files through unchanged, so the branch output is
     *   added to them instead of replacing them. The branch gets copies. (default: `false`)
     * * `skipExceptions`: when building or running the branch throws, logs the error and
     *   pushes none of the branch output. The matching files are dropped, unless `keepInput`
     *   is set; the other files still pass. Exceptions from `$condition` are not skipped.
     *   (default: `false`)
     * * `logSkipExceptions`: (default: `"stderr"`)
     *   * `false`: no logging
     *   * `"stdout"`: log to stdout
     *   * `"stderr"`: log to stderr
     *
     * @param bool|(callable(pulp\File): bool) $condition
     * @param Pulp|(callable(Pulp): Pulp) $branch A pipeline, or a callback that gets a new
     *        `Pulp` and returns the pipeline.
     */
    public static function when(bool|callable $condition, callable|Pulp $branch, array $options = []): WhenHandler
    {
        return new WhenHandler($condition, $branch, $options);
    }

    public function pipe(Handler $handler): static
    {
        if (!$this->firstHandler instanceof Handler) {
            $this->firstHandler = $handler;
        }

        if ($this->lastHandler instanceof Handler) {
            $this->lastHandler->setNextHandler($handler);
        }

        $handler->setPulp($this);

        $this->lastHandler = $handler;

        return $this;
    }

    /**
     * @return Handler|null
     */
    public function getFirstHandler(): ?Handler
    {
        return $this->firstHandler;
    }

    /**
     * @return Handler|null
     */
    public function getLastHandler(): ?Handler
    {
        return $this->lastHandler;
    }

    public function addResultFile(File $result): void
    {
        $this->result[] = $result;
    }

    /**
     * @return File[]
     */
    public function getResultFiles(): array
    {
        return $this->result;
    }

    /**
     * @param File|File[]|null $files
     *
     * @return File[]
     * @throws RuntimeException
     */
    public function run(array|File|null $files = null): array
    {
        if ($files === null) {
            $files = [];
        }

        if (!is_array($files)) {
            $files = [$files];
        }

        if (!$this->firstHandler instanceof Handler) {
            return $files;
        }

        foreach ($files as $file) {
            if (!($file instanceof File)) {
                throw new RuntimeException('Not a OpenMapsight\pulp\File object');
            }

            $this->firstHandler->handleFile($file);
        }

        $this->firstHandler->handleFile();

        return $this->result;
    }

    public function handleFile(?File $file = null): void
    {
        $this->firstHandler->handleFile($file);
    }

    public function setNextHandler(Handler $handler): void
    {
        $this->lastHandler->setNextHandler($handler);
    }

    public function setPulp(Pulp $pulp): void
    {
        $this->lastHandler->setPulp($pulp);
    }
}
