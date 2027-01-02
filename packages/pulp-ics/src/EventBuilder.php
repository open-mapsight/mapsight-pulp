<?php

declare(strict_types=1);

namespace OpenMapsight\pulpics;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;

/**
 * Turns one event description into a VEVENT component of the given calendar.
 *
 * sabre/vobject formats and escapes the values; the calendar folds lines and writes CRLF
 * line endings when it is serialized.
 */
final class EventBuilder
{
    public const KEYS = [
        'uid',
        'summary',
        'description',
        'location',
        'start',
        'end',
        'duration',
        'url',
        'status',
        'transparent',
        'class',
        'categories',
        'geo',
        'dtstamp',
    ];

    private const STATUSES = [
        'confirmed' => 'CONFIRMED',
        'tentative' => 'TENTATIVE',
        'cancelled' => 'CANCELLED',
    ];

    private const CLASSES = [
        'public' => 'PUBLIC',
        'private' => 'PRIVATE',
        'confidential' => 'CONFIDENTIAL',
    ];

    public function __construct(
        private readonly VCalendar $calendar,
        private readonly DateParser $dates,
    ) {}

    /**
     * Validates the uid and keys of an event description and returns its uid as written.
     *
     * @param array<string, mixed> $event
     */
    public static function uid(array $event): string
    {
        $unknown = array_diff(array_keys($event), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown event key(s) %s; supported: %s.',
                '"' . implode('", "', $unknown) . '"',
                implode(', ', self::KEYS),
            ));
        }

        $uid = $event['uid'] ?? null;
        $text = is_string($uid) ? Text::clean($uid) : '';
        if (trim($text) === '') {
            throw new InvalidArgumentException('"uid" must be a non-empty string, got ' . DateParser::describe($uid) . '.');
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $feature
     * @return Component|null null when the event has neither start nor end
     */
    public function build(array $event, array $feature, DateTimeImmutable $defaultStamp): ?Component
    {
        $uid = self::uid($event);
        $occurrence = $this->occurrence($event);

        if ($occurrence === null) {
            return null;
        }

        $dtstamp = self::value($event, 'dtstamp');
        $stamp = $dtstamp !== null ? $this->dates->dateTime($dtstamp, 'dtstamp') : $defaultStamp;

        // Without defaults, sabre/vobject would add a random UID and the current DTSTAMP.
        $component = $this->calendar->createComponent('VEVENT', null, false);

        $component->add('UID', $uid);
        $component->add('DTSTAMP', self::utc($stamp));
        foreach ($occurrence as [$name, $value, $parameters]) {
            $component->add($name, $value, $parameters);
        }

        foreach (['summary' => 'SUMMARY', 'description' => 'DESCRIPTION', 'location' => 'LOCATION'] as $key => $name) {
            $text = self::text(self::value($event, $key), $key);
            if ($text !== null) {
                $component->add($name, $text);
            }
        }

        $geo = $this->geo(array_key_exists('geo', $event) ? $event['geo'] : true, $feature);
        if ($geo !== null) {
            $component->add('GEO', $geo);
        }

        $url = self::value($event, 'url');
        if ($url !== null) {
            $component->add(new UriProperty($this->calendar, 'URL', self::uri($url)));
        }

        $categories = self::categories(self::value($event, 'categories'));
        if ($categories !== []) {
            $component->add('CATEGORIES', $categories);
        }

        $status = self::value($event, 'status');
        if ($status !== null) {
            $component->add('STATUS', self::status($status));
        }

        $transparent = self::value($event, 'transparent');
        if ($transparent !== null) {
            if (!is_bool($transparent)) {
                throw new InvalidArgumentException(sprintf('"transparent" must be a bool, got %s.', DateParser::describe($transparent)));
            }

            $component->add('TRANSP', $transparent ? 'TRANSPARENT' : 'OPAQUE');
        }

        $class = self::value($event, 'class');
        if ($class !== null) {
            $component->add('CLASS', self::oneOf('class', $class, self::CLASSES));
        }

        return $component;
    }

    /**
     * @param array<string, mixed> $event
     * @return list<array{0: string, 1: DateTimeImmutable, 2: array<string, string>}>|null
     *         DTSTART and optional DTEND, or null without start and end
     */
    private function occurrence(array $event): ?array
    {
        $start = self::value($event, 'start');
        $end = self::value($event, 'end');

        if ($start === null && $end === null) {
            return null;
        }

        $duration = self::value($event, 'duration');
        $duration = $end === null && $duration !== null ? DateParser::duration($duration, 'duration') : null;

        $allDay = DateParser::isDate($start ?? $end);
        if ($start !== null && $end !== null && DateParser::isDate($end) !== $allDay) {
            throw new InvalidArgumentException('"start" and "end" must both be Y-m-d dates (all-day) or both date-times.');
        }

        return $allDay
            ? $this->allDay($start, $end, $duration)
            : $this->timed($start, $end, $duration);
    }

    /**
     * @return list<array{0: string, 1: DateTimeImmutable, 2: array<string, string>}>
     */
    private function allDay(?string $start, ?string $end, ?DateInterval $duration): array
    {
        $firstDay = DateParser::date($start ?? $end, $start !== null ? 'start' : 'end');

        if ($end !== null) {
            $dayAfter = DateParser::date($end, 'end')->modify('+1 day');
        } elseif ($duration !== null) {
            if ($duration->h !== 0 || $duration->i !== 0 || $duration->s !== 0 || $duration->f !== 0.0) {
                throw new InvalidArgumentException('"duration" of an all-day event must be whole days.');
            }
            $dayAfter = $firstDay->add($duration);
        } else {
            $dayAfter = $firstDay->modify('+1 day');
        }

        if ($dayAfter <= $firstDay) {
            throw new InvalidArgumentException(sprintf(
                'The event ends before it starts (%s to %s, end inclusive).',
                $firstDay->format('Y-m-d'),
                $dayAfter->modify('-1 day')->format('Y-m-d'),
            ));
        }

        return [
            ['DTSTART', $firstDay, ['VALUE' => 'DATE']],
            ['DTEND', $dayAfter, ['VALUE' => 'DATE']],
        ];
    }

    /**
     * @return list<array{0: string, 1: DateTimeImmutable, 2: array<string, string>}>
     */
    private function timed(mixed $start, mixed $end, ?DateInterval $duration): array
    {
        $begin = $this->dates->dateTime($start ?? $end, $start !== null ? 'start' : 'end');

        if ($end !== null) {
            $finish = $this->dates->dateTime($end, 'end');
        } elseif ($duration !== null) {
            $finish = $begin->add($duration);
        } else {
            $finish = $begin;
        }

        if ($finish < $begin) {
            throw new InvalidArgumentException(sprintf(
                'The event ends before it starts (%s to %s).',
                $begin->format(DATE_ATOM),
                $finish->format(DATE_ATOM),
            ));
        }

        $occurrence = [['DTSTART', self::utc($begin), []]];
        if ($finish->getTimestamp() > $begin->getTimestamp()) {
            $occurrence[] = ['DTEND', self::utc($finish), []];
        }

        return $occurrence;
    }

    /**
     * Date-times are written in UTC, so the calendar needs no VTIMEZONE components.
     */
    private static function utc(DateTimeImmutable $dateTime): DateTimeImmutable
    {
        return $dateTime->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @param array<string, mixed> $feature
     * @return array{0: string, 1: string}|null latitude and longitude with six decimal places
     */
    private function geo(mixed $geo, array $feature): ?array
    {
        if ($geo === false || $geo === null) {
            return null;
        }

        if ($geo === true) {
            $point = Geometry::representativePoint($feature['geometry'] ?? null);
            if ($point === null) {
                return null;
            }

            [$longitude, $latitude] = $point;
            if (abs($latitude) > 90 || abs($longitude) > 180) {
                throw new InvalidArgumentException(sprintf(
                    'The feature geometry is not WGS 84 longitude/latitude (%s, %s); reproject it to EPSG:4326 or pass "geo" explicitly.',
                    $longitude,
                    $latitude,
                ));
            }

            return self::position($latitude, $longitude);
        }

        if (
            !is_array($geo)
            || !array_is_list($geo)
            || count($geo) !== 2
            || !(is_int($geo[0]) || is_float($geo[0]))
            || !(is_int($geo[1]) || is_float($geo[1]))
        ) {
            throw new InvalidArgumentException('"geo" must be true, false or [latitude, longitude], got ' . DateParser::describe($geo) . '.');
        }

        return self::position((float) $geo[0], (float) $geo[1]);
    }

    /**
     * RFC 5545 asks receivers to accept six decimal places, about 0.1 m.
     *
     * @return array{0: string, 1: string}
     */
    private static function position(float $latitude, float $longitude): array
    {
        if (abs($latitude) > 90 || abs($longitude) > 180) {
            throw new InvalidArgumentException(sprintf(
                '"geo" latitude must be a value between -90 and 90 and longitude between -180 and 180, got %s, %s.',
                $latitude,
                $longitude,
            ));
        }

        return [sprintf('%.6F', $latitude), sprintf('%.6F', $longitude)];
    }

    /**
     * The value of a key, with an empty string read as missing.
     *
     * @param array<string, mixed> $event
     */
    private static function value(array $event, string $key): mixed
    {
        $value = $event[$key] ?? null;

        return $value === '' ? null : $value;
    }

    private static function text(mixed $value, string $key): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            return Text::clean((string) $value);
        }

        throw new InvalidArgumentException(sprintf('"%s" must be a string, got %s.', $key, get_debug_type($value)));
    }

    /**
     * URL values are URIs (RFC 5545, section 3.8.4.6), not TEXT, so they are not escaped.
     * Characters that RFC 3986 does not allow in a URI are percent-encoded.
     */
    private static function uri(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('"url" must be a string, got ' . get_debug_type($value) . '.');
        }

        $encoded = (string) preg_replace_callback(
            '/%(?![0-9A-Fa-f]{2})|[^\x21-\x7E]|["<>\\\\^`{|}]/',
            static fn(array $match): string => rawurlencode($match[0]),
            $value,
        );

        if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:./', $encoded) !== 1) {
            throw new InvalidArgumentException('"url" is not a valid URI: "' . $value . '".');
        }

        return $encoded;
    }

    /**
     * @return list<string>
     */
    private static function categories(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (is_string($value)) {
            $value = [$value];
        }

        if (!is_array($value)) {
            throw new InvalidArgumentException('"categories" must be a list of strings, got ' . get_debug_type($value) . '.');
        }

        $categories = [];
        foreach ($value as $category) {
            $text = self::text($category, 'categories');
            if ($text !== null) {
                $categories[] = $text;
            }
        }

        return $categories;
    }

    private static function status(mixed $value): string
    {
        return self::oneOf('status', $value, self::STATUSES);
    }

    /**
     * @param array<string, string> $allowed lower-case input => iCalendar value
     */
    private static function oneOf(string $key, mixed $value, array $allowed): string
    {
        $match = is_string($value) ? ($allowed[strtolower($value)] ?? null) : null;

        if ($match === null) {
            throw new InvalidArgumentException(sprintf(
                '"%s" must be one of %s, got %s.',
                $key,
                implode(', ', array_keys($allowed)),
                DateParser::describe($value),
            ));
        }

        return $match;
    }
}
