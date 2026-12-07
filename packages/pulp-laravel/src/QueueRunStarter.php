<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel;

use Illuminate\Contracts\Bus\Dispatcher;
use OpenMapsight\pulpjobs\Http\RunStarter;

/**
 * "Run now" on the queue: dispatches `RunJob`, which a queue worker runs.
 */
final readonly class QueueRunStarter implements RunStarter
{
    public function __construct(private Dispatcher $bus) {}

    public function start(string $job, array $options = []): void
    {
        $this->bus->dispatch(new RunJob($job, $options));
    }
}
