<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Store;

use DateTimeImmutable;
use Exception;
use JsonException;
use OpenMapsight\pulpmonitor\AlertState;
use OpenMapsight\pulpmonitor\Files;
use OpenMapsight\pulpmonitor\Sample;
use ValueError;

/**
 * Keeps the history in a directory, for hosts without a database:
 *
 * - `state.json`: the last run, the latest sample and the alert state of each feed;
 * - `history/<feed>.jsonl`: samples, one JSON object per line, oldest first, for `$keep` seconds.
 */
final class FileMonitorStore implements MonitorStore
{
    private int $lockDepth = 0;

    /** @var ?array{ranAt: ?string, samples: array<array-key, mixed>, alerts: array<array-key, mixed>} */
    private ?array $snapshot = null;

    /**
     * @param int $keep Seconds of history to keep (default: one day).
     */
    public function __construct(
        private readonly string $directory,
        private readonly int $keep = 86400,
    ) {}

    /**
     * Runs `$callback` while holding the store's exclusive lock, so overlapping runs cannot send
     * duplicate alerts or overwrite each other's state. Re-entrant within the same instance.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function withLock(callable $callback): mixed
    {
        if ($this->lockDepth > 0) {
            return $callback();
        }

        return Files::withLock($this->directory . '/monitor.lock', function () use ($callback): mixed {
            $this->lockDepth++;
            $this->snapshot = $this->loadState();
            try {
                return $callback();
            } finally {
                $this->snapshot = null;
                $this->lockDepth--;
            }
        });
    }

    /**
     * Reads `state.json` once for all read calls inside `$callback`, so callers get a consistent
     * snapshot without re-parsing the file per feed.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function withSnapshot(callable $callback): mixed
    {
        if ($this->snapshot !== null) {
            return $callback();
        }

        $this->snapshot = $this->loadState();
        try {
            return $callback();
        } finally {
            $this->snapshot = null;
        }
    }

    public function record(DateTimeImmutable $at, array $samples, array $states): void
    {
        $this->withLock(function () use ($at, $samples, $states): void {
            $cutoff = $at->getTimestamp() - $this->keep;
            foreach ($samples as $feed => $sample) {
                $path = $this->historyPath($feed);
                $lines = array_filter(
                    Files::lines($path),
                    static function (string $line) use ($cutoff): bool {
                        $time = self::lineTime($line);

                        return $time !== null && $time >= $cutoff;
                    },
                );
                $lines[] = $this->encode($sample->toArray());
                Files::writeAtomically($path, implode("\n", $lines) . "\n");
            }

            $latest = $this->readState()['samples'];
            foreach ($samples as $feed => $sample) {
                $latest[$feed] = $sample->toArray();
            }

            Files::writeAtomically($this->directory . '/state.json', json_encode([
                'ranAt' => $at->format(DATE_RFC3339),
                'samples' => (object) array_intersect_key($latest, $states + $samples),
                'alerts' => (object) array_map(static fn(AlertState $state): array => $state->toArray(), $states),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
            $this->snapshot = null;
        });
    }

    public function lastRunAt(): ?DateTimeImmutable
    {
        $ranAt = $this->readState()['ranAt'];
        try {
            return $ranAt !== null ? new DateTimeImmutable($ranAt) : null;
        } catch (Exception) {
            return null;
        }
    }

    public function latestSamples(): array
    {
        $samples = [];
        foreach ($this->readState()['samples'] as $feed => $data) {
            $sample = $this->decodeSample($data);
            if ($sample instanceof Sample) {
                $samples[(string) $feed] = $sample;
            }
        }

        return $samples;
    }

    public function history(string $feed, DateTimeImmutable $since): array
    {
        $samples = [];
        foreach (Files::lines($this->historyPath($feed)) as $line) {
            $time = self::lineTime($line);
            if ($time === null || $time < $since->getTimestamp()) {
                continue;
            }

            try {
                $data = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            $sample = is_array($data) ? $this->decodeSample($data) : null;
            if ($sample instanceof Sample) {
                $samples[] = $sample;
            }
        }

        return $samples;
    }

    public function alertState(string $feed): AlertState
    {
        $data = $this->readState()['alerts'][$feed] ?? null;

        return is_array($data) ? AlertState::fromArray($data) : new AlertState();
    }

    /**
     * @return array{ranAt: ?string, samples: array<array-key, mixed>, alerts: array<array-key, mixed>}
     */
    private function readState(): array
    {
        return $this->snapshot ?? $this->loadState();
    }

    /**
     * @return array{ranAt: ?string, samples: array<array-key, mixed>, alerts: array<array-key, mixed>}
     */
    private function loadState(): array
    {
        $path = $this->directory . '/state.json';
        $state = [];
        if (is_file($path)) {
            try {
                $state = json_decode((string) @file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $state = [];
            }
        }

        $state = is_array($state) ? $state : [];

        return [
            'ranAt' => is_string($state['ranAt'] ?? null) ? $state['ranAt'] : null,
            'samples' => is_array($state['samples'] ?? null) ? $state['samples'] : [],
            'alerts' => is_array($state['alerts'] ?? null) ? $state['alerts'] : [],
        ];
    }

    private function decodeSample(mixed $data): ?Sample
    {
        if (!is_array($data)) {
            return null;
        }

        try {
            /** @var array<string, mixed> $data */
            return Sample::fromArray($data);
        } catch (Exception|ValueError) {
            return null;
        }
    }

    /**
     * Reads a history line's time without decoding the whole sample.
     */
    private static function lineTime(string $line): ?int
    {
        if (!preg_match('/"at":"([^"]+)"/', $line, $match)) {
            return null;
        }

        $time = strtotime($match[1]);

        return $time === false ? null : $time;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private function historyPath(string $feed): string
    {
        return $this->directory . '/history/' . $feed . '.jsonl';
    }
}
