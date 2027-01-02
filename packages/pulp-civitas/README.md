# Pulp CIVITAS

Read protected SensorThings collections and project selected Thing metadata into
GeoJSON in Pulp pipelines. Supports project-scoped service roots.
Requires PHP 8.3 or later.

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpCivitas;
use OpenMapsight\PulpJSON;
use OpenMapsight\pulpcivitas\SensorThingsClient;

$client = new SensorThingsClient($serviceUrl, [
    'headers' => ['Authorization' => 'Bearer ' . $accessToken],
]);

Pulp::start()
    ->pipe(PulpCivitas::srcSensorThings($client, 'Things', 'stations.geojson', [
        '$expand' => 'Locations',
    ]))
    ->pipe(PulpCivitas::thingsGeoJson(
        static fn(array $thing): string => $thing['properties']['reference'],
        static fn(array $thing): array => ['name' => $thing['name']],
    ))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest($outputDirectory))
    ->run();
```

The host application supplies the service URL, credentials, stable identity and
published properties. This package does not provision datasets, manage access
tokens, change permissions or write to payload APIs. Keep access tokens and
private response snapshots outside source control. Install `mapsight/pulp-json`
separately for the JSON encoder used in the example.

## Reading observations

```php
$things = $client->things(['$expand' => 'Locations']);
$streams = $client->datastreams($thingId);
$observations = $client->observations($thingId, $streamId, [
    '$filter' => 'phenomenonTime ge 2026-01-01T00:00:00Z',
    '$orderby' => 'phenomenonTime asc',
]);
```

`datastreams()` and `observations()` use nested `Things(id)/Datastreams` and
`Things(id)/Datastreams(id)/Observations` routes so they also work with
project-scoped gateways that do not expose a root Datastreams collection.
`collection($path, $query)` reads another collection beneath the configured root.
These methods return decoded lists after all pages succeed. Numeric zero,
timestamp intervals, units and source properties are left unchanged; consumers
must apply their own metric and aggregation mappings.

Every request remains inside the configured HTTP(S) origin and service path.
Relative and absolute paging links are supported within that boundary. Redirects,
cross-service links, malformed pages, repeated links and limit violations throw.
No source file is emitted if a later page fails. An empty successful collection
is distinct from a failed response. Expanded collections with their own next link
are rejected rather than silently truncated; read those collections separately.
When the service supplies `@iot.count`, changed counts and incomplete totals also
fail the read.
This does not provide snapshot isolation when upstream data changes during paging.

Constructor options are `client` (Guzzle `ClientInterface`), `headers`, `maxPages`
(default 1,000), `maxItems` (default 100,000), and `maxResponseBytes` (default
10,000,000 per page). Use an injected Guzzle client to configure TLS trust or a
test transport. Requests use a 15-second connection timeout, 60-second request and
read timeouts, and retain normal certificate validation.

## Feature projection

`ThingGeoJson::featureCollection($things, $id, $properties)` offers the same
projection without Pulp handlers. Callbacks explicitly choose durable feature
IDs and public properties; all other Thing metadata stays out of the output.
Expanded GeoJSON Locations retain their geometry. Multiple Locations become a
GeometryCollection, and an explicitly empty Locations list produces null geometry.
Only geometry type, coordinates and nested geometries are projected; unknown
foreign members are omitted.
Missing or partially paginated Locations, unsupported encoding and duplicate IDs
throw. Geometry shape checks are intentionally basic; validate coordinates and
consumer-specific geometry constraints in the application.

This is a GeoJSON projection, not an OGC API Features service or conformance claim.

## Development and release

Run `vendor/bin/phpunit --testsuite pulp-civitas` from the monorepo root. The
package is available through the monorepo's local path repository. Before enabling
its split release, initialize its target repository, configure publishing access
and Packagist, and add the package to the release matrix as described in the root
README. The initial implementation does not enable automatic publication.
