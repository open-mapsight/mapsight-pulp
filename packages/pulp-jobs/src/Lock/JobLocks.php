<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Lock;

use Closure;

/**
 * Keeps two runs of the same job from overlapping.
 */
interface JobLocks
{
    /**
     * @param ?int $ttl Seconds after which a lock held by a dead process may expire, where the
     *        backend supports it.
     *
     * @return ?Closure(): void A function that releases the lock, or `null` when the job is
     *         already running.
     */
    public function acquire(string $job, ?int $ttl = null): ?Closure;
}
