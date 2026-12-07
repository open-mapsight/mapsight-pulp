# Pulp GBFS

General Bikeshare Feed Specification (GBFS v2 & v3) client, GeoJSON builder, and Pulp source handlers for shared mobility stations and free-floating vehicles.

## Features

- **GBFS v2 & v3 discovery:** Automatically handles both GBFS v2 (`data.<lang>.feeds` with language preference fallback) and GBFS v3 (`data.feeds`, localized text arrays, `vehicle_status`, `num_vehicles_available`).
- **404 region fallback:** Raises `GbfsRegionNotFoundException` on HTTP 404, with optional master catalog fallback (`catalogUrl` + `slugHints`) or empty FeatureCollection mode (`emptyOnRegionNotFound`).
- **GeoJSON builder:** Joins `station_information`, `station_status`, `vehicle_types`, and `system_information`, filters by optional bounding box, excludes disabled/reserved vehicles, and sorts stations naturally.
- **Pulp pipeline handlers:** `PulpGbfs::srcStations()`, `PulpGbfs::srcVehicles()`, and `PulpGbfs::srcGbfs()` emit decoded GeoJSON FeatureCollections ready for downstream `Pulp::map()`, `PulpGeoJSON`, or `PulpJSON::encodeJSON()`.

## Installation

```bash
composer require mapsight/pulp-gbfs
```

## Quick Start

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpGbfs;
use OpenMapsight\PulpJSON;

Pulp::start()
    ->pipe(PulpGbfs::srcStations(
        'https://gbfs.example.org/v2/city/gbfs.json',
        'stations.geojson',
        [
            'lang' => 'en',
            'bbox' => [10.0, 52.0, 11.0, 53.0],
            'source' => 'citybike',
        ],
    ))
    ->pipe(PulpJSON::encodeJSON())
    ->pipe(Pulp::dest(__DIR__ . '/output'))
    ->run();
```

## Options

- `bbox`: `[minLon, minLat, maxLon, maxLat]` bounding box filter (optional).
- `lang`: preferred language for v2 discovery and v3 localized text (default `'en'`).
- `source`: identifier prefix placed in feature IDs and `properties.source` (default `'gbfs'`).
- `vehicleFilter`: `'free_floating'` (default), `'docked'`, or `'all'`.
- `formFactorLabels`: custom map of GBFS `form_factor` values to display labels.
- `emptyOnRegionNotFound`: emit an empty FeatureCollection with `metadata.regionFound = false` when discovery returns 404.
- `catalogUrl` & `slugHints`: fallback discovery lookup in a master catalog JSON when primary discovery returns 404.
- `timeout`, `proxy`, `envProxy`, `headers`, `client`: HTTP client configuration and test injection.
