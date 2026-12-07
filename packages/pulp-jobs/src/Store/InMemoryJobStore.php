<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Store;

use DateTimeImmutable;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\RunStatus;

/**
 * Keeps history for the lifetime of the process, for tests and one-off runs.
 */
final class InMemoryJobStore implements JobStore
{
    /** @var array<string, list<JobRun>> Oldest first. */
    private array $runs = [];

    /** @var array<string, true> */
    private array $paused = [];

    public function recordStart(JobRun $run): void
    {
        foreach ($this->runs[$run->job] ?? [] as $index => $previous) {
            if ($previous->status === RunStatus::Running) {
                $this->runs[$run->job][$index] = $previous->finish(RunStatus::Failed, new DateTimeImmutable(), $previous->counts, 'Interrupted: the run ended without recording a result.');
            }
        }

        $this->runs[$run->job][] = $run;
    }

    public function recordFinish(JobRun $run): void
    {
        foreach ($this->runs[$run->job] ?? [] as $index => $previous) {
            if ($previous->id === $run->id) {
                $this->runs[$run->job][$index] = $run;

                return;
            }
        }

        $this->runs[$run->job][] = $run;
    }

    public function recentRuns(string $job, int $limit = 20): array
    {
        return array_slice(array_reverse($this->runs[$job] ?? []), 0, max(0, $limit));
    }

    public function lastRun(string $job): ?JobRun
    {
        return $this->recentRuns($job, 1)[0] ?? null;
    }

    public function isPaused(string $job): bool
    {
        return isset($this->paused[$job]);
    }

    public function setPaused(string $job, bool $paused): void
    {
        if ($paused) {
            $this->paused[$job] = true;
        } else {
            unset($this->paused[$job]);
        }
    }
}
