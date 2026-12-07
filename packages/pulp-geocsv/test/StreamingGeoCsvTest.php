<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoCSV;
use OpenMapsight\pulpgeocsv\Domain\ProjectionInfo;
use OpenMapsight\pulpgeocsv\Domain\ReprojectMissingColumnException;
use OpenMapsight\pulpgeocsv\ReprojectHandler;
use OpenMapsight\pulpgeocsv\ReprojectStreamHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StreamingGeoCsvTest extends TestCase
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

    public function testReprojectStreamMatchesInMemoryOnCleanData(): void
    {
        $csv = "name;x;y\nBerlin;13,4;52,5\nHamburg;9,9937;53,5511\n";

        $input = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'x',
            'y',
            null,
            null,
            'EPSG:4326',
            ',',
            ','
        );
        $output = ProjectionInfo::build(
            ProjectionInfo::TYPE_XY,
            null,
            null,
            'coords',
            null,
            'EPSG:3857',
            ',',
            '|'
        );

        $inMemFile = new File('places.csv');
        $inMemFile->content = $csv;
        $inMemory = Pulp::start()
            ->pipe(Pulp::src($inMemFile))
            ->pipe(PulpGeoCSV::fromCsv())
            ->pipe(PulpGeoCSV::reproject($input, $output))
            ->pipe(PulpGeoCSV::toCsv())
            ->run();

        $streamFile = new File('places.csv');
        $streamFile->content = $csv;
        $streamed = Pulp::start()
            ->pipe(Pulp::src($streamFile))
            ->pipe(PulpGeoCSV::reprojectStream($input, $output))
            ->run();

        $this->assertCount(1, $streamed);
        $this->assertTrue($streamed[0]->isPathBacked());
        $this->assertSame($inMemory[0]->content, $streamed[0]->content);
    }

    public function testReprojectStreamDynamicallyAddsErrorsColumnOnLateError(): void
    {
        gc_collect_cycles();
        $beforeTmp = glob(sys_get_temp_dir() . '/pulp-geocsv-*') ?: [];

        $lines = ['name;x;y'];
        for ($i = 1; $i <= 50; $i++) {
            $lines[] = sprintf('Point %d;13,4;52,5', $i);
        }
        // Row 51 is missing coordinates
        $lines[] = 'Broken;;';
        // Row 52 is valid again
        $lines[] = 'Point 52;10,5;52,25';

        $file = new File('late-error.csv');
        $file->content = implode("\n", $lines) . "\n";

        $input = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'x',
            'y',
            null,
            null,
            'EPSG:4326',
            ',',
            ','
        );
        $output = ProjectionInfo::build(
            ProjectionInfo::TYPE_XY,
            null,
            null,
            'coords',
            null,
            'EPSG:4326',
            ',',
            '|'
        );

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoCSV::reprojectStream($input, $output))
            ->run();

        $rows = $this->parseCsv($res[0]->content);
        $this->assertSame(['name', 'x', 'y', 'coords', 'errors'], $rows[0]);
        $this->assertCount(53, $rows); // 1 header + 52 data rows
        $this->assertSame(['Point 1', '13,4', '52,5', '13,4|52,5', ''], $rows[1]);
        $this->assertSame(['Point 50', '13,4', '52,5', '13,4|52,5', ''], $rows[50]);
        $this->assertSame(
            ['Broken', '', '', '', ReprojectHandler::ERROR_PROJECTION_RETURNED_NULL],
            $rows[51]
        );
        $this->assertSame(['Point 52', '10,5', '52,25', '10,5|52,25', ''], $rows[52]);

        unset($res, $file);
        gc_collect_cycles();

        $afterTmp = glob(sys_get_temp_dir() . '/pulp-geocsv-*') ?: [];
        $this->assertSame($beforeTmp, $afterTmp);
    }

    public function testReprojectStreamHandlesXyWktUtf8Latin1AndErrorTypes(): void
    {
        // WKT -> X,Y: Point succeeds, Polygon reports unsupported geometry error
        $wktInput = ProjectionInfo::build(
            ProjectionInfo::TYPE_WKT,
            null,
            null,
            null,
            'wkt',
            'EPSG:4326',
            '.',
            ','
        );
        $xyOutput = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'out_x',
            'out_y',
            null,
            null,
            'EPSG:3857',
            '.',
            ','
        );

        $csv = "\xEF\xBB\xBFname;wkt\n"
            . "Straße;POINT(10.5 52.25)\n"
            . "Area;POLYGON((10 52,10.1 52,10.1 52.1,10 52))\n";

        $file = new File('wkt.csv');
        $file->content = $csv;

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoCSV::reprojectStream($wktInput, $xyOutput))
            ->run();

        $rows = $this->parseCsv($res[0]->content);
        $this->assertSame(['name', 'wkt', 'out_x', 'out_y', 'errors'], $rows[0]);
        $this->assertSame('Straße', $rows[1][0]);
        $this->assertEqualsWithDelta(1168854.653329, (float) $rows[1][2], 0.01);
        $this->assertEqualsWithDelta(6845455.502518, (float) $rows[1][3], 0.01);
        $this->assertSame('', $rows[1][4]);
        $this->assertSame('', $rows[2][2]);
        $this->assertSame('', $rows[2][3]);
        $this->assertSame(
            ReprojectHandler::ERROR_UNSUPPORTED_GEOMETRY_TYPE_FOR_OUTPUT_COLUMN_TYPE,
            $rows[2][4]
        );

        // TYPE_XY input with missing separator gracefully records error instead of crashing
        $xyIn = ProjectionInfo::build(
            ProjectionInfo::TYPE_XY,
            null,
            null,
            'pos',
            null,
            'EPSG:4326',
            '.',
            ','
        );
        $wktOut = ProjectionInfo::build(
            ProjectionInfo::TYPE_WKT,
            null,
            null,
            null,
            '_geometry',
            'EPSG:4326',
            '.',
            ','
        );

        $xyFile = new File('xy.csv');
        $xyFile->content = mb_convert_encoding("name;pos\nMünchen;11.5,48.13\nBad;no-sep\n", 'ISO-8859-1', 'UTF-8');

        $xyRes = Pulp::start()
            ->pipe(Pulp::src($xyFile))
            ->pipe(PulpGeoCSV::reprojectStream($xyIn, $wktOut, ['alwaysIncludeErrorsColumn' => true]))
            ->run();

        $xyRows = $this->parseCsv($xyRes[0]->content);
        $this->assertSame(['name', 'pos', '_geometry', 'errors'], $xyRows[0]);
        $this->assertSame('München', $xyRows[1][0]);
        $this->assertSame('POINT (11.5 48.13)', $xyRows[1][2]);
        $this->assertSame('Bad', $xyRows[2][0]);
        $this->assertSame('', $xyRows[2][2]);
    }

    public function testReprojectStreamThrowsOnMissingColumnAndCleansUpTempFile(): void
    {
        gc_collect_cycles();
        $beforeTmp = glob(sys_get_temp_dir() . '/pulp-geocsv-*') ?: [];

        $input = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'missing_x',
            'missing_y',
            null,
            null,
            'EPSG:4326',
            '.',
            ','
        );
        $output = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'out_x',
            'out_y',
            null,
            null,
            'EPSG:3857',
            '.',
            ','
        );

        $file = new File('missing.csv');
        $file->content = "name;a;b\nTest;1;2\n";

        try {
            Pulp::start()
                ->pipe(Pulp::src($file))
                ->pipe(PulpGeoCSV::reprojectStream($input, $output))
                ->run();
            $this->fail('Expected ReprojectMissingColumnException');
        } catch (ReprojectMissingColumnException $err) {
            $this->assertStringContainsString('Missing column: "missing_x"', $err->getMessage());
        }

        $afterTmp = glob(sys_get_temp_dir() . '/pulp-geocsv-*') ?: [];
        $this->assertSame($beforeTmp, $afterTmp);
    }

    public function testDirectReprojectStreamHelperAndCustomSeparators(): void
    {
        $input = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'lon',
            'lat',
            null,
            null,
            'EPSG:4326',
            '.',
            ','
        );
        $output = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'x3857',
            'y3857',
            null,
            null,
            'EPSG:3857',
            '.',
            ','
        );

        $in = fopen('php://temp', 'r+b');
        $out = fopen('php://temp', 'r+b');
        $this->assertIsResource($in);
        $this->assertIsResource($out);

        fwrite($in, 'name,lon,lat|Alpha,10.0,52.0|Beta,11.0,53.0|');
        rewind($in);

        $count = ReprojectStreamHandler::reprojectStream($in, $out, $input, $output, [
            'fieldSeparator' => ',',
            'lineSeparator' => '|',
            'outputFieldSeparator' => ';',
            'outputLineSeparator' => "\n",
        ]);
        fclose($in);

        rewind($out);
        $result = stream_get_contents($out);
        fclose($out);

        $this->assertSame(2, $count);
        $rows = $this->parseCsv($result);
        $this->assertSame(['name', 'lon', 'lat', 'x3857', 'y3857'], $rows[0]);
        $this->assertCount(3, $rows);
        $this->assertSame('Alpha', $rows[1][0]);
        $this->assertEqualsWithDelta(1113194.907932, (float) $rows[1][3], 0.01);
        $this->assertSame('Beta', $rows[2][0]);
    }

    public function testReprojectStreamQuotesCustomLineSeparatorThroughErrorsRewrite(): void
    {
        $input = ProjectionInfo::build(ProjectionInfo::TYPE_X_Y, 'x', 'y', null, null, 'EPSG:4326', '.', ',');
        $output = ProjectionInfo::build(ProjectionInfo::TYPE_XY, null, null, 'coords', null, 'EPSG:4326', '.', ' ');

        $in = fopen('php://temp', 'r+b');
        $out = fopen('php://temp', 'r+b');
        $this->assertIsResource($in);
        $this->assertIsResource($out);

        // The quoted "A|B" spans the record separator; the late error forces a rewrite of prior rows.
        fwrite($in, 'name,x,y|"A|B",10.5,52.25|Broken,,|');
        rewind($in);

        $count = ReprojectStreamHandler::reprojectStream($in, $out, $input, $output, [
            'fieldSeparator' => ',',
            'lineSeparator' => '|',
        ]);
        fclose($in);
        rewind($out);
        $result = stream_get_contents($out);
        fclose($out);

        $this->assertSame(2, $count);
        $this->assertSame(
            'name,x,y,coords,errors|"A|B",10.5,52.25,"10.5 52.25",|Broken,,,,"'
            . ReprojectHandler::ERROR_PROJECTION_RETURNED_NULL . '"|',
            $result
        );
    }

    public function testReprojectStreamStripsBomBeforeQuotedCoordinateHeader(): void
    {
        $input = ProjectionInfo::build(ProjectionInfo::TYPE_X_Y, 'x', 'y', null, null, 'EPSG:4326', '.', ',');
        $output = ProjectionInfo::build(ProjectionInfo::TYPE_XY, null, null, 'coords', null, 'EPSG:4326', '.', ' ');

        $file = new File('bom.csv');
        $file->content = "\xEF\xBB\xBF\"x\";y\n10.5;52.25\n";

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoCSV::reprojectStream($input, $output))
            ->run();

        $this->assertSame(['x', 'y', 'coords'], $this->parseCsv($res[0]->content)[0]);
        $this->assertSame(['10.5', '52.25', '10.5 52.25'], $this->parseCsv($res[0]->content)[1]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function inPlaceMissingInputColumnDocuments(): iterable
    {
        yield 'missing column' => ["name;x\nA;10.5\n"];
        yield 'extra field where the column would be added' => ["name;x\nA;10.5;52.25\n"];
    }

    #[DataProvider('inPlaceMissingInputColumnDocuments')]
    public function testReprojectStreamInPlaceStillRequiresInputColumns(string $csv): void
    {
        $input = ProjectionInfo::build(ProjectionInfo::TYPE_X_Y, 'x', 'y', null, null, 'EPSG:4326', '.', ',');
        $output = ProjectionInfo::build(ProjectionInfo::TYPE_X_Y, 'x', 'y', null, null, 'EPSG:3857', '.', ',');

        $file = new File('in-place.csv');
        $file->content = $csv;

        $this->expectException(ReprojectMissingColumnException::class);
        $this->expectExceptionMessage('Missing column: "y"');

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoCSV::reprojectStream($input, $output))
            ->run();
    }

    public function testReprojectStreamMatchesInMemoryForBackslashes(): void
    {
        $csv = "name;x;y\nC:\\\\data\\\\a;13,4;52,5\n";

        $input = ProjectionInfo::build(ProjectionInfo::TYPE_X_Y, 'x', 'y', null, null, 'EPSG:4326', ',', ',');
        $output = ProjectionInfo::build(ProjectionInfo::TYPE_XY, null, null, 'coords', null, 'EPSG:3857', ',', '|');

        $inMemFile = new File('places.csv');
        $inMemFile->content = $csv;
        $inMemory = Pulp::start()
            ->pipe(Pulp::src($inMemFile))
            ->pipe(PulpGeoCSV::fromCsv())
            ->pipe(PulpGeoCSV::reproject($input, $output))
            ->pipe(PulpGeoCSV::toCsv())
            ->run();

        $streamFile = new File('places.csv');
        $streamFile->content = $csv;
        $streamed = Pulp::start()
            ->pipe(Pulp::src($streamFile))
            ->pipe(PulpGeoCSV::reprojectStream($input, $output))
            ->run();

        $this->assertSame($inMemory[0]->content, $streamed[0]->content);
    }

    public function testBoundedMemoryOnLargeGeoCsvPipeline(): void
    {
        $dir = $this->createTempDir();
        $inPath = $dir . '/large-input.csv';
        $outDir = $dir . '/out';

        $rowCount = 50000;
        $h = fopen($inPath, 'wb');
        $this->assertIsResource($h);
        fwrite($h, "id;name;x;y;description\n");
        for ($i = 0; $i < $rowCount; $i++) {
            $lon = number_format(8.0 + ($i % 1000) * 0.001, 6, ',', '');
            $lat = number_format(52.0 + intdiv($i, 1000) * 0.001, 6, ',', '');
            fwrite(
                $h,
                sprintf(
                    "%d;Station %d;%s;%s;Description text for streaming benchmark (Straße)\n",
                    $i,
                    $i,
                    $lon,
                    $lat
                )
            );
        }
        fclose($h);

        $inputBytes = filesize($inPath);
        $this->assertGreaterThan(3 * 1024 * 1024, $inputBytes);

        $input = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'x',
            'y',
            null,
            null,
            'EPSG:4326',
            ',',
            ','
        );
        $output = ProjectionInfo::build(
            ProjectionInfo::TYPE_X_Y,
            'out_x',
            'out_y',
            null,
            null,
            'EPSG:3857',
            '.',
            ','
        );

        // Warm proj4php / autoloader once before measuring peak delta
        $warmIn = fopen('php://temp', 'r+b');
        $warmOut = fopen('php://temp', 'r+b');
        fwrite($warmIn, "x;y\n8,0;52,0\n");
        rewind($warmIn);
        ReprojectStreamHandler::reprojectStream($warmIn, $warmOut, $input, $output);
        fclose($warmIn);
        fclose($warmOut);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $memBefore = memory_get_usage(false);

        $results = Pulp::start()
            ->pipe(Pulp::srcFile($inPath, 'large-output.csv'))
            ->pipe(PulpGeoCSV::reprojectStream($input, $output))
            ->pipe(Pulp::dest($outDir))
            ->run();

        $peakDelta = memory_get_peak_usage(false) - $memBefore;

        $this->assertCount(1, $results);
        $this->assertTrue($results[0]->isPathBacked());
        // Peak memory delta stays well under 4 MiB for 50,000 rows (vs tens of MiB in-memory)
        $this->assertLessThan(
            4 * 1024 * 1024,
            $peakDelta,
            sprintf('Expected bounded streaming memory (<4 MiB), got %.2f MiB', $peakDelta / (1024 * 1024))
        );

        $outPath = $outDir . '/large-output.csv';
        $this->assertFileExists($outPath);

        $outHandle = fopen($outPath, 'rb');
        $this->assertIsResource($outHandle);
        $header = fgetcsv($outHandle, 0, ';', '"', '');
        $this->assertSame(['id', 'name', 'x', 'y', 'description', 'out_x', 'out_y'], $header);

        $seen = 0;
        $first = null;
        $last = null;
        while (($row = fgetcsv($outHandle, 0, ';', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $first ??= $row;
            $last = $row;
            $seen++;
        }
        fclose($outHandle);

        $this->assertSame($rowCount, $seen);
        $this->assertSame('0', $first[0]);
        $this->assertEqualsWithDelta(890555.926346, (float) $first[5], 0.01);
        $this->assertSame((string) ($rowCount - 1), $last[0]);
        $this->assertGreaterThan(1000000.0, (float) $last[5]);

        $entries = array_values(array_diff(scandir($outDir) ?: [], ['.', '..']));
        $this->assertSame(['large-output.csv'], $entries);
    }

    /**
     * @return list<list<string>>
     */
    private function parseCsv(string $csv, string $delimiter = ';'): array
    {
        $stream = fopen('php://temp', 'r+b');
        $this->assertIsResource($stream);
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $rows[] = array_map(static fn(?string $v): string => $v ?? '', $row);
        }
        fclose($stream);

        return $rows;
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/pulp-geocsv-stream-test-' . uniqid('', true);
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
