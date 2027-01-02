<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs a console command by name, for `command` jobs.
 */
interface CommandRunner
{
    /**
     * @param array<string, mixed> $arguments
     *
     * @return int The exit code.
     */
    public function run(string $command, array $arguments, OutputInterface $output): int;
}
