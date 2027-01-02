<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'pulp:jobs', description: 'List Pulp jobs with their schedule, state and last run')]
final class ListJobsCommand extends Command
{
    public function __construct(private readonly JobsOverview $overview)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $jobs = $this->overview->jobs(new DateTimeImmutable());

        if ($input->getOption('json')) {
            $output->writeln(json_encode($jobs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        if ($jobs === []) {
            $output->writeln('No Pulp jobs are registered.');

            return self::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Job', 'Does', 'Schedule', 'Next run', 'State', 'Last run']);
        foreach ($jobs as $job) {
            $table->addRow([
                $job['name'],
                $job['description'] !== '' ? $job['description'] : $job['kind'] . ' ' . $job['target'],
                $job['schedule']['expression'] ?? '–',
                $job['nextRun'] === null ? '–' : Format::time($job['nextRun']),
                match (true) {
                    !$job['enabled'] => 'disabled',
                    $job['paused'] => '<comment>paused</comment>',
                    default => 'enabled',
                },
                $job['lastRun'] === null ? '–' : Format::runSummary($job['lastRun']),
            ]);
        }

        $table->render();

        return self::SUCCESS;
    }
}
