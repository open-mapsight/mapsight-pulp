<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Trigger;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'pulp:run', description: 'Run a Pulp job now and record the run')]
final class RunJobCommand extends Command
{
    public function __construct(private readonly JobRunner $runner)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('job', InputArgument::REQUIRED, 'Job name')
            ->addOption('scheduled', null, InputOption::VALUE_NONE, 'Run as the scheduler does: skip when disabled or paused, wait the randomized delay')
            ->addOption('manual', null, InputOption::VALUE_NONE, 'Record the run as started by a person, such as from a dashboard')
            ->addOption('no-delay', null, InputOption::VALUE_NONE, 'With --scheduled: do not wait the randomized delay, because the scheduler already did (systemd RandomizedDelaySec=)')
            ->addOption('option', 'o', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Option for the job, as key=value');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $options = [];
        foreach ((array) $input->getOption('option') as $pair) {
            [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, null);
            if ($key === null || $key === '' || $value === null) {
                throw new InvalidOptionException(sprintf('"%s" is not key=value.', $pair));
            }

            $options[$key] = $value;
        }

        $console = new ConsoleLogger($output, [
            LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::DEBUG => OutputInterface::VERBOSITY_VERBOSE,
        ]);

        $run = $this->runner->run(
            (string) $input->getArgument('job'),
            match (true) {
                (bool) $input->getOption('scheduled') => Trigger::Schedule,
                (bool) $input->getOption('manual') => Trigger::Manual,
                default => Trigger::Cli,
            },
            $options,
            $console,
            !$input->getOption('no-delay'),
        );

        $details = array_filter([
            $run->status === RunStatus::Skipped ? null : Format::duration($run->durationMs()),
            Format::counts($run->counts),
            $run->status === RunStatus::Failed ? null : $run->message,
        ]);
        $output->writeln(sprintf(
            '%s %s%s',
            $run->job,
            Format::status($run->status->value),
            $details === [] ? '' : ' · ' . implode(' · ', $details),
        ));

        return $run->status === RunStatus::Failed ? self::FAILURE : self::SUCCESS;
    }
}
