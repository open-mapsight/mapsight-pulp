<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\Store\JobStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'pulp:runs', description: 'Show recent runs of a Pulp job')]
final class ListRunsCommand extends Command
{
    public function __construct(
        private readonly JobRegistry $registry,
        private readonly JobStore $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('job', InputArgument::REQUIRED, 'Job name')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Number of runs', '20')
            ->addOption('output', null, InputOption::VALUE_NONE, 'Print the log of the latest run')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON, including each run\'s log');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $job = $this->registry->get((string) $input->getArgument('job'))->name;
        $runs = $this->store->recentRuns($job, max(1, (int) $input->getOption('limit')));

        if ($input->getOption('json')) {
            $output->writeln(json_encode(
                array_map(static fn(JobRun $run): array => $run->toArray(), $runs),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        if ($runs === []) {
            $output->writeln(sprintf('Job "%s" has not run yet.', $job));

            return self::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Started', 'Trigger', 'Status', 'Duration', 'Counts', 'Message']);
        foreach ($runs as $run) {
            $data = $run->toArray();
            $table->addRow([
                Format::time($data['startedAt']),
                $data['trigger'],
                Format::status($data['status']),
                Format::duration($data['durationMs']),
                Format::counts($data['counts']),
                (string) $data['message'],
            ]);
        }

        $table->render();

        if ($input->getOption('output') && $runs[0]->output !== '') {
            $output->writeln(['', sprintf('<comment>Log of run %s</comment>', $runs[0]->id)]);
            $output->writeln($runs[0]->output, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
