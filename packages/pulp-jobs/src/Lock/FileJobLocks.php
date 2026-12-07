<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Lock;

use Closure;
use RuntimeException;

/**
 * `flock()` on one file per job. The operating system releases the lock when the process ends, so
 * a crashed run never blocks the next one. Works across processes and containers on one host.
 * Files are created writable for every user, so a run started as root does not lock out a
 * scheduler running as www-data.
 */
final readonly class FileJobLocks implements JobLocks
{
    public function __construct(private string $directory) {}

    public function acquire(string $job, ?int $ttl = null): ?Closure
    {
        SharedFiles::ensureDirectory($this->directory);

        $path = $this->directory . '/' . $job . '.lock';
        $created = !is_file($path);
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Cannot open the lock file "%s". Is it owned by another user?', $path));
        }

        if ($created) {
            SharedFiles::share($path);
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return static function () use ($handle): void {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        };
    }
}
