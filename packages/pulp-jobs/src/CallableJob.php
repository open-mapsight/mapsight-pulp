<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use Closure;

final readonly class CallableJob implements Job
{
    /**
     * @param Closure(JobContext): void $callable
     */
    public function __construct(private Closure $callable) {}

    public function run(JobContext $context): void
    {
        ($this->callable)($context);
    }
}
