<?php

declare(strict_types=1);

use OpenMapsight\pulp\File;
use PHPUnit\Framework\TestCase;

class FileTest extends TestCase
{
    public function testGetterNull(): void
    {
        $f = new File('fileName');
        $f->content = 'fileContent';

        $this->assertSame('fileName', $f->fileName);
        $this->assertSame('fileContent', $f->content);
        $this->assertNull($f->nonexistent);
    }

    public function testIsset(): void
    {
        $f = new File('fileName');
        $f->content = 'fileContent';
        $f->myProperty = 'foobar';

        $this->assertTrue(isset($f->myProperty));
        $this->assertTrue(isset($f->content));
        $this->assertFalse(isset($f->nonexistent));
    }

    public function testUnset(): void
    {
        $f = new File('fileName');
        $f->content = 'fileContent';
        $f->myProperty = 'foobar';

        $this->assertTrue(isset($f->myProperty));
        unset($f->myProperty);
        $this->assertFalse(isset($f->myProperty));
        $this->assertNull($f->myProperty);
        $this->assertFalse(isset($f->myProperty));
    }

    public function testFromPathLoadsContentLazily(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmpFile);
        file_put_contents($tmpFile, 'originalContent');

        try {
            $f = File::fromPath($tmpFile, 'file.txt');
            file_put_contents($tmpFile, 'updatedContent');

            $this->assertSame('updatedContent', $f->content);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testStreamReadsFromPathWithoutTouchingContent(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmpFile);
        file_put_contents($tmpFile, 'streamContent');

        try {
            $f = File::fromPath($tmpFile, 'file.txt');
            $stream = $f->stream();

            try {
                $this->assertSame('streamContent', stream_get_contents($stream));
            } finally {
                fclose($stream);
            }
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testFromPathCanUnlinkWhenReleased(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmpFile);
        file_put_contents($tmpFile, 'owned');

        $f = File::fromPath($tmpFile, 'file.txt', true);
        $this->assertSame('owned', $f->content);
        $this->assertFileExists($tmpFile);

        unset($f);

        $this->assertFileDoesNotExist($tmpFile);
    }

    public function testOwnedPathSurvivesUntilTheLastCloneIsReleased(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmpFile);
        file_put_contents($tmpFile, 'owned');

        $original = File::fromPath($tmpFile, 'file.txt', true);
        $clone = clone $original;

        unset($original);
        $this->assertFileExists($tmpFile);
        $this->assertSame('owned', $clone->content);

        unset($clone);

        $this->assertFileDoesNotExist($tmpFile);
    }

    public function testStreamFromGeneratedContent(): void
    {
        $f = new File('file.txt');
        $f->content = 'generatedContent';

        $stream = $f->stream();

        try {
            $this->assertSame('generatedContent', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testStreamRejectsNonStringContent(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to create stream from non-string file content');

        $f = new File('file.txt');
        $f->content = ['not streamable'];
        $f->stream();
    }

    public function testSetContentPathReplacesBackingFileAndPreservesMetadata(): void
    {
        $tmp1 = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $tmp2 = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmp1);
        $this->assertIsString($tmp2);
        file_put_contents($tmp1, 'first');
        file_put_contents($tmp2, 'second');

        $f = File::fromPath($tmp1, 'data.txt', true);
        $f->customTag = 'keep-me';

        $this->assertTrue($f->isPathBacked());
        $this->assertFalse($f->hasStringContent());
        $this->assertSame($tmp1, $f->getContentPath());

        $f->setContentPath($tmp2, true);

        $this->assertFileDoesNotExist($tmp1);
        $this->assertFileExists($tmp2);
        $this->assertTrue($f->isPathBacked());
        $this->assertSame($tmp2, $f->getContentPath());
        $this->assertSame('keep-me', $f->customTag);
        $this->assertSame('second', $f->content);

        unset($f);
        gc_collect_cycles();

        $this->assertFileDoesNotExist($tmp2);
    }

    public function testSetContentPathWithTheOwnedPathKeepsTheBackingFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmp);
        file_put_contents($tmp, 'owned');

        $f = File::fromPath($tmp, 'data.txt', true);
        $clone = clone $f;

        $f->setContentPath($tmp, true);
        $this->assertFileExists($tmp);

        unset($clone);
        gc_collect_cycles();
        $this->assertFileExists($tmp);
        $this->assertSame('owned', $f->content);

        unset($f);
        gc_collect_cycles();
        $this->assertFileDoesNotExist($tmp);
    }

    public function testSetContentPathCanReleaseOwnershipOfTheOwnedPath(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmp);
        file_put_contents($tmp, 'owned');

        try {
            $f = File::fromPath($tmp, 'data.txt', true);
            $f->setContentPath($tmp);

            unset($f);
            gc_collect_cycles();
            $this->assertFileExists($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public function testSettingStringContentClearsPathBackedState(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pulp-file-test-');
        $this->assertIsString($tmp);
        file_put_contents($tmp, 'disk');

        $f = File::fromPath($tmp, 'data.txt', true);
        $this->assertTrue($f->isPathBacked());

        $f->content = 'memory';

        $this->assertFalse($f->isPathBacked());
        $this->assertTrue($f->hasStringContent());
        $this->assertNull($f->getContentPath());
        $this->assertFileDoesNotExist($tmp);
    }
}
