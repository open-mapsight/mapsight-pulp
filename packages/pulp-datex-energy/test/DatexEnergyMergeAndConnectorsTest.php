<?php

declare(strict_types=1);

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpDatexEnergy;
use OpenMapsight\pulpdatexenergy\DatexEnergyConnectors;
use OpenMapsight\pulpdatexenergy\DatexEnergySiteMerger;
use OpenMapsight\PulpJSON;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DatexEnergyMergeAndConnectorsTest extends TestCase
{
    public function testConnectorLabelsAndPowerHelpers(): void
    {
        $this->assertSame('AC Typ2', DatexEnergyConnectors::connectorLabel('iec62196T2', 'de'));
        $this->assertSame('DC CCS Typ2', DatexEnergyConnectors::connectorLabel('iec62196T2COMBO', 'de'));
        $this->assertSame('DC CHAdeMO', DatexEnergyConnectors::connectorLabel('chademo', 'de'));
        $this->assertSame('AC Schuko', DatexEnergyConnectors::connectorLabel('domesticF', 'de'));
        $this->assertSame('AC Type 2', DatexEnergyConnectors::connectorLabel('iec62196T2', 'en'));
        $this->assertSame('Custom Plug', DatexEnergyConnectors::connectorLabel('iec62196T2', 'de', ['iec62196T2' => 'Custom Plug']));
        $this->assertSame('unknownCode', DatexEnergyConnectors::connectorLabel('unknownCode'));

        $this->assertSame('22 kW', DatexEnergyConnectors::wattsToKwLabel(22000));
        $this->assertSame('3,7 kW', DatexEnergyConnectors::wattsToKwLabel(3700));
        $this->assertSame('3.7 kW', DatexEnergyConnectors::wattsToKwLabel(3700, '.'));
        $this->assertSame(0.0, DatexEnergyConnectors::kwFromLabel('invalid'));
        $this->assertSame(22.0, DatexEnergyConnectors::kwFromLabel('22 kW'));
        $this->assertSame(3.7, DatexEnergyConnectors::kwFromLabel('3,7 kW'));

        $this->assertSame('3,7 kW', DatexEnergyConnectors::powerBucket(3.7));
        $this->assertSame('11 kW', DatexEnergyConnectors::powerBucket(11.0));
        $this->assertSame('20 kW+', DatexEnergyConnectors::powerBucket(22.0));
        $this->assertSame('50 kW+', DatexEnergyConnectors::powerBucket(50.0));
        $this->assertSame('100 kW+', DatexEnergyConnectors::powerBucket(150.0));
        $this->assertSame('350 kW', DatexEnergyConnectors::powerBucket(400.0));

        $this->assertSame(
            ['11 kW', '20 kW+', '100 kW+'],
            DatexEnergyConnectors::powerTagsFromLabels(['150 kW', '22 kW', '11 kW', '20 kW+', '22 kW']),
        );
    }

    public function testMatchReportAndMergeLocalAndRemoteSites(): void
    {
        $local = [
            [
                'type' => 'Feature',
                'id' => 'local-1',
                'geometry' => ['type' => 'Point', 'coordinates' => [10.520000, 52.260000]],
                'properties' => ['name' => 'Town Hall', 'source' => 'csv'],
            ],
            [
                'type' => 'Feature',
                'id' => 'local-2',
                'geometry' => ['type' => 'Point', 'coordinates' => [10.550000, 52.290000]],
                'properties' => ['name' => 'Library', 'source' => 'csv'],
            ],
        ];

        $remote = [
            [
                'type' => 'Feature',
                'id' => 'remote-1',
                'geometry' => ['type' => 'Point', 'coordinates' => [10.520001, 52.260000]],
                'properties' => [
                    'siteId' => 'SITE-1',
                    'evseIds' => ['DE*OP*E1', 'DE*OP*E2'],
                    'connectorTypes' => ['iec62196T2'],
                    'maxPowerWatts' => 22000,
                ],
            ],
            [
                'type' => 'Feature',
                'id' => 'remote-2',
                'geometry' => ['type' => 'Point', 'coordinates' => [10.530000, 52.270000]],
                'properties' => ['siteId' => 'SITE-2', 'evseIds' => ['DE*OP*E3']],
            ],
        ];

        $report = DatexEnergySiteMerger::matchReport($local, $remote, 1.0);
        $this->assertCount(1, $report['matches']);
        $this->assertCount(1, $report['unmatchedLocal']);
        $this->assertCount(1, $report['unmatchedRemote']);
        $this->assertLessThan(1.0, $report['matches'][0]['distance']);

        $merged = PulpDatexEnergy::mergeLocalSites($local, $remote, 1.0);
        $this->assertCount(3, $merged);
        $this->assertSame('local-1', $merged[0]['id']);
        $this->assertSame(['DE*OP*E1', 'DE*OP*E2'], $merged[0]['properties']['evseIds']);
        $this->assertSame('SITE-1', $merged[0]['properties']['siteId']);
        $this->assertSame(22000, $merged[0]['properties']['maxPowerWatts']);
        $this->assertSame('local-2', $merged[1]['id']);
        $this->assertSame('remote-2', $merged[2]['id']);

        $custom = PulpDatexEnergy::mergeLocalSites(
            $local,
            $remote,
            1.0,
            static function (array $l, array $r, float $d): array {
                $l['properties']['matchedSite'] = $r['properties']['siteId'];
                $l['properties']['matchMeters'] = round($d, 2);

                return $l;
            },
        );
        $this->assertSame('SITE-1', $custom[0]['properties']['matchedSite']);
    }

    public function testCombineCoincidentSitesClustersTransitivelyAndWorksInPipeline(): void
    {
        $features = [
            [
                'type' => 'Feature',
                'id' => 's1',
                'geometry' => ['type' => 'Point', 'coordinates' => [10.520000, 52.260000]],
                'properties' => [
                    'name' => 'Plaza #2',
                    'siteId' => 'S-B',
                    'evseIds' => ['DE*OP*2'],
                    'connectorTypes' => ['iec62196T2'],
                    'currentTypes' => ['ac'],
                    'maxPowerWatts' => 22000,
                ],
            ],
            [
                'type' => 'Feature',
                'id' => 's2',
                // ~1.4m east of s1
                'geometry' => ['type' => 'Point', 'coordinates' => [10.520020, 52.260000]],
                'properties' => [
                    'name' => 'Plaza #1',
                    'siteId' => 'S-A',
                    'evseIds' => ['DE*OP*1'],
                    'connectorTypes' => ['iec62196T2COMBO'],
                    'currentTypes' => ['dc'],
                    'maxPowerWatts' => 150000,
                ],
            ],
            [
                'type' => 'Feature',
                'id' => 's3',
                // ~1.4m east of s2 (transitive chain with s1 via s2!)
                'geometry' => ['type' => 'Point', 'coordinates' => [10.520040, 52.260000]],
                'properties' => [
                    'name' => 'Plaza #3',
                    'siteId' => 'S-C',
                    'evseIds' => ['DE*OP*3'],
                    'maxPowerWatts' => 50000,
                ],
            ],
            [
                'type' => 'Feature',
                'id' => 'far',
                'geometry' => ['type' => 'Point', 'coordinates' => [10.530000, 52.270000]],
                'properties' => ['name' => 'Far Station', 'evseIds' => ['DE*OP*9']],
            ],
        ];

        $file = new File('sites.geojson');
        $file->content = ['type' => 'FeatureCollection', 'features' => $features];

        $res = Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpDatexEnergy::combineCoincident(2.0))
            ->run();

        $out = $res[0]->content['features'];
        $this->assertCount(2, $out);
        $this->assertSame('Plaza #1', $out[0]['properties']['name'], 'cluster sorted naturally');
        $this->assertSame(3, $out[0]['properties']['stationCount']);
        $this->assertSame(['DE*OP*1', 'DE*OP*2', 'DE*OP*3'], $out[0]['properties']['evseIds']);
        $this->assertSame(['S-A', 'S-B', 'S-C'], $out[0]['properties']['siteIds']);
        $this->assertSame(150000, $out[0]['properties']['maxPowerWatts']);
        $this->assertSame('Far Station', $out[1]['properties']['name']);
    }

    public function testCombineCoincidentHandlerWorksOnDecodedGeoJson(): void
    {
        $file = new File('sites.geojson');
        $file->content = json_encode([
            'type' => 'FeatureCollection',
            'features' => [
                ['type' => 'Feature', 'id' => 'a', 'geometry' => ['type' => 'Point', 'coordinates' => [10.5, 52.25]], 'properties' => ['name' => 'A']],
                ['type' => 'Feature', 'id' => 'b', 'geometry' => ['type' => 'Point', 'coordinates' => [10.5, 52.25]], 'properties' => ['name' => 'B']],
            ],
        ], JSON_THROW_ON_ERROR);

        $res = Pulp::start()
            ->pipe(Pulp::src(clone $file))
            ->pipe(PulpJSON::decodeJSON())
            ->pipe(PulpDatexEnergy::combineCoincident(2.0))
            ->run();
        $this->assertCount(1, $res[0]->content['features']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PulpJSON::decodeJSON()');
        Pulp::start()
            ->pipe(Pulp::src($file))
            ->pipe(PulpDatexEnergy::combineCoincident(2.0))
            ->run();
    }
}
