<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

use Generator;
use InvalidArgumentException;
use RuntimeException;

/**
 * Reads CSV records from a stream one at a time, in constant memory per record.
 *
 * Records are split on the line separator only outside enclosed fields, so quoted
 * values may contain it. A UTF-8 BOM at the start of the stream is dropped before
 * parsing. With `"\r\n"` as the separator, bare `"\n"` line endings are accepted too.
 * Each record is parsed with `str_getcsv()` without an escape character; blank
 * records are skipped.
 *
 * @internal Shared by the streaming CSV handlers of Pulp extensions.
 */
final class CsvRecordReader
{
    private const BOM = "\xEF\xBB\xBF";
    private const WHITESPACE = " \t\n\r\v\f";

    /**
     * @param resource $stream
     *
     * @return Generator<int, list<string>, void, void>
     */
    public static function read(
        $stream,
        string $fieldSeparator,
        string $lineSeparator,
        string $quoteChar,
        int $chunkSize = 65536,
    ): Generator {
        if (strlen($fieldSeparator) !== 1 || strlen($quoteChar) !== 1) {
            throw new InvalidArgumentException('Field separator and quote character must be single bytes');
        }
        if ($lineSeparator === '') {
            throw new InvalidArgumentException('Line separator must not be empty');
        }
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be at least 1 byte');
        }

        // str_getcsv() drops the "\r" left at the end of a record.
        $separator = $lineSeparator === "\r\n" ? "\n" : $lineSeparator;
        $separatorLength = strlen($separator);
        $separatorStart = $separator[0];
        $stopChars = $fieldSeparator . $separatorStart;

        $buffer = '';
        $recordStart = 0;
        $pos = 0;
        $inQuotes = false;
        $afterClosingQuote = false;
        $atFieldStart = true;
        $eof = false;
        $bomChecked = false;

        while (true) {
            if (!$eof) {
                $chunk = @fread($stream, $chunkSize);
                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    throw new RuntimeException('Unable to read CSV stream');
                }

                if ($chunk === '') {
                    $eof = true;
                } else {
                    if ($recordStart > 0) {
                        $buffer = substr($buffer, $recordStart);
                        $pos -= $recordStart;
                        $recordStart = 0;
                    }
                    $buffer .= $chunk;
                }
            }

            if (!$bomChecked) {
                if (!$eof && strlen($buffer) < strlen(self::BOM)) {
                    continue;
                }
                if (str_starts_with($buffer, self::BOM)) {
                    $buffer = substr($buffer, strlen(self::BOM));
                }
                $bomChecked = true;
            }

            $length = strlen($buffer);
            while ($pos < $length) {
                if ($inQuotes) {
                    $quotePos = strpos($buffer, $quoteChar, $pos);
                    if ($quotePos === false) {
                        $pos = $length;
                        break;
                    }

                    $inQuotes = false;
                    $afterClosingQuote = true;
                    $pos = $quotePos + 1;
                    continue;
                }

                $char = $buffer[$pos];

                if ($afterClosingQuote) {
                    $afterClosingQuote = false;
                    if ($char === $quoteChar) {
                        // Doubled quote inside an enclosed field.
                        $inQuotes = true;
                        $pos++;
                        continue;
                    }
                }

                if ($char === $separatorStart) {
                    if (!$eof && $length - $pos < $separatorLength) {
                        // A separator may continue in the next chunk.
                        break;
                    }

                    if ($separatorLength === 1 || substr_compare($buffer, $separator, $pos, $separatorLength) === 0) {
                        $record = substr($buffer, $recordStart, $pos - $recordStart);
                        $pos += $separatorLength;
                        $recordStart = $pos;
                        $atFieldStart = true;

                        $row = self::parseRecord($record, $fieldSeparator, $quoteChar);
                        if ($row !== null) {
                            yield $row;
                        }
                        continue;
                    }
                }

                if ($char === $fieldSeparator) {
                    $atFieldStart = true;
                    $pos++;
                    continue;
                }

                if ($atFieldStart) {
                    // Like str_getcsv(), allow whitespace before an opening quote.
                    if ($char === $quoteChar) {
                        $inQuotes = true;
                        $atFieldStart = false;
                        $pos++;
                        continue;
                    }
                    if (str_contains(self::WHITESPACE, $char)) {
                        $pos++;
                        continue;
                    }
                    $atFieldStart = false;
                }

                // Quotes inside an unquoted field are literal.
                $pos += 1 + strcspn($buffer, $stopChars, $pos + 1);
            }

            if ($eof) {
                if ($recordStart < $length) {
                    $row = self::parseRecord(substr($buffer, $recordStart), $fieldSeparator, $quoteChar);
                    if ($row !== null) {
                        yield $row;
                    }
                }

                return;
            }
        }
    }

    /**
     * @return list<string>|null
     */
    private static function parseRecord(string $record, string $fieldSeparator, string $quoteChar): ?array
    {
        if ($record === '') {
            return null;
        }

        $items = str_getcsv($record, $fieldSeparator, $quoteChar, '');
        if ($items === [null]) {
            return null;
        }

        return array_map(static fn(?string $item): string => $item ?? '', $items);
    }
}
