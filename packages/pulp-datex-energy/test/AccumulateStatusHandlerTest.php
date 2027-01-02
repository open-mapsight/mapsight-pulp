<?php

declare(strict_types=1);

namespace OpenMapsight\pulpdatexenergy\dev\test;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpDatexEnergy;
use OpenMapsight\pulpdatexenergy\AccumulateStatusHandler;
use OpenMapsight\pulpdatexenergy\DatexEnergyStatus;
use OpenMapsight\PulpMobilithek;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AccumulateStatusHandlerTest extends TestCase
{
    private string $cachePath;

    protected function setUp(): void
    {
        $this->cachePath = tempnam(sys_get_temp_dir(), 'datex-test-');
    }

    protected function tearDown(): void
    {
        unlink($this->cachePath);
    }

    public function testSnapshotMidStreamResetsThenLaterDeltaWins(): void
    {
        $files = $this->accumulate([
            $this->packet('old', 'available', '2026-10-30T05:00:00Z'),
            $this->packet('new', 'available', '2026-10-30T05:00:01Z', 'snapshotPull'),
            $this->packet('new', 'charging', '2026-10-30T05:00:02Z'),
        ]);
        self::assertSame(['new'], array_keys($files[0]->content['points']));
        self::assertSame('charging', $files[0]->content['points']['new']['status']);
        self::assertSame($files[0]->content, json_decode(file_get_contents($this->cachePath), true));
    }

    public function testSnapshotMetadataWorksForPullAndPushAndOverridesHeader(): void
    {
        foreach (['snapshotPull', 'snapshotPush'] as $protocol) {
            $packet = $this->packet('new', 'available', '2026-10-30T05:00:01Z', $protocol);
            self::assertSame('SNAPSHOT', DatexEnergyStatus::packetType($packet->content, 'DELTA'));
        }
    }

    public function testOlderPointsCannotOverwriteNewerValuesIncludingOffsetsAndFractions(): void
    {
        $files = $this->accumulate([
            $this->packet('a', 'charging', '2026-10-30T05:00:00.500Z'),
            $this->packet('a', 'available', '2026-10-30T06:00:00.499+01:00'),
        ]);
        self::assertSame('charging', $files[0]->content['points']['a']['status']);
    }

    public function testHeadProbeUpdatesPointsButPreservesSequentialCursorAcrossRuns(): void
    {
        $first = $this->packet('a', 'available', '2026-10-30T05:00:00Z');
        $first->httpLastModified = 'Fri, 30 Oct 2026 05:00:00 GMT';
        $probe = $this->packet('a', 'charging', '2026-10-30T05:00:02Z');
        $probe->httpLastModified = 'Fri, 30 Oct 2026 05:00:02 GMT';
        $probe->mobilithekAdvanceCursor = false;
        $files = $this->accumulate([$first, $probe]);
        self::assertSame($first->httpLastModified, $files[0]->content['lastModified']);
        $files = $this->accumulate([$this->packet('a', 'available', '2026-10-30T05:00:01Z')]);
        self::assertSame('charging', $files[0]->content['points']['a']['status']);
    }

    public function testLateSnapshotPreservesNewPointsAndLatePreSnapshotDeltaCannotResurrectRemovedPoints(): void
    {
        $files = $this->accumulate([
            $this->packet('removed', 'available', '2026-10-30T05:00:00Z', 'snapshotPush'),
            $this->packet('newer', 'charging', '2026-10-30T05:00:03Z'),
            $this->packet('baseline', 'available', '2026-10-30T05:00:02Z', 'snapshotPush'),
            $this->packet('removed', 'available', '2026-10-30T05:00:01Z'),
            $this->packet('removed', 'available', '2026-10-30T05:00:00Z', 'snapshotPush'),
        ]);
        $cache = $files[0]->content;
        self::assertSame(['newer', 'baseline'], array_keys($cache['points']));
        self::assertSame('2026-10-30T05:00:02Z', $cache['snapshotTime']);
        self::assertSame('charging', $cache['points']['newer']['status']);
    }

    public function testMixedDeltaPublicationsRespectTheSnapshotInEitherOrder(): void
    {
        $snapshot = $this->packet('baseline', 'available', '2026-10-30T05:00:02Z', 'snapshotPush');
        $old = $this->packet('removed', 'available', '2026-10-30T05:00:01Z');
        $new = $this->packet('added', 'charging', '2026-10-30T05:00:03Z');
        foreach ([[$old, $new], [$new, $old]] as [$first, $second]) {
            file_put_contents($this->cachePath, '{}');
            $packet = clone $first;
            $packet->content['messageContainer']['payload'][] = $second->content['messageContainer']['payload'][0];
            $cache = $this->accumulate([$snapshot, $packet])[0]->content;

            self::assertSame(['baseline', 'added'], array_keys($cache['points']));
            self::assertSame('2026-10-30T05:00:03Z', $cache['latestPublicationTime']);
            self::assertSame('2026-10-30T05:00:03Z', $cache['points']['added']['publicationTime']);
        }
    }

    public function testSnapshotRetainsAllCurrentPayloadsAndIgnoresUnrelatedTimes(): void
    {
        $packet = $this->packet('a', 'available', '2026-10-30T05:00:02Z', 'snapshotPull');
        $other = $this->packet('b', 'charging', '2026-10-30T05:00:03Z');
        $packet->content['messageContainer']['payload'][] = $other->content['messageContainer']['payload'][0];
        $packet->content['messageContainer']['payload'][] = ['publicationTime' => '2026-10-30T05:00:05Z'];
        $cache = $this->accumulate([$packet])[0]->content;

        self::assertSame(['a', 'b'], array_keys($cache['points']));
        self::assertSame('2026-10-30T05:00:02Z', $cache['points']['a']['publicationTime']);
        self::assertSame('2026-10-30T05:00:03Z', $cache['snapshotTime']);
    }

    public function testNewObservationSurvivesDelayedSnapshotDespiteOldStationTimestamp(): void
    {
        $delta = $this->packet('new', 'charging', '2026-10-30T05:00:00Z');
        $delta->content['messageContainer']['payload'][0]['aegiEnergyInfrastructureStatusPublication']['publicationTime']
            = '2026-10-30T05:00:03Z';
        $this->accumulate([$delta]);

        $cache = $this->accumulate([
            $this->packet('baseline', 'available', '2026-10-30T05:00:02Z', 'snapshotPush'),
        ])[0]->content;
        self::assertSame('2026-10-30T05:00:00Z', $cache['points']['new']['lastUpdated']);
        self::assertSame('2026-10-30T05:00:03Z', $cache['points']['new']['publicationTime']);
        self::assertSame('charging', $cache['points']['new']['status']);
    }

    public function testLaterObservationDoesNotRegressTheStationValue(): void
    {
        $delta = $this->packet('a', 'available', '2026-10-30T05:00:00Z');
        $delta->content['messageContainer']['payload'][0]['aegiEnergyInfrastructureStatusPublication']['publicationTime']
            = '2026-10-30T05:00:03Z';
        $cache = $this->accumulate([
            $this->packet('a', 'charging', '2026-10-30T05:00:01Z'),
            $delta,
            $this->packet('b', 'available', '2026-10-30T05:00:02Z', 'snapshotPush'),
        ])[0]->content;
        self::assertSame('charging', $cache['points']['a']['status']);
        self::assertSame('2026-10-30T05:00:03Z', $cache['points']['a']['publicationTime']);
    }

    public function testDrainAndAccumulatorProcessSnapshotDeltasAndHeadCollisionTogether(): void
    {
        $responses = [];
        foreach ([
            ['a', 'available', '2026-10-30T05:00:01Z', 'snapshotPull', 'Fri, 30 Oct 2026 05:00:01 GMT', '1'],
            ['b', 'charging', '2026-10-30T05:00:02Z', 'delta', 'Fri, 30 Oct 2026 05:00:02 GMT', '2'],
        ] as [$id, $status, $updated, $protocol, $modified, $etag]) {
            $responses[] = new Response(200, ['Last-Modified' => $modified, 'ETag' => $etag], json_encode(
                $this->packet($id, $status, $updated, $protocol)->content
            ));
        }
        $responses[] = new Response(304);
        $responses[] = new Response(200, [
            'Last-Modified' => 'Fri, 30 Oct 2026 05:00:02 GMT', 'ETag' => 'collision',
        ], json_encode($this->packet('a', 'charging', '2026-10-30T05:00:02Z')->content));
        $files = Pulp::start()->pipe(PulpMobilithek::drainMobilithek(
            'sub',
            '/test.p12',
            'password',
            null,
            'status.json',
            [],
            ['client' => new Client(['handler' => new MockHandler($responses)])]
        ))->pipe(PulpDatexEnergy::accumulateStatus($this->cachePath))->run();
        self::assertSame(2, $files[0]->content['pointCount']);
        self::assertSame('charging', $files[0]->content['points']['a']['status']);
        self::assertSame('charging', $files[0]->content['points']['b']['status']);
        self::assertSame('Fri, 30 Oct 2026 05:00:02 GMT', $files[0]->content['lastModified']);
        self::assertSame(2, $files[0]->content['accumulatorVersion']);
    }

    public function testMalformedPacketDoesNotCommitPartialRun(): void
    {
        $this->accumulate([$this->packet('a', 'available', '2026-10-30T05:00:00Z')]);
        $before = file_get_contents($this->cachePath);
        $invalid = new File('invalid.json');
        $invalid->content = ['error' => 'no publication'];
        try {
            $this->accumulate([$this->packet('a', 'charging', '2026-10-30T05:00:01Z'), $invalid]);
            self::fail('Expected invalid publication');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('no status publication', $exception->getMessage());
        }
        self::assertSame($before, file_get_contents($this->cachePath));
    }

    public function testSyncsEachNewDirectoryEntryUpToTheExistingParent(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Directory sync is unavailable on Windows.');
        }
        $root = $this->cachePath . '-dir';
        mkdir($root);
        $path = $root . '/nested/cache/status.json';
        $handler = new class ($path) extends AccumulateStatusHandler {
            public array $synced = [];

            protected function syncDirectory(string $path): void
            {
                parent::syncDirectory($path);
                $this->synced[] = $path;
            }
        };
        try {
            Pulp::start()->pipe(Pulp::src($this->packet('a', 'available', '2026-10-30T05:00:00Z')))
                ->pipe($handler)->run();
            self::assertSame([$root . '/nested/cache', $root . '/nested', $root], $handler->synced);
        } finally {
            unlink($path);
            rmdir(dirname($path));
            rmdir(dirname($path, 2));
            rmdir($root);
        }
    }

    public function testAtomicReplacementPreservesCacheReadPermissions(): void
    {
        chmod($this->cachePath, 0o664);
        $this->accumulate([$this->packet('a', 'available', '2026-10-30T05:00:00Z')]);
        clearstatcache(true, $this->cachePath);
        self::assertSame(0o664, fileperms($this->cachePath) & 0o777);
    }

    public function testDownloadFailureLeavesCacheAndCursorUntouched(): void
    {
        $this->accumulate([$this->packet('a', 'available', '2026-10-30T05:00:00Z')]);
        $before = file_get_contents($this->cachePath);
        $response = new Response(200, ['Last-Modified' => 'Fri, 30 Oct 2026 05:00:01 GMT'], json_encode(
            $this->packet('a', 'charging', '2026-10-30T05:00:01Z')->content
        ));
        try {
            Pulp::start()->pipe(PulpMobilithek::drainMobilithek(
                'sub',
                '/test.p12',
                'password',
                'Fri, 30 Oct 2026 05:00:00 GMT',
                'status.json',
                [],
                ['client' => new Client(['handler' => new MockHandler([$response, new Response(503)])])]
            ))->pipe(PulpDatexEnergy::accumulateStatus($this->cachePath))->run();
            self::fail('Expected failed request');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('503', $exception->getMessage());
        }
        self::assertSame($before, file_get_contents($this->cachePath));
    }

    public function testNotModifiedDoesNotMoveCursorOrTouchDisk(): void
    {
        $this->accumulate([$this->packet('a', 'available', '2026-10-30T05:00:00Z')]);
        $before = file_get_contents($this->cachePath);
        $file = new File('not-modified.json');
        $file->httpStatus = 304;
        $file->httpLastModified = 'Fri, 30 Oct 2026 07:00:00 GMT';
        $this->accumulate([$file]);
        self::assertSame($before, file_get_contents($this->cachePath));
    }

    private function accumulate(array $packets): array
    {
        return Pulp::start()->pipe(Pulp::src($packets))
            ->pipe(PulpDatexEnergy::accumulateStatus($this->cachePath))->run();
    }

    private function packet(string $id, string $status, string $updated, string $protocol = 'delta'): File
    {
        $file = new File('status.json');
        $file->httpStatus = 200;
        $file->httpType = '';
        $file->content = ['messageContainer' => [
            'exchangeInformation' => ['dynamicInformation' => ['exchangeContext' => ['codedExchangeProtocol' => $protocol]]],
            'payload' => [['aegiEnergyInfrastructureStatusPublication' => ['publicationTime' => $updated, 'energyInfrastructureSiteStatus' => [[
                'reference' => ['idG' => 'site'],
                'energyInfrastructureStationStatus' => [[
                    'reference' => ['idG' => 'station'], 'lastUpdated' => $updated,
                    'refillPointStatus' => [['aegiElectricChargingPointStatus' => [
                        'reference' => ['idG' => $id], 'status' => ['value' => $status],
                    ]]],
                ]],
            ]]]]],
        ]];

        return $file;
    }
}
