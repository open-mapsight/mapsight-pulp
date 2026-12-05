<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgtfs;

/**
 * Small spherical helpers for stop direction bearings.
 *
 * Bearings are compass degrees: 0 = north, 90 = east, clockwise, normalized to [0, 360).
 * Coordinates are GeoJSON order: [longitude, latitude].
 */
final class GeoBearing
{
    private const EARTH_RADIUS_METERS = 6371008.8;

    /**
     * Initial great-circle bearing from $from to $to.
     *
     * @param array{0: float, 1: float} $from
     * @param array{0: float, 1: float} $to
     */
    public static function initialBearing(array $from, array $to): float
    {
        $lat1 = deg2rad((float) $from[1]);
        $lat2 = deg2rad((float) $to[1]);
        $deltaLon = deg2rad((float) $to[0] - (float) $from[0]);

        $y = sin($deltaLon) * cos($lat2);
        $x = cos($lat1) * sin($lat2) - sin($lat1) * cos($lat2) * cos($deltaLon);

        return self::normalize(rad2deg(atan2($y, $x)));
    }

    /**
     * Bearing of travel when arriving at $to from $from (final great-circle bearing).
     *
     * @param array{0: float, 1: float} $from
     * @param array{0: float, 1: float} $to
     */
    public static function finalBearing(array $from, array $to): float
    {
        return self::normalize(self::initialBearing($to, $from) + 180.0);
    }

    /**
     * @param array{0: float, 1: float} $a
     * @param array{0: float, 1: float} $b
     */
    public static function distanceMeters(array $a, array $b): float
    {
        $lat1 = deg2rad((float) $a[1]);
        $lat2 = deg2rad((float) $b[1]);
        $deltaLat = $lat2 - $lat1;
        $deltaLon = deg2rad((float) $b[0] - (float) $a[0]);

        $h = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLon / 2) ** 2;

        return 2 * self::EARTH_RADIUS_METERS * asin(min(1.0, sqrt($h)));
    }

    /**
     * Point reached from $origin after $distanceMeters on $bearing.
     *
     * @param array{0: float, 1: float} $origin
     * @return array{0: float, 1: float}
     */
    public static function destination(array $origin, float $bearing, float $distanceMeters): array
    {
        $lat1 = deg2rad((float) $origin[1]);
        $lon1 = deg2rad((float) $origin[0]);
        $theta = deg2rad($bearing);
        $delta = $distanceMeters / self::EARTH_RADIUS_METERS;

        $lat2 = asin(sin($lat1) * cos($delta) + cos($lat1) * sin($delta) * cos($theta));
        $lon2 = $lon1 + atan2(
            sin($theta) * sin($delta) * cos($lat1),
            cos($delta) - sin($lat1) * sin($lat2)
        );

        return [rad2deg($lon2), rad2deg($lat2)];
    }

    public static function normalize(float $bearing): float
    {
        if (!is_finite($bearing)) {
            return 0.0;
        }

        $bearing = fmod($bearing, 360.0);
        if ($bearing < 0) {
            $bearing += 360.0;
        }

        // fmod() can return 360 - epsilon for tiny negative inputs; keep the range half-open.
        return $bearing >= 360.0 ? 0.0 : $bearing;
    }

    /**
     * Smallest absolute angle between two bearings, in [0, 180].
     */
    public static function angularDifference(float $a, float $b): float
    {
        $difference = abs(self::normalize($a) - self::normalize($b));

        return $difference > 180.0 ? 360.0 - $difference : $difference;
    }

    /**
     * Unit vector components for a bearing, weighted.
     *
     * @return array{0: float, 1: float} [sum of sin, sum of cos]
     */
    public static function vector(float $bearing, float $weight = 1.0): array
    {
        $radians = deg2rad($bearing);

        return [sin($radians) * $weight, cos($radians) * $weight];
    }

    /**
     * Circular mean of a weighted vector sum: atan2(sum sin, sum cos).
     *
     * Returns null for the bearing when there is no weight or the resultant vanishes
     * (for example two equal, exactly opposite directions).
     *
     * @param array{0: float, 1: float} $vectorSum [sum of weighted sin, sum of weighted cos]
     * @return array{bearing: ?float, concentration: float}
     */
    public static function circularMean(array $vectorSum, float $totalWeight): array
    {
        if ($totalWeight <= 0.0) {
            return ['bearing' => null, 'concentration' => 0.0];
        }

        $length = hypot((float) $vectorSum[0], (float) $vectorSum[1]);
        $concentration = min(1.0, $length / $totalWeight);
        if ($length < 1e-9 * $totalWeight) {
            return ['bearing' => null, 'concentration' => 0.0];
        }

        return [
            'bearing' => self::normalize(rad2deg(atan2((float) $vectorSum[0], (float) $vectorSum[1]))),
            'concentration' => $concentration,
        ];
    }

    /**
     * Round a bearing for output while keeping the [0, 360) range (359.6 -> 0, not 360).
     */
    public static function roundBearing(float $bearing, int $precision = 0): float|int
    {
        $rounded = round(self::normalize($bearing), $precision);
        if ($rounded >= 360.0) {
            $rounded = 0.0;
        }

        return $precision === 0 ? (int) $rounded : $rounded;
    }
}
