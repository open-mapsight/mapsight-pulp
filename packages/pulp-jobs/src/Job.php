<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

/**
 * A unit of scheduled work, such as a Pulp pipeline or an import.
 *
 * Throw to report failure. Log through `$context->logger`, and record what the run produced with
 * `$context->count()`; both end up in the run history.
 */
interface Job
{
    public function run(JobContext $context): void;
}
