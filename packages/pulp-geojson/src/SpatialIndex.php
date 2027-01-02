<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use Countable;
use InvalidArgumentException;
use OpenMapsight\Pulp;
use UnexpectedValueException;

/**
 * GeoJSON features (WGS84 lon/lat) prepared for spatial joins: which polygons contain a
 * geometry, which features lie within a distance of it, and how far the nearest one is.
 *
 * Geometries are converted once into phpgeo objects with bounding boxes, and a grid over
 * those boxes keeps queries local. Distances are geodesic metres on phpgeo's sphere
 * (Haversine, mean Earth radius); segments are great-circle arcs.
 */
final class SpatialIndex implements Countable
{
    /** Indexes with at most this many features are scanned without a grid. */
    private const LINEAR_SCAN_MAX = 16;

    /** Features covering more grid cells are checked on every query instead. */
    private const MAX_CELLS_PER_FEATURE = 64;

    /** Initial search radius of distanceTo(), in metres. */
    private const NEAREST_START_RADIUS = 50.0;

    /** @var list<int>|null features with a geometry, set with the grid */
    private ?array $located = null;
    /** @var array<int, array<int, list<int>>> cells by column and row, empty for a linear scan */
    private array $cells = [];
    /** @var list<int> features that are checked on every query */
    private array $uncelled = [];
    private float $cellSize = 1.0;
    private int $minColumn = 0;
    private int $maxColumn = 0;
    private int $minRow = 0;
    private int $maxRow = 0;

    /**
     * @param list<array> $features
     * @param list<?SpatialGeometry> $geometries one per feature, null without positions
     */
    private function __construct(
        private readonly array $features,
        private readonly array $geometries,
    ) {}

    /**
     * Indexes the features of a FeatureCollection (or a single Feature).
     *
     * @throws InvalidArgumentException if the data declares a `crs` other than WGS84
     *   lon/lat or contains positions outside the lon/lat range
     */
    public static function fromFeatureCollection(array $featureCollection): self
    {
        $type = $featureCollection['type'] ?? null;
        if ($type !== 'FeatureCollection' && $type !== 'Feature') {
            throw new InvalidArgumentException('Expected a GeoJSON FeatureCollection, got type ' . json_encode($type));
        }

        SpatialGeometry::assertWgs84($featureCollection, 'The GeoJSON ' . $type);

        return self::fromFeatures(Utils::extractFeatures($featureCollection));
    }

    /**
     * Indexes a list of GeoJSON features. Features without geometry are kept (for example
     * for groupBy()) but never match a query.
     *
     * @param list<array> $features
     *
     * @throws InvalidArgumentException
     */
    public static function fromFeatures(array $features): self
    {
        $features = array_values($features);
        $geometries = [];

        foreach ($features as $i => $feature) {
            if (!is_array($feature) || ($feature['type'] ?? 'Feature') !== 'Feature') {
                throw new InvalidArgumentException('Feature ' . $i . ' is not a GeoJSON Feature');
            }

            $geometry = $feature['geometry'] ?? null;
            if ($geometry !== null && !is_array($geometry)) {
                throw new InvalidArgumentException('Feature ' . $i . ' has an invalid geometry');
            }

            $geometries[] = SpatialGeometry::fromGeoJson($geometry);
        }

        return new self($features, $geometries);
    }

    /**
     * Runs the pipeline and indexes the features of all its result files.
     *
     * The result files must hold decoded GeoJSON in WGS84 lon/lat: end the pipeline with
     * `PulpJSON::decodeJSON()` and, for other coordinate reference systems,
     * `PulpGeoJSON::reproject('EPSG:4326')`.
     *
     * @throws InvalidArgumentException
     */
    public static function fromPulp(Pulp $pipeline): self
    {
        $features = [];

        foreach ($pipeline->run() as $file) {
            $content = $file->content;
            if (!is_array($content) || !in_array($content['type'] ?? null, ['FeatureCollection', 'Feature'], true)) {
                throw new InvalidArgumentException(
                    'File "' . $file->fileName . '" does not hold decoded GeoJSON. End the pipeline'
                    . ' with PulpJSON::decodeJSON().'
                );
            }

            SpatialGeometry::assertWgs84($content, 'File "' . $file->fileName . '"');
            array_push($features, ...Utils::extractFeatures($content));
        }

        return self::fromFeatures($features);
    }

    public function count(): int
    {
        return count($this->features);
    }

    /**
     * @return list<array> the indexed features in index order
     */
    public function features(): array
    {
        return $this->features;
    }

    /**
     * Indexed polygon features (Polygon, MultiPolygon or polygons in a GeometryCollection)
     * that contain at least one position of the geometry.
     *
     * Order: polygons containing the representative point first, then polygons containing
     * any other vertex, in vertex order; each polygon once, ties in index order. The
     * representative point is the Point itself, the first Point member of a
     * GeometryCollection, else the first vertex. `$anchor` overrides it: it receives the
     * geometry and returns a `[lon, lat]` position, a Point geometry or null for none.
     *
     * Containment uses phpgeo's PNPOLY test on lon/lat: a position must lie inside the
     * outer ring and outside every hole; a MultiPolygon contains it if any part does.
     * Positions exactly on a boundary are inside for some edges and outside for others
     * (for an axis-aligned rectangle: inside on its south and west edges), so a position on
     * an edge shared by two polygons normally belongs to one of them. A polygon that a
     * segment only passes through, without a vertex inside, is not included.
     *
     * @param (callable(array $geometry): ?array)|null $anchor
     *
     * @return list<array>
     *
     * @throws InvalidArgumentException
     */
    public function containing(?array $geometry, ?callable $anchor = null): array
    {
        $query = SpatialGeometry::fromGeoJson($geometry);
        if (!$query instanceof SpatialGeometry) {
            return [];
        }

        $positions = $query->vertices;
        if ($anchor === null) {
            array_unshift($positions, $query->anchor);
        } else {
            $position = $anchor($geometry);
            if ($position !== null) {
                array_unshift($positions, SpatialGeometry::coordinate($position));
            }
        }

        $found = [];
        $previous = null;
        foreach ($positions as $position) {
            $lng = $position->getLng();
            $lat = $position->getLat();
            if ($previous === [$lng, $lat]) {
                continue;
            }
            $previous = [$lng, $lat];

            foreach ($this->candidates([[$lng, $lat, $lng, $lat]], 0.0, 0.0) as $i) {
                if (!isset($found[$i]) && $this->geometries[$i]->hasPolygons() && $this->geometries[$i]->contains($position)) {
                    $found[$i] = $this->features[$i];
                }
            }
        }

        return array_values($found);
    }

    /**
     * Indexed features of any geometry type within `$meters` (geodesic) of the geometry,
     * nearest first, ties in index order.
     *
     * The distance is the shortest one between any vertex or segment of the geometry and
     * any vertex or segment of the feature, measured both ways, and 0 where they cross or
     * one lies inside a polygon of the other.
     *
     * @return list<array{feature: array, distance: float}> distances in metres
     *
     * @throws InvalidArgumentException
     */
    public function within(?array $geometry, float $meters, ?int $limit = null): array
    {
        if (is_nan($meters) || $meters < 0.0) {
            throw new InvalidArgumentException('Distance must be a number of metres >= 0, got ' . $meters);
        }

        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1, got ' . $limit);
        }

        $query = SpatialGeometry::fromGeoJson($geometry);
        if (!$query instanceof SpatialGeometry) {
            return [];
        }

        return array_map(
            fn(array $hit): array => ['feature' => $this->features[$hit[0]], 'distance' => $hit[1]],
            $this->nearby($query, $meters, $limit),
        );
    }

    /**
     * Minimum geodesic distance in metres between the geometry and any indexed feature, as
     * measured by within(). Null if the geometry or the index has no positions.
     *
     * The search starts at 50 m around the geometry and widens until a feature is found.
     *
     * @throws InvalidArgumentException
     */
    public function distanceTo(?array $geometry): ?float
    {
        $query = SpatialGeometry::fromGeoJson($geometry);
        if (!$query instanceof SpatialGeometry || $this->located() === []) {
            return null;
        }

        // Half a great circle: every position lies within it.
        $maxRadius = M_PI * SpatialGeometry::earthRadius();
        $radius = self::NEAREST_START_RADIUS;

        while (true) {
            $hits = $this->nearby($query, $radius, 1);
            if ($hits !== []) {
                return $hits[0][1];
            }

            if ($radius >= $maxRadius) {
                return null;
            }

            $radius = min($radius * 4, $maxRadius);
        }
    }

    /**
     * Partitions the index by a property value or `callable(array $feature): ?string`.
     * Features whose key is null are left out. Groups keep the index order and share the
     * converted geometries, so look-ups such as
     * `($byName['Some Road'] ?? null)?->distanceTo($geometry)` only measure that group.
     *
     * Keys are strings, but PHP turns numeric strings into integer array keys.
     *
     * @param string|callable(array $feature): (string|int|null) $key
     *
     * @return array<string, self>
     *
     * @throws UnexpectedValueException for a non-scalar property value or key
     */
    public function groupBy(string|callable $key): array
    {
        $groups = [];

        foreach ($this->features as $i => $feature) {
            if (is_string($key)) {
                $value = $feature['properties'][$key] ?? null;
            } else {
                $value = $key($feature);
            }

            if ($value === null) {
                continue;
            }

            if (!is_scalar($value)) {
                throw new UnexpectedValueException(
                    'Group key of feature ' . $i . ' is a ' . get_debug_type($value) . ', expected a string'
                );
            }

            $groups[(string) $value][] = $i;
        }

        return array_map(
            fn(array $indices): self => new self(
                array_map(fn(int $i): array => $this->features[$i], $indices),
                array_map(fn(int $i): ?SpatialGeometry => $this->geometries[$i], $indices),
            ),
            $groups,
        );
    }

    /**
     * @return list<array{0: int, 1: float}> feature index and distance, nearest first
     */
    private function nearby(SpatialGeometry $query, float $meters, ?int $limit): array
    {
        [$dLat, $dLng] = SpatialGeometry::degreesAround($meters, $query->maxAbsLat());

        $hits = [];
        foreach ($this->candidates($query->boxes(), $dLat, $dLng) as $i) {
            $distance = $query->distanceTo($this->geometries[$i], $meters, $dLat, $dLng);
            if ($distance !== null) {
                $hits[] = [$i, $distance];
            }
        }

        usort($hits, static fn(array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        return $limit === null ? $hits : array_slice($hits, 0, $limit);
    }

    /**
     * Indices of features with a geometry whose grid cells meet one of the boxes expanded
     * by `$dLat`/`$dLng` degrees, in index order. A superset: callers check the geometries.
     *
     * @param list<array{0: float, 1: float, 2: float, 3: float}> $boxes
     *
     * @return list<int>
     */
    private function candidates(array $boxes, float $dLat, float $dLng): array
    {
        $located = $this->located();
        if ($this->cells === []) {
            return $located;
        }

        $found = [];
        foreach ($this->uncelled as $i) {
            $found[$i] = true;
        }

        $cellsPerQuery = 0;
        $ranges = [];
        foreach ($boxes as [$minLng, $minLat, $maxLng, $maxLat]) {
            $rows = $this->span($minLat - $dLat, $maxLat + $dLat, $this->minRow, $this->maxRow);
            if ($rows === null) {
                continue;
            }

            foreach ($this->lngRanges($minLng - $dLng, $maxLng + $dLng) as [$west, $east]) {
                $columns = $this->span($west, $east, $this->minColumn, $this->maxColumn);
                if ($columns !== null) {
                    $ranges[] = [$columns, $rows];
                    $cellsPerQuery += ($columns[1] - $columns[0] + 1) * ($rows[1] - $rows[0] + 1);
                }
            }
        }

        // Visiting more cells than there are features is slower than checking them all.
        if ($cellsPerQuery > count($located)) {
            return $located;
        }

        foreach ($ranges as [[$firstColumn, $lastColumn], [$firstRow, $lastRow]]) {
            for ($column = $firstColumn; $column <= $lastColumn; $column++) {
                if (!isset($this->cells[$column])) {
                    continue;
                }

                for ($row = $firstRow; $row <= $lastRow; $row++) {
                    foreach ($this->cells[$column][$row] ?? [] as $i) {
                        $found[$i] = true;
                    }
                }
            }
        }

        ksort($found);

        return array_keys($found);
    }

    /**
     * Longitude ranges within -180..180 covering `$west..$east`, split at the antimeridian.
     *
     * @return list<array{0: float, 1: float}>
     */
    private function lngRanges(float $west, float $east): array
    {
        if ($east - $west >= 360.0 || is_nan($east - $west)) {
            return [[-180.0, 180.0]];
        }

        $ranges = [[max($west, -180.0), min($east, 180.0)]];
        if ($west < -180.0) {
            $ranges[] = [$west + 360.0, 180.0];
        }
        if ($east > 180.0) {
            $ranges[] = [-180.0, $east - 360.0];
        }

        return $ranges;
    }

    /**
     * Grid rows or columns covering `$from..$to` degrees, clamped to the occupied ones.
     *
     * @return array{0: int, 1: int}|null
     */
    private function span(float $from, float $to, int $min, int $max): ?array
    {
        $first = is_finite($from) ? max($min, (int) floor(max($from, -360.0) / $this->cellSize)) : $min;
        $last = is_finite($to) ? min($max, (int) floor(min($to, 360.0) / $this->cellSize)) : $max;

        return $first <= $last ? [$first, $last] : null;
    }

    /**
     * Indices of the features with a geometry. Builds the grid on first use; small indexes
     * get none and are scanned.
     *
     * @return list<int>
     */
    private function located(): array
    {
        if ($this->located !== null) {
            return $this->located;
        }

        $geometries = array_filter($this->geometries, static fn(?SpatialGeometry $g): bool => $g instanceof SpatialGeometry);
        $this->located = array_keys($geometries);
        if (count($geometries) > self::LINEAR_SCAN_MAX) {
            $this->buildGrid($geometries);
        }

        return $this->located;
    }

    /**
     * @param array<int, SpatialGeometry> $geometries
     */
    private function buildGrid(array $geometries): void
    {
        $minLng = min(array_map(static fn(SpatialGeometry $g): float => $g->minLng, $geometries));
        $maxLng = max(array_map(static fn(SpatialGeometry $g): float => $g->maxLng, $geometries));
        $minLat = min(array_map(static fn(SpatialGeometry $g): float => $g->minLat, $geometries));
        $maxLat = max(array_map(static fn(SpatialGeometry $g): float => $g->maxLat, $geometries));

        // About sqrt(n) cells per side, so a cell holds a few features of evenly spread data.
        $this->cellSize = max(($maxLng - $minLng), ($maxLat - $minLat), 1e-6) / ceil(sqrt(count($geometries)));
        $this->minColumn = (int) floor($minLng / $this->cellSize);
        $this->maxColumn = (int) floor($maxLng / $this->cellSize);
        $this->minRow = (int) floor($minLat / $this->cellSize);
        $this->maxRow = (int) floor($maxLat / $this->cellSize);

        foreach ($geometries as $i => $geometry) {
            $firstColumn = (int) floor($geometry->minLng / $this->cellSize);
            $lastColumn = (int) floor($geometry->maxLng / $this->cellSize);
            $firstRow = (int) floor($geometry->minLat / $this->cellSize);
            $lastRow = (int) floor($geometry->maxLat / $this->cellSize);

            if (($lastColumn - $firstColumn + 1) * ($lastRow - $firstRow + 1) > self::MAX_CELLS_PER_FEATURE) {
                $this->uncelled[] = $i;
                continue;
            }

            for ($column = $firstColumn; $column <= $lastColumn; $column++) {
                for ($row = $firstRow; $row <= $lastRow; $row++) {
                    $this->cells[$column][$row][] = $i;
                }
            }
        }
    }
}
