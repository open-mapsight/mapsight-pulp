<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\PulpGbfs;
use OpenMapsight\pulpgbfs\GbfsClient;
use OpenMapsight\pulpgbfs\GbfsGeoJsonBuilder;
use OpenMapsight\pulpgbfs\GbfsRegionNotFoundException;
use PHPUnit\Framework\TestCase;

class GbfsTest extends TestCase
{
    /**
     * @param array<string, Response> $routes
     */
    private static function mockClient(array $routes): Client
    {
        $handler = static function ($request) use ($routes) {
            $url = (string) $request->getUri();
            if (!isset($routes[$url])) {
                return \GuzzleHttp\Promise\Create::promiseFor(new Response(404, [], 'Not Found'));
            }

            return \GuzzleHttp\Promise\Create::promiseFor($routes[$url]);
        };

        return new Client(['handler' => HandlerStack::create($handler)]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function jsonResponse(array $payload, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function testExtractFeedUrlsSupportsGbfsV2AndV3(): void
    {
        $v2 = [
            'data' => [
                'en' => [
                    'feeds' => [
                        ['name' => 'station_information', 'url' => 'https://example.org/en/station_information.json'],
                    ],
                ],
                'de' => [
                    'feeds' => [
                        ['name' => 'station_information', 'url' => 'https://example.org/de/station_information.json'],
                        ['name' => 'station_status', 'url' => 'https://example.org/de/station_status.json'],
                    ],
                ],
            ],
        ];

        $this->assertSame([
            'station_information' => 'https://example.org/de/station_information.json',
            'station_status' => 'https://example.org/de/station_status.json',
        ], GbfsClient::extractFeedUrls($v2, 'de'));

        $this->assertSame([
            'station_information' => 'https://example.org/en/station_information.json',
        ], GbfsClient::extractFeedUrls($v2, 'fr'), 'falls back to first language');

        $v3 = [
            'version' => '3.0',
            'data' => [
                'feeds' => [
                    ['name' => 'vehicle_status', 'url' => 'https://example.org/v3/vehicle_status.json'],
                    ['name' => 'vehicle_types', 'url' => 'https://example.org/v3/vehicle_types.json'],
                ],
            ],
        ];

        $this->assertSame([
            'vehicle_status' => 'https://example.org/v3/vehicle_status.json',
            'vehicle_types' => 'https://example.org/v3/vehicle_types.json',
        ], GbfsClient::extractFeedUrls($v3, 'de'));
    }

    public function testClientThrowsRegionNotFoundOn404(): void
    {
        $mock = new MockHandler([new Response(404, [], 'missing')]);
        $client = new GbfsClient(new Client(['handler' => HandlerStack::create($mock)]));

        try {
            $client->fetchJson('https://example.org/v2/unknown/gbfs.json');
            $this->fail('Expected GbfsRegionNotFoundException');
        } catch (GbfsRegionNotFoundException $exception) {
            $this->assertSame('https://example.org/v2/unknown/gbfs.json', $exception->url);
            $this->assertSame(404, $exception->getCode());
        }
    }

    public function testCatalogLookupResolvesRegionDiscoveryUrl(): void
    {
        $catalog = [
            'systems' => [
                ['url' => 'https://gbfs.example.org/v2/alpha/gbfs.json'],
                ['url' => 'https://gbfs.example.org/v2/rivertown/free_bike_status.json'],
            ],
        ];

        $this->assertSame(
            'https://gbfs.example.org/v2/alpha/gbfs.json',
            GbfsClient::findDiscoveryUrlInCatalog($catalog, ['alpha']),
        );
        $this->assertSame(
            'https://gbfs.example.org/v2/rivertown/gbfs.json',
            GbfsClient::findDiscoveryUrlInCatalog($catalog, ['rivertown']),
        );
        $this->assertNull(GbfsClient::findDiscoveryUrlInCatalog($catalog, ['missing']));
    }

    public function testSrcStationsBuildsSortedBboxFilteredGeoJson(): void
    {
        $client = self::mockClient([
            'https://gbfs.example.org/v2/city/gbfs.json' => self::jsonResponse([
                'data' => [
                    'en' => [
                        'feeds' => [
                            ['name' => 'system_information', 'url' => 'https://gbfs.example.org/v2/city/system.json'],
                            ['name' => 'station_information', 'url' => 'https://gbfs.example.org/v2/city/stations.json'],
                            ['name' => 'station_status', 'url' => 'https://gbfs.example.org/v2/city/status.json'],
                            ['name' => 'vehicle_types', 'url' => 'https://gbfs.example.org/v2/city/types.json'],
                        ],
                    ],
                ],
            ]),
            'https://gbfs.example.org/v2/city/system.json' => self::jsonResponse([
                'data' => [
                    'system_id' => 'citybike',
                    'name' => 'CityBike',
                    'operator' => 'Transit Co',
                    'license_id' => 'CC0-1.0',
                ],
            ]),
            'https://gbfs.example.org/v2/city/types.json' => self::jsonResponse([
                'data' => [
                    'vehicle_types' => [
                        ['vehicle_type_id' => 'bike-1', 'form_factor' => 'bicycle'],
                        ['vehicle_type_id' => 'cargo-1', 'form_factor' => 'cargo_bicycle'],
                    ],
                ],
            ]),
            'https://gbfs.example.org/v2/city/stations.json' => self::jsonResponse([
                'data' => [
                    'stations' => [
                        ['station_id' => '10', 'name' => 'Station 10', 'lon' => 10.52, 'lat' => 52.26, 'is_virtual_station' => false],
                        ['station_id' => '2', 'name' => 'Station 2', 'lon' => 10.53, 'lat' => 52.27],
                        ['station_id' => '99', 'name' => 'Outside', 'lon' => 12.0, 'lat' => 52.27],
                    ],
                ],
            ]),
            'https://gbfs.example.org/v2/city/status.json' => self::jsonResponse([
                'last_updated' => 1700000000,
                'data' => [
                    'stations' => [
                        [
                            'station_id' => '2',
                            'num_bikes_available' => 5,
                            'num_docks_available' => 3,
                            'is_installed' => 1,
                            'is_renting' => 1,
                            'is_returning' => 1,
                            'last_reported' => 1699999900,
                            'vehicle_types_available' => [
                                ['vehicle_type_id' => 'bike-1', 'count' => 4],
                                ['vehicle_type_id' => 'cargo-1', 'count' => 1],
                            ],
                        ],
                        [
                            'station_id' => '10',
                            'num_bikes_available' => 2,
                            'num_docks_available' => 8,
                            'is_installed' => true,
                            'is_renting' => true,
                            'is_returning' => true,
                        ],
                    ],
                ],
            ]),
        ]);

        $res = Pulp::start()
            ->pipe(PulpGbfs::srcStations('https://gbfs.example.org/v2/city/gbfs.json', 'stations.geojson', [
                'client' => $client,
                'bbox' => [10.4, 52.2, 10.6, 52.35],
                'source' => 'citybike',
                'formFactorLabels' => ['bicycle' => 'Bike', 'cargo_bicycle' => 'Cargo'],
            ]))
            ->run();

        $this->assertCount(1, $res);
        $this->assertSame('stations.geojson', $res[0]->fileName);

        $fc = $res[0]->content;
        $this->assertSame('FeatureCollection', $fc['type']);
        $this->assertCount(2, $fc['features']);
        $this->assertSame('Station 2', $fc['features'][0]['properties']['name'], 'natural sort puts Station 2 before Station 10');
        $this->assertSame('Station 10', $fc['features'][1]['properties']['name']);
        $this->assertSame(5, $fc['features'][0]['properties']['bikesAvailable']);
        $this->assertSame(5, $fc['features'][0]['properties']['vehiclesAvailable']);
        $this->assertSame('2023-11-14T22:13:20Z', $fc['features'][0]['properties']['sourceUpdatedAt']);
        $this->assertSame([
            ['vehicleTypeId' => 'bike-1', 'name' => 'Bike', 'count' => 4],
            ['vehicleTypeId' => 'cargo-1', 'name' => 'Cargo', 'count' => 1],
        ], $fc['features'][0]['properties']['vehicleTypesAvailable']);
        $this->assertTrue($fc['metadata']['regionFound']);
    }

    public function testSrcVehiclesSupportsGbfsV3LocalizedSchemaAndFilters(): void
    {
        $client = self::mockClient([
            'https://gbfs.example.org/v3/city/gbfs.json' => self::jsonResponse([
                'version' => '3.0',
                'data' => [
                    'feeds' => [
                        ['name' => 'system_information', 'url' => 'https://gbfs.example.org/v3/city/system.json'],
                        ['name' => 'vehicle_status', 'url' => 'https://gbfs.example.org/v3/city/vehicles.json'],
                        ['name' => 'vehicle_types', 'url' => 'https://gbfs.example.org/v3/city/types.json'],
                    ],
                ],
            ]),
            'https://gbfs.example.org/v3/city/system.json' => self::jsonResponse([
                'data' => [
                    'system_id' => 'scoot',
                    'name' => [['text' => 'Scoot DE', 'language' => 'de'], ['text' => 'Scoot EN', 'language' => 'en']],
                    'operator' => [['text' => 'Mobility GmbH', 'language' => 'de']],
                ],
            ]),
            'https://gbfs.example.org/v3/city/types.json' => self::jsonResponse([
                'data' => [
                    'vehicle_types' => [
                        ['vehicle_type_id' => 'sc1', 'form_factor' => 'scooter_standing'],
                    ],
                ],
            ]),
            'https://gbfs.example.org/v3/city/vehicles.json' => self::jsonResponse([
                'last_updated' => '2026-06-01T10:00:00Z',
                'data' => [
                    'vehicles' => [
                        ['vehicle_id' => 'v1', 'lon' => 10.52, 'lat' => 52.26, 'vehicle_type_id' => 'sc1', 'current_fuel_percent' => 0.85, 'current_range_meters' => 12000],
                        ['vehicle_id' => 'v2', 'lon' => 10.52, 'lat' => 52.26, 'vehicle_type_id' => 'sc1', 'is_disabled' => true],
                        ['vehicle_id' => 'v3', 'lon' => 10.52, 'lat' => 52.26, 'vehicle_type_id' => 'sc1', 'is_reserved' => true],
                        ['vehicle_id' => 'v4', 'lon' => 10.52, 'lat' => 52.26, 'vehicle_type_id' => 'sc1', 'station_id' => 'st-1'],
                    ],
                ],
            ]),
        ]);

        $res = Pulp::start()
            ->pipe(PulpGbfs::srcVehicles('https://gbfs.example.org/v3/city/gbfs.json', 'vehicles.geojson', [
                'client' => $client,
                'lang' => 'de',
                'source' => 'scoot',
            ]))
            ->run();

        $features = $res[0]->content['features'];
        $this->assertCount(1, $features, 'disabled, reserved, and docked vehicles excluded by default');
        $this->assertSame('scoot-vehicle-v1', $features[0]['id']);
        $this->assertSame('E-Scooter', $features[0]['properties']['name']);
        $this->assertSame('Scoot DE', $features[0]['properties']['systemName']);
        $this->assertSame(0.85, $features[0]['properties']['fuelPercent']);
        $this->assertSame('2026-06-01T10:00:00Z', $features[0]['properties']['sourceUpdatedAt']);
    }

    public function testSrcGbfsFallsBackToCatalogAndEmptyOn404(): void
    {
        $client = self::mockClient([
            'https://gbfs.example.org/v2/catalog.json' => self::jsonResponse([
                'systems' => [
                    ['url' => 'https://gbfs.example.org/v2/newslug/gbfs.json'],
                ],
            ]),
            'https://gbfs.example.org/v2/newslug/gbfs.json' => self::jsonResponse([
                'data' => [
                    'feeds' => [
                        ['name' => 'free_bike_status', 'url' => 'https://gbfs.example.org/v2/newslug/free.json'],
                    ],
                ],
            ]),
            'https://gbfs.example.org/v2/newslug/free.json' => self::jsonResponse([
                'data' => [
                    'bikes' => [
                        ['bike_id' => 'b1', 'lon' => 10.5, 'lat' => 52.2],
                    ],
                ],
            ]),
        ]);

        $res = Pulp::start()
            ->pipe(PulpGbfs::srcGbfs('https://gbfs.example.org/v2/oldslug/gbfs.json', 'shared.geojson', [
                'client' => $client,
                'catalogUrl' => 'https://gbfs.example.org/v2/catalog.json',
                'slugHints' => ['newslug'],
            ]))
            ->run();

        $this->assertCount(1, $res[0]->content['features']);
        $this->assertSame('https://gbfs.example.org/v2/newslug/gbfs.json', $res[0]->content['metadata']['discoveryUrl']);

        $emptyClient = self::mockClient([]);
        $emptyRes = Pulp::start()
            ->pipe(PulpGbfs::srcVehicles('https://gbfs.example.org/v2/gone/gbfs.json', 'gone.geojson', [
                'client' => $emptyClient,
                'emptyOnRegionNotFound' => true,
            ]))
            ->run();

        $this->assertSame([], $emptyRes[0]->content['features']);
        $this->assertFalse($emptyRes[0]->content['metadata']['regionFound']);
    }

    public function testLocalizedTextHandlesStringsAndArrays(): void
    {
        $this->assertSame('Plain', GbfsGeoJsonBuilder::localizedText('Plain', 'de'));
        $this->assertSame('Hallo', GbfsGeoJsonBuilder::localizedText([
            ['text' => 'Hello', 'language' => 'en'],
            ['text' => 'Hallo', 'language' => 'de-DE'],
        ], 'de'));
        $this->assertSame('Hello', GbfsGeoJsonBuilder::localizedText([
            ['text' => 'Hello', 'language' => 'en'],
        ], 'fr'));
    }
}
