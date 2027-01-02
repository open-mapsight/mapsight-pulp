# Changelog

All notable changes to `mapsight/pulp-geojson` are documented here.

## 1.1.0 - 2026-12-07

### Added

- Add constant-memory streaming GeoJSON handlers: `PulpGeoJSON::reprojectStream()`, `PulpGeoJSON::mapStream()`, `PulpGeoJSON::filterStream()`, and `PulpGeoJSON::fromCsvStream()`.
- Add `FeatureCollectionStreamReader`, `FeatureCollectionStreamWriter`, and `GeoJsonStreamHelper` under `OpenMapsight\pulpgeojson\Streaming` for incremental GeoJSON `FeatureCollection` processing.
- Add `PulpGeoJSON::syncIds()` and `Utils::syncFeatureIds()` to make `feature.id` and `properties.id` the same string without inventing or suffixing ids. Differing ids stay untouched unless the `prefer` option names the side that wins.
- Add `PulpGeoJSON::setMembers()` to set or remove top-level members such as metadata or attribution, from an array or a callable that receives the collection and the file.
- Add the `sourceMembers` option to `PulpGeoJSON::merge()`: the merged collection lists each input as `{fileName, features, ...members}` in a `sources` member, so values such as each input's `buildTimestamp` survive the merge.
- Add the `withFile` option to `PulpGeoJSON::map()` and `PulpGeoJSON::filter()` to pass the file, and with it the collection's members, to the callback.
- Add the `ensure` option to `PulpGeoJSON::split()` to always emit the named files, as empty collections when no feature was assigned to them. A split callback may now return `null` to drop a feature. The `members` option copies the named top-level members of the input, such as `buildTimestamp`, into every emitted file.
- Add structured items and channels to `PulpGeoJSON::toRss()`: item mappers return arrays, the channel is an array of RSS elements (including an `atom:link` self link), and the `fileName` option renames the output.
- Add `PulpGeoJSON::joinContaining()` to set a property of each feature to the polygons of a side input that contain it: the one with the representative point first, then those with other vertices. Holes and MultiPolygons are supported.
- Add `PulpGeoJSON::joinWithin()` to set a property of each feature to the features of a side input within a geodesic distance, nearest first, optionally limited. A mapper of either join may return `null` to leave a match out.
- Add `SpatialIndex` for the same queries without a pipeline: `containing()`, `within()`, `distanceTo()` and `groupBy()`, with a bounding-box grid prefilter. Side inputs and indexes must be WGS84 lon/lat; other `crs` values throw.
- Depend on `mjaschen/phpgeo` for point-in-polygon tests and geodesic distances.

### Changed

- Conflict with `mapsight/pulp` before 1.5: the streaming handlers use the path-backed `File` API added there.
- Ship the MIT license text (`LICENSE`) with the package.
- Require PHP 8.3 or later and drop the `symfony/polyfill-php83` dependency.
- `PulpGeoJSON::toRss()` writes feeds with `XMLWriter`, so titles, links, guids and descriptions are escaped. Item and channel dates default to the collection's `buildTimestamp` instead of the current time. Without arguments it uses the new `ToRssHandler::defaultItem()`; the string-returning `defaultFeatureToItemMapper()` and `defaultChannelMapper()` still work when passed explicitly and are deprecated.

### Fixed

- `PulpGeoJSON::split()` no longer throws a `TypeError` for input without a `crs` member.
- The legacy RSS item mapper escapes the title and guid and keeps `]]>` inside descriptions from ending the CDATA section.
