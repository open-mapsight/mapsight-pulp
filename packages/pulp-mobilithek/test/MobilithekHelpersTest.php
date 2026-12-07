<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\SrcFileHandler;
use OpenMapsight\pulp\SrcHttpHandler;
use OpenMapsight\pulp\Utils;
use OpenMapsight\PulpMobilithek;
use OpenMapsight\pulpmobilithek\MobilithekRequest;
use PHPUnit\Framework\TestCase;

class MobilithekHelpersTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/pulp-mobilithek-test-' . uniqid('', true);
        mkdir($this->tempDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    public function testProxyFromEnvAndGuzzleEnvProxyOption(): void
    {
        $prev = getenv('MOBILITHEK_HTTP_PROXY');
        putenv('MOBILITHEK_HTTP_PROXY=http://proxy.example.org:3128');

        try {
            $this->assertSame('http://proxy.example.org:3128', PulpMobilithek::proxyFromEnv());

            $opts = PulpMobilithek::mobilithekGuzzleOptions('sub-1', '/tmp/cert.p12', 'secret', null, [
                'envProxy' => true,
            ]);
            $this->assertSame('http://proxy.example.org:3128', $opts['proxy']);
            $this->assertArrayNotHasKey('envProxy', $opts);

            $explicit = PulpMobilithek::mobilithekGuzzleOptions('sub-1', '/tmp/cert.p12', 'secret', null, [
                'envProxy' => true,
                'proxy' => 'http://explicit.example.org:8080',
            ]);
            $this->assertSame('http://explicit.example.org:8080', $explicit['proxy']);
        } finally {
            putenv($prev === false ? 'MOBILITHEK_HTTP_PROXY' : 'MOBILITHEK_HTTP_PROXY=' . $prev);
        }
    }

    public function testReadCacheLastModified(): void
    {
        $this->assertNull(PulpMobilithek::readCacheLastModified($this->tempDir . '/missing.json'));

        $cacheFile = $this->tempDir . '/cache.json';
        file_put_contents($cacheFile, json_encode(['lastModified' => 'Mon, 01 Jun 2026 10:00:00 GMT'], JSON_THROW_ON_ERROR));
        $this->assertSame('Mon, 01 Jun 2026 10:00:00 GMT', PulpMobilithek::readCacheLastModified($cacheFile));

        file_put_contents($cacheFile, json_encode(['other' => 'value'], JSON_THROW_ON_ERROR));
        $this->assertNull(PulpMobilithek::readCacheLastModified($cacheFile));

        file_put_contents($cacheFile, '{invalid');
        $logged = [];
        $previous = Utils::setLogHandler(static function (string $destination, string $message) use (&$logged): void {
            $logged[] = $message;
        });
        try {
            $this->assertNull(PulpMobilithek::readCacheLastModified($cacheFile));
        } finally {
            Utils::setLogHandler($previous);
        }
        $this->assertCount(1, $logged, 'an undecodable cache file is logged');
        $this->assertStringContainsString('cache.json', $logged[0]);
    }

    public function testSrcOrFixtureSelectsFixtureOfflineAndHttpOnline(): void
    {
        $fixture = $this->tempDir . '/fixture.xml';
        file_put_contents($fixture, '<fixture>ok</fixture>');

        // Auto-switches to fixture when certificate is missing
        $autoOffline = PulpMobilithek::srcOrFixture('sub-1', '', '', $fixture, null, 'feed.xml');
        $this->assertInstanceOf(SrcFileHandler::class, $autoOffline);
        $files = Pulp::start()->pipe($autoOffline)->run();
        $this->assertCount(1, $files);
        $this->assertSame('feed.xml', $files[0]->fileName);
        $this->assertSame('<fixture>ok</fixture>', $files[0]->content);

        // Explicit offline => true works even if cert file exists
        $cert = $this->tempDir . '/cert.p12';
        file_put_contents($cert, 'dummy');
        $forcedOffline = PulpMobilithek::srcOrFixture('sub-1', $cert, 'secret', $fixture, null, 'feed.xml', [], ['offline' => true]);
        $this->assertInstanceOf(SrcFileHandler::class, $forcedOffline);

        // Online uses SrcHttpHandler with sink => true & successStatuses => [200, 304] defaults
        $mock = new MockHandler([new Response(200, [], '{"ok":true}')]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $online = PulpMobilithek::srcOrFixture('sub-1', $cert, 'secret', $fixture, null, 'feed.json', [], [
            'client' => $client,
        ]);
        $this->assertInstanceOf(SrcHttpHandler::class, $online);
        $onlineFiles = Pulp::start()->pipe($online)->run();
        $this->assertCount(1, $onlineFiles);
        $this->assertTrue($onlineFiles[0]->isPathBacked(), 'default sink => true creates a path-backed File');
        $this->assertSame('{"ok":true}', $onlineFiles[0]->content);
    }

    public function testSrcOrFixtureThrowsWhenForcedOfflineWithMissingFixture(): void
    {
        $this->expectException(RuntimeException::class);
        MobilithekRequest::srcOrFixture('sub-1', '', '', $this->tempDir . '/nope.xml', null, 'feed.xml', [], ['offline' => true]);
    }
}
