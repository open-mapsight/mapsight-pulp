<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Http;

/**
 * Starts a run for "run now" without waiting for it, for example in a new process or on a queue.
 * The run itself records its result.
 */
interface RunStarter
{
    /**
     * @param array<string, string> $options Passed to the job as `JobContext::$options`.
     */
    public function start(string $job, array $options = []): void;
}
