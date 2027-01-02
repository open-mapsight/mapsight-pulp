# Pulp for Laravel

Runs [Pulp jobs](https://github.com/open-mapsight/mapsight-pulp/tree/main/packages/pulp-jobs) in Laravel: on the scheduler, on the queue and from Artisan, with the run history in the database.

## Features

- **Scheduler:** Every enabled job with a schedule is added to Laravel's scheduler. Each run starts in the background, so a slow import does not hold up the others.
- **Dashboard:** The [Pulp Jobs dashboard](https://github.com/open-mapsight/mapsight-pulp/tree/main/packages/pulp-jobs#dashboard) at `/pulp-jobs`, behind your login and gates: jobs, schedules, runs with their logs, run now, pause and resume.
- **Run now:** Dispatch `RunJob` to run a job on the queue, for example from an admin page.
- **Artisan:** `pulp:jobs`, `pulp:run`, `pulp:runs`, `pulp:pause` and `pulp:resume`.
- **Artisan commands as jobs:** Existing commands become jobs with a schedule, run history and overlap protection, without changes. Arguments may be computed per run.
- **Container:** Job classes get their dependencies from the container.
- **Database history:** Runs and pause state are kept in two tables; old runs are pruned.
- **Events:** `JobRunStarted` and `JobRunFinished` for alerts, metrics or live updates.

## Installation

```bash
composer require mapsight/pulp-laravel
php artisan migrate
```

The service provider is discovered automatically. To change the defaults, publish the configuration:

```bash
php artisan vendor:publish --tag=pulp-jobs-config
```

## Define Jobs

In `config/pulp-jobs.php`, by name, with the keys of a [job manifest](https://github.com/open-mapsight/mapsight-pulp/tree/main/packages/pulp-jobs#manifests):

```php
'jobs' => [
    'stops' => [
        'class' => App\Jobs\StopsJob::class,
        'calendar' => '03:10',
        'randomizedDelay' => '15m',
        'description' => 'Stops GeoJSON from the GTFS feed',
    ],
    'import-counters' => [
        'command' => 'app:import',
        'arguments' => ['type' => 'Counters', '--since' => 'yesterday'],
        'cron' => '*/5 * * * *',
        'timeout' => '10m',
        'enabled' => (bool) env('IMPORT_COUNTERS', false),
    ],
],
```

Or load JSON manifests with `'manifests' => [base_path('jobs.json')]`.

Jobs that need code, such as arguments computed per run, are added to the `JobRegistry` in a service provider:

```php
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\Schedule;

public function register(): void
{
    $this->app->resolving(JobRegistry::class, static function (JobRegistry $jobs): void {
        $jobs->add(JobDefinition::forCommand('import-sensors', 'app:import', static fn (): array => [
            'type' => 'Sensors',
            '--since' => now()->subDays(2)->startOfDay()->toDateTimeString(),
        ], Schedule::cron('0 * * * *'))->withTimeout('2h'));
    });
}
```

Arguments are passed to the command in-process, as an array, so dates and other values need no shell quoting.

A disabled job is not scheduled, but it is still listed and can be run by hand. This suits imports that are only switched on in some installations.

## Run Jobs

The scheduler runs `php artisan pulp:run <job> --scheduled` for each enabled job, as `php artisan schedule:list` shows. Keep running `schedule:run` from cron or `schedule:work` as usual.

To run a job now, dispatch it to the queue:

```php
use OpenMapsight\pulplaravel\RunJob;

dispatch(new RunJob('stops'));
dispatch(new RunJob('import-counters', ['since' => '2026-12-01']));
```

`RunJob` is unique per job while it is queued and is not retried: a failed run is recorded instead. Or call the runner directly:

```php
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Trigger;

$run = app(JobRunner::class)->run('stops', Trigger::Manual);
```

For lists and status pages, `OpenMapsight\pulpjobs\Console\JobsOverview` gives every job with its schedule, next run, state and last run as arrays, ready for JSON. `JobStore::recentRuns()` gives the history of one job.

### Artisan

```bash
php artisan pulp:jobs
php artisan pulp:run stops
php artisan pulp:runs stops --output
php artisan pulp:pause stops
php artisan pulp:resume stops
```

See [Console Commands](https://github.com/open-mapsight/mapsight-pulp/tree/main/packages/pulp-jobs#console-commands) for the options.

### Events

```php
use Illuminate\Support\Facades\Event;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulplaravel\Events\JobRunFinished;

Event::listen(static function (JobRunFinished $event): void {
    if ($event->run->status === RunStatus::Failed) {
        // $event->definition->name, $event->run->message, $event->run->output
    }
});
```

## Dashboard

The dashboard is at `/pulp-jobs` behind the `web` and `auth` middleware. Two gates decide who gets in:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewPulpJobs', fn (User $user): bool => $user->can('jobs.view'));
Gate::define('operatePulpJobs', fn (User $user): bool => $user->can('jobs.operate'));
```

`viewPulpJobs` shows jobs, runs and logs; `operatePulpJobs` also lets the user run, pause and resume jobs. Until `viewPulpJobs` is defined, only the `local` environment gets in. "Run now" dispatches `RunJob`, so a queue worker must be running; set `dashboard.run_now` to `process` where there is none.

The page links back to the application (`APP_NAME`, `/`) and sends Laravel's CSRF token with every change. Link to a job or run with `route('pulp-jobs.dashboard') . '#job=stops'` or `'#job=stops&run=' . $run->id`.

## Configuration

| Key | Default | |
| --- | ------- | - |
| `manifests` | `[]` | JSON manifests to load: paths, or `['path' => …, 'scripts' => …]`. |
| `jobs` | `[]` | Jobs by name. Relative script paths are relative to the base path. |
| `schedule` | `true` (`PULP_JOBS_SCHEDULE`) | Add jobs to Laravel's scheduler. Turn it off where systemd timers or cron call `pulp:run <job> --scheduled`. |
| `timezone` | The scheduler's (`PULP_JOBS_TIMEZONE`) | Time zone of the schedules. |
| `store` | `database` (`PULP_JOBS_STORE`) | `database` or `file`. |
| `database.connection` | Default connection (`PULP_JOBS_DB_CONNECTION`) | Connection for the `pulp_job_runs` and `pulp_job_states` tables. |
| `database.keep` | `200` | Runs kept per job. |
| `path` | `storage/app/pulp-jobs` | Directory for the `file` store and `file` locks. |
| `locks` | `file` (`PULP_JOBS_LOCKS`) | `file`: `flock()`, one host, released when a process dies. `cache`: a cache lock across hosts, held at most for the job's timeout, else one hour. |
| `cache_store` | Default store (`PULP_JOBS_CACHE_STORE`) | Store for `cache` locks; it must support locks. |
| `php_binary` | The running PHP, `php` under a web server (`PULP_JOBS_PHP`) | PHP binary for `script` jobs and `process` runs. |
| `log_channel` | Default channel (`PULP_JOBS_LOG_CHANNEL`) | Log channel for job output. |
| `dashboard.enabled` | `true` (`PULP_JOBS_DASHBOARD`) | Register the dashboard routes. |
| `dashboard.path` | `pulp-jobs` (`PULP_JOBS_DASHBOARD_PATH`) | URL path of the dashboard. |
| `dashboard.middleware` | `['web', 'auth']` | Middleware of the dashboard routes. |
| `dashboard.title` | `Pulp Jobs` (`PULP_JOBS_DASHBOARD_TITLE`) | Page title. |
| `dashboard.home` | `APP_NAME`, `/` | Label and URL of the link back to the application; `null` for none. |
| `dashboard.view_ability`, `dashboard.operate_ability` | `viewPulpJobs`, `operatePulpJobs` | Gates for looking and for running, pausing and resuming. |
| `dashboard.run_now` | `queue` (`PULP_JOBS_RUN_NOW`) | `queue`: dispatch `RunJob`. `process`: a detached `php artisan pulp:run`. `inline`: within the request, for short jobs. |

Use `cache` locks when the scheduler and queue workers run on more than one host. On one host, `file` locks are safer: a run that dies never blocks the next one. Lock files are writable for every user, so the scheduler, queue workers and manual runs can run as different users.

Laravel's `withoutOverlapping()` is not used: the job lock already prevents overlaps, also between scheduled runs, queued runs and runs from Artisan.

## Development

Run `vendor/bin/phpunit --testsuite pulp-laravel` from the monorepo root. Tests use Orchestra Testbench with an in-memory SQLite database.
