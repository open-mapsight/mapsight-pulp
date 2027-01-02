<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Lock;

use RuntimeException;

/**
 * Creates state directories and files that every user on the host can write, because the same job
 * may be run by a scheduler as www-data and by hand as root.
 *
 * @internal
 */
final class SharedFiles
{
    public static function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (!@mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Cannot create the directory "%s".', $directory));
        }

        @chmod($directory, 0o777);
    }

    public static function share(string $path): void
    {
        @chmod($path, 0o666);
    }
}
