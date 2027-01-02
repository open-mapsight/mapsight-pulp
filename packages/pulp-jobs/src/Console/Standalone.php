<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use DateTimeZone;
use Exception;
use InvalidArgumentException;
use OpenMapsight\pulpjobs\DefaultJobFactory;
use OpenMapsight\pulpjobs\Http\JobsApi;
use OpenMapsight\pulpjobs\Http\JobsDashboard;
use OpenMapsight\pulpjobs\Http\ProcessRunStarter;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Lock\FileJobLocks;
use OpenMapsight\pulpjobs\Store\FileJobStore;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The `pulp-jobs` console and dashboard for hosts without a framework, configured from the
 * environment:
 *
 * - `PULP_JOBS_MANIFEST`: path to the JSON manifest (required);
 * - `PULP_JOBS_SCRIPT_DIR`: base for relative script paths (default: the manifest's directory);
 * - `PULP_JOBS_STATE_DIR`: run history, pause state and locks (default: `.pulp-jobs` next to the
 *   manifest);
 * - `PULP_JOBS_PHP`: PHP binary for scripts and for runs started from the dashboard (default: the
 *   running one on the command line, else `php`);
 * - `PULP_JOBS_TIMEZONE`: time zone of the schedules, such as the host's when the timers run there
 *   (default: PHP's).
 */
final class Standalone
{
    /**
     * @param array<string, string> $environment
     */
    public static function application(array $environment, string $workingDirectory): Application
    {
        $application = new Application('pulp-jobs');

        if (($environment['PULP_JOBS_MANIFEST'] ?? '') === '') {
            $application->addCommands([new class extends Command {
                public function __construct()
                {
                    parent::__construct('pulp:jobs');
                }

                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    $output->writeln('<error>Set PULP_JOBS_MANIFEST to the path of the job manifest.</error>');

                    return self::FAILURE;
                }
            }]);

            return $application;
        }

        $config = self::config($environment, $workingDirectory);
        if ($config['timezone'] !== null) {
            date_default_timezone_set($config['timezone']);
        }

        $registry = JobRegistry::fromManifest($config['manifest'], $config['scripts']);
        $store = new FileJobStore($config['state']);
        $runner = new JobRunner(
            $registry,
            new DefaultJobFactory(null, new SymfonyCommandRunner($application), $config['php']),
            $store,
            new FileJobLocks($config['state'] . '/locks'),
        );

        $application->addCommands([
            new ListJobsCommand(new JobsOverview($registry, $store)),
            new RunJobCommand($runner),
            new ListRunsCommand($registry, $store),
            new PauseJobCommand($registry, $store),
            new ResumeJobCommand($registry, $store),
        ]);
        $application->setDefaultCommand('pulp:jobs');

        return $application;
    }

    /**
     * The dashboard for the same jobs, state and environment as the console. "Run now" starts
     * `pulp-jobs pulp:run <job>` in a detached process; its own errors go to `run-now.log` in the
     * state directory.
     *
     * @param array<string, string> $environment
     * @param array{title?: string, csrfToken?: string, homeUrl?: string, homeLabel?: string} $page
     */
    public static function dashboard(array $environment, string $workingDirectory, array $page = []): JobsDashboard
    {
        if (($environment['PULP_JOBS_MANIFEST'] ?? '') === '') {
            throw new InvalidArgumentException('Set PULP_JOBS_MANIFEST to the path of the job manifest.');
        }

        $config = self::config($environment, $workingDirectory);
        $store = new FileJobStore($config['state']);
        $starter = new ProcessRunStarter(
            [$config['php'], dirname(__DIR__, 2) . '/bin/pulp-jobs', 'pulp:run'],
            $workingDirectory,
            [
                'PULP_JOBS_MANIFEST' => $config['manifest'],
                'PULP_JOBS_SCRIPT_DIR' => $config['scripts'],
                'PULP_JOBS_STATE_DIR' => $config['state'],
                'PULP_JOBS_PHP' => $config['php'],
            ] + ($config['timezone'] !== null ? ['PULP_JOBS_TIMEZONE' => $config['timezone']] : []),
            $config['state'] . '/run-now.log',
        );

        return new JobsDashboard(
            new JobsApi(JobRegistry::fromManifest($config['manifest'], $config['scripts']), $store, $starter, $config['timezone']),
            $page,
        );
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{manifest: string, scripts: string, state: string, php: string, timezone: ?string}
     */
    private static function config(array $environment, string $workingDirectory): array
    {
        $manifest = self::absolute($environment['PULP_JOBS_MANIFEST'], $workingDirectory);

        return [
            'manifest' => $manifest,
            'scripts' => ($environment['PULP_JOBS_SCRIPT_DIR'] ?? '') !== ''
                ? self::absolute($environment['PULP_JOBS_SCRIPT_DIR'], $workingDirectory)
                : dirname($manifest),
            'state' => ($environment['PULP_JOBS_STATE_DIR'] ?? '') !== ''
                ? self::absolute($environment['PULP_JOBS_STATE_DIR'], $workingDirectory)
                : dirname($manifest) . '/.pulp-jobs',
            'php' => ($environment['PULP_JOBS_PHP'] ?? '') !== ''
                ? $environment['PULP_JOBS_PHP']
                : (PHP_SAPI === 'cli' ? PHP_BINARY : 'php'),
            'timezone' => self::timezone($environment['PULP_JOBS_TIMEZONE'] ?? ''),
        ];
    }

    private static function timezone(string $name): ?string
    {
        if ($name === '') {
            return null;
        }

        try {
            return (new DateTimeZone($name))->getName();
        } catch (Exception) {
            throw new InvalidArgumentException(sprintf('PULP_JOBS_TIMEZONE: "%s" is not a time zone.', $name));
        }
    }

    private static function absolute(string $path, string $workingDirectory): string
    {
        return str_starts_with($path, '/') ? $path : rtrim($workingDirectory, '/') . '/' . $path;
    }
}
