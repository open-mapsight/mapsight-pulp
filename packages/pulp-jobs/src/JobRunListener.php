<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

/**
 * Hears about every recorded run, for example to send notifications or dispatch framework events.
 */
interface JobRunListener
{
    public function started(JobRun $run, JobDefinition $definition): void;

    public function finished(JobRun $run, JobDefinition $definition): void;
}
