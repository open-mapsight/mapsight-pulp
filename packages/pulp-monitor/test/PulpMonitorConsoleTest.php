<?php

declare(strict_types=1);

require_once __DIR__ . '/PulpMonitorTestCase.php';

use OpenMapsight\pulpjobs\Exception\JobFailed;
use OpenMapsight\pulpjobs\Http\HttpRequest;
use OpenMapsight\pulpjobs\JobContext;
use OpenMapsight\pulpjobs\Store\FileJobStore;
use OpenMapsight\pulpjobs\Trigger;
use OpenMapsight\pulpmonitor\AlertState;
use OpenMapsight\pulpmonitor\Console\FeedsCommand;
use OpenMapsight\pulpmonitor\Console\Standalone;
use OpenMapsight\pulpmonitor\FeedDefinition;
use OpenMapsight\pulpmonitor\FeedRegistry;
use OpenMapsight\pulpmonitor\Http\StatusData;
use OpenMapsight\pulpmonitor\MonitorJob;
use OpenMapsight\pulpmonitor\Sample;
use OpenMapsight\pulpmonitor\Status;
use OpenMapsight\pulpmonitor\Store\InMemoryMonitorStore;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

final class PulpMonitorConsoleTest extends PulpMonitorTestCase
{
    /** @var array<string, string> */
    private array $environment;

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->directory . '/public');
        $this->writeGeoJson('public/parking.geojson', 4);
        file_put_contents($this->directory . '/pulp-jobs.json', json_encode([
            'jobs' => [
                ['name' => 'parking', 'script' => 'parking.php', 'calendar' => '*:0/5'],
                ['name' => 'monitor', 'class' => MonitorJob::class, 'calendar' => '*:0/5'],
            ],
            'feeds' => [
                ['name' => 'example-parking', 'job' => 'parking', 'public' => true, 'check' => ['type' => 'geojson', 'files' => 'public/parking.geojson'], 'errorAge' => '1h', 'minFeatures' => 1],
                ['name' => 'example-roadworks', 'check' => ['type' => 'geojson', 'files' => 'public/roadworks.geojson'], 'alert' => ['after' => 1]],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->environment = [
            'PULP_JOBS_MANIFEST' => 'pulp-jobs.json',
            'PULP_MONITOR_OUTBOX' => 'outbox',
            'PULP_MONITOR_MAIL_FROM' => 'monitor@example.org',
            'PULP_MONITOR_MAIL_TO' => 'ops@example.org, data@example.org',
        ];
    }

    private function console(): ApplicationTester
    {
        $application = Standalone::application($this->environment, $this->directory);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    public function testMonitorsFromTheConsole(): void
    {
        $tester = $this->console();
        $this->assertSame(0, $tester->run(['command' => 'pulp:monitor']));
        $output = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/example-parking\s+\|\s+ok\s+\|/', $output);
        $this->assertStringContainsString('roadworks.geojson is missing or cannot be read.', $output);
        $this->assertStringContainsString('Sent the outage alert for example-roadworks.', $output);

        $mails = glob($this->directory . '/outbox/*.eml') ?: [];
        $this->assertCount(1, $mails);
        $this->assertStringContainsString("To: ops@example.org, data@example.org\r\n", (string) file_get_contents($mails[0]));
        $this->assertFileExists($this->directory . '/.pulp-monitor/state.json');

        $this->assertSame(0, $tester->run(['command' => 'pulp:feeds', '--json' => true]));
        $status = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame('error', $status['status']);
        $this->assertSame(['example-parking', 'example-roadworks'], array_column($status['feeds'], 'name'));
        $this->assertTrue($status['feeds'][1]['alerting']);

        $this->assertSame(0, $tester->run(['command' => 'pulp:feeds']));
        $this->assertMatchesRegularExpression('/example-roadworks \(hidden\)\s+\|\s+error !/', $tester->getDisplay());
    }

    public function testFeedsOfPausedJobsShowAsPaused(): void
    {
        $this->writeGeoJson('public/parking.geojson', 0);
        (new FileJobStore($this->directory . '/.pulp-jobs'))->setPaused('parking', true);

        $tester = $this->console();
        $tester->run(['command' => 'pulp:monitor']);

        $this->assertMatchesRegularExpression('/example-parking\s+\|\s+error \(job paused\)/', $tester->getDisplay());
        $this->assertCount(1, glob($this->directory . '/outbox/*.eml') ?: [], 'Only the roadworks feed alerts.');
    }

    public function testRunsAsAJob(): void
    {
        $previous = getcwd();
        $variables = $this->environment + ['PULP_MONITOR_STATE_DIR' => $this->directory . '/monitor-state'];
        foreach ($variables as $name => $value) {
            putenv($name . '=' . $value);
        }

        chdir($this->directory);
        try {
            $context = new JobContext('monitor', 'run-1', Trigger::Manual, new NullLogger());
            (new MonitorJob())->run($context);
        } finally {
            chdir((string) $previous);
            foreach (array_keys($variables) as $name) {
                putenv($name);
            }
        }

        $this->assertSame(['ok' => 1, 'error' => 1, 'alerts' => 1], $context->counts());
        $this->assertFileExists($this->directory . '/monitor-state/state.json');
    }

    public function testServesTheStatusPage(): void
    {
        $this->console()->run(['command' => 'pulp:monitor']);

        $response = Standalone::statusPage($this->environment, $this->directory, ['lang' => 'de'])->handle(new HttpRequest('GET', ''));

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('Alle Daten sind aktuell.', $response->body);
        $this->assertStringNotContainsString('roadworks', $response->body);
    }

    public function testExplainsMissingConfiguration(): void
    {
        $application = Standalone::application([], $this->directory);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        $this->assertSame(1, $tester->run([]));
        $this->assertStringContainsString('Set PULP_JOBS_MANIFEST', $tester->getDisplay());

        $this->assertSame(1, $tester->run(['command' => 'pulp:monitor']));
        $this->assertStringContainsString('Set PULP_JOBS_MANIFEST', $tester->getDisplay());

        // pulp:feeds only reads state, so an incomplete outbox setup does not block it.
        $feedsOnly = Standalone::application(['PULP_JOBS_MANIFEST' => 'pulp-jobs.json', 'PULP_MONITOR_OUTBOX' => 'outbox'], $this->directory);
        $feedsOnly->setAutoExit(false);
        $feedsTester = new ApplicationTester($feedsOnly);
        $this->assertSame(0, $feedsTester->run(['command' => 'pulp:feeds']));

        $this->expectExceptionMessage('Set PULP_MONITOR_MAIL_FROM when PULP_MONITOR_OUTBOX is set.');
        Standalone::monitor(['PULP_JOBS_MANIFEST' => 'pulp-jobs.json', 'PULP_MONITOR_OUTBOX' => 'outbox'], $this->directory);
    }

    public function testAppliesTimezoneWithoutMutatingPhpDefault(): void
    {
        $before = date_default_timezone_get();
        $env = $this->environment + ['PULP_JOBS_TIMEZONE' => 'Europe/Berlin'];

        Standalone::monitor($env, $this->directory)->run();
        $response = Standalone::statusPage($env, $this->directory)->handle(new HttpRequest('GET', ''));

        $this->assertSame($before, date_default_timezone_get());
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2} CE(?:S)?T/', $response->body);
    }

    public function testRejectsZeroStaleAfter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PULP_MONITOR_STALE_AFTER must be at least 1 second.');
        Standalone::statusData(['PULP_JOBS_MANIFEST' => 'pulp-jobs.json', 'PULP_MONITOR_STALE_AFTER' => '0'], $this->directory);
    }

    public function testMonitorJobThrowsJobFailedWhenAlertsFail(): void
    {
        $previous = getcwd();
        $variables = [
            'PULP_JOBS_MANIFEST' => 'pulp-jobs.json',
            'PULP_MONITOR_OUTBOX' => 'outbox',
            'PULP_MONITOR_MAIL_FROM' => 'monitor@example.org',
            'PULP_MONITOR_MAIL_TO' => '',
        ];
        foreach ($variables as $name => $value) {
            putenv($name . '=' . $value);
        }

        chdir($this->directory);
        try {
            $this->expectException(JobFailed::class);
            $this->expectExceptionMessage('Could not send alerts for: example-roadworks.');
            (new MonitorJob())->run(new JobContext('monitor', 'run-2', Trigger::Manual, new NullLogger()));
        } finally {
            chdir((string) $previous);
            foreach (array_keys($variables) as $name) {
                putenv($name);
            }
        }
    }

    public function testFeedsCommandHandlesFailuresWithoutSinceTimestamp(): void
    {
        $feeds = new FeedRegistry([new FeedDefinition('example', new PulpMonitorTestCheck())]);
        $store = new InMemoryMonitorStore();
        $at = self::time('2027-01-15T10:00:00+00:00');
        $store->record($at, ['example' => new Sample('example', $at, Status::Error, message: 'down')], ['example' => new AlertState(3, null, true)]);

        $tester = new CommandTester(new FeedsCommand(new StatusData($feeds, $store, 900, 86400, static fn(): DateTimeImmutable => $at)));
        $this->assertSame(0, $tester->execute([]));
        $this->assertStringNotContainsString('3 since ', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/\|\s+3\s+\|/', $tester->getDisplay());
    }
}
