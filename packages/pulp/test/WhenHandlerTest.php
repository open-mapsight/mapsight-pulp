<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use PHPUnit\Framework\TestCase;

/**
 * Collects every file and pushes one file with the joined contents at the end.
 */
class WhenHandlerTestJoinHandler extends AbstractHandler
{
    private array $contents = [];

    protected function getConstructorParamDefs(): array
    {
        return ['fileName', 'failOnEnd'];
    }

    public function onFile(File $file): void
    {
        $this->contents[] = $file->content;
    }

    public function onEnd(): void
    {
        if ($this->cp->failOnEnd === true) {
            throw new RuntimeException('join failed');
        }

        $joined = new File($this->cp->fileName);
        $joined->content = implode(',', $this->contents);
        $this->pushFile($joined);
    }
}

/**
 * Pushes each file and a copy with ".copy" appended to its name.
 */
class WhenHandlerTestCopyHandler extends AbstractHandler
{
    public function onFile(File $file): void
    {
        $copy = clone $file;
        $copy->fileName .= '.copy';

        $this->pushFile($file);
        $this->pushFile($copy);
    }
}

class WhenHandlerTest extends TestCase
{
    private static function file(string $fileName, string $content = ''): File
    {
        $file = new File($fileName);
        $file->content = $content;

        return $file;
    }

    /**
     * @param File[] $files
     *
     * @return string[]
     */
    private static function names(array $files): array
    {
        return array_map(static fn(File $f): string => $f->fileName, $files);
    }

    private static function upper(): Closure
    {
        return static fn(Pulp $p): Pulp => $p->pipe(Pulp::map(static function (File $file): File {
            $file->content = strtoupper($file->content);

            return $file;
        }));
    }

    public function testTrueSendsEveryFileThroughTheBranch(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(true, self::upper()))
            ->run([self::file('a.txt', 'a'), self::file('b.txt', 'b')]);

        $this->assertSame(['a.txt', 'b.txt'], self::names($res));
        $this->assertSame(['A', 'B'], array_map(static fn(File $f): string => $f->content, $res));
    }

    public function testFalsePassesFilesThroughAndNeverBuildsTheBranch(): void
    {
        $built = false;
        $a = self::file('a.txt', 'a');

        $res = Pulp::start()
            ->pipe(Pulp::when(false, static function (Pulp $p) use (&$built): Pulp {
                $built = true;

                return $p;
            }))
            ->run([$a]);

        $this->assertFalse($built);
        $this->assertSame([$a], $res);
        $this->assertSame('a', $res[0]->content);
    }

    public function testFalseNeverRunsABranchInstance(): void
    {
        $branch = Pulp::start()->pipe(Pulp::map(static function (File $file): never {
            throw new RuntimeException('must not run');
        }));

        $res = Pulp::start()
            ->pipe(Pulp::when(false, $branch))
            ->run([self::file('a.txt', 'a')]);

        $this->assertSame(['a.txt'], self::names($res));
        $this->assertSame([], $branch->getResultFiles());
    }

    public function testCallableConditionRoutesEachFile(): void
    {
        $seen = [];

        $res = Pulp::start()
            ->pipe(Pulp::when(
                static function (File $file) use (&$seen): bool {
                    $seen[] = $file->fileName;

                    return str_ends_with($file->fileName, '.json');
                },
                self::upper(),
            ))
            ->run([
                self::file('a.json', 'a'),
                self::file('b.txt', 'b'),
                self::file('c.json', 'c'),
                self::file('d.txt', 'd'),
            ]);

        $this->assertSame(['a.json', 'b.txt', 'c.json', 'd.txt'], $seen);
        // Files that do not match pass at once; the branch output follows at the end.
        $this->assertSame(['b.txt', 'd.txt', 'a.json', 'c.json'], self::names($res));
        $this->assertSame(['b', 'd', 'A', 'C'], array_map(static fn(File $f): string => $f->content, $res));
    }

    public function testTheBranchMayRenameAndEmitExtraFiles(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => $file->fileName !== 'keep.txt',
                static fn(Pulp $p): Pulp => $p
                    ->pipe(Pulp::map(static function (File $file): File {
                        $file->fileName = 'renamed-' . $file->fileName;

                        return $file;
                    }))
                    ->pipe(new WhenHandlerTestCopyHandler()),
            ))
            ->run([self::file('a.txt'), self::file('keep.txt'), self::file('b.txt')]);

        $this->assertSame(
            ['keep.txt', 'renamed-a.txt', 'renamed-a.txt.copy', 'renamed-b.txt', 'renamed-b.txt.copy'],
            self::names($res)
        );
    }

    public function testACollectingBranchSeesAllMatchingFiles(): void
    {
        $collected = null;

        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => str_ends_with($file->fileName, '.part'),
                static function (Pulp $p) use (&$collected): Pulp {
                    return $p
                        ->pipe(Pulp::results(static function (array $files) use (&$collected): void {
                            $collected = self::names($files);
                        }))
                        ->pipe(new WhenHandlerTestJoinHandler('all.txt'));
                },
            ))
            ->run([
                self::file('1.part', 'a'),
                self::file('readme.txt', 'r'),
                self::file('2.part', 'b'),
                self::file('3.part', 'c'),
            ]);

        $this->assertSame(['1.part', '2.part', '3.part'], $collected);
        $this->assertSame(['readme.txt', 'all.txt'], self::names($res));
        $this->assertSame('a,b,c', $res[1]->content);
    }

    public function testABranchWithoutMatchingFilesStillEnds(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => false,
                static fn(Pulp $p): Pulp => $p->pipe(new WhenHandlerTestJoinHandler('all.txt')),
            ))
            ->run([self::file('a.txt', 'a')]);

        $this->assertSame(['a.txt', 'all.txt'], self::names($res));
        $this->assertSame('', $res[1]->content);
    }

    public function testABranchWithoutHandlersPassesMatchingFiles(): void
    {
        $a = self::file('a.txt', 'a');

        $res = Pulp::start()
            ->pipe(Pulp::when(true, static fn(Pulp $p): Pulp => $p))
            ->run([$a]);

        $this->assertSame([$a], $res);
    }

    public function testAcceptsAPulpInstanceAsBranch(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => $file->fileName === 'a.txt',
                Pulp::start()->pipe(new WhenHandlerTestCopyHandler()),
            ))
            ->run([self::file('a.txt'), self::file('b.txt')]);

        $this->assertSame(['b.txt', 'a.txt', 'a.txt.copy'], self::names($res));
    }

    public function testDownstreamHandlersRunAfterTheBranch(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(true, self::upper()))
            ->pipe(Pulp::map(static function (File $file): File {
                $file->content .= '!';

                return $file;
            }))
            ->run([self::file('a.txt', 'a')]);

        $this->assertSame('A!', $res[0]->content);
    }

    public function testAFailingBranchFailsTheRun(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('when() branch failed on file "a.txt"');

        Pulp::start()
            ->pipe(Pulp::when(true, static fn(Pulp $p): Pulp => $p->pipe(Pulp::map(static function (File $file): never {
                throw new RuntimeException('broken');
            }))))
            ->run([self::file('a.txt')]);
    }

    public function testABranchFailingAtTheEndFailsTheRun(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('when() branch failed at the end of the stream');

        Pulp::start()
            ->pipe(Pulp::when(true, static fn(Pulp $p): Pulp => $p->pipe(new WhenHandlerTestJoinHandler('all.txt', true))))
            ->run([self::file('a.txt')]);
    }

    public function testSkipExceptionsDropsAllBranchOutputWhenAFileFails(): void
    {
        $branchSaw = [];

        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => str_ends_with($file->fileName, '.json'),
                static function (Pulp $p) use (&$branchSaw): Pulp {
                    return $p->pipe(Pulp::map(static function (File $file) use (&$branchSaw): File {
                        $branchSaw[] = $file->fileName;
                        if ($file->fileName === 'bad.json') {
                            throw new RuntimeException('broken');
                        }

                        return $file;
                    }));
                },
                ['skipExceptions' => true, 'logSkipExceptions' => false],
            ))
            ->run([
                self::file('good.json'),
                self::file('a.txt'),
                self::file('bad.json'),
                self::file('later.json'),
                self::file('b.txt'),
            ]);

        $this->assertSame(['good.json', 'bad.json'], $branchSaw, 'the branch gets no file after it failed');
        $this->assertSame(['a.txt', 'b.txt'], self::names($res), 'no partial branch output');
    }

    public function testSkipExceptionsDropsAllBranchOutputWhenTheEndFails(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => str_ends_with($file->fileName, '.part'),
                static fn(Pulp $p): Pulp => $p
                    ->pipe(new WhenHandlerTestCopyHandler())
                    ->pipe(new WhenHandlerTestJoinHandler('all.txt', true)),
                ['skipExceptions' => true, 'logSkipExceptions' => false],
            ))
            ->run([self::file('1.part', 'a'), self::file('a.txt'), self::file('2.part', 'b')]);

        $this->assertSame(['a.txt'], self::names($res));
    }

    public function testSkipExceptionsCoversBuildingTheBranch(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => $file->fileName === 'a.json',
                static fn(Pulp $p): string => 'no pipeline',
                ['skipExceptions' => true, 'logSkipExceptions' => false],
            ))
            ->run([self::file('a.json'), self::file('b.txt')]);

        $this->assertSame(['b.txt'], self::names($res));
    }

    public function testKeepInputPassesMatchingFilesAndAddsTheBranchOutput(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): bool => str_ends_with($file->fileName, '.part'),
                static fn(Pulp $p): Pulp => self::upper()($p)->pipe(new WhenHandlerTestJoinHandler('all.txt')),
                ['keepInput' => true],
            ))
            ->run([self::file('1.part', 'a'), self::file('x.txt', 'x'), self::file('2.part', 'b')]);

        $this->assertSame(['1.part', 'x.txt', '2.part', 'all.txt'], self::names($res));
        $this->assertSame(['a', 'x', 'b', 'A,B'], array_map(static fn(File $f): string => $f->content, $res), 'the branch works on copies');
    }

    public function testKeepInputDoesNotDuplicateFilesWhenTheConditionIsFalse(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(false, self::upper(), ['keepInput' => true]))
            ->run([self::file('a.txt', 'a'), self::file('b.txt', 'b')]);

        $this->assertSame(['a.txt', 'b.txt'], self::names($res));
    }

    public function testKeepInputWithSkipExceptionsKeepsTheInputOfAFailingBranch(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                true,
                static fn(Pulp $p): Pulp => $p->pipe(new WhenHandlerTestJoinHandler('all.txt', true)),
                ['keepInput' => true, 'skipExceptions' => true, 'logSkipExceptions' => false],
            ))
            ->run([self::file('a.txt', 'a'), self::file('b.txt', 'b')]);

        $this->assertSame(['a.txt', 'b.txt'], self::names($res), 'only the branch output is missing');
    }

    public function testKeepInputWithSkipExceptionsKeepsTheInputWhenTheBranchCannotBeBuilt(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::when(
                true,
                static fn(Pulp $p): string => 'no pipeline',
                ['keepInput' => true, 'skipExceptions' => true, 'logSkipExceptions' => false],
            ))
            ->run([self::file('a.txt', 'a')]);

        $this->assertSame(['a.txt'], self::names($res));
    }

    public function testKeepInputStillFailsTheRunWithoutSkipExceptions(): void
    {
        $this->expectException(RuntimeException::class);

        Pulp::start()
            ->pipe(Pulp::when(
                true,
                static fn(Pulp $p): Pulp => $p->pipe(new WhenHandlerTestJoinHandler('all.txt', true)),
                ['keepInput' => true],
            ))
            ->run([self::file('a.txt', 'a')]);
    }

    public function testSkipExceptionsDoesNotCatchDownstreamExceptions(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('downstream');

        Pulp::start()
            ->pipe(Pulp::when(true, self::upper(), ['skipExceptions' => true, 'logSkipExceptions' => false]))
            ->pipe(Pulp::map(static function (File $file): never {
                throw new LogicException('downstream');
            }))
            ->run([self::file('a.txt', 'a')]);
    }

    public function testTheBranchCallbackMustReturnAPipeline(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('when() branch could not be built');

        Pulp::start()
            ->pipe(Pulp::when(true, static fn(Pulp $p): string => 'no pipeline'))
            ->run([self::file('a.txt')]);
    }

    public function testTheConditionMustReturnABool(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('when() condition must return a bool, got int for file "a.txt"');

        Pulp::start()
            ->pipe(Pulp::when(
                static fn(File $file): int => preg_match('/\.txt$/', $file->fileName),
                self::upper(),
                ['skipExceptions' => true, 'logSkipExceptions' => false],
            ))
            ->run([self::file('a.txt')]);
    }
}
