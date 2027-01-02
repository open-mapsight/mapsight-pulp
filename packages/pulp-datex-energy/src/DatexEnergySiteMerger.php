<?php

declare(strict_types=1);

namespace OpenMapsight\pulpdatexenergy;

/**
 * Presentation-neutral spatial deduplication and coincident-pin stacking for EV charging site features.
 */
final class DatexEnergySiteMerger
{
    /** Same-pin epsilon (~2x six-decimal degree rounding). */
    public const DEFAULT_MATCH_METERS = 0.2;

    /** Default stacking radius for collapsing coincident map pins. */
    public const DEFAULT_COMBINE_METERS = 2.0;

    /**
     * Extract `[lon, lat]` from a GeoJSON Point feature, or null if unavailable.
     *
     * @param array<string, mixed> $feature
     * @return array{0: float, 1: float}|null
     */
    public static function featureLonLat(array $feature): ?array
    {
        $coords = $feature['geometry']['coordinates'] ?? null;
        if (!is_array($coords) || count($coords) < 2 || !is_numeric($coords[0]) || !is_numeric($coords[1])) {
            return null;
        }

        return [(float) $coords[0], (float) $coords[1]];
    }

    /**
     * Great-circle distance in meters between two WGS84 points (Haversine).
     */
    public static function distanceMeters(float $lon1, float $lat1, float $lon2, float $lat2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }

    /**
     * Non-mutating spatial join report between local and remote (e.g. Mobilithek) site features.
     *
     * @param list<array<string, mixed>> $localFeatures
     * @param list<array<string, mixed>> $remoteFeatures
     * @return array{
     *     matches: list<array{distance: float, local: array<string, mixed>, remote: array<string, mixed>}>,
     *     unmatchedLocal: list<array<string, mixed>>,
     *     unmatchedRemote: list<array<string, mixed>>,
     * }
     */
    public static function matchReport(
        array $localFeatures,
        array $remoteFeatures,
        float $meters = self::DEFAULT_MATCH_METERS,
    ): array {
        $used = [];
        $matches = [];
        $unmatchedLocal = [];

        foreach ($localFeatures as $local) {
            if (!is_array($local)) {
                continue;
            }
            $matchIndex = self::closestRemoteIndex($local, $remoteFeatures, $used, $meters);
            if ($matchIndex === null) {
                $unmatchedLocal[] = $local;
                continue;
            }
            $used[$matchIndex] = true;
            $localCoords = self::featureLonLat($local);
            $remoteCoords = self::featureLonLat($remoteFeatures[$matchIndex]);
            $distance = ($localCoords !== null && $remoteCoords !== null)
                ? self::distanceMeters($localCoords[0], $localCoords[1], $remoteCoords[0], $remoteCoords[1])
                : 0.0;
            $matches[] = [
                'distance' => $distance,
                'local' => $local,
                'remote' => $remoteFeatures[$matchIndex],
            ];
        }

        $unmatchedRemote = [];
        foreach ($remoteFeatures as $index => $remote) {
            if (!isset($used[$index]) && is_array($remote)) {
                $unmatchedRemote[] = $remote;
            }
        }

        return [
            'matches' => $matches,
            'unmatchedLocal' => $unmatchedLocal,
            'unmatchedRemote' => $unmatchedRemote,
        ];
    }

    /**
     * Merge local and remote charging site features by spatial proximity within `$meters`.
     *
     * Each local feature is matched to at most one closest unmatched remote feature within `$meters`.
     * Provide `$onMatch(array $local, array $remote, float $distance): array` to customize enrichment;
     * otherwise EVSE IDs and missing DATEX site metadata are merged presentation-neutrally.
     *
     * @param list<array<string, mixed>> $localFeatures
     * @param list<array<string, mixed>> $remoteFeatures
     * @param ?callable(array<string, mixed>, array<string, mixed>, float): array<string, mixed> $onMatch
     * @return list<array<string, mixed>>
     */
    public static function mergeLocalAndRemote(
        array $localFeatures,
        array $remoteFeatures,
        float $meters = self::DEFAULT_MATCH_METERS,
        ?callable $onMatch = null,
    ): array {
        $used = [];
        $merged = [];

        foreach ($localFeatures as $local) {
            if (!is_array($local)) {
                continue;
            }
            $matchIndex = self::closestRemoteIndex($local, $remoteFeatures, $used, $meters);
            if ($matchIndex !== null) {
                $used[$matchIndex] = true;
                $remote = $remoteFeatures[$matchIndex];
                $localCoords = self::featureLonLat($local);
                $remoteCoords = self::featureLonLat($remote);
                $distance = ($localCoords !== null && $remoteCoords !== null)
                    ? self::distanceMeters($localCoords[0], $localCoords[1], $remoteCoords[0], $remoteCoords[1])
                    : 0.0;
                $local = $onMatch !== null
                    ? $onMatch($local, $remote, $distance)
                    : self::defaultMergeMatchedPair($local, $remote);
            }
            $merged[] = $local;
        }

        foreach ($remoteFeatures as $index => $remote) {
            if (!isset($used[$index]) && is_array($remote)) {
                $merged[] = $remote;
            }
        }

        return $merged;
    }

    /**
     * Cluster coincident point features within `$meters` using Union-Find connected components.
     *
     * @param list<array<string, mixed>> $features
     * @return list<list<array<string, mixed>>>
     */
    public static function groupCoincident(
        array $features,
        float $meters = self::DEFAULT_COMBINE_METERS,
    ): array {
        $valid = [];
        foreach ($features as $feature) {
            if (is_array($feature)) {
                $valid[] = $feature;
            }
        }

        $count = count($valid);
        if ($count === 0) {
            return [];
        }
        if ($count === 1) {
            return [[$valid[0]]];
        }

        $parent = range(0, $count - 1);
        $find = static function (int $index) use (&$parent, &$find): int {
            if ($parent[$index] !== $index) {
                $parent[$index] = $find($parent[$index]);
            }

            return $parent[$index];
        };

        $coords = [];
        foreach ($valid as $index => $feature) {
            $coords[$index] = self::featureLonLat($feature);
        }

        for ($i = 0; $i < $count; $i++) {
            if ($coords[$i] === null) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                if ($coords[$j] === null) {
                    continue;
                }
                if (self::distanceMeters($coords[$i][0], $coords[$i][1], $coords[$j][0], $coords[$j][1]) <= $meters) {
                    $rootI = $find($i);
                    $rootJ = $find($j);
                    if ($rootI !== $rootJ) {
                        $parent[$rootJ] = $rootI;
                    }
                }
            }
        }

        $groups = [];
        foreach ($valid as $index => $feature) {
            $groups[$find($index)][] = $feature;
        }

        return array_values($groups);
    }

    /**
     * Collapse coincident features within `$meters` into single features.
     *
     * Provide `$combiner(list<array<string, mixed>> $cluster): array<string, mixed>` for custom
     * presentation; otherwise clusters are combined presentation-neutrally.
     *
     * @param list<array<string, mixed>> $features
     * @param ?callable(list<array<string, mixed>>): array<string, mixed> $combiner
     * @return list<array<string, mixed>>
     */
    public static function combineCoincident(
        array $features,
        float $meters = self::DEFAULT_COMBINE_METERS,
        ?callable $combiner = null,
    ): array {
        $combined = [];
        foreach (self::groupCoincident($features, $meters) as $cluster) {
            if (count($cluster) === 1) {
                $combined[] = $cluster[0];
                continue;
            }

            $combined[] = $combiner !== null
                ? $combiner($cluster)
                : self::defaultCombineCluster($cluster);
        }

        return $combined;
    }

    /**
     * @param array<string, mixed> $local
     * @param list<array<string, mixed>> $remoteFeatures
     * @param array<int, true> $used
     */
    private static function closestRemoteIndex(
        array $local,
        array $remoteFeatures,
        array $used,
        float $meters,
    ): ?int {
        $localCoords = self::featureLonLat($local);
        if ($localCoords === null) {
            return null;
        }

        $bestIndex = null;
        $bestDistance = $meters + 1.0;

        foreach ($remoteFeatures as $index => $remote) {
            if (isset($used[$index]) || !is_array($remote)) {
                continue;
            }
            $remoteCoords = self::featureLonLat($remote);
            if ($remoteCoords === null) {
                continue;
            }
            $distance = self::distanceMeters($localCoords[0], $localCoords[1], $remoteCoords[0], $remoteCoords[1]);
            if ($distance <= $meters && $distance < $bestDistance) {
                $bestDistance = $distance;
                $bestIndex = $index;
            }
        }

        return $bestIndex;
    }

    /**
     * @param array<string, mixed> $local
     * @param array<string, mixed> $remote
     * @return array<string, mixed>
     */
    private static function defaultMergeMatchedPair(array $local, array $remote): array
    {
        $localProps = is_array($local['properties'] ?? null) ? $local['properties'] : [];
        $remoteProps = is_array($remote['properties'] ?? null) ? $remote['properties'] : [];

        $evseIds = DatexEnergyStatus::normalizeEvseIds(array_merge(
            DatexEnergyStatus::evseIdsFromProperties($localProps),
            DatexEnergyStatus::evseIdsFromProperties($remoteProps),
        ));
        if ($evseIds !== []) {
            $localProps['evseIds'] = $evseIds;
        }

        foreach (['siteId', 'chargingPoints', 'connectorTypes', 'currentTypes', 'maxPowerWatts', 'lastUpdated'] as $key) {
            if ((!isset($localProps[$key]) || $localProps[$key] === '' || $localProps[$key] === []) && isset($remoteProps[$key])) {
                $localProps[$key] = $remoteProps[$key];
            }
        }

        $local['properties'] = $localProps;

        return $local;
    }

    /**
     * @param list<array<string, mixed>> $cluster
     * @return array<string, mixed>
     */
    private static function defaultCombineCluster(array $cluster): array
    {
        usort($cluster, static fn(array $a, array $b): int => strnatcmp(
            (string) ($a['properties']['name'] ?? ''),
            (string) ($b['properties']['name'] ?? ''),
        ));

        $first = $cluster[0];
        $props = is_array($first['properties'] ?? null) ? $first['properties'] : [];

        $evseIds = [];
        $siteIds = [];
        $chargingPoints = [];
        $connectorTypes = [];
        $currentTypes = [];
        $maxPowerWatts = 0;

        foreach ($cluster as $feature) {
            $fp = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
            $evseIds = array_merge($evseIds, DatexEnergyStatus::evseIdsFromProperties($fp));
            if (is_string($fp['siteId'] ?? null) && $fp['siteId'] !== '') {
                $siteIds[] = $fp['siteId'];
            }
            if (is_array($fp['chargingPoints'] ?? null)) {
                $chargingPoints = array_merge($chargingPoints, $fp['chargingPoints']);
            }
            if (is_array($fp['connectorTypes'] ?? null)) {
                $connectorTypes = array_merge($connectorTypes, $fp['connectorTypes']);
            }
            if (is_array($fp['currentTypes'] ?? null)) {
                $currentTypes = array_merge($currentTypes, $fp['currentTypes']);
            }
            $maxPowerWatts = max($maxPowerWatts, (int) ($fp['maxPowerWatts'] ?? 0));
        }

        $props['evseIds'] = DatexEnergyStatus::normalizeEvseIds($evseIds);
        $siteIds = array_values(array_unique($siteIds));
        if ($siteIds !== []) {
            $props['siteId'] = $siteIds[0];
            if (count($siteIds) > 1) {
                $props['siteIds'] = $siteIds;
            }
        }
        if ($chargingPoints !== []) {
            $props['chargingPoints'] = array_values($chargingPoints);
        }
        if ($connectorTypes !== []) {
            $props['connectorTypes'] = array_values(array_unique(array_map('strval', $connectorTypes)));
        }
        if ($currentTypes !== []) {
            $props['currentTypes'] = array_values(array_unique(array_map('strval', $currentTypes)));
        }
        if ($maxPowerWatts > 0) {
            $props['maxPowerWatts'] = $maxPowerWatts;
        }
        $props['stationCount'] = count($cluster);
        $props['chargingPointCount'] = $chargingPoints !== [] ? count($chargingPoints) : count($props['evseIds']);

        $first['properties'] = $props;

        return $first;
    }
}
