<?php

declare(strict_types=1);

require_once __DIR__ . '/PulpMonitorTestCase.php';

use OpenMapsight\pulpjobs\Http\HttpRequest;
use OpenMapsight\pulpmonitor\AlertState;
use OpenMapsight\pulpmonitor\FeedDefinition;
use OpenMapsight\pulpmonitor\FeedRegistry;
use OpenMapsight\pulpmonitor\Http\StatusData;
use OpenMapsight\pulpmonitor\Http\StatusPage;
use OpenMapsight\pulpmonitor\Sample;
use OpenMapsight\pulpmonitor\Status;
use OpenMapsight\pulpmonitor\Store\InMemoryMonitorStore;

final class PulpMonitorStatusTest extends PulpMonitorTestCase
{
    private FeedRegistry $feeds;

    private InMemoryMonitorStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->feeds = new FeedRegistry([
            new FeedDefinition('example-parking', new PulpMonitorTestCheck(), title: 'Parking <spaces>', description: 'Free spaces in car parks', job: 'parking', public: true, errorAge: 3600),
            new FeedDefinition('example-roadworks', new PulpMonitorTestCheck(), title: 'Roadworks', public: true),
            new FeedDefinition('internal-import', new PulpMonitorTestCheck(), job: 'import'),
        ]);
        $this->store = new InMemoryMonitorStore();
        foreach (['09:50', '09:55', '10:00'] as $index => $time) {
            $at = self::time('2027-01-15T' . $time . ':00+00:00');
            $this->store->record($at, [
                'example-parking' => new Sample('example-parking', $at, $index === 1 ? Status::Error : Status::Ok, self::time('2027-01-15T09:45:00+00:00'), 1234),
                'example-roadworks' => new Sample('example-roadworks', $at, Status::Warning, $at, 7, 'Last updated 20m ago; the limit is 15m.'),
                'internal-import' => new Sample('internal-import', $at, Status::Error, null, null, '/srv/private/import.json is missing.'),
            ], [
                'example-parking' => new AlertState(),
                'example-roadworks' => new AlertState(),
                'internal-import' => new AlertState($index + 1, self::time('2027-01-15T09:50:00+00:00'), true),
            ]);
        }
    }

    private function data(string $now = '2027-01-15T10:02:00+00:00'): StatusData
    {
        return new StatusData($this->feeds, $this->store, 900, 86400, static fn(): DateTimeImmutable => self::time($now));
    }

    public function testPublicDataHasOnlyPublicFeedsAndNoOperatorDetails(): void
    {
        $data = $this->data()->build(true);

        $this->assertSame('warning', $data['status']);
        $this->assertFalse($data['monitor']['stalled']);
        $this->assertSame(['example-parking', 'example-roadworks'], array_column($data['feeds'], 'name'));
        $parking = $data['feeds'][0];
        $this->assertSame('ok', $parking['status']);
        $this->assertSame(1020, $parking['age']);
        $this->assertSame(1234, $parking['features']);
        $this->assertSame(['ok' => 2, 'warning' => 0, 'error' => 1], $parking['history']['counts']);
        $this->assertCount(3, $parking['history']['samples']);
        $this->assertArrayNotHasKey('message', $parking);
        $this->assertArrayNotHasKey('job', $parking);
        $this->assertStringNotContainsString('/srv/private', (string) json_encode($data));
    }

    public function testOperatorDataHasEverything(): void
    {
        $data = $this->data()->build(false);

        $this->assertSame('error', $data['status']);
        $import = $data['feeds'][2];
        $this->assertSame('internal-import', $import['name']);
        $this->assertSame('/srv/private/import.json is missing.', $import['message']);
        $this->assertSame('import', $import['job']);
        $this->assertSame(3, $import['failures']);
        $this->assertSame('2027-01-15T09:50:00+00:00', $import['failingSince']);
        $this->assertTrue($import['alerting']);
        $this->assertFalse($import['public']);
        $this->assertSame(['warningAge' => null, 'errorAge' => 3600, 'minFeatures' => null], $data['feeds'][0]['limits']);
    }

    public function testAStoppedMonitorMakesTheStatusStalled(): void
    {
        $data = $this->data('2027-01-15T10:30:00+00:00')->build(true);

        $this->assertSame('stalled', $data['status']);
        $this->assertTrue($data['monitor']['stalled']);

        $empty = (new StatusData($this->feeds, new InMemoryMonitorStore()))->build(true);
        $this->assertSame('stalled', $empty['status']);
        $this->assertSame('unknown', $empty['feeds'][0]['status']);
    }

    public function testFeedsWithoutSamplesMakeTheStatusUnknown(): void
    {
        // Adding an unchecked feed must not hide an active warning or error.
        $this->feeds->add(new FeedDefinition('example-new', new PulpMonitorTestCheck(), public: true));
        $this->assertSame('warning', $this->data()->build(true)['status']);

        $allOk = new InMemoryMonitorStore();
        $at = self::time('2027-01-15T10:00:00+00:00');
        $allOk->record($at, [
            'example-parking' => new Sample('example-parking', $at, Status::Ok, $at, 10),
            'example-roadworks' => new Sample('example-roadworks', $at, Status::Ok, $at, 5),
        ], [
            'example-parking' => new AlertState(),
            'example-roadworks' => new AlertState(),
        ]);

        $status = (new StatusData($this->feeds, $allOk, 900, 86400, static fn(): DateTimeImmutable => self::time('2027-01-15T10:02:00+00:00')))->build(true);
        $this->assertSame('unknown', $status['status']);
    }

    public function testHistoryBarAnchorsToGeneratedAtWhenStalled(): void
    {
        $store = new InMemoryMonitorStore();
        $at = self::time('2027-01-15T00:10:00+00:00');
        $store->record($at, [
            'example-parking' => new Sample('example-parking', $at, Status::Ok, $at, 10),
        ], [
            'example-parking' => new AlertState(),
        ]);

        // Twelve hours later the last sample belongs in the middle of the 24h bar, not at the right edge.
        $data = new StatusData(
            new FeedRegistry([new FeedDefinition('example-parking', new PulpMonitorTestCheck(), public: true)]),
            $store,
            900,
            86400,
            static fn(): DateTimeImmutable => self::time('2027-01-15T12:10:00+00:00'),
        );
        $body = (new StatusPage($data))->handle(new HttpRequest('GET', '/'))->body;

        $this->assertStringContainsString('<rect class="ok" x="24" y="0" width="0.8" height="1"/>', $body);
        $this->assertStringContainsString('<rect class="none" x="47" y="0" width="0.8" height="1"/>', $body);
    }

    public function testDisplaysAllTimesInConfiguredTimezone(): void
    {
        $berlin = new DateTimeZone('Europe/Berlin');
        $data = new StatusData($this->feeds, $this->store, 900, 86400, static fn(): DateTimeImmutable => self::time('2027-01-15T10:02:00+00:00'), $berlin);

        $json = $data->build(true);
        $this->assertSame('2027-01-15T11:02:00+01:00', $json['generatedAt']);
        $this->assertSame('2027-01-15T11:00:00+01:00', $json['monitor']['lastRun']);
        $this->assertSame('2027-01-15T10:45:00+01:00', $json['feeds'][0]['updatedAt']);

        $body = (new StatusPage($data))->handle(new HttpRequest('GET', '/'))->body;
        $this->assertStringContainsString('2027-01-15 11:00 CET', $body);
        $this->assertStringContainsString('title="2027-01-15 10:45 CET"', $body);
        $this->assertStringNotContainsString('GMT+', $body);
    }

    public function testRejectsNonPositiveStaleAfterOrWindow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new StatusData($this->feeds, $this->store, 0);
    }

    public function testServesTheStatusPageWithoutScripts(): void
    {
        $page = new StatusPage($this->data(), ['title' => 'Open data status', 'intro' => 'Feeds of the example city.']);
        $response = $page->handle(new HttpRequest('GET', '', base: '/status'));

        $this->assertSame(200, $response->status);
        $this->assertSame('text/html; charset=utf-8', $response->headers['Content-Type']);
        $this->assertMatchesRegularExpression("/^default-src 'none'; style-src 'sha256-[A-Za-z0-9+\\/]+=*'; /", $response->headers['Content-Security-Policy']);
        $this->assertStringNotContainsString('<script', $response->body);
        $this->assertStringContainsString('<title>Open data status</title>', $response->body);
        $this->assertStringContainsString('<p>Feeds of the example city.</p>', $response->body);
        $this->assertStringContainsString('Some data is delayed.', $response->body);
        $this->assertStringContainsString('<h2>Parking &lt;spaces&gt;</h2>', $response->body);
        $this->assertStringContainsString('<span class="badge badge--warning">Delayed</span>', $response->body);
        $this->assertStringContainsString('17m ago', $response->body);
        $this->assertStringContainsString('1 234', $response->body);
        $this->assertStringContainsString('Last 24 h: 66.7% up to date', $response->body);
        $this->assertStringContainsString('<a href="/status/status.json">JSON</a>', $response->body);
        $this->assertStringNotContainsString('internal-import', $response->body);
        $this->assertStringNotContainsString('limit is', $response->body);

        preg_match('/<style>(.*)<\/style>/s', $response->body, $style);
        $this->assertStringContainsString(base64_encode(hash('sha256', $style[1], true)), $response->headers['Content-Security-Policy']);
    }

    public function testSpeaksGerman(): void
    {
        $body = (new StatusPage($this->data('2027-01-15T10:30:00+00:00'), ['lang' => 'de']))->handle(new HttpRequest('GET', '/'))->body;

        $this->assertStringContainsString('<html lang="de">', $body);
        $this->assertStringContainsString('<title>Datenstatus</title>', $body);
        $this->assertStringContainsString('Die Prüfung lief zuletzt vor 30m; dieser Stand ist eventuell veraltet.', $body);
        $this->assertStringContainsString('Letzte 24 h: 66.7 % aktuell', $body);
    }

    public function testServesJsonAndRejectsOtherRequests(): void
    {
        $page = new StatusPage($this->data());

        $json = $page->handle(new HttpRequest('GET', '/status.json'));
        $this->assertSame(200, $json->status);
        $this->assertSame('*', $json->headers['Access-Control-Allow-Origin']);
        $this->assertSame(['example-parking', 'example-roadworks'], array_column(json_decode($json->body, true, 16, JSON_THROW_ON_ERROR)['feeds'], 'name'));

        $head = $page->handle(new HttpRequest('HEAD', '/status.json'));
        $this->assertSame(200, $head->status);
        $this->assertSame('', $head->body);

        $this->assertSame(404, $page->handle(new HttpRequest('GET', '/api/jobs'))->status);
        $this->assertSame(405, $page->handle(new HttpRequest('POST', '/'))->status);

        $this->expectExceptionMessage('The status page speaks "en" and "de", not "fr".');
        new StatusPage($this->data(), ['lang' => 'fr']);
    }
}
