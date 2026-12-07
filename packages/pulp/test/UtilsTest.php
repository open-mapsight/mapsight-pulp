<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\Utils;
use PHPUnit\Framework\TestCase;

class UtilsTest extends TestCase
{
    public function testEnsureDirectoryCreatesAndReturnsPath(): void
    {
        $directory = sys_get_temp_dir() . '/pulp-ensure-' . bin2hex(random_bytes(8)) . '/nested';

        try {
            $this->assertSame($directory, Pulp::ensureDirectory($directory));
            $this->assertDirectoryExists($directory);
            $this->assertSame($directory, Pulp::ensureDirectory($directory));
        } finally {
            @rmdir($directory);
            @rmdir(dirname($directory));
        }
    }

    public function testEnsureDirectoryRejectsEmptyPath(): void
    {
        $this->expectException(RuntimeException::class);
        Pulp::ensureDirectory('');
    }

    public function testLogHandlerReceivesMessagesAndCanBeRestored(): void
    {
        $messages = [];
        $previous = Utils::setLogHandler(
            static function (string $to, string $message) use (&$messages): void {
                $messages[] = [$to, $message];
            }
        );

        try {
            Utils::log('stderr', 'skipped broken.json');
            Utils::log('stdout', new RuntimeException('outer', 0, new RuntimeException('inner')));
            Utils::log(false, 'not logged');
        } finally {
            $restored = Utils::setLogHandler($previous);
        }

        $this->assertNotNull($restored);
        $this->assertNull($previous);
        $this->assertCount(2, $messages);
        $this->assertSame(['stderr', 'skipped broken.json'], $messages[0]);
        $this->assertSame('stdout', $messages[1][0]);
        $this->assertStringContainsString('RuntimeException - outer', $messages[1][1]);
        $this->assertStringContainsString('caused by: RuntimeException - inner', $messages[1][1]);
    }

    public function testLogRejectsUnknownDestinationWithHandler(): void
    {
        $previous = Utils::setLogHandler(static function (): void {});

        try {
            $this->expectException(RuntimeException::class);
            Utils::log('syslog', 'message');
        } finally {
            Utils::setLogHandler($previous);
        }
    }
}
