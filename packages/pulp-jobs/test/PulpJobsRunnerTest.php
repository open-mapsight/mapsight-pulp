<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use OpenMapsight\pulp\Utils;
use OpenMapsight\pulpjobs\Console\SymfonyCommandRunner;
use OpenMapsight\pulpjobs\DefaultJobFactory;
use OpenMapsight\pulpjobs\Job;
use OpenMapsight\pulpjobs\JobContext;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\JobRunListener;
use OpenMapsight\pulpjobs\JobRunner;
use OpenMapsight\pulpjobs\Lock\InMemoryJobLocks;
use OpenMapsight\pulpjobs\PipelineJob;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Schedule;
use OpenMapsight\pulpjobs\Store\InMemoryJobStore;
use OpenMapsight\pulpjobs\Trigger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class PulpJobsTestSourceHandler extends AbstractHandler
{
    /**
     * @param list<string> $names
     */
    public function __construct(private readonly array $names)
    {
        parent::__construct();
    }

    public function onEnd(): void
    {
        foreach ($this->names as $name) {
            $file = new File($name);
            $file->content = '{}';
            $this->pushFile($file);
        }
    }
}

final class PulpJobsTestPipelineJob extends PipelineJob
{
    protected function pipeline(JobContext $context): Pulp|iterable
    {
        yield Pulp::start()
            ->pipe(new PulpJobsTestSourceHandler(['a.geojson', 'b.geojson']))
            ->pipe(Pulp::map(static function (File $file) use ($context): File {
                $context->logger->info('Writing {file}', ['file' => $file->fileName]);

                return $file;
            }));
        yield Pulp::start()->pipe(new PulpJobsTestSourceHandler(['c.geojson']));
    }
}

final class PulpJobsTestFailingJob implements Job
{
    public function run(JobContext $context): void
    {
        $context->count('rows', 3);
        Utils::log('stderr', 'Skipped broken.json');

        throw new RuntimeException('Upstream answered 503');
    }
}

final class PulpJobsTestLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}

class PulpJobsRunnerTest extends TestCase
{
    private JobRegistry $registry;
    private InMemoryJobStore $store;
    private InMemoryJobLocks $locks;
    private PulpJobsTestLogger $logger;

    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        $this->registry = new JobRegistry();
        $this->store = new InMemoryJobStore();
        $this->locks = new InMemoryJobLocks();
        $this->logger = new PulpJobsTestLogger();
        $this->sleeps = [];
    }

    private function runner(?Application $console = null): JobRunner
    {
        return new JobRunner(
            $this->registry,
            new DefaultJobFactory(null, $console instanceof Application ? new SymfonyCommandRunner($console) : null),
            $this->store,
            $this->locks,
            $this->logger,
            [],
            function (int $seconds): void {
                $this->sleeps[] = $seconds;
            },
        );
    }

    public function testRecordsASuccessfulCallableRun(): void
    {
        $this->registry->add(JobDefinition::forCallable('feeds', static function (JobContext $context): void {
            $context->logger->info('Fetched {count} feeds', ['count' => 4]);
            $context->count('features', 120);
            $context->count('features', 5);
        }));

        $run = $this->runner()->run('feeds', Trigger::Manual, ['begin' => 'yesterday']);

        $this->assertSame(RunStatus::Succeeded, $run->status);
        $this->assertSame(Trigger::Manual, $run->trigger);
        $this->assertSame(['features' => 125], $run->counts);
        $this->assertSame('[info] Fetched 4 feeds', $run->output);
        $this->assertNotNull($run->durationMs());
        $this->assertSame([$run->id], array_map(static fn(JobRun $r): string => $r->id, $this->store->recentRuns('feeds')));
        $this->assertSame(['count' => 4, 'job' => 'feeds', 'run' => $run->id], $this->logger->records[0][2], 'The application log gets job and run');
    }

    public function testPipelineJobCountsResultFiles(): void
    {
        $this->registry->add(JobDefinition::forClass('pois', PulpJobsTestPipelineJob::class));

        $run = $this->runner()->run('pois');

        $this->assertSame(RunStatus::Succeeded, $run->status, (string) $run->message);
        $this->assertSame(['files' => 3], $run->counts);
        $this->assertSame("[info] Writing a.geojson\n[info] Writing b.geojson", $run->output);
    }

    public function testRecordsFailureWithPulpLogAndRestoresTheLogHandler(): void
    {
        $this->registry->add(JobDefinition::forClass('parking', PulpJobsTestFailingJob::class));
        $before = Utils::setLogHandler(null);
        Utils::setLogHandler($before);

        $run = $this->runner()->run('parking');

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame('RuntimeException: Upstream answered 503', $run->message);
        $this->assertSame(['rows' => 3], $run->counts);
        $this->assertStringContainsString('[warning] Skipped broken.json', $run->output);
        $this->assertStringContainsString('[error] RuntimeException: Upstream answered 503', $run->output);
        $this->assertSame($before, Utils::setLogHandler($before), 'The Pulp log handler is restored');
        $this->assertSame(RunStatus::Failed, $this->store->lastRun('parking')?->status);
    }

    public function testScheduledRunsSkipDisabledAndPausedJobsWithoutRecord(): void
    {
        $this->registry->add(JobDefinition::forCallable('off', static function (): void {})->withEnabled(false));
        $this->registry->add(JobDefinition::forCallable('paused', static function (): void {}));
        $this->store->setPaused('paused', true);

        $off = $this->runner()->run('off', Trigger::Schedule);
        $paused = $this->runner()->run('paused', Trigger::Schedule);

        $this->assertSame([RunStatus::Skipped, 'The job is disabled.'], [$off->status, $off->message]);
        $this->assertSame([RunStatus::Skipped, 'The job is paused.'], [$paused->status, $paused->message]);
        $this->assertSame([], $this->store->recentRuns('off'));
        $this->assertSame([], $this->store->recentRuns('paused'));

        $this->assertSame(RunStatus::Succeeded, $this->runner()->run('paused', Trigger::Manual)->status, 'A person can still run it');
    }

    public function testScheduledRunsWaitTheRandomizedDelay(): void
    {
        $this->registry->add(JobDefinition::forCallable('jittered', static function (): void {})->withRandomizedDelay('15m'));

        $this->runner()->run('jittered', Trigger::Schedule);
        $this->runner()->run('jittered', Trigger::Manual);
        $this->runner()->run('jittered', Trigger::Schedule, delay: false);

        $this->assertCount(1, $this->sleeps, 'Only the scheduled run with the delay waits');
        $this->assertGreaterThanOrEqual(0, $this->sleeps[0]);
        $this->assertLessThanOrEqual(900, $this->sleeps[0]);
    }

    public function testSkipsAndRecordsWhileTheJobIsAlreadyRunning(): void
    {
        $this->registry->add(JobDefinition::forCallable('busy', static function (): void {}));
        $release = $this->locks->acquire('busy');

        $run = $this->runner()->run('busy');

        $this->assertSame([RunStatus::Skipped, 'The previous run is still going.'], [$run->status, $run->message]);
        $this->assertSame($run->id, $this->store->lastRun('busy')?->id);

        $scheduled = $this->runner()->run('busy', Trigger::Schedule);
        $this->assertSame(RunStatus::Skipped, $scheduled->status);
        $this->assertSame($run->id, $this->store->lastRun('busy')?->id, 'Scheduled overlap skips are not recorded');

        $this->assertNotNull($release);
        $release();
        $this->assertSame(RunStatus::Succeeded, $this->runner()->run('busy')->status);
    }

    public function testReleasesTheLockAfterAFailure(): void
    {
        $this->registry->add(JobDefinition::forClass('parking', PulpJobsTestFailingJob::class));

        $this->runner()->run('parking');

        $this->assertNotNull($this->locks->acquire('parking'));
    }

    public function testListenersHearRunsAndCannotBreakThem(): void
    {
        $this->registry->add(JobDefinition::forCallable('heard', static function (): void {}));
        $events = [];
        $runner = $this->runner();
        $runner->addListener(new class ($events) implements JobRunListener {
            /** @param list<string> $events */
            public function __construct(private array &$events) {}

            public function started(JobRun $run, JobDefinition $definition): void
            {
                $this->events[] = 'started ' . $definition->name . ' ' . $run->status->value;
            }

            public function finished(JobRun $run, JobDefinition $definition): void
            {
                $this->events[] = 'finished ' . $definition->name . ' ' . $run->status->value;

                throw new LogicException('listener bug');
            }
        });

        $run = $runner->run('heard');

        $this->assertSame(RunStatus::Succeeded, $run->status);
        $this->assertSame(['started heard running', 'finished heard succeeded'], $events);
        $this->assertStringContainsString('listener failed', $this->logger->records[array_key_last($this->logger->records)][1]);
    }

    public function testRunsConsoleCommandsAndFailsOnNonZeroExit(): void
    {
        $console = new Application();
        $console->setAutoExit(false);
        $console->addCommands([new class extends Command {
            public function __construct()
            {
                parent::__construct('app:import');
            }

            protected function configure(): void
            {
                $this->addArgument('type', InputArgument::REQUIRED)->addOption('begin', null, InputOption::VALUE_REQUIRED);
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $output->writeln(sprintf('Imported <info>%s</info> since %s', $input->getArgument('type'), $input->getOption('begin')));
                $output->write('no newline');

                return $input->getArgument('type') === 'Broken' ? 3 : self::SUCCESS;
            }
        }]);

        $calls = 0;
        $this->registry->add(JobDefinition::forCommand('import', 'app:import', static function () use (&$calls): array {
            $calls++;

            return ['type' => 'Counters', '--begin' => 'yesterday'];
        }));
        $this->registry->add(JobDefinition::forCommand('broken', 'app:import', ['type' => 'Broken']));

        $ok = $this->runner($console)->run('import');
        $broken = $this->runner($console)->run('broken');

        $this->assertSame(RunStatus::Succeeded, $ok->status, (string) $ok->message);
        $this->assertSame(1, $calls, 'Arguments are resolved per run');
        $this->assertSame("[info] Imported Counters since yesterday\n[info] no newline", $ok->output);
        $this->assertSame([RunStatus::Failed, 'The command "app:import" exited with code 3.'], [$broken->status, $broken->message]);
    }

    public function testCommandJobsNeedACommandRunner(): void
    {
        $this->registry->add(JobDefinition::forCommand('import', 'app:import'));

        $run = $this->runner()->run('import');

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertStringContainsString('no command runner is configured', (string) $run->message);
    }

    public function testRunsScriptsInTheirDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/pulp-jobs-script-' . bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory . '/helper.php', '<?php return "helper";');
        file_put_contents($directory . '/ok.php', <<<'PHP'
            <?php
            $helper = require 'helper.php';
            echo "Loaded $helper for ", getenv('PULP_JOB'), "\n";
            fwrite(STDERR, "warning line\n");
            echo 'arg ', $argv[1] ?? '', "\n";
            PHP);
        file_put_contents($directory . '/fail.php', "<?php echo 'partial'; exit(4);");
        file_put_contents($directory . '/slow.php', '<?php sleep(5);');

        try {
            $this->registry->add(JobDefinition::forScript('ok', $directory . '/ok.php', null, ['--fast']));
            $this->registry->add(JobDefinition::forScript('fail', $directory . '/fail.php'));
            $this->registry->add(JobDefinition::forScript('slow', $directory . '/slow.php')->withTimeout(1));
            $this->registry->add(JobDefinition::forScript('missing', $directory . '/missing.php'));

            $ok = $this->runner()->run('ok');
            $fail = $this->runner()->run('fail');
            $slow = $this->runner()->run('slow');
            $missing = $this->runner()->run('missing');
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }

        $this->assertSame(RunStatus::Succeeded, $ok->status, (string) $ok->message);
        $this->assertStringContainsString('[info] Loaded helper for ok', $ok->output);
        $this->assertStringContainsString('[warning] warning line', $ok->output);
        $this->assertStringContainsString('[info] arg --fast', $ok->output);
        $this->assertSame([RunStatus::Failed, 'The script "fail.php" exited with code 4.'], [$fail->status, $fail->message]);
        $this->assertStringContainsString('[info] partial', $fail->output);
        $this->assertSame([RunStatus::Failed, 'The script "slow.php" was stopped after 1 s.'], [$slow->status, $slow->message]);
        $this->assertSame(RunStatus::Failed, $missing->status);
    }

    public function testKeepsOnlyTheLastLinesOfLongOutput(): void
    {
        $this->registry->add(JobDefinition::forCallable('chatty', static function (JobContext $context): void {
            for ($i = 1; $i <= 150; $i++) {
                $context->logger->debug('line ' . $i . ' ' . str_repeat('x', 400));
            }
        }));

        $run = $this->runner()->run('chatty');
        $lines = explode("\n", $run->output);

        $this->assertCount(101, $lines);
        $this->assertSame('[…] 50 earlier lines not kept', $lines[0]);
        $this->assertStringStartsWith('[debug] line 51 ', $lines[1]);
        $this->assertLessThanOrEqual(310, mb_strlen($lines[1]));
    }

    public function testUnknownJobsThrow(): void
    {
        $this->expectException(OutOfBoundsException::class);
        $this->runner()->run('nope');
    }

    public function testDefinitionsHaveSchedulesAndValidNames(): void
    {
        $definition = JobDefinition::forCallable('ok-name_1', static function (): void {}, Schedule::calendar('*:0/5'));
        $this->assertSame('*/5 * * * *', $definition->schedule?->cron);

        $this->expectException(InvalidArgumentException::class);
        JobDefinition::forCallable('bad name', static function (): void {});
    }
}
