<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgtfs;

/**
 * A GTFS shape polyline with cumulative lengths, used to read the local direction of travel.
 *
 * Projection uses a local equirectangular approximation around the query point, which is
 * accurate to well below a meter at platform scale.
 */
final class ShapeGeometry
{
    /** @var list<array{0: float, 1: float}> */
    private array $coordinates;

    /** @var list<float> */
    private array $cumulative = [];

    /**
     * @param list<array{0: float, 1: float}> $coordinates
     */
    public function __construct(array $coordinates)
    {
        $clean = [];
        foreach ($coordinates as $coordinate) {
            $coordinate = [(float) $coordinate[0], (float) $coordinate[1]];
            if ($clean !== [] && $clean[array_key_last($clean)] === $coordinate) {
                continue;
            }
            $clean[] = $coordinate;
        }

        $this->coordinates = $clean;
        $length = 0.0;
        foreach ($this->coordinates as $index => $coordinate) {
            if ($index > 0) {
                $length += GeoBearing::distanceMeters($this->coordinates[$index - 1], $coordinate);
            }
            $this->cumulative[] = $length;
        }
    }

    public function isUsable(): bool
    {
        return count($this->coordinates) >= 2 && $this->length() > 0.0;
    }

    public function length(): float
    {
        return $this->cumulative === [] ? 0.0 : $this->cumulative[array_key_last($this->cumulative)];
    }

    /**
     * Every distinct pass of the shape near a point: contiguous runs of segments within
     * $maxDistance and within $tolerance of the overall best distance, best segment per run.
     *
     * @param array{0: float, 1: float} $point
     * @return list<array{along: float, distance: float}>
     */
    public function passes(array $point, float $maxDistance, float $tolerance): array
    {
        if (!$this->isUsable()) {
            return [];
        }

        $segments = [];
        $best = INF;
        $segmentCount = count($this->coordinates) - 1;
        for ($index = 0; $index < $segmentCount; $index++) {
            $projection = $this->projectOnSegment($point, $index);
            $segments[$index] = $projection;
            $best = min($best, $projection['distance']);
        }

        if ($best > $maxDistance) {
            return [];
        }

        $limit = min($maxDistance, $best + $tolerance);
        $passes = [];
        $current = null;
        $previous = null;
        foreach ($segments as $index => $projection) {
            if ($projection['distance'] > $limit) {
                if ($current !== null) {
                    $passes[] = ['along' => $current['along'], 'distance' => $current['distance']];
                    $current = null;
                }
                $previous = null;
                continue;
            }

            // Neighboring segments are one pass only when the closest points meet at their shared
            // vertex; two interior projections mean the shape comes back (hairpin, out-and-back).
            $continuesPass = $previous !== null
                && $index === $previous['index'] + 1
                && ($previous['t'] >= 1.0 - 1e-9 || $projection['t'] <= 1e-9);

            if (!$continuesPass) {
                if ($current !== null) {
                    $passes[] = ['along' => $current['along'], 'distance' => $current['distance']];
                }
                $current = $projection;
            } elseif ($projection['distance'] < $current['distance']) {
                $current = $projection;
            }
            $previous = ['index' => $index, 't' => $projection['t']];
        }
        if ($current !== null) {
            $passes[] = ['along' => $current['along'], 'distance' => $current['distance']];
        }

        return $passes;
    }

    /**
     * @return array{0: float, 1: float}
     */
    public function pointAt(float $along): array
    {
        $along = max(0.0, min($this->length(), $along));
        $low = 0;
        $high = count($this->cumulative) - 1;
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            if ($this->cumulative[$middle] <= $along) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        $segmentLength = $this->cumulative[$high] - $this->cumulative[$low];
        $t = $segmentLength > 0.0 ? ($along - $this->cumulative[$low]) / $segmentLength : 0.0;
        $a = $this->coordinates[$low];
        $b = $this->coordinates[$high];

        return [
            $a[0] + ($b[0] - $a[0]) * $t,
            $a[1] + ($b[1] - $a[1]) * $t,
        ];
    }

    /**
     * Bearing of the shape from $along over the next $distance meters, or null when too short.
     */
    public function tangentBearing(float $along, float $distance): ?float
    {
        $end = min($this->length(), $along + $distance);
        if ($end - $along < 1.0) {
            return null;
        }

        return GeoBearing::initialBearing($this->pointAt($along), $this->pointAt($end));
    }

    /**
     * @param array{0: float, 1: float} $point
     * @return array{along: float, distance: float, t: float}
     */
    private function projectOnSegment(array $point, int $index): array
    {
        $a = $this->coordinates[$index];
        $b = $this->coordinates[$index + 1];
        $metersPerDegreeLatitude = 111132.0;
        $metersPerDegreeLongitude = 111320.0 * cos(deg2rad((float) $point[1]));

        $ax = ($a[0] - $point[0]) * $metersPerDegreeLongitude;
        $ay = ($a[1] - $point[1]) * $metersPerDegreeLatitude;
        $bx = ($b[0] - $point[0]) * $metersPerDegreeLongitude;
        $by = ($b[1] - $point[1]) * $metersPerDegreeLatitude;
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $lengthSquared = $dx * $dx + $dy * $dy;
        $t = $lengthSquared > 0.0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $lengthSquared)) : 0.0;

        $segmentLength = $this->cumulative[$index + 1] - $this->cumulative[$index];

        return [
            'along' => $this->cumulative[$index] + $segmentLength * $t,
            'distance' => hypot($ax + $dx * $t, $ay + $dy * $t),
            't' => $t,
        ];
    }
}
