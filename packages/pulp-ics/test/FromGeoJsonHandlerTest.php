<?php

declare(strict_types=1);

namespace OpenMapsight\pulpics\dev\test;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpICS;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

class FromGeoJsonHandlerTest extends TestCase
{
    private const STAMP = '2026-04-01T12:00:00+0200';

    public function testAllDaySingleDayEndsOnTheNextDay(): void
    {
        $event = $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01']);

        self::assertSame(['VALUE' => 'DATE'], $event['DTSTART'][0]['params']);
        self::assertSame('20260501', $event['DTSTART'][0]['value']);
        self::assertSame(['VALUE' => 'DATE'], $event['DTEND'][0]['params']);
        self::assertSame('20260502', $event['DTEND'][0]['value']);
    }

    public function testAllDayRangeWritesTheExclusiveEnd(): void
    {
        $event = $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01', 'end' => '2026-05-03']);
        self::assertSame('20260501', $event['DTSTART'][0]['value']);
        self::assertSame('20260504', $event['DTEND'][0]['value']);

        $event = $this->singleEvent(['uid' => 'b', 'start' => '2026-12-30', 'end' => '2026-12-31']);
        self::assertSame('20270101', $event['DTEND'][0]['value']);

        $event = $this->singleEvent(['uid' => 'c', 'start' => '2026-03-28', 'end' => '2026-03-29']);
        self::assertSame('20260330', $event['DTEND'][0]['value'], 'A DST change must not shift dates.');

        $event = $this->singleEvent(['uid' => 'd', 'start' => '2026-05-01', 'end' => '2026-05-01']);
        self::assertSame('20260502', $event['DTEND'][0]['value']);
    }

    public function testStartWithDuration(): void
    {
        $event = $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01T10:00:00+02:00', 'duration' => 'PT1H30M']);
        self::assertSame('20260501T080000Z', $event['DTSTART'][0]['value']);
        self::assertSame('20260501T093000Z', $event['DTEND'][0]['value']);

        $event = $this->singleEvent(['uid' => 'b', 'start' => '2026-05-01', 'duration' => 'P3D']);
        self::assertSame('20260501', $event['DTSTART'][0]['value']);
        self::assertSame('20260504', $event['DTEND'][0]['value']);

        $event = $this->singleEvent(['uid' => 'c', 'start' => '2026-05-01', 'end' => '2026-05-02', 'duration' => 'P10D']);
        self::assertSame('20260503', $event['DTEND'][0]['value'], '"end" wins over "duration".');
    }

    public function testEndOnly(): void
    {
        $event = $this->singleEvent(['uid' => 'a', 'end' => '2026-05-03']);
        self::assertSame('20260503', $event['DTSTART'][0]['value']);
        self::assertSame('20260504', $event['DTEND'][0]['value']);

        $event = $this->singleEvent(['uid' => 'b', 'end' => '2026-05-03T18:00:00Z']);
        self::assertSame('20260503T180000Z', $event['DTSTART'][0]['value']);
        self::assertArrayNotHasKey('DTEND', $event);
    }

    public function testTimedEventsWithoutALaterSecondOmitDtend(): void
    {
        foreach ([[], ['duration' => 'PT0S'], ['end' => '2026-05-01T10:00:00.900Z']] as $fields) {
            $event = $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01T10:00:00.100Z'] + $fields);
            self::assertSame('20260501T100000Z', $event['DTSTART'][0]['value']);
            self::assertArrayNotHasKey('DTEND', $event);
        }
    }

    public function testUrlEncodesOnlyStrayPercentSigns(): void
    {
        $event = $this->singleEvent([
            'uid' => 'a',
            'start' => '2026-05-01',
            'url' => 'https://example.org/a%2Fb%3f%GG%1?discount=50%',
        ]);
        self::assertSame('https://example.org/a%2Fb%3f%25GG%251?discount=50%25', $event['URL'][0]['value']);
    }

    public function testTimedEventsAreWrittenInUtc(): void
    {
        $event = $this->singleEvent([
            'uid' => 'a',
            'start' => new DateTimeImmutable('2026-07-01 09:00:00', new DateTimeZone('America/New_York')),
            'end' => '2026-07-01T15:30:00Z',
        ]);
        self::assertSame([], $event['DTSTART'][0]['params']);
        self::assertSame('20260701T130000Z', $event['DTSTART'][0]['value']);
        self::assertSame('20260701T153000Z', $event['DTEND'][0]['value']);

        $event = $this->singleEvent(
            ['uid' => 'b', 'start' => '2026-01-15T09:00', 'end' => '2026-01-15 10:00:00'],
            options: ['timeZone' => 'Europe/Berlin'],
        );
        self::assertSame('20260115T080000Z', $event['DTSTART'][0]['value']);
        self::assertSame('20260115T090000Z', $event['DTEND'][0]['value']);
    }

    public function testSkipsAndCountsEventsWithoutDates(): void
    {
        $file = $this->runHandler(
            static fn(array $feature): ?array => match ($feature['properties']['id']) {
                'filtered' => null,
                'undated' => ['uid' => 'undated', 'summary' => 'No dates'],
                'blank' => ['uid' => 'blank', 'start' => '', 'end' => '', 'duration' => '', 'status' => '', 'url' => ''],
                default => ['uid' => $feature['properties']['id'], 'start' => '2026-05-01'],
            },
            $this->collection([
                $this->feature('first'),
                $this->feature('undated'),
                $this->feature('blank'),
                $this->feature('filtered'),
                $this->feature('last'),
            ]),
        );

        self::assertSame(2, $file->icsEvents);
        self::assertSame(2, $file->icsSkipped);
        self::assertSame(['first', 'last'], array_map(
            static fn(array $event): string => $event['UID'][0]['value'],
            $this->parse($file->content)['events'],
        ));
    }

    public function testKeepsFeatureOrder(): void
    {
        $ids = ['c', 'a', 'b', 'e', 'd'];
        $file = $this->runHandler(
            static fn(array $feature): array => ['uid' => $feature['properties']['id'], 'start' => '2026-05-01'],
            $this->collection(array_map(fn(string $id): array => $this->feature($id), $ids)),
        );

        self::assertSame($ids, array_map(
            static fn(array $event): string => $event['UID'][0]['value'],
            $this->parse($file->content)['events'],
        ));
    }

    public function testFoldsLongUnicodeTextAtOctetBoundaries(): void
    {
        $description = str_repeat('Grünfläche – Übersicht 🌳 Straßenfest ', 12);
        $ics = $this->runHandler(
            static fn(): array => ['uid' => 'a', 'start' => '2026-05-01', 'description' => $description],
        )->content;

        $lines = explode("\r\n", substr($ics, 0, -2));
        self::assertGreaterThan(5, count(array_filter($lines, static fn(string $line): bool => str_starts_with($line, ' '))));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(75, strlen($line), $line);
            self::assertTrue(mb_check_encoding($line, 'UTF-8'), 'Folding must not split a UTF-8 sequence: ' . bin2hex($line));
        }

        self::assertSame($description, $this->singleEventOf($ics)['DESCRIPTION'][0]['text']);
    }

    public function testUsesCrlfLineEndingsOnly(): void
    {
        $ics = $this->runHandler(static fn(): array => ['uid' => 'a', 'start' => '2026-05-01', 'description' => "one\ntwo\r\nthree"])->content;

        self::assertStringStartsWith("BEGIN:VCALENDAR\r\n", $ics);
        self::assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        self::assertSame(substr_count($ics, "\n"), substr_count($ics, "\r\n"));
        self::assertSame(substr_count($ics, "\r"), substr_count($ics, "\r\n"));
    }

    public function testEscapesText(): void
    {
        $summary = 'Market, north; "big" \\ west';
        $description = "Line one\nLine two\r\nLine three\rLine four";
        $location = 'C:\\new\\nfolder\\' . "\n" . 'next';

        $ics = $this->runHandler(static fn(): array => [
            'uid' => 'a,b;c',
            'start' => '2026-05-01',
            'summary' => $summary,
            'description' => $description,
            'location' => $location,
        ])->content;
        $event = $this->singleEventOf($ics);

        self::assertSame('Market\\, north\\; "big" \\\\ west', $event['SUMMARY'][0]['value']);
        self::assertSame('Line one\\nLine two\\nLine three\\nLine four', $event['DESCRIPTION'][0]['value']);
        self::assertSame('C:\\\\new\\\\nfolder\\\\\\nnext', $event['LOCATION'][0]['value']);
        self::assertSame('a\\,b\\;c', $event['UID'][0]['value']);

        self::assertSame($summary, $event['SUMMARY'][0]['text']);
        self::assertSame("Line one\nLine two\nLine three\nLine four", $event['DESCRIPTION'][0]['text']);
        self::assertSame($location, $event['LOCATION'][0]['text']);
    }

    public function testRemovesControlCharacters(): void
    {
        $event = $this->singleEvent(['uid' => "a\x01", 'start' => '2026-05-01', 'summary' => "Tab\tand\x00 bell\x07\x7F"]);

        self::assertSame('a', $event['UID'][0]['value']);
        self::assertSame("Tab\tand bell", $event['SUMMARY'][0]['text']);
    }

    public function testOutputIsValidForAnICalendarReader(): void
    {
        $ics = $this->runHandler(
            static fn(array $feature): array => [
                'uid' => 'event-1@example.org',
                'summary' => 'Market, north; "big" \\ west',
                'description' => "Line one\nLine two \\n literal",
                'location' => 'Main Street 1',
                'start' => '2026-05-01T10:00:00+02:00',
                'duration' => 'PT2H',
                'url' => 'https://example.org/events?ids=1,2;3',
                'status' => 'confirmed',
                'categories' => ['Culture', 'Food, drinks'],
            ],
            calendar: ['name' => 'Events, north', 'description' => 'Synthetic', 'refreshInterval' => 'PT6H'],
        )->content;

        $calendar = Reader::read($ics);
        self::assertInstanceOf(VCalendar::class, $calendar);
        self::assertSame([], array_map(static fn(array $warning): string => $warning['message'], $calendar->validate()));

        $event = $calendar->VEVENT;
        self::assertSame('Market, north; "big" \\ west', (string) $event->SUMMARY);
        self::assertSame("Line one\nLine two \\n literal", (string) $event->DESCRIPTION);
        self::assertSame(['Culture', 'Food, drinks'], $event->CATEGORIES->getParts());
        self::assertSame('2026-05-01T08:00:00+00:00', $event->DTSTART->getDateTime()->format(DATE_ATOM));
        self::assertSame('https://example.org/events?ids=1,2;3', (string) $event->URL);
        self::assertSame('Events, north', (string) $calendar->{'X-WR-CALNAME'});
    }

    public function testDerivesGeoFromTheGeometry(): void
    {
        $collection = $this->collection([
            $this->feature('point', ['type' => 'Point', 'coordinates' => [1.5, 45.25]]),
            $this->feature('line', ['type' => 'LineString', 'coordinates' => [[1.1, 45.1], [1.2, 45.2]]]),
            $this->feature('polygon', ['type' => 'Polygon', 'coordinates' => [[[2.5, 44.5], [2.6, 44.5], [2.6, 44.6], [2.5, 44.5]]]]),
            $this->feature('collection', ['type' => 'GeometryCollection', 'geometries' => [
                ['type' => 'LineString', 'coordinates' => [[3.0, 46.0], [3.1, 46.1]]],
                ['type' => 'Point', 'coordinates' => [3.5, 46.5]],
            ]]),
            $this->feature('collection-without-point', ['type' => 'GeometryCollection', 'geometries' => [
                ['type' => 'MultiLineString', 'coordinates' => [[[4.0, 47.0], [4.1, 47.1]]]],
            ]]),
            $this->feature('explicit', ['type' => 'Point', 'coordinates' => [1.5, 45.25]]),
            $this->feature('disabled', ['type' => 'Point', 'coordinates' => [1.5, 45.25]]),
            $this->feature('no-geometry', null),
        ]);

        $events = $this->parse($this->runHandler(
            static fn(array $feature): array => [
                'uid' => $feature['properties']['id'],
                'start' => '2026-05-01',
                'geo' => match ($feature['properties']['id']) {
                    'explicit' => [-12.345678, 123.456789],
                    'disabled' => false,
                    default => true,
                },
            ],
            $collection,
        )->content)['events'];

        $geo = [];
        foreach ($events as $event) {
            $geo[$event['UID'][0]['value']] = $event['GEO'][0]['value'] ?? null;
        }

        self::assertSame([
            'point' => '45.250000;1.500000',
            'line' => '45.100000;1.100000',
            'polygon' => '44.500000;2.500000',
            'collection' => '46.500000;3.500000',
            'collection-without-point' => '47.000000;4.000000',
            'explicit' => '-12.345678;123.456789',
            'disabled' => null,
            'no-geometry' => null,
        ], $geo);
    }

    public function testCategoriesStatusAndUrl(): void
    {
        $event = $this->singleEvent([
            'uid' => 'a',
            'start' => '2026-05-01',
            'categories' => ['Culture', 'Food, drinks', '', 'Ä\\Ö'],
            'status' => 'Cancelled',
            'url' => 'https://example.org/events/straße 1?ids=1,2;3&q={a|b}',
        ]);

        self::assertSame('Culture,Food\\, drinks,Ä\\\\Ö', $event['CATEGORIES'][0]['value']);
        self::assertSame('CANCELLED', $event['STATUS'][0]['value']);
        self::assertSame('https://example.org/events/stra%C3%9Fe%201?ids=1,2;3&q=%7Ba%7Cb%7D', $event['URL'][0]['value']);

        foreach (['confirmed' => 'CONFIRMED', 'tentative' => 'TENTATIVE'] as $status => $expected) {
            self::assertSame($expected, $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01', 'status' => $status])['STATUS'][0]['value']);
        }
    }

    public function testTransparencyAndClass(): void
    {
        $event = $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01', 'transparent' => true, 'class' => 'Public']);
        self::assertSame('TRANSPARENT', $event['TRANSP'][0]['value']);
        self::assertSame('PUBLIC', $event['CLASS'][0]['value']);

        $event = $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01', 'transparent' => false, 'class' => 'confidential']);
        self::assertSame('OPAQUE', $event['TRANSP'][0]['value']);
        self::assertSame('CONFIDENTIAL', $event['CLASS'][0]['value']);

        $event = $this->singleEvent(['uid' => 'a', 'start' => '2026-05-01']);
        self::assertArrayNotHasKey('TRANSP', $event);
        self::assertArrayNotHasKey('CLASS', $event);
    }

    public function testOutputIsDeterministic(): void
    {
        $collection = $this->collection([$this->feature('a'), $this->feature('b')], ['buildTimestamp' => self::STAMP]);
        $map = static fn(array $feature): array => ['uid' => $feature['properties']['id'], 'start' => '2026-05-01', 'summary' => 'Same'];

        $first = $this->runHandler($map, $collection)->content;
        $second = $this->runHandler($map, $collection)->content;

        self::assertSame($first, $second);
        foreach ($this->parse($first)['events'] as $event) {
            self::assertSame('20260401T100000Z', $event['DTSTAMP'][0]['value']);
        }
    }

    public function testDtstampSources(): void
    {
        $map = static fn(array $feature): array => ['uid' => $feature['properties']['id'], 'start' => '2026-05-01'] + (
            $feature['properties']['id'] === 'own' ? ['dtstamp' => '2026-03-01T08:00:00Z'] : []
        );
        $features = [$this->feature('own'), $this->feature('default')];

        $stamps = fn(array $collection, array $options = []): array => array_map(
            static fn(array $event): string => $event['DTSTAMP'][0]['value'],
            $this->parse($this->runHandler($map, $collection, [], $options)->content)['events'],
        );

        self::assertSame(
            ['20260301T080000Z', '20260401T100000Z'],
            $stamps($this->collection($features, ['buildTimestamp' => self::STAMP]), ['dtstamp' => '2020-01-01T00:00:00Z']),
        );
        self::assertSame(
            ['20260301T080000Z', '20200101T000000Z'],
            $stamps($this->collection($features), ['dtstamp' => new DateTimeImmutable('2020-01-01T00:00:00Z')]),
        );

        $before = gmdate('Ymd\THis\Z', time() - 1);
        [, $now] = $stamps($this->collection($features));
        self::assertGreaterThanOrEqual($before, $now);
        self::assertLessThanOrEqual(gmdate('Ymd\THis\Z', time() + 1), $now);
    }

    public function testCalendarProperties(): void
    {
        $calls = [];
        $file = $this->runHandler(
            static fn(array $feature): array => ['uid' => 'a', 'start' => '2026-05-01'],
            $this->collection([$this->feature('a')], ['name' => 'Area 7']),
            static function (array $collection, File $file) use (&$calls): array {
                $calls[] = $file->fileName;

                return [
                    'prodId' => '-//Example//Events//EN',
                    'name' => 'Events, ' . $collection['name'],
                    'description' => "Synthetic\nevents",
                    'refreshInterval' => 'PT12H',
                    'method' => 'publish',
                ];
            },
        );

        self::assertSame(['area.geojson'], $calls);
        $calendar = $this->parse($file->content)['calendar'];
        self::assertSame('-//Example//Events//EN', $calendar['PRODID'][0]['value']);
        self::assertSame('2.0', $calendar['VERSION'][0]['value']);
        self::assertSame('GREGORIAN', $calendar['CALSCALE'][0]['value']);
        self::assertSame('PUBLISH', $calendar['METHOD'][0]['value']);
        self::assertSame('Events, Area 7', $calendar['X-WR-CALNAME'][0]['text']);
        self::assertSame("Synthetic\nevents", $calendar['X-WR-CALDESC'][0]['text']);
        self::assertSame(['VALUE' => 'DURATION'], $calendar['REFRESH-INTERVAL'][0]['params']);
        self::assertSame('PT12H', $calendar['REFRESH-INTERVAL'][0]['value']);
        self::assertSame('PT12H', $calendar['X-PUBLISHED-TTL'][0]['value']);
    }

    public function testCalendarAcceptsAnArrayCallable(): void
    {
        $calendars = new class {
            public function forFile(array $collection, File $file): array
            {
                return ['name' => 'Events ' . basename($file->fileName, '.geojson')];
            }
        };

        $calendar = $this->parse($this->runHandler(
            static fn(): array => ['uid' => 'a', 'start' => '2026-05-01'],
            calendar: [$calendars, 'forFile'],
        )->content)['calendar'];

        self::assertSame('Events area', $calendar['X-WR-CALNAME'][0]['text']);
    }

    public function testCalendarDefaults(): void
    {
        $calendar = $this->parse($this->runHandler(static fn(): array => ['uid' => 'a', 'start' => '2026-05-01'])->content)['calendar'];

        self::assertSame('-//Open Mapsight//Pulp ICS//EN', $calendar['PRODID'][0]['value']);
        self::assertSame('PUBLISH', $calendar['METHOD'][0]['value']);
        self::assertArrayNotHasKey('X-WR-CALNAME', $calendar);
        self::assertArrayNotHasKey('REFRESH-INTERVAL', $calendar);
        self::assertArrayNotHasKey('X-PUBLISHED-TTL', $calendar);

        $calendar = $this->parse($this->runHandler(
            static fn(): array => ['uid' => 'a', 'start' => '2026-05-01'],
            calendar: ['method' => null, 'refreshInterval' => 'P1W'],
        )->content)['calendar'];
        self::assertArrayNotHasKey('METHOD', $calendar);
        self::assertSame('P7D', $calendar['REFRESH-INTERVAL'][0]['value']);
    }

    public function testEmptyCollection(): void
    {
        $file = $this->runHandler(static fn(): array => [], $this->collection([], ['buildTimestamp' => self::STAMP]));

        self::assertSame(0, $file->icsEvents);
        self::assertSame(0, $file->icsSkipped);
        self::assertSame(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Open Mapsight//Pulp ICS//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n"
            . "BEGIN:VTIMEZONE\r\nTZID:UTC\r\nBEGIN:STANDARD\r\nDTSTART:19700101T000000\r\nTZNAME:UTC\r\n"
            . "TZOFFSETTO:+0000\r\nTZOFFSETFROM:+0000\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n",
            $file->content,
        );

        $file = $this->runHandler(
            static fn(): array => ['uid' => 'undated'],
            $this->collection([$this->feature('a')]),
            options: ['emptyCalendar' => 'allow'],
        );

        self::assertSame(0, $file->icsEvents);
        self::assertSame(1, $file->icsSkipped);
        self::assertSame(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Open Mapsight//Pulp ICS//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\nEND:VCALENDAR\r\n",
            $file->content,
        );

        $file = $this->runHandler(static fn(): array => ['uid' => 'a', 'start' => '2026-05-01']);
        self::assertStringNotContainsString('VTIMEZONE', $file->content, 'Calendars with events need no placeholder.');
    }

    public function testFileNames(): void
    {
        $map = static fn(): array => ['uid' => 'a', 'start' => '2026-05-01'];
        $names = [
            'events/area-1.geojson' => 'events/area-1.ics',
            'area.GeoJSON' => 'area.ics',
            'area.json' => 'area.ics',
            'area' => 'area.ics',
            'area.geojson.txt' => 'area.geojson.txt.ics',
        ];

        foreach ($names as $input => $expected) {
            self::assertSame($expected, $this->runHandler($map, fileName: $input)->fileName);
        }

        $file = $this->runHandler($map, options: [
            'fileName' => static fn(File $file): string => 'calendars/' . basename($file->fileName, '.geojson') . '-' . $file->content['name'] . '.ics',
        ], collection: $this->collection([$this->feature('a')], ['name' => 'north']));
        self::assertSame('calendars/area-north.ics', $file->fileName);
    }

    public function testEmitsOneFilePerInputFile(): void
    {
        $files = [];
        foreach (['north', 'south'] as $name) {
            $file = new File($name . '.geojson');
            $file->content = $this->collection([$this->feature($name . '-1'), $this->feature($name . '-2')]);
            $files[] = $file;
        }

        $results = Pulp::start()
            ->pipe(PulpICS::fromGeoJSON(static fn(array $feature): array => ['uid' => $feature['properties']['id'], 'start' => '2026-05-01']))
            ->run($files);

        self::assertSame(['north.ics', 'south.ics'], array_map(static fn(File $file): string => $file->fileName, $results));
        self::assertSame([2, 2], array_map(static fn(File $file): int => $file->icsEvents, $results));
    }

    #[DataProvider('invalidEvents')]
    public function testRejectsInvalidEvents(array $event, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^Feature 0 in "area\.geojson": .*' . preg_quote($message, '/') . '/');

        $this->runHandler(static fn(): array => $event);
    }

    public static function invalidEvents(): array
    {
        return [
            'missing uid' => [['start' => '2026-05-01'], '"uid" must be a non-empty string'],
            'unknown key' => [['uid' => 'a', 'start' => '2026-05-01', 'title' => 'x'], 'Unknown event key(s) "title"'],
            'mixed dates' => [['uid' => 'a', 'start' => '2026-05-01', 'end' => '2026-05-02T10:00:00Z'], 'both be Y-m-d dates'],
            'invalid date' => [['uid' => 'a', 'start' => '2026-02-30'], '"start" is not a valid date'],
            'invalid date-time' => [['uid' => 'a', 'start' => '2026-02-30T10:00:00Z'], '"start" is not a valid date-time'],
            'relative date-time' => [['uid' => 'a', 'start' => 'tomorrow'], '"start" must be a Y-m-d date'],
            'end before start' => [['uid' => 'a', 'start' => '2026-05-03', 'end' => '2026-05-01'], 'ends before it starts'],
            'timed end before start' => [['uid' => 'a', 'start' => '2026-05-03T10:00:00Z', 'end' => '2026-05-03T09:00:00Z'], 'ends before it starts'],
            'partial-day duration' => [['uid' => 'a', 'start' => '2026-05-03', 'duration' => 'PT2H'], 'must be whole days'],
            'invalid duration' => [['uid' => 'a', 'start' => '2026-05-03', 'duration' => '2 days'], 'not a valid ISO 8601 duration'],
            'invalid status' => [['uid' => 'a', 'start' => '2026-05-01', 'status' => 'done'], '"status" must be one of'],
            'invalid transparency' => [['uid' => 'a', 'start' => '2026-05-01', 'transparent' => 'yes'], '"transparent" must be a bool'],
            'invalid class' => [['uid' => 'a', 'start' => '2026-05-01', 'class' => 'secret'], '"class" must be one of'],
            'invalid url' => [['uid' => 'a', 'start' => '2026-05-01', 'url' => 'not a url'], '"url" is not a valid URI'],
            'invalid geo' => [['uid' => 'a', 'start' => '2026-05-01', 'geo' => [52.0]], '"geo" must be true, false or [latitude, longitude]'],
            'geo out of range' => [['uid' => 'a', 'start' => '2026-05-01', 'geo' => [100, 10]], '"geo" latitude must be a value between'],
            'array text' => [['uid' => 'a', 'start' => '2026-05-01', 'summary' => ['x']], '"summary" must be a string'],
        ];
    }

    public function testRejectsProjectedCoordinatesForGeo(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reproject it to EPSG:4326');

        $this->runHandler(
            static fn(): array => ['uid' => 'a', 'start' => '2026-05-01'],
            $this->collection([$this->feature('a', ['type' => 'Point', 'coordinates' => [500000.0, 5000000.0]])]),
        );
    }

    public function testRejectsAnInvalidBuildTimestamp(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"area.geojson": "buildTimestamp" must be a Y-m-d date');

        $this->runHandler(
            static fn(): array => ['uid' => 'a', 'start' => '2026-05-01'],
            $this->collection([$this->feature('a')], ['buildTimestamp' => 'yesterday']),
        );
    }

    public function testRejectsDuplicateUids(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Feature 1 in "area.geojson": Duplicate uid "same" (first used by feature 0).');

        $this->runHandler(
            static fn(): array => ['uid' => 'same', 'start' => '2026-05-01'],
            $this->collection([$this->feature('a'), $this->feature('b')]),
        );
    }

    public function testRejectsContentThatIsNotADecodedFeatureCollection(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected a decoded GeoJSON FeatureCollection in "area.geojson"');

        $file = new File('area.geojson');
        $file->content = '{"type":"FeatureCollection","features":[]}';
        Pulp::start()->pipe(PulpICS::fromGeoJSON(static fn(): null => null))->run($file);
    }

    #[DataProvider('invalidSettings')]
    public function testRejectsInvalidSettings(array $calendar, array $options, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        PulpICS::fromGeoJSON(static fn(): null => null, $calendar, $options);
    }

    public static function invalidSettings(): array
    {
        return [
            'unknown option' => [[], ['filename' => 'x'], 'Unknown option(s) "filename"'],
            'empty calendar mode' => [[], ['emptyCalendar' => 'skip'], 'Option "emptyCalendar" must be "timezone" or "allow"'],
            'time zone' => [[], ['timeZone' => 'Mars/Base'], 'Option "timeZone" is not a valid time zone'],
            'unknown calendar key' => [['title' => 'x'], [], 'Unknown calendar key(s) "title"'],
            'method' => [['method' => 'PUBLISH ME'], [], 'Calendar "method" must be an iCalendar method name'],
            'refresh months' => [['refreshInterval' => 'P1M'], [], 'must not use years or months'],
            'refresh zero' => [['refreshInterval' => 'PT0S'], [], 'must be positive'],
        ];
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $options
     * @return array<string, list<array{params: array<string, string>, value: string, text: string}>>
     */
    private function singleEvent(array $event, array $options = []): array
    {
        return $this->singleEventOf($this->runHandler(static fn(): array => $event, options: $options)->content);
    }

    /**
     * @return array<string, list<array{params: array<string, string>, value: string, text: string}>>
     */
    private function singleEventOf(string $ics): array
    {
        $events = $this->parse($ics)['events'];
        self::assertCount(1, $events);

        return $events[0];
    }

    /**
     * Runs the handler on one file and returns the emitted file.
     *
     * @param array<string, mixed>|callable $calendar
     * @param array<string, mixed> $options
     */
    private function runHandler(
        callable $featureToEvent,
        ?array $collection = null,
        array|callable $calendar = [],
        array $options = [],
        string $fileName = 'area.geojson',
    ): File {
        $file = new File($fileName);
        $file->content = $collection ?? $this->collection([$this->feature('a')], ['buildTimestamp' => self::STAMP]);

        $results = Pulp::start()
            ->pipe(PulpICS::fromGeoJSON($featureToEvent, $calendar, $options))
            ->run($file);

        self::assertCount(1, $results);

        return $results[0];
    }

    /**
     * @param list<array<string, mixed>> $features
     * @param array<string, mixed> $members
     */
    private function collection(array $features, array $members = []): array
    {
        return ['type' => 'FeatureCollection'] + $members + ['features' => $features];
    }

    private function feature(string $id, ?array $geometry = ['type' => 'Point', 'coordinates' => [1.0, 45.0]]): array
    {
        return ['type' => 'Feature', 'geometry' => $geometry, 'properties' => ['id' => $id]];
    }

    /**
     * Minimal iCalendar reader: unfolds lines, splits name, parameters and value, and
     * unescapes TEXT values into "text".
     *
     * @return array{calendar: array<string, list<array>>, events: list<array<string, list<array>>>}
     */
    private function parse(string $ics): array
    {
        self::assertStringEndsWith("\r\n", $ics);
        $lines = explode("\r\n", preg_replace("/\r\n[ \t]/", '', substr($ics, 0, -2)));

        $calendar = [];
        $events = [];
        $stack = [];
        $current = null;

        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/^[A-Z][A-Z0-9-]*[;:]/', $line);
            $colon = strpos($line, ':');
            $nameAndParams = explode(';', substr($line, 0, $colon));
            $name = array_shift($nameAndParams);
            $value = substr($line, $colon + 1);

            if ($name === 'BEGIN') {
                $stack[] = $value;
                if ($value === 'VEVENT') {
                    $current = [];
                }
                continue;
            }

            if ($name === 'END') {
                self::assertSame(array_pop($stack), $value);
                if ($value === 'VEVENT') {
                    $events[] = $current;
                    $current = null;
                }
                continue;
            }

            $params = [];
            foreach ($nameAndParams as $param) {
                [$key, $paramValue] = explode('=', $param, 2);
                $params[$key] = $paramValue;
            }

            $property = [
                'params' => $params,
                'value' => $value,
                'text' => preg_replace_callback(
                    '/\\\\([\\\\;,nN])/',
                    static fn(array $match): string => match ($match[1]) {
                        'n', 'N' => "\n",
                        default => $match[1],
                    },
                    $value,
                ),
            ];

            if ($stack === ['VCALENDAR']) {
                $calendar[$name][] = $property;
            } elseif ($current !== null && end($stack) === 'VEVENT') {
                $current[$name][] = $property;
            }
        }

        self::assertSame([], $stack);

        return ['calendar' => $calendar, 'events' => $events];
    }
}
