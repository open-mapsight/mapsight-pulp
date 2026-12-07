# Changelog

All notable changes to `mapsight/pulp-mapsight` are documented in this file.

## Unreleased

### Added
- `PulpMapsight::featureSources()` and `FeatureSources::fromHtml()` / `FeatureSources::fromState()` to read feature sources from dehydrated Mapsight HTML embeds.
- `PulpMapsight::projectFeatureSources()` and `FeatureSources::fromProject()` to parse decoded Mapsight project JSON documents (direct or via a custom `extractProjects` callback) with symbolic `urlBases` and `localPaths` mapping.
- `FeatureSources::resolveLocalPath()` to safely map public URL paths onto local directories.
