<?php

declare(strict_types=1);

namespace OpenMapsight\pulpics;

/**
 * Picks one position of a GeoJSON geometry for the iCalendar GEO property.
 */
final class Geometry
{
    /**
     * The Point itself, the first Point member of a GeometryCollection, otherwise the first
     * vertex of the geometry (or of the first collection member that has one).
     *
     * @return array{0: float, 1: float}|null [longitude, latitude] in GeoJSON axis order
     */
    public static function representativePoint(mixed $geometry): ?array
    {
        if (!is_array($geometry)) {
            return null;
        }

        if (($geometry['type'] ?? null) !== 'GeometryCollection') {
            return self::firstPosition($geometry['coordinates'] ?? null);
        }

        $members = is_array($geometry['geometries'] ?? null) ? $geometry['geometries'] : [];

        foreach ($members as $member) {
            if (is_array($member) && ($member['type'] ?? null) === 'Point') {
                $position = self::firstPosition($member['coordinates'] ?? null);
                if ($position !== null) {
                    return $position;
                }
            }
        }

        foreach ($members as $member) {
            $position = self::representativePoint($member);
            if ($position !== null) {
                return $position;
            }
        }

        return null;
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private static function firstPosition(mixed $coordinates): ?array
    {
        while (is_array($coordinates) && $coordinates !== []) {
            $first = $coordinates[array_key_first($coordinates)];

            if (is_int($first) || is_float($first)) {
                $longitude = $coordinates[0] ?? null;
                $latitude = $coordinates[1] ?? null;

                if ((is_int($longitude) || is_float($longitude)) && (is_int($latitude) || is_float($latitude))) {
                    return [(float) $longitude, (float) $latitude];
                }

                return null;
            }

            $coordinates = $first;
        }

        return null;
    }
}
