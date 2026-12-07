<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use DateTimeImmutable;
use Exception;

/**
 * A feed's current failure streak and whether an outage alert is out.
 */
final readonly class AlertState
{
    /**
     * @param int $failures Failed samples in a row.
     * @param ?DateTimeImmutable $since The first failed sample of the streak.
     * @param bool $alerting An outage alert went out and no recovery alert since.
     */
    public function __construct(
        public int $failures = 0,
        public ?DateTimeImmutable $since = null,
        public bool $alerting = false,
    ) {}

    /**
     * @return array{failures: int, since: ?string, alerting: bool}
     */
    public function toArray(): array
    {
        return [
            'failures' => $this->failures,
            'since' => $this->since?->format(DATE_RFC3339),
            'alerting' => $this->alerting,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        try {
            $since = is_string($data['since'] ?? null) ? new DateTimeImmutable($data['since']) : null;
        } catch (Exception) {
            $since = null;
        }

        return new self(
            is_int($data['failures'] ?? null) ? max(0, $data['failures']) : 0,
            $since,
            ($data['alerting'] ?? false) === true,
        );
    }
}
