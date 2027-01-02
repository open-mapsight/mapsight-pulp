<?php

declare(strict_types=1);

namespace OpenMapsight\pulpcivitas\dev\test;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpCivitas;
use OpenMapsight\pulpcivitas\ThingGeoJson;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ThingGeoJsonTest extends TestCase
{
    public function testProjectsOnlySelectedFieldsAndPreservesStableIdsAndGeometry(): void
    {
        $thing = $this->thing();
        $thing['properties'] = ['reference' => 'example:station:A', 'internalToken' => 'private-value'];
        $thing['Locations'][0]['location'] = ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 0]]]];
        $collection = ThingGeoJson::featureCollection(
            [$thing],
            static fn(array $row): string => $row['properties']['reference'],
            static fn(array $row): array => ['name' => $row['name'], 'availability' => 0],
        );

        self::assertSame('example:station:A', $collection['features'][0]['id']);
        self::assertSame($thing['Locations'][0]['location'], $collection['features'][0]['geometry']);
        self::assertSame(['name' => 'Example station', 'availability' => 0], $collection['features'][0]['properties']);
        self::assertStringNotContainsString('private-value', json_encode($collection, JSON_THROW_ON_ERROR));
    }

    public function testMultipleLocationsArePreservedAsAGeometryCollection(): void
    {
        $thing = $this->thing();
        $thing['Locations'][] = [
            'encodingType' => 'application/geo+json',
            'location' => ['type' => 'Feature', 'geometry' => ['type' => 'LineString', 'coordinates' => [[0, 0], [1, 1]]], 'properties' => []],
        ];
        $collection = $this->project([$thing]);
        self::assertSame('GeometryCollection', $collection['features'][0]['geometry']['type']);
        self::assertCount(2, $collection['features'][0]['geometry']['geometries']);
    }

    public function testUnknownGeometryMembersCannotBypassPropertyProjection(): void
    {
        $thing = $this->thing();
        $thing['Locations'][0]['location'] = ['type' => 'GeometryCollection', 'privateNote' => 'omit', 'geometries' => [
            ['type' => 'Point', 'coordinates' => [0, 0], 'privateNote' => 'omit'],
        ]];
        $geometry = $this->project([$thing])['features'][0]['geometry'];
        self::assertSame(['type' => 'GeometryCollection', 'geometries' => [
            ['type' => 'Point', 'coordinates' => [0, 0]],
        ]], $geometry);
    }

    public function testMissingLocationsFailInsteadOfInventingGeometry(): void
    {
        $thing = $this->thing();
        unset($thing['Locations']);
        $this->expectException(RuntimeException::class);
        $this->project([$thing]);
    }

    public function testExplicitlyEmptyLocationsUseNullGeometry(): void
    {
        $thing = $this->thing();
        $thing['Locations'] = [];
        self::assertNull($this->project([$thing])['features'][0]['geometry']);
    }

    public function testDuplicateSourceIdsFail(): void
    {
        $this->expectExceptionMessage('must be unique');
        $this->project([$this->thing(), $this->thing()]);
    }

    public function testPagedExpandedLocationsAreRejected(): void
    {
        $thing = $this->thing();
        $thing['Locations@iot.nextLink'] = 'Locations?$skip=1';
        $this->expectExceptionMessage('all Locations');
        $this->project([$thing]);
    }

    public function testVendorGeoJsonEncodingPreservesTheLocation(): void
    {
        $thing = $this->thing();
        $thing['Locations'][0]['encodingType'] = 'application/vnd.geo+json';
        self::assertSame($thing['Locations'][0]['location'], $this->project([$thing])['features'][0]['geometry']);
    }

    public function testUnsupportedLocationEncodingFails(): void
    {
        $thing = $this->thing();
        $thing['Locations'][0]['encodingType'] = 'application/pdf';
        $this->expectExceptionMessage('GeoJSON encoding');
        $this->project([$thing]);
    }

    public function testPulpProjectionEmitsValidEmptyPropertyObjects(): void
    {
        $file = new File('stations.geojson');
        $file->content = [$this->thing()];
        $result = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpCivitas::thingsGeoJson(static fn(array $thing): int => $thing['@iot.id'], static fn(array $thing): array => []))
            ->run();
        self::assertCount(1, $result);
        self::assertStringContainsString('"properties":{}', json_encode($result[0]->content, JSON_THROW_ON_ERROR));
    }

    private function thing(): array
    {
        return [
            '@iot.id' => 7,
            'name' => 'Example station',
            'Locations' => [[
                'encodingType' => 'application/geo+json',
                'location' => ['type' => 'Point', 'coordinates' => [0, 0]],
            ]],
        ];
    }

    private function project(array $things): array
    {
        return ThingGeoJson::featureCollection($things, static fn(array $thing): int => $thing['@iot.id'], static fn(array $thing): array => ['name' => $thing['name']]);
    }
}
