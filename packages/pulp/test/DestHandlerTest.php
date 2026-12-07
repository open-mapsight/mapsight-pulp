<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use org\bovigo\vfs\vfsStream;
use org\bovigo\vfs\vfsStreamContent;
use PHPUnit\Framework\TestCase;

class DestHandlerFailingReadStreamWrapper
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
        if ($this->reads === 1) {
            return str_repeat('partial-payload-', 256);
        }

        return false;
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

class DestHandlerFailingStreamFile extends File
{
    public function stream()
    {
        $stream = fopen('pulpfailread://midway', 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open failing stream');
        }

        return $stream;
    }
}

class DestHandlerPermissionProbeStreamWrapper
{
    public $context;

    public static string $probeDirectory = '';

    /** @var list<int> */
    public static array $tempFileModes = [];

    private bool $done = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->done = false;

        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->done) {
            return '';
        }

        clearstatcache();
        foreach (glob(self::$probeDirectory . '/.*.pulp-tmp-*') ?: [] as $tmpPath) {
            self::$tempFileModes[] = fileperms($tmpPath) & 0o777;
        }
        $this->done = true;

        return 'secret';
    }

    public function stream_eof(): bool
    {
        return $this->done;
    }

    public function stream_stat(): array
    {
        return [];
    }
}

class DestHandlerPermissionProbeFile extends File
{
    public function stream()
    {
        $stream = fopen('pulppermprobe://payload', 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open probe stream');
        }

        return $stream;
    }
}

class DestHandlerTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        if (in_array('pulpfailread', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('pulpfailread');
        }

        foreach ($this->tmpDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tmpDirs = [];
    }

    public function test(): void
    {
        $fs = vfsStream::setup();

        $f1 = new File('fileName.txt');
        $f1->content = 'fileContent';

        Pulp::start()
            ->pipe(Pulp::src($f1))
            ->pipe(Pulp::dest($fs->url()))
            ->run();

        $this->assertTrue($fs->hasChild('fileName.txt'));
        $this->assertSame(
            'fileContent',
            $fs->getChild('fileName.txt')->getContent()
        );
        $this->assertSame(['fileName.txt'], array_map(static fn(vfsStreamContent $child): string => $child->getName(), $fs->getChildren()));
    }

    public function testNestedDirs(): void
    {
        $fs = vfsStream::setup();

        $f1 = new File('a/b/fileName.txt');
        $f1->content = 'fileContent';

        Pulp::start()
            ->pipe(Pulp::src($f1))
            ->pipe(Pulp::dest($fs->url()))
            ->run();

        $this->assertTrue($fs->hasChild('a/b/fileName.txt'));
        $this->assertSame(
            'fileContent',
            $fs->getChild('a/b/fileName.txt')->getContent()
        );
    }

    public function testAtomicOverwriteReplacesExistingFileWithNoLeftoverTempFiles(): void
    {
        $dir = $this->createTempDir();
        $target = $dir . '/data.json';
        file_put_contents($target, '{"version":1}');
        chmod($target, 0o640);
        $originalInode = fileinode($target);

        $file = new File('data.json');
        $file->content = '{"version":2}';

        $results = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::dest($dir, ['flush' => true]))
            ->run();

        $this->assertCount(1, $results);
        $this->assertSame('{"version":2}', file_get_contents($target));
        clearstatcache(true, $target);
        $this->assertNotSame($originalInode, fileinode($target));
        $this->assertSame(0o640, fileperms($target) & 0o777);
        $this->assertSame(['data.json'], $this->listEntries($dir));
    }

    public function testExistingTargetIsPreservedWhenStreamReadFailsMidWay(): void
    {
        stream_wrapper_register('pulpfailread', DestHandlerFailingReadStreamWrapper::class);

        $dir = $this->createTempDir();
        $target = $dir . '/published.json';
        file_put_contents($target, '{"stable":true}');

        $failingFile = new DestHandlerFailingStreamFile('published.json');

        try {
            Pulp::start()
                ->pipe(Pulp::src($failingFile))
                ->pipe(Pulp::dest($dir))
                ->run();
            $this->fail('Expected write failure');
        } catch (RuntimeException $err) {
            $this->assertStringContainsString('Writing file "published.json" failed', $err->getMessage());
        }

        $this->assertSame('{"stable":true}', file_get_contents($target));
        $this->assertSame(['published.json'], $this->listEntries($dir));
    }

    public function testExistingTargetIsPreservedWhenWriteQuotaFailsMidWay(): void
    {
        $fs = vfsStream::setup('root');
        $original = str_repeat('A', 64);
        vfsStream::newFile('target.bin')->at($fs)->setContent($original);

        // Allow enough space for the existing 64-byte file plus only 16 extra bytes
        // so the temp file write fails mid-way.
        vfsStream::setQuota(80);

        $file = new File('target.bin');
        $file->content = str_repeat('B', 200);

        try {
            Pulp::start()
                ->pipe(Pulp::src($file))
                ->pipe(Pulp::dest($fs->url()))
                ->run();
            $this->fail('Expected quota write failure');
        } catch (RuntimeException $err) {
            $this->assertStringContainsString('Writing file "target.bin" failed', $err->getMessage());
        }

        $this->assertSame($original, $fs->getChild('target.bin')->getContent());
        $this->assertSame(['target.bin'], array_map(static fn(vfsStreamContent $child): string => $child->getName(), $fs->getChildren()));
    }

    public function testTempFileCleanedUpWhenRenameFailsOntoDirectory(): void
    {
        $dir = $this->createTempDir();
        mkdir($dir . '/nested/occupied', 0o775, true);

        $file = new File('nested/occupied');
        $file->content = 'payload';

        try {
            Pulp::start()
                ->pipe(Pulp::src($file))
                ->pipe(Pulp::dest($dir))
                ->run();
            $this->fail('Expected rename failure');
        } catch (RuntimeException $err) {
            $this->assertStringContainsString('Writing file "nested/occupied" failed', $err->getMessage());
        }

        $this->assertSame(['occupied'], $this->listEntries($dir . '/nested'));
    }

    public function testStreamsPathBackedFileWithoutLoadingContentIntoMemory(): void
    {
        $srcDir = $this->createTempDir();
        $destDir = $this->createTempDir();
        $srcPath = $srcDir . '/payload.bin';

        // 2 MiB binary payload containing NUL bytes and arbitrary byte values
        $chunk = '';
        for ($i = 0; $i < 256; $i++) {
            $chunk .= chr($i);
        }
        $block = str_repeat($chunk, 256); // 64 KiB
        $h = fopen($srcPath, 'wb');
        $this->assertIsResource($h);
        for ($i = 0; $i < 32; $i++) {
            fwrite($h, $block);
        }
        fclose($h);

        $file = File::fromPath($srcPath, 'sub/payload.bin');
        $this->assertTrue($file->isPathBacked());

        $results = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::dest($destDir))
            ->run();

        $this->assertCount(1, $results);
        $this->assertTrue($results[0]->isPathBacked());
        $destPath = $destDir . '/sub/payload.bin';
        $this->assertFileExists($destPath);
        $this->assertSame(hash_file('sha256', $srcPath), hash_file('sha256', $destPath));
        $this->assertSame(['payload.bin'], $this->listEntries($destDir . '/sub'));
    }

    public function testInPlaceOverwriteDoesNotTruncateSourceFile(): void
    {
        $dir = $this->createTempDir();
        $path = $dir . '/same.txt';
        file_put_contents($path, 'keep-my-bytes');

        Pulp::start()
            ->pipe(Pulp::srcFile($path, 'same.txt'))
            ->pipe(Pulp::dest($dir))
            ->run();

        $this->assertSame('keep-my-bytes', file_get_contents($path));
        $this->assertSame(['same.txt'], $this->listEntries($dir));
    }

    public function testTemporaryFileIsPrivateAndTargetPermissionsArePreserved(): void
    {
        $dir = $this->createTempDir();
        $target = $dir . '/private.txt';
        file_put_contents($target, 'old');
        chmod($target, 0o600);

        if (!in_array('pulppermprobe', stream_get_wrappers(), true)) {
            stream_wrapper_register('pulppermprobe', DestHandlerPermissionProbeStreamWrapper::class);
        }
        DestHandlerPermissionProbeStreamWrapper::$probeDirectory = $dir;
        DestHandlerPermissionProbeStreamWrapper::$tempFileModes = [];

        $previousUmask = umask(0o022);
        try {
            Pulp::start()
                ->pipe(Pulp::src(new DestHandlerPermissionProbeFile('private.txt')))
                ->pipe(Pulp::dest($dir))
                ->run();

            Pulp::start()
                ->pipe(Pulp::src(new DestHandlerPermissionProbeFile('public.txt')))
                ->pipe(Pulp::dest($dir))
                ->run();
        } finally {
            umask($previousUmask);
        }

        $this->assertSame([0o600, 0o600], DestHandlerPermissionProbeStreamWrapper::$tempFileModes);
        clearstatcache();
        $this->assertSame('secret', file_get_contents($target));
        $this->assertSame(0o600, fileperms($target) & 0o777);
        $this->assertSame(0o644, fileperms($dir . '/public.txt') & 0o777);
        $this->assertSame(['private.txt', 'public.txt'], $this->listEntries($dir));
    }

    public function testWritesThroughSymlinkedTarget(): void
    {
        $dir = $this->createTempDir();
        $realDir = $this->createTempDir();
        $realTarget = $realDir . '/real.txt';
        file_put_contents($realTarget, 'old');
        symlink($realTarget, $dir . '/link.txt');

        $file = new File('link.txt');
        $file->content = 'new';

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::dest($dir))
            ->run();

        $this->assertTrue(is_link($dir . '/link.txt'));
        $this->assertSame('new', file_get_contents($realTarget));
        $this->assertSame(['real.txt'], $this->listEntries($realDir));
    }

    public function testHandleLogicallyEmptyOption(): void
    {
        $dir = $this->createTempDir();
        $target = $dir . '/empty.json';

        $file = new File('empty.json');
        $file->content = 'ignored';
        $file->isLogicallyEmpty = true;

        // When target does not exist yet, logicallyEmptyContent is written.
        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::dest($dir, [
                'handleLogicallyEmpty' => true,
                'logicallyEmptyContent' => '{}',
            ]))
            ->run();

        $this->assertSame('{}', file_get_contents($target));
        $inodeAfterFirst = fileinode($target);

        // When target already has matching length, write is skipped (inode unchanged).
        $file2 = new File('empty.json');
        $file2->content = 'ignored';
        $file2->isLogicallyEmpty = true;

        Pulp::start()
            ->pipe(Pulp::src($file2))
            ->pipe(Pulp::dest($dir, [
                'handleLogicallyEmpty' => true,
                'logicallyEmptyContent' => '{}',
            ]))
            ->run();

        clearstatcache(true, $target);
        $this->assertSame($inodeAfterFirst, fileinode($target));
    }

    public function testSkipExceptionsLeavesExistingTargetIntact(): void
    {
        $dir = $this->createTempDir();
        $target = $dir . '/kept.txt';
        file_put_contents($target, 'original');

        $invalid = new File('kept.txt');
        $invalid->content = ['not', 'a', 'string'];

        Pulp::start()
            ->pipe(Pulp::src($invalid))
            ->pipe(Pulp::dest($dir, [
                'skipExceptions' => true,
                'logSkipExceptions' => false,
            ]))
            ->run();

        $this->assertSame('original', file_get_contents($target));
        $this->assertSame(['kept.txt'], $this->listEntries($dir));
    }

    public function testOnWriteCallbackRunsAfterAtomicRename(): void
    {
        $dir = $this->createTempDir();
        $events = [];

        $file = new File('published.geojson');
        $file->content = '{"ok":true}';

        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(Pulp::dest($dir, [
                'onWrite' => static function (string $destPath, File $written) use (&$events): void {
                    $events[] = [
                        'path' => $destPath,
                        'name' => $written->fileName,
                        'exists' => is_file($destPath),
                        'content' => file_get_contents($destPath),
                    ];
                },
            ]))
            ->run();

        $this->assertCount(1, $events);
        $this->assertSame($dir . '/published.geojson', $events[0]['path']);
        $this->assertSame('published.geojson', $events[0]['name']);
        $this->assertTrue($events[0]['exists']);
        $this->assertSame('{"ok":true}', $events[0]['content']);
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/pulp-dest-test-' . uniqid('', true);
        mkdir($dir, 0o775, true);
        $this->tmpDirs[] = $dir;

        return $dir;
    }

    /**
     * @return list<string>
     */
    private function listEntries(string $dir): array
    {
        $entries = scandir($dir);
        if ($entries === false) {
            return [];
        }

        $filtered = array_values(array_filter(
            $entries,
            static fn(string $name): bool => $name !== '.' && $name !== '..'
        ));
        sort($filtered);

        return $filtered;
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
