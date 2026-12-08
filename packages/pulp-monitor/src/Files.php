<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use RuntimeException;

/**
 * State files that every user on the host can write, because the monitor may run from a scheduler
 * as one user and by hand as another, as pulp-jobs does.
 *
 * @internal
 */
final class Files
{
    public static function ensureDirectory(string $directory, int $mode = 0o777): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (!@mkdir($directory, $mode, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Cannot create the directory "%s".', $directory));
        }

        if ($mode === 0o777) {
            @chmod($directory, 0o777);
        }
    }

    /**
     * Writes through a temporary file and a rename, so readers never see a partial file.
     */
    public static function writeAtomically(string $path, string $content, int $mode = 0o666, int $directoryMode = 0o777): void
    {
        self::ensureDirectory(dirname($path), $directoryMode);
        $temporary = dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, $content) === false || !@chmod($temporary, $mode) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException(sprintf('Cannot write "%s".', $path));
        }
    }

    /**
     * @return list<string>
     */
    public static function lines(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        return array_values(array_filter(explode("\n", (string) @file_get_contents($path)), static fn(string $line): bool => $line !== ''));
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function withLock(string $lockPath, callable $callback): mixed
    {
        self::ensureDirectory(dirname($lockPath));
        $created = !is_file($lockPath);
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Cannot open the lock file "%s". Is it owned by another user?', $lockPath));
        }

        if ($created) {
            @chmod($lockPath, 0o666);
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException(sprintf('Cannot lock "%s".', $lockPath));
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
