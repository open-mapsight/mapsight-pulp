# Changelog

All notable changes to `mapsight/pulp-ics` are documented here.

## Unreleased

### Added

- Add `PulpICS::fromGeoJSON()` to write each decoded GeoJSON FeatureCollection as an iCalendar (RFC 5545) file, with one event per feature from a mapping callback.
- Support all-day events with an inclusive last day, timed events written in UTC, durations, GEO derived from the feature geometry, URL, STATUS, TRANSP, CLASS and CATEGORIES.
- Support the calendar properties PRODID, METHOD, X-WR-CALNAME, X-WR-CALDESC, REFRESH-INTERVAL and X-PUBLISHED-TTL.
- Take DTSTAMP from the collection's `buildTimestamp` or the `dtstamp` option, so the same input gives byte-identical output.
- Write an unused UTC VTIMEZONE into calendars without events, so they keep the one component RFC 5545 requires (option `emptyCalendar`).
- Set `icsEvents` and `icsSkipped` on each written file.
- Build on `sabre/vobject` for escaping, line folding and CRLF line endings.
