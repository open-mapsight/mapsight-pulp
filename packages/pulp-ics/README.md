# Pulp ICS

Write GeoJSON features as iCalendar files (RFC 5545) in Pulp pipelines, for example
to publish events, closures or appointments as calendar subscriptions. A callback
maps each feature to an event; the handler writes one `.ics` file per GeoJSON file.
Serialization is built on [`sabre/vobject`](https://github.com/sabre-io/vobject),
which formats and escapes the values, folds long lines at 75 octets without
splitting UTF-8 characters, and ends lines with CRLF. Requires PHP 8.3 or later
with the `mbstring` extension.

## Installation

```bash
composer require mapsight/pulp-ics
```

## Example

Split one GeoJSON file into a calendar per area and write the calendars:

```php
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\PulpICS;
use OpenMapsight\PulpJSON;

Pulp::start()
    ->pipe(Pulp::src('events\.geojson', $inputDirectory))
    ->pipe(PulpJSON::decodeJSON())
    ->pipe(PulpGeoJSON::split(
        static fn(array $feature): string => 'events-' . $feature['properties']['area'] . '.geojson',
    ))
    ->pipe(PulpICS::fromGeoJSON(
        static fn(array $feature): ?array => [
            'uid' => 'event-' . $feature['properties']['id'] . '@events.example.org',
            'summary' => $feature['properties']['title'],
            'description' => $feature['properties']['text'] ?? null,
            'location' => $feature['properties']['address'] ?? null,
            'start' => $feature['properties']['firstDay'] ?? null,  // "2026-05-01"
            'end' => $feature['properties']['lastDay'] ?? null,     // "2026-05-03", inclusive
            'url' => 'https://events.example.org/' . $feature['properties']['id'],
            'categories' => $feature['properties']['tags'] ?? [],
        ],
        static fn(array $collection, File $file): array => [
            'name' => 'Events ' . basename($file->fileName, '.geojson'),
            'refreshInterval' => 'PT6H',
        ],
        ['timeZone' => 'Europe/Berlin', 'dtstamp' => $buildTime],
    ))
    ->pipe(Pulp::results(static function (array $files): void {
        foreach ($files as $file) {
            printf("%s: %d events, %d without dates\n", $file->fileName, $file->icsEvents, $file->icsSkipped);
        }
    }))
    ->pipe(Pulp::dest($outputDirectory))
    ->run();
```

This writes `events-north.ics`, `events-south.ics` and so on. `mapsight/pulp-geojson`
and `mapsight/pulp-json` are separate packages; install them for the splitting and
decoding steps.

`PulpGeoJSON::split()` creates new collections and drops top-level members such as
`buildTimestamp`. Pass the `dtstamp` option, as above, to keep the output
reproducible (see [DTSTAMP](#dtstamp-and-reproducible-output)).

## API

### PulpICS::fromGeoJSON($featureToEvent, $calendar = [], $options = [])

Each incoming file must hold a decoded GeoJSON FeatureCollection array in
`$file->content`, for example from `PulpJSON::decodeJSON()`. The handler replaces the
content with the iCalendar text, renames the file and pushes it on. Events keep the
order of the features.

- `$featureToEvent(array $feature, array $collection): ?array` returns an
  [event description](#event-descriptions), or `null` to leave the feature out.
- `$calendar` is an array of [calendar properties](#calendar-properties), or a
  `callable(array $collection, File $file): array` that returns them per file.
- `$options`:

| Option | Default | Meaning |
| --- | --- | --- |
| `fileName` | replace a trailing `.geojson` or `.json` with `.ics`, otherwise append `.ics` | `callable(File $file): string`. It gets the incoming file, whose content is still the collection. |
| `emptyCalendar` | `'timezone'` | `'timezone'` or `'allow'`, see [Empty calendars](#empty-calendars). |
| `timeZone` | PHP's default time zone | Time zone name or `DateTimeZone` for date-time strings without offset. |
| `dtstamp` | current time | `DateTimeInterface` or date-time string used as DTSTAMP when the collection has no `buildTimestamp`. |

After writing, each file carries two counts for later steps such as an index or
manifest:

- `$file->icsEvents`: events written.
- `$file->icsSkipped`: event descriptions without `start` and `end`, which are left
  out. Features for which the callback returns `null` are not counted.

Unknown option, calendar and event keys throw, so a typo cannot silently drop data.
Invalid event descriptions throw an `InvalidArgumentException` that names the
feature index and the file.

## Event descriptions

| Key | Type | Meaning |
| --- | --- | --- |
| `uid` | string, required | UID. Must be unique within the file and stable between builds, so clients update events instead of duplicating them. A domain suffix such as `event-17@events.example.org` keeps it globally unique. |
| `summary` | string | SUMMARY (title). |
| `description` | string | DESCRIPTION. Line breaks are kept. |
| `location` | string | LOCATION as text. |
| `start` | `Y-m-d`, ISO 8601 date-time or `DateTimeInterface` | DTSTART. |
| `end` | same as `start` | Last day of an all-day event (inclusive) or end time of a timed event. |
| `duration` | ISO 8601 duration or `DateInterval` | Length of the event; used only when `end` is missing. |
| `url` | string | URL. Written as a URI, not as text; characters not allowed in a URI are percent-encoded. |
| `status` | `confirmed`, `tentative` or `cancelled` | STATUS. |
| `transparent` | bool | TRANSP. `true` writes `TRANSPARENT`, so the event does not block time in free/busy views, e.g. for notices that run for weeks; `false` writes `OPAQUE`. |
| `class` | `public`, `private` or `confidential` | CLASS. |
| `categories` | list of strings | CATEGORIES. |
| `geo` | `true` (default), `false` or `[latitude, longitude]` | GEO. `true` derives the position from the feature geometry. |
| `dtstamp` | `DateTimeInterface` or date-time string | DTSTAMP of this event. |

Empty strings and `null` leave a property out.

### Dates

A `start` or `end` in `Y-m-d` form makes an **all-day event**; both must then be
dates. `end` is the **last day of the event, inclusive**. iCalendar's DTEND is
exclusive, so the handler writes the day after `end`:

| `start` | `end` | `duration` | DTSTART | DTEND |
| --- | --- | --- | --- | --- |
| `2026-05-01` | | | `20260501` | `20260502` (one day) |
| `2026-05-01` | `2026-05-03` | | `20260501` | `20260504` (three days) |
| `2026-05-01` | | `P3D` | `20260501` | `20260504` (three days) |
| | `2026-05-03` | | `20260503` | `20260504` (one day) |

An all-day `duration` must be whole days.

Any other `start` or `end` makes a **timed event**: an ISO 8601 date-time such as
`2026-05-01T10:00:00+02:00`, `2026-05-01T08:00:00Z` or `2026-05-01 10:00`, or a
`DateTimeInterface`. Strings without offset are read in the `timeZone` option.
Times are written in UTC (`20260501T080000Z`), so no VTIMEZONE components are
needed. Without `end` the event lasts `duration`, or ends when it starts; with only
`end` it starts and ends at `end`. When both times fall in the same second,
only DTSTART is written.

An event with neither `start` nor `end` is skipped and counted in `icsSkipped`. An
event that ends before it starts, mixes a date with a date-time, or has an invalid
date throws. Relative dates such as `tomorrow` are rejected, so the output does not
depend on the build day.

### GEO

By default GEO comes from the feature geometry: a Point, the first Point of a
GeometryCollection, otherwise the first vertex (the first point of a LineString,
the first corner of a Polygon's outer ring). Features without geometry get no GEO.
Pass `geo => [latitude, longitude]` for another position, for example a centroid,
or `geo => false` to leave it out. Note that the explicit form uses iCalendar's
latitude-first order, while GeoJSON coordinates are longitude first.

Derived positions assume WGS 84 longitude/latitude as required by RFC 7946.
Coordinates outside that range throw; reproject first with
`PulpGeoJSON::reproject('EPSG:4326')`.

## Calendar properties

| Key | Default | Property |
| --- | --- | --- |
| `prodId` | `-//Open Mapsight//Pulp ICS//EN` | PRODID |
| `name` | | X-WR-CALNAME, the name most clients show for a subscription |
| `description` | | X-WR-CALDESC |
| `refreshInterval` | | REFRESH-INTERVAL;VALUE=DURATION (RFC 7986) and X-PUBLISHED-TTL, e.g. `PT6H` |
| `method` | `PUBLISH` | METHOD; `null` leaves it out |

`refreshInterval` is a hint for subscribing clients; many clients apply their own
minimum interval. It must be positive and must not use years or months, which
iCalendar durations do not have. Weeks are written as days (`P1W` becomes `P7D`).

VERSION (`2.0`) and CALSCALE (`GREGORIAN`) are always written.

## DTSTAMP and reproducible output

Every event needs a DTSTAMP, the time the calendar was created. Events use, in this
order:

1. their own `dtstamp`,
2. the collection's `buildTimestamp` member, as written by `PulpGeoJSON::addBuildInfo()`,
3. the `dtstamp` option,
4. the current time.

With 1, 2 or 3 the same input produces byte-identical output, so unchanged
calendars do not cause needless downloads or deployments. Only the fallback to the
current time changes the output on every run.

## Empty calendars

RFC 5545 requires a calendar to contain at least one component, but a collection
may have no dated events. `emptyCalendar` chooses what to write then:

- `'timezone'` (default): adds an unused UTC VTIMEZONE, so the file is valid
  RFC 5545 and still shows no entries in a calendar client.
- `'allow'`: a VCALENDAR with its properties and no components. Validators that
  check RFC 5545 strictly reject this.

The file is written in both cases, so a calendar whose events have all ended
replaces the previous file instead of leaving it in place.

## Text and encoding

SUMMARY, DESCRIPTION, LOCATION, CATEGORIES, UID and the calendar name and
description are TEXT values: commas, semicolons, backslashes and line breaks are
escaped as RFC 5545 requires, and other control characters are removed. CR LF and
CR become line breaks. Input must be UTF-8.

URL is written without TEXT escaping, as RFC 5545 defines for URI values, so commas
and semicolons in query strings stay as they are. Characters that RFC 3986 does not
allow in a URI, such as spaces, non-ASCII characters, `|` and `{`, are
percent-encoded. GEO is written with six decimal places.

## Not supported

Recurrence rules, alarms, attendees and organizers, local time zones (TZID with
VTIMEZONE) and Apple's X-APPLE-STRUCTURED-LOCATION are not written.
