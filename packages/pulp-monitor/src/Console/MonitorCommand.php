<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Console;

use OpenMapsight\pulpmonitor\Format;
use OpenMapsight\pulpmonitor\Monitor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `pulp:monitor`: checks every feed once, records the samples and sends alerts. Schedule it as a
 * job. Fails only when an alert could not be sent, not because a feed is down.
 */
#[AsCommand(name: 'pulp:monitor', description: 'Check every feed once, record the samples and send alerts')]
final class MonitorCommand extends Command
{
    public function __construct(
        private readonly Monitor $monitor,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $run = $this->monitor->run();

        $table = new Table($output);
        $table->setHeaders(['Feed', 'Status', 'Age', 'Features', 'Message']);
        foreach ($run->samples as $name => $sample) {
            $age = $sample->age();
            $table->addRow([
                $name,
                $sample->status->value . ($sample->paused ? ' (job paused)' : ''),
                $age === null ? '–' : Format::duration($age),
                $sample->features ?? '–',
                $sample->message ?? '',
            ]);
        }

        $table->render();

        foreach ($run->sent as $alert) {
            $output->writeln(sprintf('Sent the %s alert for %s.', $alert->kind->value, $alert->feed->name));
        }

        foreach ($run->failedAlerts as $feed => $error) {
            $output->writeln(sprintf('<error>Could not send the alert for %s: %s</error>', $feed, $error));
        }

        return $run->failedAlerts === [] ? self::SUCCESS : self::FAILURE;
    }
}
