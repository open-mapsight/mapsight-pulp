<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Trigger;

/**
 * Runs a Pulp job on the queue, for "run now" in an admin UI: `dispatch(new RunJob('nightly-import'))`.
 *
 * Unique per job while queued. A failed run is recorded and not retried.
 */
final class RunJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param array<string, string> $options
     */
    public function __construct(
        public readonly string $name,
        public readonly array $options = [],
    ) {}

    public function uniqueId(): string
    {
        return $this->name;
    }

    public function handle(JobRunner $runner): void
    {
        $runner->run($this->name, Trigger::Manual, $this->options);
    }
}
