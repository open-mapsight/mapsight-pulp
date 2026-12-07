# Changelog

All notable changes to `mapsight/pulp-gbfs` are documented in this file.

## Unreleased

### Added
- `GbfsClient` and `GbfsRegionNotFoundException` for GBFS v2/v3 HTTP fetching, language-aware feed discovery, and master catalog lookup.
- `GbfsGeoJsonBuilder` for building normalized GeoJSON station and vehicle features across GBFS v2 and v3 schemas.
- `PulpGbfs::srcStations()`, `PulpGbfs::srcVehicles()`, and `PulpGbfs::srcGbfs()` Pulp source handlers.
