<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use DateTimeImmutable;
use DateTimeZone;

/**
 * @internal
 */
final class Format
{
    /**
     * In the default time zone, so stored UTC times and computed next runs read alike.
     */
    public static function time(string $time): string
    {
        return (new DateTimeImmutable($time))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i');
    }

    public static function duration(?int $milliseconds): string
    {
        return match (true) {
            $milliseconds === null => '…',
            $milliseconds < 1000 => $milliseconds . ' ms',
            $milliseconds < 60000 => sprintf('%.1f s', $milliseconds / 1000),
            default => sprintf('%d min %02d s', intdiv($milliseconds, 60000), intdiv($milliseconds % 60000, 1000)),
        };
    }

    /**
     * @param array<string, int> $counts
     */
    public static function counts(array $counts): string
    {
        return implode(', ', array_map(static fn(string $name, int $count): string => $name . ' ' . $count, array_keys($counts), $counts));
    }

    public static function status(string $status): string
    {
        return match ($status) {
            'succeeded' => '<info>succeeded</info>',
            'failed' => '<error>failed</error>',
            'skipped' => '<comment>skipped</comment>',
            default => $status,
        };
    }

    /**
     * @param array<string, mixed> $run
     */
    public static function runSummary(array $run): string
    {
        return sprintf('%s %s (%s)', self::status((string) $run['status']), self::time((string) $run['startedAt']), self::duration($run['durationMs']));
    }
}
