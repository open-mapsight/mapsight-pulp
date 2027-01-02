<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use DateTimeImmutable;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\Schedule;
use OpenMapsight\pulpjobs\Store\JobStore;

/**
 * The state of every job, for `pulp:jobs` and for UIs that list jobs.
 */
final readonly class JobsOverview
{
    public function __construct(
        private JobRegistry $registry,
        private JobStore $store,
    ) {}

    /**
     * @return list<array{name: string, description: string, kind: string, target: string, schedule: ?array{expression: string, cron: string, calendar: string}, nextRun: ?string, enabled: bool, paused: bool, randomizedDelay: int, timeout: ?int, lastRun: ?array<string, mixed>}>
     */
    public function jobs(?DateTimeImmutable $now = null, ?string $timezone = null): array
    {
        $now ??= new DateTimeImmutable();

        return array_values(array_map(
            fn(JobDefinition $definition): array => $this->job($definition, $now, $timezone),
            $this->registry->all(),
        ));
    }

    /**
     * @return array{name: string, description: string, kind: string, target: string, schedule: ?array{expression: string, cron: string, calendar: string}, nextRun: ?string, enabled: bool, paused: bool, randomizedDelay: int, timeout: ?int, lastRun: ?array<string, mixed>}
     */
    public function job(JobDefinition $definition, ?DateTimeImmutable $now = null, ?string $timezone = null): array
    {
        $now ??= new DateTimeImmutable();
        $paused = $this->store->isPaused($definition->name);
        $schedule = $definition->schedule;
        $lastRun = $this->store->lastRun($definition->name);

        return [
            'name' => $definition->name,
            'description' => $definition->description,
            'kind' => $definition->target->kind(),
            'target' => $definition->target->describe(),
            'schedule' => $schedule instanceof Schedule ? [
                'expression' => $schedule->expression,
                'cron' => $schedule->cron,
                'calendar' => $schedule->calendar,
            ] : null,
            'nextRun' => $schedule instanceof Schedule && $definition->enabled && !$paused
                ? $schedule->nextRunAfter($now, $timezone)->format(DATE_RFC3339)
                : null,
            'enabled' => $definition->enabled,
            'paused' => $paused,
            'randomizedDelay' => $definition->randomizedDelay,
            'timeout' => $definition->timeout,
            'lastRun' => $lastRun instanceof JobRun ? self::summary($lastRun) : null,
        ];
    }

    /**
     * A run without its output.
     *
     * @return array<string, mixed>
     */
    public static function summary(JobRun $run): array
    {
        $data = $run->toArray();
        unset($data['output']);

        return $data;
    }
}
