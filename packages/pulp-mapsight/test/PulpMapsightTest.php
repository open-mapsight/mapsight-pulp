<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpJSON;
use OpenMapsight\PulpMapsight;
use OpenMapsight\pulpmapsight\FeatureSources;
use PHPUnit\Framework\TestCase;

class PulpMapsightTest extends TestCase
{
    private static function page(string $fileName, mixed $content): File
    {
        $file = new File($fileName);
        $file->content = $content;

        return $file;
    }

    public function testEmitsOneFilePerSourceOnTheOrigin(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::page('plan.html', (string) file_get_contents(__DIR__ . '/fixtures/page.html'))))
            ->pipe(PulpMapsight::featureSources('http://www.example.org/'))
            ->run();

        $this->assertSame(['/geojson/museen.geojson', '/leben/parks.php?sp:out=geoJSON&v=2'], array_map(static fn(File $f): string => $f->fileName, $res));
        $this->assertSame([
            'url' => 'http://www.example.org/geojson/museen.geojson',
            'path' => '/geojson/museen.geojson',
            'featureSourceIds' => ['museen', 'museumsAgain'],
            'titles' => ['Museen', 'Kultur', 'Theater'],
        ], $res[0]->content);
        $this->assertSame([], $res[1]->content['titles'], 'empty titles are left out');
    }

    public function testMergesPagesAndReadsOtherAttributesAndTypes(): void
    {
        $state = htmlspecialchars((string) json_encode([
            'featureSources' => ['stops' => ['type' => 'geojson-url', 'url' => '/stops.geojson']],
            'map' => ['layers' => [['metaData' => ['title' => 'Haltestellen'], 'options' => ['source' => ['options' => ['featureSourceId' => 'stops']]]]]],
        ]), ENT_QUOTES);

        $res = Pulp::start()
            ->pipe(Pulp::src([
                self::page('a.html', '<div data-state="' . $state . '"></div>'),
                self::page('b.html', '<div data-state="' . $state . '"></div><p>no map</p>'),
            ]))
            ->pipe(PulpMapsight::featureSources('https://www.example.org', ['attribute' => 'data-state', 'types' => ['geojson-']]))
            ->run();

        $this->assertCount(1, $res);
        $this->assertSame(['stops'], $res[0]->content['featureSourceIds']);
        $this->assertSame(['Haltestellen'], $res[0]->content['titles']);
    }

    public function testPagesWithoutSourcesEmitNothing(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::page('empty.html', '<div data-dehydrated-state="not json"></div>')))
            ->pipe(PulpMapsight::featureSources('https://www.example.org'))
            ->run();

        $this->assertSame([], $res);
    }

    public function testTheOriginNeedsAHost(): void
    {
        $this->expectException(RuntimeException::class);

        Pulp::start()
            ->pipe(Pulp::src(self::page('a.html', '')))
            ->pipe(PulpMapsight::featureSources('/relative'))
            ->run();
    }

    public function testFromStateParsesSingleDecodedState(): void
    {
        $found = FeatureSources::fromState([
            'featureSources' => [
                'parks' => ['type' => 'xhr-json', 'url' => '/data/parks.geojson'],
                'ext' => ['type' => 'xhr-json', 'url' => 'https://other.example.net/data.geojson'],
            ],
            'map' => [
                'layers' => [
                    ['metaData' => ['title' => 'Parks'], 'options' => ['source' => ['options' => ['featureSourceId' => 'parks']]]],
                ],
            ],
        ], 'www.example.org');

        $this->assertSame([
            '/data/parks.geojson' => [
                'featureSourceIds' => ['parks'],
                'titles' => ['Parks'],
            ],
        ], $found);
    }

    public function testProjectFeatureSourcesParsesDirectProjectJsonAndUrlBases(): void
    {
        $project = [
            'featureSources' => [
                'charging' => ['urlBase' => 'feeds', 'url' => '/charging.geojson'],
                'parks' => ['url' => 'https://www.example.org/cms/parks.geojson?v=1'],
                'duplicate' => ['urlBase' => 'feeds', 'url' => 'charging.geojson'],
                'external' => ['url' => 'https://other.example.net/ext.geojson'],
                'javascript' => ['url' => 'javascript:alert(1)'],
            ],
            'layers' => [
                'charging' => ['title' => 'Charging Stations'],
                'duplicate' => ['metaData' => ['title' => 'EV Chargers']],
                'parks' => ['title' => '  Parks  '],
            ],
        ];

        $res = Pulp::start()
            ->pipe(Pulp::src([
                self::page('project.json', json_encode($project, JSON_THROW_ON_ERROR)),
            ]))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(PulpMapsight::projectFeatureSources('https://www.example.org/', [
                'urlBases' => ['feeds' => '/feeds'],
                'localPaths' => ['/feeds' => '/var/data/feeds'],
            ]))
            ->run();

        $this->assertSame(['/feeds/charging.geojson', '/cms/parks.geojson?v=1'], array_map(static fn(File $f): string => $f->fileName, $res));
        $this->assertSame([
            'url' => 'https://www.example.org/feeds/charging.geojson',
            'path' => '/feeds/charging.geojson',
            'featureSourceIds' => ['charging', 'duplicate'],
            'titles' => ['Charging Stations', 'EV Chargers'],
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

    public function testProjectFeatureSourcesSupportsCustomExtractorAndTypeFilter(): void
    {
        $cmsDoc = [
            'sections' => [
                ['type' => 'text', 'body' => 'hello'],
                [
                    'type' => 'map.project',
                    'project' => [
                        'featureSources' => [
                            'stops' => ['type' => 'xhr-json', 'url' => '/feeds/stops.geojson'],
                            'vector' => ['type' => 'mvt', 'url' => '/tiles/{z}/{x}/{y}.pbf'],
                        ],
                        'layers' => [
                            'stops' => ['title' => 'Transit Stops'],
                            'vector' => ['title' => 'Base Map'],
                        ],
                    ],
                ],
                [
                    'type' => 'map.project',
                    'project' => json_encode([
                        'featureSources' => [
                            'stops2' => ['type' => 'xhr-json', 'url' => '/feeds/stops.geojson'],
                        ],
                        'layers' => [
                            'stops2' => ['title' => 'Bus & Tram Stops'],
                        ],
                    ], JSON_THROW_ON_ERROR),
                ],
            ],
        ];

        $res = Pulp::start()
            ->pipe(Pulp::src(self::page('cms.json', $cmsDoc)))
            ->pipe(PulpMapsight::projectFeatureSources('https://www.example.org', [
                'types' => ['xhr-json'],
                'extractProjects' => static function (mixed $data): array {
                    $out = [];
                    foreach (is_array($data['sections'] ?? null) ? $data['sections'] : [] as $section) {
                        if (($section['type'] ?? null) !== 'map.project') {
                            continue;
                        }
                        $project = $section['project'] ?? null;
                        $project = is_string($project) ? json_decode($project, true) : $project;
                        if (is_array($project)) {
                            $out[] = $project;
                        }
                    }

                    return $out;
                },
            ]))
            ->run();

        $this->assertCount(1, $res);
        $this->assertSame('/feeds/stops.geojson', $res[0]->fileName);
        $this->assertSame(['stops', 'stops2'], $res[0]->content['featureSourceIds']);
        $this->assertSame(['Transit Stops', 'Bus & Tram Stops'], $res[0]->content['titles']);
        $this->assertArrayNotHasKey('file', $res[0]->content);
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

    public function testProjectFeatureSourcesRequiresOriginHost(): void
    {
        $this->expectException(RuntimeException::class);

        Pulp::start()
            ->pipe(Pulp::src(self::page('project.json', [])))
            ->pipe(PulpMapsight::projectFeatureSources('/relative'))
            ->run();
    }

    public function testProjectFeatureSourcesRequiresDecodedJson(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PulpJSON::decodeJSON()');

        Pulp::start()
            ->pipe(Pulp::src(self::page('project.json', '{"featureSources": {}}')))
            ->pipe(PulpMapsight::projectFeatureSources('https://www.example.org'))
            ->run();
    }
}
