<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgtfs;

/**
 * Mergeable per-platform direction summaries and their point-aligned GeoJSON properties.
 *
 * A summary describes one platform point. It keeps raw weighted vector sums and headsign
 * counts, so consumers that merge nearby platform points (for example stop grouping) can
 * merge summaries without re-reading GTFS, and still get a correct circular mean.
 */
final class StopDirections
{
    public const SOURCE_NEXT_STOP = 'next-stop';
    public const SOURCE_SHAPE = 'shape';
    public const SOURCE_TERMINUS_SHAPE = 'terminus-shape';
    public const SOURCE_TERMINUS_REVERSE = 'terminus-reverse';
    public const SOURCE_AMBIGUOUS = 'ambiguous';
    public const SOURCE_NONE = 'none';

    public const DEFAULT_OPTIONS = [
        // Number of headsigns joined into a label.
        'topHeadsigns' => 2,
        // Prepended to non-empty labels, e.g. "Richtung ".
        'labelPrefix' => '',
        'labelSeparator' => ' / ',
        // Label for platforms where trips only end (no departures). Null keeps it empty.
        'terminusLabel' => null,
        // Mean resultant length below which the bearing is too noisy to emit.
        'minConcentration' => 0.5,
        // "next-stop": initial bearing to the next stop; "shape": shape tangent with next-stop fallback.
        'bearingMethod' => self::SOURCE_NEXT_STOP,
        'shapeLookaheadMeters' => 30.0,
        // A terminating shape must continue at least this far to count as a loop/run-on.
        'terminusShapeMinMeters' => 15.0,
        // Platforms farther than this from a shape do not use it.
        'shapeMaxDistanceMeters' => 50.0,
        // Stops closer than this are treated as the same position.
        'coincidentStopMeters' => 1.0,
        // Optional callable(string $headsign): string applied before ranking.
        'headsignNormalizer' => null,
        // Emit the detailed "stopDirections" summaries next to the label/bearing arrays.
        'details' => true,
    ];

    private const SOURCE_PRIORITY = [
        self::SOURCE_SHAPE => 0,
        self::SOURCE_NEXT_STOP => 1,
        self::SOURCE_TERMINUS_SHAPE => 2,
        self::SOURCE_TERMINUS_REVERSE => 3,
    ];

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function normalizeOptions(array $options): array
    {
        $options = array_merge(self::DEFAULT_OPTIONS, $options);
        $options['topHeadsigns'] = max(1, (int) $options['topHeadsigns']);
        $options['minConcentration'] = max(0.0, min(1.0, (float) $options['minConcentration']));
        if (!in_array($options['bearingMethod'], [self::SOURCE_NEXT_STOP, self::SOURCE_SHAPE], true)) {
            throw new \InvalidArgumentException('stopDirections.bearingMethod must be "next-stop" or "shape"');
        }
        if ($options['headsignNormalizer'] !== null && !is_callable($options['headsignNormalizer'])) {
            throw new \InvalidArgumentException('stopDirections.headsignNormalizer must be callable or null');
        }

        return $options;
    }

    /**
     * An empty summary for a platform without any serving trip.
     *
     * @param array<array-key, string> $stopIds
     */
    public static function emptySummary(array $stopIds = []): array
    {
        return [
            'stopIds' => array_values($stopIds),
            'label' => null,
            'bearing' => null,
            'bearingSource' => self::SOURCE_NONE,
            'concentration' => null,
            'departures' => 0,
            'terminating' => 0,
            'isolated' => 0,
            'vectors' => [
                'departure' => [0.0, 0.0, 0],
                'terminus' => [0.0, 0.0, 0],
            ],
            'sources' => [
                'departure' => [],
                'terminus' => [],
            ],
            'headsigns' => [],
            'branches' => [],
        ];
    }

    /**
     * Merge summaries of platform points that a consumer combines into one point.
     *
     * @param array<string, mixed> $options
     */
    public static function merge(array $summaries, array $options = []): array
    {
        $merged = self::emptySummary();
        $headsigns = [];
        $branches = [];

        foreach ($summaries as $summary) {
            if (!is_array($summary)) {
                continue;
            }

            $merged['stopIds'] = array_merge($merged['stopIds'], array_map('strval', $summary['stopIds'] ?? []));
            $merged['departures'] += (int) ($summary['departures'] ?? 0);
            $merged['terminating'] += (int) ($summary['terminating'] ?? 0);
            $merged['isolated'] += (int) ($summary['isolated'] ?? 0);

            foreach (['departure', 'terminus'] as $kind) {
                $vector = $summary['vectors'][$kind] ?? [0.0, 0.0, 0];
                $merged['vectors'][$kind][0] += (float) ($vector[0] ?? 0.0);
                $merged['vectors'][$kind][1] += (float) ($vector[1] ?? 0.0);
                $merged['vectors'][$kind][2] += (int) ($vector[2] ?? 0);

                foreach ($summary['sources'][$kind] ?? [] as $source => $weight) {
                    $merged['sources'][$kind][$source] = ($merged['sources'][$kind][$source] ?? 0) + (int) $weight;
                }
            }

            foreach ($summary['headsigns'] ?? [] as $entry) {
                self::addHeadsign(
                    $headsigns,
                    (string) $entry['headsign'],
                    (int) $entry['trips'],
                    $entry['lines'] ?? [],
                    $entry['routeIds'] ?? [],
                    $entry['directionIds'] ?? [],
                    $entry['sources'] ?? []
                );
            }

            foreach ($summary['branches'] ?? [] as $branch) {
                self::addBranch($branches, $branch);
            }
        }

        $merged['stopIds'] = array_values(array_unique($merged['stopIds']));
        $merged['headsigns'] = $headsigns;
        $merged['branches'] = $branches;

        return self::finalize($merged, $options);
    }

    /**
     * Recompute label, bearing, provenance and ordering from raw counts and vectors.
     *
     * Accepts summaries whose "headsigns"/"branches" are keyed or plain lists.
     *
     * @param array<string, mixed> $options
     */
    public static function finalize(array $summary, array $options = []): array
    {
        $options = self::normalizeOptions($options);
        $summary = array_replace(self::emptySummary(), $summary);

        $departureVector = $summary['vectors']['departure'];
        $terminusVector = $summary['vectors']['terminus'];
        $useDeparture = (int) $departureVector[2] > 0;
        $vector = $useDeparture ? $departureVector : $terminusVector;
        $sources = $useDeparture ? $summary['sources']['departure'] : $summary['sources']['terminus'];

        $mean = GeoBearing::circularMean([(float) $vector[0], (float) $vector[1]], (float) $vector[2]);
        $bearing = $mean['bearing'];
        $concentration = (int) $vector[2] > 0 ? round($mean['concentration'], 3) : null;
        $source = (int) $vector[2] > 0 ? self::dominantSource($sources) : self::SOURCE_NONE;
        if ($bearing !== null && $mean['concentration'] < $options['minConcentration']) {
            $bearing = null;
        }
        if ($bearing === null && (int) $vector[2] > 0) {
            $source = self::SOURCE_AMBIGUOUS;
        }

        $headsigns = array_values($summary['headsigns']);
        usort($headsigns, [self::class, 'compareHeadsigns']);
        foreach ($headsigns as &$entry) {
            $entry['lines'] = self::naturalUnique($entry['lines']);
            $entry['routeIds'] = self::naturalUnique($entry['routeIds']);
            $entry['directionIds'] = self::naturalUnique($entry['directionIds']);
            $entry['sources'] = self::naturalUnique($entry['sources']);
        }
        unset($entry);

        $branches = array_values($summary['branches']);
        usort($branches, [self::class, 'compareBranches']);

        $summary['headsigns'] = $headsigns;
        $summary['branches'] = $branches;
        $summary['bearing'] = $bearing !== null ? GeoBearing::roundBearing($bearing, 1) : null;
        $summary['bearingSource'] = $source;
        $summary['concentration'] = $concentration;
        $summary['vectors'] = [
            'departure' => [round((float) $departureVector[0], 6), round((float) $departureVector[1], 6), (int) $departureVector[2]],
            'terminus' => [round((float) $terminusVector[0], 6), round((float) $terminusVector[1], 6), (int) $terminusVector[2]],
        ];
        foreach (['departure', 'terminus'] as $kind) {
            ksort($summary['sources'][$kind]);
        }
        $summary['label'] = self::label($summary, $options);

        return $summary;
    }

    /**
     * "Towards Northgate / Harbour" style label from the top ranked headsigns.
     *
     * @param array<string, mixed> $options
     */
    public static function label(array $summary, array $options = []): ?string
    {
        $options = self::normalizeOptions($options);
        $headsigns = array_values($summary['headsigns'] ?? []);
        usort($headsigns, [self::class, 'compareHeadsigns']);
        $top = array_slice(array_column($headsigns, 'headsign'), 0, $options['topHeadsigns']);

        if ($top !== []) {
            return $options['labelPrefix'] . implode($options['labelSeparator'], $top);
        }

        if ((int) ($summary['departures'] ?? 0) === 0 && (int) ($summary['terminating'] ?? 0) > 0) {
            return $options['terminusLabel'] !== null ? (string) $options['terminusLabel'] : null;
        }

        return null;
    }

    /**
     * Point-aligned feature properties for summaries given in GeoJSON Point order.
     *
     * @param array<int, array<string, mixed>|null> $summaries one entry per Point, in geometry order
     * @param array<string, mixed> $options
     * @return array{stopDirectionLabels: list<?string>, stopDirectionBearings: list<?int>, stopDirectionBearingSources: list<string>, stopDirections?: list<array<string, mixed>>}
     */
    public static function pointAlignedProperties(array $summaries, array $options = []): array
    {
        $options = self::normalizeOptions($options);
        $labels = [];
        $bearings = [];
        $sources = [];
        $details = [];

        foreach (array_values($summaries) as $summary) {
            $summary = is_array($summary) ? $summary : self::emptySummary();
            $labels[] = $summary['label'] ?? null;
            $bearings[] = isset($summary['bearing']) ? GeoBearing::roundBearing((float) $summary['bearing']) : null;
            $sources[] = (string) ($summary['bearingSource'] ?? self::SOURCE_NONE);
            $details[] = $summary;
        }

        $properties = [
            'stopDirectionLabels' => $labels,
            'stopDirectionBearings' => $bearings,
            'stopDirectionBearingSources' => $sources,
        ];
        if ($options['details']) {
            $properties['stopDirections'] = $details;
        }

        return $properties;
    }

    /**
     * @param array<string, array<string, mixed>> $headsigns
     * @param list<string> $lines
     * @param list<string> $routeIds
     * @param list<string> $directionIds
     * @param list<string> $sources
     */
    public static function addHeadsign(
        array &$headsigns,
        string $headsign,
        int $trips,
        array $lines,
        array $routeIds,
        array $directionIds,
        array $sources,
    ): void {
        if (!isset($headsigns[$headsign])) {
            $headsigns[$headsign] = [
                'headsign' => $headsign,
                'trips' => 0,
                'lines' => [],
                'routeIds' => [],
                'directionIds' => [],
                'sources' => [],
            ];
        }

        $entry = &$headsigns[$headsign];
        $entry['trips'] += $trips;
        $entry['lines'] = self::naturalUnique(array_merge($entry['lines'], array_map('strval', $lines)));
        $entry['routeIds'] = self::naturalUnique(array_merge($entry['routeIds'], array_map('strval', $routeIds)));
        $entry['directionIds'] = self::naturalUnique(array_merge($entry['directionIds'], array_map('strval', $directionIds)));
        $entry['sources'] = self::naturalUnique(array_merge($entry['sources'], array_map('strval', $sources)));
        unset($entry);
    }

    /**
     * @param array<string, array<string, mixed>> $branches
     * @param array<string, mixed> $branch
     */
    public static function addBranch(array &$branches, array $branch): void
    {
        $bearing = isset($branch['bearing']) && is_numeric($branch['bearing']) ? (float) $branch['bearing'] : null;
        $key = implode("\x1F", [
            (string) ($branch['kind'] ?? ''),
            (string) ($branch['routeId'] ?? ''),
            (string) ($branch['directionId'] ?? ''),
            (string) ($branch['headsign'] ?? ''),
            (string) ($branch['viaStopId'] ?? ''),
            (string) ($branch['source'] ?? ''),
            $bearing === null ? 'null' : number_format($bearing, 1, '.', ''),
            !empty($branch['used']) ? '1' : '0',
        ]);

        if (isset($branches[$key])) {
            $branches[$key]['trips'] += (int) ($branch['trips'] ?? 0);

            return;
        }

        $branches[$key] = [
            'kind' => (string) ($branch['kind'] ?? ''),
            'routeId' => (string) ($branch['routeId'] ?? ''),
            'line' => (string) ($branch['line'] ?? ''),
            'directionId' => (string) ($branch['directionId'] ?? ''),
            'headsign' => $branch['headsign'] ?? null,
            'viaStopId' => $branch['viaStopId'] ?? null,
            'bearing' => $bearing === null ? null : GeoBearing::roundBearing($bearing, 1),
            'source' => (string) ($branch['source'] ?? self::SOURCE_NONE),
            'used' => !empty($branch['used']),
            'trips' => (int) ($branch['trips'] ?? 0),
        ];
    }

    /**
     * Deterministic headsign ranking: more trips first, then the lowest line (natural order),
     * then the headsign text byte-wise. Input order never matters.
     */
    public static function compareHeadsigns(array $a, array $b): int
    {
        return ((int) $b['trips'] <=> (int) $a['trips'])
            ?: self::compareLineLists($a['lines'] ?? [], $b['lines'] ?? [])
            ?: strcmp((string) $a['headsign'], (string) $b['headsign']);
    }

    private static function compareBranches(array $a, array $b): int
    {
        return strcmp((string) $a['kind'], (string) $b['kind'])
            ?: ((int) $b['trips'] <=> (int) $a['trips'])
            ?: strnatcmp((string) $a['line'], (string) $b['line'])
            ?: strcmp((string) $a['directionId'], (string) $b['directionId'])
            ?: strcmp((string) $a['headsign'], (string) $b['headsign'])
            ?: strcmp((string) $a['viaStopId'], (string) $b['viaStopId'])
            ?: ((float) ($a['bearing'] ?? -1) <=> (float) ($b['bearing'] ?? -1))
            ?: strcmp((string) $a['source'], (string) $b['source']);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function compareLineLists(array $a, array $b): int
    {
        $a = self::naturalUnique($a);
        $b = self::naturalUnique($b);
        if ($a === [] || $b === []) {
            return ($a === []) <=> ($b === []);
        }

        return strnatcmp($a[0], $b[0]);
    }

    /**
     * @param array<string, int> $weights
     */
    private static function dominantSource(array $weights): string
    {
        if ($weights === []) {
            return self::SOURCE_NONE;
        }

        $sources = array_keys($weights);
        usort($sources, static fn(string $a, string $b): int => ($weights[$b] <=> $weights[$a])
            ?: ((self::SOURCE_PRIORITY[$a] ?? 99) <=> (self::SOURCE_PRIORITY[$b] ?? 99))
            ?: strcmp($a, $b));

        return $sources[0];
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function naturalUnique(array $values): array
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        usort($values, 'strnatcmp');

        return $values;
    }
}
