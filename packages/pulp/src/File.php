<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

use RuntimeException;

/**
 * @property string content
 * @property array stats (@see \stats())
 */
class File
{
    /** @var string $srcFileName */
    public $srcFileName;

    private array $___data = [];
    private ?string $___contentPath = null;

    /**
     * Shared by clones. The path is removed when the last File releases it.
     */
    private ?SharedTempPath $___tempPath = null;

    /**
     * File constructor.
     */
    public function __construct(public $fileName, ?string $srcFileName = null)
    {
        $this->srcFileName = empty($srcFileName) ? $this->fileName : $srcFileName;
    }

    /**
     * @param bool $unlinkOnDestruct Remove `$path` when the last File that shares
     *        it is released, including clones. Caller-supplied paths stay.
     */
    public static function fromPath(string $path, ?string $fileName = null, bool $unlinkOnDestruct = false): File
    {
        $file = new File(
            $fileName ?: $path,
            $path
        );

        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Unable to load file \"" . $path . "\"");
        }

        $file->___contentPath = $path;
        if ($unlinkOnDestruct) {
            $file->___tempPath = new SharedTempPath($path);
        }

        $stats = @stat($path);
        if ($stats !== false) {
            $file->stats = $stats;
        }

        return $file;
    }

    public function isPathBacked(): bool
    {
        return !array_key_exists('content', $this->___data) && $this->___contentPath !== null;
    }

    public function hasStringContent(): bool
    {
        return array_key_exists('content', $this->___data) && is_string($this->___data['content']);
    }

    public function getContentPath(): ?string
    {
        return $this->isPathBacked() ? $this->___contentPath : null;
    }

    /**
     * Replace this file's backing content with a path on disk without loading it into memory.
     *
     * @param bool $unlinkOnDestruct Remove `$path` when the last File that shares
     *        it is released, including clones. Passing `false` for the path this
     *        File already owns keeps that path on disk for every clone as well.
     */
    public function setContentPath(string $path, bool $unlinkOnDestruct = false): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Unable to load file "' . $path . '"');
        }

        $owner = $this->___tempPath;
        if ($owner instanceof SharedTempPath && $this->isSamePath($owner->getPath(), $path)) {
            // Releasing the current owner would unlink the path we are switching to.
            if (!$unlinkOnDestruct) {
                $owner->keep();
                $owner = null;
            }
        } else {
            $owner = $unlinkOnDestruct ? new SharedTempPath($path) : null;
        }

        unset($this->___data['content']);
        $this->___contentPath = $path;
        $this->___tempPath = $owner;

        $stats = @stat($path);
        if ($stats !== false) {
            $this->___data['stats'] = $stats;
        }
    }

    private function isSamePath(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $realA = realpath($a);

        return $realA !== false && $realA === realpath($b);
    }

    /**
     * @return resource
     */
    public function stream()
    {
        if (array_key_exists('content', $this->___data)) {
            if (!is_string($this->___data['content'])) {
                throw new RuntimeException('Unable to create stream from non-string file content');
            }

            $stream = fopen('php://temp', 'r+');
            if ($stream === false) {
                throw new RuntimeException('Unable to create temporary file stream');
            }

            fwrite($stream, $this->___data['content']);
            rewind($stream);

            return $stream;
        }

        if ($this->___contentPath === null) {
            throw new RuntimeException('File "' . $this->fileName . '" has no streamable content');
        }

        $stream = @fopen($this->___contentPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open file "' . $this->___contentPath . '"');
        }

        return $stream;
    }

    public function &__get(string $key): mixed
    {
        if ($key === 'content' && !array_key_exists('content', $this->___data) && $this->___contentPath !== null) {
            $content = @file_get_contents($this->___contentPath);
            if ($content === false) {
                throw new RuntimeException('Unable to load file "' . $this->___contentPath . '"');
            }

            $this->___data['content'] = $content;
        }

        if (!array_key_exists($key, $this->___data)) {
            $this->___data[$key] = null;
        }

        return $this->___data[$key];
    }

    public function __set(string $key, mixed $value)
    {
        if ($key === 'content') {
            $this->___contentPath = null;
            $this->___tempPath = null;
        }

        $this->___data[$key] = $value;
    }

    public function __isset(string $key)
    {
        if ($key === 'content' && $this->___contentPath !== null) {
            return true;
        }

        return isset($this->___data[$key]) && $this->___data[$key] !== null;
    }

    public function __unset(string $key)
    {
        unset($this->___data[$key]);
    }
}
