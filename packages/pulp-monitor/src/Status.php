<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

/**
 * The state of a feed in one sample.
 */
enum Status: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Error = 'error';

    public function severity(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Warning => 1,
            self::Error => 2,
        };
    }

    public function atLeast(self $other): bool
    {
        return $this->severity() >= $other->severity();
    }

    public static function worst(self ...$statuses): self
    {
        $worst = self::Ok;
        foreach ($statuses as $status) {
            if ($status->severity() > $worst->severity()) {
                $worst = $status;
            }
        }

        return $worst;
    }
}
