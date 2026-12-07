# Changelog

All notable changes to `mapsight/pulp-datex-fuel` are documented here.

## Unreleased

### Added

- Re-exported `PulpDatexFuel::srcMobilithekOrFixture()` delegating to `PulpMobilithek::srcOrFixture()`.

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later.

## 1.1.1 - 2026-10-29

### Changed

- Delegate `srcMobilithek()` and `mobilithekGuzzleOptions()` to `mapsight/pulp-mobilithek`.

## 1.1.0 - 2026-09-02

### Added

- Add `PulpDatexFuel::accumulatePrices()` to apply SNAPSHOT/DELTA packets to an on-disk station-price cache, leaving the cache unchanged on HTTP 304/204.

## 1.0.0 - 2026-08-28

### Added

- Add `PulpDatexFuel::srcMobilithek()` to configure `Pulp::srcHttp` with the default Mobilithek URL, gzip, and P12 client-cert curl options.
- Add `PulpDatexFuel::stationsGeoJson()` and `DatexFuelStationsBuilder` to emit one GeoJSON feature per MTS-K DATEX II petrol station.
- Add bounding box filtering and presentation-neutral station properties (GUID, brand, address, DATEX opening-hours blocks).
- Add price extraction, SNAPSHOT/DELTA cache updates, and presentation-neutral E5/E10/Diesel merge on station GUID.
