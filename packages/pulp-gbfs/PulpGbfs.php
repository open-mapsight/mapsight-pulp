<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulpgbfs\GbfsDiscovery;
use OpenMapsight\pulpgbfs\ToGeoJSONHandler;
use RuntimeException;

class PulpGbfs
{
    /**
     * Reads the feed URLs from a decoded GBFS discovery document (`gbfs.json`):
     * `data.feeds` in GBFS v3, `data.<language>.feeds` in GBFS v2. Returns
     * `[feedName => url]` for the requested feeds, in the order of `$feedNames`.
     * Feeds the discovery does not list are left out.
     *
     * GBFS v2 lists the feeds once per language. `$language` picks one
     * (case-insensitive); without it, or when the discovery lacks it, the first
     * language is used. GBFS v3 ignores it.
     *
     * @param array<string, mixed> $discovery Decoded `gbfs.json`, as `PulpJSON::decodeJSON()` produces.
     * @param list<string> $feedNames For example `['station_information', 'station_status']`.
     * @return array<string, string>
     * @throws RuntimeException When the discovery has no feed list.
     */
    public static function feedUrls(array $discovery, array $feedNames, ?string $language = null): array
    {
        return GbfsDiscovery::feedUrls($discovery, $feedNames, $language);
    }

    /**
     * Builds one GeoJSON FeatureCollection from the GBFS feeds in the stream and
     * pushes it as `$fileName` when the stream ends. Expects decoded content, as
     * `PulpJSON::decodeJSON()` produces.
     *
     * A file counts as a feed when its name without directory and extension is
     * the feed name, for example `station_information.json`:
     * * `station_information`, with `station_status`: one Point feature per station
     * * `vehicle_status` (GBFS v3) or `free_bike_status` (GBFS v2): one Point feature per vehicle
     * * `system_information` and `vehicle_types` (optional): system name, operator and
     *   license, and vehicle type labels
     *
     * The feed files are replaced by the FeatureCollection; other files pass
     * through unchanged. Without a station or vehicle feed the FeatureCollection
     * is empty. One step builds one GBFS system: a feed that arrives twice is an
     * error.
     *
     * ## Options
     * * `lang`: language for GBFS v3 localized texts (default: `'en'`)
     * * `bbox`: `[minLon, minLat, maxLon, maxLat]`; features outside are left out
     * * `source`: prefix of feature ids, also in `properties.source` and
     *   `metadata.source` (default: `'gbfs'`)
     * * `sourceUrl`: provenance URL in `properties.sourceUrl` (default: `''`)
     * * `formFactorLabels`: labels for `vehicle_types` form factors, merged over
     *   `GbfsGeoJsonBuilder::DEFAULT_FORM_FACTOR_LABELS`
     * * `vehicleFilter`: `'free_floating'`, `'docked'` or `'all'` (default: `'free_floating'`)
     * * `includeDisabled`: keep disabled vehicles (default: `false`)
     * * `includeReserved`: keep reserved vehicles (default: `false`)
     * * `defaultVehicleName`: label of vehicles without a known type (default: `'Vehicle'`)
     *
     * @param array{
     *     lang?: string,
     *     bbox?: array{0: float, 1: float, 2: float, 3: float},
     *     source?: string,
     *     sourceUrl?: string,
     *     formFactorLabels?: array<string, string>,
     *     vehicleFilter?: 'free_floating'|'docked'|'all',
     *     includeDisabled?: bool,
     *     includeReserved?: bool,
     *     defaultVehicleName?: string,
     * } $options
     */
    public static function toGeoJSON(string $fileName = 'gbfs.geojson', array $options = []): ToGeoJSONHandler
    {
        return new ToGeoJSONHandler($fileName, $options);
    }
}
