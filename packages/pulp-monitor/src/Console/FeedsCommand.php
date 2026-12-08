<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Console;

use OpenMapsight\pulpmonitor\Format;
use OpenMapsight\pulpmonitor\Http\StatusData;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `pulp:feeds`: the feeds' latest recorded status, without running checks.
 */
#[AsCommand(name: 'pulp:feeds', description: 'Show the latest recorded status of every feed')]
final class FeedsCommand extends Command
{
    public function __construct(
        private readonly StatusData $data,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print the operator status as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = $this->data->build(false);

        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

            return self::SUCCESS;
        }

        $output->writeln(sprintf('Overall: <info>%s</info>; last monitor run: %s', $status['status'], $status['monitor']['lastRun'] ?? 'never'));
        if ($status['monitor']['stalled']) {
            $output->writeln('<comment>The monitor has not run recently. Is the pulp:monitor job scheduled and enabled?</comment>');
        }

        $table = new Table($output);
        $table->setHeaders(['Feed', 'Status', 'Age', 'Features', 'Failing', 'Job', 'Message']);
        foreach ($status['feeds'] as $feed) {
            $table->addRow([
                $feed['name'] . ($feed['public'] ? '' : ' (hidden)'),
                $feed['status'] . ($feed['paused'] ? ' (job paused)' : '') . ($feed['alerting'] ? ' !' : ''),
                is_int($feed['age']) ? Format::duration($feed['age']) : '–',
                $feed['features'] ?? '–',
                $feed['failures'] > 0
                    ? ($feed['failingSince'] !== null ? sprintf('%d since %s', $feed['failures'], $feed['failingSince']) : (string) $feed['failures'])
                    : '',
                $feed['job'] ?? '',
                $feed['message'] ?? '',
            ]);
        }

        $table->render();

        return self::SUCCESS;
    }
}
