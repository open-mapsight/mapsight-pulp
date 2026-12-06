<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use InvalidArgumentException;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\pulpgeojson\dev\test\SpatialFixtures as F;
use OpenMapsight\pulpgeojson\SpatialIndex;
use OpenMapsight\PulpJSON;
use PHPUnit\Framework\TestCase;

class SpatialJoinHandlerTest extends TestCase
{
    private int $sideInputRuns = 0;

    public function testJoinContainingWithAPipelineSideInput(): void
    {
        $result = Pulp::start()
            ->pipe(Pulp::src($this->places()))
            ->pipe(PulpGeoJSON::joinContaining($this->areasPipeline(), 'areas'))
            ->run();

        $features = $result[0]->content['features'];
        $this->assertSame([['name' => 'west']], $features[0]['properties']['areas']);
        $this->assertSame(['west', 'east'], array_column($features[1]['properties']['areas'], 'name'));
        $this->assertSame([], $features[2]['properties']['areas']);
        $this->assertSame([], $features[3]['properties']['areas']);
        $this->assertSame('crossing', $features[1]['properties']['name'], 'keeps other properties');
        $this->assertSame(1, $this->sideInputRuns);
    }

    public function testJoinContainingWithMapperAndAnchor(): void
    {
        $result = Pulp::start()
            ->pipe(Pulp::src($this->places()))
            ->pipe(PulpGeoJSON::joinContaining(
                F::collection(F::areas()),
                'areaNames',
                static fn(array $area): string => $area['properties']['name'],
                // The last vertex of lines; no anchor (vertex order) for other geometries.
                static fn(array $geometry): ?array => $geometry['type'] === 'LineString'
                    ? end($geometry['coordinates'])
                    : null,
            ))
            ->run();

        $features = $result[0]->content['features'];
        $this->assertSame(['west'], $features[0]['properties']['areaNames']);
        $this->assertSame(['east', 'west'], $features[1]['properties']['areaNames']);
    }

    public function testMapperNullLeavesMatchesOut(): void
    {
        $result = Pulp::start()
            ->pipe(Pulp::src($this->places()))
            ->pipe(PulpGeoJSON::joinContaining(
                F::collection(F::areas()),
                'areaNames',
                static fn(array $area): ?string => $area['properties']['name'] === 'west' ? null : $area['properties']['name'],
            ))
            ->pipe(PulpGeoJSON::joinWithin(
                [F::feature(F::point(10.005, 50.007), ['name' => 'toilet 2'])],
                150.0,
                'toilets',
                static fn(): null => null,
            ))
            ->run();

        $features = $result[0]->content['features'];
        $this->assertSame([], $features[0]['properties']['areaNames']);
        $this->assertSame(['east'], $features[1]['properties']['areaNames']);
        $this->assertSame([], $features[1]['properties']['toilets']);
    }

    public function testJoinWithinDefaultsToPropertiesAndWholeMetres(): void
    {
        $toilets = [
            F::feature(F::point(10.025, 50.006), ['name' => 'toilet 1', 'distance' => 'replaced']),
            F::feature(F::point(10.005, 50.007), ['name' => 'toilet 2']),
            F::feature(F::point(10.019, 50.019), ['name' => 'toilet 3']),
        ];

        $result = Pulp::start()
            ->pipe(Pulp::src($this->places()))
            ->pipe(PulpGeoJSON::joinWithin($toilets, 150.0, 'toilets'))
            ->run();

        $features = $result[0]->content['features'];
        // toilet 2 is 0.002° (222 m) north of the point and 0.001° (111 m) north of the line.
        $this->assertSame([], $features[0]['properties']['toilets']);
        $this->assertSame([['name' => 'toilet 2', 'distance' => 111]], $features[1]['properties']['toilets']);
        $this->assertSame(
            [['name' => 'toilet 1', 'distance' => 111]],
            $features[2]['properties']['toilets'],
            'replaces a distance property',
        );
        $this->assertSame([], $features[3]['properties']['toilets'], 'feature without geometry');
    }

    public function testJoinWithinWithMapperLimitAndIndex(): void
    {
        $stops = SpatialIndex::fromFeatures([
            F::feature(F::point(10.0050, 50.0050), ['id' => 'a']),
            F::feature(F::point(10.0055, 50.0050), ['id' => 'b']),
            F::feature(F::point(10.0045, 50.0050), ['id' => 'c']),
            F::feature(F::point(10.0060, 50.0050), ['id' => 'd']),
        ]);

        $result = Pulp::start()
            ->pipe(Pulp::src($this->places()))
            ->pipe(PulpGeoJSON::joinWithin(
                $stops,
                100.0,
                'stops',
                static fn(array $stop, float $distance): string => $stop['properties']['id'] . '@' . round($distance),
                limit: 3,
            ))
            ->run();

        $this->assertSame(['a@0', 'b@36', 'c@36'], $result[0]->content['features'][0]['properties']['stops']);
    }

    public function testSideInputIsNotRunWithoutFiles(): void
    {
        Pulp::start()
            ->pipe(PulpGeoJSON::joinContaining($this->areasPipeline(), 'areas'))
            ->pipe(PulpGeoJSON::joinWithin($this->areasPipeline(), 10.0, 'nearby'))
            ->run();

        $this->assertSame(0, $this->sideInputRuns);
    }

    public function testSideInputIsIndexedOnceForManyFiles(): void
    {
        $result = Pulp::start()
            ->pipe(Pulp::src([...$this->places(), F::file('more.geojson', F::collection([
                F::feature(F::point(10.015, 50.005), ['name' => 'more']),
            ]))]))
            ->pipe(PulpGeoJSON::joinContaining($this->areasPipeline(), 'areas'))
            ->run();

        $this->assertCount(2, $result);
        $this->assertSame([['name' => 'east']], $result[1]->content['features'][0]['properties']['areas']);
        $this->assertSame(1, $this->sideInputRuns);
    }

    public function testRejectsProjectedInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/projected\.geojson.*PulpGeoJSON::reproject\(/');

        Pulp::start()
            ->pipe(Pulp::src(F::file('projected.geojson', F::collection([], 'EPSG:3857'))))
            ->pipe(PulpGeoJSON::joinContaining(F::areas(), 'areas'))
            ->run();
    }

    public function testRejectsInvalidDistanceAndLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PulpGeoJSON::joinWithin([], 10.0, 'nearby', limit: 0);
    }

    /**
     * @return list<File>
     */
    private function places(): array
    {
        return [F::file('places.geojson', F::collection([
            F::feature(F::point(10.005, 50.005), ['name' => 'inside']),
            F::feature(F::line([10.005, 50.006], [10.015, 50.006]), ['name' => 'crossing']),
            F::feature(F::point(10.025, 50.005), ['name' => 'outside']),
            ['type' => 'Feature', 'geometry' => null, 'properties' => null],
        ], 'EPSG:4326'))];
    }

    private function areasPipeline(): Pulp
    {
        return Pulp::start()
            ->pipe(Pulp::src(F::file('areas.geojson', [])))
            ->pipe(Pulp::map(function (File $file): File {
                $this->sideInputRuns++;
                $file->content = json_encode(F::collection(F::areas()));

                return $file;
            }))
            ->pipe(PulpJSON::decodeJSON());
    }
}
