<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

/**
 * The alert state machine. A sample at the rule's status or worse extends the failure streak; the
 * streak raises one outage alert when it reaches `after`. The first sample below the rule's status
 * ends the streak and, if an outage alert went out, raises a recovery alert.
 */
final class AlertTracker
{
    /**
     * @param bool $send Whether alerts can go out at all. Without a transport, streaks are still
     *        tracked for display, but no feed is marked as alerting.
     *
     * @return array{AlertState, ?Alert}
     */
    public static function next(FeedDefinition $feed, AlertState $state, Sample $sample, bool $send = true): array
    {
        $rule = $feed->alert;
        $send = $send && $rule->enabled;

        if ($sample->status->atLeast($rule->on)) {
            $failures = $state->failures + 1;
            $since = $state->since ?? $sample->at;
            if ($send && !$state->alerting && $failures >= $rule->after) {
                return [new AlertState($failures, $since, true), new Alert(AlertKind::Outage, $feed, $sample, $since, $failures)];
            }

            return [new AlertState($failures, $since, $state->alerting), null];
        }

        if ($state->alerting && $send && $rule->recovery) {
            return [new AlertState(), new Alert(AlertKind::Recovery, $feed, $sample, $state->since, $state->failures)];
        }

        return [new AlertState(), null];
    }
}
