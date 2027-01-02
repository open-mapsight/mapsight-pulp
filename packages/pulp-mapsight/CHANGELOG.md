# Changelog

All notable changes to `mapsight/pulp-mapsight` are documented in this file.

## Unreleased

### Added

- `PulpMapsight::configFeatureSources()` to read the feature sources of Mapsight configs, the JSON object passed to `create()` or `browserEmbed()`, with the titles of the map layers that show them. Supports wrapper documents (`extractConfigs`), source type filters (`types`) and local file paths (`localPaths`).
- `FeatureSources::fromConfig()`, `FeatureSources::resolveLocalPath()` and `FeatureSources::path()` helpers.
