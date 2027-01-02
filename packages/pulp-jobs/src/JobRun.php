<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * One run of a job, as kept in the run history.
 */
final readonly class JobRun
{
    /**
     * @param array<string, int> $counts
     */
    public function __construct(
        public string $id,
        public string $job,
        public Trigger $trigger,
        public RunStatus $status,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $finishedAt = null,
        public array $counts = [],
        public ?string $message = null,
        public string $output = '',
    ) {}

    /**
     * Run length in milliseconds, or `null` while it is still running.
     */
    public function durationMs(): ?int
    {
        if (!$this->finishedAt instanceof DateTimeImmutable) {
            return null;
        }

        $seconds = (float) $this->finishedAt->format('U.u') - (float) $this->startedAt->format('U.u');

        return max(0, (int) round($seconds * 1000));
    }

    /**
     * @param array<string, int> $counts
     */
    public function finish(
        RunStatus $status,
        DateTimeImmutable $finishedAt,
        array $counts = [],
        ?string $message = null,
        string $output = '',
    ): self {
        return new self($this->id, $this->job, $this->trigger, $status, $this->startedAt, $finishedAt, $counts, $message, $output);
    }

    /**
     * @return array{id: string, job: string, trigger: string, status: string, startedAt: string, finishedAt: ?string, durationMs: ?int, counts: array<string, int>, message: ?string, output: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'job' => $this->job,
            'trigger' => $this->trigger->value,
            'status' => $this->status->value,
            'startedAt' => $this->startedAt->format(DateTimeInterface::RFC3339_EXTENDED),
            'finishedAt' => $this->finishedAt?->format(DateTimeInterface::RFC3339_EXTENDED),
            'durationMs' => $this->durationMs(),
            'counts' => $this->counts,
            'message' => $this->message,
            'output' => $this->output,
        ];
    }

    /**
     * @param array<string, mixed> $data As written by `toArray()`.
     */
    public static function fromArray(array $data): self
    {
        $finishedAt = $data['finishedAt'] ?? null;

        return new self(
            (string) $data['id'],
            (string) $data['job'],
            Trigger::from((string) $data['trigger']),
            RunStatus::from((string) $data['status']),
            new DateTimeImmutable((string) $data['startedAt']),
            $finishedAt === null ? null : new DateTimeImmutable((string) $finishedAt),
            array_map(intval(...), (array) ($data['counts'] ?? [])),
            isset($data['message']) ? (string) $data['message'] : null,
            (string) ($data['output'] ?? ''),
        );
    }
}
