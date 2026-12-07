# Changelog

All notable changes to `mapsight/pulp-concert` are documented here.

## 1.1.0 - 2026-12-07

### Added

- `PulpConcert::srcOcpi2()` and `Ocpi2Source` supporting direct SOAP (`mapsight/pulp-soap`) or Bearer-authenticated HTTP relay mode.
- `PulpConcert::unwrapSoapDataList()` and `UnwrapSoapDataListHandler` to unwrap SOAP `Body/getResponse/dataList` payloads.
- `Ocpi2SoapRelay` reusable HTTP-to-SOAP relay with timing-safe Bearer / `X-Proxy-Key` authentication and `allowedObjectTypes` allowlist.
- `LosUtils` helpers for German/English LOS labels, canonical `trafficSituation` codes, severity feature sorting, and jam endpoint geometries.

### Changed

- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.
