# Changelog

All notable changes to `mapsight/pulp-trias` are documented in this file.

## 1.0.0 - 2026-12-07

### Added
- `PulpTrias::stopEventRequest()` and `PulpTrias::tripRequest()` (`TriasRequestBuilder`) for VDV 431 TRIAS 1.2 `StopEventRequest` and `TripRequest` XML, to send as the body of a `Pulp::srcHttp()` POST.
- `PulpTrias::REQUEST_HEADERS` with the `Content-Type` and `Accept` headers for TRIAS requests.
- `PulpTrias::parseStopEvents()` step that parses `StopEventResponse` XML into stop-event records and throws on TRIAS error messages unless `throwOnErrorMessage` is `false`.
- `TriasResponseParser` for namespace-tolerant `StopEventResponse` parsing, delay computation, error extraction, and XML formatting.
