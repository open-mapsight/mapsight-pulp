<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgtfs\dev\test;

use FilesystemIterator;
use InvalidArgumentException;
use OpenMapsight\Pulp;
use OpenMapsight\PulpGTFS;
use OpenMapsight\pulpgtfs\GeoBearing;
use OpenMapsight\pulpgtfs\GtfsGeoJsonBuilder;
use OpenMapsight\pulpgtfs\StopDirections;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Synthetic networks around [10.0, 52.0]; stop positions are placed with exact bearings.
 */
class StopDirectionEnricherTest extends TestCase
{
    private const ORIGIN = [10.0, 52.0];
    private const BBOX = [9.9, 51.9, 10.1, 52.1];

    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $tmpDir) {
            $this->removeDirectory($tmpDir);
        }

        $this->tmpDirs = [];
    }

    public function testDirectionPropertiesAreOptIn(): void
    {
        $network = $this->twoWayLine();

        $geoJson = $this->builder(false)->build($this->writeNetwork($network), 'stops');

        foreach ($geoJson['features'] as $feature) {
            $this->assertArrayNotHasKey('stopDirectionLabels', $feature['properties']);
            $this->assertArrayNotHasKey('stopDirectionBearings', $feature['properties']);
            $this->assertArrayNotHasKey('stopDirections', $feature['properties']);
        }
    }

    public function testTwoWayLineGetsOppositePlatformDirections(): void
    {
        $geoJson = $this->builder(['labelPrefix' => 'Towards '])->build($this->writeNetwork($this->twoWayLine()), 'stops');

        $north = $this->feature($geoJson, 'MID_N')['properties'];
        $south = $this->feature($geoJson, 'MID_S')['properties'];

        $this->assertSame(['Towards Northgate'], $north['stopDirectionLabels']);
        $this->assertSame([0], $north['stopDirectionBearings']);
        $this->assertSame(['next-stop'], $north['stopDirectionBearingSources']);
        $this->assertSame(['Towards Southpark'], $south['stopDirectionLabels']);
        $this->assertSame([180], $south['stopDirectionBearings']);
        $this->assertGreaterThanOrEqual(120.0, GeoBearing::angularDifference(
            (float) $north['stopDirectionBearings'][0],
            (float) $south['stopDirectionBearings'][0]
        ));

        $detail = $north['stopDirections'][0];
        $this->assertSame(['MID_N'], $detail['stopIds']);
        $this->assertSame(4, $detail['departures']);
        $this->assertSame(0, $detail['terminating']);
        $this->assertSame(1.0, $detail['concentration']);
        $this->assertSame([
            'headsign' => 'Northgate',
            'trips' => 4,
            'lines' => ['7'],
            'routeIds' => ['L7'],
            'directionIds' => ['0'],
            'sources' => ['trip_headsign'],
        ], $detail['headsigns'][0]);
        $this->assertSame('N_N', $detail['branches'][0]['viaStopId']);
        $this->assertSame('0', $detail['branches'][0]['directionId']);
    }

    public function testArraysAreAlignedWithTheSinglePointOfEveryStopFeature(): void
    {
        $geoJson = $this->builder()->build($this->writeNetwork($this->twoWayLine()), 'stops');

        $this->assertNotEmpty($geoJson['features']);
        foreach ($geoJson['features'] as $feature) {
            $this->assertSame('Point', $feature['geometry']['type']);
            foreach (['stopDirectionLabels', 'stopDirectionBearings', 'stopDirectionBearingSources', 'stopDirections'] as $property) {
                $this->assertCount(1, $feature['properties'][$property], $property . ' of ' . $feature['id']);
            }
            $this->assertSame([$feature['properties']['gtfsStopId']], $feature['properties']['stopDirections'][0]['stopIds']);
        }
    }

    public function testNorthWrapCircularMeanOfThreeHundredFiftyAndTenIsNorth(): void
    {
        $platform = self::ORIGIN;
        $network = [
            'stops' => [
                ['FORK', 'Fork', $platform],
                ['NNW', 'North West Gate', GeoBearing::destination($platform, 350.0, 450.0)],
                ['NNE', 'North East Gate', GeoBearing::destination($platform, 10.0, 450.0)],
            ],
            'routes' => [['A', 'A', 3], ['B', 'B', 3]],
            'trips' => [
                ...$this->repeatTrips('A', 'A', 'North West Gate', '0', ['FORK', 'NNW'], 5),
                ...$this->repeatTrips('B', 'B', 'North East Gate', '0', ['FORK', 'NNE'], 5),
            ],
        ];

        $properties = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'FORK')['properties'];

        $this->assertSame([0], $properties['stopDirectionBearings']);
        $this->assertSame(0.0, $properties['stopDirections'][0]['bearing']);
        $this->assertSame(round(cos(deg2rad(10.0)), 3), $properties['stopDirections'][0]['concentration']);
        $this->assertSame(['North West Gate / North East Gate'], $properties['stopDirectionLabels']);
        $bearings = array_column($properties['stopDirections'][0]['branches'], 'bearing');
        sort($bearings);
        $this->assertEqualsWithDelta([10.0, 350.0], $bearings, 0.05);
    }

    public function testTripFrequencyWeightsTheMeanAndTheRanking(): void
    {
        $platform = self::ORIGIN;
        $network = [
            'stops' => [
                ['P', 'Plaza', $platform],
                ['E', 'East End', GeoBearing::destination($platform, 90.0, 300.0)],
                ['N', 'North End', GeoBearing::destination($platform, 0.0, 300.0)],
            ],
            'routes' => [['A', '1', 0], ['B', '2', 0]],
            'trips' => [
                ...$this->repeatTrips('A', 'A', 'North End', '0', ['P', 'N'], 3),
                ...$this->repeatTrips('B', 'B', 'East End', '1', ['P', 'E'], 1),
            ],
        ];

        $detail = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'P')['properties']['stopDirections'][0];

        $this->assertEqualsWithDelta(rad2deg(atan2(1.0, 3.0)), $detail['bearing'], 0.06);
        $this->assertSame(['North End', 'East End'], array_column($detail['headsigns'], 'headsign'));
        $this->assertSame(['next-stop' => 4], $detail['sources']['departure']);
    }

    public function testTopTwoHeadsignsUseDeterministicTieBreaking(): void
    {
        $platform = self::ORIGIN;
        $north = GeoBearing::destination($platform, 5.0, 400.0);
        $network = [
            'stops' => [
                ['HUB', 'Hub', $platform],
                ['NX', 'Next', $north],
            ],
            'routes' => [['R10', '10', 3], ['R3', '3', 0], ['R1', '1', 0]],
            'trips' => [
                // 10: Zeta 3 trips; 3: Alpha 3 trips; 1: Beta 3 + Gamma 1 trips.
                ...$this->repeatTrips('Z', 'R10', 'Zeta', '0', ['HUB', 'NX'], 3),
                ...$this->repeatTrips('A', 'R3', 'Alpha', '0', ['HUB', 'NX'], 3),
                ...$this->repeatTrips('B', 'R1', 'Beta', '0', ['HUB', 'NX'], 3),
                ...$this->repeatTrips('G', 'R1', 'Gamma', '1', ['HUB', 'NX'], 1),
            ],
        ];

        $forward = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'HUB')['properties'];
        $network['trips'] = array_reverse($network['trips']);
        $network['routes'] = array_reverse($network['routes']);
        $reversed = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'HUB')['properties'];

        // Three-way tie at 3 trips: line 1 before line 3 before line 10 (natural order), then text.
        $this->assertSame(['Beta / Alpha'], $forward['stopDirectionLabels']);
        $this->assertSame(['Beta', 'Alpha', 'Zeta', 'Gamma'], array_column($forward['stopDirections'][0]['headsigns'], 'headsign'));
        $this->assertSame($forward, $reversed);
    }

    public function testTieOnTheSameLineFallsBackToHeadsignText(): void
    {
        $this->assertLessThan(0, StopDirections::compareHeadsigns(
            ['headsign' => 'Aue', 'trips' => 2, 'lines' => ['4']],
            ['headsign' => 'Berg', 'trips' => 2, 'lines' => ['4']],
        ));
        $this->assertGreaterThan(0, StopDirections::compareHeadsigns(
            ['headsign' => 'Aue', 'trips' => 2, 'lines' => []],
            ['headsign' => 'Berg', 'trips' => 2, 'lines' => ['4']],
        ));
    }

    public function testHeadsignFallsBackFromStopHeadsignToTripHeadsignToLastStopName(): void
    {
        $platform = self::ORIGIN;
        $network = [
            'stops' => [
                ['P', 'Plaza', $platform],
                ['M', 'Middle', GeoBearing::destination($platform, 45.0, 300.0)],
                ['T', 'Terminal Yard', GeoBearing::destination($platform, 45.0, 900.0)],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [
                ['T1', 'A', 'Trip Headsign', '0', ['P', 'M', 'T'], ['P' => 'Stop Headsign']],
                ['T2', 'A', '  Trip   Headsign ', '0', ['P', 'M', 'T']],
                ['T3', 'A', '', '0', ['P', 'M', 'T']],
                ['T4', 'A', '', '', ['P', 'M', 'T']],
            ],
        ];

        $detail = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'P')['properties']['stopDirections'][0];
        $headsigns = [];
        foreach ($detail['headsigns'] as $entry) {
            $headsigns[$entry['headsign']] = [$entry['trips'], $entry['sources'], $entry['directionIds']];
        }

        $this->assertSame([
            'Terminal Yard' => [2, ['last-stop'], ['0']],
            'Stop Headsign' => [1, ['stop_headsign'], ['0']],
            'Trip Headsign' => [1, ['trip_headsign'], ['0']],
        ], $headsigns);
        $this->assertSame('Terminal Yard / Stop Headsign', $detail['label']);
    }

    public function testHeadsignNormalizerAndLabelOptions(): void
    {
        $platform = self::ORIGIN;
        $network = [
            'stops' => [
                ['P', 'Plaza', $platform],
                ['X', 'Sample City, Harbour', GeoBearing::destination($platform, 270.0, 500.0)],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [['T1', 'A', '', '0', ['P', 'X']]],
        ];

        $properties = $this->feature($this->builder([
            'labelPrefix' => 'Richtung ',
            'headsignNormalizer' => static fn(string $headsign): string => preg_replace('/^Sample City,\s*/', '', $headsign),
            'details' => false,
        ])->build($this->writeNetwork($network), 'stops'), 'P')['properties'];

        $this->assertSame(['Richtung Harbour'], $properties['stopDirectionLabels']);
        $this->assertSame([270], $properties['stopDirectionBearings']);
        $this->assertArrayNotHasKey('stopDirections', $properties);
    }

    public function testTerminusWithoutShapeUsesIncomingBearingPlusHalfTurn(): void
    {
        $terminus = self::ORIGIN;
        $previous = GeoBearing::destination($terminus, 200.0, 600.0);
        $network = [
            'stops' => [
                ['PREV', 'Approach', $previous],
                ['END', 'End of Line', $terminus],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => $this->repeatTrips('T', 'A', 'End of Line', '0', ['PREV', 'END'], 2),
        ];

        $geoJson = $this->builder(['terminusLabel' => 'Terminus'])->build($this->writeNetwork($network), 'stops');
        $properties = $this->feature($geoJson, 'END')['properties'];
        $detail = $properties['stopDirections'][0];

        $this->assertSame(['terminus-reverse'], $properties['stopDirectionBearingSources']);
        $this->assertSame([200], $properties['stopDirectionBearings']);
        $this->assertSame(['Terminus'], $properties['stopDirectionLabels']);
        $this->assertSame(0, $detail['departures']);
        $this->assertSame(2, $detail['terminating']);
        $this->assertSame([], $detail['headsigns']);
        $this->assertSame('terminus', $detail['branches'][0]['kind']);
        $this->assertSame('PREV', $detail['branches'][0]['viaStopId']);
        $this->assertTrue($detail['branches'][0]['used']);
        $this->assertJsonEncodable($geoJson);
    }

    public function testTerminusLoopUsesShapeTangentPastThePlatform(): void
    {
        $terminus = self::ORIGIN;
        $previous = GeoBearing::destination($terminus, 0.0, 500.0);
        // Approach from the north, stop, then run on south-east into a turning loop.
        $loopA = GeoBearing::destination($terminus, 135.0, 60.0);
        $loopB = GeoBearing::destination($loopA, 225.0, 60.0);
        $network = [
            'stops' => [
                ['PREV', 'Approach', $previous],
                ['LOOP', 'Loop End', $terminus],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [['T1', 'A', 'Loop End', '1', ['PREV', 'LOOP'], [], 'S_LOOP']],
            'shapes' => ['S_LOOP' => [$previous, $terminus, $loopA, $loopB]],
        ];

        $properties = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'LOOP')['properties'];

        $this->assertSame(['terminus-shape'], $properties['stopDirectionBearingSources']);
        $this->assertEqualsWithDelta(135.0, $properties['stopDirections'][0]['bearing'], 0.1);
        $this->assertNull($properties['stopDirectionLabels'][0]);
    }

    public function testTerminusWhereTheShapeEndsFallsBackToReverse(): void
    {
        $terminus = self::ORIGIN;
        $previous = GeoBearing::destination($terminus, 90.0, 500.0);
        $network = [
            'stops' => [
                ['PREV', 'Approach', $previous],
                ['STUB', 'Stub End', $terminus],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [['T1', 'A', 'Stub End', '1', ['PREV', 'STUB'], [], 'S_STUB']],
            'shapes' => ['S_STUB' => [$previous, GeoBearing::destination($terminus, 90.0, 5.0), $terminus]],
        ];

        $properties = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'STUB')['properties'];

        $this->assertSame(['terminus-reverse'], $properties['stopDirectionBearingSources']);
        $this->assertSame([90], $properties['stopDirectionBearings']);
    }

    public function testTerminatingTripsAreIgnoredWherePlatformAlsoHasDepartures(): void
    {
        $platform = self::ORIGIN;
        $network = [
            'stops' => [
                ['S', 'South', GeoBearing::destination($platform, 180.0, 500.0)],
                ['P', 'Short Turn', $platform],
                ['N', 'North', GeoBearing::destination($platform, 0.0, 500.0)],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [
                ...$this->repeatTrips('FULL', 'A', 'North', '0', ['S', 'P', 'N'], 2),
                ...$this->repeatTrips('SHORT', 'A', 'Short Turn', '0', ['S', 'P'], 3),
            ],
        ];

        $properties = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'P')['properties'];
        $detail = $properties['stopDirections'][0];

        $this->assertSame([0], $properties['stopDirectionBearings']);
        $this->assertSame(['next-stop'], $properties['stopDirectionBearingSources']);
        $this->assertSame(['North'], $properties['stopDirectionLabels']);
        $this->assertSame(2, $detail['departures']);
        $this->assertSame(3, $detail['terminating']);
        $terminus = array_values(array_filter($detail['branches'], static fn(array $branch): bool => $branch['kind'] === 'terminus'));
        $this->assertCount(1, $terminus);
        $this->assertNull($terminus[0]['bearing']);
        $this->assertFalse($terminus[0]['used']);
    }

    public function testSingleStopTripsAndUnservedStopsNeverProduceNan(): void
    {
        $network = [
            'stops' => [
                ['LONE', 'Lonely', self::ORIGIN],
                ['IDLE', 'Unserved', GeoBearing::destination(self::ORIGIN, 90.0, 200.0)],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [['T1', 'A', '', '', ['LONE']]],
        ];

        $geoJson = $this->builder(['terminusLabel' => 'Terminus'])->build($this->writeNetwork($network), 'stops');

        foreach (['LONE' => 1, 'IDLE' => 0] as $stopId => $isolated) {
            $properties = $this->feature($geoJson, $stopId)['properties'];
            $this->assertSame([null], $properties['stopDirectionLabels']);
            $this->assertSame([null], $properties['stopDirectionBearings']);
            $this->assertSame(['none'], $properties['stopDirectionBearingSources']);
            $this->assertSame(0, $properties['stopDirections'][0]['terminating']);
            $this->assertSame($isolated, $properties['stopDirections'][0]['isolated']);
            $this->assertNull($properties['stopDirections'][0]['concentration']);
        }
        $this->assertJsonEncodable($geoJson);
    }

    public function testOppositeTripsFromOnePlatformAreTooNoisyForABearing(): void
    {
        $platform = self::ORIGIN;
        $network = [
            'stops' => [
                ['W', 'West', GeoBearing::destination($platform, 270.0, 400.0)],
                ['MID', 'Shared Kerb', $platform],
                ['E', 'East', GeoBearing::destination($platform, 90.0, 400.0)],
            ],
            'routes' => [['A', '1', 3]],
            'trips' => [
                ...$this->repeatTrips('EB', 'A', 'East', '0', ['MID', 'E'], 2),
                ...$this->repeatTrips('WB', 'A', 'West', '1', ['MID', 'W'], 2),
            ],
        ];

        $properties = $this->feature($this->builder()->build($this->writeNetwork($network), 'stops'), 'MID')['properties'];

        $this->assertSame([null], $properties['stopDirectionBearings']);
        $this->assertSame(['ambiguous'], $properties['stopDirectionBearingSources']);
        $this->assertSame(['East / West'], $properties['stopDirectionLabels']);
    }

    public function testNextStopOutsideTheBboxAndCoincidentStopsAreHandled(): void
    {
        $platform = self::ORIGIN;
        $outside = GeoBearing::destination($platform, 30.0, 20000.0);
        $network = [
            'stops' => [
                ['EDGE', 'Edge', $platform],
                ['TWIN', 'Edge Twin', GeoBearing::destination($platform, 300.0, 0.4)],
                ['FAR', 'Faraway', $outside],
                ['GHOST', 'Ghost', null],
            ],
            'routes' => [['A', '1', 3]],
            'trips' => [
                ['T1', 'A', 'Faraway', '0', ['EDGE', 'TWIN', 'FAR']],
                ['T2', 'A', 'Nowhere', '0', ['EDGE', 'GHOST']],
            ],
        ];

        $geoJson = $this->builder()->build($this->writeNetwork($network), 'stops');
        $detail = $this->feature($geoJson, 'EDGE')['properties']['stopDirections'][0];

        $this->assertArrayNotHasKey('FAR', array_flip(array_column($geoJson['features'], 'id')));
        $this->assertSame(2, $detail['departures']);
        $this->assertEqualsWithDelta(30.0, $detail['bearing'], 0.1);
        $this->assertSame(['next-stop' => 1], $detail['sources']['departure']);
        $vias = array_column($detail['branches'], 'source', 'viaStopId');
        $this->assertSame(['FAR' => 'next-stop', 'GHOST' => 'none'], $vias);
    }

    public function testShapeMethodUsesTheTangentAtLoopStartsAndOnCurves(): void
    {
        $start = self::ORIGIN;
        $next = GeoBearing::destination($start, 0.0, 600.0);
        // The vehicle leaves south into a loop before heading north to the next stop.
        $loopSouth = GeoBearing::destination($start, 180.0, 80.0);
        $loopEast = GeoBearing::destination($loopSouth, 90.0, 40.0);
        $loopBack = GeoBearing::destination($loopEast, 0.0, 80.0);
        $network = [
            'stops' => [
                ['START', 'Loop Start', $start],
                ['NEXT', 'Next Stop', $next],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [['T1', 'A', 'Next Stop', '0', ['START', 'NEXT'], [], 'S1']],
            'shapes' => ['S1' => [$start, $loopSouth, $loopEast, $loopBack, $next]],
        ];
        $directory = $this->writeNetwork($network);

        $chord = $this->feature($this->builder()->build($directory, 'stops'), 'START')['properties'];
        $tangent = $this->feature($this->builder(['bearingMethod' => 'shape'])->build($directory, 'stops'), 'START')['properties'];

        $this->assertSame([0], $chord['stopDirectionBearings']);
        $this->assertSame(['next-stop'], $chord['stopDirectionBearingSources']);
        $this->assertSame([180], $tangent['stopDirectionBearings']);
        $this->assertSame(['shape'], $tangent['stopDirectionBearingSources']);
    }

    public function testShapeMethodMatchesRepeatedPassesInStopOrder(): void
    {
        // The shape leaves the first stop south, turns back on the same track, passes the first
        // stop again northbound and continues north. The trip starts on the first pass.
        $start = self::ORIGIN;
        $turn = GeoBearing::destination($start, 180.0, 120.0);
        $mid = GeoBearing::destination($start, 0.0, 400.0);
        $north = GeoBearing::destination($start, 0.0, 1200.0);
        $network = [
            'stops' => [
                ['START', 'Loop Start', $start],
                ['MID', 'Middle', $mid],
                ['END', 'North End', $north],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [['T1', 'A', 'North End', '0', ['START', 'MID', 'END'], [], 'S1']],
            'shapes' => ['S1' => [$start, $turn, $start, $mid, $north]],
        ];

        $geoJson = $this->builder(['bearingMethod' => 'shape'])->build($this->writeNetwork($network), 'stops');

        // Shortest run to the next stop alone would pick the second, northbound pass.
        $this->assertSame([180], $this->feature($geoJson, 'START')['properties']['stopDirectionBearings']);
        $this->assertSame([0], $this->feature($geoJson, 'MID')['properties']['stopDirectionBearings']);
        $this->assertSame(['shape'], $this->feature($geoJson, 'MID')['properties']['stopDirectionBearingSources']);
    }

    public function testShapeMethodPicksTheRightSideOfAnOutAndBackStreet(): void
    {
        $origin = self::ORIGIN;
        $turn = GeoBearing::destination($origin, 0.0, 400.0);
        $outbound = GeoBearing::destination($origin, 0.0, 150.0);
        $inbound = GeoBearing::destination($outbound, 90.0, 6.0);
        $network = [
            'stops' => [
                ['ORIGIN', 'Depot', $origin],
                ['OUT', 'Avenue', $outbound],
                ['TURN', 'Turnaround', $turn],
                ['IN', 'Avenue', $inbound],
                ['BACK', 'Depot Gate', GeoBearing::destination($origin, 90.0, 6.0)],
            ],
            'routes' => [['A', '4', 0]],
            'trips' => [['T1', 'A', 'Depot Gate', '0', ['ORIGIN', 'OUT', 'TURN', 'IN', 'BACK'], [], 'S1']],
            'shapes' => ['S1' => [$origin, $turn, GeoBearing::destination($turn, 90.0, 6.0), GeoBearing::destination($origin, 90.0, 6.0)]],
        ];

        $geoJson = $this->builder(['bearingMethod' => 'shape'])->build($this->writeNetwork($network), 'stops');

        $this->assertSame([0], $this->feature($geoJson, 'OUT')['properties']['stopDirectionBearings']);
        $this->assertSame([180], $this->feature($geoJson, 'IN')['properties']['stopDirectionBearings']);
    }

    public function testMergedPlatformSummariesKeepCircularMeanAndPointAlignment(): void
    {
        $geoJson = $this->builder(['labelPrefix' => 'Richtung '])->build($this->writeNetwork($this->twoWayLine()), 'stops');
        $north = $this->feature($geoJson, 'MID_N')['properties']['stopDirections'][0];
        $south = $this->feature($geoJson, 'MID_S')['properties']['stopDirections'][0];
        $options = ['labelPrefix' => 'Richtung '];

        $mergedOpposite = StopDirections::merge([$north, $south], $options);
        $properties = StopDirections::pointAlignedProperties([$north, $south, $mergedOpposite, null], $options);

        $this->assertSame(['MID_N', 'MID_S'], $mergedOpposite['stopIds']);
        $this->assertSame(8, $mergedOpposite['departures']);
        $this->assertNull($mergedOpposite['bearing']);
        $this->assertSame('ambiguous', $mergedOpposite['bearingSource']);
        $this->assertSame([
            'Richtung Northgate',
            'Richtung Southpark',
            'Richtung Northgate / Southpark',
            null,
        ], $properties['stopDirectionLabels']);
        $this->assertSame([0, 180, null, null], $properties['stopDirectionBearings']);
        $this->assertSame(['next-stop', 'next-stop', 'ambiguous', 'none'], $properties['stopDirectionBearingSources']);
        $this->assertCount(4, $properties['stopDirections']);

        $mergedSame = StopDirections::merge([$north, $north], $options);
        $this->assertSame(0.0, $mergedSame['bearing']);
        $this->assertSame(8, $mergedSame['headsigns'][0]['trips']);
        $this->assertSame(1.0, $mergedSame['concentration']);
    }

    public function testCombinedOutputAndHandlerPassShapesToTheDirectionPass(): void
    {
        $terminus = self::ORIGIN;
        $previous = GeoBearing::destination($terminus, 0.0, 500.0);
        $network = [
            'stops' => [
                ['PREV', 'Approach', $previous],
                ['LOOP', 'Loop End', $terminus],
            ],
            'routes' => [['A', '1', 0]],
            'trips' => [['T1', 'A', 'Loop End', '1', ['PREV', 'LOOP'], [], 'S_LOOP']],
            'shapes' => ['S_LOOP' => [$previous, $terminus, GeoBearing::destination($terminus, 135.0, 60.0)]],
        ];
        $directory = $this->writeNetwork($network);

        $res = Pulp::start()
            ->pipe(Pulp::src('.*\.txt', $directory))
            ->pipe(PulpGTFS::geoJson('stops', 'https://internal.example/gtfs', self::BBOX, options: [
                'stopDirections' => ['labelPrefix' => 'Richtung '],
            ]))
            ->run();

        $this->assertCount(1, $res);
        $loop = $this->feature($res[0]->content, 'LOOP')['properties'];
        $this->assertSame(['terminus-shape'], $loop['stopDirectionBearingSources']);
        $this->assertSame(['Richtung Loop End'], $this->feature($res[0]->content, 'PREV')['properties']['stopDirectionLabels']);

        $combined = PulpGTFS::geoJsonBuilder('https://internal.example/gtfs', self::BBOX, options: ['stopDirections' => true])
            ->build($directory, 'combined');
        $this->assertSame([180], $this->feature($combined, 'PREV')['properties']['stopDirectionBearings']);
        $this->assertSame('LineString', $this->feature($combined, 'gtfs-route-A')['geometry']['type']);
    }

    public function testMissingShapesFileKeepsNextStopAndReverseFallbacks(): void
    {
        $network = $this->twoWayLine();
        $network['trips'][0][6] = 'S_MISSING';
        $directory = $this->writeNetwork($network);
        unlink($directory . '/shapes.txt');

        $geoJson = $this->builder(['bearingMethod' => 'shape'])->build($directory, 'stops');

        $this->assertSame([0], $this->feature($geoJson, 'MID_N')['properties']['stopDirectionBearings']);
        $this->assertSame(['next-stop'], $this->feature($geoJson, 'MID_N')['properties']['stopDirectionBearingSources']);
    }

    public function testInvalidOptionsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bearingMethod');

        $this->builder(['bearingMethod' => 'compass'])->build($this->writeNetwork($this->twoWayLine()), 'stops');
    }

    private function twoWayLine(): array
    {
        $middle = self::ORIGIN;

        return [
            'stops' => [
                ['S_N', 'Southpark', GeoBearing::destination($middle, 180.0, 500.0)],
                ['S_S', 'Southpark', GeoBearing::destination(GeoBearing::destination($middle, 180.0, 500.0), 270.0, 8.0)],
                ['MID_N', 'Midtown', $middle],
                ['MID_S', 'Midtown', GeoBearing::destination($middle, 270.0, 8.0)],
                ['N_N', 'Northgate', GeoBearing::destination($middle, 0.0, 500.0)],
                ['N_S', 'Northgate', GeoBearing::destination(GeoBearing::destination($middle, 0.0, 500.0), 270.0, 8.0)],
            ],
            'routes' => [['L7', '7', 0]],
            'trips' => [
                ...$this->repeatTrips('NB', 'L7', 'Northgate', '0', ['S_N', 'MID_N', 'N_N'], 4),
                ...$this->repeatTrips('SB', 'L7', 'Southpark', '1', ['N_S', 'MID_S', 'S_S'], 4),
            ],
        ];
    }

    /**
     * @return list<array>
     */
    private function repeatTrips(string $prefix, string $routeId, string $headsign, string $directionId, array $stopIds, int $count): array
    {
        $trips = [];
        for ($index = 1; $index <= $count; $index++) {
            $trips[] = [$prefix . '_' . $index, $routeId, $headsign, $directionId, $stopIds];
        }

        return $trips;
    }

    private function builder(bool|array $stopDirections = true): GtfsGeoJsonBuilder
    {
        return new GtfsGeoJsonBuilder(
            'https://internal.example/gtfs',
            self::BBOX,
            null,
            'Source GTFS',
            null,
            null,
            false,
            $stopDirections
        );
    }

    private function feature(array $geoJson, string $id): array
    {
        foreach ($geoJson['features'] as $feature) {
            if (($feature['id'] ?? null) === $id || ($feature['properties']['gtfsStopId'] ?? null) === $id) {
                return $feature;
            }
        }

        $this->fail(sprintf('Feature "%s" was not found.', $id));
    }

    private function assertJsonEncodable(array $geoJson): void
    {
        $json = json_encode($geoJson, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->assertStringNotContainsStringIgnoringCase('nan', $json);
    }

    /**
     * stops: [id, name, [lon, lat]|null]; routes: [id, short name, route_type];
     * trips: [id, route, headsign, direction_id, stopIds, stopHeadsignsByStopId?, shapeId?];
     * shapes: shapeId => list of [lon, lat].
     */
    private function writeNetwork(array $network): string
    {
        $tmpDir = sys_get_temp_dir() . '/pulp-gtfs-directions-' . uniqid('', true);
        $this->assertTrue(mkdir($tmpDir));
        $this->tmpDirs[] = $tmpDir;

        $stops = [['stop_id', 'stop_name', 'stop_lat', 'stop_lon', 'location_type', 'parent_station']];
        foreach ($network['stops'] as [$id, $name, $coordinate]) {
            $stops[] = [$id, $name, $coordinate === null ? '' : sprintf('%.7F', $coordinate[1]), $coordinate === null ? '' : sprintf('%.7F', $coordinate[0]), '0', ''];
        }
        $this->writeCsv($tmpDir, 'stops.txt', $stops);

        $routes = [['route_id', 'route_short_name', 'route_long_name', 'route_type']];
        foreach ($network['routes'] as [$id, $shortName, $type]) {
            $routes[] = [$id, $shortName, '', (string) $type];
        }
        $this->writeCsv($tmpDir, 'routes.txt', $routes);

        $trips = [['route_id', 'service_id', 'trip_id', 'trip_headsign', 'direction_id', 'shape_id']];
        $stopTimes = [['trip_id', 'arrival_time', 'departure_time', 'stop_id', 'stop_sequence', 'stop_headsign']];
        foreach ($network['trips'] as $trip) {
            [$tripId, $routeId, $headsign, $directionId, $stopIds] = $trip;
            $stopHeadsigns = $trip[5] ?? [];
            $trips[] = [$routeId, 'daily', $tripId, $headsign, $directionId, $trip[6] ?? ''];
            foreach ($stopIds as $index => $stopId) {
                $time = sprintf('08:%02d:00', $index);
                $stopTimes[] = [$tripId, $time, $time, $stopId, (string) (($index + 1) * 10), $stopHeadsigns[$stopId] ?? ''];
            }
        }
        $this->writeCsv($tmpDir, 'trips.txt', $trips);
        $this->writeCsv($tmpDir, 'stop_times.txt', $stopTimes);

        $shapes = [['shape_id', 'shape_pt_lat', 'shape_pt_lon', 'shape_pt_sequence']];
        foreach ($network['shapes'] ?? [] as $shapeId => $coordinates) {
            foreach ($coordinates as $index => $coordinate) {
                $shapes[] = [$shapeId, sprintf('%.7F', $coordinate[1]), sprintf('%.7F', $coordinate[0]), (string) ($index + 1)];
            }
        }
        $this->writeCsv($tmpDir, 'shapes.txt', $shapes);

        return $tmpDir;
    }

    private function writeCsv(string $directory, string $fileName, array $rows): void
    {
        $stream = fopen($directory . '/' . $fileName, 'wb');
        $this->assertIsResource($stream);

        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }

        fclose($stream);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
    }
}
