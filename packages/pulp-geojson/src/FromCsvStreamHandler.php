<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use Generator;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\CsvRecordReader;
use OpenMapsight\pulp\File;
use OpenMapsight\pulpgeojson\Streaming\FeatureCollectionStreamWriter;
use OpenMapsight\pulpgeojson\Streaming\GeoJsonStreamHelper;

/**
 * Constant-memory streaming CSV-to-GeoJSON FeatureCollection handler.
 *
 * Reads CSV rows one at a time from `$file->stream()`, maps each row into a GeoJSON
 * feature, writes the FeatureCollection incrementally to an ephemeral temp file, and
 * replaces the File's backing path.
 */
class FromCsvStreamHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['fieldSeparator', 'lineSeparator', 'quoteChar', 'rowToFeatureMapper', 'options'];
    }

    public function onFile(File $file): void
    {
        $fieldSeparator = (string) ($this->cp->fieldSeparator ?? ';');
        $lineSeparator = (string) ($this->cp->lineSeparator ?? "\n");
        $quoteChar = (string) ($this->cp->quoteChar ?? '"');
        $mapper = $this->cp->rowToFeatureMapper;
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $jsonFlags = isset($options['jsonFlags']) && is_int($options['jsonFlags'])
            ? $options['jsonFlags']
            : GeoJsonStreamHelper::DEFAULT_JSON_FLAGS;

        GeoJsonStreamHelper::processFile(
            $file,
            static function ($inputStream, $outputStream) use (
                $fieldSeparator,
                $lineSeparator,
                $quoteChar,
                $mapper,
                $jsonFlags,
            ): void {
                self::convertStream(
                    $inputStream,
                    $outputStream,
                    $fieldSeparator,
                    $lineSeparator,
                    $quoteChar,
                    $mapper,
                    $jsonFlags,
                );
            }
        );

        $this->pushFile($file);
    }

    /**
     * Stream a CSV input stream into a GeoJSON FeatureCollection output stream.
     *
     * @param resource $inputStream
     * @param resource $outputStream
     */
    public static function convertStream(
        $inputStream,
        $outputStream,
        string $fieldSeparator = ';',
        string $lineSeparator = "\n",
        string $quoteChar = '"',
        ?callable $rowToFeatureMapper = null,
        int $jsonFlags = GeoJsonStreamHelper::DEFAULT_JSON_FLAGS,
    ): int {
        $mapper = $rowToFeatureMapper ?? FromCsvHandler::defaultRowToFeatureMapper(...);
        $writer = new FeatureCollectionStreamWriter($outputStream, $jsonFlags);
        $writer->writeMember('type', 'FeatureCollection');
        $writer->beginFeatures();

        $columns = null;
        foreach (self::readRows($inputStream, $fieldSeparator, $lineSeparator, $quoteChar) as $row) {
            if ($columns === null) {
                $columns = [];
                foreach ($row as $index => $columnName) {
                    $columns[] = ($columnName === '' || $columnName === '0')
                        ? '_' . ($index + 1)
                        : $columnName;
                }
                continue;
            }

            $feature = $mapper($row, $columns);
            if (is_array($feature) && $feature !== []) {
                $writer->writeFeature($feature);
            }
        }

        $writer->endFeatures();
        $writer->finish();

        return $writer->getFeatureCount();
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
        foreach (CsvRecordReader::read($stream, $fieldSeparator, $lineSeparator, $quoteChar) as $row) {
            yield self::normalizeRow($row);
        }
    }

    /**
     * Match `fromCsv()`: decode ISO-8859-1 fields and remove backslash escapes.
     *
     * @param list<string> $row
     * @return list<string>
     */
    private static function normalizeRow(array $row): array
    {
        $normalized = [];
        foreach ($row as $value) {
            if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
                $value = mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
            }
            $normalized[] = stripslashes($value);
        }

        return $normalized;
    }
}
