<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpJSON;
use OpenMapsight\PulpMapsight;
use OpenMapsight\pulpmapsight\FeatureSources;
use PHPUnit\Framework\TestCase;

final class PulpMapsightTest extends TestCase
{
    private static function file(string $fileName, mixed $content): File
    {
        $file = new File($fileName);
        $file->content = $content;

        return $file;
    }

    /**
     * @return array<string, mixed>
     */
    private static function layer(string $featureSourceId, string $title): array
    {
        return [
            'type' => 'VectorLayer',
            'options' => ['source' => ['type' => 'VectorFeatureSource', 'options' => ['featureSourceId' => $featureSourceId]]],
            'metaData' => ['title' => $title],
        ];
    }

    public function testEmitsOneFilePerSourcePathOfAConfig(): void
    {
        $config = [
            'featureSources' => [
                'charging' => ['type' => 'xhr-json', 'url' => '/feeds/charging.geojson'],
                'chargingFast' => ['type' => 'xhr-json', 'url' => 'https://www.example.org/feeds/charging.geojson'],
                'parks' => ['type' => 'xhr-json', 'url' => 'https://www.example.org/cms/parks.geojson?v=1'],
                'external' => ['type' => 'xhr-json', 'url' => 'https://other.example.net/ext.geojson'],
                'script' => ['type' => 'xhr-json', 'url' => 'javascript:alert(1)'],
                'drawn' => ['type' => 'noop'],
            ],
            'map' => [
                'layers' => [
                    'base' => ['type' => 'TileLayer', 'metaData' => ['title' => 'Base map']],
                    'charging' => self::layer('charging', 'Charging Stations'),
                    'fast' => self::layer('chargingFast', 'Fast Chargers'),
                    'parks' => self::layer('parks', '  Parks  '),
                    'parksLabels' => self::layer('parks', 'Parks'),
                ],
            ],
        ];

        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('config.json', json_encode($config, JSON_THROW_ON_ERROR))))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(PulpMapsight::configFeatureSources('https://www.example.org/', [
                'localPaths' => ['/feeds' => '/var/data/feeds'],
            ]))
            ->run();

        $this->assertSame(['/feeds/charging.geojson', '/cms/parks.geojson?v=1'], array_map(static fn(File $f): string => $f->fileName, $res));
        $this->assertSame([
            'url' => 'https://www.example.org/feeds/charging.geojson',
            'path' => '/feeds/charging.geojson',
            'featureSourceIds' => ['charging', 'chargingFast'],
            'titles' => ['Charging Stations', 'Fast Chargers'],
            'file' => '/var/data/feeds/charging.geojson',
        ], $res[0]->content);
        $this->assertSame([
            'url' => 'https://www.example.org/cms/parks.geojson?v=1',
            'path' => '/cms/parks.geojson?v=1',
            'featureSourceIds' => ['parks'],
            'titles' => ['Parks'],
            'file' => null,
        ], $res[1]->content);
    }

    public function testGroupsOnlyMatchingOriginsAndResolvesRelativePaths(): void
    {
        $config = ['featureSources' => [
            'plain' => ['url' => 'feeds/parks.geojson?v=1#map'],
            'dot' => ['url' => './feeds/parks.geojson?v=1'],
            'parent' => ['url' => 'tmp/../feeds/parks.geojson?v=1'],
            'default' => ['url' => 'https://WWW.example.org:443/feeds/parks.geojson?v=1'],
            'http' => ['url' => 'http://www.example.org/feeds/parks.geojson?v=1'],
            'port' => ['url' => 'https://www.example.org:8443/feeds/parks.geojson?v=1'],
            'network' => ['url' => '//www.example.org:8443/feeds/parks.geojson?v=1'],
        ]];
        $files = Pulp::start()
            ->pipe(Pulp::src(self::file('config.json', $config)))
            ->pipe(PulpMapsight::configFeatureSources('https://www.example.org'))
            ->run();

        self::assertCount(1, $files);
        self::assertSame('https://www.example.org/feeds/parks.geojson?v=1', $files[0]->content['url']);
        self::assertSame(['plain', 'dot', 'parent', 'default'], $files[0]->content['featureSourceIds']);
    }

    public function testNonDefaultOriginPortIsRequiredAndPreserved(): void
    {
        $config = ['featureSources' => [
            'matching' => ['url' => '//example.org:8443/parks'],
            'default' => ['url' => 'https://example.org/parks'],
        ]];
        $files = Pulp::start()
            ->pipe(Pulp::src(self::file('config.json', $config)))
            ->pipe(PulpMapsight::configFeatureSources('https://example.org:8443'))
            ->run();

        self::assertCount(1, $files);
        self::assertSame('https://example.org:8443/parks', $files[0]->content['url']);
        self::assertSame(['matching'], $files[0]->content['featureSourceIds']);
    }

    public function testMergesConfigsFromWrapperDocumentsAndFiltersTypes(): void
    {
        $page = static fn(array $configs): array => ['sections' => array_map(
            static fn(array $config): array => ['type' => 'map', 'config' => $config],
            $configs,
        )];

        $res = Pulp::start()
            ->pipe(Pulp::src([
                self::file('stops.json', $page([[
                    'featureSources' => [
                        'stops' => ['type' => 'xhr-json', 'url' => '/feeds/stops.geojson'],
                        'vector' => ['type' => 'mvt', 'url' => '/tiles/{z}/{x}/{y}.pbf'],
                    ],
                    'map' => ['layers' => ['stops' => self::layer('stops', 'Transit Stops')]],
                ]])),
                self::file('trams.json', $page([[
                    'featureSources' => ['trams' => ['type' => 'xhr-json', 'url' => '/feeds/stops.geojson']],
                    'map' => ['layers' => ['trams' => self::layer('trams', 'Bus & Tram Stops')]],
                ]])),
                self::file('empty.json', ['sections' => []]),
            ]))
            ->pipe(PulpMapsight::configFeatureSources('https://www.example.org', [
                'types' => ['xhr-json'],
                'extractConfigs' => static fn(array $data): array => array_column($data['sections'], 'config'),
            ]))
            ->run();

        $this->assertCount(1, $res);
        $this->assertSame('/feeds/stops.geojson', $res[0]->fileName);
        $this->assertSame(['stops', 'trams'], $res[0]->content['featureSourceIds']);
        $this->assertSame(['Transit Stops', 'Bus & Tram Stops'], $res[0]->content['titles']);
        $this->assertArrayNotHasKey('file', $res[0]->content);
    }

    public function testConfigsWithoutSourcesEmitNothing(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('config.json', ['map' => ['layers' => []]])))
            ->pipe(PulpMapsight::configFeatureSources('https://www.example.org'))
            ->run();

        $this->assertSame([], $res);
    }

    public function testResolveLocalPathRejectsTraversalAndHiddenSegments(): void
    {
        $map = ['/feeds' => '/srv/feeds'];

        $this->assertSame('/srv/feeds/parks.geojson', FeatureSources::resolveLocalPath('/feeds/parks.geojson?v=2', $map));
        $this->assertSame('/srv/feeds/sub/parks.geojson', FeatureSources::resolveLocalPath('/feeds/sub/parks.geojson', $map));
        $this->assertNull(FeatureSources::resolveLocalPath('/feeds/../secret.json', $map));
        $this->assertNull(FeatureSources::resolveLocalPath('/feeds/.env', $map));
        $this->assertNull(FeatureSources::resolveLocalPath('/other/parks.geojson', $map));
    }

    public function testTheOriginNeedsAHost(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has no host');

        Pulp::start()
            ->pipe(Pulp::src(self::file('config.json', [])))
            ->pipe(PulpMapsight::configFeatureSources('/relative'))
            ->run();
    }

    public function testRequiresDecodedJson(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PulpJSON::decodeJSON()');

        Pulp::start()
            ->pipe(Pulp::src(self::file('config.json', '{"featureSources": {}}')))
            ->pipe(PulpMapsight::configFeatureSources('https://www.example.org'))
            ->run();
    }
}
