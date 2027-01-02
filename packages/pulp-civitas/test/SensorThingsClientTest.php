<?php

declare(strict_types=1);

namespace OpenMapsight\pulpcivitas\dev\test;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\PulpCivitas;
use OpenMapsight\pulpcivitas\SensorThingsClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SensorThingsClientTest extends TestCase
{
    private const BASE = 'https://data.example.test/v1/datasets/sample/sensorthings';

    public function testReadsProtectedPagesWithoutChangingMeasurementValues(): void
    {
        $history = [];
        $client = $this->client([
            $this->page([
                ['@iot.id' => 1, 'result' => 0, 'phenomenonTime' => '2026-01-01T00:00:00Z/2026-01-01T01:00:00Z'],
            ], '?$skip=1'),
            $this->page([['@iot.id' => 2, 'result' => 1.25]]),
        ], $history);

        $rows = $client->observations(5, 7, ['$orderby' => 'phenomenonTime asc', '$top' => 1]);

        self::assertSame(0, $rows[0]['result']);
        self::assertSame('2026-01-01T00:00:00Z/2026-01-01T01:00:00Z', $rows[0]['phenomenonTime']);
        self::assertSame(1.25, $rows[1]['result']);
        self::assertCount(2, $history);
        self::assertSame('/v1/datasets/sample/sensorthings/Things(5)/Datastreams(7)/Observations', $history[0]['request']->getUri()->getPath());
        self::assertSame('Bearer test-only-token', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertFalse($history[0]['options']['allow_redirects']);
        self::assertSame('$skip=1', $history[1]['request']->getUri()->getQuery());
    }

    #[DataProvider('safeLinks')]
    public function testResolvesPagingWithinTheDataset(string $link): void
    {
        $history = [];
        $client = $this->client([$this->page([['@iot.id' => 1]], $link), $this->page([['@iot.id' => 2]])], $history);
        self::assertCount(2, $client->things());
        self::assertSame(self::BASE . '/Things?$skip=1', (string) $history[1]['request']->getUri());
    }

    public static function safeLinks(): array
    {
        return [
            ['?$skip=1'],
            ['Things?$skip=1'],
            ['/v1/datasets/sample/sensorthings/Things?$skip=1'],
            [self::BASE . '/Things?$skip=1'],
        ];
    }

    #[DataProvider('unsafeLinks')]
    public function testRejectsUnsafePagingBeforeMakingAnotherRequest(string $link): void
    {
        $history = [];
        $client = $this->client([$this->page([['@iot.id' => 1]], $link)], $history);
        try {
            $client->things();
            self::fail('An unsafe page link must fail.');
        } catch (RuntimeException $error) {
            self::assertStringNotContainsString('test-only-token', $error->getMessage());
            self::assertCount(1, $history);
        }
    }

    public static function unsafeLinks(): array
    {
        return [
            ['https://other.example.test/Things'],
            ['//other.example.test/Things'],
            ['http://data.example.test/v1/datasets/sample/sensorthings/Things'],
            ['https://data.example.test:444/v1/datasets/sample/sensorthings/Things'],
            ['https://user:password@data.example.test/v1/datasets/sample/sensorthings/Things'],
            ['/v1/datasets/other/sensorthings/Things'],
            ['/v1/datasets/sample/sensorthings-other/Things'],
            ['../Things'],
            ['%2e%2e/Things'],
            ['%252e%252e/Things'],
            ['Things%2f..%2f..%2fadmin'],
            ['Things%5c..%5cadmin'],
            ["Things\nInjected: value"],
            ['Things#fragment'],
            ['\\other.example.test/Things'],
        ];
    }

    public function testNeverFollowsRedirects(): void
    {
        $history = [];
        $client = $this->client([new Response(302, ['Location' => 'https://other.example.test/'])], $history);
        $this->expectExceptionMessage('HTTP 302');
        try {
            $client->things();
        } finally {
            self::assertCount(1, $history);
        }
    }

    public function testTransportFailuresDoNotExposeRequestSecrets(): void
    {
        $history = [];
        $client = $this->client([new RuntimeException('transport failure: Bearer test-only-token')], $history);
        try {
            $client->things();
            self::fail('A transport failure must throw.');
        } catch (RuntimeException $error) {
            self::assertSame('SensorThings request failed.', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    public function testPulpDoesNotEmitAnyFileWhenALaterPageFails(): void
    {
        $history = [];
        $client = $this->client([$this->page([['@iot.id' => 1]], '?$skip=1'), new Response(503)], $history);
        $emitted = [];
        $pipeline = Pulp::start()
            ->pipe(PulpCivitas::srcSensorThings($client, 'Things', 'things.json'))
            ->pipe(Pulp::map(static function ($file) use (&$emitted) {
                $emitted[] = $file;

                return $file;
            }));
        try {
            $pipeline->run();
            self::fail('A failed page must fail the source.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('HTTP 503', $error->getMessage());
        }
        self::assertSame([], $emitted);
    }

    public function testPulpEmitsACompleteDecodedCollectionIncludingEmptyResults(): void
    {
        $history = [];
        $client = $this->client([$this->page([])], $history);
        $result = Pulp::start()->pipe(PulpCivitas::srcSensorThings($client, 'Things', 'empty.json'))->run();
        self::assertCount(1, $result);
        self::assertSame('empty.json', $result[0]->fileName);
        self::assertSame([], $result[0]->content);
    }

    #[DataProvider('malformedPages')]
    public function testRejectsMalformedCollections(string $body): void
    {
        $history = [];
        $client = $this->client([new Response(200, [], $body)], $history);
        $this->expectException(RuntimeException::class);
        $client->things();
    }

    public static function malformedPages(): array
    {
        return [
            ['invalid JSON'], ['[]'], ['{}'], ['{"value":null}'], ['{"value":{}}'],
            ['{"value":[1]}'], ['{"value":[[]]}'], ['{"value":[],"@iot.nextLink":0}'],
            ['{"value":[],"@iot.nextLink":""}'],
            ['{"value":[],"@iot.count":-1}'], ['{"value":[],"@iot.count":"0"}'],
            ['{"value":[{"Locations":[],"Locations@iot.nextLink":"Locations?$skip=1"}]}'],
        ];
    }

    public function testRejectsRepeatedLinks(): void
    {
        $history = [];
        $client = $this->client([$this->page([], 'Things')], $history);
        $this->expectExceptionMessage('repeated a link');
        $client->things();
    }

    public function testReportedCountIncludesOnlyTheInitialSkipOnce(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], '{"value":[{"@iot.id":2}],"@iot.count":3,"@iot.nextLink":"?$skip=2"}'),
            $this->page([['@iot.id' => 3]]),
            new Response(200, [], '{"value":[{"@iot.id":3}],"@iot.count":3}'),
            new Response(200, [], '{"value":[],"@iot.count":3}'),
        ], $history);

        self::assertCount(2, $client->things(['$skip' => 1, '$count' => true]));
        self::assertCount(1, $client->collection('Things?$count=true&$skip=2'));
        self::assertSame([], $client->collection('Things?%24skip=4'));
    }

    public function testInitialSkipDoesNotHideMissingRows(): void
    {
        $history = [];
        $client = $this->client([new Response(200, [], '{"value":[],"@iot.count":2}')], $history);
        $this->expectExceptionMessage('incomplete');
        $client->things(['$skip' => 1]);
    }

    public function testOversizedIntegerIdsRemainDistinct(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], '{"value":[{"@iot.id":18446744073709551614},{"@iot.id":18446744073709551615}]}'),
        ], $history);
        self::assertSame(['18446744073709551614', '18446744073709551615'], array_column($client->things(), '@iot.id'));
    }

    public function testDigitOnlyStringKeysStayQuotedForBothEntities(): void
    {
        $history = [];
        $client = $this->client([$this->page([])], $history);
        $client->observations('007', '42');
        self::assertSame(self::BASE . "/Things('007')/Datastreams('42')/Observations", (string) $history[0]['request']->getUri());
    }

    public function testReportedCountCannotHideATruncatedCollection(): void
    {
        $history = [];
        $client = $this->client([new Response(200, [], '{"value":[{"@iot.id":1}],"@iot.count":2}')], $history);
        $this->expectExceptionMessage('incomplete');
        $client->things();
    }

    public function testCountChangesDuringPagingFailInsteadOfReturningAnUnstableCollection(): void
    {
        $history = [];
        $client = $this->client([
            new Response(200, [], '{"value":[{"@iot.id":1}],"@iot.count":2,"@iot.nextLink":"?$skip=1"}'),
            new Response(200, [], '{"value":[{"@iot.id":2}],"@iot.count":3}'),
        ], $history);
        $this->expectExceptionMessage('changed during pagination');
        $client->things();
    }

    public function testEnforcesPageLimit(): void
    {
        $history = [];
        $client = $this->client([$this->page([], '?$skip=1')], $history, ['maxPages' => 1]);
        $this->expectExceptionMessage('page limit');
        $client->things();
    }

    public function testEnforcesItemLimit(): void
    {
        $history = [];
        $client = $this->client([$this->page([['@iot.id' => 1], ['@iot.id' => 2]])], $history, ['maxItems' => 1]);
        $this->expectExceptionMessage('item limit');
        $client->things();
    }

    public function testEnforcesResponseSizeLimit(): void
    {
        $history = [];
        $client = $this->client([$this->page([['@iot.id' => 1]])], $history, ['maxResponseBytes' => 10]);
        $this->expectExceptionMessage('byte limit');
        $client->things();
    }

    public function testStringEntityKeysAreQuotedAndNeverChangeTheRoute(): void
    {
        $history = [];
        $client = $this->client([$this->page([])], $history);
        $client->datastreams("sensor'7");
        self::assertSame("/v1/datasets/sample/sensorthings/Things('sensor%27%277')/Datastreams", $history[0]['request']->getUri()->getPath());
    }

    public function testInvalidEntityKeysFailBeforeAnHttpRequest(): void
    {
        $history = [];
        $client = $this->client([], $history);
        $this->expectException(RuntimeException::class);
        try {
            $client->datastreams('../other');
        } finally {
            self::assertSame([], $history);
        }
    }

    public function testRejectsInvalidLimits(): void
    {
        $this->expectException(RuntimeException::class);
        new SensorThingsClient(self::BASE, ['maxPages' => 0]);
    }

    public function testRejectsCredentialsInTheBaseUrl(): void
    {
        $this->expectException(RuntimeException::class);
        new SensorThingsClient('https://user:password@data.example.test/service');
    }

    private function page(array $rows, ?string $next = null): Response
    {
        $page = ['value' => $rows];
        if ($next !== null) {
            $page['@iot.nextLink'] = $next;
        }

        return new Response(200, ['Content-Type' => 'application/json'], json_encode($page, JSON_THROW_ON_ERROR));
    }

    private function client(array $responses, array &$history, array $options = []): SensorThingsClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new SensorThingsClient(self::BASE, [
            'client' => new Client(['handler' => $stack]),
            'headers' => ['Authorization' => 'Bearer test-only-token'],
            ...$options,
        ]);
    }
}
