<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use Closure;
use DateTimeImmutable;
use OpenMapsight\pulp\Utils;
use OpenMapsight\pulpjobs\Exception\JobFailed;
use OpenMapsight\pulpjobs\Lock\JobLocks;
use OpenMapsight\pulpjobs\Store\JobStore;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use Throwable;

/**
 * Runs jobs by name and records each run.
 *
 * A run takes the job's lock, so the same job never runs twice at once. While it runs, messages
 * from Pulp handlers (such as skipped exceptions) go to the run's log instead of STDERR. A job that
 * throws fails the run; the exception does not leave `run()`.
 */
final class JobRunner
{
    /** @var list<JobRunListener> */
    private array $listeners;

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param iterable<JobRunListener> $listeners
     * @param ?Closure(int): void $sleep Waits the randomized delay (default: `sleep()`).
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly JobRegistry $registry,
        private readonly JobFactory $factory,
        private readonly JobStore $store,
        private readonly JobLocks $locks,
        private readonly LoggerInterface $logger = new NullLogger(),
        iterable $listeners = [],
        ?Closure $sleep = null,
        ?Closure $clock = null,
    ) {
        $this->listeners = [...$listeners];
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    public function addListener(JobRunListener $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Runs the job `$name` now.
     *
     * A scheduled run is skipped without a record when the job is disabled, paused or still
     * running. A run started by hand while the job is still running is skipped with a record.
     *
     * @param array<string, string> $options Passed to the job as `JobContext::$options`.
     * @param ?LoggerInterface $observer Also gets the run's log, for example to print it on a console.
     * @param bool $delay Wait the randomized delay before a scheduled run. Turn it off when the
     *                    scheduler applies it, such as a systemd timer with `RandomizedDelaySec=`.
     */
    public function run(string $name, Trigger $trigger = Trigger::Cli, array $options = [], ?LoggerInterface $observer = null, bool $delay = true): JobRun
    {
        $definition = $this->registry->get($name);

        if ($trigger === Trigger::Schedule) {
            if (!$definition->enabled) {
                return $this->skipped($definition, $trigger, 'The job is disabled.');
            }

            if ($this->store->isPaused($name)) {
                return $this->skipped($definition, $trigger, 'The job is paused.');
            }

            if ($delay && $definition->randomizedDelay > 0) {
                ($this->sleep)(random_int(0, $definition->randomizedDelay));
            }
        }

        $release = $this->locks->acquire($name, $definition->timeout);
        if (!$release instanceof Closure) {
            $run = $this->skipped($definition, $trigger, 'The previous run is still going.');
            if ($trigger === Trigger::Schedule) {
                // A job slower than its schedule would otherwise fill the history with skips.
                $this->logger->notice(sprintf('Skipped a scheduled run of "%s": the previous run is still going.', $name), ['job' => $name]);
            } else {
                $this->store->recordFinish($run);
                $this->notify('finished', $run, $definition);
            }

            return $run;
        }

        try {
            return $this->execute($definition, $trigger, $options, $observer);
        } finally {
            $release();
        }
    }

    /**
     * @param array<string, string> $options
     */
    private function execute(JobDefinition $definition, Trigger $trigger, array $options, ?LoggerInterface $observer): JobRun
    {
        $startedAt = ($this->clock)();
        $run = new JobRun($this->newId($startedAt), $definition->name, $trigger, RunStatus::Running, $startedAt);
        $this->store->recordStart($run);
        $this->notify('started', $run, $definition);

        $logger = new RunLogger($this->logger, ['job' => $definition->name, 'run' => $run->id], $observer);
        $context = new JobContext($definition->name, $run->id, $trigger, $logger, $options);

        $previousHandler = method_exists(Utils::class, 'setLogHandler')
            ? Utils::setLogHandler(static function (string $to, string $message) use ($logger): void {
                $to === 'stderr' ? $logger->warning(rtrim($message)) : $logger->info(rtrim($message));
            })
            : null;

        $status = RunStatus::Succeeded;
        $message = null;
        try {
            $this->factory->create($definition)->run($context);
        } catch (Throwable $exception) {
            $status = RunStatus::Failed;
            $message = $exception instanceof JobFailed
                ? $exception->getMessage()
                : sprintf('%s: %s', (new ReflectionClass($exception))->getShortName(), $exception->getMessage());
            $logger->error($message, ['exception' => $exception]);
        } finally {
            if (method_exists(Utils::class, 'setLogHandler')) {
                Utils::setLogHandler($previousHandler);
            }
        }

        $finished = $run->finish($status, ($this->clock)(), $context->counts(), $message, $logger->output());
        $this->store->recordFinish($finished);
        $this->notify('finished', $finished, $definition);

        return $finished;
    }

    private function skipped(JobDefinition $definition, Trigger $trigger, string $reason): JobRun
    {
        $now = ($this->clock)();

        return new JobRun($this->newId($now), $definition->name, $trigger, RunStatus::Skipped, $now, $now, [], $reason);
    }

    private function notify(string $event, JobRun $run, JobDefinition $definition): void
    {
        foreach ($this->listeners as $listener) {
            try {
                $listener->{$event}($run, $definition);
            } catch (Throwable $exception) {
                $this->logger->error(sprintf('A run listener failed for job "%s": %s', $definition->name, $exception->getMessage()), ['exception' => $exception]);
            }
        }
    }

    private function newId(DateTimeImmutable $at): string
    {
        return $at->format('Ymd\THis') . '-' . bin2hex(random_bytes(3));
    }
}
