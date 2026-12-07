<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use DateTimeImmutable;

/**
 * The result of one monitor run.
 */
final readonly class MonitorRun
{
    /**
     * @param array<string, Sample> $samples By feed.
     * @param list<Alert> $sent
     * @param array<string, string> $failedAlerts Error message by feed, for alerts the transport
     *        could not send. They are tried again on the next run.
     */
    public function __construct(
        public DateTimeImmutable $at,
        public array $samples,
        public array $sent = [],
        public array $failedAlerts = [],
    ) {}

    /**
     * @return array<string, int> Samples per status value.
     */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->samples as $sample) {
            $counts[$sample->status->value] = ($counts[$sample->status->value] ?? 0) + 1;
        }

        return $counts;
    }
}
