<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use InvalidArgumentException;

/**
 * When a feed raises an alert: after `after` samples in a row at status `on` or worse. A recovery
 * alert follows when the feed is back below `on`, unless `recovery` is off.
 */
final readonly class AlertRule
{
    /**
     * @param int $after Failed samples in a row before the outage alert.
     * @param Status $on The lowest status that counts as failed: `Error` or `Warning`.
     * @param list<string> $recipients Mail addresses for this feed; empty uses the transport's.
     * @param bool $enabled `false` tracks failures without sending alerts.
     */
    public function __construct(
        public int $after = 2,
        public Status $on = Status::Error,
        public bool $recovery = true,
        public array $recipients = [],
        public bool $enabled = true,
    ) {
        if ($after < 1) {
            throw new InvalidArgumentException('An alert needs at least one failed sample ("after" ≥ 1).');
        }

        if ($on === Status::Ok) {
            throw new InvalidArgumentException('An alert is raised on "warning" or "error", not "ok".');
        }

        foreach ($recipients as $recipient) {
            if (!is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException(sprintf('"%s" is not a mail address.', is_string($recipient) ? $recipient : get_debug_type($recipient)));
            }
        }
    }

    public static function disabled(): self
    {
        return new self(enabled: false);
    }

    /**
     * Builds a rule from a manifest value: `false`, or an object with `after`, `on`, `recovery`
     * and `recipients`.
     */
    public static function fromValue(mixed $value): self
    {
        if ($value === false) {
            return self::disabled();
        }

        if ($value === true || $value === null) {
            return new self();
        }

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidArgumentException('"alert" must be false or an object.');
        }

        $unknown = array_diff(array_keys($value), ['after', 'on', 'recovery', 'recipients']);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('"alert" has unknown keys: %s.', implode(', ', $unknown)));
        }

        $after = $value['after'] ?? 2;
        $on = is_string($value['on'] ?? 'error') ? Status::tryFrom($value['on'] ?? 'error') : null;
        $recovery = $value['recovery'] ?? true;
        $recipients = $value['recipients'] ?? [];
        if (is_string($recipients)) {
            $recipients = [$recipients];
        }

        if (!is_int($after) || !$on instanceof Status || !is_bool($recovery) || !is_array($recipients) || !array_is_list($recipients)) {
            throw new InvalidArgumentException('"alert" needs an integer "after", "on" of "warning" or "error", a boolean "recovery" and a list of "recipients".');
        }

        return new self($after, $on, $recovery, $recipients);
    }
}
