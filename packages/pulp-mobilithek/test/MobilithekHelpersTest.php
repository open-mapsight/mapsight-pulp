<?php

declare(strict_types=1);

use OpenMapsight\PulpMobilithek;
use PHPUnit\Framework\TestCase;

class MobilithekHelpersTest extends TestCase
{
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
}
