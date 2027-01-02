# Pulp TRIAS

VDV 431 TRIAS 1.2 request builders, a response parser, and a Pulp parse step for
public transit stop events (departures and arrivals) and trip requests. The package
builds request XML and parses response XML. Sending the request is a plain core
`Pulp::srcHttp()` step in your pipeline definition. Requires PHP 8.3 or later.

## Features

- **Request builders:** `PulpTrias::stopEventRequest()` and `PulpTrias::tripRequest()`
  return TRIAS 1.2 `StopEventRequest` and `TripRequest` XML with `RequestorRef` and
  `RequestTimestamp`. Trip endpoints take a `StopPointRef`, a `GeoPosition`, or an
  `AddressRef`. Values are XML-escaped, and the `siri:` envelope prefix is optional.
- **Request headers:** `PulpTrias::REQUEST_HEADERS` holds `Content-Type` and `Accept`
  for the POST.
- **Parse step:** `PulpTrias::parseStopEvents()` turns `StopEventResponse` XML into
  stop-event records and fails on TRIAS error messages.
- **Namespace-tolerant parser:** `TriasResponseParser` reads default-namespaced,
  `trias:`-prefixed, and unprefixed responses, and computes delays in seconds.

## Installation

```bash
composer require mapsight/pulp-trias
```

## Departures pipeline

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpJSON;
use OpenMapsight\PulpTrias;

Pulp::start()
    ->pipe(Pulp::srcHttp('POST', 'https://trias.example.org/trias', [
        'headers' => [...PulpTrias::REQUEST_HEADERS, 'Authorization' => 'Bearer ' . $apiToken],
        'body' => PulpTrias::stopEventRequest('de:00000:1001', 'my-transit-app', ['limit' => 8]),
        'timeout' => 20,
    ], 'departures.json'))
    ->pipe(PulpTrias::parseStopEvents())
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

`mapsight/pulp-json` is a separate package. Install it for the encoding step.

Authentication, timeouts and proxies are ordinary Guzzle request options on
`srcHttp()`: an `Authorization` header, `'auth' => [$username, $password]` for HTTP
Basic, `timeout`, and `proxy`. `srcHttp()` options such as `successStatuses`,
`skipExceptions`, `sink` and `client` (for a mocked Guzzle client in tests) work as
documented in `mapsight/pulp`.

### Several stops

Add one `srcHttp()` step per stop. Each emits its own file, and `parseStopEvents()`
parses every one of them:

```php
$stops = ['central' => 'de:00000:1001', 'harbour' => 'de:00000:1002'];

$pipeline = Pulp::start();
foreach ($stops as $name => $stopPointRef) {
    $pipeline->pipe(Pulp::srcHttp('POST', $endpoint, [
        'headers' => [...PulpTrias::REQUEST_HEADERS, 'Authorization' => 'Bearer ' . $apiToken],
        'body' => PulpTrias::stopEventRequest($stopPointRef, 'my-transit-app'),
    ], "departures-{$name}.json"));
}

$pipeline
    ->pipe(PulpTrias::parseStopEvents())
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest($outputDirectory))
    ->run();
```

## Stop event requests

`PulpTrias::stopEventRequest($stopPointRef, $requestorRef, $options)`:

| Option | Meaning |
| --- | --- |
| `limit` | `NumberOfResults` (default `10`). |
| `stopEventType` | `departure` (default), `arrival`, or `both`. |
| `includeRealtimeData` | Default `true`. |
| `depArrTime` | ISO-8601 time to start from. The server's current time if omitted. |
| `timestamp` | ISO-8601 `RequestTimestamp`. The current UTC time if omitted. |
| `useSiriPrefix` | Write `siri:RequestTimestamp` and `siri:RequestorRef` (default `false`). |

## Stop event records

`parseStopEvents()` replaces each file's XML content with a list of records:

```php
[
    'line' => 'M1',
    'direction' => 'North Park',
    'plannedTime' => '2026-06-01T10:00:00Z',
    'estimatedTime' => '2026-06-01T10:03:00Z',
    'realtime' => true,
    'delaySeconds' => 180,
    'cancelled' => false,
    'mode' => 'tram',
    'operator' => 'op:transit',
    'stopPointRef' => 'de:00000:1001',
    'stopPointName' => 'Central Station',
    'plannedBay' => 'A',
    'estimatedBay' => 'B',
]
```

A response with a TRIAS `<ErrorMessage>` throws by default. TRIAS also reports
"no events found" that way. Pass `['throwOnErrorMessage' => false]` to get the
response's events instead, usually an empty list.

Outside a pipeline, `TriasResponseParser::parseStopEvents($xml)` returns the same
records, `TriasResponseParser::parseErrorMessage($xml)` returns the error text or
`null`, and `TriasResponseParser::formatXml($xml)` pretty-prints a payload.

## Trip requests

```php
$tripXml = PulpTrias::tripRequest(
    origin: ['locality' => 'Metropolis', 'street' => 'Main Street', 'houseNumber' => '1'],
    destination: ['lon' => 9.75, 'lat' => 50.25],
    requestorRef: 'my-transit-app',
    options: ['limit' => 5, 'algorithmType' => 'minChanges', 'includeFares' => true],
);
```

Each endpoint takes a `stopPointRef`, `lon`/`lat`, or `locality`/`street`/`houseNumber`,
plus an optional `depArrTime`. Send the XML with `Pulp::srcHttp()` as above. The
package does not parse `TripResponse` yet.
