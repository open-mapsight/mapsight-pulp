<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use OpenMapsight\pulpjobs\Exception\JobFailed;
use OpenMapsight\pulpjobs\Job;
use OpenMapsight\pulpjobs\JobContext;
use OpenMapsight\pulpmonitor\Console\Standalone;

/**
 * Runs the monitor as a pulp-jobs class job, configured from the same environment as the
 * `pulp-monitor` console (see `Console\Standalone`):
 *
 * `{"name": "monitor", "class": "OpenMapsight\\pulpmonitor\\MonitorJob", "calendar": "*:0/5"}`
 *
 * The run's counts are the feeds per status. The run fails when an alert could not be sent.
 */
final class MonitorJob implements Job
{
    public function run(JobContext $context): void
    {
        $environment = getenv();
        $run = Standalone::monitor(is_array($environment) ? $environment : [], getcwd() ?: '.', $context->logger)->run();

        foreach ($run->counts() as $status => $count) {
            $context->count($status, $count);
        }

        $context->count('alerts', count($run->sent));
        if ($run->failedAlerts !== []) {
            throw new JobFailed(sprintf('Could not send alerts for: %s.', implode(', ', array_keys($run->failedAlerts))));
        }
    }
}
