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


    private const ERROR_RESPONSE = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <Trias version="1.2" xmlns="http://www.vdv.de/trias">
          <ServiceDelivery>
            <DeliveryPayload>
              <StopEventResponse>
                <ErrorMessage>
                  <Code>-4030</Code>
                  <Text><Text>STOPEVENT_LOCATIONUNSERVED</Text></Text>
                </ErrorMessage>
              </StopEventResponse>
            </DeliveryPayload>
          </ServiceDelivery>
        </Trias>
        XML;

    public function testStopEventRequestEscapesXmlAndSupportsSiriPrefix(): void
    {
        $xml = PulpTrias::stopEventRequest('stop<&>"1', 'req&app', [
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

    public function testStopEventRequestDefaultsAndValidation(): void
    {
        $xml = PulpTrias::stopEventRequest(' de:00000:1001 ', 'test-client');

        $this->assertStringContainsString('<RequestorRef>test-client</RequestorRef>', $xml);
        $this->assertMatchesRegularExpression('#<RequestTimestamp>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z</RequestTimestamp>#', $xml);
        $this->assertStringContainsString('<StopPointRef>de:00000:1001</StopPointRef>', $xml);
        $this->assertStringContainsString('<NumberOfResults>10</NumberOfResults>', $xml);
        $this->assertStringContainsString('<StopEventType>departure</StopEventType>', $xml);
        $this->assertStringContainsString('<IncludeRealtimeData>true</IncludeRealtimeData>', $xml);
        $this->assertStringNotContainsString('siri:', $xml);
        $this->assertStringNotContainsString('<DepArrTime>', $xml);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requestorRef must not be empty');
        PulpTrias::stopEventRequest('de:00000:1001', ' ');
    }

    public function testTripRequestSupportsAddressGeoAndStopLocations(): void
    {
        $xml = PulpTrias::tripRequest(
            origin: ['locality' => 'Metropolis', 'street' => 'Main St', 'houseNumber' => '1', 'depArrTime' => '2026-06-01T10:30:00Z'],
            destination: ['lon' => 9.75, 'lat' => 50.25],
            requestorRef: 'test-client',
            options: [
                'limit' => 5,
                'algorithmType' => 'minChanges',
                'includeFares' => true,
                'includeTrackSections' => false,
                'timestamp' => '2026-06-01T10:00:00Z',
            ],
        );

        $this->assertStringContainsString('<siri:RequestorRef>test-client</siri:RequestorRef>', $xml);
        $this->assertStringContainsString('<LocalityName>Metropolis</LocalityName>', $xml);
        $this->assertStringContainsString('<StreetName>Main St</StreetName>', $xml);
        $this->assertStringContainsString('<HouseNumber>1</HouseNumber>', $xml);
        $this->assertStringContainsString('<DepArrTime>2026-06-01T10:30:00Z</DepArrTime>', $xml);
        $this->assertStringContainsString('<Longitude>9.75</Longitude>', $xml);
        $this->assertStringContainsString('<Latitude>50.25</Latitude>', $xml);
        $this->assertStringContainsString('<AlgorithmType>minChanges</AlgorithmType>', $xml);
        $this->assertStringContainsString('<IncludeFares>true</IncludeFares>', $xml);
        $this->assertStringContainsString('<IncludeTrackSections>false</IncludeTrackSections>', $xml);

        $doc = simplexml_load_string($xml);
        $this->assertNotFalse($doc);

        $stopToStop = PulpTrias::tripRequest(
            ['stopPointRef' => 'de:00000:1001'],
            ['stopPointRef' => 'de:00000:1002'],
            'test-client',
        );
        $this->assertStringContainsString('<StopPointRef>de:00000:1001</StopPointRef>', $stopToStop);
        $this->assertStringContainsString('<StopPointRef>de:00000:1002</StopPointRef>', $stopToStop);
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

        $this->assertNull(TriasResponseParser::parseErrorMessage(self::SAMPLE_STOP_EVENT_RESPONSE));
        $this->assertSame('STOPEVENT_LOCATIONUNSERVED', TriasResponseParser::parseErrorMessage(self::ERROR_RESPONSE));
    }

    public function testParseStopEventsReadsTimesFromThisCallOnly(): void
    {
        $call = static fn(string $element, string $stop, string $times): string => <<<XML
            <trias:{$element}>
              <trias:CallAtStop>
                <trias:StopPointRef>{$stop}</trias:StopPointRef>
                {$times}
              </trias:CallAtStop>
            </trias:{$element}>
            XML;
        $departure = static fn(string $planned, string $estimated = ''): string => '<trias:ServiceDeparture><trias:TimetabledTime>' . $planned . '</trias:TimetabledTime>'
            . ($estimated !== '' ? '<trias:EstimatedTime>' . $estimated . '</trias:EstimatedTime>' : '') . '</trias:ServiceDeparture>';
        $arrival = static fn(string $planned, string $estimated = ''): string => '<trias:ServiceArrival><trias:TimetabledTime>' . $planned . '</trias:TimetabledTime>'
            . ($estimated !== '' ? '<trias:EstimatedTime>' . $estimated . '</trias:EstimatedTime>' : '') . '</trias:ServiceArrival>';

        $xml = '<?xml version="1.0" encoding="UTF-8"?><trias:Trias version="1.2" xmlns:trias="http://www.vdv.de/trias">'
            . '<trias:ServiceDelivery><trias:DeliveryPayload><trias:StopEventResponse>'
            // Previous and onward calls come before and after the requested call.
            . '<trias:StopEventResult><trias:StopEvent>'
            . $call('PreviousCall', 'de:00001:100', $departure('2026-06-01T09:50:00Z', '2026-06-01T09:52:00Z'))
            . $call('ThisCall', 'de:00001:200', $departure('2026-06-01T10:00:00Z', '2026-06-01T10:03:00Z'))
            . $call('OnwardCall', 'de:00001:300', $departure('2026-06-01T10:10:00Z', '2026-06-01T10:14:00Z'))
            . '<trias:Service><trias:LineRef>L1</trias:LineRef></trias:Service>'
            . '</trias:StopEvent></trias:StopEventResult>'
            // At the last stop there is only an arrival.
            . '<trias:StopEventResult><trias:StopEvent>'
            . $call('PreviousCall', 'de:00001:200', $departure('2026-06-01T10:20:00Z', '2026-06-01T10:21:00Z'))
            . $call('ThisCall', 'de:00001:300', $arrival('2026-06-01T10:30:00Z', '2026-06-01T10:32:00Z'))
            . '<trias:Service><trias:LineRef>L2</trias:LineRef></trias:Service>'
            . '</trias:StopEvent></trias:StopEventResult>'
            // A departure without an estimate does not borrow the arrival's estimate.
            . '<trias:StopEventResult><trias:StopEvent>'
            . $call('ThisCall', 'de:00001:200', $arrival('2026-06-01T10:38:00Z', '2026-06-01T10:41:00Z') . $departure('2026-06-01T10:40:00Z'))
            . '<trias:Service><trias:LineRef>L3</trias:LineRef></trias:Service>'
            . '</trias:StopEvent></trias:StopEventResult>'
            . '</trias:StopEventResponse></trias:DeliveryPayload></trias:ServiceDelivery></trias:Trias>';

        $events = TriasResponseParser::parseStopEvents($xml);

        $this->assertSame(
            [
                ['L1', 'de:00001:200', '2026-06-01T10:00:00Z', '2026-06-01T10:03:00Z', 180],
                ['L2', 'de:00001:300', '2026-06-01T10:30:00Z', '2026-06-01T10:32:00Z', 120],
                ['L3', 'de:00001:200', '2026-06-01T10:40:00Z', '', null],
            ],
            array_map(static fn(array $event): array => [
                $event['line'],
                $event['stopPointRef'],
                $event['plannedTime'],
                $event['estimatedTime'],
                $event['delaySeconds'],
            ], $events),
        );
    }

    public function testParseStopEventsStepReplacesXmlContentWithRecords(): void
    {
        $file = new File('departures.json');
        $file->content = self::SAMPLE_STOP_EVENT_RESPONSE;

        $result = Pulp::start()
            ->pipe(PulpTrias::parseStopEvents())
            ->run($file);

        $this->assertCount(1, $result);
        $this->assertSame('departures.json', $result[0]->fileName);
        $this->assertCount(2, $result[0]->content);
        $this->assertSame('M1', $result[0]->content[0]['line']);
        $this->assertSame('BUS-42', $result[0]->content[1]['line']);
    }

    public function testParseStopEventsStepHandlesTriasErrorMessages(): void
    {
        $file = new File('departures.json');
        $file->content = self::ERROR_RESPONSE;
        $lenient = Pulp::start()
            ->pipe(PulpTrias::parseStopEvents(['throwOnErrorMessage' => false]))
            ->run($file);

        $this->assertSame([], $lenient[0]->content);

        $file = new File('departures.json');
        $file->content = self::ERROR_RESPONSE;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TRIAS error in "departures.json": STOPEVENT_LOCATIONUNSERVED');
        Pulp::start()
            ->pipe(PulpTrias::parseStopEvents())
            ->run($file);
    }

    public function testSrcHttpPipelinePostsStopEventRequestAndParsesResponse(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'text/xml'], self::SAMPLE_STOP_EVENT_RESPONSE),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $result = Pulp::start()
            ->pipe(Pulp::srcHttp('POST', 'https://trias.example.org/trias', [
                'headers' => [...PulpTrias::REQUEST_HEADERS, 'Authorization' => 'Bearer test-token'],
                'body' => PulpTrias::stopEventRequest('de:00001:100', 'test-client', [
                    'limit' => 4,
                    'timestamp' => '2026-06-01T09:55:00Z',
                ]),
            ], 'departures.json', ['client' => $client]))
            ->pipe(PulpTrias::parseStopEvents())
            ->run();

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://trias.example.org/trias', (string) $request->getUri());
        $this->assertSame('text/xml; charset=utf-8', $request->getHeaderLine('Content-Type'));
        $this->assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
        $body = (string) $request->getBody();
        $this->assertStringContainsString('<RequestorRef>test-client</RequestorRef>', $body);
        $this->assertStringContainsString('<StopPointRef>de:00001:100</StopPointRef>', $body);
        $this->assertStringContainsString('<NumberOfResults>4</NumberOfResults>', $body);

        $this->assertCount(1, $result);
        $this->assertSame('departures.json', $result[0]->fileName);
        $this->assertSame(200, $result[0]->httpStatus);
        $this->assertCount(2, $result[0]->content);
        $this->assertSame(180, $result[0]->content[0]['delaySeconds']);
        $this->assertTrue($result[0]->content[1]['cancelled']);
    }

    public function testFormatXmlPrettyPrintsAndPassesThroughInvalidXml(): void
    {
        $formatted = TriasResponseParser::formatXml('<Trias><A><B>1</B></A></Trias>');
        $this->assertStringContainsString("\n  <A>", $formatted);

        $this->assertSame('not xml', TriasResponseParser::formatXml('not xml'));
    }
}
