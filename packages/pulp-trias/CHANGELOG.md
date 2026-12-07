# Changelog

All notable changes to `mapsight/pulp-trias` are documented in this file.

## Unreleased

### Added
- `TriasRequestBuilder` for VDV 431 TRIAS 1.2 `StopEventRequest` and `TripRequest` XML payloads.
- `TriasResponseParser` for namespace-tolerant `StopEventResponse` parsing, delay computation, error extraction, and XML formatting.
- `TriasClient` with Bearer/Basic authentication, proxy options, and injectable Guzzle client.
- `PulpTrias::client()`, `PulpTrias::srcStopEvents()`, and `PulpTrias::parseStopEvents()` Pulp pipeline helpers.
