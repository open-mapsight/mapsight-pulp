<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Target;

use OpenMapsight\pulpjobs\Job;

final readonly class ClassTarget implements JobTarget
{
    /**
     * @param class-string<Job> $class
     */
    public function __construct(public string $class) {}

    public function kind(): string
    {
        return 'class';
    }

    public function describe(): string
    {
        return $this->class;
    }
}
