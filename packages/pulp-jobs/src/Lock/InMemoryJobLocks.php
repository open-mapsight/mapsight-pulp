<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Lock;

use Closure;

/**
 * Locks within one process, for tests and single-process workers.
 */
final class InMemoryJobLocks implements JobLocks
{
    /** @var array<string, true> */
    private array $held = [];

    public function acquire(string $job, ?int $ttl = null): ?Closure
    {
        if (isset($this->held[$job])) {
            return null;
        }

        $this->held[$job] = true;

        return function () use ($job): void {
            unset($this->held[$job]);
        };
    }
}
