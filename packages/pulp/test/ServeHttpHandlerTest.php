<?php

declare(strict_types=1);

namespace OpenMapsight\pulp\test;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use PHPUnit\Framework\TestCase;

final class ServeHttpHandlerTest extends TestCase
{
    public function testDefaultOptionsSendDispositionLengthAndBody(): void
    {
        $headers = [];
        $body = '';

        $file = new File('pois.geojson');
        $file->content = '{"type":"FeatureCollection","features":[]}';

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::serveHttp([
                'exit' => false,
                'emitHeader' => static function (string $h) use (&$headers): void {
                    $headers[] = $h;
                },
                'emitBody' => static function (string $b) use (&$body): void {
                    $body .= $b;
                },
            ]))
            ->run();

        self::assertSame([
            'Content-Disposition: inline; filename="pois.geojson"',
            'Content-Length: ' . strlen($file->content),
        ], $headers);
        self::assertSame($file->content, $body);
    }

    public function testServesOnlyTheFirstFile(): void
    {
        $first = new File('first.json');
        $first->content = '{"n":1}';
        $second = new File('second.json');
        $second->content = '{"n":22}';

        foreach ([null, '"' . hash('sha256', $first->content) . '"'] as $ifNoneMatch) {
            $headers = [];
            $statuses = [];
            $body = '';

            Pulp::start()
                ->pipe(Pulp::src([$first, $second]))
                ->pipe(Pulp::serveHttp([
                    'exit' => false,
                    'etag' => $ifNoneMatch !== null,
                    'requestHeaders' => $ifNoneMatch !== null ? ['If-None-Match' => $ifNoneMatch] : [],
                    'emitHeader' => static function (string $h) use (&$headers): void {
                        $headers[] = $h;
                    },
                    'emitStatus' => static function (int $code) use (&$statuses): void {
                        $statuses[] = $code;
                    },
                    'emitBody' => static function (string $b) use (&$body): void {
                        $body .= $b;
                    },
                ]))
                ->run();

            if ($ifNoneMatch === null) {
                self::assertSame([
                    'Content-Disposition: inline; filename="first.json"',
                    'Content-Length: ' . strlen($first->content),
                ], $headers);
                self::assertSame($first->content, $body);
                self::assertSame([], $statuses);
            } else {
                self::assertSame([304], $statuses, 'the second file is not served after a 304');
                self::assertSame('', $body);
                self::assertCount(2, $headers, 'Content-Disposition and ETag of the first file only');
            }
        }
    }

    public function testContentTypeCacheControlEtagAndExtraHeaders(): void
    {
        $headers = [];
        $body = '';

        $file = new File('places.geojson');
        $file->content = '{"ok":true}';

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::serveHttp([
                'contentType' => 'application/vnd.geo+json',
                'cacheControl' => 'public, max-age=300, stale-while-revalidate=60',
                'etag' => true,
                'disposition' => null,
                'headers' => ['X-Custom' => 'yes'],
                'requestHeaders' => [],
                'exit' => false,
                'emitHeader' => static function (string $h) use (&$headers): void {
                    $headers[] = $h;
                },
                'emitBody' => static function (string $b) use (&$body): void {
                    $body .= $b;
                },
            ]))
            ->run();

        $expectedEtag = '"' . hash('sha256', $file->content) . '"';
        self::assertSame([
            'Content-Type: application/vnd.geo+json',
            'Cache-Control: public, max-age=300, stale-while-revalidate=60',
            'X-Custom: yes',
            'ETag: ' . $expectedEtag,
            'Content-Length: ' . strlen($file->content),
        ], $headers);
        self::assertSame($file->content, $body);
    }

    public function testMatchingIfNoneMatchReturns304WithoutBody(): void
    {
        $file = new File('places.geojson');
        $file->content = '{"ok":true}';
        $etag = '"' . hash('sha256', $file->content) . '"';

        foreach ([$etag, 'W/' . $etag, '"other", ' . $etag, '*'] as $ifNoneMatch) {
            $status = null;
            $body = '';

            Pulp::start()
                ->pipe(Pulp::src($file))
                ->pipe(Pulp::serveHttp([
                    'contentType' => 'application/vnd.geo+json',
                    'etag' => true,
                    'requestHeaders' => ['If-None-Match' => $ifNoneMatch],
                    'exit' => false,
                    'emitHeader' => static function (string $h): void {},
                    'emitStatus' => static function (int $code) use (&$status): void {
                        $status = $code;
                    },
                    'emitBody' => static function (string $b) use (&$body): void {
                        $body .= $b;
                    },
                ]))
                ->run();

            self::assertSame(304, $status, 'Expected 304 for If-None-Match: ' . $ifNoneMatch);
            self::assertSame('', $body);
        }
    }

    public function testPathBackedFileIsServedCorrectly(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pulp-serve-');
        self::assertIsString($tmp);
        file_put_contents($tmp, 'streamed-payload');

        try {
            $file = File::fromPath($tmp, 'data.txt');
            $body = '';

            Pulp::start()
                ->pipe(Pulp::src($file))
                ->pipe(Pulp::serveHttp([
                    'exit' => false,
                    'emitHeader' => static function (string $h): void {},
                    'emitBody' => static function (string $b) use (&$body): void {
                        $body .= $b;
                    },
                ]))
                ->run();

            self::assertSame('streamed-payload', $body);
        } finally {
            @unlink($tmp);
        }
    }
}
