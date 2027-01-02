<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use OpenMapsight\pulpjobs\Console\CommandRunner;
use OpenMapsight\pulpjobs\Console\LoggerOutput;
use OpenMapsight\pulpjobs\Exception\JobFailed;
use OpenMapsight\pulpjobs\Target\CommandTarget;

/**
 * Runs a Symfony or Laravel console command and logs what it prints.
 */
final readonly class CommandJob implements Job
{
    public function __construct(
        private CommandTarget $target,
        private CommandRunner $runner,
    ) {}

    public function run(JobContext $context): void
    {
        $output = new LoggerOutput($context->logger);
        try {
            $exitCode = $this->runner->run($this->target->command, $this->target->resolveArguments(), $output);
        } finally {
            $output->flush();
        }

        if ($exitCode !== 0) {
            throw new JobFailed(sprintf('The command "%s" exited with code %d.', $this->target->command, $exitCode));
        }
    }
}
