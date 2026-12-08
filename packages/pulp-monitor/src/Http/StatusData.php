<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Http;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenMapsight\pulpmonitor\FeedDefinition;
use OpenMapsight\pulpmonitor\FeedRegistry;
use OpenMapsight\pulpmonitor\Sample;
use OpenMapsight\pulpmonitor\Status;
use OpenMapsight\pulpmonitor\Store\FileMonitorStore;
use OpenMapsight\pulpmonitor\Store\MonitorStore;

/**
 * The status of all feeds as plain arrays, for the status page, JSON endpoints, consoles and
 * operator views. Reads the store only; it never runs checks.
 *
 * The overall status is `stalled` when the monitor's last run is older than `$staleAfter`, because
 * then the samples no longer say anything about the feeds. Otherwise it is the worst feed status
 * (`error` or `warning`), `unknown` while a feed has no sample yet, or `ok`.
 */
final readonly class StatusData
{
    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param int $staleAfter Seconds without a monitor run before the monitor counts as stalled.
     *        Make it a few times the monitor job's interval.
     * @param int $window Seconds of history to summarize.
     * @param ?Closure(): DateTimeImmutable $clock
     * @param ?DateTimeZone $timezone Time zone for formatted timestamps (default: keep each time's own).
     */
    public function __construct(
        private FeedRegistry $feeds,
        private MonitorStore $store,
        private int $staleAfter = 900,
        private int $window = 86400,
        ?Closure $clock = null,
        private ?DateTimeZone $timezone = null,
    ) {
        if ($staleAfter < 1 || $window < 1) {
            throw new InvalidArgumentException('The stale limit and history window must be positive.');
        }

        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', $timezone);
    }

    public function timezone(): ?DateTimeZone
    {
        return $this->timezone;
    }

    /**
     * @param bool $public Only public feeds, without operator details such as messages and jobs.
     *
     * @return array{
     *     generatedAt: string,
     *     status: string,
     *     monitor: array{lastRun: ?string, stalled: bool, staleAfter: int},
     *     window: int,
     *     feeds: list<array<string, mixed>>
     * }
     */
    public function build(bool $public): array
    {
        $build = function () use ($public): array {
            $now = ($this->clock)();
            $lastRun = $this->store->lastRunAt();
            $stalled = !$lastRun instanceof DateTimeImmutable || $now->getTimestamp() - $lastRun->getTimestamp() > $this->staleAfter;
            $latest = $this->store->latestSamples();
            $since = $now->modify(sprintf('-%d seconds', $this->window));

            $feeds = [];
            $statuses = [];
            $unknown = false;
            foreach ($this->feeds as $name => $feed) {
                if ($public && !$feed->public) {
                    continue;
                }

                $sample = $latest[$name] ?? null;
                if ($sample instanceof Sample) {
                    $statuses[] = $sample->status;
                } else {
                    $unknown = true;
                }

                $feeds[] = $this->feed($feed, $sample, $this->store->history($name, $since), $now, $public);
            }

            $worst = Status::worst(...$statuses);
            $status = match (true) {
                $stalled => 'stalled',
                $worst !== Status::Ok => $worst->value,
                $unknown => 'unknown',
                default => Status::Ok->value,
            };

            return [
                'generatedAt' => (string) $this->format($now),
                'status' => $status,
                'monitor' => [
                    'lastRun' => $this->format($lastRun),
                    'stalled' => $stalled,
                    'staleAfter' => $this->staleAfter,
                ],
                'window' => $this->window,
                'feeds' => $feeds,
            ];
        };

        return $this->store instanceof FileMonitorStore ? $this->store->withSnapshot($build) : $build();
    }

    /**
     * @param list<Sample> $history
     *
     * @return array<string, mixed>
     */
    private function feed(FeedDefinition $feed, ?Sample $sample, array $history, DateTimeImmutable $now, bool $public): array
    {
        $counts = ['ok' => 0, 'warning' => 0, 'error' => 0];
        foreach ($history as $entry) {
            $counts[$entry->status->value]++;
        }

        $data = [
            'name' => $feed->name,
            'title' => $feed->label(),
            'description' => $feed->description,
            'status' => $sample?->status->value ?? 'unknown',
            'checkedAt' => $this->format($sample?->at),
            'updatedAt' => $this->format($sample?->timestamp),
            'age' => $sample?->timestamp instanceof DateTimeImmutable ? max(0, $now->getTimestamp() - $sample->timestamp->getTimestamp()) : null,
            'features' => $sample?->features,
            'history' => [
                'counts' => $counts,
                'samples' => array_map(fn(Sample $entry): array => ['at' => (string) $this->format($entry->at), 'status' => $entry->status->value], $history),
            ],
        ];

        if ($public) {
            return $data;
        }

        $state = $this->store->alertState($feed->name);

        return $data + [
            'public' => $feed->public,
            'job' => $feed->job,
            'message' => $sample?->message,
            'paused' => $sample->paused ?? false,
            'details' => $sample->details ?? [],
            'failures' => $state->failures,
            'failingSince' => $this->format($state->since),
            'alerting' => $state->alerting,
            'limits' => [
                'warningAge' => $feed->warningAge,
                'errorAge' => $feed->errorAge,
                'minFeatures' => $feed->minFeatures,
            ],
        ];
    }

    private function format(?DateTimeImmutable $time): ?string
    {
        if (!$time instanceof DateTimeImmutable) {
            return null;
        }

        return ($this->timezone instanceof DateTimeZone ? $time->setTimezone($this->timezone) : $time)->format(DATE_RFC3339);
    }
}
