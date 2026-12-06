<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use Location\Bearing\BearingSpherical;
use Location\Coordinate;
use Location\Distance\Haversine;
use Location\Line;
use Location\Utility\PerpendicularDistance;

/**
 * One segment of a line or polygon ring, prepared once for distance queries.
 *
 * Segments are great-circle arcs, as in phpgeo. The bounding box includes the
 * poleward bulge of the arc, so it can be used as a conservative prefilter.
 *
 * @internal used by SpatialGeometry
 */
final class SpatialSegment
{
    private static ?Haversine $haversine = null;
    private static ?BearingSpherical $bearing = null;
    private static ?PerpendicularDistance $perpendicular = null;

    public readonly Line $line;
    public readonly float $minLng;
    public readonly float $minLat;
    public readonly float $maxLng;
    public readonly float $maxLat;
    private readonly bool $degenerate;
    private readonly float $bearingAB;
    private readonly float $bearingBA;

    public function __construct(
        public readonly Coordinate $a,
        public readonly Coordinate $b,
    ) {
        $this->line = new Line($a, $b);
        $length = $this->haversine()->getDistance($a, $b);
        $this->degenerate = $length < 0.001;
        $this->bearingAB = $this->bearing()->calculateBearing($a, $b);
        $this->bearingBA = $this->bearing()->calculateBearing($b, $a);

        $bulge = $this->bulgeDegrees($length, max(abs($a->getLat()), abs($b->getLat())));
        $this->minLng = min($a->getLng(), $b->getLng());
        $this->maxLng = max($a->getLng(), $b->getLng());
        $this->minLat = max(-90.0, min($a->getLat(), $b->getLat()) - $bulge);
        $this->maxLat = min(90.0, max($a->getLat(), $b->getLat()) + $bulge);
    }

    /**
     * Geodesic distance in metres from `$point` to the nearest point of this segment.
     *
     * phpgeo's PointToLineDistance is not used: its bisection returns the distance to a
     * quarter point when the point lies abeam the middle of a (sub-)segment. Instead, the
     * cross-track distance (PerpendicularDistance) is used when the perpendicular foot lies
     * within the segment, that is when the angles at both ends are at most 90°, and the
     * distance to the nearer end otherwise.
     */
    public function distanceFrom(Coordinate $point): float
    {
        $haversine = $this->haversine();
        $distance = min($haversine->getDistance($point, $this->a), $haversine->getDistance($point, $this->b));

        // A quarter of a great circle: beyond it the perpendicular foot may lie on the far side.
        if ($this->degenerate || $distance === 0.0 || $distance >= 1.0e7) {
            return $distance;
        }

        $bearing = $this->bearing();
        if ($this->angleBetween($bearing->calculateBearing($this->a, $point), $this->bearingAB) > 90.0
            || $this->angleBetween($bearing->calculateBearing($this->b, $point), $this->bearingBA) > 90.0) {
            return $distance;
        }

        return min($distance, $this->perpendicular()->getPerpendicularDistance($point, $this->line));
    }

    private function angleBetween(float $bearing1, float $bearing2): float
    {
        $difference = fmod(abs($bearing1 - $bearing2), 360.0);

        return $difference > 180.0 ? 360.0 - $difference : $difference;
    }

    /**
     * Upper bound for how far a great-circle arc of `$length` metres reaches poleward of
     * its end points: about L² · tan(φ) / 8 (in radians), doubled for safety.
     */
    private function bulgeDegrees(float $length, float $absLat): float
    {
        $arc = $length / SpatialGeometry::earthRadius();
        if ($arc > 0.1) {
            return 90.0;
        }

        return rad2deg($arc * $arc * tan(deg2rad(min($absLat, 89.0))) / 4.0);
    }

    private function haversine(): Haversine
    {
        return self::$haversine ??= new Haversine();
    }

    private function bearing(): BearingSpherical
    {
        return self::$bearing ??= new BearingSpherical();
    }

    private function perpendicular(): PerpendicularDistance
    {
        return self::$perpendicular ??= new PerpendicularDistance();
    }
}
