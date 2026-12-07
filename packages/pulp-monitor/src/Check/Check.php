<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Check;

use OpenMapsight\pulpmonitor\Observation;

/**
 * Looks at a feed's output once. Return `Observation::failure()` or throw when the output cannot
 * be read; the feed's thresholds decide whether a readable output is fresh enough.
 *
 * Custom checks in a manifest (`{"type": "class", "class": "…", "options": {…}}`) are constructed
 * with the `options` object as their only argument, unless the registry is given its own factory.
 */
interface Check
{
    public function observe(): Observation;

    /**
     * Whether observations carry a feature count, so `minFeatures` can apply.
     */
    public function countsFeatures(): bool;

    /**
     * Whether observations carry a timestamp, so the age thresholds can apply.
     */
    public function hasTimestamp(): bool;
}
