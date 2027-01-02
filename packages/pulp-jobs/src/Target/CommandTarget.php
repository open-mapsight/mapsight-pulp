<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Target;

use Closure;

/**
 * A console command (Symfony, or Laravel Artisan) run in the same process.
 */
final readonly class CommandTarget implements JobTarget
{
    /**
     * @param array<string, mixed>|(Closure(): array<string, mixed>) $arguments Input as for
     *        Symfony's `ArrayInput` or `Artisan::call()`, for example
     *        `['type' => 'Counters', '--begin' => 'yesterday']`. A closure is called at the start of each
     *        run, for values such as dates that depend on when the job runs.
     */
    public function __construct(
        public string $command,
        public array|Closure $arguments = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function resolveArguments(): array
    {
        return $this->arguments instanceof Closure ? ($this->arguments)() : $this->arguments;
    }

    public function kind(): string
    {
        return 'command';
    }

    public function describe(): string
    {
        return $this->command;
    }
}
