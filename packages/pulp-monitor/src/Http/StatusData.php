<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Http;

use Closure;
use DateTimeImmutable;
use OpenMapsight\pulpmonitor\FeedDefinition;
use OpenMapsight\pulpmonitor\FeedRegistry;
use OpenMapsight\pulpmonitor\Sample;
use OpenMapsight\pulpmonitor\Status;
use OpenMapsight\pulpmonitor\Store\MonitorStore;

/**
 * The status of all feeds as plain arrays, for the status page, JSON endpoints, consoles and
 * operator views. Reads the store only; it never runs checks.
 *
 * The overall status is `stalled` when the monitor's last run is older than `$staleAfter`, because
 * then the samples no longer say anything about the feeds. Otherwise it is the worst feed status,
 * or `unknown` while a feed has no sample yet.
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
     */
    public function __construct(
        private FeedRegistry $feeds,
        private MonitorStore $store,
        private int $staleAfter = 900,
        private int $window = 86400,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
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

        $status = match (true) {
            $stalled => 'stalled',
            $unknown => 'unknown',
            default => Status::worst(...$statuses)->value,
        };

        return [
            'generatedAt' => $now->format(DATE_RFC3339),
            'status' => $status,
            'monitor' => [
                'lastRun' => $lastRun?->format(DATE_RFC3339),
                'stalled' => $stalled,
                'staleAfter' => $this->staleAfter,
            ],
            'window' => $this->window,
            'feeds' => $feeds,
        ];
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
            'checkedAt' => $sample?->at->format(DATE_RFC3339),
            'updatedAt' => $sample?->timestamp?->format(DATE_RFC3339),
            'age' => $sample?->timestamp instanceof DateTimeImmutable ? max(0, $now->getTimestamp() - $sample->timestamp->getTimestamp()) : null,
            'features' => $sample?->features,
            'history' => [
                'counts' => $counts,
                'samples' => array_map(static fn(Sample $entry): array => ['at' => $entry->at->format(DATE_RFC3339), 'status' => $entry->status->value], $history),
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
            'failingSince' => $state->since?->format(DATE_RFC3339),
            'alerting' => $state->alerting,
            'limits' => [
                'warningAge' => $feed->warningAge,
                'errorAge' => $feed->errorAge,
                'minFeatures' => $feed->minFeatures,
            ],
        ];
    }
}
