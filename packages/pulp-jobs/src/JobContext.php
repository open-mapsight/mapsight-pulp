<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use Psr\Log\LoggerInterface;

/**
 * What a job gets for one run.
 */
final class JobContext
{
    /** @var array<string, int> */
    private array $counts = [];

    /**
     * @param array<string, string> $options Values passed for this run, for example with
     *        `pulp:run <job> --option begin=yesterday`.
     */
    public function __construct(
        public readonly string $job,
        public readonly string $runId,
        public readonly Trigger $trigger,
        public readonly LoggerInterface $logger,
        public readonly array $options = [],
    ) {}

    public function option(string $name, ?string $default = null): ?string
    {
        return $this->options[$name] ?? $default;
    }

    /**
     * Adds `$by` to the counter `$name` (`files`, `features`, `rows`, …) shown in the run history.
     */
    public function count(string $name, int $by = 1): void
    {
        $this->counts[$name] = ($this->counts[$name] ?? 0) + $by;
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        return $this->counts;
    }
}
