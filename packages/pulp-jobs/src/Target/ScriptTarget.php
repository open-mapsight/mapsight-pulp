<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Target;

/**
 * A PHP script run in its own process, with its directory as the working directory.
 */
final readonly class ScriptTarget implements JobTarget
{
    /**
     * @param list<string> $arguments
     */
    public function __construct(
        public string $path,
        public array $arguments = [],
    ) {}

    public function kind(): string
    {
        return 'script';
    }

    public function describe(): string
    {
        return basename($this->path);
    }
}
