<?php

declare(strict_types=1);

namespace OpenMapsight\pulpics;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;

/**
 * Writes each decoded GeoJSON FeatureCollection as one iCalendar file.
 *
 * Sets `icsEvents` (events written) and `icsSkipped` (events without start and end)
 * on every emitted file.
 */
class FromGeoJsonHandler extends AbstractHandler
{
    public const DEFAULT_PRODUCT_ID = '-//Open Mapsight//Pulp ICS//EN';
    public const EMPTY_CALENDAR_ALLOW = 'allow';
    public const EMPTY_CALENDAR_TIMEZONE = 'timezone';

    private const OPTION_KEYS = ['fileName', 'emptyCalendar', 'timeZone', 'dtstamp'];
    private const CALENDAR_KEYS = ['prodId', 'name', 'description', 'refreshInterval', 'method'];

    private readonly Closure $featureToEvent;
    private readonly array|Closure $calendar;
    private readonly ?Closure $fileName;
    private readonly string $emptyCalendar;
    private readonly DateParser $dates;
    private readonly ?DateTimeImmutable $dtstamp;

    /**
     * @param callable(array $feature, array $collection): ?array $featureToEvent
     * @param array<string, mixed>|callable(array $collection, File $file): array<string, mixed> $calendar
     * @param array<string, mixed> $options
     */
    public function __construct(callable $featureToEvent, array|callable $calendar = [], array $options = [])
    {
        parent::__construct();

        $unknown = array_diff(array_keys($options), self::OPTION_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown option(s) "%s"; supported: %s.',
                implode('", "', $unknown),
                implode(', ', self::OPTION_KEYS),
            ));
        }

        $this->featureToEvent = $featureToEvent(...);
        // An array callable such as [$feeds, 'calendar'] is an array too; settings arrays have string keys.
        $this->calendar = is_callable($calendar) ? $calendar(...) : self::calendarSettings($calendar);

        $fileName = $options['fileName'] ?? null;
        if ($fileName !== null && !is_callable($fileName)) {
            throw new InvalidArgumentException('Option "fileName" must be a callable(File): string.');
        }
        $this->fileName = $fileName === null ? null : $fileName(...);

        $emptyCalendar = $options['emptyCalendar'] ?? self::EMPTY_CALENDAR_TIMEZONE;
        if (!in_array($emptyCalendar, [self::EMPTY_CALENDAR_ALLOW, self::EMPTY_CALENDAR_TIMEZONE], true)) {
            throw new InvalidArgumentException(sprintf(
                'Option "emptyCalendar" must be "%s" or "%s", got %s.',
                self::EMPTY_CALENDAR_TIMEZONE,
                self::EMPTY_CALENDAR_ALLOW,
                DateParser::describe($emptyCalendar),
            ));
        }
        $this->emptyCalendar = $emptyCalendar;

        $this->dates = new DateParser(self::timeZone($options['timeZone'] ?? null));
        $this->dtstamp = isset($options['dtstamp']) ? $this->dates->dateTime($options['dtstamp'], 'dtstamp') : null;
    }

    public function onFile(File $file): void
    {
        $collection = $file->content;

        if (!is_array($collection) || ($collection['type'] ?? null) !== 'FeatureCollection' || !is_array($collection['features'] ?? null)) {
            throw new RuntimeException(sprintf(
                'Expected a decoded GeoJSON FeatureCollection in "%s"; decode JSON first, e.g. with PulpJSON::decodeJSON().',
                $file->fileName,
            ));
        }

        try {
            $calendar = is_array($this->calendar)
                ? $this->calendar
                : self::calendarSettings(self::assertArray(($this->calendar)($collection, $file), 'The calendar callable'));
            $defaultStamp = $this->defaultStamp($collection);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException(sprintf('"%s": %s', $file->fileName, $exception->getMessage()), 0, $exception);
        }

        $document = self::calendar($calendar);
        $builder = new EventBuilder($document, $this->dates);
        $events = 0;
        $uids = [];
        $skipped = 0;

        foreach ($collection['features'] as $index => $feature) {
            try {
                $event = ($this->featureToEvent)(self::assertArray($feature, 'The feature'), $collection);
                if ($event === null) {
                    continue;
                }

                $event = self::assertArray($event, 'The feature-to-event callable');
                $component = $builder->build($event, $feature, $defaultStamp);
                if ($component === null) {
                    $skipped++;
                    continue;
                }

                $uid = EventBuilder::uid($event);
                if (isset($uids[$uid])) {
                    throw new InvalidArgumentException(sprintf('Duplicate uid "%s" (first used by feature %s).', $uid, $uids[$uid]));
                }
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException(
                    sprintf('Feature %s in "%s": %s', $index, $file->fileName, $exception->getMessage()),
                    0,
                    $exception,
                );
            }

            $uids[$uid] = $index;
            $document->add($component);
            $events++;
        }

        if ($events === 0 && $this->emptyCalendar === self::EMPTY_CALENDAR_TIMEZONE) {
            $document->add(self::utcTimeZone($document));
        }

        $fileName = $this->outputFileName($file);

        $file->content = $document->serialize();
        $file->fileName = $fileName;
        $file->icsEvents = $events;
        $file->icsSkipped = $skipped;

        $this->pushFile($file);
    }

    /**
     * @param array{prodId: string, name: ?string, description: ?string, refreshInterval: ?string, method: ?string} $settings
     */
    private static function calendar(array $settings): VCalendar
    {
        // VERSION and CALSCALE come from the sabre/vobject defaults.
        $calendar = new VCalendar(['PRODID' => $settings['prodId']]);

        if ($settings['method'] !== null) {
            $calendar->add('METHOD', $settings['method']);
        }

        foreach (['name' => 'X-WR-CALNAME', 'description' => 'X-WR-CALDESC'] as $key => $name) {
            if ($settings[$key] !== null) {
                $calendar->add($calendar->createProperty($name, Text::clean($settings[$key]), null, 'TEXT'));
            }
        }

        if ($settings['refreshInterval'] !== null) {
            $calendar->add('REFRESH-INTERVAL', $settings['refreshInterval'], ['VALUE' => 'DURATION']);
            $calendar->add($calendar->createProperty('X-PUBLISHED-TTL', $settings['refreshInterval'], null, 'DURATION'));
        }

        return $calendar;
    }

    /**
     * RFC 5545 requires at least one component. An unused UTC time zone satisfies that
     * without showing anything in a calendar client.
     */
    private static function utcTimeZone(VCalendar $calendar): Component
    {
        $standard = $calendar->createComponent('STANDARD', null, false);
        $standard->add('DTSTART', '19700101T000000');
        $standard->add('TZNAME', 'UTC');
        $standard->add('TZOFFSETTO', '+0000');
        $standard->add('TZOFFSETFROM', '+0000');

        $timeZone = $calendar->createComponent('VTIMEZONE', null, false);
        $timeZone->add('TZID', 'UTC');
        $timeZone->add($standard);

        return $timeZone;
    }

    /**
     * DTSTAMP for events without their own: the collection's buildTimestamp, the dtstamp
     * option, or the current time.
     *
     * @param array<string, mixed> $collection
     */
    private function defaultStamp(array $collection): DateTimeImmutable
    {
        if (isset($collection['buildTimestamp'])) {
            return $this->dates->dateTime($collection['buildTimestamp'], 'buildTimestamp');
        }

        return $this->dtstamp ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function outputFileName(File $file): string
    {
        if ($this->fileName !== null) {
            $fileName = ($this->fileName)($file);
            if (!is_string($fileName) || $fileName === '') {
                throw new RuntimeException('Option "fileName" must return a non-empty string, got ' . DateParser::describe($fileName) . '.');
            }

            return $fileName;
        }

        $base = preg_replace('/\.(geo)?json$/i', '', (string) $file->fileName);

        return $base . '.ics';
    }

    /**
     * @param array<string, mixed> $calendar
     * @return array{prodId: string, name: ?string, description: ?string, refreshInterval: ?string, method: ?string}
     */
    private static function calendarSettings(array $calendar): array
    {
        $unknown = array_diff(array_keys($calendar), self::CALENDAR_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Unknown calendar key(s) "%s"; supported: %s.',
                implode('", "', $unknown),
                implode(', ', self::CALENDAR_KEYS),
            ));
        }

        $method = array_key_exists('method', $calendar) ? $calendar['method'] : 'PUBLISH';
        if ($method !== null && (!is_string($method) || preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $method) !== 1)) {
            throw new InvalidArgumentException('Calendar "method" must be an iCalendar method name such as PUBLISH, or null, got ' . DateParser::describe($method) . '.');
        }

        return [
            'prodId' => self::optionalString($calendar, 'prodId') ?? self::DEFAULT_PRODUCT_ID,
            'name' => self::optionalString($calendar, 'name'),
            'description' => self::optionalString($calendar, 'description'),
            'refreshInterval' => isset($calendar['refreshInterval']) ? self::refreshInterval($calendar['refreshInterval']) : null,
            'method' => $method === null ? null : strtoupper($method),
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function optionalString(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Calendar "%s" must be a string, got %s.', $key, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * The interval as an iCalendar duration (RFC 5545, section 3.3.6), which has no years
     * or months. Weeks are written as days.
     */
    private static function refreshInterval(mixed $value): string
    {
        $interval = DateParser::duration($value, 'refreshInterval');

        if ($interval->y !== 0 || $interval->m !== 0) {
            throw new InvalidArgumentException('Calendar "refreshInterval" must not use years or months; use weeks, days, hours, minutes or seconds.');
        }

        $base = new DateTimeImmutable('@0');
        if ($interval->invert === 1 || $base->add($interval) <= $base) {
            throw new InvalidArgumentException('Calendar "refreshInterval" must be positive.');
        }

        $time = ($interval->h !== 0 ? $interval->h . 'H' : '')
            . ($interval->i !== 0 ? $interval->i . 'M' : '')
            . ($interval->s !== 0 ? $interval->s . 'S' : '');

        return 'P' . ($interval->d !== 0 ? $interval->d . 'D' : '') . ($time !== '' ? 'T' . $time : '');
    }

    private static function timeZone(mixed $value): DateTimeZone
    {
        if ($value instanceof DateTimeZone) {
            return $value;
        }

        if ($value === null) {
            return new DateTimeZone(date_default_timezone_get());
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Option "timeZone" must be a time zone name or DateTimeZone, got ' . get_debug_type($value) . '.');
        }

        try {
            return new DateTimeZone($value);
        } catch (Exception $exception) {
            throw new InvalidArgumentException('Option "timeZone" is not a valid time zone: "' . $value . '".', 0, $exception);
        }
    }

    private static function assertArray(mixed $value, string $what): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('%s must be an array, got %s.', $what, get_debug_type($value)));
        }

        return $value;
    }
}
