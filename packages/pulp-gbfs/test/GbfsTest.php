<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGbfs;
use OpenMapsight\pulpgbfs\GbfsGeoJsonBuilder;
use OpenMapsight\PulpJSON;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class GbfsTest extends TestCase
{
    /** @var list<string> */
    private array $tmpDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        $this->tmpDirs = [];
    }

    public function testFeedUrlsReadsGbfsV2Languages(): void
    {
        $discovery = [
            'data' => [
                'en' => [
                    'feeds' => [
                        ['name' => 'station_information', 'url' => 'https://example.org/en/station_information.json'],
                    ],
                ],
                'de' => [
                    'feeds' => [
                        ['name' => 'station_status', 'url' => 'https://example.org/de/station_status.json'],
                        ['name' => 'station_information', 'url' => 'https://example.org/de/station_information.json'],
                        ['name' => 'system_pricing_plans', 'url' => 'https://example.org/de/system_pricing_plans.json'],
                    ],
                ],
            ],
        ];

        $this->assertSame([
            'station_information' => 'https://example.org/de/station_information.json',
            'station_status' => 'https://example.org/de/station_status.json',
        ], PulpGbfs::feedUrls($discovery, ['station_information', 'station_status', 'vehicle_types'], 'DE'), 'requested order, missing feeds left out');

        $this->assertSame([
            'station_information' => 'https://example.org/en/station_information.json',
        ], PulpGbfs::feedUrls($discovery, ['station_information', 'station_status'], 'fr'), 'unknown language falls back to the first');

        $this->assertSame([
            'station_information' => 'https://example.org/en/station_information.json',
        ], PulpGbfs::feedUrls($discovery, ['station_information']), 'no language picks the first');
    }

    public function testFeedUrlsReadsGbfsV3(): void
    {
        $discovery = [
            'version' => '3.0',
            'data' => [
                'feeds' => [
                    ['name' => 'vehicle_types', 'url' => 'https://example.org/v3/vehicle_types.json'],
                    ['name' => 'vehicle_status', 'url' => 'https://example.org/v3/vehicle_status.json'],
                ],
            ],
        ];

        $this->assertSame([
            'vehicle_status' => 'https://example.org/v3/vehicle_status.json',
            'vehicle_types' => 'https://example.org/v3/vehicle_types.json',
        ], PulpGbfs::feedUrls($discovery, ['vehicle_status', 'free_bike_status', 'vehicle_types'], 'de'));
    }

    public function testFeedUrlsRejectsDiscoveryWithoutFeeds(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GBFS discovery lists no feeds');

        PulpGbfs::feedUrls(['data' => ['en' => ['name' => 'not a feed list']]], ['station_information']);
    }

    public function testToGeoJSONBuildsSortedBboxFilteredStations(): void
    {
        $notes = new File('notes.txt');
        $notes->content = 'not a feed';

        $res = Pulp::start()
            ->pipe(PulpGbfs::toGeoJSON('stations.geojson', [
                'bbox' => [1.0, 1.0, 2.0, 2.0],
                'source' => 'citybike',
                'formFactorLabels' => ['bicycle' => 'Bike', 'cargo_bicycle' => 'Cargo'],
            ]))
            ->run([
                self::feed('system_information', self::systemInformation()),
                self::feed('vehicle_types', self::vehicleTypes()),
                self::feed('station_information', self::stationInformation()),
                self::feed('station_status', self::stationStatus()),
                $notes,
            ]);

        $this->assertCount(2, $res);
        $this->assertSame($notes, $res[0], 'other files pass through');
        $this->assertSame('stations.geojson', $res[1]->fileName);

        $fc = $res[1]->content;
        $this->assertSame('FeatureCollection', $fc['type']);
        $this->assertCount(2, $fc['features'], 'station outside the bbox left out');
        $this->assertSame('Station 2', $fc['features'][0]['properties']['name'], 'natural sort puts Station 2 before Station 10');
        $this->assertSame('Station 10', $fc['features'][1]['properties']['name']);
        $this->assertSame('citybike-station-2', $fc['features'][0]['id']);
        $this->assertSame([1.3, 1.2], $fc['features'][0]['geometry']['coordinates']);
        $this->assertSame(5, $fc['features'][0]['properties']['bikesAvailable']);
        $this->assertSame(5, $fc['features'][0]['properties']['vehiclesAvailable']);
        $this->assertSame(3, $fc['features'][0]['properties']['docksAvailable']);
        $this->assertSame('2023-11-14T22:13:20Z', $fc['features'][0]['properties']['sourceUpdatedAt']);
        $this->assertSame([
            ['vehicleTypeId' => 'bike-1', 'name' => 'Bike', 'count' => 4],
            ['vehicleTypeId' => 'cargo-1', 'name' => 'Cargo', 'count' => 1],
        ], $fc['features'][0]['properties']['vehicleTypesAvailable']);
        $this->assertSame('Example Transit', $fc['features'][0]['properties']['operator']);
        $this->assertSame('citybike', $fc['metadata']['source']);
        $this->assertSame('CityBike', $fc['metadata']['system']['name']);
    }

    public function testToGeoJSONBuildsGbfsV3VehiclesWithFilters(): void
    {
        $res = Pulp::start()
            ->pipe(PulpGbfs::toGeoJSON('vehicles.geojson', ['lang' => 'de', 'source' => 'scoot']))
            ->run([
                self::feed('system_information', [
                    'data' => [
                        'system_id' => 'scoot',
                        'name' => [['text' => 'Scoot DE', 'language' => 'de'], ['text' => 'Scoot EN', 'language' => 'en']],
                        'operator' => [['text' => 'Example Mobility', 'language' => 'de']],
                    ],
                ]),
                self::feed('vehicle_types', [
                    'data' => [
                        'vehicle_types' => [
                            ['vehicle_type_id' => 'sc1', 'form_factor' => 'scooter_standing'],
                        ],
                    ],
                ]),
                self::feed('vehicle_status', [
                    'last_updated' => '2026-06-01T10:00:00Z',
                    'data' => [
                        'vehicles' => [
                            ['vehicle_id' => 'v1', 'lon' => 1.2, 'lat' => 1.1, 'vehicle_type_id' => 'sc1', 'current_fuel_percent' => 0.85, 'current_range_meters' => 12000],
                            ['vehicle_id' => 'v2', 'lon' => 1.2, 'lat' => 1.1, 'vehicle_type_id' => 'sc1', 'is_disabled' => true],
                            ['vehicle_id' => 'v3', 'lon' => 1.2, 'lat' => 1.1, 'vehicle_type_id' => 'sc1', 'is_reserved' => true],
                            ['vehicle_id' => 'v4', 'lon' => 1.2, 'lat' => 1.1, 'vehicle_type_id' => 'sc1', 'station_id' => 'st-1'],
                        ],
                    ],
                ]),
            ]);

        $this->assertCount(1, $res);
        $features = $res[0]->content['features'];
        $this->assertCount(1, $features, 'disabled, reserved and docked vehicles left out by default');
        $this->assertSame('scoot-vehicle-v1', $features[0]['id']);
        $this->assertSame('vehicle', $features[0]['properties']['kind']);
        $this->assertSame('E-Scooter', $features[0]['properties']['name']);
        $this->assertSame('Scoot DE', $features[0]['properties']['systemName']);
        $this->assertSame(0.85, $features[0]['properties']['fuelPercent']);
        $this->assertSame('2026-06-01T10:00:00Z', $features[0]['properties']['sourceUpdatedAt']);
    }

    public function testToGeoJSONPutsStationsBeforeGbfsV2FreeBikes(): void
    {
        $res = Pulp::start()
            ->pipe(PulpGbfs::toGeoJSON())
            ->run([
                self::feed('free_bike_status', [
                    'data' => [
                        'bikes' => [
                            ['bike_id' => 'b1', 'lon' => 1.5, 'lat' => 1.5],
                        ],
                    ],
                ]),
                self::feed('station_information', self::stationInformation()),
            ]);

        $this->assertSame('gbfs.geojson', $res[0]->fileName);
        $this->assertSame(
            ['station', 'station', 'station', 'vehicle'],
            array_map(static fn(array $feature): string => $feature['properties']['kind'], $res[0]->content['features']),
        );
        $this->assertSame('gbfs-vehicle-b1', $res[0]->content['features'][3]['id']);
    }

    public function testToGeoJSONRequiresDecodedFeeds(): void
    {
        $file = new File('station_information.json');
        $file->content = '{"data":{"stations":[]}}';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/"station_information\.json"\. Decode it with PulpJSON::decodeJSON\(\) first\.$/');

        Pulp::start()->pipe(PulpGbfs::toGeoJSON())->run($file);
    }

    public function testToGeoJSONRejectsTheSameFeedTwice(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('toGeoJSON() got the station_information feed twice');

        Pulp::start()->pipe(PulpGbfs::toGeoJSON())->run([
            self::feed('station_information', self::stationInformation()),
            self::feed('a/station_information', self::stationInformation()),
        ]);
    }

    public function testReadmeDiscoveryPipeline(): void
    {
        $discoveryUrl = 'https://gbfs.example.org/v2/citybike/gbfs.json';
        $out = $this->tmpDir();
        $http = ['client' => self::mockClient([
            $discoveryUrl => self::discoveryV2('https://gbfs.example.org/v2/citybike'),
            'https://gbfs.example.org/v2/citybike/system_information.json' => self::systemInformation(),
            'https://gbfs.example.org/v2/citybike/station_information.json' => self::stationInformation(),
            'https://gbfs.example.org/v2/citybike/station_status.json' => self::stationStatus(),
        ])];

        Pulp::start()
            ->pipe(Pulp::srcHttp('GET', $discoveryUrl, [], 'gbfs.json', $http))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(Pulp::each(function (File $gbfs) use ($http): Pulp {
                $feeds = Pulp::start();
                $names = ['system_information', 'station_information', 'station_status'];
                foreach (PulpGbfs::feedUrls($gbfs->content, $names, 'en') as $name => $url) {
                    $feeds->pipe(Pulp::srcHttp('GET', $url, [], $name . '.json', $http));
                }

                return $feeds;
            }))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(PulpGbfs::toGeoJSON('stations.geojson', ['source' => 'citybike']))
            ->pipe(PulpJSON::encodeJSON())
            ->pipe(Pulp::dest($out))
            ->run();

        $this->assertSame(['stations.geojson'], self::fileNames($out));
        $fc = self::readJson($out . '/stations.geojson');
        $this->assertCount(3, $fc['features']);
        $this->assertSame('citybike-station-2', $fc['features'][0]['id']);
        $this->assertSame(5, $fc['features'][0]['properties']['vehiclesAvailable']);
        $this->assertSame('CityBike', $fc['features'][0]['properties']['systemName']);
    }

    public function testReadmeKnownFeedUrlsPipeline(): void
    {
        $out = $this->tmpDir();
        $http = ['client' => self::mockClient([
            'https://gbfs.example.org/v3/citybike/station_information.json' => self::stationInformation(),
            'https://gbfs.example.org/v3/citybike/station_status.json' => self::stationStatus(),
        ])];

        Pulp::start()
            ->pipe(Pulp::srcHttp('GET', 'https://gbfs.example.org/v3/citybike/station_information.json', [], 'station_information.json', $http))
            ->pipe(Pulp::srcHttp('GET', 'https://gbfs.example.org/v3/citybike/station_status.json', [], 'station_status.json', $http))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(PulpGbfs::toGeoJSON('stations.geojson'))
            ->pipe(PulpJSON::encodeJSON())
            ->pipe(Pulp::dest($out))
            ->run();

        $fc = self::readJson($out . '/stations.geojson');
        $this->assertCount(3, $fc['features']);
        $this->assertSame(5, $fc['features'][0]['properties']['vehiclesAvailable'], 'station_status joined, so both srcHttp files arrived');
    }

    public function testReadmeRetiredSystemPipelineWritesAnEmptyCollection(): void
    {
        $discoveryUrl = 'https://gbfs.example.org/v2/retired/gbfs.json';
        $out = $this->tmpDir();
        $http = ['client' => self::mockClient([])];

        Pulp::start()
            ->pipe(Pulp::srcHttp('GET', $discoveryUrl, ['http_errors' => false], 'gbfs.json', $http + ['successStatuses' => [200, 404]]))
            ->pipe(Pulp::filter(fn(File $file): bool => $file->httpStatus === 200))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(Pulp::each(function (File $gbfs) use ($http): Pulp {
                $feeds = Pulp::start();
                $names = ['system_information', 'station_information', 'station_status'];
                foreach (PulpGbfs::feedUrls($gbfs->content, $names, 'en') as $name => $url) {
                    $feeds->pipe(Pulp::srcHttp('GET', $url, [], $name . '.json', $http));
                }

                return $feeds;
            }))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(PulpGbfs::toGeoJSON('stations.geojson', ['source' => 'citybike']))
            ->pipe(PulpJSON::encodeJSON())
            ->pipe(Pulp::dest($out))
            ->run();

        $fc = self::readJson($out . '/stations.geojson');
        $this->assertSame('FeatureCollection', $fc['type']);
        $this->assertSame([], $fc['features']);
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

    /**
     * Guzzle client that answers up to `count($routes)` requests: a listed URL with its
     * JSON, any other URL with HTTP 404.
     *
     * @param array<string, array<string, mixed>> $routes
     */
    private static function mockClient(array $routes): Client
    {
        $route = static function (RequestInterface $request) use ($routes): Response {
            $url = (string) $request->getUri();
            if (!isset($routes[$url])) {
                return new Response(404, [], 'Not Found');
            }

            return new Response(200, ['Content-Type' => 'application/json'], json_encode($routes[$url], JSON_THROW_ON_ERROR));
        };

        return new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, max(1, count($routes)), $route)))]);
    }

    /**
     * @param array<string, mixed> $content
     */
    private static function feed(string $name, array $content): File
    {
        $file = new File($name . '.json');
        $file->content = $content;

        return $file;
    }

    /**
     * @return array<string, mixed>
     */
    private static function discoveryV2(string $base): array
    {
        return [
            'last_updated' => 1700000000,
            'data' => [
                'en' => [
                    'feeds' => [
                        ['name' => 'system_information', 'url' => $base . '/system_information.json'],
                        ['name' => 'vehicle_types', 'url' => $base . '/vehicle_types.json'],
                        ['name' => 'station_information', 'url' => $base . '/station_information.json'],
                        ['name' => 'station_status', 'url' => $base . '/station_status.json'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function systemInformation(): array
    {
        return [
            'data' => [
                'system_id' => 'citybike',
                'name' => 'CityBike',
                'operator' => 'Example Transit',
                'license_id' => 'CC0-1.0',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function vehicleTypes(): array
    {
        return [
            'data' => [
                'vehicle_types' => [
                    ['vehicle_type_id' => 'bike-1', 'form_factor' => 'bicycle'],
                    ['vehicle_type_id' => 'cargo-1', 'form_factor' => 'cargo_bicycle'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function stationInformation(): array
    {
        return [
            'data' => [
                'stations' => [
                    ['station_id' => '10', 'name' => 'Station 10', 'lon' => 1.2, 'lat' => 1.1, 'is_virtual_station' => false],
                    ['station_id' => '2', 'name' => 'Station 2', 'lon' => 1.3, 'lat' => 1.2],
                    ['station_id' => '99', 'name' => 'Station 99', 'lon' => 5.0, 'lat' => 1.2],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function stationStatus(): array
    {
        return [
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
        ];
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/pulp-gbfs-test-' . uniqid('', true);
        mkdir($dir);
        $this->tmpDirs[] = $dir;

        return $dir;
    }

    /**
     * @return list<string>
     */
    private static function fileNames(string $dir): array
    {
        return array_map('basename', glob($dir . '/*') ?: []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readJson(string $path): array
    {
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
}
