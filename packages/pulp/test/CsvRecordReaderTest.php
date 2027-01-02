<?php

declare(strict_types=1);

use OpenMapsight\pulp\CsvRecordReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CsvRecordReaderFailingReadStreamWrapper
{
    public $context;
    private int $reads = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->reads = 0;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        $this->reads++;

        return $this->reads === 1 ? "a;b\n1;2\n" : false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_stat(): array
    {
        return [];
    }
}

class CsvRecordReaderTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function newlineDocuments(): iterable
    {
        yield 'plain' => ["a;b\nc;d\n"];
        yield 'crlf and blank lines' => ["a;b\r\nc;d\r\n\r\n"];
        yield 'quoted newline' => ["name;note\n\"Alpha\";\"Line 1\nLine 2\"\n"];
        yield 'doubled and literal quotes' => ["x;\"q\"\"uote\";\"ab\"c\"d\"\n5\" pipe;z\n"];
        yield 'whitespace before quote' => ["  \"spaced;x\" ;y\nlast"];
        yield 'unterminated quote' => ["\"unterminated;\nmore"];
        yield 'empty fields' => ["a;;\n;;\n\n\n"];
    }

    #[DataProvider('newlineDocuments')]
    public function testMatchesFgetcsvForNewlineSeparatedInput(string $csv): void
    {
        $expected = [];
        $stream = $this->streamOf($csv);
        while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
            if ($row !== [null]) {
                $expected[] = array_map(static fn(?string $value): string => $value ?? '', $row);
            }
        }

        foreach ([1, 2, 3, 65536] as $chunkSize) {
            $this->assertSame($expected, $this->read($csv, ';', "\n", $chunkSize), 'chunk size ' . $chunkSize);
            $this->assertSame($expected, $this->read($csv, ';', "\r\n", $chunkSize), 'chunk size ' . $chunkSize);
        }
    }

    public function testSplitsCustomSeparatorsOnlyOutsideQuotes(): void
    {
        foreach ([1, 2, 3, 65536] as $chunkSize) {
            $this->assertSame(
                [['name', 'note'], ['Alpha', 'One|Two']],
                $this->read('name,note|Alpha,"One|Two"|', ',', '|', $chunkSize)
            );
            $this->assertSame(
                [['a', 'b'], ['x<EOL>y', 'z'], ['c', 'd']],
                $this->read('a,b<EOL>"x<EOL>y",z<EOL><EOL>c,d', ',', '<EOL>', $chunkSize)
            );
        }
    }

    public function testStripsBomBeforeParsingQuotedHeader(): void
    {
        foreach ([1, 2, 65536] as $chunkSize) {
            $this->assertSame(
                [['name', 'value'], ['1', '2']],
                $this->read("\xEF\xBB\xBF\"name\";value\n1;2\n", ';', "\n", $chunkSize)
            );
            $this->assertSame(
                [['name', 'value'], ['1', '2']],
                $this->read("\xEF\xBB\xBF\"name\",value|1,2|", ',', '|', $chunkSize)
            );
        }
    }

    public function testThrowsWhenReadFailsBeforeEof(): void
    {
        if (!in_array('pulpcsvfail', stream_get_wrappers(), true)) {
            stream_wrapper_register('pulpcsvfail', CsvRecordReaderFailingReadStreamWrapper::class);
        }

        $stream = fopen('pulpcsvfail://midway', 'rb');
        $this->assertIsResource($stream);

        $rows = [];
        try {
            $this->expectException(RuntimeException::class);
            foreach (CsvRecordReader::read($stream, ';', "\n", '"') as $row) {
                $rows[] = $row;
            }
        } finally {
            fclose($stream);
            $this->assertSame([['a', 'b'], ['1', '2']], $rows);
        }
    }

    /**
     * @return list<list<string>>
     */
    private function read(string $csv, string $fieldSeparator, string $lineSeparator, int $chunkSize): array
    {
        $stream = $this->streamOf($csv);

        try {
            return iterator_to_array(
                CsvRecordReader::read($stream, $fieldSeparator, $lineSeparator, '"', $chunkSize),
                false
            );
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return resource
     */
    private function streamOf(string $content)
    {
        $stream = fopen('php://temp', 'r+b');
        $this->assertIsResource($stream);
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
