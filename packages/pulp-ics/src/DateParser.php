<?php

declare(strict_types=1);

namespace OpenMapsight\pulpics;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/**
 * Parses the date, date-time and duration values of event descriptions.
 */
final class DateParser
{
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';
    private const DATE_TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/';

    /**
     * @param DateTimeZone $timeZone Applies to date-time strings without offset and to dates used as date-times.
     */
    public function __construct(private readonly DateTimeZone $timeZone) {}

    /**
     * Whether the value is a `Y-m-d` date string, which makes an event all-day.
     */
    public static function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match(self::DATE_PATTERN, $value) === 1;
    }

    /**
     * A `Y-m-d` string as midnight UTC, so that adding days never crosses a DST change.
     */
    public static function date(string $value, string $key): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid date: "%s".', $key, $value));
        }

        return $date;
    }

    /**
     * A DateTimeInterface, an ISO 8601 date-time string or a `Y-m-d` date (midnight).
     */
    public function dateTime(mixed $value, string $key): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (self::isDate($value)) {
            return new DateTimeImmutable(self::date($value, $key)->format('Y-m-d'), $this->timeZone);
        }

        if (!is_string($value) || preg_match(self::DATE_TIME_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '"%s" must be a Y-m-d date, an ISO 8601 date-time or a DateTimeInterface, got %s.',
                $key,
                self::describe($value),
            ));
        }

        try {
            $dateTime = new DateTimeImmutable($value, $this->timeZone);
        } catch (Exception $exception) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid date-time: "%s".', $key, $value), 0, $exception);
        }

        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid date-time: "%s".', $key, $value));
        }

        return $dateTime;
    }

    public static function duration(mixed $value, string $key): DateInterval
    {
        if ($value instanceof DateInterval) {
            return $value;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('"%s" must be an ISO 8601 duration, got %s.', $key, self::describe($value)));
        }

        try {
            return new DateInterval($value);
        } catch (Exception $exception) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid ISO 8601 duration: "%s".', $key, $value), 0, $exception);
        }
    }

    public static function describe(mixed $value): string
    {
        return is_string($value) ? '"' . $value . '"' : get_debug_type($value);
    }
}
