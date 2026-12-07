<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

/**
 * Turns a definition into the Job that runs it.
 */
interface JobFactory
{
    public function create(JobDefinition $definition): Job;
}
