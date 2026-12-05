<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeocsv;

use Exception;
use Generator;
use GeoJSON;
use geoPHP;
use InvalidArgumentException;
use OpenMapsight\GeoJsonReproject;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use OpenMapsight\pulpgeocsv\Domain\ProjectionInfo;
use OpenMapsight\pulpgeocsv\Domain\ReprojectMissingColumnException;
use RuntimeException;
use Throwable;
use WKT;

/**
 * Constant-memory streaming GeoCSV reprojection handler.
 *
 * Reads CSV rows one at a time from `$file->stream()`, reprojects coordinates/geometries,
 * writes output rows directly to an ephemeral temp file, and replaces the File's backing path.
 */
class ReprojectStreamHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['input', 'output', 'options'];
    }

    public function onFile(File $file): void
    {
        /** @var ProjectionInfo $input */
        $input = $this->cp->input;
        /** @var ProjectionInfo $output */
        $output = $this->cp->output;
        $options = is_array($this->cp->options) ? $this->cp->options : [];

        $inputStream = $file->stream();
        $resultPath = null;
        $committed = false;

        try {
            $result = self::processToTempFile($inputStream, $input, $output, $options);
            $resultPath = $result['path'];

            if (is_resource($inputStream)) {
                @fclose($inputStream);
                $inputStream = null;
            }

            $file->setContentPath($resultPath, true);
            $committed = true;
        } finally {
            if (is_resource($inputStream)) {
                @fclose($inputStream);
            }
            if (!$committed && $resultPath !== null) {
                @unlink($resultPath);
            }
        }

        $this->pushFile($file);
    }

    /**
     * Reproject a CSV stream into an output stream in constant memory.
     *
     * @param resource $inputStream
     * @param resource $outputStream
     * @param array<string, mixed> $options
     */
    public static function reprojectStream(
        $inputStream,
        $outputStream,
        ProjectionInfo $input,
        ProjectionInfo $output,
        array $options = [],
    ): int {
        if (!is_resource($inputStream)) {
            throw new InvalidArgumentException('Expected a readable input stream resource');
        }
        if (!is_resource($outputStream)) {
            throw new InvalidArgumentException('Expected a writable output stream resource');
        }

        $result = self::processToTempFile($inputStream, $input, $output, $options);
        $tempPath = $result['path'];
        $reader = null;

        try {
            $reader = @fopen($tempPath, 'rb');
            if ($reader === false) {
                throw new RuntimeException('Unable to open temporary CSV file "' . $tempPath . '"');
            }

            while (!feof($reader)) {
                $chunk = @fread($reader, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Unable to read temporary CSV file "' . $tempPath . '"');
                }
                if ($chunk !== '') {
                    self::writeAll($outputStream, $chunk);
                }
            }

            if (fflush($outputStream) === false) {
                throw new RuntimeException('Unable to flush CSV output stream');
            }
        } finally {
            if (is_resource($reader)) {
                @fclose($reader);
            }
            @unlink($tempPath);
        }

        return $result['rows'];
    }

    /**
     * @param resource $inputStream
     * @param array<string, mixed> $options
     *
     * @return array{path: string, rows: int}
     */
    private static function processToTempFile(
        $inputStream,
        ProjectionInfo $input,
        ProjectionInfo $output,
        array $options,
    ): array {
        $inFs = (string) ($options['fieldSeparator'] ?? ';');
        $inLs = (string) ($options['lineSeparator'] ?? "\n");
        $inQc = (string) ($options['quoteChar'] ?? '"');
        $outFs = (string) ($options['outputFieldSeparator'] ?? $inFs);
        $outLs = (string) ($options['outputLineSeparator'] ?? $inLs);
        $outQc = (string) ($options['outputQuoteChar'] ?? $inQc);
        $alwaysIncludeErrors = ($options['alwaysIncludeErrorsColumn'] ?? false) === true;

        $activePath = tempnam(sys_get_temp_dir(), 'pulp-geocsv-');
        if ($activePath === false) {
            throw new RuntimeException('Unable to create temporary CSV file');
        }

        $activeStream = @fopen($activePath, 'w+b');
        if ($activeStream === false) {
            @unlink($activePath);
            throw new RuntimeException('Unable to open temporary CSV file "' . $activePath . '"');
        }

        $secondaryPath = null;
        $secondaryStream = null;
        $succeeded = false;
        $processedRows = 0;

        try {
            $columns = null;
            $errorsColumnIndex = null;
            $hadAnyError = false;
            $writtenDataRows = 0;
            $existingErrorsCol = false;

            foreach (self::readRows($inputStream, $inFs, $inLs, $inQc) as $row) {
                if ($columns === null) {
                    $columns = [];
                    foreach ($row as $index => $columnName) {
                        $columns[] = ($columnName === '' || $columnName === '0')
                            ? '_' . ($index + 1)
                            : $columnName;
                    }

                    $existingErrorsCol = array_search(ReprojectHandler::COLUMN_NAME_ERRORS, $columns, true);
                    self::addMissingOutputColumns($columns, $output);

                    if ($alwaysIncludeErrors) {
                        $errorsColumnIndex = self::getOrCreateColumn($columns, ReprojectHandler::COLUMN_NAME_ERRORS);
                    } elseif ($existingErrorsCol !== false) {
                        $errorsColumnIndex = (int) $existingErrorsCol;
                    }

                    self::writeCsvRow($activeStream, $columns, $outFs, $outQc, $outLs);
                    continue;
                }

                $rowErrors = [];
                $inputGeometry = self::readInputGeometry($input, $columns, $row);
                $reprojectedGeometry = self::reprojectGeometry($input, $output, $inputGeometry, $rowErrors);

                $targetWidth = count($columns);
                while (count($row) < $targetWidth) {
                    $row[] = '';
                }

                self::writeReprojectedGeometry($output, $reprojectedGeometry, $rowErrors, $row, $columns);

                if ($rowErrors !== []) {
                    if (!$hadAnyError) {
                        $hadAnyError = true;
                        $needsColumnAdded = $errorsColumnIndex === null;
                        $needsPriorRewrite = $needsColumnAdded || ($existingErrorsCol !== false && !$alwaysIncludeErrors && $writtenDataRows > 0);

                        if ($needsColumnAdded) {
                            $errorsColumnIndex = self::getOrCreateColumn($columns, ReprojectHandler::COLUMN_NAME_ERRORS);
                        }

                        if ($needsPriorRewrite) {
                            [$secondaryPath, $secondaryStream] = self::rewriteWithErrorsColumn(
                                $activeStream,
                                $columns,
                                $errorsColumnIndex,
                                $needsColumnAdded,
                                $outFs,
                                $outQc,
                                $outLs,
                            );

                            fclose($activeStream);
                            @unlink($activePath);

                            $activePath = $secondaryPath;
                            $activeStream = $secondaryStream;
                            $secondaryPath = null;
                            $secondaryStream = null;
                        }
                    }

                    while (count($row) <= $errorsColumnIndex) {
                        $row[] = '';
                    }
                    $row[$errorsColumnIndex] = implode(',', $rowErrors);
                } elseif ($hadAnyError || $alwaysIncludeErrors) {
                    while (count($row) <= $errorsColumnIndex) {
                        $row[] = '';
                    }
                    $row[$errorsColumnIndex] = '';
                }

                self::writeCsvRow($activeStream, $row, $outFs, $outQc, $outLs);
                $writtenDataRows++;
                $processedRows++;
            }

            if (fflush($activeStream) === false) {
                throw new RuntimeException('Unable to flush temporary CSV file');
            }

            $closed = fclose($activeStream);
            $activeStream = null;
            if ($closed === false) {
                throw new RuntimeException('Unable to close temporary CSV file');
            }

            $succeeded = true;

            return ['path' => $activePath, 'rows' => $processedRows];
        } finally {
            if (is_resource($secondaryStream)) {
                @fclose($secondaryStream);
            }
            if ($secondaryPath !== null) {
                @unlink($secondaryPath);
            }
            if (is_resource($activeStream)) {
                @fclose($activeStream);
            }
            if (!$succeeded) {
                @unlink($activePath);
            }
        }
    }

    /**
     * Stream-copy already-written rows into a new temp file with the `errors` column added/cleared.
     *
     * @param resource $sourceStream
     * @param list<string> $newColumns
     *
     * @return array{0: string, 1: resource}
     */
    private static function rewriteWithErrorsColumn(
        $sourceStream,
        array $newColumns,
        int $errorsColumnIndex,
        bool $appendColumn,
        string $fs,
        string $qc,
        string $ls,
    ): array {
        if (fflush($sourceStream) === false || rewind($sourceStream) === false) {
            throw new RuntimeException('Unable to rewind temporary CSV file');
        }

        $newPath = tempnam(sys_get_temp_dir(), 'pulp-geocsv-');
        if ($newPath === false) {
            throw new RuntimeException('Unable to create temporary CSV file');
        }

        $newStream = @fopen($newPath, 'wb');
        if ($newStream === false) {
            @unlink($newPath);
            throw new RuntimeException('Unable to open temporary CSV file "' . $newPath . '"');
        }

        try {
            self::writeCsvRow($newStream, $newColumns, $fs, $qc, $ls);

            $skippedHeader = false;
            foreach (self::readRows($sourceStream, $fs, $ls, $qc) as $priorRow) {
                if (!$skippedHeader) {
                    $skippedHeader = true;
                    continue;
                }

                if ($appendColumn) {
                    while (count($priorRow) < $errorsColumnIndex) {
                        $priorRow[] = '';
                    }
                    $priorRow[$errorsColumnIndex] = '';
                } else {
                    while (count($priorRow) <= $errorsColumnIndex) {
                        $priorRow[] = '';
                    }
                    $priorRow[$errorsColumnIndex] = '';
                }

                self::writeCsvRow($newStream, $priorRow, $fs, $qc, $ls);
            }

            return [$newPath, $newStream];
        } catch (Throwable $err) {
            @fclose($newStream);
            @unlink($newPath);
            throw $err;
        }
    }

    /**
     * @param list<string> $columns
     */
    private static function addMissingOutputColumns(array &$columns, ProjectionInfo $output): void
    {
        switch ($output->getColumnType()) {
            case ProjectionInfo::TYPE_X_Y:
                self::getOrCreateColumn($columns, (string) $output->getColumnNameX());
                self::getOrCreateColumn($columns, (string) $output->getColumnNameY());
                break;
            case ProjectionInfo::TYPE_XY:
                self::getOrCreateColumn($columns, (string) $output->getColumnNameXY());
                break;
            case ProjectionInfo::TYPE_WKT:
                self::getOrCreateColumn($columns, (string) $output->getColumnNameWKT());
                break;
        }
    }

    /**
     * @param list<string> $columns
     */
    private static function getOrCreateColumn(array &$columns, string $columnName): int
    {
        $index = array_search($columnName, $columns, true);
        if ($index !== false) {
            return (int) $index;
        }

        $columns[] = $columnName;

        return count($columns) - 1;
    }

    /**
     * @param list<string> $columns
     */
    private static function getColumnIndexOrThrow(array $columns, string $columnName): int
    {
        $index = array_search($columnName, $columns, true);
        if ($index === false) {
            throw new ReprojectMissingColumnException('Missing column: "' . $columnName . '"');
        }

        return (int) $index;
    }

    /**
     * @param list<string> $columns
     * @param list<string> $row
     *
     * @return array<string, mixed>|null
     */
    private static function readInputGeometry(ProjectionInfo $input, array $columns, array $row): ?array
    {
        $decimalSeparator = $input->getDecimalSeparator();

        switch ($input->getColumnType()) {
            case ProjectionInfo::TYPE_X_Y:
                $xIndex = self::getColumnIndexOrThrow($columns, (string) $input->getColumnNameX());
                $yIndex = self::getColumnIndexOrThrow($columns, (string) $input->getColumnNameY());
                $x = $row[$xIndex] ?? null;
                $y = $row[$yIndex] ?? null;
                if ($x === null || $x === '' || $y === null || $y === '') {
                    return null;
                }

                return [
                    'type' => 'Point',
                    'coordinates' => [
                        self::parseFloat($x, $decimalSeparator),
                        self::parseFloat($y, $decimalSeparator),
                    ],
                ];

            case ProjectionInfo::TYPE_XY:
                $coordinateSeparator = $input->getCoordinateSeparator();
                $index = self::getColumnIndexOrThrow($columns, (string) $input->getColumnNameXY());
                $raw = trim((string) ($row[$index] ?? ''));
                if ($raw === '' || $coordinateSeparator === '') {
                    return null;
                }

                $parts = explode($coordinateSeparator, $raw);
                if (count($parts) < 2) {
                    return null;
                }

                $chunkSize = (int) ceil(count($parts) / 2);
                $chunks = array_chunk($parts, $chunkSize);
                $xStr = implode($coordinateSeparator, $chunks[0]);
                $yStr = implode($coordinateSeparator, $chunks[1]);

                return [
                    'type' => 'Point',
                    'coordinates' => [
                        self::parseFloat($xStr, $decimalSeparator),
                        self::parseFloat($yStr, $decimalSeparator),
                    ],
                ];

            case ProjectionInfo::TYPE_WKT:
                $index = self::getColumnIndexOrThrow($columns, (string) $input->getColumnNameWKT());
                $wktString = $row[$index] ?? null;
                if ($wktString === null || $wktString === '') {
                    return null;
                }

                try {
                    $geometry = geoPHP::load($wktString, 'wkt');
                    if ($geometry !== null) {
                        $geoJson = (new GeoJSON())->write($geometry, true);

                        return is_array($geoJson) ? $geoJson : null;
                    }
                } catch (Throwable) {
                }

                return null;

            default:
                return null;
        }
    }

    /**
     * @param array<string, mixed>|null $inputGeometry
     * @param list<string> $errors
     *
     * @return array<string, mixed>|null
     */
    private static function reprojectGeometry(
        ProjectionInfo $input,
        ProjectionInfo $output,
        ?array $inputGeometry,
        array &$errors,
    ): ?array {
        if ($inputGeometry === null) {
            return null;
        }

        try {
            $reprojected = GeoJsonReproject::reproject(
                $inputGeometry,
                $output->getProjection(),
                ['srcProj' => $input->getProjection()]
            );

            return is_array($reprojected) ? $reprojected : null;
        } catch (Exception $exception) {
            $errorMessage = str_replace('geocent:', '', $exception->getMessage());
            $errorMessage = preg_replace('/lat\b/', 'Breitengrad', $errorMessage);
            $errorMessage = preg_replace('/lon\b/', 'Längengrad', (string) $errorMessage);
            $errorMessage = str_replace('out of range', 'außerhalb des erlaubten Wertebreichs', (string) $errorMessage);
            $errors[] = 'Projizierungsfehler: ' . str_replace('geocent:', '', $errorMessage);

            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $reprojectedGeometry
     * @param list<string> $errors
     * @param list<string> $row
     * @param list<string> $columns
     */
    private static function writeReprojectedGeometry(
        ProjectionInfo $output,
        ?array $reprojectedGeometry,
        array &$errors,
        array &$row,
        array $columns,
    ): void {
        switch ($output->getColumnType()) {
            case ProjectionInfo::TYPE_X_Y:
                $x = '';
                $y = '';

                if ($reprojectedGeometry === null) {
                    $errors[] = ReprojectHandler::ERROR_PROJECTION_RETURNED_NULL;
                } elseif (($reprojectedGeometry['type'] ?? null) !== 'Point') {
                    $errors[] = ReprojectHandler::ERROR_UNSUPPORTED_GEOMETRY_TYPE_FOR_OUTPUT_COLUMN_TYPE;
                } else {
                    $coords = $reprojectedGeometry['coordinates'];
                    $x = str_replace('.', $output->getDecimalSeparator(), (string) $coords[0]);
                    $y = str_replace('.', $output->getDecimalSeparator(), (string) $coords[1]);
                }

                $outputXColumnIndex = self::getColumnIndexOrThrow($columns, (string) $output->getColumnNameX());
                $outputYColumnIndex = self::getColumnIndexOrThrow($columns, (string) $output->getColumnNameY());
                $row[$outputXColumnIndex] = $x;
                $row[$outputYColumnIndex] = $y;
                break;

            case ProjectionInfo::TYPE_XY:
                $xy = '';

                if ($reprojectedGeometry === null) {
                    $errors[] = ReprojectHandler::ERROR_PROJECTION_RETURNED_NULL;
                } elseif (($reprojectedGeometry['type'] ?? null) !== 'Point') {
                    $errors[] = ReprojectHandler::ERROR_UNSUPPORTED_GEOMETRY_TYPE_FOR_OUTPUT_COLUMN_TYPE;
                } else {
                    $coords = $reprojectedGeometry['coordinates'];
                    $x = str_replace('.', $output->getDecimalSeparator(), (string) $coords[0]);
                    $y = str_replace('.', $output->getDecimalSeparator(), (string) $coords[1]);
                    $xy = implode($output->getCoordinateSeparator(), [$x, $y]);
                }

                $outputXYColumnIndex = self::getColumnIndexOrThrow($columns, (string) $output->getColumnNameXY());
                $row[$outputXYColumnIndex] = $xy;
                break;

            case ProjectionInfo::TYPE_WKT:
                $outputWKTColumnIndex = self::getColumnIndexOrThrow($columns, (string) $output->getColumnNameWKT());
                $wktString = '';
                if ($reprojectedGeometry !== null) {
                    try {
                        $geometry = geoPHP::load(json_encode($reprojectedGeometry, JSON_THROW_ON_ERROR), 'geojson');
                        if ($geometry !== null) {
                            $wktString = (new WKT())->write($geometry);
                        }
                    } catch (Throwable) {
                    }
                }
                $row[$outputWKTColumnIndex] = $wktString;
                break;
        }
    }

    private static function parseFloat(string|int|float|null $value, string $decimalSeparator = '.'): ?float
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        $str = trim((string) $value);

        foreach (ReprojectHandler::KNOWN_NUMBER_SEPARATORS as $knownSeparator) {
            if ($knownSeparator !== $decimalSeparator) {
                $str = str_replace($knownSeparator, '', $str);
            }
        }

        if ($decimalSeparator !== '.') {
            $str = preg_replace('/' . preg_quote($decimalSeparator, '/') . '(\d*?)$/', '.$1', $str);
            $str = preg_replace('/' . preg_quote($decimalSeparator, '/') . '/', '', (string) $str);
        }

        return (float) $str;
    }

    /**
     * @param resource $stream
     * @return Generator<int, list<string>, void, void>
     */
    private static function readRows(
        $stream,
        string $fieldSeparator,
        string $lineSeparator,
        string $quoteChar,
    ): Generator {
        $isFirstRow = true;

        if ($lineSeparator === "\n" || $lineSeparator === "\r\n") {
            while (($row = fgetcsv($stream, 0, $fieldSeparator, $quoteChar, '')) !== false) {
                if ($row === [null]) {
                    continue;
                }

                yield self::normalizeRow($row, $isFirstRow);
                $isFirstRow = false;
            }

            return;
        }

        if ($lineSeparator === '') {
            throw new RuntimeException('Line separator must not be empty');
        }

        $buffer = '';
        $sepLen = strlen($lineSeparator);

        while (!feof($stream)) {
            $chunk = @fread($stream, 65536);
            if ($chunk === false) {
                throw new RuntimeException('Unable to read CSV stream');
            }
            if ($chunk === '') {
                break;
            }

            $buffer .= $chunk;

            while (($sepPos = strpos($buffer, $lineSeparator)) !== false) {
                $line = substr($buffer, 0, $sepPos);
                $buffer = substr($buffer, $sepPos + $sepLen);
                if ($line === '') {
                    continue;
                }

                $items = str_getcsv($line, $fieldSeparator, $quoteChar, '');
                yield self::normalizeRow($items, $isFirstRow);
                $isFirstRow = false;
            }
        }

        if ($buffer !== '') {
            $items = str_getcsv($buffer, $fieldSeparator, $quoteChar, '');
            yield self::normalizeRow($items, $isFirstRow);
        }
    }

    /**
     * @param array<int, string|null> $row
     * @return list<string>
     */
    private static function normalizeRow(array $row, bool $stripBom): array
    {
        $normalized = [];
        foreach (array_values($row) as $index => $item) {
            $value = (string) ($item ?? '');
            if ($stripBom && $index === 0 && str_starts_with($value, "\xEF\xBB\xBF")) {
                $value = substr($value, 3);
            }
            if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
                $value = mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
            }
            $normalized[] = $value;
        }

        return $normalized;
    }

    /**
     * @param resource $stream
     * @param list<string> $fields
     */
    private static function writeCsvRow(
        $stream,
        array $fields,
        string $delimiter,
        string $enclosure,
        string $eol,
    ): void {
        if (fputcsv($stream, $fields, $delimiter, $enclosure, '', $eol) === false) {
            throw new RuntimeException('Unable to write CSV row');
        }
    }

    /**
     * @param resource $handle
     */
    private static function writeAll($handle, string $data): void
    {
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $chunk = $written === 0 ? $data : substr($data, $written);
            $bytes = @fwrite($handle, $chunk);
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('Unable to write CSV output stream');
            }
            $written += $bytes;
        }
    }
}
