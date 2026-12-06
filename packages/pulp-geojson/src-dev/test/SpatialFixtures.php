<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use OpenMapsight\pulp\File;

/**
 * Made-up geometries for the spatial join tests, around lon 10.00–10.04, lat 50.00–50.02.
 *
 * At latitude 50°, 0.001° of latitude is 111.195 m and 0.001° of longitude 71.474 m on
 * phpgeo's sphere.
 *
 *   lat 50.020 +-------------------------+
 *              |  ring    +-------+      |
 *              |          | hole  |      |
 *              |          +-------+      |
 *   lat 50.010 +------------+------------+
 *              |   west     |    east    |   islands (two parts)
 *   lat 50.000 +------------+------------+   lon 10.030–10.036
 *          lon 10.000   10.010       10.020
 */
final class SpatialFixtures
{
    public static function feature(?array $geometry, array $properties = []): array
    {
        return ['type' => 'Feature', 'geometry' => $geometry, 'properties' => $properties];
    }

    public static function collection(array $features, ?string $crs = null): array
    {
        $collection = ['type' => 'FeatureCollection', 'features' => $features];
        if ($crs !== null) {
            $collection['crs'] = ['type' => 'name', 'properties' => ['name' => $crs]];
        }

        return $collection;
    }

    public static function file(string $fileName, array $content): File
    {
        $file = new File($fileName);
        $file->content = $content;

        return $file;
    }

    public static function point(float $lng, float $lat): array
    {
        return ['type' => 'Point', 'coordinates' => [$lng, $lat]];
    }

    public static function line(array ...$positions): array
    {
        return ['type' => 'LineString', 'coordinates' => $positions];
    }

    /**
     * Closed rectangular ring, counter-clockwise.
     */
    public static function rectangle(float $west, float $south, float $east, float $north): array
    {
        return [[$west, $south], [$east, $south], [$east, $north], [$west, $north], [$west, $south]];
    }

    /**
     * @return list<array> west, east, ring (with a hole), islands (MultiPolygon), and a
     *   line feature that containing() ignores
     */
    public static function areas(): array
    {
        return [
            self::feature(
                ['type' => 'Polygon', 'coordinates' => [self::rectangle(10.000, 50.000, 10.010, 50.010)]],
                ['name' => 'west'],
            ),
            self::feature(
                ['type' => 'Polygon', 'coordinates' => [self::rectangle(10.010, 50.000, 10.020, 50.010)]],
                ['name' => 'east'],
            ),
            self::feature(
                ['type' => 'Polygon', 'coordinates' => [
                    self::rectangle(10.000, 50.010, 10.020, 50.020),
                    array_reverse(self::rectangle(10.005, 50.013, 10.015, 50.017)),
                ]],
                ['name' => 'ring'],
            ),
            self::feature(
                ['type' => 'MultiPolygon', 'coordinates' => [
                    [self::rectangle(10.030, 50.000, 10.032, 50.002)],
                    [self::rectangle(10.034, 50.004, 10.036, 50.006)],
                ]],
                ['name' => 'islands'],
            ),
            self::feature(self::line([10.001, 50.001], [10.019, 50.019]), ['name' => 'diagonal']),
        ];
    }

    /**
     * @param list<array> $features
     *
     * @return list<string>
     */
    public static function names(array $features): array
    {
        return array_map(static fn(array $feature): string => $feature['properties']['name'], $features);
    }
}
