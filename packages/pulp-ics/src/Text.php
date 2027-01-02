<?php

declare(strict_types=1);

namespace OpenMapsight\pulpics;

/**
 * Prepares strings for TEXT values (RFC 5545, section 3.3.11).
 *
 * sabre/vobject escapes backslashes, commas, semicolons and line breaks, but drops CR and
 * keeps other control characters, which TEXT does not allow.
 */
final class Text
{
    public static function clean(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $value);
    }
}
