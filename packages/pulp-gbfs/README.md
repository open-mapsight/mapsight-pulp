# Pulp GBFS

General Bikeshare Feed Specification (GBFS v2 and v3) helpers for Pulp pipelines: read the feed URLs from a discovery document and turn station and vehicle feeds into GeoJSON.

The package does not fetch anything. Your pipeline fetches the feeds with `Pulp::srcHttp()`, decodes them with `PulpJSON::decodeJSON()` from [`mapsight/pulp-json`](https://github.com/open-mapsight/mapsight-pulp/tree/main/packages/pulp-json), and pipes them into `PulpGbfs::toGeoJSON()`.

## Features

- **Feed discovery (`PulpGbfs::feedUrls()`):** Reads `[feedName => url]` from a decoded `gbfs.json`, both GBFS v3 (`data.feeds`) and GBFS v2 (`data.<language>.feeds`, with a preferred language).
- **GeoJSON step (`PulpGbfs::toGeoJSON()`):** Joins `station_information`, `station_status`, `vehicle_types` and `system_information`, adds free-floating vehicles from `vehicle_status` (v3) or `free_bike_status` (v2), filters by bounding box, leaves out disabled and reserved vehicles, and sorts stations naturally.
- **`GbfsGeoJsonBuilder`:** The same transform as pure static functions, without a pipeline.

## Installation

```bash
composer require mapsight/pulp-gbfs mapsight/pulp-json
```

## Stations as GeoJSON

Fetch the discovery document, read the feed URLs from it, fetch each feed under its feed name, and build the FeatureCollection:

```php
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGbfs;
use OpenMapsight\PulpJSON;

$discoveryUrl = 'https://gbfs.example.org/v2/citybike/gbfs.json';

Pulp::start()
    ->pipe(Pulp::srcHttp('GET', $discoveryUrl, [], 'gbfs.json'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(Pulp::each(function (File $gbfs): Pulp {
        $feeds = Pulp::start();
        $names = ['system_information', 'station_information', 'station_status'];
        foreach (PulpGbfs::feedUrls($gbfs->content, $names, 'en') as $name => $url) {
            $feeds->pipe(Pulp::srcHttp('GET', $url, [], $name . '.json'));
        }

        return $feeds;
    }))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(PulpGbfs::toGeoJSON('stations.geojson', ['source' => 'citybike']))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

`toGeoJSON()` recognizes a feed by its file name without directory and extension, so name each fetched file after its feed with the alias passed to `srcHttp()`, for example `station_information.json`. Other files pass through unchanged. `feedUrls()` leaves out feeds the discovery does not list; without a station or vehicle feed the FeatureCollection is empty.

For vehicles, request `vehicle_status` (GBFS v3) and `free_bike_status` (GBFS v2) as well or instead; `feedUrls()` returns whichever the system publishes. Add `vehicle_types` to label vehicles by form factor. Stations come first in the output, then vehicles.

### Known feed URLs

When you know the feed URLs, skip the discovery. Each `srcHttp()` passes the files before it through and adds its own:

```php
Pulp::start()
    ->pipe(Pulp::srcHttp('GET', 'https://gbfs.example.org/v3/citybike/station_information.json', [], 'station_information.json'))
    ->pipe(Pulp::srcHttp('GET', 'https://gbfs.example.org/v3/citybike/station_status.json', [], 'station_status.json'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(PulpGbfs::toGeoJSON('stations.geojson'))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

### Retired systems

HTTP errors fail the pipeline in `srcHttp()`. To write an empty FeatureCollection when the provider removes the system (HTTP 404) and still fail on other errors, replace the first step of the discovery pipeline above with:

```php
    ->pipe(Pulp::srcHttp('GET', $discoveryUrl, ['http_errors' => false], 'gbfs.json', ['successStatuses' => [200, 404]]))
    ->pipe(Pulp::filter(fn (File $file): bool => $file->httpStatus === 200))
```

## Options

`PulpGbfs::toGeoJSON(string $fileName = 'gbfs.geojson', array $options = [])`:

- `lang`: language for GBFS v3 localized texts (default `'en'`).
- `bbox`: `[minLon, minLat, maxLon, maxLat]`; features outside are left out.
- `source`: prefix of feature IDs, also in `properties.source` and `metadata.source` (default `'gbfs'`).
- `sourceUrl`: provenance URL in `properties.sourceUrl`.
- `formFactorLabels`: labels for `vehicle_types` form factors, merged over `GbfsGeoJsonBuilder::DEFAULT_FORM_FACTOR_LABELS`.
- `vehicleFilter`: `'free_floating'` (default), `'docked'` or `'all'`.
- `includeDisabled`, `includeReserved`: keep disabled or reserved vehicles (default `false`).
- `defaultVehicleName`: label of vehicles without a known type (default `'Vehicle'`).

The FeatureCollection's `metadata` holds `source` and `system` (`system_id`, `name`, `operator`, `url`, `license_id` from `system_information`).

## Low-Level Helpers

`OpenMapsight\pulpgbfs\GbfsGeoJsonBuilder` exposes pure static functions:

- `stationFeatures($system, $stationInformation, $stationStatus, $vehicleTypes, $options)`
- `vehicleFeatures($system, $vehicleStatus, $vehicleTypes, $options)`
- `systemFromInformation($systemInformation, $lang)`
- `vehicleTypeNames($vehicleTypes, $lang, $formFactorLabels)`
- `featureCollection($features, $metadata)`
- `localizedText($value, $lang)`
