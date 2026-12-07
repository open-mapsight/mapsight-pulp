<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Exception;

use OutOfBoundsException;

final class UnknownJob extends OutOfBoundsException
{
    public static function named(string $name): self
    {
        return new self(sprintf('No Pulp job is named "%s".', $name));
    }
}
