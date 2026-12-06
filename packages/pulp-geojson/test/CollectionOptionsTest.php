<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use PHPUnit\Framework\TestCase;

/**
 * Options that give feature callbacks and merged/split outputs access to collection members.
 */
class CollectionOptionsTest extends TestCase
{
    private static function file(string $name, string $timestamp, array $ids, bool $withCrs = false): File
    {
        $content = [
            'type' => 'FeatureCollection',
            'buildTimestamp' => $timestamp,
            'generator' => 'example',
            'features' => array_map(static fn(string $id): array => [
                'type' => 'Feature',
                'id' => $id,
                'geometry' => ['type' => 'Point', 'coordinates' => [1.0, 2.0]],
                'properties' => ['id' => $id, 'group' => substr($id, 0, 1)],
            ], $ids),
        ];

        if ($withCrs) {
            $content['crs'] = ['type' => 'name', 'properties' => ['name' => 'EPSG:4326']];
        }

        $file = new File($name);
        $file->content = $content;

        return $file;
    }

    public function testMergeKeepsSourceMembers(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src([
                self::file('current.geojson', '2026-01-01T10:00:00+00:00', ['a1', 'a2']),
                self::file('upcoming.geojson', '2026-01-01T10:00:05+00:00', ['b1']),
            ]))
            ->pipe(PulpGeoJSON::merge('all.geojson', [
                'includeSourceInformation' => true,
                'sourceMembers' => ['buildTimestamp', 'missing'],
            ]))
            ->run();

        $this->assertCount(1, $res);
        $content = $res[0]->content;
        $this->assertSame([
            ['fileName' => 'current.geojson', 'features' => 2, 'buildTimestamp' => '2026-01-01T10:00:00+00:00'],
            ['fileName' => 'upcoming.geojson', 'features' => 1, 'buildTimestamp' => '2026-01-01T10:00:05+00:00'],
        ], $content['sources']);
        $this->assertSame('upcoming.geojson', $content['features'][2]['properties']['source']);
        $this->assertArrayNotHasKey('generator', $content);
    }

    public function testMergeWithoutSourceMembersHasNoSources(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('current.geojson', '2026-01-01T10:00:00+00:00', ['a1'])))
            ->pipe(PulpGeoJSON::merge('all.geojson'))
            ->run();

        $this->assertArrayNotHasKey('sources', $res[0]->content);
    }

    public function testMapWithFile(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src([
                self::file('current.geojson', '2026-01-01T10:00:00+00:00', ['a1']),
                self::file('upcoming.geojson', '2026-01-02T10:00:00+00:00', ['b1']),
            ]))
            ->pipe(PulpGeoJSON::map(static function (array $feature, File $file): array {
                $feature['properties']['reference'] = $file->content['buildTimestamp'];
                $feature['properties']['set'] = $file->fileName;

                return $feature;
            }, ['withFile' => true]))
            ->run();

        $this->assertSame('2026-01-01T10:00:00+00:00', $res[0]->content['features'][0]['properties']['reference']);
        $this->assertSame('upcoming.geojson', $res[1]->content['features'][0]['properties']['set']);
        $this->assertSame('2026-01-02T10:00:00+00:00', $res[1]->content['features'][0]['properties']['reference']);
    }

    public function testMapWithoutFileKeepsSingleArgumentCallbacks(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('current.geojson', '2026-01-01T10:00:00+00:00', ['a1'])))
            ->pipe(PulpGeoJSON::map(static function (array $feature): array {
                $feature['properties']['args'] = func_num_args();

                return $feature;
            }))
            ->run();

        $this->assertSame(1, $res[0]->content['features'][0]['properties']['args']);
    }

    public function testFilterWithFile(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src([
                self::file('keep.geojson', '2026-01-01T10:00:00+00:00', ['a1', 'a2']),
                self::file('drop.geojson', '2026-01-01T10:00:00+00:00', ['b1']),
            ]))
            ->pipe(PulpGeoJSON::filter(
                static fn(array $feature, File $file): bool => $file->fileName === 'keep.geojson',
                ['withFile' => true]
            ))
            ->run();

        $this->assertCount(2, $res[0]->content['features']);
        $this->assertCount(0, $res[1]->content['features']);
    }

    public function testSplitEnsuresNamedFiles(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('all.geojson', '2026-01-01T10:00:00+00:00', ['a1', 'b1', 'c1'], true)))
            ->pipe(PulpGeoJSON::split(
                static fn(array $feature): ?array => $feature['properties']['group'] === 'c'
                    ? null
                    : ['all-areas.geojson', 'area-' . $feature['properties']['group'] . '.geojson'],
                ['ensure' => ['area-a.geojson', 'area-z.geojson']]
            ))
            ->run();

        $byName = [];
        foreach ($res as $file) {
            $byName[$file->fileName] = $file->content;
        }

        $this->assertSame(['all-areas.geojson', 'area-a.geojson', 'area-b.geojson', 'area-z.geojson'], array_keys($byName));
        $this->assertCount(2, $byName['all-areas.geojson']['features']);
        $this->assertCount(1, $byName['area-a.geojson']['features']);
        $this->assertSame([], $byName['area-z.geojson']['features']);
        $this->assertSame('EPSG:4326', $byName['area-z.geojson']['crs']['properties']['name']);
    }

    public function testSplitKeepsNamedMembers(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('all.geojson', '2026-01-01T10:00:00+00:00', ['a1', 'b1'], true)))
            ->pipe(PulpGeoJSON::split(
                static fn(array $feature): string => 'area-' . $feature['properties']['group'] . '.geojson',
                ['ensure' => ['area-z.geojson'], 'members' => ['buildTimestamp', 'missing']]
            ))
            ->run();

        $this->assertCount(3, $res);
        foreach ($res as $file) {
            $this->assertSame('2026-01-01T10:00:00+00:00', $file->content['buildTimestamp'], $file->fileName);
            $this->assertArrayNotHasKey('missing', $file->content);
            $this->assertSame('FeatureCollection', $file->content['type']);
        }
    }

    public function testSplitDropsOtherMembersByDefault(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('all.geojson', '2026-01-01T10:00:00+00:00', ['a1'], true)))
            ->pipe(PulpGeoJSON::split(static fn(array $feature): string => 'out.geojson'))
            ->run();

        $this->assertArrayNotHasKey('buildTimestamp', $res[0]->content);
    }

    public function testSplitWithoutCrsAndWithoutInput(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::file('all.geojson', '2026-01-01T10:00:00+00:00', ['a1'])))
            ->pipe(PulpGeoJSON::split(static fn(): string => 'out.geojson'))
            ->run();

        $this->assertCount(1, $res);
        $this->assertArrayNotHasKey('crs', $res[0]->content);

        $res = Pulp::start()
            ->pipe(PulpGeoJSON::split(static fn(): string => 'out.geojson', ['ensure' => ['empty.geojson']]))
            ->run([]);

        $this->assertCount(1, $res);
        $this->assertSame('empty.geojson', $res[0]->fileName);
        $this->assertSame(['type' => 'FeatureCollection', 'features' => []], $res[0]->content);
    }
}
