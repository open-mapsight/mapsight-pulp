<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeInterface;
use OpenMapsight\pulpjobs\Exception\InvalidSchedule;
use Stringable;

/**
 * When a job runs, readable both as a cron expression (Laravel, Symfony Scheduler, crontab) and as a
 * systemd `OnCalendar=` expression (systemd timers).
 *
 * Both syntaxes are accepted and converted into each other. Conversion is exact: an expression is
 * rejected when the other syntax cannot express the same times. That covers seconds other than
 * `:00`, years, time zones, `~` (last days of a month), cron's `L`, `W`, `#` and `?`, and a day of
 * the month combined with a weekday, which cron joins with OR and systemd with AND.
 *
 * Neither syntax carries a time zone: systemd uses the host's, Laravel and Symfony their configured
 * one.
 */
final readonly class Schedule implements Stringable
{
    private const FIELDS = [
        'minute' => [0, 59],
        'hour' => [0, 23],
        'day' => [1, 31],
        'month' => [1, 12],
        'weekday' => [1, 7],
    ];

    private const WEEKDAY_NAMES = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    private const WEEKDAYS = [
        'mon' => 1, 'monday' => 1, 'tue' => 2, 'tuesday' => 2, 'wed' => 3, 'wednesday' => 3,
        'thu' => 4, 'thursday' => 4, 'fri' => 5, 'friday' => 5, 'sat' => 6, 'saturday' => 6,
        'sun' => 7, 'sunday' => 7,
    ];

    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    private const CALENDAR_SHORTHANDS = [
        'minutely' => '*-*-* *:*:00',
        'hourly' => '*-*-* *:00:00',
        'daily' => '*-*-* 00:00:00',
        'weekly' => 'Mon *-*-* 00:00:00',
        'monthly' => '*-*-01 00:00:00',
        'quarterly' => '*-01,04,07,10-01 00:00:00',
        'semiannually' => '*-01,07-01 00:00:00',
        'yearly' => '*-01-01 00:00:00',
        'annually' => '*-01-01 00:00:00',
    ];

    private const CRON_MACROS = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
    ];

    /**
     * @param string $expression The expression as given.
     * @param string $cron Five-field cron expression.
     * @param string $calendar systemd `OnCalendar=` expression.
     */
    private function __construct(
        public string $expression,
        public string $cron,
        public string $calendar,
    ) {}

    /**
     * A five-field cron expression (`*\/5 * * * *`) or one of `@hourly`, `@daily`, `@weekly`,
     * `@monthly`, `@yearly`.
     */
    public static function cron(string $expression): self
    {
        $normalized = (string) preg_replace('/\s+/', ' ', trim($expression));
        $fields = self::parseCron(self::CRON_MACROS[strtolower($normalized)] ?? $normalized, $expression);

        return new self($normalized, self::renderCron($fields), self::renderCalendar($fields));
    }

    /**
     * A systemd `OnCalendar=` expression such as `03:10`, `*:0/5`, `Mon..Fri 08:30` or `hourly`.
     * It is kept as given for systemd timers.
     */
    public static function calendar(string $expression): self
    {
        $normalized = (string) preg_replace('/\s+/', ' ', trim($expression));
        $fields = self::parseCalendar($normalized, $expression);

        return new self($normalized, self::renderCron($fields), $normalized);
    }

    /**
     * The first run strictly after `$after`, in `$timezone` (default: the time zone of `$after`).
     */
    public function nextRunAfter(DateTimeInterface $after, ?string $timezone = null): DateTimeImmutable
    {
        $next = (new CronExpression($this->cron))->getNextRunDate($after, 0, false, $timezone);

        return DateTimeImmutable::createFromInterface($next);
    }

    public function __toString(): string
    {
        return $this->expression;
    }

    /**
     * @return array<string, list<int>>
     */
    private static function parseCron(string $cron, string $original): array
    {
        $parts = explode(' ', $cron);
        if (count($parts) !== 5) {
            throw new InvalidSchedule(sprintf(
                '"%s" is not a cron expression: it needs five fields (minute hour day month weekday).',
                $original,
            ));
        }

        $fields = [];
        foreach (array_keys(self::FIELDS) as $index => $name) {
            $fields[$name] = self::parseCronField($parts[$index], $name, $original);
        }

        return self::checkDayAndWeekday($fields, $original);
    }

    /**
     * @return list<int>
     */
    private static function parseCronField(string $text, string $name, string $original): array
    {
        [$min, $max] = $name === 'weekday' ? [0, 7] : self::FIELDS[$name];
        $text = strtolower($text);
        $names = match ($name) {
            'month' => self::MONTHS,
            'weekday' => ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6],
            default => [],
        };
        $value = static function (string $token) use ($names, $min, $max, $name, $original): int {
            $number = $names[$token] ?? (ctype_digit($token) ? (int) $token : null);
            if ($number === null || $number < $min || $number > $max) {
                throw new InvalidSchedule(sprintf('"%s" is not a valid %s in "%s".', $token, $name, $original));
            }

            return $number;
        };

        $values = [];
        foreach (explode(',', $text) as $item) {
            if (!preg_match('~^(\*|[a-z0-9]+(?:-[a-z0-9]+)?)(?:/(\d+))?$~', $item, $match)) {
                throw new InvalidSchedule(sprintf('"%s" is not supported in the %s field of "%s".', $item, $name, $original));
            }

            $step = isset($match[2]) ? (int) $match[2] : 1;
            if ($step < 1) {
                throw new InvalidSchedule(sprintf('A step must be at least 1 in "%s".', $original));
            }

            if ($match[1] === '*') {
                [$from, $to] = [$min, $max];
            } elseif (str_contains($match[1], '-')) {
                [$from, $to] = array_map($value, explode('-', $match[1]));
                if ($from > $to) {
                    throw new InvalidSchedule(sprintf('The range "%s" runs backwards in "%s".', $match[1], $original));
                }
            } else {
                $from = $value($match[1]);
                $to = isset($match[2]) ? $max : $from;
            }

            for ($current = $from; $current <= $to; $current += $step) {
                $values[] = $name === 'weekday' && $current === 0 ? 7 : $current;
            }
        }

        return self::normalizeValues($values);
    }

    /**
     * @return array<string, list<int>>
     */
    private static function parseCalendar(string $calendar, string $original): array
    {
        $expanded = self::CALENDAR_SHORTHANDS[strtolower($calendar)] ?? $calendar;
        $tokens = $expanded === '' ? [] : explode(' ', $expanded);

        $weekday = null;
        $date = null;
        $time = null;
        foreach ($tokens as $token) {
            if ($weekday === null && $date === null && $time === null && preg_match('/^[a-z]/i', $token)
                && preg_match('/^[a-z.,]+$/i', $token)
            ) {
                $weekday = $token;
            } elseif ($date === null && $time === null && str_contains($token, '-') && !str_contains($token, ':')) {
                $date = $token;
            } elseif ($time === null && str_contains($token, ':')) {
                $time = $token;
            } else {
                throw new InvalidSchedule(sprintf(
                    '"%s" is not supported in "%s". Time zones, years and other systemd calendar features have no cron equivalent.',
                    $token,
                    $original,
                ));
            }
        }

        if ($weekday === null && $date === null && $time === null) {
            throw new InvalidSchedule(sprintf('"%s" is not a systemd calendar expression.', $original));
        }

        $dateParts = explode('-', $date ?? '*-*-*');
        if (count($dateParts) === 3) {
            if ($dateParts[0] !== '*') {
                throw new InvalidSchedule(sprintf('Years are not supported in "%s": cron has no year field.', $original));
            }

            array_shift($dateParts);
        }

        if (count($dateParts) !== 2) {
            throw new InvalidSchedule(sprintf('"%s" is not a date such as "*-*-01" in "%s".', (string) $date, $original));
        }

        $timeParts = explode(':', $time ?? '00:00:00');
        if (count($timeParts) < 2 || count($timeParts) > 3) {
            throw new InvalidSchedule(sprintf('"%s" is not a time such as "03:10" in "%s".', (string) $time, $original));
        }

        if (isset($timeParts[2]) && self::parseCalendarField($timeParts[2], 0, 59, 'second', $original) !== [0]) {
            throw new InvalidSchedule(sprintf('Seconds other than :00 are not supported in "%s": cron runs at most once a minute.', $original));
        }

        $fields = [
            'minute' => self::parseCalendarField($timeParts[1], 0, 59, 'minute', $original),
            'hour' => self::parseCalendarField($timeParts[0], 0, 23, 'hour', $original),
            'day' => self::parseCalendarField($dateParts[1], 1, 31, 'day', $original),
            'month' => self::parseCalendarField($dateParts[0], 1, 12, 'month', $original),
            'weekday' => $weekday === null ? range(1, 7) : self::parseCalendarWeekdays($weekday, $original),
        ];

        return self::checkDayAndWeekday($fields, $original);
    }

    /**
     * @return list<int>
     */
    private static function parseCalendarField(string $text, int $min, int $max, string $name, string $original): array
    {
        $values = [];
        foreach (explode(',', $text) as $item) {
            if (!preg_match('~^(\*|\d+(?:\.\.\d+)?)(?:/(\d+))?$~', $item, $match)) {
                throw new InvalidSchedule(sprintf('"%s" is not supported in the %s of "%s".', $item, $name, $original));
            }

            $step = isset($match[2]) ? (int) $match[2] : 1;
            if ($step < 1) {
                throw new InvalidSchedule(sprintf('A repetition must be at least 1 in "%s".', $original));
            }

            if ($match[1] === '*') {
                [$from, $to] = [$min, $max];
            } elseif (str_contains($match[1], '..')) {
                [$from, $to] = array_map(intval(...), explode('..', $match[1]));
            } else {
                $from = (int) $match[1];
                $to = isset($match[2]) ? $max : $from;
            }

            if ($from < $min || $to > $max || $from > $to) {
                throw new InvalidSchedule(sprintf('"%s" is out of range for the %s in "%s".', $item, $name, $original));
            }

            for ($current = $from; $current <= $to; $current += $step) {
                $values[] = $current;
            }
        }

        return self::normalizeValues($values);
    }

    /**
     * @return list<int>
     */
    private static function parseCalendarWeekdays(string $text, string $original): array
    {
        $day = (static fn(string $token): int => self::WEEKDAYS[strtolower($token)]
            ?? throw new InvalidSchedule(sprintf('"%s" is not a weekday in "%s".', $token, $original)));

        $values = [];
        foreach (explode(',', $text) as $item) {
            if (str_contains($item, '..')) {
                [$from, $to] = array_map($day, explode('..', $item));
                if ($from > $to) {
                    throw new InvalidSchedule(sprintf('The weekday range "%s" runs backwards in "%s".', $item, $original));
                }

                array_push($values, ...range($from, $to));
            } else {
                $values[] = $day($item);
            }
        }

        return self::normalizeValues($values);
    }

    /**
     * @param array<string, list<int>> $fields
     *
     * @return array<string, list<int>>
     */
    private static function checkDayAndWeekday(array $fields, string $original): array
    {
        if (!self::isEvery($fields['day'], 'day') && !self::isEvery($fields['weekday'], 'weekday')) {
            throw new InvalidSchedule(sprintf(
                'A day of the month together with a weekday is not supported in "%s": cron runs when either matches, systemd only when both do.',
                $original,
            ));
        }

        return $fields;
    }

    /**
     * @param array<string, list<int>> $fields
     */
    private static function renderCron(array $fields): string
    {
        $weekdays = array_map(static fn(int $day): int => $day % 7, $fields['weekday']);
        sort($weekdays);

        return implode(' ', [
            self::renderField($fields['minute'], 'minute', '-', static fn(int $v): string => (string) $v, true),
            self::renderField($fields['hour'], 'hour', '-', static fn(int $v): string => (string) $v, true),
            self::renderField($fields['day'], 'day', '-', static fn(int $v): string => (string) $v, true),
            self::renderField($fields['month'], 'month', '-', static fn(int $v): string => (string) $v, true),
            self::isEvery($fields['weekday'], 'weekday')
                ? '*'
                : self::renderRuns(self::normalizeValues($weekdays), '-', static fn(int $v): string => (string) $v),
        ]);
    }

    /**
     * @param array<string, list<int>> $fields
     */
    private static function renderCalendar(array $fields): string
    {
        $pad = static fn(int $v): string => sprintf('%02d', $v);
        $calendar = sprintf(
            '*-%s-%s %s:%s:00',
            self::renderField($fields['month'], 'month', '..', $pad, false),
            self::renderField($fields['day'], 'day', '..', $pad, false),
            self::renderField($fields['hour'], 'hour', '..', $pad, false),
            self::renderField($fields['minute'], 'minute', '..', $pad, false),
        );

        if (self::isEvery($fields['weekday'], 'weekday')) {
            return $calendar;
        }

        return self::renderRuns($fields['weekday'], '..', static fn(int $v): string => self::WEEKDAY_NAMES[$v]) . ' ' . $calendar;
    }

    /**
     * @param list<int> $values
     * @param callable(int): string $format
     */
    private static function renderField(array $values, string $name, string $rangeSeparator, callable $format, bool $cron): string
    {
        [$min, $max] = self::FIELDS[$name];
        if (self::isEvery($values, $name)) {
            return '*';
        }

        // A repetition reads better than a list when it starts at the field's minimum
        // (`*/5`) or replaces a long list; short offset lists stay lists (`6,12,18`).
        $count = count($values);
        $start = $values[0];
        if ($count >= 5 || ($count >= 3 && $start === $min)) {
            $step = $values[1] - $values[0];
            if ($step > 1 && $values === range($start, $max, $step)) {
                if (!$cron) {
                    return $format($start) . '/' . $step;
                }

                return ($start === $min ? '*' : $start . '-' . $max) . '/' . $step;
            }
        }

        return self::renderRuns($values, $rangeSeparator, $format);
    }

    /**
     * @param list<int> $values
     * @param callable(int): string $format
     */
    private static function renderRuns(array $values, string $rangeSeparator, callable $format): string
    {
        $items = [];
        $count = count($values);
        for ($i = 0; $i < $count; $i = $j + 1) {
            $j = $i;
            while ($j + 1 < $count && $values[$j + 1] === $values[$j] + 1) {
                $j++;
            }

            if ($j - $i >= 2) {
                $items[] = $format($values[$i]) . $rangeSeparator . $format($values[$j]);
            } else {
                for ($k = $i; $k <= $j; $k++) {
                    $items[] = $format($values[$k]);
                }
            }
        }

        return implode(',', $items);
    }

    /**
     * @param list<int> $values
     */
    private static function isEvery(array $values, string $name): bool
    {
        [$min, $max] = self::FIELDS[$name];

        return $values === range($min, $max);
    }

    /**
     * @param list<int> $values
     *
     * @return list<int>
     */
    private static function normalizeValues(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
