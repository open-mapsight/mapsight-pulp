<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use Closure;
use InvalidArgumentException;
use OpenMapsight\pulpjobs\Exception\InvalidJobDefinition;
use OpenMapsight\pulpjobs\Target\CallableTarget;
use OpenMapsight\pulpjobs\Target\ClassTarget;
use OpenMapsight\pulpjobs\Target\CommandTarget;
use OpenMapsight\pulpjobs\Target\JobTarget;
use OpenMapsight\pulpjobs\Target\ScriptTarget;

/**
 * A named job: what it runs, when, and how.
 */
final readonly class JobDefinition
{
    /**
     * Names are also used for systemd units, lock files and URLs.
     */
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/';

    private const KEYS = [
        'name', 'description', 'enabled', 'class', 'script', 'command', 'arguments',
        'calendar', 'cron', 'randomizedDelay', 'timeout',
    ];

    /**
     * @param int $randomizedDelay Seconds. A scheduled run waits a random time up to this long, so
     *        jobs on the same schedule do not all start at once.
     * @param ?int $timeout Seconds. Scripts are stopped after this long; for other jobs it bounds
     *        how long a lock is held by a run that died.
     */
    public function __construct(
        public string $name,
        public JobTarget $target,
        public ?Schedule $schedule = null,
        public bool $enabled = true,
        public string $description = '',
        public int $randomizedDelay = 0,
        public ?int $timeout = null,
    ) {
        if (!preg_match(self::NAME_PATTERN, $name)) {
            throw new InvalidJobDefinition(sprintf(
                '"%s" is not a valid job name: use letters, digits, "-" and "_", starting with a letter or digit.',
                $name,
            ));
        }

        if ($randomizedDelay < 0 || ($timeout !== null && $timeout < 1)) {
            throw new InvalidJobDefinition(sprintf('Job "%s" needs a positive timeout and a non-negative delay.', $name));
        }
    }

    /**
     * @param class-string<Job> $class
     */
    public static function forClass(string $name, string $class, ?Schedule $schedule = null): self
    {
        return new self($name, new ClassTarget($class), $schedule);
    }

    /**
     * @param list<string> $arguments
     */
    public static function forScript(string $name, string $path, ?Schedule $schedule = null, array $arguments = []): self
    {
        return new self($name, new ScriptTarget($path, $arguments), $schedule);
    }

    /**
     * @param array<string, mixed>|(Closure(): array<string, mixed>) $arguments
     */
    public static function forCommand(string $name, string $command, array|Closure $arguments = [], ?Schedule $schedule = null): self
    {
        return new self($name, new CommandTarget($command, $arguments), $schedule);
    }

    /**
     * @param Closure(JobContext): void $callable
     */
    public static function forCallable(string $name, Closure $callable, ?Schedule $schedule = null): self
    {
        return new self($name, new CallableTarget($callable), $schedule);
    }

    public function withSchedule(?Schedule $schedule): self
    {
        return new self($this->name, $this->target, $schedule, $this->enabled, $this->description, $this->randomizedDelay, $this->timeout);
    }

    public function withEnabled(bool $enabled): self
    {
        return new self($this->name, $this->target, $this->schedule, $enabled, $this->description, $this->randomizedDelay, $this->timeout);
    }

    public function withDescription(string $description): self
    {
        return new self($this->name, $this->target, $this->schedule, $this->enabled, $description, $this->randomizedDelay, $this->timeout);
    }

    public function withRandomizedDelay(int|string $delay): self
    {
        return new self($this->name, $this->target, $this->schedule, $this->enabled, $this->description, Duration::seconds($delay), $this->timeout);
    }

    public function withTimeout(int|string|null $timeout): self
    {
        return new self(
            $this->name,
            $this->target,
            $this->schedule,
            $this->enabled,
            $this->description,
            $this->randomizedDelay,
            $timeout === null ? null : Duration::seconds($timeout),
        );
    }

    /**
     * Builds a definition from a manifest entry or config array.
     *
     * Keys: `name`; exactly one of `class`, `script` or `command` (with optional `arguments`);
     * optionally `calendar` (systemd) or `cron`, `randomizedDelay`, `timeout`, `enabled` and
     * `description`. Unknown keys are rejected, so a typo cannot silently drop a schedule.
     *
     * @param array<string, mixed> $spec
     * @param string $scriptDirectory Relative `script` paths are resolved against it.
     */
    public static function fromArray(array $spec, string $scriptDirectory = ''): self
    {
        $name = is_string($spec['name'] ?? null) ? $spec['name'] : '';
        $label = $name === '' ? 'A job' : sprintf('Job "%s"', $name);

        $unknown = array_diff(array_keys($spec), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidJobDefinition(sprintf('%s has unknown keys: %s.', $label, implode(', ', $unknown)));
        }

        $targets = array_values(array_intersect(['class', 'script', 'command'], array_keys($spec)));
        if (count($targets) !== 1) {
            throw new InvalidJobDefinition(sprintf('%s needs exactly one of "class", "script" or "command".', $label));
        }

        $value = $spec[$targets[0]];
        if (!is_string($value) || $value === '') {
            throw new InvalidJobDefinition(sprintf('%s: "%s" must be a non-empty string.', $label, $targets[0]));
        }

        $arguments = $spec['arguments'] ?? [];
        if (!is_array($arguments)) {
            throw new InvalidJobDefinition(sprintf('%s: "arguments" must be a list or an object.', $label));
        }

        $target = match ($targets[0]) {
            'class' => self::classTarget($value, $label),
            'script' => new ScriptTarget(
                self::resolvePath($value, $scriptDirectory),
                array_map(static fn(mixed $argument): string => self::scalarString($argument, $label), array_values($arguments)),
            ),
            'command' => new CommandTarget($value, $arguments),
        };

        if ($targets[0] === 'class' && $arguments !== []) {
            throw new InvalidJobDefinition(sprintf('%s: "arguments" only apply to scripts and commands.', $label));
        }

        if (isset($spec['calendar'], $spec['cron'])) {
            throw new InvalidJobDefinition(sprintf('%s has both "calendar" and "cron"; keep one.', $label));
        }

        try {
            $schedule = match (true) {
                isset($spec['calendar']) => Schedule::calendar(self::scalarString($spec['calendar'], $label)),
                isset($spec['cron']) => Schedule::cron(self::scalarString($spec['cron'], $label)),
                default => null,
            };
            $delay = Duration::seconds(self::durationValue($spec['randomizedDelay'] ?? 0, $label));
            $timeout = isset($spec['timeout']) ? Duration::seconds(self::durationValue($spec['timeout'], $label)) : null;
        } catch (InvalidArgumentException $exception) {
            throw new InvalidJobDefinition(sprintf('%s: %s', $label, $exception->getMessage()), 0, $exception);
        }

        $enabled = $spec['enabled'] ?? true;
        $description = $spec['description'] ?? '';
        if (!is_bool($enabled) || !is_string($description)) {
            throw new InvalidJobDefinition(sprintf('%s: "enabled" must be true or false and "description" a string.', $label));
        }

        return new self($name, $target, $schedule, $enabled, $description, $delay, $timeout);
    }

    private static function classTarget(string $class, string $label): ClassTarget
    {
        if (!is_subclass_of($class, Job::class)) {
            throw new InvalidJobDefinition(sprintf('%s: "%s" is not a class that implements %s.', $label, $class, Job::class));
        }

        return new ClassTarget($class);
    }

    private static function resolvePath(string $path, string $directory): string
    {
        if ($directory === '' || str_starts_with($path, '/')) {
            return $path;
        }

        return rtrim($directory, '/') . '/' . $path;
    }

    private static function scalarString(mixed $value, string $label): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidJobDefinition(sprintf('%s has a value that is not a string or number.', $label));
        }

        return (string) $value;
    }

    private static function durationValue(mixed $value, string $label): int|string
    {
        if (!is_int($value) && !is_string($value)) {
            throw new InvalidJobDefinition(sprintf('%s: durations must be seconds or strings such as "15m".', $label));
        }

        return $value;
    }
}
