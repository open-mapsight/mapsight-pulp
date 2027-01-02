<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use Closure;
use LogicException;
use OpenMapsight\pulpjobs\Console\CommandRunner;
use OpenMapsight\pulpjobs\Target\CallableTarget;
use OpenMapsight\pulpjobs\Target\ClassTarget;
use OpenMapsight\pulpjobs\Target\CommandTarget;
use OpenMapsight\pulpjobs\Target\ScriptTarget;
use UnexpectedValueException;

final readonly class DefaultJobFactory implements JobFactory
{
    /**
     * @param ?Closure(class-string<Job>): Job $instantiate Builds Job classes, for example from a
     *        dependency injection container (default: `new $class()`).
     * @param ?CommandRunner $commands Runs `command` jobs.
     * @param string $phpBinary Runs `script` jobs.
     */
    public function __construct(
        private ?Closure $instantiate = null,
        private ?CommandRunner $commands = null,
        private string $phpBinary = PHP_BINARY,
    ) {}

    public function create(JobDefinition $definition): Job
    {
        $target = $definition->target;

        return match (true) {
            $target instanceof ClassTarget => $this->instantiate($target->class),
            $target instanceof ScriptTarget => new ScriptJob($target->path, $target->arguments, $this->phpBinary, $definition->timeout),
            $target instanceof CommandTarget => new CommandJob(
                $target,
                $this->commands ?? throw new LogicException(sprintf('Job "%s" runs a console command, but no command runner is configured.', $definition->name)),
            ),
            $target instanceof CallableTarget => new CallableJob($target->callable),
            default => throw new UnexpectedValueException(sprintf('Job "%s" has an unsupported target %s.', $definition->name, $target::class)),
        };
    }

    /**
     * @param class-string<Job> $class
     */
    private function instantiate(string $class): Job
    {
        $job = $this->instantiate instanceof Closure ? ($this->instantiate)($class) : new $class();
        if (!$job instanceof Job) {
            throw new UnexpectedValueException(sprintf('%s does not implement %s.', $class, Job::class));
        }

        return $job;
    }
}
