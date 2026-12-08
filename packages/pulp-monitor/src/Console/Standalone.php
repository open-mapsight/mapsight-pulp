<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Console;

use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;
use OpenMapsight\pulpjobs\Duration;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\Store\FileJobStore;
use OpenMapsight\pulpmonitor\FeedRegistry;
use OpenMapsight\pulpmonitor\Http\StatusData;
use OpenMapsight\pulpmonitor\Http\StatusPage;
use OpenMapsight\pulpmonitor\Monitor;
use OpenMapsight\pulpmonitor\Store\FileMonitorStore;
use OpenMapsight\pulpmonitor\Transport\OutboxTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The `pulp-monitor` console and status page for hosts without a framework, configured from the
 * environment next to pulp-jobs:
 *
 * - `PULP_JOBS_MANIFEST`: the JSON manifest with `jobs` and `feeds` (required);
 * - `PULP_MONITOR_BASE_DIR`: base for relative feed files (default: the manifest's directory);
 * - `PULP_MONITOR_STATE_DIR`: history and alert state (default: `.pulp-monitor` next to the
 *   manifest);
 * - `PULP_JOBS_STATE_DIR`: the pulp-jobs state, to see paused jobs (default: `.pulp-jobs` next to
 *   the manifest);
 * - `PULP_MONITOR_OUTBOX`: directory for alert mails (`.eml`); without it no alerts are sent;
 * - `PULP_MONITOR_MAIL_FROM` and `PULP_MONITOR_MAIL_TO`: sender and comma-separated default
 *   recipients of alert mails;
 * - `PULP_MONITOR_STALE_AFTER`: time without a monitor run before the status counts as stalled
 *   (default: `15m`);
 * - `PULP_JOBS_TIMEZONE`: time zone for times in alerts and pages (default: PHP's).
 */
final class Standalone
{
    /**
     * @param array<string, string> $environment
     */
    public static function application(array $environment, string $workingDirectory): Application
    {
        $application = new Application('pulp-monitor');
        if (($environment['PULP_JOBS_MANIFEST'] ?? '') === '') {
            $application->addCommands([
                self::missingManifestCommand('pulp:feeds'),
                self::missingManifestCommand('pulp:monitor'),
            ]);
            $application->setDefaultCommand('pulp:feeds');

            return $application;
        }

        $application->setCommandLoader(new FactoryCommandLoader([
            'pulp:monitor' => static fn(): MonitorCommand => new MonitorCommand(self::monitor($environment, $workingDirectory)),
            'pulp:feeds' => static fn(): FeedsCommand => new FeedsCommand(self::statusData($environment, $workingDirectory)),
        ]));
        $application->setDefaultCommand('pulp:feeds');

        return $application;
    }

    /**
     * @param array<string, string> $environment
     */
    public static function monitor(array $environment, string $workingDirectory, ?LoggerInterface $logger = null): Monitor
    {
        $config = self::config($environment, $workingDirectory);

        $transport = null;
        if ($config['outbox'] !== null) {
            if ($config['from'] === '') {
                throw new InvalidArgumentException('Set PULP_MONITOR_MAIL_FROM when PULP_MONITOR_OUTBOX is set.');
            }

            $transport = new OutboxTransport($config['outbox'], $config['from'], $config['to'], timezone: $config['timezone']);
        }

        return new Monitor(
            self::feeds($config),
            new FileMonitorStore($config['state']),
            $transport,
            new FileJobStore($config['jobsState']),
            $logger,
            timezone: $config['timezone'],
        );
    }

    /**
     * @param array<string, string> $environment
     */
    public static function statusData(array $environment, string $workingDirectory): StatusData
    {
        $config = self::config($environment, $workingDirectory);

        return new StatusData(self::feeds($config), new FileMonitorStore($config['state']), $config['staleAfter'], timezone: $config['timezone']);
    }

    /**
     * The public status page for the same feeds and state.
     *
     * @param array<string, string> $environment
     * @param array{title?: string, lang?: 'en'|'de', intro?: string} $page
     */
    public static function statusPage(array $environment, string $workingDirectory, array $page = []): StatusPage
    {
        return new StatusPage(self::statusData($environment, $workingDirectory), $page);
    }

    /**
     * @param array{manifest: string, base: string} $config
     */
    private static function feeds(array $config): FeedRegistry
    {
        return FeedRegistry::fromManifest($config['manifest'], $config['base'], self::jobs($config['manifest']));
    }

    /**
     * The manifest's jobs, so feeds can only name defined jobs. A manifest without jobs is allowed.
     */
    private static function jobs(string $manifest): ?JobRegistry
    {
        try {
            $data = json_decode((string) @file_get_contents($manifest), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) && isset($data['jobs']) ? JobRegistry::fromManifest($manifest) : null;
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{manifest: string, base: string, state: string, jobsState: string, outbox: ?string, from: string, to: list<string>, staleAfter: int, timezone: ?DateTimeZone}
     */
    private static function config(array $environment, string $workingDirectory): array
    {
        if (($environment['PULP_JOBS_MANIFEST'] ?? '') === '') {
            throw new InvalidArgumentException('Set PULP_JOBS_MANIFEST to the path of the manifest.');
        }

        $timezone = null;
        $timezoneName = $environment['PULP_JOBS_TIMEZONE'] ?? '';
        if ($timezoneName !== '') {
            try {
                $timezone = new DateTimeZone($timezoneName);
            } catch (Exception) {
                throw new InvalidArgumentException(sprintf('PULP_JOBS_TIMEZONE: "%s" is not a time zone.', $timezoneName));
            }
        }

        $staleAfter = Duration::seconds(($environment['PULP_MONITOR_STALE_AFTER'] ?? '') !== '' ? $environment['PULP_MONITOR_STALE_AFTER'] : '15m');
        if ($staleAfter < 1) {
            throw new InvalidArgumentException('PULP_MONITOR_STALE_AFTER must be at least 1 second.');
        }

        $manifest = self::absolute($environment['PULP_JOBS_MANIFEST'], $workingDirectory);
        $directory = dirname($manifest);
        $path = static fn(string $name, string $default): string => ($environment[$name] ?? '') !== ''
            ? self::absolute($environment[$name], $workingDirectory)
            : $default;

        return [
            'manifest' => $manifest,
            'base' => $path('PULP_MONITOR_BASE_DIR', $directory),
            'state' => $path('PULP_MONITOR_STATE_DIR', $directory . '/.pulp-monitor'),
            'jobsState' => $path('PULP_JOBS_STATE_DIR', $directory . '/.pulp-jobs'),
            'outbox' => ($environment['PULP_MONITOR_OUTBOX'] ?? '') !== '' ? self::absolute($environment['PULP_MONITOR_OUTBOX'], $workingDirectory) : null,
            'from' => trim($environment['PULP_MONITOR_MAIL_FROM'] ?? ''),
            'to' => array_values(array_filter(array_map(trim(...), explode(',', $environment['PULP_MONITOR_MAIL_TO'] ?? '')), static fn(string $address): bool => $address !== '')),
            'staleAfter' => $staleAfter,
            'timezone' => $timezone,
        ];
    }

    private static function missingManifestCommand(string $name): Command
    {
        return new class ($name) extends Command {
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $output->writeln('<error>Set PULP_JOBS_MANIFEST to the path of the manifest.</error>');

                return self::FAILURE;
            }
        };
    }

    private static function absolute(string $path, string $workingDirectory): string
    {
        return str_starts_with($path, '/') ? $path : rtrim($workingDirectory, '/') . '/' . $path;
    }
}
