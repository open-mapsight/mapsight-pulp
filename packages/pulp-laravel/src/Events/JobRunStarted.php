<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel\Events;

use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRun;

final readonly class JobRunStarted
{
    public function __construct(
        public JobRun $run,
        public JobDefinition $definition,
    ) {}
}
