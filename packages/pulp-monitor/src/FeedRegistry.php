<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use ArrayIterator;
use Closure;
use Countable;
use IteratorAggregate;
use JsonException;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpmonitor\Check\Check;
use OpenMapsight\pulpmonitor\Exception\InvalidFeedDefinition;
use Traversable;

/**
 * The monitored feeds, by name, in the order they were added.
 *
 * @implements IteratorAggregate<string, FeedDefinition>
 */
final class FeedRegistry implements IteratorAggregate, Countable
{
    /** @var array<string, FeedDefinition> */
    private array $feeds = [];

    /**
     * @param iterable<FeedDefinition> $feeds
     */
    public function __construct(iterable $feeds = [])
    {
        foreach ($feeds as $feed) {
            $this->add($feed);
        }
    }

    /**
     * Reads the `feeds` list of a JSON manifest, usually the pulp-jobs manifest:
     * `{"jobs": […], "feeds": [{"name": "…", "check": {…}, "errorAge": "1h"}, …]}`. A manifest
     * without `feeds` has none. See `FeedDefinition::fromArray()` for the keys of each feed.
     *
     * @param ?string $baseDirectory Base for relative file paths (default: the manifest's directory).
     * @param ?JobRegistry $jobs When given, every feed's `job` must be one of these jobs.
     * @param ?Closure(class-string<Check>, array<string, mixed>): Check $instantiate Builds custom checks.
     */
    public static function fromManifest(string $path, ?string $baseDirectory = null, ?JobRegistry $jobs = null, ?Closure $instantiate = null): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new InvalidFeedDefinition(sprintf('Cannot read the manifest "%s".', $path));
        }

        try {
            $manifest = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidFeedDefinition(sprintf('The manifest "%s" is not valid JSON: %s', $path, $exception->getMessage()), 0, $exception);
        }

        if (!is_array($manifest) || ($manifest !== [] && array_is_list($manifest))) {
            throw new InvalidFeedDefinition(sprintf('The manifest "%s" must be a JSON object.', $path));
        }

        $feeds = $manifest['feeds'] ?? [];
        if (!is_array($feeds) || !array_is_list($feeds)) {
            throw new InvalidFeedDefinition(sprintf('The "feeds" of the manifest "%s" must be a list.', $path));
        }

        $registry = new self();
        foreach ($feeds as $index => $spec) {
            if (!is_array($spec)) {
                throw new InvalidFeedDefinition(sprintf('Feed %d of the manifest "%s" is not an object.', $index, $path));
            }

            $feed = FeedDefinition::fromArray($spec, $baseDirectory ?? dirname($path), $instantiate);
            if ($jobs instanceof JobRegistry && $feed->job !== null && !$jobs->has($feed->job)) {
                throw new InvalidFeedDefinition(sprintf('Feed "%s" names the job "%s", which is not defined.', $feed->name, $feed->job));
            }

            $registry->add($feed);
        }

        return $registry;
    }

    public function add(FeedDefinition $feed): void
    {
        if (isset($this->feeds[$feed->name])) {
            throw new InvalidFeedDefinition(sprintf('A feed named "%s" is already registered.', $feed->name));
        }

        $this->feeds[$feed->name] = $feed;
    }

    /**
     * Replaces a registered feed, for example to change its thresholds per environment.
     */
    public function replace(FeedDefinition $feed): void
    {
        $this->get($feed->name);
        $this->feeds[$feed->name] = $feed;
    }

    public function has(string $name): bool
    {
        return isset($this->feeds[$name]);
    }

    public function get(string $name): FeedDefinition
    {
        return $this->feeds[$name] ?? throw new InvalidFeedDefinition(sprintf('There is no feed named "%s".', $name));
    }

    /**
     * @return array<string, FeedDefinition>
     */
    public function all(): array
    {
        return $this->feeds;
    }

    /**
     * The feeds of the producing job, for showing freshness next to jobs.
     *
     * @return array<string, FeedDefinition>
     */
    public function forJob(string $job): array
    {
        return array_filter($this->feeds, static fn(FeedDefinition $feed): bool => $feed->job === $job);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->feeds);
    }

    public function count(): int
    {
        return count($this->feeds);
    }
}
