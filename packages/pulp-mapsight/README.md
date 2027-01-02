# Pulp Mapsight

Mapsight helpers for Pulp pipelines.

## Features

- **Feature sources of Mapsight configs (`configFeatureSources`):** Read which GeoJSON sources a Mapsight config loads, and the titles of the map layers that show them. A config is the JSON object a host passes to `create()` or `browserEmbed()`; see the [config reference](https://github.com/open-mapsight/mapsight/blob/main/docs/integration/CONFIG_REFERENCE.md).

## Installation

```bash
composer require mapsight/pulp-mapsight
```

## Read Feature Sources From Configs

`configFeatureSources()` works on decoded JSON, so pipe `PulpJSON::decodeJSON()` before it. It replaces the incoming configs with one file per source path. Each file is named by the source's path with query and holds:

```php
[
    'url' => 'https://www.example.org/feeds/museums.geojson',
    'path' => '/feeds/museums.geojson',
    'featureSourceIds' => ['museums'],
    'titles' => ['Museums', 'Culture'],
    'file' => '/srv/www/feeds/museums.geojson', // only with `localPaths`
]
```

`featureSourceIds` lists every source in `featureSources` with that URL. `titles` are the `metaData.title` of the `map.layers` whose `options.source.options.featureSourceId` names one of them. Sources found in several configs are emitted once. Relative URLs resolve against the origin, and only sources with the same scheme, host and effective port are included.

```php
use OpenMapsight\Pulp;
use OpenMapsight\PulpJSON;
use OpenMapsight\PulpMapsight;

Pulp::start()
    ->pipe(Pulp::src('*.json', __DIR__ . '/configs'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(PulpMapsight::configFeatureSources('https://www.example.org', [
        'types' => ['xhr-json'],
        'localPaths' => ['/feeds' => '/srv/www/feeds'],
    ]))
    ->run();
```

Options:

- `extractConfigs`: optional callable `fn(array $data, File $file): iterable<array<string, mixed>>` that returns the Mapsight configs inside a wrapper document, such as a CMS export. Without it, each file is one config.
- `types`: optional list of source type prefixes to include. By default every source with a URL counts.
- `localPaths`: optional map `[urlPrefix => localDirectory]` to add a validated local `file` path, or `null` when no prefix matches or the path is unsafe.

## Low-Level Helpers

`OpenMapsight\pulpmapsight\FeatureSources` exposes pure static helpers. Pass an HTTP(S) origin such as `https://www.example.org`. A bare hostname defaults to HTTPS.

- `FeatureSources::fromConfig($config, $origin, $types)`
- `FeatureSources::resolveLocalPath($path, $localPaths)`
- `FeatureSources::path($url, $origin)`
