<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgbfs;

/**
 * Pure GeoJSON feature builder for GBFS v2 and v3 feeds.
 */
final class GbfsGeoJsonBuilder
{
    /** @var array<string, string> */
    public const DEFAULT_FORM_FACTOR_LABELS = [
        'scooter' => 'Scooter',
        'scooter_standing' => 'E-Scooter',
        'scooter_seated' => 'Seated Scooter',
        'bicycle' => 'Bicycle',
        'cargo_bicycle' => 'Cargo Bicycle',
        'moped' => 'Moped',
        'car' => 'Car',
        'other' => 'Vehicle',
    ];

    /**
     * Build GeoJSON Point features for GBFS stations by joining `station_information`,
     * `station_status`, optional `vehicle_types`, and `system_information`.
     *
     * Options:
     * - `bbox`: `?array{0: float, 1: float, 2: float, 3: float}` (`[minLon, minLat, maxLon, maxLat]`)
     * - `source`: string identifier prefix (default `'gbfs'`)
     * - `sourceUrl`: string provenance URL
     * - `lang`: preferred language for GBFS v3 localized text arrays (default `'en'`)
     * - `formFactorLabels`: `array<string, string>` overrides for `vehicle_types` form factors
     *
     * @param array<string, mixed> $system
     * @param array<string, mixed> $stationInformation
     * @param array<string, mixed> $stationStatus
     * @param array<string, mixed> $vehicleTypes
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    public static function stationFeatures(
        array $system,
        array $stationInformation,
        array $stationStatus,
        array $vehicleTypes = [],
        array $options = [],
    ): array {
        $bbox = self::normalizeBbox($options['bbox'] ?? null);
        $source = (string) ($options['source'] ?? 'gbfs');
        $sourceUrl = (string) ($options['sourceUrl'] ?? '');
        $lang = (string) ($options['lang'] ?? 'en');
        $formFactorLabels = is_array($options['formFactorLabels'] ?? null)
            ? array_merge(self::DEFAULT_FORM_FACTOR_LABELS, $options['formFactorLabels'])
            : self::DEFAULT_FORM_FACTOR_LABELS;

        $statusById = [];
        foreach (self::listOfMaps($stationStatus['data']['stations'] ?? []) as $status) {
            $id = (string) ($status['station_id'] ?? '');
            if ($id !== '') {
                $statusById[$id] = $status;
            }
        }
        $typeNames = self::vehicleTypeNames($vehicleTypes, $lang, $formFactorLabels);

        $features = [];
        foreach (self::listOfMaps($stationInformation['data']['stations'] ?? []) as $station) {
            $lon = self::nullableFloat($station['lon'] ?? null);
            $lat = self::nullableFloat($station['lat'] ?? null);
            if ($lon === null || $lat === null) {
                continue;
            }
            if ($bbox !== null && !self::pointInBbox($bbox, $lon, $lat)) {
                continue;
            }

            $stationId = (string) ($station['station_id'] ?? '');
            $status = $statusById[$stationId] ?? [];

            $vehiclesAvailable = null;
            if (isset($status['num_vehicles_available'])) {
                $vehiclesAvailable = (int) $status['num_vehicles_available'];
            } elseif (isset($status['num_bikes_available'])) {
                $vehiclesAvailable = (int) $status['num_bikes_available'];
            }

            $docks = isset($status['num_docks_available']) ? (int) $status['num_docks_available'] : null;

            $typesAvailable = [];
            foreach (self::listOfMaps($status['vehicle_types_available'] ?? []) as $row) {
                $typeId = (string) ($row['vehicle_type_id'] ?? '');
                $count = (int) ($row['count'] ?? 0);
                if ($typeId !== '' && isset($row['count']) && $count >= 0) {
                    $typesAvailable[] = [
                        'vehicleTypeId' => $typeId,
                        'name' => $typeNames[$typeId] ?? $typeId,
                        'count' => $count,
                    ];
                }
            }

            $featureId = $source . '-station-' . ($stationId !== '' ? $stationId : ($lon . ',' . $lat));
            $name = trim(self::localizedText($station['name'] ?? '', $lang));
            if ($name === '') {
                $name = $stationId !== '' ? $stationId : 'Station';
            }

            $features[] = [
                'type' => 'Feature',
                'id' => $featureId,
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [$lon, $lat],
                ],
                'properties' => [
                    'id' => $featureId,
                    'stationId' => $stationId,
                    'name' => $name,
                    'kind' => 'station',
                    'bikesAvailable' => $vehiclesAvailable,
                    'vehiclesAvailable' => $vehiclesAvailable,
                    'docksAvailable' => $docks,
                    'isInstalled' => isset($status['is_installed']) ? (bool) $status['is_installed'] : null,
                    'isRenting' => isset($status['is_renting']) ? (bool) $status['is_renting'] : null,
                    'isReturning' => isset($status['is_returning']) ? (bool) $status['is_returning'] : null,
                    'isVirtualStation' => isset($station['is_virtual_station']) ? (bool) $station['is_virtual_station'] : null,
                    'vehicleTypesAvailable' => $typesAvailable,
                    'rentalUris' => is_array($station['rental_uris'] ?? null) ? $station['rental_uris'] : [],
                    'systemName' => (string) ($system['name'] ?? ''),
                    'operator' => (string) ($system['operator'] ?? ''),
                    'licenseId' => (string) ($system['license_id'] ?? ''),
                    'source' => $source,
                    'sourceUrl' => $sourceUrl,
                    'sourceUpdatedAt' => self::sourceTimestamp($stationStatus['last_updated'] ?? null),
                    'observedAt' => self::sourceTimestamp($status['last_reported'] ?? null),
                ],
            ];
        }

        usort($features, static fn(array $a, array $b): int => strnatcmp(
            (string) ($a['properties']['name'] ?? ''),
            (string) ($b['properties']['name'] ?? '')
        ));

        return $features;
    }

    /**
     * Build GeoJSON Point features for GBFS v2 `free_bike_status` or v3 `vehicle_status`.
     *
     * Options:
     * - `bbox`: `?array{0: float, 1: float, 2: float, 3: float}`
     * - `source`: string identifier prefix (default `'gbfs'`)
     * - `sourceUrl`: string provenance URL
     * - `lang`: preferred language for GBFS v3 localized text arrays (default `'en'`)
     * - `formFactorLabels`: `array<string, string>` overrides for `vehicle_types` form factors
     * - `vehicleFilter`: `'free_floating'` (default), `'docked'`, or `'all'`
     * - `includeDisabled`: bool (default `false`)
     * - `includeReserved`: bool (default `false`)
     * - `defaultVehicleName`: fallback display label when vehicle type is unknown (default `'Vehicle'`)
     *
     * @param array<string, mixed> $system
     * @param array<string, mixed> $vehicleStatus
     * @param array<string, mixed> $vehicleTypes
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    public static function vehicleFeatures(
        array $system,
        array $vehicleStatus,
        array $vehicleTypes = [],
        array $options = [],
    ): array {
        $bbox = self::normalizeBbox($options['bbox'] ?? null);
        $source = (string) ($options['source'] ?? 'gbfs');
        $sourceUrl = (string) ($options['sourceUrl'] ?? '');
        $lang = (string) ($options['lang'] ?? 'en');
        $vehicleFilter = (string) ($options['vehicleFilter'] ?? 'free_floating');
        $includeDisabled = (bool) ($options['includeDisabled'] ?? false);
        $includeReserved = (bool) ($options['includeReserved'] ?? false);
        $defaultName = (string) ($options['defaultVehicleName'] ?? 'Vehicle');
        $formFactorLabels = is_array($options['formFactorLabels'] ?? null)
            ? array_merge(self::DEFAULT_FORM_FACTOR_LABELS, $options['formFactorLabels'])
            : self::DEFAULT_FORM_FACTOR_LABELS;

        $typeNames = self::vehicleTypeNames($vehicleTypes, $lang, $formFactorLabels);

        $rawVehicles = $vehicleStatus['data']['vehicles']
            ?? $vehicleStatus['data']['bikes']
            ?? [];

        $features = [];
        foreach (self::listOfMaps($rawVehicles) as $vehicle) {
            if (!$includeDisabled && (bool) ($vehicle['is_disabled'] ?? false)) {
                continue;
            }
            if (!$includeReserved && (bool) ($vehicle['is_reserved'] ?? false)) {
                continue;
            }

            $stationId = (string) ($vehicle['station_id'] ?? '');
            if ($vehicleFilter === 'free_floating' && $stationId !== '') {
                continue;
            }
            if ($vehicleFilter === 'docked' && $stationId === '') {
                continue;
            }

            $lon = self::nullableFloat($vehicle['lon'] ?? null);
            $lat = self::nullableFloat($vehicle['lat'] ?? null);
            if ($lon === null || $lat === null) {
                continue;
            }
            if ($bbox !== null && !self::pointInBbox($bbox, $lon, $lat)) {
                continue;
            }

            $vehicleId = (string) ($vehicle['vehicle_id'] ?? $vehicle['bike_id'] ?? '');
            $typeId = (string) ($vehicle['vehicle_type_id'] ?? '');
            $typeName = $typeNames[$typeId] ?? ($typeId !== '' ? $typeId : $defaultName);
            $fuel = self::nullableFloat($vehicle['current_fuel_percent'] ?? null);
            $range = self::nullableFloat($vehicle['current_range_meters'] ?? null);
            $featureId = $source . '-vehicle-' . ($vehicleId !== '' ? $vehicleId : ($lon . ',' . $lat));

            $features[] = [
                'type' => 'Feature',
                'id' => $featureId,
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [$lon, $lat],
                ],
                'properties' => [
                    'id' => $featureId,
                    'vehicleId' => $vehicleId,
                    'stationId' => $stationId !== '' ? $stationId : null,
                    'name' => $typeName,
                    'kind' => 'vehicle',
                    'vehicleTypeId' => $typeId,
                    'fuelPercent' => $fuel,
                    'rangeMeters' => $range,
                    'rentalUris' => is_array($vehicle['rental_uris'] ?? null) ? $vehicle['rental_uris'] : [],
                    'systemName' => (string) ($system['name'] ?? ''),
                    'operator' => (string) ($system['operator'] ?? ''),
                    'licenseId' => (string) ($system['license_id'] ?? ''),
                    'source' => $source,
                    'sourceUrl' => $sourceUrl,
                    'sourceUpdatedAt' => self::sourceTimestamp($vehicleStatus['last_updated'] ?? null),
                    'observedAt' => self::sourceTimestamp($vehicle['last_reported'] ?? null),
                ],
            ];
        }

        return $features;
    }

    /**
     * Extract normalized system metadata from a `system_information` payload (v2 or v3).
     *
     * @param array<string, mixed> $payload
     * @return array{system_id: string, name: string, operator: string, url: string, license_id: string}
     */
    public static function systemFromInformation(array $payload, string $lang = 'en'): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        return [
            'system_id' => (string) ($data['system_id'] ?? ''),
            'name' => self::localizedText($data['name'] ?? '', $lang),
            'operator' => self::localizedText($data['operator'] ?? '', $lang),
            'url' => (string) ($data['url'] ?? ''),
            'license_id' => (string) ($data['license_id'] ?? ''),
        ];
    }

    /**
     * Build a map of `[vehicle_type_id => displayLabel]` from a `vehicle_types` payload.
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $formFactorLabels
     * @return array<string, string>
     */
    public static function vehicleTypeNames(
        array $payload,
        string $lang = 'en',
        array $formFactorLabels = self::DEFAULT_FORM_FACTOR_LABELS,
    ): array {
        $names = [];
        foreach (self::listOfMaps($payload['data']['vehicle_types'] ?? []) as $type) {
            $id = (string) ($type['vehicle_type_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $form = (string) ($type['form_factor'] ?? '');
            $explicitName = trim(self::localizedText($type['name'] ?? '', $lang));
            if ($form !== '' && isset($formFactorLabels[$form])) {
                $names[$id] = $formFactorLabels[$form];
            } elseif ($explicitName !== '') {
                $names[$id] = $explicitName;
            } else {
                $names[$id] = $form !== '' ? $form : $id;
            }
        }

        return $names;
    }

    /**
     * Wrap features into a GeoJSON FeatureCollection array.
     *
     * @param list<array<string, mixed>> $features
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function featureCollection(array $features, array $metadata = []): array
    {
        $collection = [
            'type' => 'FeatureCollection',
            'features' => $features,
        ];

        if ($metadata !== []) {
            $collection['metadata'] = $metadata;
        }

        return $collection;
    }

    /**
     * Resolve a GBFS v2 plain string or a GBFS v3 localized text array
     * (`[['text' => '...', 'language' => 'en']]`).
     */
    public static function localizedText(mixed $value, string $preferredLang = 'en'): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }

        $fallback = '';
        foreach ($value as $entry) {
            if (!is_array($entry) || !is_string($entry['text'] ?? null)) {
                continue;
            }
            $text = $entry['text'];
            if ($fallback === '' && $text !== '') {
                $fallback = $text;
            }
            $entryLang = (string) ($entry['language'] ?? '');
            if ($entryLang !== '' && (strcasecmp($entryLang, $preferredLang) === 0 || str_starts_with(strtolower($entryLang), strtolower($preferredLang) . '-'))) {
                return $text;
            }
        }

        return $fallback;
    }

    /**
     * @return ?array{0: float, 1: float, 2: float, 3: float}
     */
    private static function normalizeBbox(mixed $bbox): ?array
    {
        if (!is_array($bbox) || count($bbox) !== 4) {
            return null;
        }

        $values = array_values($bbox);

        return [
            (float) $values[0],
            (float) $values[1],
            (float) $values[2],
            (float) $values[3],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listOfMaps(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }
        if (!array_is_list($value)) {
            return [$value];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $bbox
     */
    private static function pointInBbox(array $bbox, float $lon, float $lat): bool
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $bbox;

        return $lon >= $minLon && $lon <= $maxLon && $lat >= $minLat && $lat <= $maxLat;
    }

    private static function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    private static function sourceTimestamp(mixed $value): ?string
    {
        if (is_int($value) && $value > 0) {
            return gmdate('Y-m-d\TH:i:s\Z', $value);
        }
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        return null;
    }
}
