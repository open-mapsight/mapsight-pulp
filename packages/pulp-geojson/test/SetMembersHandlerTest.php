<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SetMembersHandlerTest extends TestCase
{
    private static function collection(): File
    {
        $file = new File('items.geojson');
        $file->content = [
            'type' => 'FeatureCollection',
            'buildTimestamp' => '2026-01-02T03:04:05+00:00',
            'obsolete' => true,
            'features' => [
                ['type' => 'Feature', 'id' => 'a', 'geometry' => null, 'properties' => ['id' => 'a']],
            ],
        ];

        return $file;
    }

    public function testArrayMembers(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::collection()))
            ->pipe(PulpGeoJSON::setMembers([
                'attribution' => ['Example data'],
                'obsolete' => null,
            ]))
            ->run();

        $content = $res[0]->content;
        $this->assertSame(['Example data'], $content['attribution']);
        $this->assertArrayNotHasKey('obsolete', $content);
        $this->assertSame('2026-01-02T03:04:05+00:00', $content['buildTimestamp']);
        $this->assertCount(1, $content['features']);
    }

    public function testCallableMembersSeeCollectionAndFile(): void
    {
        $res = Pulp::start()
            ->pipe(Pulp::src(self::collection()))
            ->pipe(PulpGeoJSON::setMembers(static fn(array $collection, File $file): array => [
                'build' => [
                    'source' => $file->fileName,
                    'referenceTimestamp' => $collection['buildTimestamp'],
                    'features' => count($collection['features']),
                ],
            ]))
            ->run();

        $this->assertSame([
            'source' => 'items.geojson',
            'referenceTimestamp' => '2026-01-02T03:04:05+00:00',
            'features' => 1,
        ], $res[0]->content['build']);
    }

    public function testReservedMembersThrow(): void
    {
        $this->expectException(RuntimeException::class);

        Pulp::start()
            ->pipe(Pulp::src(self::collection()))
            ->pipe(PulpGeoJSON::setMembers(['features' => []]))
            ->run();
    }
}
