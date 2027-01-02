<?php

declare(strict_types=1);

namespace OpenMapsight\pulpcivitas;

use RuntimeException;
use stdClass;

class ThingGeoJson
{
    /**
     * Preserve each Thing's location geometry. Multiple Locations form a GeometryCollection.
     *
     * @param list<array<string, mixed>> $things
     * @param callable(array): int|string $id
     * @param callable(array): array<string, mixed> $properties
     * @return array{type: string, features: list<array<string, mixed>>}
     */
    public static function featureCollection(array $things, callable $id, callable $properties): array
    {
        $features = [];
        $ids = [];
        foreach ($things as $thing) {
            $featureId = $id($thing);
            if ((!is_string($featureId) && !is_int($featureId)) || $featureId === '') {
                throw new RuntimeException('Feature IDs must be nonempty strings or integers.');
            }
            $key = (string) $featureId;
            if (isset($ids[$key])) {
                throw new RuntimeException('Projected feature IDs must be unique.');
            }
            $ids[$key] = true;
            $selected = $properties($thing);
            if (!is_array($selected) || ($selected !== [] && array_is_list($selected))) {
                throw new RuntimeException('Projected feature properties must be an object.');
            }
            $features[] = [
                'type' => 'Feature',
                'id' => $featureId,
                'geometry' => self::geometry($thing),
                'properties' => $selected === [] ? new stdClass() : $selected,
            ];
        }

        return ['type' => 'FeatureCollection', 'features' => $features];
    }

    private static function geometry(array $thing): ?array
    {
        if (!isset($thing['Locations']) || !is_array($thing['Locations']) || !array_is_list($thing['Locations'])) {
            throw new RuntimeException('GeoJSON projection needs expanded Locations.');
        }
        if (isset($thing['Locations@iot.nextLink'])) {
            throw new RuntimeException('GeoJSON projection needs all Locations.');
        }
        $geometries = [];
        foreach ($thing['Locations'] as $location) {
            if (!in_array($location['encodingType'] ?? null, ['application/geo+json', 'application/vnd.geo+json'], true)) {
                throw new RuntimeException('SensorThings Locations must use GeoJSON encoding.');
            }
            $geometry = $location['location'] ?? null;
            if (!is_array($geometry)) {
                throw new RuntimeException('SensorThings Location has no geometry.');
            }
            if (($geometry['type'] ?? '') === 'Feature') {
                $geometry = $geometry['geometry'] ?? null;
                if ($geometry === null) {
                    continue;
                }
            }
            self::assertGeometry($geometry);
            $geometries[] = self::projectGeometry($geometry);
        }
        if ($geometries === []) {
            return null;
        }

        return count($geometries) === 1 ? $geometries[0] : ['type' => 'GeometryCollection', 'geometries' => $geometries];
    }

    private static function projectGeometry(array $geometry): array
    {
        if ($geometry['type'] === 'GeometryCollection') {
            return ['type' => 'GeometryCollection', 'geometries' => array_map(self::projectGeometry(...), $geometry['geometries'])];
        }

        return ['type' => $geometry['type'], 'coordinates' => $geometry['coordinates']];
    }

    private static function assertGeometry(mixed $geometry): void
    {
        if (!is_array($geometry)) {
            throw new RuntimeException('SensorThings Location must contain a GeoJSON geometry.');
        }
        $type = $geometry['type'] ?? '';
        if ($type === 'GeometryCollection') {
            if (!is_array($geometry['geometries'] ?? null) || !array_is_list($geometry['geometries'])) {
                throw new RuntimeException('GeoJSON GeometryCollection needs a geometries array.');
            }
            foreach ($geometry['geometries'] as $member) {
                self::assertGeometry($member);
            }

            return;
        }
        if (!in_array($type, ['Point', 'MultiPoint', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon'], true)
            || !is_array($geometry['coordinates'] ?? null)) {
            throw new RuntimeException('SensorThings Location must contain a GeoJSON geometry.');
        }
    }
}
