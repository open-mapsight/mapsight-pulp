<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use OpenMapsight\pulpjobs\Console\CommandRunner;
use OpenMapsight\pulpjobs\Console\JobsOverview;
use OpenMapsight\pulpjobs\Console\ListJobsCommand;
use OpenMapsight\pulpjobs\Console\ListRunsCommand;
use OpenMapsight\pulpjobs\Console\PauseJobCommand;
use OpenMapsight\pulpjobs\Console\ResumeJobCommand;
use OpenMapsight\pulpjobs\Console\RunJobCommand;
use OpenMapsight\pulpjobs\DefaultJobFactory;
use OpenMapsight\pulpjobs\Http\InlineRunStarter;
use OpenMapsight\pulpjobs\Http\JobsApi;
use OpenMapsight\pulpjobs\Http\ProcessRunStarter;
use OpenMapsight\pulpjobs\Http\RunStarter;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobFactory;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Lock\FileJobLocks;
use OpenMapsight\pulpjobs\Lock\JobLocks;
use OpenMapsight\pulpjobs\Store\FileJobStore;
use OpenMapsight\pulpjobs\Store\JobStore;
use OpenMapsight\pulplaravel\Http\DashboardController;
use Psr\Log\LoggerInterface;

/**
 * Registers the job registry, runner and store, the `pulp:*` Artisan commands and the scheduled
 * jobs.
 *
 * Add jobs in config (`pulp-jobs.jobs`, `pulp-jobs.manifests`) or from a service provider:
 *
 *     $this->app->resolving(JobRegistry::class, function (JobRegistry $jobs): void {
 *         $jobs->add(JobDefinition::forCommand('import-sensors', 'app:import',
 *             fn () => ['type' => 'Sensors', '--since' => now()->subDays(2)->toDateTimeString()],
 *             Schedule::cron('0 * * * *')));
 *     });
 *
 * The dashboard (`pulp-jobs.dashboard`) lists the jobs with their runs and output, and runs, pauses
 * and resumes them.
 */
final class PulpJobsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/pulp-jobs.php', 'pulp-jobs');

        $this->app->singleton(JobRegistry::class, function (Container $app): JobRegistry {
            $config = $this->config();
            $registry = new JobRegistry();

            foreach ((array) $config['manifests'] as $manifest) {
                is_array($manifest)
                    ? $registry->addManifest((string) $manifest['path'], isset($manifest['scripts']) ? (string) $manifest['scripts'] : null)
                    : $registry->addManifest((string) $manifest);
            }

            foreach ((array) $config['jobs'] as $name => $spec) {
                $registry->add(JobDefinition::fromArray(['name' => (string) $name] + (array) $spec, $app->basePath()));
            }

            return $registry;
        });

        $this->app->singleton(JobStore::class, function (Container $app): JobStore {
            $config = $this->config();

            return match ($config['store']) {
                'database' => new DatabaseJobStore(
                    $app->make('db')->connection($config['database']['connection'] ?? null),
                    (int) ($config['database']['keep'] ?? 200),
                ),
                'file' => new FileJobStore((string) $config['path']),
                default => throw new InvalidArgumentException(sprintf('pulp-jobs.store must be "database" or "file", not "%s".', $config['store'])),
            };
        });

        $this->app->singleton(JobLocks::class, function (Container $app): JobLocks {
            $config = $this->config();

            return match ($config['locks']) {
                'file' => new FileJobLocks($config['path'] . '/locks'),
                'cache' => new CacheJobLocks($app->make('cache')->store($config['cache_store'] ?? null)),
                default => throw new InvalidArgumentException(sprintf('pulp-jobs.locks must be "file" or "cache", not "%s".', $config['locks'])),
            };
        });

        $this->app->singleton(CommandRunner::class, static fn(Container $app): CommandRunner => new ArtisanCommandRunner($app->make(Kernel::class)));

        $this->app->singleton(JobFactory::class, fn(Container $app): JobFactory => new DefaultJobFactory(
            static fn(string $class): object => $app->make($class),
            $app->make(CommandRunner::class),
            (string) $this->config()['php_binary'],
        ));

        $this->app->singleton(JobRunner::class, function (Container $app): JobRunner {
            $channel = $this->config()['log_channel'] ?? null;

            return new JobRunner(
                $app->make(JobRegistry::class),
                $app->make(JobFactory::class),
                $app->make(JobStore::class),
                $app->make(JobLocks::class),
                $channel ? $app->make('log')->channel($channel) : $app->make(LoggerInterface::class),
                [new DispatchJobRunEvents($app->make('events'))],
            );
        });

        $this->app->singleton(RunStarter::class, function (Container $app): RunStarter {
            $config = $this->config();
            $mode = $config['dashboard']['run_now'] ?? 'queue';

            return match ($mode) {
                'queue' => new QueueRunStarter($app->make(Dispatcher::class)),
                'process' => new ProcessRunStarter(
                    [(string) $config['php_binary'], $app->basePath('artisan'), 'pulp:run'],
                    $app->basePath(),
                    null,
                    $config['path'] . '/run-now.log',
                ),
                'inline' => new InlineRunStarter($app->make(JobRunner::class)),
                default => throw new InvalidArgumentException(sprintf('pulp-jobs.dashboard.run_now must be "queue", "process" or "inline", not "%s".', $mode)),
            };
        });

        $this->app->singleton(JobsApi::class, function (Container $app): JobsApi {
            $config = $this->config();
            $timezone = $config['timezone'] ?? null;
            $appConfig = $app->make('config');

            return new JobsApi(
                $app->make(JobRegistry::class),
                $app->make(JobStore::class),
                $app->make(RunStarter::class),
                (string) ($timezone ?: $appConfig->get('app.schedule_timezone') ?: $appConfig->get('app.timezone') ?: date_default_timezone_get()),
            );
        });

        $this->app->singleton(JobsOverview::class, static fn(Container $app): JobsOverview => new JobsOverview(
            $app->make(JobRegistry::class),
            $app->make(JobStore::class),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/pulp-jobs.php' => $this->app->configPath('pulp-jobs.php')], 'pulp-jobs-config');
            $this->commands([
                ListJobsCommand::class,
                RunJobCommand::class,
                ListRunsCommand::class,
                PauseJobCommand::class,
                ResumeJobCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->schedule($schedule);
        });

        $this->routes();
    }

    private function routes(): void
    {
        $dashboard = (array) ($this->config()['dashboard'] ?? []);
        if (!($dashboard['enabled'] ?? false) || $this->app->routesAreCached()) {
            return;
        }

        $this->app->make('router')
            ->middleware((array) ($dashboard['middleware'] ?? ['web']))
            ->prefix(trim((string) ($dashboard['path'] ?? 'pulp-jobs'), '/'))
            ->group(static function ($router): void {
                $router->any('{path?}', DashboardController::class)
                    ->where('path', '.*')
                    ->name('pulp-jobs.dashboard');
            });
    }

    private function schedule(Schedule $schedule): void
    {
        $config = $this->config();
        if (!$config['schedule']) {
            return;
        }

        foreach ($this->app->make(JobRegistry::class) as $definition) {
            if (!$definition->enabled || $definition->schedule === null) {
                continue;
            }

            // No withoutOverlapping(): the job lock already prevents overlaps, and a run that
            // dies would leave Laravel's mutex in place until it expires.
            $event = $schedule->command('pulp:run', [$definition->name, '--scheduled'])
                ->cron($definition->schedule->cron)
                ->description($definition->description !== '' ? $definition->description : 'Pulp job ' . $definition->name)
                ->runInBackground();

            if (!empty($config['timezone'])) {
                $event->timezone((string) $config['timezone']);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return (array) $this->app->make('config')->get('pulp-jobs', []);
    }
}
