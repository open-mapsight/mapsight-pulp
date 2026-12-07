# Pulp Mapsight

Mapsight helpers for Pulp pipelines.

## Features

- **Feature sources of Mapsight pages (`featureSources`):** Read which GeoJSON sources a published Mapsight map uses, and the titles of the layers that show them, from the dehydrated state of its HTML embeds.
- **Feature sources of Mapsight projects (`projectFeatureSources`):** Parse standalone Mapsight project JSON files or CMS wrapper documents, resolving symbolic `urlBase` prefixes and optional local file paths.

## Installation

```bash
composer require mapsight/pulp-mapsight
```

## Read Feature Sources From HTML Embeds

`featureSources()` replaces incoming HTML pages with one file per source that loads over HTTP (`xhr-json`). Each file is named by the source's path with query and holds:

```php
[
    'url' => 'https://www.example.org/geojson/museums.geojson',
    'path' => '/geojson/museums.geojson',
    'featureSourceIds' => ['museums'],
    'titles' => ['Museums', 'Culture'],
]
```

```php
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpJSON;
use OpenMapsight\PulpMapsight;

Pulp::start()
    ->pipe(Pulp::srcHttp('GET', 'https://www.example.org/map/', ['timeout' => 30], 'map.html'))
    ->pipe(PulpMapsight::featureSources('https://www.example.org'))
    ->pipe(Pulp::each(static fn(File $source): Pulp => Pulp::start()
        ->pipe(Pulp::srcHttp('GET', $source->content['url'], ['timeout' => 30], $source->fileName))))
    ->pipe(PulpJSON::decodeJSON())
    ->run();
```

Options:

- `attribute`: the data attribute holding the state (default `data-dehydrated-state`).
- `types`: source type prefixes to read (default `['xhr-json']`).
- `localPaths`: optional map `[urlPrefix => localDirectory]` to populate a `'file'` key for sources backed by local files.

## Read Feature Sources From Project Definitions

`projectFeatureSources()` reads decoded Mapsight project JSON documents, so pipe `PulpJSON::decodeJSON()` before it.

```php
Pulp::start()
    ->pipe(Pulp::srcFile(__DIR__ . '/project.json'))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(PulpMapsight::projectFeatureSources('https://www.example.org', [
        'urlBases' => ['feeds' => '/feeds'],
        'localPaths' => ['/feeds' => __DIR__ . '/public/feeds'],
    ]))
    ->run();
```

Options:

- `extractProjects`: optional callable `fn(mixed $data, File $file): iterable<array<string, mixed>>` to extract embedded Mapsight project objects from a CMS or API document.
- `urlBases`: map of symbolic `urlBase` names to URL path prefixes.
- `types`: optional list of source type prefixes to include (`null` includes all sources with a URL).
- `localPaths`: optional map `[urlPrefix => localDirectory]` to add a validated local `'file'` path (or `null` when unmatched/unsafe).

## Low-Level Helpers

`OpenMapsight\pulpmapsight\FeatureSources` exposes pure static helpers:

- `FeatureSources::fromHtml($html, $host, $attribute, $types)`
- `FeatureSources::fromState($state, $host, $types)`
- `FeatureSources::fromProject($project, $host, $options)`
- `FeatureSources::resolveLocalPath($path, $localPaths)`
- `FeatureSources::path($url, $host)`
