<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpTrias;
use OpenMapsight\pulptrias\TriasClient;
use OpenMapsight\pulptrias\TriasRequestBuilder;
use OpenMapsight\pulptrias\TriasResponseParser;
use PHPUnit\Framework\TestCase;

class TriasTest extends TestCase
{
    private const SAMPLE_STOP_EVENT_RESPONSE = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <trias:Trias version="1.2" xmlns:trias="http://www.vdv.de/trias" xmlns:siri="http://www.siri.org.uk/siri">
          <trias:ServiceDelivery>
            <trias:DeliveryPayload>
              <trias:StopEventResponse>
                <trias:StopEventResult>
                  <trias:StopEvent>
                    <trias:ThisCall>
                      <trias:CallAtStop>
                        <trias:StopPointRef>de:00001:100</trias:StopPointRef>
                        <trias:StopPointName><trias:Text>Central Station</trias:Text></trias:StopPointName>
                        <trias:PlannedBay><trias:Text>A</trias:Text></trias:PlannedBay>
                        <trias:EstimatedBay><trias:Text>B</trias:Text></trias:EstimatedBay>
                        <trias:ServiceDeparture>
                          <trias:TimetabledTime>2026-06-01T10:00:00Z</trias:TimetabledTime>
                          <trias:EstimatedTime>2026-06-01T10:03:00Z</trias:EstimatedTime>
                        </trias:ServiceDeparture>
                      </trias:CallAtStop>
                    </trias:ThisCall>
                    <trias:Service>
                      <trias:PublishedLineName><trias:Text>M1</trias:Text></trias:PublishedLineName>
                      <trias:DestinationText><trias:Text>North Park</trias:Text></trias:DestinationText>
                      <trias:Mode><trias:PtMode>tram</trias:PtMode></trias:Mode>
                      <trias:OperatorRef>op:transit</trias:OperatorRef>
                    </trias:Service>
                  </trias:StopEvent>
                </trias:StopEventResult>
                <trias:StopEventResult>
                  <trias:StopEvent>
                    <trias:ThisCall>
                      <trias:CallAtStop>
                        <trias:StopPointRef>de:00001:100</trias:StopPointRef>
                        <trias:StopPointName><trias:Text>Central Station</trias:Text></trias:StopPointName>
                        <trias:Cancelled>true</trias:Cancelled>
                        <trias:ServiceDeparture>
                          <trias:TimetabledTime>2026-06-01T10:15:00Z</trias:TimetabledTime>
                        </trias:ServiceDeparture>
                      </trias:CallAtStop>
                    </trias:ThisCall>
                    <trias:Service>
                      <trias:LineRef>BUS-42</trias:LineRef>
                      <trias:DirectionRef>outbound</trias:DirectionRef>
                      <trias:Mode><trias:PtMode>bus</trias:PtMode></trias:Mode>
                    </trias:Service>
                  </trias:StopEvent>
                </trias:StopEventResult>
              </trias:StopEventResponse>
            </trias:DeliveryPayload>
          </trias:ServiceDelivery>
        </trias:Trias>
        XML;

    public function testStopEventRequestBuilderEscapesXmlAndSupportsSiriPrefix(): void
    {
        $xml = TriasRequestBuilder::stopEventRequest('stop<&>"1', 'req&app', [
            'limit' => 8,
            'stopEventType' => 'arrival',
            'includeRealtimeData' => false,
            'depArrTime' => '2026-06-01T10:00:00Z',
            'timestamp' => '2026-06-01T09:55:00Z',
            'useSiriPrefix' => true,
        ]);

        $this->assertStringContainsString('<siri:RequestorRef>req&amp;app</siri:RequestorRef>', $xml);
        $this->assertStringContainsString('<siri:RequestTimestamp>2026-06-01T09:55:00Z</siri:RequestTimestamp>', $xml);
        $this->assertStringContainsString('<StopPointRef>stop&lt;&amp;&gt;&quot;1</StopPointRef>', $xml);
        $this->assertStringContainsString('<DepArrTime>2026-06-01T10:00:00Z</DepArrTime>', $xml);
        $this->assertStringContainsString('<NumberOfResults>8</NumberOfResults>', $xml);
        $this->assertStringContainsString('<StopEventType>arrival</StopEventType>', $xml);
        $this->assertStringContainsString('<IncludeRealtimeData>false</IncludeRealtimeData>', $xml);

        $doc = simplexml_load_string($xml);
        $this->assertNotFalse($doc);
    }

    public function testTripRequestBuilderSupportsAddressGeoAndStopLocations(): void
    {
        $xml = TriasRequestBuilder::tripRequest(
            origin: ['locality' => 'Metropolis', 'street' => 'Main St', 'houseNumber' => '1', 'depArrTime' => '2026-06-01T10:30:00Z'],
            destination: ['lon' => 10.52, 'lat' => 52.27],
            requestorRef: 'test-client',
            options: [
                'limit' => 5,
                'algorithmType' => 'minChanges',
                'includeFares' => true,
                'includeTrackSections' => false,
                'timestamp' => '2026-06-01T10:00:00Z',
            ],
        );

        $this->assertStringContainsString('<LocalityName>Metropolis</LocalityName>', $xml);
        $this->assertStringContainsString('<StreetName>Main St</StreetName>', $xml);
        $this->assertStringContainsString('<HouseNumber>1</HouseNumber>', $xml);
        $this->assertStringContainsString('<Longitude>10.52</Longitude>', $xml);
        $this->assertStringContainsString('<Latitude>52.27</Latitude>', $xml);
        $this->assertStringContainsString('<AlgorithmType>minChanges</AlgorithmType>', $xml);
        $this->assertStringContainsString('<IncludeFares>true</IncludeFares>', $xml);
        $this->assertStringContainsString('<IncludeTrackSections>false</IncludeTrackSections>', $xml);

        $doc = simplexml_load_string($xml);
        $this->assertNotFalse($doc);
    }

    public function testParseStopEventsExtractsRealtimeDelayBaysAndFallbacks(): void
    {
        $events = TriasResponseParser::parseStopEvents(self::SAMPLE_STOP_EVENT_RESPONSE);

        $this->assertCount(2, $events);
        $this->assertSame([
            'line' => 'M1',
            'direction' => 'North Park',
            'plannedTime' => '2026-06-01T10:00:00Z',
            'estimatedTime' => '2026-06-01T10:03:00Z',
            'realtime' => true,
            'delaySeconds' => 180,
            'cancelled' => false,
            'mode' => 'tram',
            'operator' => 'op:transit',
            'stopPointRef' => 'de:00001:100',
            'stopPointName' => 'Central Station',
            'plannedBay' => 'A',
            'estimatedBay' => 'B',
        ], $events[0]);

        $this->assertSame('BUS-42', $events[1]['line']);
        $this->assertSame('outbound', $events[1]['direction']);
        $this->assertFalse($events[1]['realtime']);
        $this->assertNull($events[1]['delaySeconds']);
        $this->assertTrue($events[1]['cancelled']);
    }

    public function testClientPostsXmlWithAuthHeadersAndRaisesProtocolErrors(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/xml'], self::SAMPLE_STOP_EVENT_RESPONSE),
            new Response(200, ['Content-Type' => 'application/xml'], self::SAMPLE_STOP_EVENT_RESPONSE),
            new Response(200, ['Content-Type' => 'application/xml'], '<Trias xmlns="http://www.vdv.de/trias"><ServiceDelivery><ErrorMessage><Text>Access denied</Text></ErrorMessage></ServiceDelivery></Trias>'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $httpClient = new Client(['handler' => $stack]);

        $bearerClient = PulpTrias::client(
            endpointUrl: 'https://trias.example.org/api',
            requestorRef: 'my-app',
            options: ['bearerToken' => 'secret-token'],
            httpClient: $httpClient,
        );

        $events = $bearerClient->stopEvents('de:00001:100', ['limit' => 4]);
        $this->assertCount(2, $events);
        $this->assertSame('Bearer secret-token', $history[0]['request']->getHeaderLine('Authorization'));
        $this->assertStringContainsString('<StopPointRef>de:00001:100</StopPointRef>', (string) $history[0]['request']->getBody());

        $basicClient = PulpTrias::client(
            endpointUrl: 'https://trias.example.org/api',
            requestorRef: 'my-app',
            options: ['username' => 'user', 'password' => 'pass'],
            httpClient: $httpClient,
        );
        $basicClient->stopEvents('de:00001:100');
        $this->assertSame('Basic ' . base64_encode('user:pass'), $history[1]['request']->getHeaderLine('Authorization'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TRIAS error: Access denied');
        $bearerClient->stopEvents('de:00001:100');
    }

    public function testPulpHandlersFetchAndParseStopEvents(): void
    {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/xml'], self::SAMPLE_STOP_EVENT_RESPONSE),
            new Response(500, [], 'Server Error'),
            new Response(200, ['Content-Type' => 'application/xml'], self::SAMPLE_STOP_EVENT_RESPONSE),
        ]);
        $trias = new TriasClient('https://trias.example.org/api', 'my-app', new Client(['handler' => HandlerStack::create($mock)]));

        $single = Pulp::start()
            ->pipe(PulpTrias::srcStopEvents($trias, 'de:00001:100', 'central.json'))
            ->run();

        $this->assertCount(1, $single);
        $this->assertSame('central.json', $single[0]->fileName);
        $this->assertSame('de:00001:100', $single[0]->content['stopId']);
        $this->assertCount(2, $single[0]->content['events']);

        $multi = Pulp::start()
            ->pipe(PulpTrias::srcStopEvents($trias, ['de:bad', 'de:00001:100'], 'ignored.json', [
                'skipExceptions' => true,
                'logSkipExceptions' => false,
            ]))
            ->run();

        $this->assertCount(1, $multi);
        $this->assertSame('de_00001_100.json', $multi[0]->fileName);

        $xmlFile = new File('raw.xml');
        $xmlFile->content = self::SAMPLE_STOP_EVENT_RESPONSE;
        $parsed = Pulp::start()
            ->pipe(Pulp::src($xmlFile))
            ->pipe(PulpTrias::parseStopEvents())
            ->run();

        $this->assertCount(2, $parsed[0]->content);
        $this->assertSame('M1', $parsed[0]->content[0]['line']);
    }

    public function testFormatXmlAndInvalidEndpointValidation(): void
    {
        $formatted = TriasResponseParser::formatXml('<Trias><A><B>1</B></A></Trias>');
        $this->assertStringContainsString("\n  <A>", $formatted);

        $this->expectException(InvalidArgumentException::class);
        new TriasClient('not-a-url', 'req');
    }
}
