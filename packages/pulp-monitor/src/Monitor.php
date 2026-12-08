<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use OpenMapsight\pulpjobs\Store\JobStore;
use OpenMapsight\pulpmonitor\Store\FileMonitorStore;
use OpenMapsight\pulpmonitor\Store\MonitorStore;
use OpenMapsight\pulpmonitor\Transport\AlertTransport;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Checks every feed once, records the samples and sends outage and recovery alerts. This is what
 * `pulp:monitor` runs; schedule it as a job. It is the only writer of the history and alert state,
 * so page views never change what operators and alerts see.
 */
final readonly class Monitor
{
    private LoggerInterface $logger;

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param ?AlertTransport $transport Without one, no alerts are sent.
     * @param ?JobStore $jobs The pulp-jobs store, so feeds of paused jobs raise no alerts.
     * @param ?Closure(): DateTimeImmutable $clock
     * @param ?DateTimeZone $timezone Time zone for the default clock (default: PHP's).
     */
    public function __construct(
        private FeedRegistry $feeds,
        private MonitorStore $store,
        private ?AlertTransport $transport = null,
        private ?JobStore $jobs = null,
        ?LoggerInterface $logger = null,
        ?Closure $clock = null,
        ?DateTimeZone $timezone = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', $timezone);
    }

    public function run(): MonitorRun
    {
        $execute = function (): MonitorRun {
            $at = ($this->clock)();
            $samples = [];
            $states = [];
            $sent = [];
            $failed = [];

            foreach ($this->feeds as $name => $feed) {
                try {
                    $observation = $feed->check->observe();
                } catch (Throwable $exception) {
                    $observation = Observation::failure(sprintf('The check failed: %s', $exception->getMessage()));
                }

                $paused = $feed->job !== null && $this->jobs instanceof JobStore && $this->jobs->isPaused($feed->job);
                $sample = Sample::evaluate($feed, $observation, $at, $paused);
                $samples[$name] = $sample;

                $state = $this->store->alertState($name);
                if ($paused) {
                    $states[$name] = $state;
                    $this->log($sample);

                    continue;
                }

                [$next, $alert] = AlertTracker::next($feed, $state, $sample, $this->transport instanceof AlertTransport);
                if ($alert instanceof Alert && $this->transport instanceof AlertTransport) {
                    try {
                        $this->transport->send($alert);
                        $sent[] = $alert;
                        $this->logger->notice(sprintf('Sent the %s alert for feed "%s".', $alert->kind->value, $name));
                    } catch (Throwable $exception) {
                        $failed[$name] = $exception->getMessage();
                        $this->logger->error(sprintf('Could not send the %s alert for feed "%s": %s', $alert->kind->value, $name, $exception->getMessage()));
                        // Keep the streak but not the alert, so the next run tries again.
                        $next = $alert->kind === AlertKind::Outage ? new AlertState($next->failures, $next->since, false) : $state;
                    }
                }

                $states[$name] = $next;
                $this->log($sample);
            }

            $this->store->record($at, $samples, $states);

            return new MonitorRun($at, $samples, $sent, $failed);
        };

        return $this->store instanceof FileMonitorStore ? $this->store->withLock($execute) : $execute();
    }

    private function log(Sample $sample): void
    {
        $text = sprintf('%s: %s%s%s', $sample->feed, $sample->status->value, $sample->message !== null ? ' – ' . $sample->message : '', $sample->paused ? ' (job paused)' : '');
        $sample->status === Status::Ok ? $this->logger->info($text) : $this->logger->warning($text);
    }
}
