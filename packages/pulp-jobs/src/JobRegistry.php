<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonException;
use OpenMapsight\pulpjobs\Exception\InvalidJobDefinition;
use OpenMapsight\pulpjobs\Exception\UnknownJob;
use Traversable;

/**
 * The known jobs, by name, in the order they were added.
 *
 * @implements IteratorAggregate<string, JobDefinition>
 */
final class JobRegistry implements IteratorAggregate, Countable
{
    /** @var array<string, JobDefinition> */
    private array $jobs = [];

    /**
     * @param iterable<JobDefinition> $jobs
     */
    public function __construct(iterable $jobs = [])
    {
        foreach ($jobs as $job) {
            $this->add($job);
        }
    }

    /**
     * Reads a JSON manifest: `{"jobs": [{"name": "…", "script": "…", "calendar": "…"}, …]}`.
     * See `JobDefinition::fromArray()` for the keys of each job.
     *
     * @param ?string $scriptDirectory Base for relative `script` paths (default: the manifest's
     *        directory).
     */
    public static function fromManifest(string $path, ?string $scriptDirectory = null): self
    {
        $registry = new self();
        $registry->addManifest($path, $scriptDirectory);

        return $registry;
    }

    public function addManifest(string $path, ?string $scriptDirectory = null): void
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new InvalidJobDefinition(sprintf('Cannot read the job manifest "%s".', $path));
        }

        try {
            $manifest = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidJobDefinition(sprintf('The job manifest "%s" is not valid JSON: %s', $path, $exception->getMessage()), 0, $exception);
        }

        if (!is_array($manifest) || !is_array($manifest['jobs'] ?? null) || !array_is_list($manifest['jobs'])) {
            throw new InvalidJobDefinition(sprintf('The job manifest "%s" needs a "jobs" list.', $path));
        }

        $directory = $scriptDirectory ?? dirname($path);
        foreach ($manifest['jobs'] as $index => $spec) {
            if (!is_array($spec)) {
                throw new InvalidJobDefinition(sprintf('Entry %d of the job manifest "%s" is not an object.', $index, $path));
            }

            $this->add(JobDefinition::fromArray($spec, $directory));
        }
    }

    public function add(JobDefinition $job): void
    {
        if (isset($this->jobs[$job->name])) {
            throw new InvalidJobDefinition(sprintf('A job named "%s" is already registered.', $job->name));
        }

        $this->jobs[$job->name] = $job;
    }

    /**
     * Replaces a registered job, for example to disable it or change its schedule per environment.
     */
    public function replace(JobDefinition $job): void
    {
        $this->get($job->name);
        $this->jobs[$job->name] = $job;
    }

    public function has(string $name): bool
    {
        return isset($this->jobs[$name]);
    }

    public function get(string $name): JobDefinition
    {
        return $this->jobs[$name] ?? throw UnknownJob::named($name);
    }

    /**
     * @return array<string, JobDefinition>
     */
    public function all(): array
    {
        return $this->jobs;
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->jobs);
    }

    public function count(): int
    {
        return count($this->jobs);
    }
}
