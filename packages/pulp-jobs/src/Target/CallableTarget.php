<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Target;

use Closure;
use OpenMapsight\pulpjobs\JobContext;

final readonly class CallableTarget implements JobTarget
{
    /**
     * @param Closure(JobContext): void $callable
     */
    public function __construct(
        public Closure $callable,
        private string $label = 'closure',
    ) {}

    public function kind(): string
    {
        return 'callable';
    }

    public function describe(): string
    {
        return $this->label;
    }
}
