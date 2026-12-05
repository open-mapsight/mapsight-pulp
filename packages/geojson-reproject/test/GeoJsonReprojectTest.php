<?php

declare(strict_types=1);

use OpenMapsight\GeoJsonReproject;
use PHPUnit\Framework\TestCase;

class GeoJsonReprojectTest extends TestCase
{
    public function testProjectionHelpers(): void
    {
        $data = GeoJsonReproject::setProjection([
            'type' => 'FeatureCollection',
            'features' => [],
        ], 'EPSG:3857');

        $this->assertSame('EPSG:3857', GeoJsonReproject::getProjection($data));
        $this->assertNull(GeoJsonReproject::getProjection([
            'type' => 'FeatureCollection',
            'features' => [],
        ]));
    }

    public function testReprojectFeatureCollectionUpdatesProjectionAndCoordinates(): void
    {
        $geoJson = [
            'type' => 'FeatureCollection',
            'crs' => [
                'type' => 'name',
                'properties' => [
                    'name' => 'EPSG:4326',
                ],
            ],
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => [
                        'name' => 'Berlin',
                    ],
                    'geometry' => [
                        'type' => 'Point',
                        'coordinates' => [13.4, 52.5, 7],
                    ],
                ],
            ],
        ];

        $result = GeoJsonReproject::reproject($geoJson, 'EPSG:4326', [
            'includeZCoordinate' => true,
        ]);

        $this->assertSame('EPSG:4326', GeoJsonReproject::getProjection($result));
        $this->assertSame('Berlin', $result['features'][0]['properties']['name']);
        $this->assertEqualsWithDelta(13.4, $result['features'][0]['geometry']['coordinates'][0], 0.000001);
        $this->assertEqualsWithDelta(52.5, $result['features'][0]['geometry']['coordinates'][1], 0.000001);
        $this->assertEqualsWithDelta(7, $result['features'][0]['geometry']['coordinates'][2], 0.000001);
    }

    public function testReprojectFeatureOmitsTopLevelCrsAndRespectsNestedCrs(): void
    {
        $feature = [
            'type' => 'Feature',
            'crs' => [
                'type' => 'name',
                'properties' => [
                    'name' => 'EPSG:4326',
                ],
            ],
            'properties' => ['name' => 'Point A'],
            'geometry' => [
                'type' => 'Point',
                'coordinates' => [8.8283762937166, 53.029189074201],
            ],
        ];

        $result = GeoJsonReproject::reprojectFeature($feature, 'EPSG:900913', [
            'includeZCoordinate' => false,
        ]);

        $this->assertArrayNotHasKey('crs', $result);
        $this->assertEqualsWithDelta(982770.3535479398, $result['geometry']['coordinates'][0], 0.00001);
        $this->assertEqualsWithDelta(6988398.9352331636, $result['geometry']['coordinates'][1], 0.00001);
    }

    public function testReprojectFeatureHandlesMissingOrNullGeometry(): void
    {
        $withoutGeom = [
            'type' => 'Feature',
            'properties' => ['name' => 'NoGeom'],
        ];
        $withNullGeom = [
            'type' => 'Feature',
            'geometry' => null,
            'properties' => ['name' => 'NullGeom'],
        ];

        $this->assertSame($withoutGeom, GeoJsonReproject::reprojectFeature($withoutGeom, 'EPSG:3857'));
        $this->assertSame($withNullGeom, GeoJsonReproject::reprojectFeature($withNullGeom, 'EPSG:3857'));
    }
}
