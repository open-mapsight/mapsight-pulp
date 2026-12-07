<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Http;

use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Trigger;

/**
 * Runs the job in the current request and waits for it. Only for short jobs and tests.
 */
final readonly class InlineRunStarter implements RunStarter
{
    public function __construct(private JobRunner $runner) {}

    public function start(string $job, array $options = []): void
    {
        $this->runner->run($job, Trigger::Manual, $options);
    }
}
