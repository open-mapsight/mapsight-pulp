<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

/**
 * @internal
 */
final class Format
{
    private const UNITS = ['d' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];

    /**
     * Formats seconds with the largest unit and the next one: `45s`, `12m`, `3h 5m`, `2d 4h`.
     */
    public static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $units = array_keys(self::UNITS);
        foreach ($units as $index => $unit) {
            $size = self::UNITS[$unit];
            if ($seconds < $size && $size !== 1) {
                continue;
            }

            $text = intdiv($seconds, $size) . $unit;
            $next = $units[$index + 1] ?? null;
            if ($next !== null) {
                $rest = intdiv($seconds % $size, self::UNITS[$next]);
                if ($rest > 0) {
                    $text .= ' ' . $rest . $next;
                }
            }

            return $text;
        }

        return '0s';
    }
}
