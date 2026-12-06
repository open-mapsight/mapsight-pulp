<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgtfs;

use RuntimeException;

/**
 * Explicit enrichment pass: per platform direction of travel from trips, stop times and shapes.
 *
 * For every platform (stops.txt location_type 0 inside the bbox) it keeps headsigns and
 * direction_id of the trips that depart there, and the departure bearing of each trip:
 *
 * - departing trips: initial bearing to the next stop at a different position ("next-stop"),
 *   or, with bearingMethod "shape", the shape tangent at the platform ("shape");
 * - platforms where trips only end: the shape tangent when the shape runs on past the platform,
 *   e.g. a turning loop ("terminus-shape"), else the incoming bearing + 180° ("terminus-reverse").
 *
 * Bearings are combined with a trip-weighted circular mean, atan2(sum sin, sum cos), so 350° and
 * 10° average to 0°, not 180°. Results stay null where the data cannot support a direction.
 */
final class StopDirectionEnricher
{
    /** @var array<string, mixed> */
    private array $options;

    /** @param array<string, mixed> $options */
    public function __construct(array $options = [])
    {
        $this->options = StopDirections::normalizeOptions($options);
    }

    /**
     * true / array enables the pass, false / null disables it.
     */
    public static function fromOption(mixed $option): ?self
    {
        if ($option === null || $option === false) {
            return null;
        }
        if ($option === true) {
            return new self();
        }
        if (is_array($option)) {
            return new self($option);
        }

        throw new \InvalidArgumentException('stopDirections must be a boolean or an options array');
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * @param array<string, array<string, mixed>> $stops target platforms keyed by stop_id
     * @param array<string, bool> $targetTripIds trips serving at least one target platform
     * @param array<string, array<string, mixed>> $routes routes keyed by route_id (with lineLabel)
     * @return array<string, array<string, mixed>> finalized summaries keyed by platform stop_id
     */
    public function collect(GtfsReader $gtfs, array $stops, array $targetTripIds, array $routes): array
    {
        if ($stops === [] || $targetTripIds === []) {
            return [];
        }

        $tripMeta = $this->loadTripMeta($gtfs, $targetTripIds);
        [$stopIdsByIndex, $indexByStopId, $tripStops, $stopHeadsigns] = $this->loadTripStops($gtfs, $tripMeta, $stops);
        $stopInfo = $this->loadStopInfo($gtfs, $stops, $indexByStopId);

        $departures = [];
        $terminating = [];
        $counts = [];

        foreach ($tripStops as $tripId => $sequence) {
            $tripId = (string) $tripId;
            ksort($sequence, SORT_NUMERIC);
            $sequenceKeys = array_keys($sequence);
            $indices = array_values($sequence);
            $count = count($indices);
            $meta = $tripMeta[$tripId];
            $lastStopIndex = $indices[$count - 1];

            for ($position = 0; $position < $count; $position++) {
                $stopId = $stopIdsByIndex[$indices[$position]];
                if (!isset($stops[$stopId])) {
                    continue;
                }

                $coordinate = $stopInfo[$stopId]['coordinate'];
                $next = $this->neighbor($indices, $position, 1, $coordinate, $stopIdsByIndex, $stopInfo);

                if ($next['exists']) {
                    $counts[$stopId]['departures'] = ($counts[$stopId]['departures'] ?? 0) + 1;
                    $usesShape = $this->options['bearingMethod'] === StopDirections::SOURCE_SHAPE && $meta['shapeId'] !== '';
                    $previous = $usesShape
                        ? $this->neighbor($indices, $position, -1, $coordinate, $stopIdsByIndex, $stopInfo)
                        : ['stopId' => null];
                    [$headsign, $headsignSource] = $this->resolveHeadsign(
                        $stopHeadsigns[$tripId][$sequenceKeys[$position]] ?? '',
                        $meta['headsign'],
                        $stopInfo[$stopIdsByIndex[$lastStopIndex]]['name'] ?? '',
                        $stopInfo[$stopId]['name'] ?? '',
                    );
                    $key = implode("\x1F", [
                        $meta['routeId'],
                        $meta['directionId'],
                        $headsign ?? '',
                        $headsignSource ?? '',
                        $next['stopId'] ?? '',
                        $usesShape ? $meta['shapeId'] : '',
                        $previous['stopId'] ?? '',
                    ]);
                    $departures[$stopId][$key] ??= [
                        'routeId' => $meta['routeId'],
                        'directionId' => $meta['directionId'],
                        'headsign' => $headsign,
                        'headsignSource' => $headsignSource,
                        'nextStopId' => $next['stopId'],
                        'previousStopId' => $previous['stopId'],
                        'shapeId' => $meta['shapeId'],
                        'trips' => 0,
                    ];
                    $departures[$stopId][$key]['trips']++;
                    continue;
                }

                $previous = $this->neighbor($indices, $position, -1, $coordinate, $stopIdsByIndex, $stopInfo);
                if (!$previous['exists']) {
                    // Single-stop (or single-position) trip: it neither departs nor ends a journey here.
                    $counts[$stopId]['isolated'] = ($counts[$stopId]['isolated'] ?? 0) + 1;
                    continue;
                }

                $counts[$stopId]['terminating'] = ($counts[$stopId]['terminating'] ?? 0) + 1;
                $key = implode("\x1F", [
                    $meta['routeId'],
                    $meta['directionId'],
                    $previous['stopId'] ?? '',
                    $meta['shapeId'],
                ]);
                $terminating[$stopId][$key] ??= [
                    'routeId' => $meta['routeId'],
                    'directionId' => $meta['directionId'],
                    'previousStopId' => $previous['stopId'],
                    'shapeId' => $meta['shapeId'],
                    'trips' => 0,
                ];
                $terminating[$stopId][$key]['trips']++;
            }
        }

        $shapes = $this->loadNeededShapes($gtfs, $departures, $terminating);

        $summaries = [];
        foreach (array_keys($counts) as $stopId) {
            $stopId = (string) $stopId;
            $summaries[$stopId] = $this->summarize(
                $stopId,
                $counts[$stopId]['departures'] ?? 0,
                $counts[$stopId]['terminating'] ?? 0,
                $counts[$stopId]['isolated'] ?? 0,
                $departures[$stopId] ?? [],
                $terminating[$stopId] ?? [],
                $stopInfo,
                $shapes,
                $routes
            );
        }

        return $summaries;
    }

    /**
     * Point-aligned properties for a single platform Point feature.
     *
     * @return array<string, mixed>
     */
    public function featureProperties(string $stopId, ?array $summary): array
    {
        return StopDirections::pointAlignedProperties(
            [$summary ?? StopDirections::finalize(StopDirections::emptySummary([$stopId]), $this->options)],
            $this->options
        );
    }

    /**
     * @param array<string, bool> $targetTripIds
     * @return array<string, array{routeId: string, directionId: string, headsign: string, shapeId: string}>
     */
    private function loadTripMeta(GtfsReader $gtfs, array $targetTripIds): array
    {
        $meta = [];
        foreach ($gtfs->csvRows('trips.txt') as $trip) {
            $tripId = (string) ($trip['trip_id'] ?? '');
            if (!isset($targetTripIds[$tripId])) {
                continue;
            }

            $meta[$tripId] = [
                'routeId' => (string) ($trip['route_id'] ?? ''),
                'directionId' => trim((string) ($trip['direction_id'] ?? '')),
                'headsign' => (string) ($trip['trip_headsign'] ?? ''),
                'shapeId' => (string) ($trip['shape_id'] ?? ''),
            ];
        }

        return $meta;
    }

    /**
     * Full stop sequence of every target trip, with stop ids interned as integers.
     *
     * @param array<string, array<string, string>> $tripMeta
     * @param array<string, array<string, mixed>> $stops
     * @return array{0: list<string>, 1: array<string, int>, 2: array<string, array<int, int>>, 3: array<string, array<int, string>>}
     */
    private function loadTripStops(GtfsReader $gtfs, array $tripMeta, array $stops): array
    {
        $stopIdsByIndex = [];
        $indexByStopId = [];
        $tripStops = [];
        $stopHeadsigns = [];

        foreach ($gtfs->csvRows('stop_times.txt') as $stopTime) {
            $tripId = (string) ($stopTime['trip_id'] ?? '');
            if (!isset($tripMeta[$tripId])) {
                continue;
            }

            $stopId = (string) ($stopTime['stop_id'] ?? '');
            if ($stopId === '') {
                continue;
            }

            if (!isset($indexByStopId[$stopId])) {
                $indexByStopId[$stopId] = count($stopIdsByIndex);
                $stopIdsByIndex[] = $stopId;
            }

            $sequence = (string) ($stopTime['stop_sequence'] ?? '');
            $sequenceKey = $sequence !== '' ? (int) $sequence : count($tripStops[$tripId] ?? []);
            $tripStops[$tripId][$sequenceKey] = $indexByStopId[$stopId];

            $stopHeadsign = (string) ($stopTime['stop_headsign'] ?? '');
            if ($stopHeadsign !== '' && isset($stops[$stopId])) {
                $stopHeadsigns[$tripId][$sequenceKey] = $stopHeadsign;
            }
        }

        return [$stopIdsByIndex, $indexByStopId, $tripStops, $stopHeadsigns];
    }

    /**
     * Coordinates and names for target platforms and every stop their trips visit.
     *
     * @param array<string, array<string, mixed>> $stops
     * @param array<string, int> $indexByStopId
     * @return array<string, array{coordinate: ?array{0: float, 1: float}, name: string}>
     */
    private function loadStopInfo(GtfsReader $gtfs, array $stops, array $indexByStopId): array
    {
        $info = [];
        foreach ($stops as $stopId => $stop) {
            $info[(string) $stopId] = [
                'coordinate' => [(float) $stop['stop_lon_float'], (float) $stop['stop_lat_float']],
                'name' => (string) ($stop['stop_name'] ?? ''),
            ];
        }

        $missing = array_diff_key($indexByStopId, $info);
        if ($missing === []) {
            return $info;
        }

        foreach ($gtfs->csvRows('stops.txt') as $stop) {
            $stopId = (string) ($stop['stop_id'] ?? '');
            if (!isset($missing[$stopId])) {
                continue;
            }

            $lat = $stop['stop_lat'] ?? '';
            $lon = $stop['stop_lon'] ?? '';
            $info[$stopId] = [
                'coordinate' => is_numeric($lat) && is_numeric($lon) ? [(float) $lon, (float) $lat] : null,
                'name' => (string) ($stop['stop_name'] ?? ''),
            ];
        }

        return $info;
    }

    /**
     * Nearest stop before/after $position at a different position.
     *
     * "exists" is true when any stop follows/precedes in that direction at a different place
     * or with unknown coordinates, so a trip that continues to an unknown stop still departs.
     *
     * @param list<int> $indices
     * @param list<string> $stopIdsByIndex
     * @param array{0: float, 1: float} $coordinate
     * @return array{exists: bool, stopId: ?string, coordinate: ?array{0: float, 1: float}}
     */
    private function neighbor(array $indices, int $position, int $step, array $coordinate, array $stopIdsByIndex, array $stopInfo): array
    {
        $count = count($indices);
        $unknownStopId = null;
        for ($cursor = $position + $step; $cursor >= 0 && $cursor < $count; $cursor += $step) {
            $stopId = $stopIdsByIndex[$indices[$cursor]];
            $neighborCoordinate = $stopInfo[$stopId]['coordinate'] ?? null;
            if ($neighborCoordinate === null) {
                $unknownStopId ??= $stopId;
                continue;
            }

            if (GeoBearing::distanceMeters($coordinate, $neighborCoordinate) > $this->options['coincidentStopMeters']) {
                return ['exists' => true, 'stopId' => $stopId, 'coordinate' => $neighborCoordinate];
            }
        }

        return ['exists' => $unknownStopId !== null, 'stopId' => $unknownStopId, 'coordinate' => null];
    }

    /**
     * stop_headsign first, then trip_headsign, then the name of the trip's last stop.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveHeadsign(string $stopHeadsign, string $tripHeadsign, string $lastStopName, string $platformName): array
    {
        foreach ([
            'stop_headsign' => $stopHeadsign,
            'trip_headsign' => $tripHeadsign,
            'last-stop' => $lastStopName !== $platformName ? $lastStopName : '',
        ] as $source => $candidate) {
            $candidate = $this->normalizeHeadsign($candidate);
            if ($candidate !== '') {
                return [$candidate, $source];
            }
        }

        return [null, null];
    }

    private function normalizeHeadsign(string $headsign): string
    {
        $headsign = trim((string) preg_replace('/\s+/u', ' ', $headsign));
        if ($headsign !== '' && $this->options['headsignNormalizer'] !== null) {
            $headsign = trim((string) ($this->options['headsignNormalizer'])($headsign));
        }

        return $headsign;
    }

    /**
     * Load only the shapes a bearing needs: all departing trips for bearingMethod "shape",
     * otherwise just trips ending at platforms without any departure.
     *
     * @return array<string, ShapeGeometry>
     */
    private function loadNeededShapes(GtfsReader $gtfs, array $departures, array $terminating): array
    {
        $wanted = [];
        if ($this->options['bearingMethod'] === StopDirections::SOURCE_SHAPE) {
            foreach ($departures as $groups) {
                foreach ($groups as $group) {
                    if ($group['shapeId'] !== '') {
                        $wanted[$group['shapeId']] = true;
                    }
                }
            }
        }
        foreach ($terminating as $stopId => $groups) {
            if (isset($departures[$stopId])) {
                continue;
            }
            foreach ($groups as $group) {
                if ($group['shapeId'] !== '') {
                    $wanted[$group['shapeId']] = true;
                }
            }
        }

        if ($wanted === []) {
            return [];
        }

        $points = [];
        try {
            foreach ($gtfs->csvRows('shapes.txt') as $shape) {
                $shapeId = (string) ($shape['shape_id'] ?? '');
                if (!isset($wanted[$shapeId])) {
                    continue;
                }

                $points[$shapeId][(int) ($shape['shape_pt_sequence'] ?? 0)] = [
                    (float) ($shape['shape_pt_lon'] ?? 0),
                    (float) ($shape['shape_pt_lat'] ?? 0),
                ];
            }
        } catch (RuntimeException) {
            // shapes.txt is optional for direction bearings; next-stop and reverse fallbacks remain.
            return [];
        }

        $shapes = [];
        foreach ($points as $shapeId => $shapePoints) {
            ksort($shapePoints, SORT_NUMERIC);
            $geometry = new ShapeGeometry(array_values($shapePoints));
            if ($geometry->isUsable()) {
                $shapes[(string) $shapeId] = $geometry;
            }
        }

        return $shapes;
    }

    /**
     * @param array<string, array<string, mixed>> $departures
     * @param array<string, array<string, mixed>> $terminating
     * @param array<string, ShapeGeometry> $shapes
     * @param array<string, array<string, mixed>> $routes
     */
    private function summarize(
        string $stopId,
        int $departureCount,
        int $terminatingCount,
        int $isolatedCount,
        array $departures,
        array $terminating,
        array $stopInfo,
        array $shapes,
        array $routes,
    ): array {
        $summary = StopDirections::emptySummary([$stopId]);
        $summary['departures'] = $departureCount;
        $summary['terminating'] = $terminatingCount;
        $summary['isolated'] = $isolatedCount;
        $coordinate = $stopInfo[$stopId]['coordinate'];
        $headsigns = [];
        $branches = [];

        foreach ($departures as $group) {
            $line = $this->lineLabel($routes, $group['routeId']);
            $nextCoordinate = $group['nextStopId'] !== null ? ($stopInfo[$group['nextStopId']]['coordinate'] ?? null) : null;
            $previousCoordinate = $group['previousStopId'] !== null ? ($stopInfo[$group['previousStopId']]['coordinate'] ?? null) : null;
            [$bearing, $source] = $this->departureBearing(
                $coordinate,
                $nextCoordinate,
                $shapes[$group['shapeId']] ?? null,
                $previousCoordinate
            );

            if ($bearing !== null) {
                $this->addVector($summary, 'departure', $bearing, $source, $group['trips']);
            }
            if ($group['headsign'] !== null) {
                StopDirections::addHeadsign(
                    $headsigns,
                    $group['headsign'],
                    $group['trips'],
                    [$line],
                    [$group['routeId']],
                    $group['directionId'] !== '' ? [$group['directionId']] : [],
                    [(string) $group['headsignSource']]
                );
            }
            StopDirections::addBranch($branches, [
                'kind' => 'departure',
                'routeId' => $group['routeId'],
                'line' => $line,
                'directionId' => $group['directionId'],
                'headsign' => $group['headsign'],
                'viaStopId' => $group['nextStopId'],
                'bearing' => $bearing,
                'source' => $bearing !== null ? $source : StopDirections::SOURCE_NONE,
                'used' => $bearing !== null,
                'trips' => $group['trips'],
            ]);
        }

        $terminusOnly = $departureCount === 0;
        foreach ($terminating as $group) {
            $bearing = null;
            $source = StopDirections::SOURCE_NONE;
            if ($terminusOnly) {
                $previousCoordinate = $group['previousStopId'] !== null
                    ? ($stopInfo[$group['previousStopId']]['coordinate'] ?? null)
                    : null;
                [$bearing, $source] = $this->terminusBearing($coordinate, $previousCoordinate, $shapes[$group['shapeId']] ?? null);
                if ($bearing !== null) {
                    $this->addVector($summary, 'terminus', $bearing, $source, $group['trips']);
                }
            }

            StopDirections::addBranch($branches, [
                'kind' => 'terminus',
                'routeId' => $group['routeId'],
                'line' => $this->lineLabel($routes, $group['routeId']),
                'directionId' => $group['directionId'],
                'headsign' => null,
                'viaStopId' => $group['previousStopId'],
                'bearing' => $bearing,
                'source' => $source,
                'used' => $bearing !== null,
                'trips' => $group['trips'],
            ]);
        }

        $summary['headsigns'] = $headsigns;
        $summary['branches'] = $branches;

        return StopDirections::finalize($summary, $this->options);
    }

    /**
     * @param array{0: float, 1: float} $coordinate
     * @param array{0: float, 1: float}|null $nextCoordinate
     * @return array{0: ?float, 1: string}
     */
    private function departureBearing(
        array $coordinate,
        ?array $nextCoordinate,
        ?ShapeGeometry $shape,
        ?array $previousCoordinate = null,
    ): array {
        if ($shape !== null && $this->options['bearingMethod'] === StopDirections::SOURCE_SHAPE) {
            $tangent = $this->shapeDepartureTangent($shape, $coordinate, $nextCoordinate, $previousCoordinate);
            if ($tangent !== null) {
                return [$tangent, StopDirections::SOURCE_SHAPE];
            }
        }

        if ($nextCoordinate !== null) {
            return [GeoBearing::initialBearing($coordinate, $nextCoordinate), StopDirections::SOURCE_NEXT_STOP];
        }

        return [null, StopDirections::SOURCE_NONE];
    }

    /**
     * @param array{0: float, 1: float} $coordinate
     * @param array{0: float, 1: float}|null $previousCoordinate
     * @return array{0: ?float, 1: string}
     */
    private function terminusBearing(array $coordinate, ?array $previousCoordinate, ?ShapeGeometry $shape): array
    {
        if ($shape !== null) {
            $tangent = $this->shapeTerminusTangent($shape, $coordinate, $previousCoordinate);
            if ($tangent !== null) {
                return [$tangent, StopDirections::SOURCE_TERMINUS_SHAPE];
            }
        }

        if ($previousCoordinate !== null) {
            $incoming = GeoBearing::finalBearing($previousCoordinate, $coordinate);

            return [GeoBearing::normalize($incoming + 180.0), StopDirections::SOURCE_TERMINUS_REVERSE];
        }

        return [null, StopDirections::SOURCE_NONE];
    }

    /**
     * Shape tangent at the platform. Where the shape passes the platform more than once
     * (loops, out-and-back streets, repeated sections) the pass is matched in stop order:
     * previous stop < platform < next stop along the shape, with the shortest total run.
     * A trip's first stop (no previous stop) prefers the earliest pass.
     *
     * @param array{0: float, 1: float} $coordinate
     * @param array{0: float, 1: float}|null $nextCoordinate
     * @param array{0: float, 1: float}|null $previousCoordinate
     */
    private function shapeDepartureTangent(
        ShapeGeometry $shape,
        array $coordinate,
        ?array $nextCoordinate,
        ?array $previousCoordinate,
    ): ?float {
        $maxDistance = (float) $this->options['shapeMaxDistanceMeters'];
        $passes = $shape->passes($coordinate, $maxDistance, 10.0);
        $nextPasses = $nextCoordinate !== null ? $shape->passes($nextCoordinate, $maxDistance, 10.0) : [];
        if ($passes === [] || $nextPasses === []) {
            return null;
        }

        $previousPasses = $previousCoordinate !== null ? $shape->passes($previousCoordinate, $maxDistance, 10.0) : [];

        $best = null;
        foreach ($passes as $pass) {
            $runToNext = null;
            foreach ($nextPasses as $nextPass) {
                $run = $nextPass['along'] - $pass['along'];
                if ($run > 0.5 && ($runToNext === null || $run < $runToNext)) {
                    $runToNext = $run;
                }
            }
            if ($runToNext === null) {
                continue;
            }

            if ($previousCoordinate === null) {
                // A trip's first stop: the earliest pass that still reaches the next stop.
                $runFromPrevious = $pass['along'] * 1e6;
            } elseif ($previousPasses === []) {
                // Previous stop off the shape: shortest run to the next stop.
                $runFromPrevious = 0.0;
            } else {
                $runFromPrevious = null;
                foreach ($previousPasses as $previousPass) {
                    $run = $pass['along'] - $previousPass['along'];
                    if ($run > 0.5 && ($runFromPrevious === null || $run < $runFromPrevious)) {
                        $runFromPrevious = $run;
                    }
                }
                if ($runFromPrevious === null) {
                    continue;
                }
            }

            $cost = $runFromPrevious + $runToNext;
            if ($best === null || $cost < $best['cost']) {
                $best = ['along' => $pass['along'], 'run' => $runToNext, 'cost' => $cost];
            }
        }

        if ($best === null) {
            return null;
        }

        return $shape->tangentBearing(
            $best['along'],
            min((float) $this->options['shapeLookaheadMeters'], $best['run'])
        );
    }

    /**
     * Tangent where the shape runs on past a terminating platform (turning loop, siding).
     *
     * @param array{0: float, 1: float} $coordinate
     * @param array{0: float, 1: float}|null $previousCoordinate
     */
    private function shapeTerminusTangent(ShapeGeometry $shape, array $coordinate, ?array $previousCoordinate): ?float
    {
        $passes = $shape->passes($coordinate, $this->options['shapeMaxDistanceMeters'], 10.0);
        if ($passes === []) {
            return null;
        }

        $along = null;
        if ($previousCoordinate !== null) {
            $bestRun = null;
            foreach ($shape->passes($previousCoordinate, $this->options['shapeMaxDistanceMeters'], 10.0) as $previousPass) {
                foreach ($passes as $pass) {
                    $run = $pass['along'] - $previousPass['along'];
                    if ($run > 0.5 && ($bestRun === null || $run < $bestRun)) {
                        $bestRun = $run;
                        $along = $pass['along'];
                    }
                }
            }
        }
        $along ??= $passes[array_key_last($passes)]['along'];

        if ($shape->length() - $along < (float) $this->options['terminusShapeMinMeters']) {
            return null;
        }

        return $shape->tangentBearing($along, (float) $this->options['shapeLookaheadMeters']);
    }

    private function addVector(array &$summary, string $kind, float $bearing, string $source, int $trips): void
    {
        [$sin, $cos] = GeoBearing::vector($bearing, (float) $trips);
        $summary['vectors'][$kind][0] += $sin;
        $summary['vectors'][$kind][1] += $cos;
        $summary['vectors'][$kind][2] += $trips;
        $summary['sources'][$kind][$source] = ($summary['sources'][$kind][$source] ?? 0) + $trips;
    }

    private function lineLabel(array $routes, string $routeId): string
    {
        return (string) ($routes[$routeId]['lineLabel'] ?? $routeId);
    }
}
