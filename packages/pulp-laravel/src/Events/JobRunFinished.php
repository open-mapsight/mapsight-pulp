<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel\Events;

use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRun;

/**
 * Dispatched after every recorded run, including failed and skipped ones. Check `$run->status`.
 */
final readonly class JobRunFinished
{
    public function __construct(
        public JobRun $run,
        public JobDefinition $definition,
    ) {}
}
