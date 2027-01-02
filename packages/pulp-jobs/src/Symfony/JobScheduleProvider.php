<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Symfony;

use DateTimeZone;
use OpenMapsight\pulpjobs\JobRegistry;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Feeds the scheduled jobs to Symfony Scheduler: one `RunJobMessage` per enabled job with a
 * schedule. Pause and the randomized delay are applied when the message is handled.
 *
 * Register it as a schedule, for example with the `scheduler.schedule_provider` tag and a name such
 * as `pulp`, and run `messenger:consume scheduler_pulp`.
 */
final readonly class JobScheduleProvider implements ScheduleProviderInterface
{
    public function __construct(
        private JobRegistry $registry,
        private DateTimeZone|string|null $timezone = null,
    ) {}

    public function getSchedule(): Schedule
    {
        $schedule = new Schedule();
        foreach ($this->registry as $definition) {
            if ($definition->enabled && $definition->schedule instanceof \OpenMapsight\pulpjobs\Schedule) {
                $schedule->add(RecurringMessage::cron(
                    $definition->schedule->cron,
                    new RunJobMessage($definition->name, true),
                    $this->timezone,
                ));
            }
        }

        return $schedule;
    }
}
