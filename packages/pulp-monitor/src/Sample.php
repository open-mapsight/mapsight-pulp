<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use DateTimeImmutable;
use Exception;
use UnexpectedValueException;

/**
 * One feed's state at one monitor run: the check's observation with the feed's thresholds
 * applied.
 */
final readonly class Sample
{
    /**
     * @param ?DateTimeImmutable $timestamp When the data was last updated.
     * @param ?string $message Why the status is not ok, for operators. Never shown publicly.
     * @param bool $paused The producing job was paused, so the sample raised no alert.
     * @param array<string, scalar|null> $details
     */
    public function __construct(
        public string $feed,
        public DateTimeImmutable $at,
        public Status $status,
        public ?DateTimeImmutable $timestamp = null,
        public ?int $features = null,
        public ?string $message = null,
        public bool $paused = false,
        public array $details = [],
    ) {}

    /**
     * Applies the feed's thresholds: a failed observation, too few features or an age over
     * `errorAge` is an error; an age over `warningAge` is a warning.
     */
    public static function evaluate(FeedDefinition $feed, Observation $observation, DateTimeImmutable $at, bool $paused = false): self
    {
        $sample = static fn(Status $status, ?string $message): self => new self(
            $feed->name,
            $at,
            $status,
            $observation->timestamp,
            $observation->features,
            $message,
            $paused,
            $observation->details,
        );

        if ($observation->failure !== null) {
            return $sample(Status::Error, $observation->failure);
        }

        if ($feed->minFeatures !== null) {
            if ($observation->features === null) {
                return $sample(Status::Error, 'The check reported no feature count.');
            }

            if ($observation->features < $feed->minFeatures) {
                return $sample(Status::Error, sprintf('%d features; at least %d expected.', $observation->features, $feed->minFeatures));
            }
        }

        if ($feed->warningAge === null && $feed->errorAge === null) {
            return $sample(Status::Ok, null);
        }

        if (!$observation->timestamp instanceof DateTimeImmutable) {
            return $sample(Status::Error, 'The check reported no timestamp.');
        }

        $age = max(0, $at->getTimestamp() - $observation->timestamp->getTimestamp());
        foreach ([[Status::Error, $feed->errorAge], [Status::Warning, $feed->warningAge]] as [$status, $limit]) {
            if ($limit !== null && $age > $limit) {
                $shownAge = Format::duration($age);
                $shownLimit = Format::duration($limit);
                if ($shownAge === $shownLimit) {
                    $shownAge = 'over ' . $shownAge;
                }

                return $sample($status, sprintf('Last updated %s ago; the limit is %s.', $shownAge, $shownLimit));
            }
        }

        return $sample(Status::Ok, null);
    }

    /**
     * Seconds between the last update and the sample, or `null` without a timestamp.
     */
    public function age(): ?int
    {
        return $this->timestamp instanceof DateTimeImmutable ? max(0, $this->at->getTimestamp() - $this->timestamp->getTimestamp()) : null;
    }

    /**
     * @return array{feed: string, at: string, status: string, timestamp: ?string, features: ?int, message: ?string, paused: bool, details: array<string, scalar|null>}
     */
    public function toArray(): array
    {
        return [
            'feed' => $this->feed,
            'at' => $this->at->format(DATE_RFC3339),
            'status' => $this->status->value,
            'timestamp' => $this->timestamp?->format(DATE_RFC3339),
            'features' => $this->features,
            'message' => $this->message,
            'paused' => $this->paused,
            'details' => $this->details,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        try {
            $timestamp = is_string($data['timestamp'] ?? null) ? new DateTimeImmutable($data['timestamp']) : null;
            $at = new DateTimeImmutable(is_string($data['at'] ?? null) ? $data['at'] : throw new UnexpectedValueException('A sample needs "at".'));
        } catch (Exception $exception) {
            throw new UnexpectedValueException('A stored sample has an invalid time.', 0, $exception);
        }

        $details = is_array($data['details'] ?? null) ? array_filter($data['details'], static fn(mixed $value): bool => $value === null || is_scalar($value)) : [];

        /** @var array<string, scalar|null> $details */
        return new self(
            is_string($data['feed'] ?? null) ? $data['feed'] : throw new UnexpectedValueException('A sample needs "feed".'),
            $at,
            Status::from(is_string($data['status'] ?? null) ? $data['status'] : ''),
            $timestamp,
            is_int($data['features'] ?? null) ? $data['features'] : null,
            is_string($data['message'] ?? null) ? $data['message'] : null,
            ($data['paused'] ?? false) === true,
            $details,
        );
    }
}
