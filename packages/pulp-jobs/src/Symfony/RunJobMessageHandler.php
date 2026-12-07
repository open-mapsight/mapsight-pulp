<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Symfony;

use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Trigger;

/**
 * Runs the job of a `RunJobMessage`. A failed run is recorded and does not throw, so Messenger does
 * not retry it: the next scheduled run is the retry.
 *
 * Register it as a message handler, for example by tagging the service `messenger.message_handler`.
 */
final readonly class RunJobMessageHandler
{
    public function __construct(private JobRunner $runner) {}

    public function __invoke(RunJobMessage $message): JobRun
    {
        return $this->runner->run(
            $message->job,
            $message->scheduled ? Trigger::Schedule : Trigger::Manual,
            $message->options,
        );
    }
}
