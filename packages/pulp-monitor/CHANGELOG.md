# Changelog

All notable changes to `mapsight/pulp-monitor` are documented here.

## Unreleased

### Added

- Add feeds to the pulp-jobs manifest (`FeedRegistry`, `FeedDefinition`): each declares how its output is checked, a warning and an error age, a minimum feature count, the job that produces it, whether it is public and its alert rule. Unknown keys are rejected.
- Add checks for GeoJSON files (feature count and a timestamp from the modification time or a member), any files (age), HTTP endpoints (status and `Last-Modified`) and custom `Check` classes.
- Add `Monitor` and the `pulp:monitor` command, which check every feed once, record the samples and the alert state, and send outage alerts after a number of failed samples in a row and recovery alerts afterwards. Feeds of paused jobs raise no alerts. `MonitorJob` runs it as a pulp-jobs class job.
- Add `FileMonitorStore` (a day of history in a directory) and `InMemoryMonitorStore`.
- Add the `AlertTransport` interface and `OutboxTransport`, which writes alerts as `.eml` mails into a directory.
- Add `StatusData` for the status of all feeds as arrays, which reports a stalled monitor, and `StatusPage`, a public status page and JSON endpoint without JavaScript, in English or German.
- Add the `pulp:feeds` command and the `pulp-monitor` binary, configured from the same environment as `pulp-jobs`.
