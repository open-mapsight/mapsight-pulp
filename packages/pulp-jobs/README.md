# Pulp Jobs

Scheduled and on-demand jobs for Pulp pipelines, scripts and console commands, with run history, pause and overlap protection.

## Features

- **One definition, any scheduler:** Give a schedule as a cron or a systemd `OnCalendar=` expression. Each job can run from Laravel's scheduler, Symfony Scheduler, systemd timers or cron.
- **Jobs of any kind:** A Pulp pipeline, a class, a PHP script in its own process, a console command or a closure.
- **Run history:** Every run records its trigger, status, duration, counts and the last lines of its log. Pulp's own log messages go into the run's log.
- **No overlaps:** A job never runs twice at once. File locks are released when a process dies, so a crashed run never blocks the next one.
- **Pause and resume:** Pause a job without changing its definition. Scheduled runs skip it; runs started by hand still work.
- **Console commands:** `pulp:jobs`, `pulp:run`, `pulp:runs`, `pulp:pause` and `pulp:resume` for Symfony Console, Laravel's Artisan or the bundled `pulp-jobs` binary.
- **Dashboard:** A web page to see every job, its schedule and runs with their logs, and to run, pause and resume jobs. It ships with the package, needs no build step on the host and serves its own JSON API. Embed it in any PHP application or framework.

For Laravel, install [mapsight/pulp-laravel](https://github.com/open-mapsight/mapsight-pulp/tree/main/packages/pulp-laravel), which wires all of this into the container, the scheduler, the queue and the database.

## Installation

```bash
composer require mapsight/pulp-jobs
```

Requires PHP 8.3 and `mapsight/pulp` 1.5 or later.

## Define Jobs

A job is a `JobDefinition`: a name, what to run, and optionally a schedule.

```php
use OpenMapsight\pulpjobs\JobContext;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\Schedule;

$jobs = new JobRegistry([
    JobDefinition::forClass('stops', StopsJob::class, Schedule::calendar('03:10'))
        ->withDescription('Stops GeoJSON from the GTFS feed')
        ->withRandomizedDelay('15m'),
    JobDefinition::forScript('feeds', __DIR__ . '/pipelines/feeds.php', Schedule::cron('*/5 * * * *'))
        ->withTimeout('10m'),
    JobDefinition::forCommand('import-counters', 'app:import', ['type' => 'Counters'], Schedule::calendar('hourly')),
    JobDefinition::forCallable('cleanup', static function (JobContext $context): void {
        // …
    }),
]);
```

| Factory | Runs |
| ------- | ---- |
| `forClass($name, $class)` | A class that implements `Job`, created by the job factory (in Laravel, by the container). |
| `forScript($name, $path, $schedule, $arguments)` | A PHP script in its own process, with the script's directory as working directory. Standard output is logged as info, standard error as warnings. A non-zero exit code fails the run. |
| `forCommand($name, $command, $arguments)` | A console command, in the same process. `$arguments` may be a closure that returns them, to compute dates per run. They are passed as an array, so they need no shell quoting. |
| `forCallable($name, $closure)` | A closure that takes the `JobContext`. |

`withEnabled(false)` keeps a job listed and runnable by hand, but never scheduled. `withTimeout()` stops scripts that run too long and bounds cache locks; other jobs are not stopped.

### Pipeline Jobs

Extend `PipelineJob` to run one or more Pulp pipelines. Each pipeline's result files are counted as `files` in the run history.

```php
use OpenMapsight\Pulp;
use OpenMapsight\pulpjobs\JobContext;
use OpenMapsight\pulpjobs\PipelineJob;

final class StopsJob extends PipelineJob
{
    protected function pipeline(JobContext $context): Pulp
    {
        return Pulp::start()
            ->pipe(Pulp::src('stops\.txt', __DIR__ . '/gtfs'))
            ->pipe(/* handlers */)
            ->pipe(Pulp::dest(__DIR__ . '/public'));
    }
}
```

Any class that implements `Job` works as well. The `JobContext` has the job's name, the run's ID and trigger, a logger, the options passed to the run, and `count()` to add counts to the run history:

```php
public function run(JobContext $context): void
{
    $since = $context->option('since', 'yesterday');
    $context->logger->info('Importing since {since}', ['since' => $since]);
    $context->count('rows', $this->import($since));
}
```

A job fails when it throws. Throw `JobFailed` for an expected failure; its message becomes the run's message as is.

### Manifests

Jobs can also come from a JSON manifest:

```json
{
    "jobs": [
        { "name": "stops", "class": "App\\Jobs\\StopsJob", "calendar": "03:10", "randomizedDelay": "15m" },
        { "name": "feeds", "script": "pipelines/feeds.php", "cron": "*/5 * * * *", "timeout": "10m" },
        { "name": "import-counters", "command": "app:import", "arguments": { "type": "Counters" }, "calendar": "hourly", "enabled": false }
    ]
}
```

```php
$jobs = JobRegistry::fromManifest(__DIR__ . '/jobs.json');
```

Each entry has a `name` and exactly one of `class`, `script` or `command` (with optional `arguments`). Optional keys are `calendar` or `cron`, `randomizedDelay`, `timeout`, `enabled` and `description`. Relative script paths are relative to the manifest's directory, or to the second argument of `fromManifest()`. Unknown keys are rejected, so a typo fails loudly instead of being ignored.

Names may contain letters, digits, `-` and `_`. They are also used for lock files, systemd units and URLs.

## Schedules

```php
Schedule::cron('*/5 * * * *');
Schedule::calendar('Mon..Fri 08:30');
```

Both kinds convert to each other, so a job defined with either runs under any scheduler:

| systemd `OnCalendar=` | cron |
| --------------------- | ---- |
| `03:10` | `10 3 * * *` |
| `*:0/5` | `*/5 * * * *` |
| `hourly` | `0 * * * *` |
| `Mon..Fri 08:30` | `30 8 * * 1-5` |
| `*-*-01 00:00` | `0 0 1 * *` |

`$schedule->cron` and `$schedule->calendar` hold both forms, and `nextRunAfter()` gives the next run. Durations such as `randomizedDelay` and `timeout` use systemd's time span syntax: `90`, `30s`, `15m`, `1h 30min`, `2d`.

The conversion is exact or refused. Seconds, years, time zones, `~`, and cron's `L`, `W`, `#` and `?` have no equivalent and are rejected. So is a day of the month combined with a weekday, because cron runs when either matches and systemd only when both do. Neither form carries a time zone: systemd uses the host's, Laravel and Symfony their configured one.

## Run Jobs

`JobRunner` runs a job by name and records the run:

```php
use OpenMapsight\pulpjobs\DefaultJobFactory;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Lock\FileJobLocks;
use OpenMapsight\pulpjobs\Store\FileJobStore;
use OpenMapsight\pulpjobs\Trigger;

$runner = new JobRunner(
    $jobs,
    new DefaultJobFactory(),
    new FileJobStore(__DIR__ . '/var/jobs'),
    new FileJobLocks(__DIR__ . '/var/jobs/locks'),
    $logger,
);

$run = $runner->run('stops', Trigger::Manual, ['since' => '2026-12-01']);
echo $run->status->value; // succeeded, failed or skipped
```

The trigger decides what happens when a job cannot run right away:

| Trigger | Disabled or paused | Still running |
| ------- | ------------------ | ------------- |
| `Schedule` | Skipped, not recorded | Skipped, not recorded (logged as a notice) |
| `Manual`, `Cli` | Runs | Skipped and recorded |

Only scheduled runs wait the randomized delay. A run never throws: a job's exception fails the run and its message is recorded. If a process dies mid-run, the next run of that job closes the old record as failed with "Interrupted".

Listeners (`JobRunListener`) are told when a run starts and finishes, for example to send events or alerts. An exception in a listener is logged and does not affect the run.

### Stores and Locks

| Store | Keeps |
| ----- | ----- |
| `FileJobStore($directory, $keep = 100)` | One JSON Lines file per job, the running run, and the pause state. |
| `InMemoryJobStore` | Nothing beyond the process; for tests. |

| Locks | Works |
| ----- | ----- |
| `FileJobLocks($directory)` | Across processes and containers on one host, with `flock()`. Released when the process ends. |
| `InMemoryJobLocks` | Within one process; for tests. |

Files and directories are created writable for every user, so a run started as `root` does not lock out a scheduler running as `www-data`.

## Console Commands

| Command | Does |
| ------- | ---- |
| `pulp:jobs [--json]` | Lists the jobs with their schedule, next run, state and last run. |
| `pulp:run <job> [--option key=value] [--scheduled \| --manual] [--no-delay] [--quiet]` | Runs a job now and prints its log. Exits with 1 if the run failed. `--scheduled` applies the rules for scheduled runs, for systemd timers and cron; `--manual` records the run as started by hand. `--no-delay` skips the randomized delay. |
| `pulp:runs <job> [--limit=N] [--output] [--json]` | Shows the recent runs of a job. |
| `pulp:pause <job>`, `pulp:resume <job>` | Pauses and resumes the scheduled runs of a job. |

Add them to any Symfony Console application, with a `CommandRunner` if jobs run console commands. Without a framework, use the bundled binary:

```bash
PULP_JOBS_MANIFEST=jobs.json vendor/bin/pulp-jobs pulp:jobs
PULP_JOBS_MANIFEST=jobs.json vendor/bin/pulp-jobs pulp:run stops
```

| Variable | Default |
| -------- | ------- |
| `PULP_JOBS_MANIFEST` | Required. |
| `PULP_JOBS_SCRIPT_DIR` | The manifest's directory. |
| `PULP_JOBS_STATE_DIR` | `.pulp-jobs` next to the manifest. |
| `PULP_JOBS_PHP` | The running PHP binary. |
| `PULP_JOBS_TIMEZONE` | PHP's default. The time zone of the schedules, for example the host's when its timers start the runs from a container in UTC. |

### systemd Timers and Cron

Let the timer or crontab call `pulp:run <job> --scheduled`. Pausing, overlap protection and the run history then work the same as under a framework's scheduler. When the timer applies the randomized delay itself, add `--no-delay`, so the job's `randomizedDelay` can stay the single source for both:

```ini
# pulp-job-stops.timer
[Timer]
OnCalendar=03:10
RandomizedDelaySec=15m

# pulp-job-stops.service
[Service]
Type=oneshot
Environment=PULP_JOBS_MANIFEST=/opt/app/jobs.json
ExecStart=/opt/app/vendor/bin/pulp-jobs pulp:run stops --scheduled --no-delay
```

## Dashboard

`JobsDashboard` serves the dashboard below one URL: the page at `/`, its scripts, styles and fonts at `/assets/…` and the JSON API at `/api/…`. The interface comes from `ui/` in this package and runs on [@mapsight/app-shell](https://www.npmjs.com/package/@mapsight/app-shell); it is built and copied into the package's `web/` directory, so hosts need neither npm nor a build step.

The host authenticates the visitor and decides whether they may only look or also run, pause and resume jobs. With the bundled binary's manifest and state, for example behind HTTP basic auth:

```php
// public/jobs/index.php, served for every path below /jobs/
use OpenMapsight\pulpjobs\Console\Standalone;

require __DIR__ . '/../../vendor/autoload.php';

Standalone::dashboard(getenv(), dirname(__DIR__, 2), ['title' => 'Feeds'])
    ->serve('/jobs/', canOperate: ($_SERVER['REMOTE_USER'] ?? '') === 'admin');
```

`Standalone::dashboard()` reads the same `PULP_JOBS_*` variables as the binary. "Run now" starts `pulp-jobs pulp:run <job> --manual` in a detached process, so the web server's user needs write access to the state directory; errors that happen before a run is recorded go to `run-now.log` there.

In a framework, build the parts yourself and hand over its request and session:

```php
use OpenMapsight\pulpjobs\Http\HttpRequest;
use OpenMapsight\pulpjobs\Http\JobsApi;
use OpenMapsight\pulpjobs\Http\JobsDashboard;

$dashboard = new JobsDashboard(
    new JobsApi($jobs, $store, $starter, timezone: 'Europe/Berlin'),
    ['title' => 'Jobs', 'csrfToken' => $csrfToken, 'homeUrl' => '/', 'homeLabel' => 'Back to the app'],
);

$response = $dashboard->handle(HttpRequest::fromGlobals('/admin/jobs/'), $canOperate);
```

| Run starter | Starts "run now" |
| ----------- | ---------------- |
| `ProcessRunStarter($command, $workingDirectory, $environment, $logFile)` | In a detached process, e.g. `[PHP_BINARY, 'vendor/bin/pulp-jobs', 'pulp:run']`; the job, `--quiet --manual` and the options are appended. The request returns at once. |
| `InlineRunStarter($runner)` | Within the request; for short jobs and tests. |

The page sends a strict Content Security Policy and loads no inline scripts or styles. Changes are accepted only as `POST` with `Content-Type: application/json`, which a cross-site form cannot send; the CSRF token, if given, goes along as `X-CSRF-Token`.

### JSON API

| Request | Returns |
| ------- | ------- |
| `GET jobs` | Every job with its schedule, next run, state and last run, plus `canOperate`, `serverTime` and `timezone`. |
| `GET jobs/{job}` | One job. |
| `GET jobs/{job}/runs?limit=N` | Its recent runs, newest first, without their logs. |
| `GET jobs/{job}/runs/{id}` | One run with its log. |
| `POST jobs/{job}/run` | Starts a run; `{"options": {"since": "2026-12-01"}}` passes options. `202`, or `409` while the job runs. |
| `POST jobs/{job}/pause`, `POST jobs/{job}/resume` | Pauses or resumes the job's scheduled runs. |

Changes answer `403` without the operate permission.

## Symfony

Requires `symfony/scheduler` and `symfony/messenger`.

- `JobScheduleProvider` gives Symfony Scheduler one recurring `RunJobMessage` per enabled job with a schedule. Register it as a schedule provider, for example with the `scheduler.schedule_provider` tag and the name `pulp`, and run `messenger:consume scheduler_pulp`.
- `RunJobMessageHandler` runs a `RunJobMessage`. Dispatch `new RunJobMessage('stops')` to any transport for "run now".
- `SymfonyCommandRunner` runs `command` jobs in the application's console.

## Development

Run `vendor/bin/phpunit --testsuite pulp-jobs` from the monorepo root. The schedule tests compare every conversion with `systemd-analyze calendar` where it is installed.

`web/` holds the built dashboard interface. Its source is in `ui/` (TypeScript, Node 24 and pnpm): run `pnpm install` and `pnpm run check` there, and `pnpm run vendor` to build it and copy it with `@mapsight/app-shell` into `web/`. `web/versions.json` records the app shell version. CI fails when `web/` does not match `ui/`.
