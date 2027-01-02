<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use FilesystemIterator;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\pulpgeojson\ReprojectStreamHandler;
use OpenMapsight\pulpgeojson\Streaming\FeatureCollectionStreamReader;
use OpenMapsight\pulpgeojson\Utils;
use OpenMapsight\PulpJSON;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

class StreamingGeoJsonTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tmpDirs = [];
    }

    public function testReprojectStreamMatchesFixtureXyAndInMemory(): void
    {
        $streamRes = Pulp::start()
            ->pipe(Pulp::src('input3\.geojson', __DIR__ . '/files'))
            ->pipe(PulpGeoJSON::reprojectStream('EPSG:900913', ['includeZCoordinate' => false]))
            ->run();

        $this->assertCount(1, $streamRes);
        $this->assertTrue($streamRes[0]->isPathBacked());
        $rawJson = $streamRes[0]->content;
        // Empty properties object stays `{}` per RFC 7946
        $this->assertStringContainsString('"properties":{}', $rawJson);

        $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        TestUtils::assertJsonSameFile('expected.reproject.geojson', $decoded);

        // Compare against in-memory pipeline on all four fixtures
        foreach (['input1.geojson', 'input2.geojson', 'input3.geojson', 'input4.geojson'] as $fixture) {
            $pattern = preg_quote($fixture, '/');
            $inMemory = Pulp::start()
                ->pipe(Pulp::src($pattern, __DIR__ . '/files'))
                ->pipe(PulpJSON::decodeJSON())
                ->pipe(PulpGeoJSON::reproject('EPSG:900913', ['includeZCoordinate' => false]))
                ->run();

            $streamed = Pulp::start()
                ->pipe(Pulp::src($pattern, __DIR__ . '/files'))
                ->pipe(PulpGeoJSON::reprojectStream('EPSG:900913', [
                    'includeZCoordinate' => false,
                    'chunkSize' => 13,
                ]))
                ->run();

            $streamedDecoded = json_decode($streamed[0]->content, true, 512, JSON_THROW_ON_ERROR);
            $this->assertEqualsWithDelta($inMemory[0]->content, $streamedDecoded, 0.00001, 'Parity failed for ' . $fixture);
        }
    }

    public function testReprojectStreamMatchesFixtureXyz(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src('input3\.geojson', __DIR__ . '/files'))
            ->pipe(PulpGeoJSON::reprojectStream('EPSG:900913'))
            ->run();

        $this->assertCount(1, $res);
        $decoded = json_decode($res[0]->content, true, 512, JSON_THROW_ON_ERROR);
        TestUtils::assertJsonSameFile('expected.reproject.xyz.geojson', $decoded);
    }

    public function testMapStreamMatchesFixture(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src('input1\.geojson', __DIR__ . '/files'))
            ->pipe(PulpGeoJSON::mapStream(static function (array $f): array {
                $f['properties']['geometryType'] = $f['geometry']['type'];

                return $f;
            }, ['chunkSize' => 11]))
            ->run();

        $this->assertCount(1, $res);
        $this->assertTrue($res[0]->isPathBacked());
        $decoded = json_decode($res[0]->content, true, 512, JSON_THROW_ON_ERROR);
        TestUtils::assertJsonSameFile('expected.map.geojson', $decoded);
    }

    public function testFilterStreamMatchesFixture(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src('input1\.geojson', __DIR__ . '/files'))
            ->pipe(PulpGeoJSON::filterStream(
                static fn(array $f): bool => $f['geometry']['type'] !== 'LineString',
                ['chunkSize' => 7]
            ))
            ->run();

        $this->assertCount(1, $res);
        $this->assertTrue($res[0]->isPathBacked());
        $decoded = json_decode($res[0]->content, true, 512, JSON_THROW_ON_ERROR);
        TestUtils::assertJsonSameFile('expected.filter.geojson', $decoded);
    }

    public function testHandlesEscapedStringsBracesUtf8BomEmptyCollectionsAndForeignMembers(): void
    {
        $doc = "\xEF\xBB\xBF" . json_encode([
            'name' => 'Test Collection } ] { [',
            'metadata' => (object) [],
            'crs' => [
                'type' => 'name',
                'properties' => ['name' => 'EPSG:4326'],
            ],
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => [
                        'text' => 'Quotes " and \\" and \\\\ and braces { } [ ]',
                        'utf8' => 'Straße München 🚲 \u007d',
                    ],
                    'geometry' => [
                        'type' => 'MultiPolygon',
                        'coordinates' => [
                            [[[10.0, 52.0], [10.1, 52.0], [10.1, 52.1], [10.0, 52.0]]],
                        ],
                    ],
                ],
                [
                    'type' => 'Feature',
                    'properties' => (object) [],
                    'geometry' => null,
                ],
            ],
            'bbox' => [10.0, 52.0, 10.1, 52.1],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        // Test with tiny chunkSize = 3 to split inside BOM, escapes, UTF-8 sequences, and delimiters
        $file = new File('tricky.geojson');
        $file->content = $doc;

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::reprojectStream('EPSG:3857', [
                'includeZCoordinate' => false,
                'chunkSize' => 3,
            ]))
            ->run();

        $raw = $res[0]->content;
        $this->assertStringContainsString('"metadata":{}', $raw);
        $this->assertStringContainsString('"properties":{}', $raw);
        $this->assertStringContainsString('Straße München 🚲', $raw);

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Test Collection } ] { [', $decoded['name']);
        $this->assertEquals([10.0, 52.0, 10.1, 52.1], $decoded['bbox']);
        $this->assertSame('EPSG:3857', $decoded['crs']['properties']['name']);
        $this->assertCount(2, $decoded['features']);
        $this->assertSame(
            'Quotes " and \\" and \\\\ and braces { } [ ]',
            $decoded['features'][0]['properties']['text']
        );
        $this->assertNull($decoded['features'][1]['geometry']);
        $this->assertGreaterThan(1000000, $decoded['features'][0]['geometry']['coordinates'][0][0][0][0]);
    }

    public function testEmptyFeatureCollectionAndTypeAfterFeatures(): void
    {
        $file = new File('empty.geojson');
        $file->content = '{"features": [], "type": "FeatureCollection", "extra": 42}';

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::reprojectStream('EPSG:3857', ['chunkSize' => 5]))
            ->run();

        $decoded = json_decode($res[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('FeatureCollection', $decoded['type']);
        $this->assertSame([], $decoded['features']);
        $this->assertSame(42, $decoded['extra']);
        $this->assertSame('EPSG:3857', $decoded['crs']['properties']['name']);
    }

    public function testMapAndFilterStreamSkipExceptions(): void
    {
        $json = json_encode([
            'type' => 'FeatureCollection',
            'features' => [
                ['type' => 'Feature', 'properties' => ['id' => 1], 'geometry' => null],
                ['type' => 'Feature', 'properties' => ['id' => 2], 'geometry' => null],
            ],
        ], JSON_THROW_ON_ERROR);

        $file = new File('errors.geojson');
        $file->content = $json;

        $mapped = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::mapStream(static function (array $f): array {
                if ($f['properties']['id'] === 2) {
                    throw new RuntimeException('boom');
                }

                return $f;
            }, ['skipExceptions' => true]))
            ->run();

        $decoded = json_decode($mapped[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $decoded['features']);
        $this->assertSame(1, $decoded['features'][0]['properties']['id']);
        $this->assertTrue(Utils::isErrorFeature($decoded['features'][1]));
        $this->assertSame('boom', $decoded['features'][1]['properties']['errorMessage']);

        $file2 = new File('filter-errors.geojson');
        $file2->content = $json;

        $filtered = Pulp::start()
            ->pipe(Pulp::src($file2))
            ->pipe(PulpGeoJSON::filterStream(static function (array $f): bool {
                if ($f['properties']['id'] === 2) {
                    throw new RuntimeException('filter-boom');
                }

                return true;
            }, ['skipExceptions' => true]))
            ->run();

        $filteredDecoded = json_decode($filtered[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $filteredDecoded['features']);
        $this->assertTrue(Utils::isErrorFeature($filteredDecoded['features'][1]));
        $this->assertSame('filter-boom', $filteredDecoded['features'][1]['properties']['errorMessage']);
    }

    public function testMapStreamRejectsNonFeatureElement(): void
    {
        $file = new File('non-feature.geojson');
        $file->content = '{"type":"FeatureCollection","features":[{"type":"Point","coordinates":[0,0]}]}';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported element type("Point"');

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::mapStream(static fn(array $f): array => $f))
            ->run();
    }

    public function testReprojectStreamRejectsNonFeatureElement(): void
    {
        $file = new File('non-feature.geojson');
        $file->content = '{"type":"FeatureCollection","features":[{"type":"Point","coordinates":[0,0]}]}';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported element type("Point"');

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::reprojectStream('EPSG:3857'))
            ->run();
    }

    public function testFromCsvStreamHandlesQuotedSeparatorsBomAndToCsvEscapes(): void
    {
        $mapper = static fn(array $row, array $cols): array => [
            'type' => 'Feature',
            'properties' => array_combine($cols, $row),
            'geometry' => null,
        ];

        // Custom line separator inside a quoted field.
        $custom = new File('custom.csv');
        $custom->content = 'name,note|Alpha,"One|Two"|';
        $customRes = Pulp::start()
            ->pipe(Pulp::src($custom))
            ->pipe(PulpGeoJSON::fromCsvStream(',', '|', '"', $mapper))
            ->run();
        $customDecoded = json_decode($customRes[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([['name' => 'Alpha', 'note' => 'One|Two']], array_column($customDecoded['features'], 'properties'));

        // BOM in front of a quoted first header.
        $bom = new File('bom.csv');
        $bom->content = "\xEF\xBB\xBF\"name\";value\nAlpha;1\n";
        $bomRes = Pulp::start()
            ->pipe(Pulp::src($bom))
            ->pipe(PulpGeoJSON::fromCsvStream(';', "\n", '"', $mapper))
            ->run();
        $bomDecoded = json_decode($bomRes[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['name' => 'Alpha', 'value' => '1'], $bomDecoded['features'][0]['properties']);

        // toCsv() escapes field separators with backslashes, which fromCsv() removes again.
        $csv = "\"name\";\"_geometry\"\n\"A\\;B\";\"POINT(10.5 52.25)\"\n";

        $inMemoryFile = new File('round-trip.csv');
        $inMemoryFile->content = $csv;
        $inMemory = Pulp::start()
            ->pipe(Pulp::src($inMemoryFile))
            ->pipe(PulpGeoJSON::fromCsv())
            ->run()[0]->content;

        $streamFile = new File('round-trip.csv');
        $streamFile->content = $csv;
        $streamed = json_decode(
            Pulp::start()
                ->pipe(Pulp::src($streamFile))
                ->pipe(PulpGeoJSON::fromCsvStream())
                ->run()[0]->content,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame('A;B', $streamed['features'][0]['properties']['name']);
        $this->assertSame($inMemory['features'], $streamed['features']);
    }

    public function testReprojectStreamRejectsConflictingTrailingCrsAfterFeatures(): void
    {
        $file = new File('trailing-crs.geojson');
        $file->content = json_encode([
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => [],
                    'geometry' => ['type' => 'Point', 'coordinates' => [10.0, 52.0]],
                ],
            ],
            'crs' => [
                'type' => 'name',
                'properties' => ['name' => 'EPSG:3857'],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Top-level "crs" appears after "features"');

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::reprojectStream('EPSG:4326'))
            ->run();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedGeoJsonProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ["   \n\t  "],
            'array root' => ['[]'],
            'primitive root' => ['123'],
            'missing type' => ['{"features":[]}'],
            'missing features' => ['{"type":"FeatureCollection"}'],
            'unsupported root type' => ['{"type":"Point","coordinates":[0,0]}'],
            'features not array' => ['{"type":"FeatureCollection","features":{}}'],
            'duplicate features' => ['{"type":"FeatureCollection","features":[],"features":[]}'],
            'trailing comma in features' => ['{"type":"FeatureCollection","features":[{"type":"Feature","geometry":null},]}'],
            'trailing comma in root' => ['{"type":"FeatureCollection","features":[],}'],
            'missing comma between features' => ['{"type":"FeatureCollection","features":[{"type":"Feature"}{"type":"Feature"}]}'],
            'truncated string' => ['{"type":"FeatureCollection","features":[{"type":"Fea'],
            'truncated feature' => ['{"type":"FeatureCollection","features":[{"type":"Feature"'],
            'trailing garbage' => ['{"type":"FeatureCollection","features":[]} garbage'],
            'invalid json inside feature' => ['{"type":"FeatureCollection","features":[{"type":"Feature","x":}]}'],
            'non-object in features' => ['{"type":"FeatureCollection","features":[42]}'],
        ];
    }

    #[DataProvider('malformedGeoJsonProvider')]
    public function testMalformedGeoJsonThrowsAndLeavesNoTempFiles(string $input): void
    {
        gc_collect_cycles();
        $beforeTmp = glob(sys_get_temp_dir() . '/pulp-geojson-*') ?: [];

        $file = new File('bad.geojson');
        $file->content = $input;

        try {
            Pulp::start()
                ->pipe(Pulp::src($file))
                ->pipe(PulpGeoJSON::reprojectStream('EPSG:3857', ['chunkSize' => 5]))
                ->run();
            $this->fail('Expected RuntimeException for malformed GeoJSON: ' . $input);
        } catch (RuntimeException) {
            // Expected
        }

        $afterTmp = glob(sys_get_temp_dir() . '/pulp-geojson-*') ?: [];
        $this->assertSame($beforeTmp, $afterTmp);
    }

    public function testFromCsvStreamMatchesInMemoryAndHandlesUtf8Latin1AndWkt(): void
    {
        $csv = "\xEF\xBB\xBFname;ort;_geometry;_id\n"
            . "Alpha;Straße;POINT(10.5 52.25);id-1\n"
            . "Beta;München;POINT(11.5 48.13);id-2\n"
            . "\n";

        $file = new File('places.csv');
        $file->content = $csv;

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::fromCsvStream())
            ->run();

        $this->assertCount(1, $res);
        $this->assertTrue($res[0]->isPathBacked());

        $decoded = json_decode($res[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('FeatureCollection', $decoded['type']);
        $this->assertCount(2, $decoded['features']);
        $this->assertSame('id-1', $decoded['features'][0]['id']);
        $this->assertSame('Straße', $decoded['features'][0]['properties']['ort']);
        $this->assertSame('Point', $decoded['features'][0]['geometry']['type']);
        $this->assertEqualsWithDelta([10.5, 52.25], $decoded['features'][0]['geometry']['coordinates'], 0.00001);

        // ISO-8859-1 input
        $latin1 = new File('latin1.csv');
        $latin1->content = mb_convert_encoding("name;ort\nOker;Straße\n", 'ISO-8859-1', 'UTF-8');

        $latin1Res = Pulp::start()
            ->pipe(Pulp::src($latin1))
            ->pipe(PulpGeoJSON::fromCsvStream())
            ->run();

        $latin1Decoded = json_decode($latin1Res[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Straße', $latin1Decoded['features'][0]['properties']['ort']);

        // Multiline quoted field + custom separator
        $multiline = new File('multiline.csv');
        $multiline->content = "name;note\n\"Alpha\";\"Line 1\nLine 2\"\n";

        $multilineRes = Pulp::start()
            ->pipe(Pulp::src($multiline))
            ->pipe(PulpGeoJSON::fromCsvStream())
            ->run();

        $multilineDecoded = json_decode($multilineRes[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame("Line 1\nLine 2", $multilineDecoded['features'][0]['properties']['note']);

        // Custom line separator + custom mapper
        $custom = new File('custom.csv');
        $custom->content = 'name,val|One,1|Two,2|';

        $customRes = Pulp::start()
            ->pipe(Pulp::src($custom))
            ->pipe(PulpGeoJSON::fromCsvStream(
                ',',
                '|',
                '"',
                static fn(array $row, array $cols): array => [
                    'type' => 'Feature',
                    'properties' => array_combine($cols, $row),
                    'geometry' => null,
                ]
            ))
            ->run();

        $customDecoded = json_decode($customRes[0]->content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $customDecoded['features']);
        $this->assertSame('Two', $customDecoded['features'][1]['properties']['name']);
        $this->assertSame('2', $customDecoded['features'][1]['properties']['val']);
    }

    public function testBoundedMemoryOnLargeGeoJsonPipeline(): void
    {
        $dir = $this->createTempDir();
        $inPath = $dir . '/large-input.geojson';
        $outDir = $dir . '/out';

        $featureCount = 25000;
        $h = fopen($inPath, 'wb');
        $this->assertIsResource($h);
        fwrite($h, '{"crs":{"type":"name","properties":{"name":"EPSG:4326"}},"statistics":"large-bench","type":"FeatureCollection","features":[');
        for ($i = 0; $i < $featureCount; $i++) {
            $lon = 8.0 + ($i % 1000) * 0.001;
            $lat = 52.0 + intdiv($i, 1000) * 0.001;
            $prefix = $i > 0 ? ',' : '';
            fwrite(
                $h,
                sprintf(
                    '%s{"type":"Feature","id":"feat-%d","properties":{"idx":%d,"label":"Item #%d with padding text to make payload realistic (Straße)"},"geometry":{"type":"Point","coordinates":[%.6f,%.6f]}}',
                    $prefix,
                    $i,
                    $i,
                    $i,
                    $lon,
                    $lat
                )
            );
        }
        fwrite($h, ']}');
        fclose($h);

        $inputBytes = filesize($inPath);
        $this->assertGreaterThan(4 * 1024 * 1024, $inputBytes);

        // Warm proj4php / autoloader once before measuring peak delta
        $warmIn = fopen('php://temp', 'r+b');
        $warmOut = fopen('php://temp', 'r+b');
        fwrite($warmIn, '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{},"geometry":{"type":"Point","coordinates":[8.0,52.0]}}]}');
        rewind($warmIn);
        ReprojectStreamHandler::reprojectStream($warmIn, $warmOut, 'EPSG:3857', ['includeZCoordinate' => false]);
        fclose($warmIn);
        fclose($warmOut);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $memBefore = memory_get_usage(false);

        $results = Pulp::start()
            ->pipe(Pulp::srcFile($inPath, 'large-output.geojson'))
            ->pipe(PulpGeoJSON::reprojectStream('EPSG:3857', ['includeZCoordinate' => false]))
            ->pipe(PulpGeoJSON::filterStream(static fn(array $f): bool => ($f['properties']['idx'] % 2) === 0))
            ->pipe(PulpGeoJSON::mapStream(static function (array $f): array {
                $f['properties']['even'] = true;

                return $f;
            }))
            ->pipe(Pulp::dest($outDir))
            ->run();

        $peakDelta = memory_get_peak_usage(false) - $memBefore;

        $this->assertCount(1, $results);
        $this->assertTrue($results[0]->isPathBacked());
        // Peak memory delta stays well under 4 MiB even though input is >4 MiB raw JSON
        // (and would be >40 MiB as decoded PHP arrays).
        $this->assertLessThan(
            4 * 1024 * 1024,
            $peakDelta,
            sprintf('Expected bounded streaming memory (<4 MiB), got %.2f MiB', $peakDelta / (1024 * 1024))
        );

        // Verify output correctness by streaming back from disk (no full file decode!)
        $outPath = $outDir . '/large-output.geojson';
        $this->assertFileExists($outPath);
        $outHandle = fopen($outPath, 'rb');
        $this->assertIsResource($outHandle);

        $reader = new FeatureCollectionStreamReader($outHandle);
        $seen = 0;
        $first = null;
        $last = null;
        try {
            foreach ($reader->features() as $feature) {
                $first ??= $feature;
                $last = $feature;
                $seen++;
            }
        } finally {
            fclose($outHandle);
        }

        $this->assertSame(12500, $seen);
        $this->assertSame('large-bench', $reader->getMembersBeforeFeatures()['statistics']['value']);
        $this->assertSame('EPSG:3857', $reader->getCrsAfterFeatures()['properties']['name']);
        $this->assertSame('feat-0', $first['id']);
        $this->assertTrue($first['properties']['even']);
        $this->assertEqualsWithDelta(890555.926346, $first['geometry']['coordinates'][0], 0.01);
        $this->assertSame('feat-24998', $last['id']);
        $this->assertTrue($last['properties']['even']);

        // Ensure no leftover atomic temp files in destination directory
        $entries = array_values(array_diff(scandir($outDir) ?: [], ['.', '..']));
        $this->assertSame(['large-output.geojson'], $entries);
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/pulp-geojson-stream-test-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $this->tmpDirs[] = $dir;

        return $dir;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
    }
}
