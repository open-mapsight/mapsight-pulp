<?php

declare(strict_types=1);

require_once __DIR__ . '/PulpMonitorTestCase.php';

use OpenMapsight\pulpmonitor\Check\FileAgeCheck;
use OpenMapsight\pulpmonitor\Check\GeoJsonFileCheck;
use OpenMapsight\pulpmonitor\Check\HttpCheck;
use OpenMapsight\pulpmonitor\Check\TimestampSource;
use OpenMapsight\pulpmonitor\Format;

final class PulpMonitorChecksTest extends PulpMonitorTestCase
{
    public function testGeoJsonCountsFeaturesOfAllFilesAndTakesTheOldestModificationTime(): void
    {
        $a = $this->writeGeoJson('a.geojson', 3, [], 1_800_000_000);
        $b = $this->writeGeoJson('b.geojson', 2, [], 1_800_000_600);

        $observation = (new GeoJsonFileCheck([$a, $b]))->observe();

        $this->assertNull($observation->failure);
        $this->assertSame(5, $observation->features);
        $this->assertSame(1_800_000_000, $observation->timestamp?->getTimestamp());
        $this->assertSame(['files' => 2], $observation->details);
    }

    public function testGeoJsonReadsTheTimestampFromAMember(): void
    {
        $path = $this->writeGeoJson('a.geojson', 1, ['buildTimestamp' => '2027-01-15T08:00:00+00:00', 'metadata' => ['updated' => 1_800_000_000]]);

        $this->assertSame('2027-01-15T08:00:00+00:00', (new GeoJsonFileCheck([$path], TimestampSource::parse('member:buildTimestamp')))->observe()->timestamp?->format(DATE_RFC3339));
        $this->assertSame(1_800_000_000, (new GeoJsonFileCheck([$path], TimestampSource::member('metadata.updated')))->observe()->timestamp?->getTimestamp());
        $this->assertSame('a.geojson has no timestamp (member:missing).', (new GeoJsonFileCheck([$path], TimestampSource::member('missing')))->observe()->failure);
    }

    public function testGeoJsonIgnoresRelativeAndMillisecondTimestampsInMembers(): void
    {
        foreach (['now', '2027-01-15 +10 years', 1_800_000_000_000, '1800000000000', '99999999999999999999', -1] as $bad) {
            $path = $this->writeGeoJson('a.geojson', 1, ['buildTimestamp' => $bad]);

            $this->assertSame(
                'a.geojson has no timestamp (member:buildTimestamp).',
                (new GeoJsonFileCheck([$path], TimestampSource::member('buildTimestamp')))->observe()->failure,
                'Expected member timestamp to be rejected: ' . var_export($bad, true),
            );
        }
    }

    public function testGeoJsonAcceptsAByteOrderMark(): void
    {
        $path = $this->directory . '/bom.geojson';
        file_put_contents($path, "\u{FEFF}" . '{"type":"FeatureCollection","features":[]}');

        $observation = (new GeoJsonFileCheck([$path]))->observe();

        $this->assertNull($observation->failure);
        $this->assertSame(0, $observation->features);
    }

    public function testGeoJsonFailures(): void
    {
        $missing = $this->directory . '/missing.geojson';
        $broken = $this->directory . '/broken.geojson';
        file_put_contents($broken, '{"type": "FeatureCollection", "features": [');
        $other = $this->directory . '/other.geojson';
        file_put_contents($other, '{"type": "Feature", "geometry": null, "properties": {}}');
        $good = $this->writeGeoJson('good.geojson', 1);

        $this->assertSame('missing.geojson is missing or cannot be read.', (new GeoJsonFileCheck([$good, $missing]))->observe()->failure);
        $this->assertStringStartsWith('broken.geojson is not valid JSON: ', (string) (new GeoJsonFileCheck([$broken]))->observe()->failure);
        $this->assertSame('other.geojson is not a GeoJSON FeatureCollection.', (new GeoJsonFileCheck([$other]))->observe()->failure);
    }

    public function testFileAgeTakesTheOldestFile(): void
    {
        file_put_contents($this->directory . '/a.json', '12345');
        touch($this->directory . '/a.json', 1_800_000_300);
        file_put_contents($this->directory . '/b.json', '123');
        touch($this->directory . '/b.json', 1_800_000_100);

        $observation = (new FileAgeCheck([$this->directory . '/a.json', $this->directory . '/b.json']))->observe();

        $this->assertSame(1_800_000_100, $observation->timestamp?->getTimestamp());
        $this->assertNull($observation->features);
        $this->assertSame(['files' => 2, 'bytes' => 8], $observation->details);
        $this->assertSame('c.json is missing.', (new FileAgeCheck([$this->directory . '/c.json']))->observe()->failure);
    }

    public function testHttpChecksTheStatusAndLastModified(): void
    {
        $requests = [];
        $fetch = static function (string $method, string $url, array $headers, float $timeout) use (&$requests): array {
            $requests[] = [$method, $url, $headers, $timeout];

            return ['status' => 200, 'headers' => ['last-modified' => 'Fri, 15 Jan 2027 08:00:00 GMT']];
        };

        $check = new HttpCheck('https://data.example.org/feed.json', 'HEAD', [200], ['Accept' => 'application/json'], 3.0, true, $fetch);
        $observation = $check->observe();

        $this->assertNull($observation->failure);
        $this->assertSame('2027-01-15T08:00:00+00:00', $observation->timestamp?->format(DATE_RFC3339));
        $this->assertSame(200, $observation->details['status']);
        $this->assertSame([['HEAD', 'https://data.example.org/feed.json', ['Accept' => 'application/json'], 3.0]], $requests);
        $this->assertTrue($check->hasTimestamp());
        $this->assertFalse((new HttpCheck('https://data.example.org/'))->hasTimestamp());
    }

    public function testHttpFailures(): void
    {
        $status = static fn(int $status, array $headers = []): Closure => static fn(): array => ['status' => $status, 'headers' => $headers];

        $this->assertSame('data.example.org answered with HTTP 503.', (new HttpCheck('https://data.example.org/x', fetch: $status(503)))->observe()->failure);
        $this->assertNull((new HttpCheck('https://data.example.org/x', expectStatus: [204], fetch: $status(204)))->observe()->failure);
        $this->assertSame('data.example.org sent no valid Last-Modified header.', (new HttpCheck('https://data.example.org/x', lastModified: true, fetch: $status(200)))->observe()->failure);
        $this->assertSame('data.example.org sent no valid Last-Modified header.', (new HttpCheck('https://data.example.org/x', lastModified: true, fetch: $status(200, ['last-modified' => 'yesterday'])))->observe()->failure);

        $offline = new HttpCheck('https://data.example.org/x', fetch: static fn(): never => throw new RuntimeException('connection refused'));
        $this->assertSame('No response from data.example.org: connection refused', $offline->observe()->failure);
    }

    public function testHttpParsesWrapperHeadersAcrossRedirects(): void
    {
        $parsed = HttpCheck::parseResponseHeaders([
            'HTTP/1.1 301 Moved Permanently',
            'Location: https://data.example.org/final',
            'Last-Modified: Mon, 01 Jan 2024 00:00:00 GMT',
            'HTTP/1.1 200 OK',
            'Content-Type: application/json',
            'Last-Modified: Fri, 15 Jan 2027 08:00:00 GMT',
        ]);

        $this->assertSame(200, $parsed['status']);
        $this->assertSame([
            'content-type' => 'application/json',
            'last-modified' => 'Fri, 15 Jan 2027 08:00:00 GMT',
        ], $parsed['headers']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('the response had no status line');
        HttpCheck::parseResponseHeaders(['X-Only-Header: yes']);
    }

    public function testHttpRejectsMalformedUrlsAndHeaders(): void
    {
        foreach ([
            static fn(): HttpCheck => new HttpCheck('https://'),
            static fn(): HttpCheck => new HttpCheck("https://data.example.org/\r\nX-Injected: 1"),
            static fn(): HttpCheck => new HttpCheck('https://data.example.org/', headers: ['Bad Header' => '1']),
            static fn(): HttpCheck => new HttpCheck('https://data.example.org/', headers: ['Accept' => "text/plain\r\nX-Injected: 1"]),
        ] as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFormatsDurations(): void
    {
        $this->assertSame('0s', Format::duration(0));
        $this->assertSame('45s', Format::duration(45));
        $this->assertSame('1m 30s', Format::duration(90));
        $this->assertSame('1h', Format::duration(3605));
        $this->assertSame('3h 5m', Format::duration(3 * 3600 + 5 * 60 + 9));
        $this->assertSame('2d 4h', Format::duration(2 * 86400 + 4 * 3600 + 120));
    }
}
