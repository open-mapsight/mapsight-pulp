<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use InvalidArgumentException;
use Location\Coordinate;
use Location\Distance\Haversine;
use Location\Ellipsoid;
use Location\Polygon;
use OpenMapsight\GeoJsonReproject;

/**
 * A GeoJSON geometry (WGS84 lon/lat) converted once into phpgeo objects for spatial
 * queries: vertices, segments, polygon rings and a conservative bounding box.
 *
 * @internal used by SpatialIndex
 */
final class SpatialGeometry
{
    private static ?Ellipsoid $ellipsoid = null;
    private static ?Haversine $haversine = null;

    /**
     * @param list<Coordinate> $vertices all positions in coordinate order
     * @param list<SpatialSegment> $segments
     * @param list<Coordinate> $points positions that are not part of a segment
     * @param list<array{outer: Polygon, holes: list<Polygon>, minLng: float, minLat: float, maxLng: float, maxLat: float}> $polygons
     */
    private function __construct(
        public readonly array $vertices,
        private readonly array $segments,
        private readonly array $points,
        private readonly array $polygons,
        public readonly Coordinate $anchor,
        public readonly float $minLng,
        public readonly float $minLat,
        public readonly float $maxLng,
        public readonly float $maxLat,
    ) {}

    /**
     * Returns null for a null geometry or a geometry without positions.
     *
     * @throws InvalidArgumentException for unsupported types and positions outside the
     *   WGS84 lon/lat range
     */
    public static function fromGeoJson(?array $geometry): ?self
    {
        if ($geometry === null) {
            return null;
        }

        $parts = ['vertices' => [], 'segments' => [], 'points' => [], 'polygons' => [], 'pointMember' => null];
        self::collect($geometry, $parts);

        if ($parts['vertices'] === []) {
            return null;
        }

        $minLng = $minLat = INF;
        $maxLng = $maxLat = -INF;
        foreach ($parts['vertices'] as $vertex) {
            $minLng = min($minLng, $vertex->getLng());
            $maxLng = max($maxLng, $vertex->getLng());
            $minLat = min($minLat, $vertex->getLat());
            $maxLat = max($maxLat, $vertex->getLat());
        }
        foreach ($parts['segments'] as $segment) {
            $minLat = min($minLat, $segment->minLat);
            $maxLat = max($maxLat, $segment->maxLat);
        }

        return new self(
            $parts['vertices'],
            $parts['segments'],
            $parts['points'],
            $parts['polygons'],
            $parts['pointMember'] ?? $parts['vertices'][0],
            $minLng,
            $minLat,
            $maxLng,
            $maxLat,
        );
    }

    /**
     * Converts a GeoJSON position (`[lon, lat]`) or Point geometry.
     *
     * @throws InvalidArgumentException
     */
    public static function coordinate(mixed $position): Coordinate
    {
        if (is_array($position) && ($position['type'] ?? null) === 'Point') {
            $position = $position['coordinates'] ?? null;
        }

        if (!is_array($position)
            || !array_key_exists(0, $position) || !array_key_exists(1, $position)
            || !is_int($position[0]) && !is_float($position[0])
            || !is_int($position[1]) && !is_float($position[1])) {
            throw new InvalidArgumentException('Invalid GeoJSON position: ' . json_encode($position));
        }

        $lng = (float) $position[0];
        $lat = (float) $position[1];
        if (!($lng >= -180.0 && $lng <= 180.0 && $lat >= -90.0 && $lat <= 90.0)) {
            throw new InvalidArgumentException(sprintf(
                'Position [%s, %s] is outside the WGS84 longitude/latitude range. Spatial joins'
                . ' expect GeoJSON in WGS84 lon/lat; reproject the data first, for example with'
                . " PulpGeoJSON::reproject('EPSG:4326').",
                $position[0],
                $position[1],
            ));
        }

        // One shared ellipsoid instead of a new one per coordinate.
        return new Coordinate($lat, $lng, self::$ellipsoid ??= Ellipsoid::createDefault());
    }

    /**
     * Throws if a FeatureCollection or Feature declares a `crs` other than WGS84 lon/lat.
     *
     * @throws InvalidArgumentException
     */
    public static function assertWgs84(array $data, string $source): void
    {
        $projection = GeoJsonReproject::getProjection($data);
        if ($projection === null && isset($data['crs'])) {
            $projection = json_encode($data['crs']);
        }

        if ($projection === null || self::isWgs84($projection)) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            '%s uses the coordinate reference system "%s". Spatial joins expect WGS84 lon/lat;'
            . " reproject the data first, for example with PulpGeoJSON::reproject('EPSG:4326').",
            $source,
            $projection,
        ));
    }

    private static function isWgs84(string $projection): bool
    {
        $name = strtoupper(trim($projection));

        return str_contains($name, 'CRS84')
            || in_array($name, ['WGS84', 'WGS 84'], true)
            || preg_match(
                '~^(?:EPSG:+|URN:OGC:DEF:CRS:EPSG:[\d.]*:|HTTPS?://WWW\.OPENGIS\.NET/DEF/CRS/EPSG/\d+/)4326$~',
                $name,
            ) === 1;
    }

    /**
     * The mean Earth radius in metres that phpgeo's spherical calculations use.
     */
    public static function earthRadius(): float
    {
        return (self::$ellipsoid ??= Ellipsoid::createDefault())->getArithmeticMeanRadius();
    }

    /**
     * Degrees of latitude and longitude that cover `$meters` around any position whose
     * latitude is at most `$absLat` away from the equator. Used to expand bounding boxes.
     *
     * @return array{0: float, 1: float} `[latitude delta, longitude delta]`
     */
    public static function degreesAround(float $meters, float $absLat): array
    {
        if (is_infinite($meters)) {
            return [INF, INF];
        }

        // + 1 cm: phpgeo's Haversine rounds distances to millimetres.
        $angle = ($meters + 0.01) / self::earthRadius();
        $phi = deg2rad(min(90.0, $absLat));
        if ($phi + $angle >= M_PI_2) {
            return [rad2deg($angle), INF];
        }

        return [rad2deg($angle), rad2deg(asin(min(1.0, sin($angle) / cos($phi)))) * (1 + 1e-9)];
    }

    /**
     * Gap between two longitude ranges in degrees, across the antimeridian if shorter.
     */
    public static function lngGap(float $aMin, float $aMax, float $bMin, float $bMax): float
    {
        $gap = max($bMin - $aMax, $aMin - $bMax);
        if ($gap <= 0.0) {
            return 0.0;
        }

        return min($gap, 360.0 - (max($aMax, $bMax) - min($aMin, $bMin)));
    }

    public function maxAbsLat(): float
    {
        return max(abs($this->minLat), abs($this->maxLat));
    }

    public function hasPolygons(): bool
    {
        return $this->polygons !== [];
    }

    /**
     * Boxes covering this geometry piece by piece (`[minLng, minLat, maxLng, maxLat]`):
     * one per segment, isolated point and polygon. Tighter than the bounding box for
     * long lines.
     *
     * @return list<array{0: float, 1: float, 2: float, 3: float}>
     */
    public function boxes(): array
    {
        $boxes = [];
        foreach ($this->segments as $segment) {
            $boxes[] = [$segment->minLng, $segment->minLat, $segment->maxLng, $segment->maxLat];
        }
        foreach ($this->points as $point) {
            $boxes[] = [$point->getLng(), $point->getLat(), $point->getLng(), $point->getLat()];
        }
        foreach ($this->polygons as $polygon) {
            $boxes[] = [$polygon['minLng'], $polygon['minLat'], $polygon['maxLng'], $polygon['maxLat']];
        }

        return $boxes;
    }

    /**
     * Whether a polygon of this geometry contains the position: inside the outer ring and
     * not inside a hole (phpgeo's Polygon::contains, PNPOLY on lon/lat).
     */
    public function contains(Coordinate $position): bool
    {
        $lng = $position->getLng();
        $lat = $position->getLat();

        foreach ($this->polygons as $polygon) {
            if ($lng < $polygon['minLng'] || $lng > $polygon['maxLng']
                || $lat < $polygon['minLat'] || $lat > $polygon['maxLat']
                || !$polygon['outer']->contains($position)) {
                continue;
            }

            foreach ($polygon['holes'] as $hole) {
                if ($hole->contains($position)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Minimum geodesic distance in metres to `$other`, or null if it exceeds `$limit`.
     *
     * The distance is 0 when segments cross or a vertex lies inside a polygon of the other
     * geometry. Otherwise it is the minimum over the vertices of each geometry against the
     * segments and points of the other one, so long segments without nearby vertices are
     * measured correctly.
     *
     * @param float $dLat latitude delta for `$limit`, from degreesAround()
     * @param float $dLng longitude delta for `$limit`, from degreesAround()
     */
    public function distanceTo(self $other, float $limit, float $dLat, float $dLng): ?float
    {
        if (!$this->near($this->minLng, $this->minLat, $this->maxLng, $this->maxLat, $other, $dLat, $dLng)) {
            return null;
        }

        if ($this->touches($other)) {
            return 0.0;
        }

        $distance = $this->vertexDistance($other, INF, $dLat, $dLng);
        $distance = $other->vertexDistance($this, $distance, $dLat, $dLng);

        return $distance <= $limit ? round($distance, 3) : null;
    }

    private function touches(self $other): bool
    {
        foreach ($this->segments as $segment) {
            if (!$this->near($segment->minLng, $segment->minLat, $segment->maxLng, $segment->maxLat, $other, 0.0, 0.0)) {
                continue;
            }

            foreach ($other->segments as $otherSegment) {
                if ($this->near($segment->minLng, $segment->minLat, $segment->maxLng, $segment->maxLat, $otherSegment, 0.0, 0.0)
                    && $segment->line->intersectsLine($otherSegment->line)) {
                    return true;
                }
            }
        }

        return ($other->polygons !== [] && $this->hasVertexIn($other))
            || ($this->polygons !== [] && $other->hasVertexIn($this));
    }

    private function hasVertexIn(self $other): bool
    {
        foreach ($this->vertices as $vertex) {
            if ($other->contains($vertex)) {
                return true;
            }
        }

        return false;
    }

    private function vertexDistance(self $other, float $distance, float $dLat, float $dLng): float
    {
        foreach ($this->vertices as $vertex) {
            $lng = $vertex->getLng();
            $lat = $vertex->getLat();
            if (!$this->near($lng, $lat, $lng, $lat, $other, $dLat, $dLng)) {
                continue;
            }

            foreach ($other->segments as $segment) {
                if ($this->near($lng, $lat, $lng, $lat, $segment, $dLat, $dLng)) {
                    $distance = min($distance, $segment->distanceFrom($vertex));
                }
            }

            foreach ($other->points as $point) {
                $distance = min($distance, $this->haversine()->getDistance($vertex, $point));
            }

            if ($distance === 0.0) {
                return 0.0;
            }
        }

        return $distance;
    }

    /**
     * Whether the box is within `$dLat`/`$dLng` degrees of the bounding box of `$other`.
     */
    private function near(
        float $minLng,
        float $minLat,
        float $maxLng,
        float $maxLat,
        self|SpatialSegment $other,
        float $dLat,
        float $dLng,
    ): bool {
        return $minLat - $dLat <= $other->maxLat
            && $maxLat + $dLat >= $other->minLat
            && self::lngGap($minLng, $maxLng, $other->minLng, $other->maxLng) <= $dLng;
    }

    /**
     * @param array{vertices: list<Coordinate>, segments: list<SpatialSegment>, points: list<Coordinate>, polygons: list<array>, pointMember: ?Coordinate} $parts
     */
    private static function collect(array $geometry, array &$parts): void
    {
        $type = $geometry['type'] ?? null;
        $coordinates = $geometry['coordinates'] ?? [];

        switch ($type) {
            case 'Point':
                if ($coordinates !== []) {
                    $point = self::coordinate($coordinates);
                    $parts['pointMember'] ??= $point;
                    $parts['vertices'][] = $point;
                    $parts['points'][] = $point;
                }
                break;

            case 'MultiPoint':
                foreach (self::positions($coordinates) as $point) {
                    $parts['vertices'][] = $point;
                    $parts['points'][] = $point;
                }
                break;

            case 'LineString':
                self::addLine(self::positions($coordinates), false, $parts);
                break;

            case 'MultiLineString':
                foreach (self::listOf($coordinates) as $line) {
                    self::addLine(self::positions($line), false, $parts);
                }
                break;

            case 'Polygon':
                self::addPolygon(self::listOf($coordinates), $parts);
                break;

            case 'MultiPolygon':
                foreach (self::listOf($coordinates) as $polygon) {
                    self::addPolygon(self::listOf($polygon), $parts);
                }
                break;

            case 'GeometryCollection':
                foreach (self::listOf($geometry['geometries'] ?? []) as $member) {
                    if ($member !== null) {
                        self::collect(self::listOf($member), $parts);
                    }
                }
                break;

            default:
                throw new InvalidArgumentException('Unsupported GeoJSON geometry type: ' . json_encode($type));
        }
    }

    /**
     * @param list<Coordinate> $positions
     */
    private static function addLine(array $positions, bool $ring, array &$parts): void
    {
        $count = count($positions);
        if ($ring && $count > 1 && self::samePosition($positions[0], $positions[$count - 1])) {
            array_pop($positions);
            $count--;
        }

        if ($count === 0) {
            return;
        }

        array_push($parts['vertices'], ...$positions);

        if ($count === 1) {
            $parts['points'][] = $positions[0];

            return;
        }

        $last = $ring ? $count : $count - 1;
        for ($i = 0; $i < $last; $i++) {
            $a = $positions[$i];
            $b = $positions[($i + 1) % $count];
            if (!self::samePosition($a, $b)) {
                $parts['segments'][] = new SpatialSegment($a, $b);
            }
        }
    }

    /**
     * @param list<mixed> $rings
     */
    private static function addPolygon(array $rings, array &$parts): void
    {
        $outer = null;
        $holes = [];

        foreach ($rings as $i => $ring) {
            $positions = self::positions($ring);
            self::addLine($positions, true, $parts);

            $count = count($positions);
            if ($count > 1 && self::samePosition($positions[0], $positions[$count - 1])) {
                array_pop($positions);
            }

            if (count($positions) < 3) {
                continue;
            }

            $polygon = new Polygon();
            $polygon->addPoints($positions);
            if ($i === 0) {
                $outer = $polygon;
            } else {
                $holes[] = $polygon;
            }
        }

        if (!$outer instanceof Polygon) {
            return;
        }

        $lngs = $outer->getLngs();
        $lats = $outer->getLats();
        $parts['polygons'][] = [
            'outer' => $outer,
            'holes' => $holes,
            'minLng' => min($lngs),
            'minLat' => min($lats),
            'maxLng' => max($lngs),
            'maxLat' => max($lats),
        ];
    }

    /**
     * @return list<Coordinate>
     */
    private static function positions(mixed $positions): array
    {
        return array_map(self::coordinate(...), self::listOf($positions));
    }

    private static function listOf(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('Invalid GeoJSON geometry: expected an array, got ' . get_debug_type($value));
        }

        return $value;
    }

    private static function samePosition(Coordinate $a, Coordinate $b): bool
    {
        return $a->getLng() === $b->getLng() && $a->getLat() === $b->getLat();
    }

    private function haversine(): Haversine
    {
        return self::$haversine ??= new Haversine();
    }
}
