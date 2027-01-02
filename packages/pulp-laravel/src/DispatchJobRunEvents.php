<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel;

use Illuminate\Contracts\Events\Dispatcher;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\JobRunListener;
use OpenMapsight\pulplaravel\Events\JobRunFinished;
use OpenMapsight\pulplaravel\Events\JobRunStarted;

final readonly class DispatchJobRunEvents implements JobRunListener
{
    public function __construct(private Dispatcher $events) {}

    public function started(JobRun $run, JobDefinition $definition): void
    {
        $this->events->dispatch(new JobRunStarted($run, $definition));
    }

    public function finished(JobRun $run, JobDefinition $definition): void
    {
        $this->events->dispatch(new JobRunFinished($run, $definition));
    }
}
