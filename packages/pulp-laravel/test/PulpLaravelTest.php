<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use OpenMapsight\pulpjobs\Console\JobsOverview;
use OpenMapsight\pulpjobs\Job;
use OpenMapsight\pulpjobs\JobContext;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Lock\JobLocks;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Schedule;
use OpenMapsight\pulpjobs\Store\JobStore;
use OpenMapsight\pulpjobs\Trigger;
use OpenMapsight\pulplaravel\CacheJobLocks;
use OpenMapsight\pulplaravel\DatabaseJobStore;
use OpenMapsight\pulplaravel\Events\JobRunFinished;
use OpenMapsight\pulplaravel\Events\JobRunStarted;
use OpenMapsight\pulplaravel\PulpJobsServiceProvider;
use OpenMapsight\pulplaravel\RunJob;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;

final class PulpLaravelTestGreeting
{
    public function text(): string
    {
        return 'injected';
    }
}

final readonly class PulpLaravelTestJob implements Job
{
    public function __construct(private PulpLaravelTestGreeting $greeting) {}

    public function run(JobContext $context): void
    {
        $context->logger->info('Container gave me {text}', ['text' => $this->greeting->text()]);
        $context->count('rows', (int) $context->option('rows', '1'));
    }
}

class PulpLaravelTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PulpJobsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('pulp-jobs.dashboard.middleware', ['web']);
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('pulp-jobs.jobs', [
            'counters' => [
                'command' => 'test:import',
                'arguments' => ['type' => 'Counters', '--begin' => 'yesterday'],
                'cron' => '*/5 * * * *',
                'description' => 'Import counters',
                'timeout' => '10m',
            ],
            'nightly' => ['class' => PulpLaravelTestJob::class, 'calendar' => '03:10', 'randomizedDelay' => '15m'],
            'retired' => ['class' => PulpLaravelTestJob::class, 'calendar' => 'hourly', 'enabled' => false],
            'manual' => ['class' => PulpLaravelTestJob::class],
            'broken' => ['command' => 'test:import', 'arguments' => ['type' => 'Broken']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::command('test:import {type} {--begin=}', function (string $type): int {
            $this->line(sprintf('Imported %s since %s', $type, (string) $this->option('begin')));

            return $type === 'Broken' ? 2 : 0;
        });

        $this->artisan('migrate')->run();
    }

    public function testBindsTheJobServices(): void
    {
        $this->assertInstanceOf(DatabaseJobStore::class, $this->app->make(JobStore::class));
        $this->assertSame(['counters', 'nightly', 'retired', 'manual', 'broken'], array_keys($this->app->make(JobRegistry::class)->all()));
        $this->assertSame($this->app->make(JobRunner::class), $this->app->make(JobRunner::class));
    }

    public function testRunsArtisanCommandsAndContainerBuiltJobsIntoTheDatabase(): void
    {
        $events = [];
        Event::listen(JobRunStarted::class, static function (JobRunStarted $event) use (&$events): void {
            $events[] = 'started ' . $event->definition->name;
        });
        Event::listen(JobRunFinished::class, static function (JobRunFinished $event) use (&$events): void {
            $events[] = 'finished ' . $event->definition->name . ' ' . $event->run->status->value;
        });

        $runner = $this->app->make(JobRunner::class);
        $counters = $runner->run('counters');
        $broken = $runner->run('broken');
        $manual = $runner->run('manual', Trigger::Manual, ['rows' => '7']);

        $this->assertSame(RunStatus::Succeeded, $counters->status, (string) $counters->message);
        $this->assertSame('[info] Imported Counters since yesterday', $counters->output);
        $this->assertSame([RunStatus::Failed, 'The command "test:import" exited with code 2.'], [$broken->status, $broken->message]);
        $this->assertSame(['rows' => 7], $manual->counts);
        $this->assertSame('[info] Container gave me injected', $manual->output);

        $this->assertSame(
            ['started counters', 'finished counters succeeded', 'started broken', 'finished broken failed', 'started manual', 'finished manual succeeded'],
            $events,
        );

        $row = DB::table('pulp_job_runs')->where('job', 'manual')->first();
        $this->assertNotNull($row);
        $this->assertSame('succeeded', $row->status);
        $this->assertSame('manual', $row->trigger);
        $this->assertSame('{"rows":7}', $row->counts);

        $stored = $this->app->make(JobStore::class)->lastRun('manual');
        $this->assertSame($manual->id, $stored?->id);
        $this->assertSame(['rows' => 7], $stored?->counts);
        $this->assertSame($manual->startedAt->format('Y-m-d H:i:s.v'), $stored?->startedAt->setTimezone($manual->startedAt->getTimezone())->format('Y-m-d H:i:s.v'));
    }

    public function testArtisanCommandsListRunPauseAndResume(): void
    {
        $this->artisan('pulp:run', ['job' => 'manual', '--option' => ['rows=3']])
            ->expectsOutputToContain('Container gave me injected')
            ->assertSuccessful();
        $this->artisan('pulp:run', ['job' => 'broken'])->assertFailed();

        $this->artisan('pulp:pause', ['job' => 'nightly'])->assertSuccessful();
        $this->assertTrue($this->app->make(JobStore::class)->isPaused('nightly'));
        $this->artisan('pulp:run', ['job' => 'nightly', '--scheduled' => true])
            ->expectsOutputToContain('nightly skipped')
            ->assertSuccessful();

        $jobs = $this->app->make(JobsOverview::class)->jobs();
        $this->assertTrue($jobs[1]['paused']);
        $this->assertNull($jobs[1]['nextRun']);
        $this->assertSame('succeeded', $jobs[3]['lastRun']['status']);

        $this->artisan('pulp:jobs')->expectsOutputToContain('command test:import')->assertSuccessful();
        $this->artisan('pulp:runs', ['job' => 'broken'])->expectsOutputToContain('exited with code 2')->assertSuccessful();
        $this->artisan('pulp:resume', ['job' => 'nightly'])->assertSuccessful();
        $this->assertFalse($this->app->make(JobStore::class)->isPaused('nightly'));
    }

    public function testSchedulesEnabledJobsInTheBackground(): void
    {
        $events = array_values(array_filter(
            $this->app->make(LaravelSchedule::class)->events(),
            static fn(ScheduledEvent $event): bool => str_contains((string) $event->command, 'pulp:run'),
        ));

        $this->assertCount(2, $events, 'Disabled and unscheduled jobs are left out');
        [$counters, $nightly] = $events;

        $this->assertStringContainsString("pulp:run 'counters' --scheduled", (string) $counters->command);
        $this->assertSame('*/5 * * * *', $counters->expression);
        $this->assertSame('Import counters', $counters->description);
        $this->assertTrue($counters->runInBackground);
        $this->assertFalse($counters->withoutOverlapping, 'The job lock prevents overlaps');

        $this->assertSame('10 3 * * *', $nightly->expression);
        $this->assertSame('Pulp job nightly', $nightly->description);
    }

    public function testSchedulingCanBeLeftToSystemd(): void
    {
        $this->app['config']->set('pulp-jobs.schedule', false);
        $this->app->forgetInstance(LaravelSchedule::class);

        $events = array_filter(
            $this->app->make(LaravelSchedule::class)->events(),
            static fn(ScheduledEvent $event): bool => str_contains((string) $event->command, 'pulp:run'),
        );

        $this->assertSame([], $events);
    }

    public function testQueuedRunJob(): void
    {
        dispatch(new RunJob('manual', ['rows' => '2']));

        $run = $this->app->make(JobStore::class)->lastRun('manual');
        $this->assertSame([Trigger::Manual, RunStatus::Succeeded, ['rows' => 2]], [$run?->trigger, $run?->status, $run?->counts]);
        $this->assertSame('manual', (new RunJob('manual'))->uniqueId());
    }

    public function testCodeRegisteredJobsWithArgumentsPerRun(): void
    {
        $this->app->forgetInstance(JobRegistry::class);
        $this->app->forgetInstance(JobRunner::class);
        $this->app->resolving(JobRegistry::class, static function (JobRegistry $jobs): void {
            $jobs->add(JobDefinition::forCommand('backfill', 'test:import', static fn(): array => [
                'type' => 'Backfill',
                '--begin' => '2026-12-05',
            ], Schedule::cron('0 * * * *')));
        });

        $run = $this->app->make(JobRunner::class)->run('backfill');

        $this->assertSame('[info] Imported Backfill since 2026-12-05', $run->output);
    }

    public function testDatabaseStoreClosesInterruptedRunsAndPrunes(): void
    {
        $store = new DatabaseJobStore(DB::connection(), 3);
        $at = new DateTimeImmutable('2026-12-07 10:00:00', new DateTimeZone('Europe/Berlin'));

        $store->recordStart(new JobRun('r1', 'feeds', Trigger::Schedule, RunStatus::Running, $at));
        $second = new JobRun('r2', 'feeds', Trigger::Schedule, RunStatus::Running, $at->modify('+1 minute'));
        $store->recordStart($second);
        $store->recordFinish($second->finish(RunStatus::Succeeded, $at->modify('+2 minutes')));

        $runs = $store->recentRuns('feeds');
        $this->assertSame(['r2', 'r1'], array_map(static fn(JobRun $run): string => $run->id, $runs));
        $this->assertSame(RunStatus::Failed, $runs[1]->status);
        $this->assertStringStartsWith('Interrupted', (string) $runs[1]->message);
        $this->assertSame('2026-12-07T09:01:00.000+00:00', $runs[0]->toArray()['startedAt'], 'Stored as UTC');
        $this->assertSame(60000, $runs[0]->durationMs());

        for ($i = 3; $i <= 7; $i++) {
            $store->recordFinish(new JobRun('r' . $i, 'feeds', Trigger::Cli, RunStatus::Skipped, $at, $at, [], 'busy'));
        }

        $this->assertSame(['r7', 'r6', 'r5'], array_map(static fn(JobRun $run): string => $run->id, $store->recentRuns('feeds', 10)));
        $this->assertSame(3, DB::table('pulp_job_runs')->where('job', 'feeds')->count());

        $store->setPaused('feeds', true);
        $pausedAt = DB::table('pulp_job_states')->value('paused_at');
        $store->setPaused('feeds', true);
        $this->assertSame($pausedAt, DB::table('pulp_job_states')->value('paused_at'), 'Pausing again keeps the first time');
        $store->setPaused('feeds', false);
        $this->assertFalse($store->isPaused('feeds'));
    }

    public function testCacheLocks(): void
    {
        $this->app['config']->set('pulp-jobs.locks', 'cache');
        $this->app->forgetInstance(JobLocks::class);
        $locks = $this->app->make(JobLocks::class);

        $this->assertInstanceOf(CacheJobLocks::class, $locks);
        $release = $locks->acquire('feeds', 60);
        $this->assertNotNull($release);
        $this->assertNull($locks->acquire('feeds', 60));
        $release();
        $this->assertNotNull($locks->acquire('feeds', 60));
    }

    public function testDashboardNeedsTheViewGate(): void
    {
        $this->get('/pulp-jobs')->assertForbidden();
        $this->get('/pulp-jobs/api/jobs')->assertForbidden();

        Gate::define('viewPulpJobs', static fn(?object $user = null): bool => true);
        $this->get('/pulp-jobs/api/jobs')->assertOk()->assertJsonPath('canOperate', false);
        $this->postJson('/pulp-jobs/api/jobs/manual/run')->assertForbidden();
    }

    public function testDashboardServesThePageAssetsAndApiAndRunsOnTheQueue(): void
    {
        Gate::define('viewPulpJobs', static fn(?object $user = null): bool => true);
        Gate::define('operatePulpJobs', static fn(?object $user = null): bool => true);

        $page = $this->get('/pulp-jobs');
        $page->assertOk()->assertHeader('Content-Security-Policy');
        $this->assertStringContainsString('<base href="/pulp-jobs/">', (string) $page->getContent());
        $this->assertStringContainsString('data-csrf-token="', (string) $page->getContent());
        $this->assertStringContainsString('<title>Pulp Jobs</title>', (string) $page->getContent());

        $this->get('/pulp-jobs/assets/jobs-ui/boot.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');

        $this->get('/pulp-jobs/api/jobs')
            ->assertOk()
            ->assertJsonPath('canOperate', true)
            ->assertJsonPath('jobs.0.name', 'counters')
            ->assertJsonPath('timezone', 'UTC');

        $this->postJson('/pulp-jobs/api/jobs/manual/run', ['options' => ['rows' => '4']])->assertStatus(202);
        $run = $this->app->make(JobStore::class)->lastRun('manual');
        $this->assertSame([Trigger::Manual, RunStatus::Succeeded, ['rows' => 4]], [$run?->trigger, $run?->status, $run?->counts]);

        $this->getJson('/pulp-jobs/api/jobs/manual')->assertOk()->assertJsonPath('runs.0.id', $run?->id);
        $this->getJson('/pulp-jobs/api/jobs/manual/runs/' . $run?->id)->assertOk()->assertJsonPath('run.output', '[info] Container gave me injected');
        $this->postJson('/pulp-jobs/api/jobs/nightly/pause')->assertOk()->assertJsonPath('job.paused', true);
    }

    public function testDashboardIsRegisteredByDefault(): void
    {
        $this->assertTrue($this->app['router']->has('pulp-jobs.dashboard'));
    }

    public function testDashboardFollowsAForcedRootUrl(): void
    {
        Gate::define('viewPulpJobs', static fn(?object $user = null): bool => true);
        $this->app['url']->forceRootUrl('https://example.org/platform');

        // The proxy strips /platform, so the request itself arrives without it.
        $page = (string) $this->get('http://localhost/pulp-jobs')->getContent();

        $this->assertStringContainsString('<base href="/platform/pulp-jobs/">', $page);
        // The scheme follows the request, as for every URL Laravel generates.
        $this->assertMatchesRegularExpression('~data-home-url="https?://example.org/platform"~', $page);
    }

    #[DefineEnvironment('disableDashboard')]
    public function testDashboardCanBeTurnedOff(): void
    {
        $this->assertFalse($this->app['router']->has('pulp-jobs.dashboard'));
        $this->get('/pulp-jobs')->assertNotFound();
    }

    protected function disableDashboard(Application $app): void
    {
        $app['config']->set('pulp-jobs.dashboard.enabled', false);
    }
}
