<?php

declare(strict_types=1);

require_once __DIR__ . '/PulpMonitorTestCase.php';

use OpenMapsight\pulpmonitor\AlertState;
use OpenMapsight\pulpmonitor\Sample;
use OpenMapsight\pulpmonitor\Status;
use OpenMapsight\pulpmonitor\Store\FileMonitorStore;
use OpenMapsight\pulpmonitor\Store\InMemoryMonitorStore;

final class PulpMonitorStoreTest extends PulpMonitorTestCase
{
    public function testKeepsLatestSamplesHistoryAndAlertState(): void
    {
        $store = new FileMonitorStore($this->directory . '/state', 3600);
        $this->assertNull($store->lastRunAt());
        $this->assertSame([], $store->latestSamples());
        $this->assertEquals(new AlertState(), $store->alertState('example'));

        $first = new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Ok, self::time('2027-01-15T09:58:00+00:00'), 12, null, false, ['files' => 1]);
        $other = new Sample('other', self::time('2027-01-15T10:00:00+00:00'), Status::Error, null, null, 'other.geojson is missing.');
        $store->record(self::time('2027-01-15T10:00:00+00:00'), ['example' => $first, 'other' => $other], [
            'example' => new AlertState(),
            'other' => new AlertState(1, self::time('2027-01-15T10:00:00+00:00'), true),
        ]);

        $second = new Sample('example', self::time('2027-01-15T10:30:00+00:00'), Status::Warning, self::time('2027-01-15T10:00:00+00:00'), 12, 'Last updated 30m ago; the limit is 15m.');
        $store->record(self::time('2027-01-15T10:30:00+00:00'), ['example' => $second, 'other' => $other], [
            'example' => new AlertState(1, self::time('2027-01-15T10:30:00+00:00')),
            'other' => new AlertState(2, self::time('2027-01-15T10:00:00+00:00'), true),
        ]);

        $reopened = new FileMonitorStore($this->directory . '/state', 3600);
        $this->assertEquals(self::time('2027-01-15T10:30:00+00:00'), $reopened->lastRunAt());
        $this->assertEquals(['example' => $second, 'other' => $other], $reopened->latestSamples());
        $this->assertEquals([$first, $second], $reopened->history('example', self::time('2027-01-15T09:00:00+00:00')));
        $this->assertEquals([$second], $reopened->history('example', self::time('2027-01-15T10:15:00+00:00')));
        $this->assertEquals(new AlertState(2, self::time('2027-01-15T10:00:00+00:00'), true), $reopened->alertState('other'));

        // An hour later the first sample falls out of the kept history.
        $third = new Sample('example', self::time('2027-01-15T11:10:00+00:00'), Status::Ok);
        $reopened->record(self::time('2027-01-15T11:10:00+00:00'), ['example' => $third], ['example' => new AlertState()]);
        $this->assertCount(2, file($this->directory . '/state/history/example.jsonl') ?: []);
        $this->assertSame(['example'], array_keys($reopened->latestSamples()), 'Feeds that are gone are dropped.');
        $this->assertEquals(new AlertState(), $reopened->alertState('other'));
    }

    public function testIgnoresDamagedFiles(): void
    {
        mkdir($this->directory . '/state/history', 0o777, true);
        file_put_contents($this->directory . '/state/state.json', '{"ranAt": ');
        file_put_contents($this->directory . '/state/history/example.jsonl', "not json\n{\"feed\":\"example\",\"at\":\"2027-01-15T10:00:00+00:00\",\"status\":\"broken\"}\n");
        $store = new FileMonitorStore($this->directory . '/state');

        $this->assertNull($store->lastRunAt());
        $this->assertSame([], $store->latestSamples());
        $this->assertSame([], $store->history('example', self::time('2027-01-15T00:00:00+00:00')));
    }

    public function testSamplesSurviveARoundTrip(): void
    {
        $sample = new Sample('example', self::time('2027-01-15T10:00:00+01:00'), Status::Warning, self::time('2027-01-15T09:00:00+01:00'), 3, 'slow', true, ['status' => 200, 'milliseconds' => 81]);

        $this->assertEquals($sample, Sample::fromArray($sample->toArray()));
        $this->assertSame(3600, $sample->age());
    }

    public function testSnapshotReadsStateOnce(): void
    {
        $store = new FileMonitorStore($this->directory . '/state');
        $first = new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Ok);
        $store->record($first->at, ['example' => $first], ['example' => new AlertState()]);

        $store->withSnapshot(function () use ($store, $first): void {
            $this->assertEquals($first->at, $store->lastRunAt());

            // Another writer updates state.json mid-snapshot.
            $second = new Sample('example', self::time('2027-01-15T10:05:00+00:00'), Status::Error);
            (new FileMonitorStore($this->directory . '/state'))->record($second->at, ['example' => $second], ['example' => new AlertState(1, $second->at, true)]);

            $this->assertSame(Status::Ok, $store->latestSamples()['example']->status);
            $this->assertFalse($store->alertState('example')->alerting);
        });

        $this->assertSame(Status::Error, $store->latestSamples()['example']->status);
        $this->assertTrue($store->alertState('example')->alerting);
    }

    public function testInMemoryStoreDropsRemovedFeeds(): void
    {
        $store = new InMemoryMonitorStore();
        $first = new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Ok);
        $other = new Sample('other', self::time('2027-01-15T10:00:00+00:00'), Status::Error);
        $store->record($first->at, ['example' => $first, 'other' => $other], ['example' => new AlertState(), 'other' => new AlertState(1, $first->at, true)]);

        $second = new Sample('example', self::time('2027-01-15T10:05:00+00:00'), Status::Ok);
        $store->record($second->at, ['example' => $second], ['example' => new AlertState()]);

        $this->assertSame(['example'], array_keys($store->latestSamples()));
        $this->assertEquals(new AlertState(), $store->alertState('other'));
    }
}
