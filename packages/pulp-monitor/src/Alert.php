<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use DateTimeImmutable;
use DateTimeZone;

/**
 * An outage or recovery of one feed, with a plain-text subject and body that transports can use.
 */
final readonly class Alert
{
    /**
     * @param ?DateTimeImmutable $since The first failed sample of the streak.
     * @param int $failures Failed samples in a row (for a recovery: how many there were).
     */
    public function __construct(
        public AlertKind $kind,
        public FeedDefinition $feed,
        public Sample $sample,
        public ?DateTimeImmutable $since,
        public int $failures,
    ) {}

    /**
     * @return list<string>
     */
    public function recipients(): array
    {
        return $this->feed->alert->recipients;
    }

    public function subject(): string
    {
        return match ($this->kind) {
            AlertKind::Outage => sprintf('%s: %s', ucfirst($this->sample->status->value), $this->feed->label()),
            AlertKind::Recovery => sprintf('Recovered: %s', $this->feed->label()),
        };
    }

    public function text(?DateTimeZone $timezone = null): string
    {
        $zone = $timezone ?? new DateTimeZone(date_default_timezone_get());
        $time = static fn(?DateTimeImmutable $time): string => $time?->setTimezone($zone)->format('Y-m-d H:i:s T') ?? 'unknown';
        $lines = [sprintf('Feed: %s (%s)', $this->feed->label(), $this->feed->name)];

        if ($this->kind === AlertKind::Outage) {
            $lines[] = sprintf('Status: %s', $this->sample->status->value);
            $lines[] = sprintf('Problem: %s', $this->sample->message ?? 'unknown');
            $lines[] = sprintf('Failing since: %s (%d %s in a row)', $time($this->since), $this->failures, $this->failures === 1 ? 'check' : 'checks');
        } else {
            $lines[] = sprintf('Status: %s', $this->sample->status->value);
            $lines[] = sprintf('Failed from %s to %s (%d %s).', $time($this->since), $time($this->sample->at), $this->failures, $this->failures === 1 ? 'check' : 'checks');
        }

        if ($this->sample->timestamp instanceof DateTimeImmutable) {
            $lines[] = sprintf('Last update: %s (%s ago)', $time($this->sample->timestamp), Format::duration((int) $this->sample->age()));
        }

        if ($this->sample->features !== null) {
            $lines[] = sprintf('Features: %d', $this->sample->features);
        }

        if ($this->feed->job !== null) {
            $lines[] = sprintf('Producing job: %s', $this->feed->job);
        }

        $lines[] = sprintf('Checked at: %s', $time($this->sample->at));

        return implode("\n", $lines) . "\n";
    }
}
