<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Store;

use DateTimeImmutable;
use OpenMapsight\pulpmonitor\AlertState;
use OpenMapsight\pulpmonitor\Sample;

/**
 * Keeps everything in memory, for tests and for frameworks that persist it themselves.
 */
final class InMemoryMonitorStore implements MonitorStore
{
    private ?DateTimeImmutable $lastRunAt = null;

    /** @var array<string, list<Sample>> */
    private array $samples = [];

    /** @var array<string, AlertState> */
    private array $states = [];

    public function record(DateTimeImmutable $at, array $samples, array $states): void
    {
        $this->lastRunAt = $at;
        foreach ($samples as $feed => $sample) {
            $this->samples[$feed][] = $sample;
        }

        $this->samples = array_intersect_key($this->samples, $states + $samples);
        $this->states = $states;
    }

    public function lastRunAt(): ?DateTimeImmutable
    {
        return $this->lastRunAt;
    }

    public function latestSamples(): array
    {
        $latest = [];
        foreach ($this->samples as $feed => $samples) {
            $latest[$feed] = $samples[count($samples) - 1];
        }

        return $latest;
    }

    public function history(string $feed, DateTimeImmutable $since): array
    {
        return array_values(array_filter($this->samples[$feed] ?? [], static fn(Sample $sample): bool => $sample->at >= $since));
    }

    public function alertState(string $feed): AlertState
    {
        return $this->states[$feed] ?? new AlertState();
    }
}
