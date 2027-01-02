<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Store;

use OpenMapsight\pulpjobs\JobRun;

/**
 * Keeps the run history and which jobs are paused.
 */
interface JobStore
{
    /**
     * Records that a run started. The caller holds the job's lock, so a run of the same job that is
     * still marked as running was interrupted: implementations close it as failed.
     */
    public function recordStart(JobRun $run): void;

    public function recordFinish(JobRun $run): void;

    /**
     * Newest first, including a run that is still going.
     *
     * @return list<JobRun>
     */
    public function recentRuns(string $job, int $limit = 20): array;

    public function lastRun(string $job): ?JobRun;

    public function isPaused(string $job): bool;

    public function setPaused(string $job, bool $paused): void;
}
