<?php

declare(strict_types=1);

use OpenMapsight\pulpjobs\Console\Standalone;
use OpenMapsight\pulpjobs\DefaultJobFactory;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Lock\InMemoryJobLocks;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Schedule;
use OpenMapsight\pulpjobs\Store\InMemoryJobStore;
use OpenMapsight\pulpjobs\Symfony\JobScheduleProvider;
use OpenMapsight\pulpjobs\Symfony\RunJobMessage;
use OpenMapsight\pulpjobs\Symfony\RunJobMessageHandler;
use OpenMapsight\pulpjobs\Trigger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

class PulpJobsConsoleTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pulp-jobs-console-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/scripts', 0o777, true);
        file_put_contents($this->directory . '/scripts/feeds.php', "<?php echo \"wrote 3 feeds\\n\";");
        file_put_contents($this->directory . '/scripts/broken.php', "<?php fwrite(STDERR, \"upstream down\\n\"); exit(2);");
        file_put_contents($this->directory . '/pulp-jobs.json', json_encode(['jobs' => [
            ['name' => 'feeds', 'script' => 'scripts/feeds.php', 'calendar' => '*:0/5'],
            ['name' => 'broken', 'script' => 'scripts/broken.php', 'calendar' => '03:10', 'enabled' => false],
        ]]));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    private function console(): ApplicationTester
    {
        $application = Standalone::application(['PULP_JOBS_MANIFEST' => 'pulp-jobs.json'], $this->directory);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    public function testListsNextRunsInTheConfiguredTimeZone(): void
    {
        $default = date_default_timezone_get();

        try {
            $application = Standalone::application(['PULP_JOBS_MANIFEST' => 'pulp-jobs.json', 'PULP_JOBS_TIMEZONE' => 'Pacific/Auckland'], $this->directory);
            $application->setAutoExit(false);
            $console = new ApplicationTester($application);

            $this->assertSame(0, $console->run(['command' => 'pulp:jobs', '--json' => true]));
            $jobs = json_decode($console->getDisplay(), true, 32, JSON_THROW_ON_ERROR);
            $this->assertMatchesRegularExpression('/\+1[23]:00$/', $jobs[0]['nextRun']);
        } finally {
            date_default_timezone_set($default);
        }
    }

    public function testRunsListsPausesAndResumes(): void
    {
        $console = $this->console();

        $this->assertSame(0, $console->run(['command' => 'pulp:run', 'job' => 'feeds']));
        $this->assertStringContainsString('wrote 3 feeds', $console->getDisplay());
        $this->assertMatchesRegularExpression('/feeds succeeded · \d/', $console->getDisplay());

        $this->assertSame(1, $console->run(['command' => 'pulp:run', 'job' => 'broken']));
        $this->assertStringContainsString('upstream down', $console->getDisplay());
        $this->assertStringContainsString('broken failed', $console->getDisplay());

        $this->assertSame(0, $console->run(['command' => 'pulp:pause', 'job' => 'feeds']));
        $this->assertSame(0, $console->run(['command' => 'pulp:run', 'job' => 'feeds', '--scheduled' => true]));
        $this->assertStringContainsString('feeds skipped · The job is paused.', $console->getDisplay());

        $this->assertSame(0, $console->run(['command' => 'pulp:jobs']));
        $display = $console->getDisplay();
        $this->assertStringContainsString('script feeds.php', $display);
        $this->assertStringContainsString('*:0/5', $display);
        $this->assertStringContainsString('paused', $display);
        $this->assertStringContainsString('disabled', $display);

        $this->assertSame(0, $console->run(['command' => 'pulp:resume', 'job' => 'feeds']));
        $this->assertSame(0, $console->run(['command' => 'pulp:jobs', '--json' => true]));
        $jobs = json_decode($console->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame(['feeds', 'broken'], array_column($jobs, 'name'));
        $this->assertFalse($jobs[0]['paused']);
        $this->assertSame('*/5 * * * *', $jobs[0]['schedule']['cron']);
        $this->assertNotNull($jobs[0]['nextRun']);
        $this->assertNull($jobs[1]['nextRun'], 'Disabled jobs have no next run');
        $this->assertSame('failed', $jobs[1]['lastRun']['status']);
        $this->assertArrayNotHasKey('output', $jobs[1]['lastRun']);

        $this->assertSame(0, $console->run(['command' => 'pulp:runs', 'job' => 'broken', '--output' => true]));
        $this->assertStringContainsString('The script "broken.php" exited with code 2.', $console->getDisplay());
        $this->assertStringContainsString('[warning] upstream down', $console->getDisplay());

        $this->assertSame(0, $console->run(['command' => 'pulp:runs', 'job' => 'feeds', '--json' => true]));
        $runs = json_decode($console->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $runs, 'The skipped scheduled run is not recorded');
        $this->assertSame('cli', $runs[0]['trigger']);

        $this->assertDirectoryExists($this->directory . '/.pulp-jobs/runs');
    }

    public function testRejectsMalformedOptionsAndUnknownJobs(): void
    {
        $console = $this->console();

        $this->assertNotSame(0, $console->run(['command' => 'pulp:run', 'job' => 'feeds', '--option' => ['nokey']]));
        $this->assertNotSame(0, $console->run(['command' => 'pulp:run', 'job' => 'nope']));
        $this->assertStringContainsString('No Pulp job is named "nope"', $console->getDisplay());
    }

    public function testExplainsAMissingManifest(): void
    {
        $application = Standalone::application([], $this->directory);
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);

        $this->assertSame(1, $console->run(['command' => 'pulp:jobs']));
        $this->assertStringContainsString('PULP_JOBS_MANIFEST', $console->getDisplay());
    }

    public function testFeedsSymfonySchedulerAndHandlesItsMessages(): void
    {
        $registry = new JobRegistry([
            JobDefinition::forCallable('feeds', static function (): void {}, Schedule::calendar('*:0/5')),
            JobDefinition::forCallable('nightly', static function (): void {}, Schedule::cron('10 3 * * *'))->withEnabled(false),
            JobDefinition::forCallable('manual', static function (): void {}),
        ]);

        $messages = (new JobScheduleProvider($registry, 'Europe/Berlin'))->getSchedule()->getRecurringMessages();

        $this->assertCount(1, $messages);
        $trigger = $messages[0]->getTrigger();
        $this->assertInstanceOf(CronExpressionTrigger::class, $trigger);
        $next = $trigger->getNextRunDate(new DateTimeImmutable('2026-12-07 10:07:00', new DateTimeZone('Europe/Berlin')));
        $this->assertSame('2026-12-07 10:10', $next?->format('Y-m-d H:i'));

        $store = new InMemoryJobStore();
        $handler = new RunJobMessageHandler(new JobRunner($registry, new DefaultJobFactory(), $store, new InMemoryJobLocks()));

        $scheduled = $handler(new RunJobMessage('feeds', true));
        $manual = $handler(new RunJobMessage('nightly'));

        $this->assertSame([Trigger::Schedule, RunStatus::Succeeded], [$scheduled->trigger, $scheduled->status]);
        $this->assertSame([Trigger::Manual, RunStatus::Succeeded], [$manual->trigger, $manual->status]);
        $this->assertSame(['nightly'], array_map(static fn(JobRun $run): string => $run->job, $store->recentRuns('nightly')));
    }
}
