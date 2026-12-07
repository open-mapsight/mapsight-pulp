<?php

declare(strict_types=1);

use OpenMapsight\pulpjobs\Console\Standalone;
use OpenMapsight\pulpjobs\Http\HttpRequest;
use OpenMapsight\pulpjobs\Http\HttpResponse;
use OpenMapsight\pulpjobs\Http\JobsApi;
use OpenMapsight\pulpjobs\Http\JobsDashboard;
use OpenMapsight\pulpjobs\Http\ProcessRunStarter;
use OpenMapsight\pulpjobs\Http\RunStarter;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Schedule;
use OpenMapsight\pulpjobs\Store\FileJobStore;
use OpenMapsight\pulpjobs\Store\InMemoryJobStore;
use OpenMapsight\pulpjobs\Trigger;
use PHPUnit\Framework\TestCase;

final class PulpJobsTestRecordingStarter implements RunStarter
{
    /** @var list<array{string, array<string, string>}> */
    public array $started = [];

    public function start(string $job, array $options = []): void
    {
        $this->started[] = [$job, $options];
    }
}

class PulpJobsHttpTest extends TestCase
{
    private string $directory;
    private InMemoryJobStore $store;
    private PulpJobsTestRecordingStarter $starter;
    private JobsApi $api;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pulp-jobs-http-' . bin2hex(random_bytes(4));
        mkdir($this->directory);

        $registry = new JobRegistry([
            JobDefinition::forCallable('feeds', static function (): void {}, Schedule::cron('*/5 * * * *'))->withDescription('Feeds'),
            JobDefinition::forCallable('stops', static function (): void {}, Schedule::calendar('03:10')),
        ]);
        $this->store = new InMemoryJobStore();
        $this->starter = new PulpJobsTestRecordingStarter();
        $this->api = new JobsApi($registry, $this->store, $this->starter, 'UTC');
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

    /**
     * @return array<string, mixed>
     */
    private function data(HttpResponse $response): array
    {
        $data = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function post(string $path, string $body = '{}', string $type = 'application/json'): HttpRequest
    {
        return new HttpRequest('POST', $path, [], $body, ['Content-Type' => $type]);
    }

    private function finishedRun(string $id, string $job, RunStatus $status = RunStatus::Succeeded): JobRun
    {
        $at = new DateTimeImmutable('2026-12-07 10:00:00');
        $run = new JobRun($id, $job, Trigger::Schedule, RunStatus::Running, $at);
        $this->store->recordStart($run);
        $finished = $run->finish($status, $at->modify('+2 seconds'), ['files' => 3], null, '[info] wrote 3 files');
        $this->store->recordFinish($finished);

        return $finished;
    }

    public function testListsJobsWithTheirState(): void
    {
        $this->finishedRun('r1', 'feeds');
        $this->store->setPaused('stops', true);

        $response = $this->api->handle(new HttpRequest('GET', '/jobs'));
        $data = $this->data($response);

        $this->assertSame(200, $response->status);
        $this->assertSame('no-store', $response->headers['Cache-Control']);
        $this->assertFalse($data['canOperate']);
        $this->assertSame('UTC', $data['timezone']);
        $this->assertSame(['feeds', 'stops'], array_column($data['jobs'], 'name'));
        $this->assertSame('*/5 * * * *', $data['jobs'][0]['schedule']['cron']);
        $this->assertSame('succeeded', $data['jobs'][0]['lastRun']['status']);
        $this->assertArrayNotHasKey('output', $data['jobs'][0]['lastRun']);
        $this->assertTrue($data['jobs'][1]['paused']);
        $this->assertNull($data['jobs'][1]['nextRun']);

        $this->assertSame(200, $this->api->handle(new HttpRequest('GET', ''))->status, 'The root lists the jobs too');
        $this->assertSame(200, $this->api->handle(new HttpRequest('HEAD', 'jobs'))->status);
    }

    public function testShowsAJobItsRunsAndOneRunWithOutput(): void
    {
        $this->finishedRun('r1', 'feeds');
        $this->finishedRun('r2', 'feeds', RunStatus::Failed);

        $job = $this->data($this->api->handle(new HttpRequest('GET', 'jobs/feeds'), true));
        $this->assertSame('feeds', $job['job']['name']);
        $this->assertSame(['r2', 'r1'], array_column($job['runs'], 'id'));
        $this->assertArrayNotHasKey('output', $job['runs'][0]);
        $this->assertTrue($job['canOperate']);

        $runs = $this->data($this->api->handle(new HttpRequest('GET', 'jobs/feeds/runs', ['limit' => '1'])));
        $this->assertSame(['r2'], array_column($runs['runs'], 'id'));

        $run = $this->data($this->api->handle(new HttpRequest('GET', 'jobs/feeds/runs/r1')));
        $this->assertSame('[info] wrote 3 files', $run['run']['output']);
        $this->assertSame(2000, $run['run']['durationMs']);

        $this->assertSame(404, $this->api->handle(new HttpRequest('GET', 'jobs/feeds/runs/nope'))->status);
        $this->assertSame(400, $this->api->handle(new HttpRequest('GET', 'jobs/feeds/runs', ['limit' => '0']))->status);
    }

    public function testRejectsUnknownJobsRoutesAndMethods(): void
    {
        $this->assertSame([404, 'There is no job "nope".'], [
            $this->api->handle(new HttpRequest('GET', 'jobs/nope'))->status,
            $this->data($this->api->handle(new HttpRequest('GET', 'jobs/nope')))['error'],
        ]);
        $this->assertSame(404, $this->api->handle(new HttpRequest('GET', 'other'))->status);
        $this->assertSame(404, $this->api->handle(new HttpRequest('GET', 'jobs/feeds/logs'))->status);

        $wrong = $this->api->handle(new HttpRequest('GET', 'jobs/feeds/run'));
        $this->assertSame([405, 'POST'], [$wrong->status, $wrong->headers['Allow']]);
        $this->assertSame(405, $this->api->handle($this->post('jobs/feeds'))->status);
    }

    public function testRunPauseAndResumeNeedOperateRightsAndJson(): void
    {
        $this->assertSame(403, $this->api->handle($this->post('jobs/feeds/run'))->status);
        $this->assertSame(415, $this->api->handle($this->post('jobs/feeds/run', 'a=1', 'application/x-www-form-urlencoded'), true)->status);
        $this->assertSame(400, $this->api->handle($this->post('jobs/feeds/run', '[1]'), true)->status);
        $this->assertSame(400, $this->api->handle($this->post('jobs/feeds/run', '{"options": {"a b": "1"}}'), true)->status);
        $this->assertSame(400, $this->api->handle($this->post('jobs/feeds/run', '{"options": {"since": []}}'), true)->status);
        $this->assertSame([], $this->starter->started);

        $started = $this->api->handle($this->post('jobs/feeds/run', '{"options": {"since": "2026-12-01", "full": true, "limit": 5}}'), true);
        $this->assertSame(202, $started->status);
        $this->assertSame('feeds', $this->data($started)['job']['name']);
        $this->assertSame([['feeds', ['since' => '2026-12-01', 'full' => 'true', 'limit' => '5']]], $this->starter->started);

        $this->assertSame(202, $this->api->handle($this->post('jobs/stops/run', ''), true)->status, 'An empty body is fine');

        $paused = $this->data($this->api->handle($this->post('jobs/feeds/pause'), true));
        $this->assertTrue($paused['job']['paused']);
        $this->assertTrue($this->store->isPaused('feeds'));

        $resumed = $this->data($this->api->handle($this->post('jobs/feeds/resume', '{}', 'application/json; charset=utf-8'), true));
        $this->assertFalse($resumed['job']['paused']);
    }

    public function testDoesNotStartAJobThatIsRunning(): void
    {
        $this->store->recordStart(new JobRun('r1', 'feeds', Trigger::Schedule, RunStatus::Running, new DateTimeImmutable()));

        $response = $this->api->handle($this->post('jobs/feeds/run'), true);

        $this->assertSame([409, '"feeds" is running already.'], [$response->status, $this->data($response)['error']]);
        $this->assertSame([], $this->starter->started);
    }

    public function testDashboardServesThePageAssetsAndApi(): void
    {
        mkdir($this->directory . '/web/jobs-ui', 0o777, true);
        file_put_contents($this->directory . '/web/jobs-ui/boot.js', 'export {};');
        file_put_contents($this->directory . '/secret.js', 'nope');
        file_put_contents($this->directory . '/web/jobs-ui/notes.txt', 'nope');

        $dashboard = new JobsDashboard($this->api, ['title' => 'Jobs & more', 'csrfToken' => 'abc"def', 'homeUrl' => '/'], $this->directory . '/web');

        $page = $dashboard->handle(new HttpRequest('GET', '/', base: '/admin/jobs'));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString("script-src 'self'", $page->headers['Content-Security-Policy']);
        $this->assertStringContainsString('<base href="/admin/jobs/">', $page->body);
        $this->assertStringContainsString('<title>Jobs &amp; more</title>', $page->body);
        $this->assertStringContainsString('data-csrf-token="abc&quot;def"', $page->body);
        $this->assertStringContainsString('data-home-url="/"', $page->body);
        $this->assertStringNotContainsString('data-home-label', $page->body);
        $this->assertStringNotContainsString('<script>', $page->body, 'No inline scripts');
        $this->assertSame(200, $dashboard->handle(new HttpRequest('GET', '', base: '/admin/jobs'))->status);

        $asset = $dashboard->handle(new HttpRequest('GET', '/assets/jobs-ui/boot.js'));
        $this->assertSame([200, 'text/javascript; charset=utf-8', 'export {};'], [$asset->status, $asset->headers['Content-Type'], $asset->body]);
        $cached = $dashboard->handle(new HttpRequest('GET', '/assets/jobs-ui/boot.js', [], '', ['If-None-Match' => $asset->headers['ETag']]));
        $this->assertSame([304, ''], [$cached->status, $cached->body]);

        $this->assertSame(404, $dashboard->handle(new HttpRequest('GET', '/assets/../secret.js'))->status, 'No way out of the assets');
        $this->assertSame(404, $dashboard->handle(new HttpRequest('GET', '/assets/jobs-ui/notes.txt'))->status, 'Only known types');
        $this->assertSame(404, $dashboard->handle(new HttpRequest('GET', '/assets/jobs-ui/missing.js'))->status);
        $this->assertSame(404, $dashboard->handle(new HttpRequest('GET', '/elsewhere'))->status);
        $this->assertSame(405, $dashboard->handle(new HttpRequest('POST', '/'))->status);

        $this->assertSame(['feeds', 'stops'], array_column($this->data($dashboard->handle(new HttpRequest('GET', '/api/jobs')))['jobs'], 'name'));
        $this->assertSame(202, $dashboard->handle($this->post('/api/jobs/feeds/run'), true)->status);
    }

    public function testRequestFromGlobals(): void
    {
        $server = $_SERVER;
        $get = $_GET;

        try {
            $_SERVER['REQUEST_METHOD'] = 'get';
            $_SERVER['REQUEST_URI'] = '/admin/jobs/api/jobs/feeds/runs?limit=5';
            $_SERVER['HTTP_IF_NONE_MATCH'] = '"x"';
            $_GET = ['limit' => '5'];

            $request = HttpRequest::fromGlobals('/admin/jobs/');

            $this->assertSame(['GET', '/api/jobs/feeds/runs', '/admin/jobs'], [$request->method, $request->path, $request->base]);
            $this->assertSame('"x"', $request->header('If-None-Match'));
            $this->assertSame(['limit' => '5'], $request->query);
        } finally {
            $_SERVER = $server;
            $_GET = $get;
        }
    }

    public function testProcessStarterReturnsBeforeTheRunEnds(): void
    {
        $script = $this->directory . '/record.php';
        file_put_contents($script, '<?php usleep(400000); file_put_contents(getenv("PULP_TEST_OUT"), json_encode(array_slice($argv, 1)));');
        $out = $this->directory . '/argv.json';

        $starter = new ProcessRunStarter([PHP_BINARY, $script], $this->directory, ['PULP_TEST_OUT' => $out], $this->directory . '/start.log');
        $before = microtime(true);
        $starter->start('feeds', ['since' => 'two words']);

        $this->assertLessThan(0.3, microtime(true) - $before, 'start() does not wait for the run');
        $this->assertFileDoesNotExist($out);
        $this->assertTrue($this->waitFor(static fn(): bool => is_file($out)), 'The detached process finishes');
        $this->assertSame(['feeds', '--quiet', '--manual', '--option=since=two words'], json_decode((string) file_get_contents($out), true));
    }

    public function testStartsRunsUnderOpenBasedir(): void
    {
        // Web servers often limit PHP to the application's directory; /dev/null is outside.
        $script = $this->directory . '/record.php';
        file_put_contents($script, '<?php file_put_contents(__DIR__ . "/out.json", json_encode(array_slice($argv, 1)));');
        $root = dirname(__DIR__, 3);
        $starter = sprintf(
            'require %s; (new %s(%s, %s, null, %s))->start("feeds"); echo "started";',
            var_export($root . '/vendor/autoload.php', true),
            ProcessRunStarter::class,
            var_export([PHP_BINARY, $script], true),
            var_export($this->directory, true),
            var_export($this->directory . '/start.log', true),
        );

        exec(sprintf(
            '%s -d open_basedir=%s -r %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . PATH_SEPARATOR . $this->directory),
            escapeshellarg($starter),
        ), $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame(['started'], $output);
        $this->assertTrue($this->waitFor(fn(): bool => is_file($this->directory . '/out.json')), 'The detached process runs');
    }

    public function testStandaloneDashboardRunsJobsInTheBackground(): void
    {
        mkdir($this->directory . '/pipelines');
        file_put_contents($this->directory . '/pipelines/feeds.php', '<?php echo "wrote 3 feeds\n";');
        file_put_contents($this->directory . '/jobs.json', json_encode(['jobs' => [
            ['name' => 'feeds', 'script' => 'pipelines/feeds.php', 'calendar' => '*:0/5', 'description' => 'Feeds'],
        ]]));

        $dashboard = Standalone::dashboard(['PULP_JOBS_MANIFEST' => 'jobs.json', 'PULP_JOBS_PHP' => PHP_BINARY], $this->directory, ['title' => 'Pipelines']);

        $list = $this->data($dashboard->handle(new HttpRequest('GET', '/api/jobs')));
        $this->assertSame(['feeds'], array_column($list['jobs'], 'name'));
        $this->assertStringContainsString('<title>Pipelines</title>', $dashboard->handle(new HttpRequest('GET', '/'))->body);
        $this->assertSame(200, $dashboard->handle(new HttpRequest('GET', '/assets/jobs-ui/boot.js'))->status, 'The package ships the built interface');

        $this->assertSame(202, $dashboard->handle($this->post('/api/jobs/feeds/run'), true)->status);

        $store = new FileJobStore($this->directory . '/.pulp-jobs');
        $this->assertTrue(
            $this->waitFor(static fn(): bool => $store->lastRun('feeds')?->status === RunStatus::Succeeded),
            'The run finishes: ' . @file_get_contents($this->directory . '/.pulp-jobs/run-now.log'),
        );
        $this->assertSame(Trigger::Manual, $store->lastRun('feeds')?->trigger, 'Recorded as started by a person');
        $this->assertSame('[info] wrote 3 feeds', $store->lastRun('feeds')?->output);
    }

    public function testStandaloneSchedulesFollowTheConfiguredTimeZone(): void
    {
        file_put_contents($this->directory . '/jobs.json', json_encode(['jobs' => [
            ['name' => 'nightly', 'script' => 'nightly.php', 'calendar' => '03:10'],
        ]]));
        $environment = ['PULP_JOBS_MANIFEST' => 'jobs.json', 'PULP_JOBS_TIMEZONE' => 'Pacific/Auckland'];

        $list = $this->data(Standalone::dashboard($environment, $this->directory)->handle(new HttpRequest('GET', '/api/jobs')));

        $this->assertSame('Pacific/Auckland', $list['timezone']);
        $this->assertMatchesRegularExpression('/T03:10:00\+1[23]:00$/', $list['jobs'][0]['nextRun']);

        $this->expectException(InvalidArgumentException::class);
        Standalone::dashboard(['PULP_JOBS_TIMEZONE' => 'Mars/Olympus'] + $environment, $this->directory);
    }

    private function waitFor(Closure $condition, float $seconds = 10.0): bool
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            if ($condition()) {
                return true;
            }

            usleep(50000);
        }

        return $condition();
    }
}
