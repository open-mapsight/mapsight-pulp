<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel;

use Illuminate\Contracts\Console\Kernel;
use OpenMapsight\pulpjobs\Console\CommandRunner;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs Artisan commands in the same process for `command` jobs.
 */
final readonly class ArtisanCommandRunner implements CommandRunner
{
    public function __construct(private Kernel $artisan) {}

    public function run(string $command, array $arguments, OutputInterface $output): int
    {
        return $this->artisan->call($command, $arguments, $output);
    }
}
