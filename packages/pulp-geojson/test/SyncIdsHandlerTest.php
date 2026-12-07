<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\pulpgeojson\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SyncIdsHandlerTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'feature id only' => [['id' => 'a', 'properties' => []], 'a', 'a'],
            'property id only' => [['properties' => ['id' => 'b']], 'b', 'b'],
            'integer feature id' => [['id' => 7, 'properties' => []], '7', '7'],
            'integer property id' => [['properties' => ['id' => 8]], '8', '8'],
            'same id as integer and string' => [['id' => 12, 'properties' => ['id' => '12']], '12', '12'],
            'same string ids' => [['id' => 'c', 'properties' => ['id' => 'c']], 'c', 'c'],
            'missing properties member' => [['id' => 'd'], 'd', 'd'],
            'empty string counts as missing' => [['id' => '', 'properties' => ['id' => 'e']], 'e', 'e'],
            'different ids stay' => [['id' => 'f', 'properties' => ['id' => 9]], 'f', 9],
        ];
    }

    #[DataProvider('cases')]
    public function testSyncFeatureIds(array $feature, mixed $expectedFeatureId, mixed $expectedPropertyId): void
    {
        $result = Utils::syncFeatureIds(['type' => 'Feature', 'geometry' => null] + $feature);

        $this->assertSame($expectedFeatureId, $result['id']);
        $this->assertSame($expectedPropertyId, $result['properties']['id']);
    }

    public function testNoIdLeavesFeatureUntouched(): void
    {
        $feature = ['type' => 'Feature', 'geometry' => null, 'properties' => ['name' => 'x']];

        $this->assertSame($feature, Utils::syncFeatureIds($feature));
    }

    public function testFloatIdIsNotAnId(): void
    {
        $feature = ['type' => 'Feature', 'id' => 1.5, 'geometry' => null, 'properties' => []];

        $this->assertSame($feature, Utils::syncFeatureIds($feature));
    }

    public function testPreferResolvesDifferentIds(): void
    {
        $feature = ['type' => 'Feature', 'id' => 'f', 'geometry' => null, 'properties' => ['id' => 9]];

        $byFeature = Utils::syncFeatureIds($feature, 'feature');
        $this->assertSame('f', $byFeature['id']);
        $this->assertSame('f', $byFeature['properties']['id']);

        $byProperties = Utils::syncFeatureIds($feature, 'properties');
        $this->assertSame('9', $byProperties['id']);
        $this->assertSame('9', $byProperties['properties']['id']);
    }

    public function testUnknownPreferenceThrows(): void
    {
        $this->expectException(RuntimeException::class);

        Utils::syncFeatureIds(['type' => 'Feature', 'id' => 'a', 'properties' => []], 'neither');
    }

    public function testHandler(): void
    {
        $file = new File('points.geojson');
        $file->content = [
            'type' => 'FeatureCollection',
            'features' => [
                ['type' => 'Feature', 'id' => 1, 'geometry' => null, 'properties' => []],
                ['type' => 'Feature', 'geometry' => null, 'properties' => ['id' => 'two']],
                ['type' => 'Feature', 'id' => 'x', 'geometry' => null, 'properties' => ['id' => 'y']],
            ],
        ];

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::syncIds())
            ->run();

        $features = $res[0]->content['features'];
        $this->assertSame(['1', '1'], [$features[0]['id'], $features[0]['properties']['id']]);
        $this->assertSame(['two', 'two'], [$features[1]['id'], $features[1]['properties']['id']]);
        $this->assertSame(['x', 'y'], [$features[2]['id'], $features[2]['properties']['id']]);

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpGeoJSON::syncIds(['prefer' => 'properties']))
            ->run();

        $this->assertSame(['y', 'y'], [$res[0]->content['features'][2]['id'], $res[0]->content['features'][2]['properties']['id']]);
    }
}
