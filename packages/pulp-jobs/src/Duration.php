<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use InvalidArgumentException;

/**
 * Parses durations in systemd's time span syntax (`90`, `30s`, `15m`, `1h 30min`, `2d`) to seconds.
 */
final class Duration
{
    private const UNITS = [
        's' => 1, 'sec' => 1, 'second' => 1, 'seconds' => 1,
        'm' => 60, 'min' => 60, 'minute' => 60, 'minutes' => 60,
        'h' => 3600, 'hr' => 3600, 'hour' => 3600, 'hours' => 3600,
        'd' => 86400, 'day' => 86400, 'days' => 86400,
        'w' => 604800, 'week' => 604800, 'weeks' => 604800,
    ];

    public static function seconds(int|string $duration): int
    {
        if (is_int($duration)) {
            if ($duration < 0) {
                throw new InvalidArgumentException('A duration must not be negative.');
            }

            return $duration;
        }

        $text = trim($duration);
        if ($text === '') {
            throw new InvalidArgumentException('A duration must not be empty.');
        }

        if (ctype_digit($text)) {
            return (int) $text;
        }

        if (preg_match_all('/(\d+)\s*([a-z]+)\s*/A', $text, $matches, PREG_SET_ORDER) === 0
            || strlen(implode('', array_column($matches, 0))) !== strlen($text)
        ) {
            throw new InvalidArgumentException(sprintf('"%s" is not a duration such as "90", "15m" or "1h 30min".', $duration));
        }

        $seconds = 0;
        foreach ($matches as [, $amount, $unit]) {
            if (!isset(self::UNITS[$unit])) {
                throw new InvalidArgumentException(sprintf('Unknown unit "%s" in duration "%s".', $unit, $duration));
            }

            $seconds += (int) $amount * self::UNITS[$unit];
        }

        return $seconds;
    }
}
