<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use LogicException;
use OpenMapsight\pulpjobs\Lock\JobLocks;

/**
 * Cache locks, for jobs that may be started on several hosts sharing one cache store. A lock held
 * by a process that died expires after the job's timeout, else after an hour.
 */
final readonly class CacheJobLocks implements JobLocks
{
    public function __construct(
        private Repository $cache,
        private int $defaultTtl = 3600,
    ) {}

    public function acquire(string $job, ?int $ttl = null): ?Closure
    {
        $store = method_exists($this->cache, 'getStore') ? $this->cache->getStore() : null;
        if (!$store instanceof LockProvider) {
            throw new LogicException('The cache store for pulp-jobs locks does not support locks; use a store such as redis, database or file, or set pulp-jobs.locks to "file".');
        }

        $lock = $store->lock('pulp-jobs:' . $job, $ttl ?? $this->defaultTtl);
        if (!$lock->get()) {
            return null;
        }

        return static function () use ($lock): void {
            $lock->release();
        };
    }
}
