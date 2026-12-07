# Pulp TRIAS

VDV 431 TRIAS 1.2 XML request builders, HTTP client, response parser, and Pulp pipeline handlers for public transit stop events (departures/arrivals) and trip requests.

## Features

- **TRIAS 1.2 XML builders:** `TriasRequestBuilder::stopEventRequest()` and `TriasRequestBuilder::tripRequest()` (supports `StopPointRef`, `GeoPosition`, and `AddressRef`, optional `siri:` envelope prefix, XML escaping).
- **Namespace-resilient XML parser:** `TriasResponseParser::parseStopEvents()` handles default-namespaced, `trias:`-prefixed, and unprefixed TRIAS XML responses, extracting planned/estimated times, realtime flag, delay in seconds, cancellations, mode, operator, stop name, and bays.
- **Configurable client:** `TriasClient` supports Bearer/raw `Authorization` headers, HTTP Basic auth, custom `Content-Type`, proxies, and injectable Guzzle clients for tests.
- **Pulp handlers:** `PulpTrias::srcStopEvents()` (single stop, multi-stop per file, or combined) and `PulpTrias::parseStopEvents()` transform handler.

## Installation

```bash
composer require mapsight/pulp-trias
```

## Quick Start

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpJSON;
use OpenMapsight\PulpTrias;

$client = PulpTrias::client(
    endpointUrl: 'https://trias.example.org/trias',
    requestorRef: 'my-transit-app',
    options: ['bearerToken' => $apiToken],
);

Pulp::start()
    ->pipe(PulpTrias::srcStopEvents($client, 'de:03101:1234', 'departures.json', ['limit' => 8]))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

## Standalone Usage

```php
$events = $client->stopEvents('de:03101:1234', ['limit' => 10]);

$tripXml = $client->tripRaw(
    origin: ['locality' => 'Metropolis', 'street' => 'Main Street', 'houseNumber' => '1'],
    destination: ['lon' => 10.52, 'lat' => 52.27],
    requestOptions: ['limit' => 5, 'algorithmType' => 'minChanges', 'includeFares' => true],
);
```
