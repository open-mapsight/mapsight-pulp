<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Store;

use DateTimeImmutable;
use OpenMapsight\pulpmonitor\AlertState;
use OpenMapsight\pulpmonitor\Sample;

/**
 * Sample history and alert state. Only the monitor run writes; views only read.
 */
interface MonitorStore
{
    /**
     * Records one monitor run: its samples and every feed's alert state after it. States of feeds
     * that are not passed are dropped.
     *
     * @param array<string, Sample> $samples By feed.
     * @param array<string, AlertState> $states By feed.
     */
    public function record(DateTimeImmutable $at, array $samples, array $states): void;

    /**
     * When the monitor last recorded a run, to tell a stopped monitor from fresh data.
     */
    public function lastRunAt(): ?DateTimeImmutable;

    /**
     * @return array<string, Sample> The latest sample of each feed.
     */
    public function latestSamples(): array;

    /**
     * @return list<Sample> The feed's samples since `$since`, oldest first.
     */
    public function history(string $feed, DateTimeImmutable $since): array;

    public function alertState(string $feed): AlertState;
}
