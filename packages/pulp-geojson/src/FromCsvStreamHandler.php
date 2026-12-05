<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use Generator;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use OpenMapsight\pulpgeojson\Streaming\FeatureCollectionStreamWriter;
use OpenMapsight\pulpgeojson\Streaming\GeoJsonStreamHelper;
use RuntimeException;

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
}
