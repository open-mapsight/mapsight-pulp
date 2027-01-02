<?php

declare(strict_types=1);

use Cron\CronExpression;
use OpenMapsight\pulpjobs\Duration;
use OpenMapsight\pulpjobs\Exception\InvalidSchedule;
use OpenMapsight\pulpjobs\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PulpJobsScheduleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function calendarToCron(): iterable
    {
        yield 'daily time' => ['03:10', '10 3 * * *'];
        yield 'every five minutes' => ['*:0/5', '*/5 * * * *'];
        yield 'every minute as repetition' => ['*:0/1', '* * * * *'];
        yield 'every minute' => ['*:*', '* * * * *'];
        yield 'offset repetition' => ['*:2/15', '2,17,32,47 * * * *'];
        yield 'long offset repetition' => ['*:3/10', '3-59/10 * * * *'];
        yield 'hourly' => ['hourly', '0 * * * *'];
        yield 'daily' => ['daily', '0 0 * * *'];
        yield 'weekly' => ['weekly', '0 0 * * 1'];
        yield 'monthly' => ['monthly', '0 0 1 * *'];
        yield 'quarterly' => ['quarterly', '0 0 1 */3 *'];
        yield 'working days' => ['Mon..Fri 08:30', '30 8 * * 1-5'];
        yield 'weekend' => ['Sat,Sun *:0/15', '*/15 * * * 0,6'];
        yield 'Friday to Sunday' => ['Fri..Sun 22:00', '0 22 * * 0,5,6'];
        yield 'first of month' => ['*-*-01 02:00', '0 2 1 * *'];
        yield 'full date form' => ['*-*-* 04:10:00', '10 4 * * *'];
        yield 'hour range' => ['*-*-* 06..20:00', '0 6-20 * * *'];
        yield 'hour list' => ['*-*-* 06,12,18:30', '30 6,12,18 * * *'];
        yield 'every other day' => ['*-*-1/2 00:00', '0 0 */2 * *'];
        yield 'weekday only' => ['Mon', '0 0 * * 1'];
        yield 'whitespace' => ['  Mon..Fri    08:30 ', '30 8 * * 1-5'];
    }

    #[DataProvider('calendarToCron')]
    public function testCalendarConvertsToCron(string $calendar, string $cron): void
    {
        $schedule = Schedule::calendar($calendar);

        $this->assertSame($cron, $schedule->cron);
        $this->assertSame((string) preg_replace('/\s+/', ' ', trim($calendar)), $schedule->calendar, 'The calendar expression is kept for systemd');
        $this->assertTrue(CronExpression::isValidExpression($schedule->cron));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cronToCalendar(): iterable
    {
        yield 'every five minutes' => ['*/5 * * * *', '*-*-* *:00/5:00'];
        yield 'daily time' => ['10 3 * * *', '*-*-* 03:10:00'];
        yield 'working days' => ['30 8 * * 1-5', 'Mon..Fri *-*-* 08:30:00'];
        yield 'Sunday as 0' => ['0 9 * * 0', 'Sun *-*-* 09:00:00'];
        yield 'Sunday as 7' => ['0 9 * * 7', 'Sun *-*-* 09:00:00'];
        yield 'range across Sunday' => ['0 9 * * 0-2', 'Mon,Tue,Sun *-*-* 09:00:00'];
        yield 'names' => ['0 6 * jan,jul mon-fri', 'Mon..Fri *-01,07-* 06:00:00'];
        yield 'range with step' => ['0 8-18/2 * * *', '*-*-* 08,10,12,14,16,18:00:00'];
        yield 'first of month' => ['0 2 1 * *', '*-*-01 02:00:00'];
        yield 'every minute' => ['* * * * *', '*-*-* *:*:00'];
        yield 'hourly macro' => ['@hourly', '*-*-* *:00:00'];
        yield 'weekly macro' => ['@weekly', 'Sun *-*-* 00:00:00'];
        yield 'yearly macro' => ['@yearly', '*-01-01 00:00:00'];
    }

    #[DataProvider('cronToCalendar')]
    public function testCronConvertsToCalendar(string $cron, string $calendar): void
    {
        $this->assertSame($calendar, Schedule::cron($cron)->calendar);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsupported(): iterable
    {
        yield 'seconds' => ['calendar', '*:*:0/30'];
        yield 'year' => ['calendar', '2027-*-* 03:00'];
        yield 'time zone' => ['calendar', '03:10 Europe/Berlin'];
        yield 'last day of month' => ['calendar', '*-*~01 03:00'];
        yield 'day and weekday' => ['calendar', 'Mon *-*-01 03:00'];
        yield 'backwards weekdays' => ['calendar', 'Fri..Mon 03:00'];
        yield 'hour out of range' => ['calendar', '24:00'];
        yield 'empty' => ['calendar', ''];
        yield 'nonsense' => ['calendar', 'sometimes'];
        yield 'too few fields' => ['cron', '*/5 * * *'];
        yield 'L' => ['cron', '0 0 L * *'];
        yield 'hash' => ['cron', '0 0 * * 1#2'];
        yield 'question mark' => ['cron', '0 0 ? * *'];
        yield 'cron day and weekday' => ['cron', '0 0 1 * 1'];
        yield 'out of range' => ['cron', '60 * * * *'];
        yield 'zero step' => ['cron', '*/0 * * * *'];
        yield 'reboot' => ['cron', '@reboot'];
    }

    #[DataProvider('unsupported')]
    public function testRejectsWhatTheOtherSyntaxCannotExpress(string $syntax, string $expression): void
    {
        $this->expectException(InvalidSchedule::class);
        $syntax === 'cron' ? Schedule::cron($expression) : Schedule::calendar($expression);
    }

    public function testNextRunAfter(): void
    {
        $after = new DateTimeImmutable('2026-12-07 10:07:30', new DateTimeZone('UTC'));

        $this->assertSame('2026-12-07 10:10:00', Schedule::calendar('*:0/5')->nextRunAfter($after)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 03:10:00', Schedule::calendar('03:10')->nextRunAfter($after)->format('Y-m-d H:i:s'));
        $this->assertSame(
            '2026-12-08 03:10:00 Europe/Berlin',
            Schedule::calendar('03:10')->nextRunAfter($after, 'Europe/Berlin')->format('Y-m-d H:i:s e'),
        );
    }

    /**
     * Converting must not change when a job runs: systemd's own parser and the cron library that
     * Laravel and Symfony use have to agree on the next runs.
     */
    public function testConversionsMatchSystemd(): void
    {
        $base = '2026-02-27 22:53:00';
        $probe = @shell_exec("TZ=UTC systemd-analyze calendar --base-time='{$base} UTC' --iterations=1 hourly 2>/dev/null");
        if (!is_string($probe) || !str_contains($probe, 'Next elapse')) {
            $this->markTestSkipped('systemd-analyze with --base-time is not available.');
        }

        $calendars = array_column(iterator_to_array(self::calendarToCron()), 0);
        $crons = array_column(iterator_to_array(self::cronToCalendar()), 0);
        $schedules = [
            ...array_map(Schedule::calendar(...), $calendars),
            ...array_map(Schedule::cron(...), $crons),
        ];

        foreach ($schedules as $schedule) {
            $command = sprintf(
                'TZ=UTC systemd-analyze calendar --base-time=%s --iterations=40 %s 2>&1',
                escapeshellarg($base . ' UTC'),
                escapeshellarg($schedule->calendar),
            );
            preg_match_all('/(?:Next elapse|Iteration #\d+): \w{3} (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) UTC/', (string) shell_exec($command), $matches);
            $this->assertCount(40, $matches[1], 'systemd parsed ' . $schedule->calendar);

            $cron = new CronExpression($schedule->cron);
            $expected = array_map(
                static fn(DateTime $date): string => $date->format('Y-m-d H:i:s'),
                $cron->getMultipleRunDates(40, new DateTimeImmutable($base, new DateTimeZone('UTC')), false, false, 'UTC'),
            );

            $this->assertSame($expected, $matches[1], sprintf('"%s" and cron "%s" run at the same times', $schedule->calendar, $schedule->cron));
        }
    }

    public function testDurations(): void
    {
        $this->assertSame(0, Duration::seconds(0));
        $this->assertSame(90, Duration::seconds('90'));
        $this->assertSame(900, Duration::seconds('15m'));
        $this->assertSame(5400, Duration::seconds('1h 30min'));
        $this->assertSame(5400, Duration::seconds('1h30m'));
        $this->assertSame(172800, Duration::seconds('2d'));
        $this->assertSame(30, Duration::seconds('30s'));
    }

    public function testRejectsInvalidDurations(): void
    {
        foreach (['', '15 parsecs', 'm', '-5', '1h junk'] as $duration) {
            try {
                Duration::seconds($duration);
                $this->fail(sprintf('"%s" should be rejected', $duration));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
