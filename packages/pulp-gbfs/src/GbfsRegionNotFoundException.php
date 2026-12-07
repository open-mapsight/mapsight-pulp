<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgbfs;

use RuntimeException;
use Throwable;

/**
 * Raised when a GBFS discovery or feed endpoint returns HTTP 404.
 */
class GbfsRegionNotFoundException extends RuntimeException
{
    public function __construct(
        public readonly string $url,
        ?Throwable $previous = null,
    ) {
        parent::__construct('GBFS region not found: ' . $url, 404, $previous);
    }
}
