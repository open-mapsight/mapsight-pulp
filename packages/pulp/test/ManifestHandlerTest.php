<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use PHPUnit\Framework\TestCase;

class ManifestHandlerTest extends TestCase
{
    private static function file(string $fileName, string $content = ''): File
    {
        $file = new File($fileName);
        $file->content = $content;

        return $file;
    }

    public function testPassesFilesAndAppendsAManifestOfTheirNames(): void
    {
        $a = self::file('feeds/a.json', '{"a":1}');
        $b = self::file('feeds/b.json', '{"b":2}');

        $res = Pulp::start()
            ->pipe(Pulp::manifest('feeds/index.json'))
            ->run([$a, $b]);

        $this->assertCount(3, $res);
        $this->assertSame($a, $res[0]);
        $this->assertSame('{"a":1}', $res[0]->content);
        $this->assertSame($b, $res[1]);
        $this->assertSame('feeds/index.json', $res[2]->fileName);
        $this->assertSame(
            ['files' => [['fileName' => 'feeds/a.json'], ['fileName' => 'feeds/b.json']]],
            $res[2]->content
        );
    }

    public function testEntriesKeepTheOrderOfTheFiles(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::manifest('index.json'))
            ->run([self::file('c.json'), self::file('a.json'), self::file('b.json')]);

        $this->assertSame(
            ['files' => [['fileName' => 'c.json'], ['fileName' => 'a.json'], ['fileName' => 'b.json']]],
            $res[3]->content
        );
    }

    public function testEntryMapperBuildsEntriesAndNullLeavesAFileOut(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::manifest(
                'feeds/index.json',
                static fn(File $file): ?array => str_ends_with($file->fileName, '.json')
                    ? ['href' => basename($file->fileName), 'bytes' => strlen($file->content)]
                    : null,
            ))
            ->run([self::file('feeds/a.json', '[]'), self::file('feeds/notes.txt', 'x'), self::file('feeds/b.json', '{}')]);

        $this->assertSame(['feeds/a.json', 'feeds/notes.txt', 'feeds/b.json', 'feeds/index.json'], array_map(
            static fn(File $f): string => $f->fileName,
            $res
        ), 'files left out of the manifest still pass');
        $this->assertSame(
            ['files' => [['href' => 'a.json', 'bytes' => 2], ['href' => 'b.json', 'bytes' => 2]]],
            $res[3]->content
        );
    }

    public function testDocumentMapperBuildsTheContent(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::manifest(
                'index.json',
                null,
                static fn(array $entries): array => ['version' => 1, 'count' => count($entries), 'feeds' => $entries],
            ))
            ->run([self::file('a.json')]);

        $this->assertSame(['version' => 1, 'count' => 1, 'feeds' => [['fileName' => 'a.json']]], $res[1]->content);
    }

    public function testEmitsAnEmptyManifestWithoutFiles(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::manifest('index.json'))
            ->run();

        $this->assertCount(1, $res);
        $this->assertSame('index.json', $res[0]->fileName);
        $this->assertSame(['files' => []], $res[0]->content);
    }

    public function testDocumentMapperGetsAnEmptyListWithoutEntries(): void
    {
        $received = null;

        $res = Pulp::start()
            ->pipe(Pulp::manifest(
                'index.json',
                static fn(File $file): ?array => null,
                static function (array $entries) use (&$received): array {
                    $received = $entries;

                    return ['items' => $entries];
                },
            ))
            ->run([self::file('a.json')]);

        $this->assertSame([], $received);
        $this->assertSame(['items' => []], $res[1]->content);
    }

    public function testEntriesDescribeFilesAsTheyReachTheManifest(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::manifest('index.json'))
            ->pipe(Pulp::map(static function (File $file): File {
                if ($file->fileName !== 'index.json') {
                    $file->fileName = 'later/' . $file->fileName;
                }

                return $file;
            }))
            ->run([self::file('a.json')]);

        $this->assertSame('later/a.json', $res[0]->fileName);
        $this->assertSame(['files' => [['fileName' => 'a.json']]], $res[1]->content);
    }

    public function testEntryMapperMustReturnAnArrayOrNull(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('manifest() entry mapper must return an array or null, got string for file "a.json"');

        Pulp::start()
            ->pipe(Pulp::manifest('index.json', static fn(File $file): string => $file->fileName))
            ->run([self::file('a.json')]);
    }

    public function testDocumentMapperMustReturnAnArray(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('manifest() document mapper must return an array, got string');

        Pulp::start()
            ->pipe(Pulp::manifest('index.json', null, static fn(array $entries): string => 'nope'))
            ->run([self::file('a.json')]);
    }
}
