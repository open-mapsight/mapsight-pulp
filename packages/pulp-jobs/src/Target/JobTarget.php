<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Target;

/**
 * What a job definition runs: a Job class, a PHP script, a console command or a callable.
 */
interface JobTarget
{
    /**
     * `class`, `script`, `command` or `callable`.
     */
    public function kind(): string;

    /**
     * A short label for listings, such as the class or command name.
     */
    public function describe(): string;
}
