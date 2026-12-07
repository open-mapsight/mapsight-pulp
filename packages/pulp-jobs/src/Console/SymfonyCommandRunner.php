<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs commands of a Symfony console application in the same process. Exceptions from the
 * command are not caught, so the run records them.
 */
final readonly class SymfonyCommandRunner implements CommandRunner
{
    public function __construct(private Application $application) {}

    public function run(string $command, array $arguments, OutputInterface $output): int
    {
        $input = new ArrayInput(['command' => $command] + $arguments);
        $input->setInteractive(false);

        return $this->application->doRun($input, $output);
    }
}
