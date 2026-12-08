<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Check;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;

/**
 * Where a file's "last updated" time comes from: the file's modification time (`mtime`) or a
 * member of the JSON document (`member:buildTimestamp`, `member:metadata.updated`).
 *
 * Members may hold an ISO 8601 date and time or Unix seconds.
 */
final readonly class TimestampSource
{
    /**
     * Upper bound for Unix timestamps in seconds (year 5138), rejecting millisecond timestamps
     * such as JS `Date.now()` that would otherwise count as far-future (always fresh) dates.
     */
    private const MAX_UNIX_SECONDS = 99_999_999_999;

    private function __construct(
        public ?string $member,
    ) {}

    public static function modificationTime(): self
    {
        return new self(null);
    }

    public static function member(string $path): self
    {
        if ($path === '' || in_array('', explode('.', $path), true)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a member path such as "buildTimestamp" or "metadata.updated".', $path));
        }

        return new self($path);
    }

    public static function parse(string $spec): self
    {
        if ($spec === 'mtime') {
            return self::modificationTime();
        }

        if (str_starts_with($spec, 'member:')) {
            return self::member(substr($spec, 7));
        }

        throw new InvalidArgumentException(sprintf('"%s" is not a timestamp source: use "mtime" or "member:<name>".', $spec));
    }

    public function describe(): string
    {
        return $this->member === null ? 'mtime' : 'member:' . $this->member;
    }

    /**
     * @param ?array<mixed> $document The decoded file, for member sources.
     */
    public function read(string $path, ?array $document = null): ?DateTimeImmutable
    {
        if ($this->member === null) {
            clearstatcache(true, $path);
            $time = @filemtime($path);

            return $time === false ? null : (new DateTimeImmutable())->setTimestamp($time);
        }

        $value = $document;
        foreach (explode('.', $this->member) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $this->toDateTime($value);
    }

    private function toDateTime(mixed $value): ?DateTimeImmutable
    {
        if (is_int($value) || is_float($value)) {
            if (is_float($value) && !is_finite($value)) {
                return null;
            }

            if ($value < 0 || $value > self::MAX_UNIX_SECONDS) {
                return null;
            }

            return (new DateTimeImmutable())->setTimestamp((int) $value);
        }

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            if (strlen($value) > 11 || (int) $value > self::MAX_UNIX_SECONDS) {
                return null;
            }

            return (new DateTimeImmutable())->setTimestamp((int) $value);
        }

        // Only absolute ISO 8601 dates: relative formats such as "now" or "2027-01-15 +10 years"
        // would hide a stale feed.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i', $value)) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }
}
