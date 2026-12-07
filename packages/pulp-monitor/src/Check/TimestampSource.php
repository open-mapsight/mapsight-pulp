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
            return (new DateTimeImmutable())->setTimestamp((int) $value);
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (new DateTimeImmutable())->setTimestamp((int) $value);
        }

        // Only absolute dates: relative formats such as "now" or "yesterday" would hide a stale feed.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }
}
