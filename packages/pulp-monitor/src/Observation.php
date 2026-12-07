<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use DateTimeImmutable;

/**
 * What a check saw: when the data was last updated, how many features it has, or why it could
 * not be read. Thresholds are applied later, in `Sample::evaluate()`.
 */
final readonly class Observation
{
    /**
     * @param ?DateTimeImmutable $timestamp When the data was last updated, for the age thresholds.
     * @param ?int $features Number of features, for `minFeatures`.
     * @param ?string $failure Why the output could not be read; `null` when it could.
     * @param array<string, scalar|null> $details Extra values for operators, such as an HTTP status.
     */
    public function __construct(
        public ?DateTimeImmutable $timestamp = null,
        public ?int $features = null,
        public ?string $failure = null,
        public array $details = [],
    ) {}

    /**
     * @param array<string, scalar|null> $details
     */
    public static function failure(string $message, array $details = []): self
    {
        return new self(null, null, $message, $details);
    }

    public function isFailure(): bool
    {
        return $this->failure !== null;
    }
}
