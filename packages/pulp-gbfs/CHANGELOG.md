# Changelog

All notable changes to `mapsight/pulp-gbfs` are documented in this file.

## 1.0.0 - 2026-12-07

### Added

- `PulpGbfs::feedUrls()` reads `[feedName => url]` from a decoded GBFS v2 or v3 discovery document (`gbfs.json`), with a preferred language for v2.
- `PulpGbfs::toGeoJSON()` builds one GeoJSON FeatureCollection from decoded GBFS feed files named after their feed: stations from `station_information` and `station_status`, free-floating vehicles from `vehicle_status` or `free_bike_status`, with names from `system_information` and `vehicle_types`. Supports a bounding box, vehicle filters and custom form factor labels.
- `GbfsGeoJsonBuilder` with the same transform as pure static functions.
