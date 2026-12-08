<?php

declare(strict_types=1);

require_once __DIR__ . '/PulpMonitorTestCase.php';

use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpmonitor\AlertRule;
use OpenMapsight\pulpmonitor\Check\FileAgeCheck;
use OpenMapsight\pulpmonitor\Check\GeoJsonFileCheck;
use OpenMapsight\pulpmonitor\Check\HttpCheck;
use OpenMapsight\pulpmonitor\Exception\InvalidFeedDefinition;
use OpenMapsight\pulpmonitor\FeedDefinition;
use OpenMapsight\pulpmonitor\FeedRegistry;
use OpenMapsight\pulpmonitor\Status;
use PHPUnit\Framework\Attributes\DataProvider;

final class PulpMonitorManifestTest extends PulpMonitorTestCase
{
    public function testReadsFeedsNextToJobs(): void
    {
        $manifest = $this->directory . '/pulp-jobs.json';
        file_put_contents($manifest, json_encode([
            'jobs' => [
                ['name' => 'parking', 'script' => 'pipelines/parking.php', 'calendar' => '*:0/5'],
            ],
            'feeds' => [
                [
                    'name' => 'example-parking',
                    'title' => 'Parking',
                    'description' => 'Free spaces in car parks',
                    'job' => 'parking',
                    'public' => true,
                    'check' => ['type' => 'geojson', 'files' => ['public/parking.geojson', '/srv/feeds/parking-extra.geojson'], 'timestamp' => 'member:buildTimestamp'],
                    'warningAge' => '15m',
                    'errorAge' => '1h',
                    'minFeatures' => 1,
                    'alert' => ['after' => 3, 'on' => 'warning', 'recipients' => ['ops@example.org']],
                ],
                ['name' => 'example-tiles', 'check' => ['type' => 'file', 'files' => 'tiles/index.json'], 'errorAge' => 86400, 'alert' => false],
                ['name' => 'example-api', 'check' => ['type' => 'http', 'url' => 'https://data.example.org/health', 'status' => [200, 204], 'timeout' => '5s']],
            ],
        ], JSON_THROW_ON_ERROR));

        $feeds = FeedRegistry::fromManifest($manifest, '/srv/app', JobRegistry::fromManifest($manifest));

        $this->assertSame(['example-parking', 'example-tiles', 'example-api'], array_keys($feeds->all()));

        $parking = $feeds->get('example-parking');
        $this->assertSame('Parking', $parking->label());
        $this->assertSame('parking', $parking->job);
        $this->assertTrue($parking->public);
        $this->assertSame(900, $parking->warningAge);
        $this->assertSame(3600, $parking->errorAge);
        $this->assertSame(1, $parking->minFeatures);
        $this->assertSame(3, $parking->alert->after);
        $this->assertSame(Status::Warning, $parking->alert->on);
        $this->assertSame(['ops@example.org'], $parking->alert->recipients);
        $this->assertInstanceOf(GeoJsonFileCheck::class, $parking->check);
        $this->assertSame(['/srv/app/public/parking.geojson', '/srv/feeds/parking-extra.geojson'], $parking->check->files);
        $this->assertSame('member:buildTimestamp', $parking->check->timestamp->describe());
        $this->assertSame(['example-parking' => $parking], $feeds->forJob('parking'));

        $tiles = $feeds->get('example-tiles');
        $this->assertInstanceOf(FileAgeCheck::class, $tiles->check);
        $this->assertSame(['/srv/app/tiles/index.json'], $tiles->check->files);
        $this->assertFalse($tiles->alert->enabled);
        $this->assertFalse($tiles->public);
        $this->assertSame('example-tiles', $tiles->label());

        $api = $feeds->get('example-api');
        $this->assertInstanceOf(HttpCheck::class, $api->check);
        $this->assertSame([200, 204], $api->check->expectStatus);
        $this->assertSame(5.0, $api->check->timeout);
        $this->assertEquals(new AlertRule(), $api->alert);
    }

    public function testAManifestWithoutFeedsHasNone(): void
    {
        file_put_contents($this->directory . '/m.json', '{"jobs": []}');

        $this->assertCount(0, FeedRegistry::fromManifest($this->directory . '/m.json'));
    }

    public function testRejectsNonObjectManifest(): void
    {
        $manifest = $this->directory . '/list.json';
        file_put_contents($manifest, '[{"name": "example"}]');

        $this->expectException(InvalidFeedDefinition::class);
        $this->expectExceptionMessage('must be a JSON object');
        FeedRegistry::fromManifest($manifest);
    }

    public function testRejectsFeedsOfUnknownJobs(): void
    {
        $manifest = $this->directory . '/m.json';
        file_put_contents($manifest, json_encode([
            'jobs' => [['name' => 'parking', 'script' => 'parking.php']],
            'feeds' => [['name' => 'example', 'job' => 'roadworks', 'check' => ['type' => 'file', 'files' => 'a.json']]],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(InvalidFeedDefinition::class);
        $this->expectExceptionMessage('Feed "example" names the job "roadworks", which is not defined.');
        FeedRegistry::fromManifest($manifest, null, JobRegistry::fromManifest($manifest));
    }

    public function testRejectsDuplicateFeeds(): void
    {
        $manifest = $this->directory . '/m.json';
        file_put_contents($manifest, json_encode(['feeds' => [
            ['name' => 'example', 'check' => ['type' => 'file', 'files' => 'a.json']],
            ['name' => 'example', 'check' => ['type' => 'file', 'files' => 'b.json']],
        ]], JSON_THROW_ON_ERROR));

        $this->expectExceptionMessage('A feed named "example" is already registered.');
        FeedRegistry::fromManifest($manifest);
    }

    /**
     * @param array<string, mixed> $spec
     */
    #[DataProvider('invalidFeeds')]
    public function testRejectsInvalidFeeds(array $spec, string $message): void
    {
        $this->expectException(InvalidFeedDefinition::class);
        $this->expectExceptionMessage($message);
        FeedDefinition::fromArray($spec, '/srv/app');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidFeeds(): iterable
    {
        $file = ['type' => 'file', 'files' => 'a.json'];
        $geojson = ['type' => 'geojson', 'files' => 'a.geojson'];

        yield 'unknown key' => [['name' => 'a', 'check' => $file, 'maxAge' => '1h'], 'Feed "a" has unknown keys: maxAge.'];
        yield 'bad name' => [['name' => 'a feed', 'check' => $file], '"a feed" is not a valid feed name'];
        yield 'no check' => [['name' => 'a'], 'Feed "a": "check" must be an object with a "type".'];
        yield 'unknown check type' => [['name' => 'a', 'check' => ['type' => 'ftp']], '"ftp" is not a check type'];
        yield 'unknown check key' => [['name' => 'a', 'check' => $file + ['timestamp' => 'mtime']], 'the file check has unknown keys: timestamp.'];
        yield 'no files' => [['name' => 'a', 'check' => ['type' => 'geojson', 'files' => []]], '"files" must be a path or a list of paths.'];
        yield 'bad timestamp' => [['name' => 'a', 'check' => $geojson + ['timestamp' => 'ctime']], '"ctime" is not a timestamp source'];
        yield 'warning after error' => [['name' => 'a', 'check' => $file, 'warningAge' => '2h', 'errorAge' => '1h'], 'with "warningAge" below "errorAge"'];
        yield 'bad duration' => [['name' => 'a', 'check' => $file, 'errorAge' => 'soon'], '"soon" is not a duration'];
        yield 'minFeatures without counts' => [['name' => 'a', 'check' => $file, 'minFeatures' => 1], '"minFeatures" needs a check that counts features'];
        yield 'age without timestamp' => [['name' => 'a', 'check' => ['type' => 'http', 'url' => 'https://data.example.org/'], 'errorAge' => '1h'], 'its check reports no timestamp'];
        yield 'http url' => [['name' => 'a', 'check' => ['type' => 'http', 'url' => 'ftp://data.example.org/']], 'is not an http or https URL'];
        yield 'http url without host' => [['name' => 'a', 'check' => ['type' => 'http', 'url' => 'https://']], 'is not an http or https URL'];
        yield 'http method' => [['name' => 'a', 'check' => ['type' => 'http', 'url' => 'https://data.example.org/', 'method' => 'POST']], 'An HTTP check uses GET or HEAD.'];
        yield 'http headers list' => [['name' => 'a', 'check' => ['type' => 'http', 'url' => 'https://data.example.org/', 'headers' => ['Accept: application/json']]], '"headers" an object of strings'];
        yield 'http header newline' => [['name' => 'a', 'check' => ['type' => 'http', 'url' => 'https://data.example.org/', 'headers' => ['Accept' => "text/plain\r\nX-Bad: 1"]]], 'is not a valid HTTP header'];
        yield 'alert key' => [['name' => 'a', 'check' => $file, 'alert' => ['afterChecks' => 3]], '"alert" has unknown keys: afterChecks.'];
        yield 'alert on ok' => [['name' => 'a', 'check' => $file, 'alert' => ['on' => 'ok']], 'An alert is raised on "warning" or "error"'];
        yield 'alert after' => [['name' => 'a', 'check' => $file, 'alert' => ['after' => 0]], 'at least one failed sample'];
        yield 'alert recipient' => [['name' => 'a', 'check' => $file, 'alert' => ['recipients' => ['ops']]], '"ops" is not a mail address.'];
        yield 'not a check class' => [['name' => 'a', 'check' => ['type' => 'class', 'class' => stdClass::class]], '"stdClass" is not a class that implements'];
        yield 'public type' => [['name' => 'a', 'check' => $file, 'public' => 'yes'], '"public" true or false'];
    }

    public function testBuildsCustomChecks(): void
    {
        $feed = FeedDefinition::fromArray(['name' => 'queue', 'check' => ['type' => 'class', 'class' => PulpMonitorTestCheck::class, 'options' => ['queue' => 'imports']], 'minFeatures' => 0]);

        $this->assertInstanceOf(PulpMonitorTestCheck::class, $feed->check);
        $this->assertSame(['queue' => 'imports'], $feed->check->options);

        $built = [];
        $feed = FeedDefinition::fromArray(
            ['name' => 'queue', 'check' => ['type' => 'class', 'class' => PulpMonitorTestCheck::class]],
            '',
            static function (string $class, array $options) use (&$built): PulpMonitorTestCheck {
                $built[] = $class;

                return new PulpMonitorTestCheck(['from' => 'container']);
            },
        );

        $this->assertSame([PulpMonitorTestCheck::class], $built);
        $this->assertInstanceOf(PulpMonitorTestCheck::class, $feed->check);
        $this->assertSame(['from' => 'container'], $feed->check->options);
    }
}
