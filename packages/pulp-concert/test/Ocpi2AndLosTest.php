<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpConcert;
use OpenMapsight\pulpconcert\Ocpi2\Ocpi2SoapRelay;
use OpenMapsight\pulpconcert\Ocpi2\Ocpi2Source;
use OpenMapsight\pulpconcert\TrafficData\LosUtils;
use OpenMapsight\pulpconcert\TrafficData\Model\Los;
use OpenMapsight\PulpXML;
use PHPUnit\Framework\TestCase;

class Ocpi2AndLosTest extends TestCase
{
    private const SAMPLE_SOAP_XML = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:oc="http://example.org/ocpi2">
          <soap:Body>
            <oc:getResponse>
              <oc:dataList>
                <oc:item id="1">ok</oc:item>
              </oc:dataList>
            </oc:getResponse>
          </soap:Body>
        </soap:Envelope>
        XML;

    public function testSrcOcpi2UsesRelayWithBearerTokenAndJsonBody(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/xml'], self::SAMPLE_SOAP_XML),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $config = [
            'proxyUrl' => 'https://relay.example.org/ocpi2',
            'proxyKey' => 'super-secret-key',
            'timeout' => 15,
            'httpOptions' => ['client' => $client],
        ];

        $this->assertTrue(Ocpi2Source::usesProxy($config));

        $res = Pulp::start()
            ->pipe(PulpConcert::srcOcpi2('parking.xml', 'ParkingFacility_Values', $config, 'INTERNET'))
            ->pipe(PulpXML::stripXmlNamespaces())
            ->pipe(PulpXML::parseSimpleXML())
            ->pipe(PulpConcert::unwrapSoapDataList())
            ->run();

        $this->assertCount(1, $res);
        $this->assertSame('parking.xml', $res[0]->fileName);
        $this->assertInstanceOf(SimpleXMLElement::class, $res[0]->content);
        $this->assertSame('ok', (string) $res[0]->content->item);

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('Bearer super-secret-key', $request->getHeaderLine('Authorization'));
        $this->assertSame('text/xml', $request->getHeaderLine('Accept'));
        $decodedBody = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([
            'method' => 'get',
            'objectType' => 'ParkingFacility_Values',
            'position' => 'INTERNET',
        ], $decodedBody);
    }

    public function testSrcOcpi2RejectsIncompleteConfig(): void
    {
        $this->assertFalse(Ocpi2Source::usesProxy(['proxyUrl' => 'https://relay.example.org']));

        $this->expectException(InvalidArgumentException::class);
        PulpConcert::srcOcpi2('out.xml', 'ParkingFacility_Values', []);
    }

    public function testUnwrapSoapDataListHandlesNamespacedXmlAndNonStrictMode(): void
    {
        $file = new File('raw.xml');
        $file->content = self::SAMPLE_SOAP_XML;

        $unwrapped = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpConcert::unwrapSoapDataList())
            ->run();

        $this->assertCount(1, $unwrapped);
        $this->assertInstanceOf(SimpleXMLElement::class, $unwrapped[0]->content);

        $bad = new File('empty.xml');
        $bad->content = '<root/>';
        $skipped = Pulp::start()
            ->pipe(Pulp::src($bad))
            ->pipe(PulpConcert::unwrapSoapDataList(['strict' => false]))
            ->run();
        $this->assertSame([], $skipped);

        $this->expectException(RuntimeException::class);
        Pulp::start()
            ->pipe(Pulp::src($bad))
            ->pipe(PulpConcert::unwrapSoapDataList())
            ->run();
    }

    public function testOcpi2SoapRelayEnforcesConfigMethodAuthAllowlistAndRelays(): void
    {
        $unconfigured = new Ocpi2SoapRelay(['proxyKey' => 'k']);
        $this->assertSame(500, $unconfigured->handle('POST', [], '{}')['status']);

        $captured = null;
        $relay = new Ocpi2SoapRelay(
            [
                'proxyKey' => 'top-secret',
                'apiUrl' => 'https://soap.example.org/ocpi2',
                'username' => 'user',
                'password' => 'pass',
                'allowedObjectTypes' => ['ParkingFacility_Values'],
            ],
            static function (array $config, string $objectType, string|int $position) use (&$captured): string {
                $captured = [$config['apiUrl'], $objectType, $position];
                if ($position === 'FAIL') {
                    throw new RuntimeException('upstream timeout');
                }

                return '<soap:Envelope><ok/></soap:Envelope>';
            },
        );

        $getResp = $relay->handle('GET', [], '');
        $this->assertSame(405, $getResp['status']);
        $this->assertSame('POST', $getResp['headers']['Allow']);

        $unauth = $relay->handle('POST', ['HTTP_AUTHORIZATION' => 'Bearer wrong'], '{}');
        $this->assertSame(401, $unauth['status']);

        $badJson = $relay->handle('POST', ['HTTP_AUTHORIZATION' => 'Bearer top-secret'], 'not-json');
        $this->assertSame(400, $badJson['status']);

        $badMethod = $relay->handle('POST', ['HTTP_AUTHORIZATION' => 'Bearer top-secret'], '{"method":"put","objectType":"ParkingFacility_Values"}');
        $this->assertSame(400, $badMethod['status']);

        $forbidden = $relay->handle('POST', ['HTTP_AUTHORIZATION' => 'Bearer top-secret'], '{"objectType":"Secret_Table"}');
        $this->assertSame(403, $forbidden['status']);

        $ok = $relay->handle('POST', ['HTTP_X_PROXY_KEY' => 'top-secret'], '{"objectType":"ParkingFacility_Values","position":42}');
        $this->assertSame(200, $ok['status']);
        $this->assertSame('text/xml; charset=utf-8', $ok['headers']['Content-Type']);
        $this->assertSame('<soap:Envelope><ok/></soap:Envelope>', $ok['body']);
        $this->assertSame(['https://soap.example.org/ocpi2', 'ParkingFacility_Values', 42], $captured);

        $upstreamErr = $relay->handle('POST', ['HTTP_AUTHORIZATION' => 'Bearer top-secret'], '{"objectType":"ParkingFacility_Values","position":"FAIL"}');
        $this->assertSame(502, $upstreamErr['status']);
        $this->assertStringContainsString('upstream timeout', $upstreamErr['body']);
    }

    public function testLosUtilsLabelsOrderAndJamGeometry(): void
    {
        $this->assertSame('Frei', LosUtils::label(Los::LOS_VALUE_FREE, 'de'));
        $this->assertSame('zäh fließender Verkehr', LosUtils::label(Los::LOS_VALUE_SLOWER, 'de'));
        $this->assertSame('Stau', LosUtils::label(Los::LOS_VALUE_JAM, 'de'));
        $this->assertSame('Unbekannt', LosUtils::label(Los::LOS_VALUE_UNKNOWN, 'de'));

        $this->assertSame('Free', LosUtils::label(Los::LOS_VALUE_FREE, 'en'));
        $this->assertSame('Slow traffic', LosUtils::label(Los::LOS_VALUE_SLOW, 'en'));
        $this->assertSame('Traffic jam', LosUtils::label(Los::LOS_VALUE_JAM, 'en'));
        $this->assertSame('Unknown', LosUtils::label(null, 'en'));

        $this->assertSame('Zaehfliessend', LosUtils::trafficSituation(Los::LOS_VALUE_SLOWEST));
        $this->assertSame('Stau', LosUtils::trafficSituation(Los::LOS_VALUE_JAM));

        $features = [
            ['properties' => ['los' => Los::LOS_VALUE_JAM]],
            ['properties' => ['los' => Los::LOS_VALUE_UNKNOWN]],
            ['properties' => ['los' => Los::LOS_VALUE_FREE]],
            ['properties' => ['los' => Los::LOS_VALUE_SLOW]],
        ];
        usort($features, [LosUtils::class, 'compareFeatures']);
        $this->assertSame(
            [Los::LOS_VALUE_UNKNOWN, Los::LOS_VALUE_FREE, Los::LOS_VALUE_SLOW, Los::LOS_VALUE_JAM],
            array_map(static fn(array $f): int => $f['properties']['los'], $features),
        );

        $line = ['type' => 'LineString', 'coordinates' => [[10.0, 52.0], [10.1, 52.1], [10.2, 52.2]]];
        $single = LosUtils::jamGeometryWithEndpoints($line);
        $this->assertSame('GeometryCollection', $single['type']);
        $this->assertCount(2, $single['geometries']);
        $this->assertSame([10.0, 52.0], $single['geometries'][0]['coordinates']);

        $double = LosUtils::jamGeometryWithEndpoints($line, 'doubleSided');
        $this->assertCount(3, $double['geometries']);
        $this->assertSame([10.2, 52.2], $double['geometries'][2]['coordinates']);
    }
}
