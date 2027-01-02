<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Store\JobStore;
use OpenMapsight\pulpjobs\Trigger;

/**
 * Keeps the run history in `pulp_job_runs` and pauses in `pulp_job_states`. Times are UTC.
 */
final readonly class DatabaseJobStore implements JobStore
{
    private const FORMAT = 'Y-m-d H:i:s.v';

    /**
     * @param int $keep Runs kept per job; older ones are deleted when a run finishes.
     */
    public function __construct(
        private ConnectionInterface $connection,
        private int $keep = 200,
    ) {}

    public function recordStart(JobRun $run): void
    {
        $this->runs()
            ->where('job', $run->job)
            ->where('status', RunStatus::Running->value)
            ->update([
                'status' => RunStatus::Failed->value,
                'finished_at' => $this->format(new DateTimeImmutable()),
                'message' => 'Interrupted: the run ended without recording a result.',
            ]);

        $this->runs()->insert($this->row($run));
    }

    public function recordFinish(JobRun $run): void
    {
        $updated = $this->runs()->where('run_id', $run->id)->update($this->row($run));
        if ($updated === 0 && !$this->runs()->where('run_id', $run->id)->exists()) {
            $this->runs()->insert($this->row($run));
        }

        $cutoff = $this->runs()->where('job', $run->job)->orderByDesc('id')->skip($this->keep)->take(1)->value('id');
        if ($cutoff !== null) {
            $this->runs()->where('job', $run->job)->where('id', '<=', $cutoff)->delete();
        }
    }

    public function recentRuns(string $job, int $limit = 20): array
    {
        if ($limit <= 0) {
            return [];
        }

        return $this->runs()
            ->where('job', $job)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(static fn(object $row): JobRun => self::fromRow((array) $row))
            ->values()
            ->all();
    }

    public function lastRun(string $job): ?JobRun
    {
        return $this->recentRuns($job, 1)[0] ?? null;
    }

    public function isPaused(string $job): bool
    {
        return $this->states()->where('job', $job)->whereNotNull('paused_at')->exists();
    }

    public function setPaused(string $job, bool $paused): void
    {
        if (!$paused) {
            $this->states()->where('job', $job)->delete();

            return;
        }

        if (!$this->isPaused($job)) {
            $this->states()->updateOrInsert(['job' => $job], ['paused_at' => $this->format(new DateTimeImmutable())]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function row(JobRun $run): array
    {
        return [
            'run_id' => $run->id,
            'job' => $run->job,
            'trigger' => $run->trigger->value,
            'status' => $run->status->value,
            'started_at' => $this->format($run->startedAt),
            'finished_at' => $run->finishedAt instanceof DateTimeImmutable ? $this->format($run->finishedAt) : null,
            'duration_ms' => $run->durationMs(),
            'counts' => $run->counts === [] ? null : json_encode($run->counts, JSON_THROW_ON_ERROR),
            'message' => $run->message,
            'output' => $run->output === '' ? null : mb_scrub($run->output, 'UTF-8'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function fromRow(array $row): JobRun
    {
        $utc = new DateTimeZone('UTC');
        $counts = is_string($row['counts'] ?? null) ? json_decode($row['counts'], true) : [];

        return new JobRun(
            (string) $row['run_id'],
            (string) $row['job'],
            Trigger::from((string) $row['trigger']),
            RunStatus::from((string) $row['status']),
            new DateTimeImmutable((string) $row['started_at'], $utc),
            $row['finished_at'] === null ? null : new DateTimeImmutable((string) $row['finished_at'], $utc),
            is_array($counts) ? array_map(intval(...), $counts) : [],
            $row['message'] === null ? null : (string) $row['message'],
            (string) ($row['output'] ?? ''),
        );
    }

    private function format(DateTimeInterface $time): string
    {
        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    private function runs(): Builder
    {
        return $this->connection->table('pulp_job_runs');
    }

    private function states(): Builder
    {
        return $this->connection->table('pulp_job_states');
    }
}
