<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use InvalidArgumentException;
use OpenMapsight\Pulp;
use OpenMapsight\pulpgeojson\dev\test\SpatialFixtures as F;
use OpenMapsight\pulpgeojson\SpatialIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class SpatialIndexTest extends TestCase
{
    /** Metres per 0.001° of latitude on phpgeo's sphere. */
    private const LAT_METERS = 111.195;

    /** Metres per 0.001° of longitude at latitude 50°. */
    private const LNG_METERS_AT_50 = 71.474;

    public function testContainingFindsPolygonsWithHolesAndMultiPolygons(): void
    {
        $index = SpatialIndex::fromFeatures(F::areas());

        $this->assertSame(['west'], F::names($index->containing(F::point(10.005, 50.005))));
        $this->assertSame(['ring'], F::names($index->containing(F::point(10.002, 50.015))));
        $this->assertSame([], F::names($index->containing(F::point(10.010, 50.015))), 'inside the hole');
        $this->assertSame(['islands'], F::names($index->containing(F::point(10.035, 50.005))), 'second part');
        $this->assertSame([], $index->containing(F::point(10.025, 50.005)));
        $this->assertSame([], $index->containing(null));
        $this->assertSame([], $index->containing(['type' => 'GeometryCollection', 'geometries' => []]));
    }

    public function testContainingOrdersByRepresentativePointThenVertices(): void
    {
        $index = SpatialIndex::fromFeatures(F::areas());
        $westToEast = F::line([10.005, 50.005], [10.015, 50.005], [10.015, 50.015], [10.005, 50.006]);

        $this->assertSame(['west', 'east', 'ring'], F::names($index->containing($westToEast)));
        $this->assertSame(
            ['east', 'west'],
            F::names($index->containing(F::line([10.015, 50.005], [10.005, 50.005]))),
        );

        $this->assertSame(
            ['ring', 'west', 'east'],
            F::names($index->containing($westToEast, static fn(array $geometry): array => [10.019, 50.019])),
            'anchor returning a position',
        );
        $this->assertSame(
            ['east', 'west'],
            F::names($index->containing(
                F::line([10.005, 50.005], [10.015, 50.005]),
                static fn(array $geometry): array => F::point(10.015, 50.005),
            )),
            'anchor returning a Point',
        );
        $this->assertSame(
            ['west', 'east'],
            F::names($index->containing(
                F::line([10.025, 50.005], [10.005, 50.005], [10.015, 50.005]),
                static fn(array $geometry): ?array => null,
            )),
            'no anchor: vertex order',
        );

        $collection = ['type' => 'GeometryCollection', 'geometries' => [
            F::line([10.005, 50.005], [10.006, 50.006]),
            F::point(10.015, 50.005),
        ]];
        $this->assertSame(['east', 'west'], F::names($index->containing($collection)), 'first Point member first');
    }

    /**
     * phpgeo's PNPOLY test counts a position on the south or west edge of these rectangles as
     * inside and on the north or east edge as outside, also for holes. A position on an edge
     * shared by two polygons belongs to exactly one of them.
     *
     * @return array<string, array{0: float, 1: float, 2: list<string>}>
     */
    public static function boundaryPositions(): array
    {
        return [
            'edge shared by west and east' => [10.010, 50.005, ['east']],
            'edge shared by west and ring' => [10.005, 50.010, ['ring']],
            'corner shared by three' => [10.010, 50.010, ['ring']],
            'south-west corner' => [10.000, 50.000, ['west']],
            'west edge of west' => [10.000, 50.005, ['west']],
            'east edge of east' => [10.020, 50.005, []],
            'west edge of the hole' => [10.005, 50.015, []],
            'east edge of the hole' => [10.015, 50.015, ['ring']],
        ];
    }

    #[DataProvider('boundaryPositions')]
    public function testContainingOnBoundaries(float $lng, float $lat, array $expected): void
    {
        $index = SpatialIndex::fromFeatures(F::areas());

        $this->assertSame($expected, F::names($index->containing(F::point($lng, $lat))));
    }

    public function testDistanceBetweenPoints(): void
    {
        $index = SpatialIndex::fromFeatures([F::feature(F::point(10.0, 50.0))]);

        $this->assertEqualsWithDelta(111.0, $index->distanceTo(F::point(10.0, 50.001)), 1.0);
        $this->assertEqualsWithDelta(self::LAT_METERS, $index->distanceTo(F::point(10.0, 50.001)), 0.01);
        $this->assertEqualsWithDelta(self::LNG_METERS_AT_50, $index->distanceTo(F::point(10.001, 50.0)), 0.01);
        $this->assertSame(0.0, $index->distanceTo(F::point(10.0, 50.0)));
        $this->assertEqualsWithDelta(300 * self::LAT_METERS, $index->distanceTo(F::point(10.0, 50.3)), 1.0);
    }

    public function testDistanceToSegment(): void
    {
        // 143 m segment; phpgeo's PointToLineDistance returns 116.8 m for the first case.
        $index = SpatialIndex::fromFeatures([F::feature(F::line([10.000, 50.000], [10.002, 50.000]))]);

        $this->assertEqualsWithDelta(self::LAT_METERS, $index->distanceTo(F::point(10.001, 50.001)), 0.01, 'abeam the middle');
        $this->assertEqualsWithDelta(self::LAT_METERS, $index->distanceTo(F::point(10.0005, 50.001)), 0.01, 'abeam a quarter');
        $this->assertEqualsWithDelta(self::LAT_METERS, $index->distanceTo(F::point(10.001, 49.999)), 0.01, 'other side');
        $this->assertEqualsWithDelta(
            sqrt(self::LAT_METERS ** 2 + self::LNG_METERS_AT_50 ** 2),
            $index->distanceTo(F::point(10.003, 50.001)),
            0.05,
            'beyond the end',
        );
        $this->assertEqualsWithDelta(0.0, $index->distanceTo(F::point(10.001, 50.000)), 0.01, 'on the segment');
    }

    public function testLongLinePassingNearAPointIsMeasuredBothWays(): void
    {
        // A meridian is a great circle, so the 111 km line runs exactly 0.0005° east of the point.
        $line = F::line([10.0005, 49.5], [10.0005, 50.5]);
        $point = F::point(10.0, 50.0);
        $expected = self::LNG_METERS_AT_50 / 2;

        $lines = SpatialIndex::fromFeatures([F::feature($line, ['name' => 'line'])]);
        $points = SpatialIndex::fromFeatures([F::feature($point, ['name' => 'point'])]);

        $this->assertEqualsWithDelta($expected, $lines->distanceTo($point), 0.01);
        $this->assertEqualsWithDelta($expected, $points->distanceTo($line), 0.01);
        $this->assertSame(['line'], F::names(array_column($lines->within($point, 40.0), 'feature')));
        $this->assertSame(['point'], F::names(array_column($points->within($line, 40.0), 'feature')));
        $this->assertSame([], $lines->within($point, 30.0));
        $this->assertSame([], $points->within($line, 30.0));
    }

    public function testDistanceIsZeroForCrossingAndContainedGeometries(): void
    {
        $index = SpatialIndex::fromFeatures(F::areas());

        // Crosses the diagonal far from its vertices.
        $crossing = F::line([10.025, 50.001], [10.001, 50.025]);
        $diagonalOnly = SpatialIndex::fromFeatures([F::areas()[4]]);
        $this->assertSame(0.0, $diagonalOnly->distanceTo($crossing));

        $this->assertSame(0.0, $index->distanceTo(F::point(10.035, 50.005)), 'inside a MultiPolygon part');
        $hits = $index->within(F::point(10.035, 50.005), 10.0);
        $this->assertSame(['islands'], F::names(array_column($hits, 'feature')));
        $this->assertSame(0.0, $hits[0]['distance']);

        // A large query polygon around a small indexed one, without crossing edges.
        $around = ['type' => 'Polygon', 'coordinates' => [F::rectangle(10.029, 49.999, 10.040, 50.010)]];
        $this->assertSame(['islands'], F::names(array_column($index->within($around, 0.0), 'feature')));
    }

    public function testDistanceInsideAHoleIsToTheHoleEdge(): void
    {
        $ring = SpatialIndex::fromFeatures([F::areas()[2]]);

        // 0.002° south of the hole's north and north of its south edge, 0.005° from the sides.
        $this->assertEqualsWithDelta(2 * self::LAT_METERS, $ring->distanceTo(F::point(10.010, 50.015)), 0.05);
        $this->assertSame(0.0, $ring->distanceTo(F::point(10.002, 50.015)));
    }

    public function testWithinSortsByDistanceThenIndexOrderAndLimits(): void
    {
        $index = SpatialIndex::fromFeatures([
            F::feature(F::point(10.000, 50.002), ['name' => 'far']),
            F::feature(F::point(10.000, 50.001), ['name' => 'north']),
            F::feature(F::line([10.001, 49.000], [10.001, 49.999]), ['name' => 'line']),
            F::feature(F::point(10.000, 49.999), ['name' => 'south']),
            F::feature(null, ['name' => 'no geometry']),
            F::feature(F::point(10.000, 50.010), ['name' => 'too far']),
        ]);

        $hits = $index->within(F::point(10.0, 50.0), 250.0);

        $this->assertSame(['north', 'south', 'line', 'far'], F::names(array_column($hits, 'feature')));
        $this->assertEqualsWithDelta(self::LAT_METERS, $hits[0]['distance'], 0.01);
        $this->assertEqualsWithDelta(self::LAT_METERS, $hits[1]['distance'], 0.01);
        $this->assertEqualsWithDelta(
            sqrt(self::LAT_METERS ** 2 + self::LNG_METERS_AT_50 ** 2),
            $hits[2]['distance'],
            0.1,
        );
        $this->assertEqualsWithDelta(2 * self::LAT_METERS, $hits[3]['distance'], 0.01);

        $this->assertSame(['north', 'south'], F::names(array_column($index->within(F::point(10.0, 50.0), 250.0, 2), 'feature')));
        $this->assertSame([], $index->within(null, 250.0));
        $this->assertSame([], $index->within(F::point(10.0, 50.0), 100.0));
    }

    public function testWithinRejectsInvalidArguments(): void
    {
        $index = SpatialIndex::fromFeatures([F::feature(F::point(10.0, 50.0))]);

        $this->expectException(InvalidArgumentException::class);
        $index->within(F::point(10.0, 50.0), -1.0);
    }

    public function testDistanceToIsNullWithoutPositions(): void
    {
        $this->assertNull(SpatialIndex::fromFeatures([])->distanceTo(F::point(10.0, 50.0)));
        $this->assertNull(SpatialIndex::fromFeatures([F::feature(null)])->distanceTo(F::point(10.0, 50.0)));
        $this->assertNull(SpatialIndex::fromFeatures([F::feature(F::point(10.0, 50.0))])->distanceTo(null));
    }

    public function testGroupBy(): void
    {
        $index = SpatialIndex::fromFeatures([
            F::feature(F::line([10.000, 50.000], [10.010, 50.000]), ['road' => 'North Road']),
            F::feature(F::line([10.000, 49.990], [10.010, 49.990]), ['road' => 'South Road']),
            F::feature(F::line([10.010, 50.000], [10.020, 50.000]), ['road' => 'North Road']),
            F::feature(F::point(10.005, 50.001), ['road' => null]),
            F::feature(F::point(10.005, 50.001), ['road' => 7]),
        ]);

        $byRoad = $index->groupBy('road');

        $this->assertSame(['North Road', 'South Road', 7], array_keys($byRoad));
        $this->assertCount(2, $byRoad['North Road']);
        $this->assertSame([[10.010, 50.000], [10.020, 50.000]], $byRoad['North Road']->features()[1]['geometry']['coordinates']);

        $point = F::point(10.005, 49.995);
        $this->assertEqualsWithDelta(5 * self::LAT_METERS, $byRoad['North Road']?->distanceTo($point), 0.05);
        $this->assertEqualsWithDelta(5 * self::LAT_METERS, $byRoad['South Road']?->distanceTo($point), 0.05);
        $this->assertNull(($byRoad['West Road'] ?? null)?->distanceTo($point));

        $byType = $index->groupBy(static fn(array $feature): ?string => $feature['geometry']['type'] ?? null);
        $this->assertSame(['LineString', 'Point'], array_keys($byType));
        $this->assertCount(2, $byType['Point']);
    }

    public function testGroupByRejectsNonScalarKeys(): void
    {
        $index = SpatialIndex::fromFeatures([F::feature(F::point(10.0, 50.0), ['road' => ['a', 'b']])]);

        $this->expectException(UnexpectedValueException::class);
        $index->groupBy('road');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function lonLatCrs(): array
    {
        return [
            'EPSG' => ['EPSG:4326'],
            'EPSG URN' => ['urn:ogc:def:crs:EPSG::4326'],
            'CRS84 URN' => ['urn:ogc:def:crs:OGC:1.3:CRS84'],
            'OGC URI' => ['http://www.opengis.net/def/crs/EPSG/0/4326'],
        ];
    }

    #[DataProvider('lonLatCrs')]
    public function testAcceptsLonLatCrs(string $crs): void
    {
        $index = SpatialIndex::fromFeatureCollection(F::collection([F::feature(F::point(10.0, 50.0))], $crs));

        $this->assertCount(1, $index);
    }

    public function testRejectsProjectedCrs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/"EPSG:25832".*PulpGeoJSON::reproject\(/');

        SpatialIndex::fromFeatureCollection(F::collection([F::feature(F::point(500000, 5500000))], 'EPSG:25832'));
    }

    public function testRejectsPositionsOutsideLonLatRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/outside the WGS84 longitude\/latitude range.*PulpGeoJSON::reproject\(/');

        SpatialIndex::fromFeatures([F::feature(F::point(500000, 5500000))]);
    }

    public function testFromPulpCombinesResultFiles(): void
    {
        $areas = F::areas();
        $pipeline = Pulp::start()->pipe(Pulp::src([
            F::file('a.geojson', F::collection(array_slice($areas, 0, 2), 'EPSG:4326')),
            F::file('b.geojson', $areas[3]),
        ]));

        $index = SpatialIndex::fromPulp($pipeline);

        $this->assertSame(['west', 'east', 'islands'], F::names($index->features()));
    }

    public function testFromPulpRequiresDecodedGeoJson(): void
    {
        $file = F::file('a.geojson', []);
        $file->content = json_encode(F::collection(F::areas()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/a\.geojson.*PulpJSON::decodeJSON\(\)/');

        SpatialIndex::fromPulp(Pulp::start()->pipe(Pulp::src($file)));
    }

    public function testFromFeatureCollectionRequiresAFeatureCollection(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SpatialIndex::fromFeatureCollection(F::point(10.0, 50.0));
    }
}
