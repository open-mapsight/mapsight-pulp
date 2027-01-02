<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\Store\JobStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'pulp:resume', description: 'Resume a paused Pulp job')]
final class ResumeJobCommand extends Command
{
    public function __construct(
        private readonly JobRegistry $registry,
        private readonly JobStore $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('job', InputArgument::REQUIRED, 'Job name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $job = $this->registry->get((string) $input->getArgument('job'))->name;
        $this->store->setPaused($job, false);
        $output->writeln(sprintf('%s resumed.', $job));

        return self::SUCCESS;
    }
}
