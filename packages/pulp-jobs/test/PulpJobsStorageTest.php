<?php

declare(strict_types=1);

use OpenMapsight\pulpjobs\Exception\InvalidJobDefinition;
use OpenMapsight\pulpjobs\Job;
use OpenMapsight\pulpjobs\JobContext;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\Lock\FileJobLocks;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Store\FileJobStore;
use OpenMapsight\pulpjobs\Target\ClassTarget;
use OpenMapsight\pulpjobs\Target\CommandTarget;
use OpenMapsight\pulpjobs\Target\ScriptTarget;
use OpenMapsight\pulpjobs\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PulpJobsTestNoopJob implements Job
{
    public function run(JobContext $context): void {}
}

class PulpJobsStorageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pulp-jobs-test-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path) && !is_link($path)) {
                foreach (scandir($path) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $remove($path . '/' . $entry);
                    }
                }

                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        };
        $remove($this->directory);
    }

    public function testReadsAManifest(): void
    {
        file_put_contents($this->directory . '/pulp-jobs.json', json_encode(['jobs' => [
            ['name' => 'stops', 'script' => 'pipelines/stops.php', 'calendar' => '03:10', 'randomizedDelay' => '15m', 'enabled' => true],
            ['name' => 'feeds', 'script' => '/opt/pipelines/feeds.php', 'calendar' => '*:0/5', 'enabled' => false],
            ['name' => 'import', 'command' => 'app:import', 'arguments' => ['type' => 'Counters'], 'cron' => '0 * * * *', 'timeout' => '10m'],
            ['name' => 'noop', 'class' => PulpJobsTestNoopJob::class, 'description' => 'Does nothing'],
        ]]));

        $registry = JobRegistry::fromManifest($this->directory . '/pulp-jobs.json', '/opt/app');

        $this->assertSame(['stops', 'feeds', 'import', 'noop'], array_keys($registry->all()));

        $stops = $registry->get('stops');
        $this->assertInstanceOf(ScriptTarget::class, $stops->target);
        $this->assertSame('/opt/app/pipelines/stops.php', $stops->target->path);
        $this->assertSame('10 3 * * *', $stops->schedule?->cron);
        $this->assertSame(900, $stops->randomizedDelay);
        $this->assertTrue($stops->enabled);

        $feeds = $registry->get('feeds');
        $this->assertInstanceOf(ScriptTarget::class, $feeds->target);
        $this->assertSame('/opt/pipelines/feeds.php', $feeds->target->path);
        $this->assertFalse($feeds->enabled);

        $import = $registry->get('import');
        $this->assertInstanceOf(CommandTarget::class, $import->target);
        $this->assertSame(['type' => 'Counters'], $import->target->resolveArguments());
        $this->assertSame('*-*-* *:00:00', $import->schedule?->calendar);
        $this->assertSame(600, $import->timeout);

        $this->assertInstanceOf(ClassTarget::class, $registry->get('noop')->target);
        $this->assertNull($registry->get('noop')->schedule);
        $this->assertSame('Does nothing', $registry->get('noop')->description);

        $relative = JobRegistry::fromManifest($this->directory . '/pulp-jobs.json')->get('stops');
        $this->assertInstanceOf(ScriptTarget::class, $relative->target);
        $this->assertSame($this->directory . '/pipelines/stops.php', $relative->target->path, 'Scripts default to the manifest directory');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidEntries(): iterable
    {
        yield 'typo in key' => [['name' => 'a', 'script' => 'a.php', 'calender' => '03:10'], 'unknown keys: calender'];
        yield 'no target' => [['name' => 'a'], 'exactly one of'];
        yield 'two targets' => [['name' => 'a', 'script' => 'a.php', 'command' => 'x'], 'exactly one of'];
        yield 'two schedules' => [['name' => 'a', 'script' => 'a.php', 'calendar' => 'hourly', 'cron' => '@hourly'], 'both "calendar" and "cron"'];
        yield 'bad schedule' => [['name' => 'a', 'script' => 'a.php', 'calendar' => '03:10 UTC'], 'Job "a":'];
        yield 'bad name' => [['name' => 'a b', 'script' => 'a.php'], 'not a valid job name'];
        yield 'class not a job' => [['name' => 'a', 'class' => DateTimeImmutable::class], 'not a class that implements'];
        yield 'enabled as string' => [['name' => 'a', 'script' => 'a.php', 'enabled' => 'yes'], '"enabled" must be true or false'];
        yield 'bad delay' => [['name' => 'a', 'script' => 'a.php', 'randomizedDelay' => '15 parsecs'], 'Unknown unit'];
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('invalidEntries')]
    public function testRejectsInvalidEntries(array $entry, string $message): void
    {
        $this->expectException(InvalidJobDefinition::class);
        $this->expectExceptionMessage($message);
        JobDefinition::fromArray($entry);
    }

    public function testRejectsDuplicateNamesAndBrokenManifests(): void
    {
        $registry = new JobRegistry([JobDefinition::forClass('noop', PulpJobsTestNoopJob::class)]);
        try {
            $registry->add(JobDefinition::forClass('noop', PulpJobsTestNoopJob::class));
            $this->fail('A duplicate name should be rejected');
        } catch (InvalidJobDefinition) {
            $this->addToAssertionCount(1);
        }

        $registry->replace(JobDefinition::forClass('noop', PulpJobsTestNoopJob::class)->withEnabled(false));
        $this->assertFalse($registry->get('noop')->enabled);

        file_put_contents($this->directory . '/broken.json', '{"jobs": {"a": 1}}');
        $this->expectException(InvalidJobDefinition::class);
        JobRegistry::fromManifest($this->directory . '/broken.json');
    }

    public function testFileStoreKeepsRunsPausesAndClosesInterruptedRuns(): void
    {
        $store = new FileJobStore($this->directory . '/state', 3);
        $at = new DateTimeImmutable('2026-12-07 10:00:00');

        $first = new JobRun('r1', 'stops', Trigger::Schedule, RunStatus::Running, $at);
        $store->recordStart($first);
        $this->assertSame([RunStatus::Running], array_map(static fn(JobRun $r): RunStatus => $r->status, $store->recentRuns('stops')));

        // The process died: the next start closes r1 as failed.
        $second = new JobRun('r2', 'stops', Trigger::Manual, RunStatus::Running, $at->modify('+5 minutes'));
        $store->recordStart($second);
        $store->recordFinish($second->finish(RunStatus::Succeeded, $at->modify('+6 minutes'), ['files' => 4], null, "[info] done"));

        $runs = $store->recentRuns('stops');
        $this->assertSame(['r2', 'r1'], array_map(static fn(JobRun $r): string => $r->id, $runs));
        $this->assertSame(RunStatus::Succeeded, $runs[0]->status);
        $this->assertSame(['files' => 4], $runs[0]->counts);
        $this->assertSame(60000, $runs[0]->durationMs());
        $this->assertSame('[info] done', $runs[0]->output);
        $this->assertSame(RunStatus::Failed, $runs[1]->status);
        $this->assertStringStartsWith('Interrupted', (string) $runs[1]->message);

        for ($i = 3; $i <= 9; $i++) {
            $run = new JobRun('r' . $i, 'stops', Trigger::Cli, RunStatus::Running, $at);
            $store->recordStart($run);
            $store->recordFinish($run->finish(RunStatus::Succeeded, $at));
        }

        $this->assertSame(['r9', 'r8', 'r7'], array_map(static fn(JobRun $r): string => $r->id, $store->recentRuns('stops', 3)));
        $this->assertLessThanOrEqual(6, count(file($this->directory . '/state/runs/stops.jsonl') ?: []), 'Old runs are trimmed');
        $this->assertSame('r9', $store->lastRun('stops')?->id);
        $this->assertNull($store->lastRun('other'));

        $this->assertFalse($store->isPaused('stops'));
        $store->setPaused('stops', true);
        $this->assertTrue((new FileJobStore($this->directory . '/state'))->isPaused('stops'), 'Pause survives a new process');
        $store->setPaused('stops', false);
        $this->assertFalse($store->isPaused('stops'));
    }

    public function testFileLocksAreExclusiveUntilReleased(): void
    {
        $locks = new FileJobLocks($this->directory . '/locks');

        $release = $locks->acquire('stops');
        $this->assertNotNull($release);
        $this->assertNull((new FileJobLocks($this->directory . '/locks'))->acquire('stops'));
        $this->assertNotNull($other = $locks->acquire('feeds'));

        $release();
        $other();
        $this->assertNotNull($locks->acquire('stops'));
        $this->assertSame('0666', substr(sprintf('%o', fileperms($this->directory . '/locks/stops.lock')), -4), 'Lock files are shared');
        $this->assertSame('0777', substr(sprintf('%o', fileperms($this->directory . '/locks')), -4));
    }
}
