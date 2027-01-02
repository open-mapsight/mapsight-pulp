<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgtfs\dev\test;

use OpenMapsight\pulpgtfs\GeoBearing;
use OpenMapsight\pulpgtfs\ShapeGeometry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GeoBearingTest extends TestCase
{
    private const ORIGIN = [10.0, 52.0];

    public static function cardinalBearings(): array
    {
        return [
            'north' => [0.0],
            'east' => [90.0],
            'south' => [180.0],
            'west' => [270.0],
            'north-north-west' => [350.0],
            'north-north-east' => [10.0],
        ];
    }

    #[DataProvider('cardinalBearings')]
    public function testDestinationAndInitialBearingRoundTrip(float $bearing): void
    {
        $target = GeoBearing::destination(self::ORIGIN, $bearing, 400.0);

        $this->assertEqualsWithDelta(400.0, GeoBearing::distanceMeters(self::ORIGIN, $target), 0.01);
        $this->assertEqualsWithDelta(0.0, GeoBearing::angularDifference($bearing, GeoBearing::initialBearing(self::ORIGIN, $target)), 1e-6);
    }

    public function testCircularMeanWrapsAroundNorthInsteadOfAveragingToSouth(): void
    {
        $sum = [0.0, 0.0];
        foreach ([350.0, 10.0] as $bearing) {
            [$sin, $cos] = GeoBearing::vector($bearing);
            $sum[0] += $sin;
            $sum[1] += $cos;
        }

        $mean = GeoBearing::circularMean($sum, 2.0);

        $this->assertNotNull($mean['bearing']);
        $this->assertSame(0, GeoBearing::roundBearing($mean['bearing']));
        $this->assertEqualsWithDelta(0.0, GeoBearing::angularDifference(0.0, $mean['bearing']), 1e-9);
        $this->assertEqualsWithDelta(cos(deg2rad(10.0)), $mean['concentration'], 1e-12);
        // The naive arithmetic mean would point the opposite way.
        $this->assertSame(180.0, (350.0 + 10.0) / 2);
    }

    public function testCircularMeanIsWeightedByTripFrequency(): void
    {
        [$sinA, $cosA] = GeoBearing::vector(0.0, 3.0);
        [$sinB, $cosB] = GeoBearing::vector(90.0, 1.0);

        $mean = GeoBearing::circularMean([$sinA + $sinB, $cosA + $cosB], 4.0);

        $this->assertEqualsWithDelta(rad2deg(atan2(1.0, 3.0)), $mean['bearing'], 1e-9);
    }

    public function testCircularMeanOfExactlyOppositeDirectionsHasNoBearing(): void
    {
        [$sinA, $cosA] = GeoBearing::vector(12.0);
        [$sinB, $cosB] = GeoBearing::vector(192.0);

        $mean = GeoBearing::circularMean([$sinA + $sinB, $cosA + $cosB], 2.0);

        $this->assertNull($mean['bearing']);
        $this->assertSame(0.0, $mean['concentration']);
    }

    public function testCircularMeanWithoutWeightHasNoBearing(): void
    {
        $this->assertSame(['bearing' => null, 'concentration' => 0.0], GeoBearing::circularMean([0.0, 0.0], 0.0));
    }

    public function testRoundingKeepsTheHalfOpenRange(): void
    {
        $this->assertSame(0, GeoBearing::roundBearing(359.6));
        $this->assertSame(0, GeoBearing::roundBearing(-0.0000001));
        $this->assertSame(0.0, GeoBearing::roundBearing(359.96, 1));
        $this->assertSame(359, GeoBearing::roundBearing(359.4));
        $this->assertSame(0.0, GeoBearing::normalize(NAN));
        $this->assertSame(10.0, GeoBearing::normalize(-350.0));
    }

    public function testAngularDifferenceAcrossNorth(): void
    {
        $this->assertSame(20.0, GeoBearing::angularDifference(350.0, 10.0));
        $this->assertSame(180.0, GeoBearing::angularDifference(12.0, 192.0));
        $this->assertSame(0.0, GeoBearing::angularDifference(0.0, 360.0));
    }

    public function testFinalBearingPlusHalfTurnPointsBackToThePreviousStop(): void
    {
        $previous = GeoBearing::destination(self::ORIGIN, 200.0, 500.0);

        $incoming = GeoBearing::finalBearing($previous, self::ORIGIN);
        $reverse = GeoBearing::normalize($incoming + 180.0);

        $this->assertEqualsWithDelta(20.0, $incoming, 0.01);
        $this->assertEqualsWithDelta(GeoBearing::initialBearing(self::ORIGIN, $previous), $reverse, 1e-6);
    }

    public function testShapePassesSeparateBothSidesOfAnOutAndBackStreet(): void
    {
        $north = GeoBearing::destination(self::ORIGIN, 0.0, 300.0);
        $shape = new ShapeGeometry([self::ORIGIN, $north, self::ORIGIN]);

        $passes = $shape->passes(GeoBearing::destination(self::ORIGIN, 0.0, 100.0), 20.0, 5.0);

        $this->assertCount(2, $passes);
        $this->assertEqualsWithDelta(100.0, $passes[0]['along'], 0.5);
        $this->assertEqualsWithDelta(500.0, $passes[1]['along'], 0.5);
        $this->assertEqualsWithDelta(0.0, $shape->tangentBearing($passes[0]['along'], 30.0), 1e-6);
        $this->assertEqualsWithDelta(180.0, $shape->tangentBearing($passes[1]['along'], 30.0), 1e-6);
        $this->assertNull($shape->tangentBearing($shape->length(), 30.0));
    }
}
