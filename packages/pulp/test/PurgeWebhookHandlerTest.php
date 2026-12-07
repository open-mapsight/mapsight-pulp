<?php

declare(strict_types=1);

namespace OpenMapsight\pulp\test;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\pulp\Utils;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PurgeWebhookHandlerTest extends TestCase
{
    public function testPostsPerFileUrlsAndForwardsFilesUnchanged(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(204),
            new Response(200),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $a = new File('parks.geojson');
        $a->content = '{}';
        $b = new File('notes.txt');
        $b->content = 'ignore';
        $c = new File('bikes.geojson');
        $c->content = '{}';

        $out = Pulp::start()
            ->pipe(Pulp::src([$a, $b, $c]))
            ->pipe(Pulp::purgeWebhook(
                'http://ssr.internal:4123/purge',
                static fn(File $f): array => str_ends_with($f->fileName, '.geojson')
                    ? ['https://example.org/data/' . $f->fileName]
                    : [],
                [
                    'client' => $client,
                    'headers' => ['Authorization' => 'Bearer secret'],
                ]
            ))
            ->run();

        self::assertCount(3, $out);
        self::assertCount(2, $history);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('Bearer secret', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertSame(
            '{"urls":["https://example.org/data/parks.geojson"]}',
            (string) $history[0]['request']->getBody()
        );
        self::assertSame(
            '{"urls":["https://example.org/data/bikes.geojson"]}',
            (string) $history[1]['request']->getBody()
        );
    }

    public function testBatchModeDeduplicatesIntoSinglePost(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(204)]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $a = new File('a.geojson');
        $b = new File('b.geojson');

        Pulp::start()
            ->pipe(Pulp::src([$a, $b]))
            ->pipe(Pulp::purgeWebhook(
                'http://ssr.internal:4123/purge',
                static fn(File $f): array => [
                    'https://example.org/shared.geojson',
                    'https://example.org/' . $f->fileName,
                ],
                ['batch' => true, 'client' => $client]
            ))
            ->run();

        self::assertCount(1, $history);
        self::assertSame(
            '{"urls":["https://example.org/shared.geojson","https://example.org/a.geojson","https://example.org/b.geojson"]}',
            (string) $history[0]['request']->getBody()
        );
    }

    public function testFullPurgeSendsAnEmptyJsonObject(): void
    {
        foreach ([false, true] as $batch) {
            $history = [];
            $stack = HandlerStack::create(new MockHandler([new Response(204)]));
            $stack->push(Middleware::history($history));

            Pulp::start()
                ->pipe(Pulp::src(new File('a.geojson')))
                ->pipe(Pulp::purgeWebhook(
                    'http://ssr.internal:4123/purge',
                    static fn(): ?array => null,
                    ['client' => new Client(['handler' => $stack]), 'batch' => $batch]
                ))
                ->run();

            self::assertCount(1, $history);
            self::assertSame('{}', (string) $history[0]['request']->getBody(), $batch ? 'batch' : 'per file');
        }
    }

    public function testUnencodableUrlsFollowFailOpen(): void
    {
        $invalidUtf8 = static fn(): array => ["https://example.org/\xB1.geojson"];
        $file = new File('a.geojson');

        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $logged = [];
        $previous = Utils::setLogHandler(static function (string $destination, string $message) use (&$logged): void {
            $logged[] = $message;
        });
        try {
            $out = Pulp::start()
                ->pipe(Pulp::src($file))
                ->pipe(Pulp::purgeWebhook(
                    'http://ssr.internal:4123/purge',
                    $invalidUtf8,
                    ['client' => new Client(['handler' => $stack])]
                ))
                ->run();
        } finally {
            Utils::setLogHandler($previous);
        }
        self::assertSame([$file], $out, 'the file is still forwarded');
        self::assertCount(0, $history, 'nothing is posted');
        self::assertCount(1, $logged);

        $this->expectException(RuntimeException::class);
        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::purgeWebhook(
                'http://ssr.internal:4123/purge',
                $invalidUtf8,
                ['client' => new Client(['handler' => HandlerStack::create(new MockHandler([]))]), 'failOpen' => false]
            ))
            ->run();
    }

    public function testFailOpenSwallowsErrorsWhileFailClosedThrows(): void
    {
        $clientFailOpen = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(503)]))]);
        $file = new File('a.geojson');

        $out = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::purgeWebhook(
                'http://ssr.internal:4123/purge',
                static fn(): array => ['https://example.org/a.geojson'],
                ['client' => $clientFailOpen, 'failOpen' => true, 'logErrors' => false]
            ))
            ->run();
        self::assertCount(1, $out);

        $clientFailClosed = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(503)]))]);
        $this->expectException(RuntimeException::class);
        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::purgeWebhook(
                'http://ssr.internal:4123/purge',
                static fn(): array => ['https://example.org/a.geojson'],
                ['client' => $clientFailClosed, 'failOpen' => false]
            ))
            ->run();
    }
}
