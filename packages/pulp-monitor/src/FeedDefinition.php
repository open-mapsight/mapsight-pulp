<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

use Closure;
use InvalidArgumentException;
use OpenMapsight\pulpjobs\Duration;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpmonitor\Check\Check;
use OpenMapsight\pulpmonitor\Check\FileAgeCheck;
use OpenMapsight\pulpmonitor\Check\GeoJsonFileCheck;
use OpenMapsight\pulpmonitor\Check\HttpCheck;
use OpenMapsight\pulpmonitor\Check\TimestampSource;
use OpenMapsight\pulpmonitor\Exception\InvalidFeedDefinition;

/**
 * A monitored output: how to look at it, when it counts as stale or broken, who sees it and who
 * gets alerted.
 */
final readonly class FeedDefinition
{
    private const KEYS = [
        'name', 'title', 'description', 'job', 'public', 'check',
        'warningAge', 'errorAge', 'minFeatures', 'alert',
    ];

    /**
     * @param string $title Shown on status pages and in alerts (default: the name).
     * @param ?string $job The pulp-jobs job that produces the feed. While it is paused, the feed
     *        raises no alerts.
     * @param bool $public Whether the public status page and JSON list the feed.
     * @param ?int $warningAge Seconds since the last update before the feed is a warning.
     * @param ?int $errorAge Seconds since the last update before the feed is an error.
     * @param ?int $minFeatures Fewer features make the feed an error.
     */
    public function __construct(
        public string $name,
        public Check $check,
        public string $title = '',
        public string $description = '',
        public ?string $job = null,
        public bool $public = false,
        public ?int $warningAge = null,
        public ?int $errorAge = null,
        public ?int $minFeatures = null,
        public AlertRule $alert = new AlertRule(),
    ) {
        if (!preg_match(JobDefinition::NAME_PATTERN, $name)) {
            throw new InvalidFeedDefinition(sprintf(
                '"%s" is not a valid feed name: use letters, digits, "-" and "_", starting with a letter or digit.',
                $name,
            ));
        }

        if (($warningAge !== null && $warningAge < 1) || ($errorAge !== null && $errorAge < 1)
            || ($warningAge !== null && $errorAge !== null && $warningAge >= $errorAge)
        ) {
            throw new InvalidFeedDefinition(sprintf('Feed "%s" needs positive ages, with "warningAge" below "errorAge".', $name));
        }

        if (($warningAge !== null || $errorAge !== null) && !$check->hasTimestamp()) {
            throw new InvalidFeedDefinition(sprintf('Feed "%s" has age limits, but its check reports no timestamp.', $name));
        }

        if ($minFeatures !== null && ($minFeatures < 0 || !$check->countsFeatures())) {
            throw new InvalidFeedDefinition(sprintf('Feed "%s": "minFeatures" needs a check that counts features and must not be negative.', $name));
        }

        if ($job !== null && !preg_match(JobDefinition::NAME_PATTERN, $job)) {
            throw new InvalidFeedDefinition(sprintf('Feed "%s": "%s" is not a job name.', $name, $job));
        }
    }

    public function label(): string
    {
        return $this->title !== '' ? $this->title : $this->name;
    }

    /**
     * Builds a feed from a manifest entry or config array.
     *
     * Keys: `name` and `check`; optionally `title`, `description`, `job`, `public`, `warningAge`
     * and `errorAge` (durations such as `"15m"`), `minFeatures` and `alert`. Unknown keys are
     * rejected.
     *
     * `check` is an object with a `type`:
     *
     * - `geojson`: `files` (a path or a list) and `timestamp` (`"mtime"`, the default, or
     *   `"member:<name>"`);
     * - `file`: `files`;
     * - `http`: `url`, optionally `method` (`GET` or `HEAD`), `status` (a code or a list, default
     *   200), `headers`, `timeout` (a duration, default 10s) and `lastModified` (`true` to use the
     *   `Last-Modified` header as the timestamp);
     * - `class`: `class` (implementing `Check`) and `options`.
     *
     * @param array<string, mixed> $spec
     * @param string $baseDirectory Relative file paths are resolved against it.
     * @param ?Closure(class-string<Check>, array<string, mixed>): Check $instantiate Builds `class`
     *        checks (default: `new $class($options)`).
     */
    public static function fromArray(array $spec, string $baseDirectory = '', ?Closure $instantiate = null): self
    {
        $name = is_string($spec['name'] ?? null) ? $spec['name'] : '';
        $label = $name === '' ? 'A feed' : sprintf('Feed "%s"', $name);

        $unknown = array_diff(array_keys($spec), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidFeedDefinition(sprintf('%s has unknown keys: %s.', $label, implode(', ', $unknown)));
        }

        try {
            $check = self::check($spec['check'] ?? null, $baseDirectory, $instantiate);
            $alert = AlertRule::fromValue($spec['alert'] ?? null);
            $warningAge = self::duration($spec['warningAge'] ?? null);
            $errorAge = self::duration($spec['errorAge'] ?? null);
        } catch (InvalidArgumentException $exception) {
            if ($exception instanceof InvalidFeedDefinition) {
                throw $exception;
            }

            throw new InvalidFeedDefinition(sprintf('%s: %s', $label, $exception->getMessage()), 0, $exception);
        }

        $title = $spec['title'] ?? '';
        $description = $spec['description'] ?? '';
        $job = $spec['job'] ?? null;
        $public = $spec['public'] ?? false;
        $minFeatures = $spec['minFeatures'] ?? null;
        if (!is_string($title) || !is_string($description) || !is_string($job) && $job !== null
            || !is_bool($public) || !is_int($minFeatures) && $minFeatures !== null
        ) {
            throw new InvalidFeedDefinition(sprintf(
                '%s: "title", "description" and "job" must be strings, "public" true or false and "minFeatures" an integer.',
                $label,
            ));
        }

        return new self($name, $check, $title, $description, $job, $public, $warningAge, $errorAge, $minFeatures, $alert);
    }

    private static function duration(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value) && !is_string($value)) {
            throw new InvalidArgumentException('Ages are durations such as 900 or "15m".');
        }

        return Duration::seconds($value);
    }

    /**
     * @param ?Closure(class-string<Check>, array<string, mixed>): Check $instantiate
     */
    private static function check(mixed $spec, string $baseDirectory, ?Closure $instantiate): Check
    {
        if (!is_array($spec) || !is_string($spec['type'] ?? null)) {
            throw new InvalidArgumentException('"check" must be an object with a "type".');
        }

        $keys = match ($spec['type']) {
            'geojson' => ['type', 'files', 'timestamp'],
            'file' => ['type', 'files'],
            'http' => ['type', 'url', 'method', 'status', 'headers', 'timeout', 'lastModified'],
            'class' => ['type', 'class', 'options'],
            default => throw new InvalidArgumentException(sprintf('"%s" is not a check type: use "geojson", "file", "http" or "class".', $spec['type'])),
        };
        $unknown = array_diff(array_keys($spec), $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('the %s check has unknown keys: %s.', $spec['type'], implode(', ', $unknown)));
        }

        return match ($spec['type']) {
            'geojson' => new GeoJsonFileCheck(
                self::files($spec['files'] ?? null, $baseDirectory),
                TimestampSource::parse(is_string($spec['timestamp'] ?? 'mtime') ? ($spec['timestamp'] ?? 'mtime') : ''),
            ),
            'file' => new FileAgeCheck(self::files($spec['files'] ?? null, $baseDirectory)),
            'http' => self::httpCheck($spec),
            'class' => self::classCheck($spec, $instantiate),
        };
    }

    /**
     * @param array<string, mixed> $spec
     */
    private static function httpCheck(array $spec): HttpCheck
    {
        $status = $spec['status'] ?? [200];
        $status = is_int($status) ? [$status] : $status;
        $headers = $spec['headers'] ?? [];
        $method = $spec['method'] ?? 'GET';
        $lastModified = $spec['lastModified'] ?? false;
        if (!is_string($spec['url'] ?? null) || !is_string($method) || !is_bool($lastModified)
            || !is_array($status) || !array_is_list($status) || array_filter($status, is_int(...)) !== $status
            || !is_array($headers) || ($headers !== [] && array_is_list($headers)) || array_filter($headers, is_string(...)) !== $headers
        ) {
            throw new InvalidArgumentException('the http check needs a "url", and "status" must be codes, "headers" an object of strings and "lastModified" true or false.');
        }

        $timeout = self::duration($spec['timeout'] ?? 10) ?? 10;

        /** @var array<string, string> $headers */
        return new HttpCheck($spec['url'], strtoupper($method), $status, $headers, (float) $timeout, $lastModified);
    }

    /**
     * @param array<string, mixed> $spec
     * @param ?Closure(class-string<Check>, array<string, mixed>): Check $instantiate
     */
    private static function classCheck(array $spec, ?Closure $instantiate): Check
    {
        $class = $spec['class'] ?? null;
        $options = $spec['options'] ?? [];
        if (!is_string($class) || !is_subclass_of($class, Check::class)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a class that implements %s.', is_string($class) ? $class : '', Check::class));
        }

        if (!is_array($options) || ($options !== [] && array_is_list($options))) {
            throw new InvalidArgumentException('"options" must be an object.');
        }

        /** @var array<string, mixed> $options */
        $check = $instantiate instanceof Closure ? $instantiate($class, $options) : new $class($options);
        if (!$check instanceof Check) {
            throw new InvalidArgumentException(sprintf('The factory did not return a %s for "%s".', Check::class, $class));
        }

        return $check;
    }

    /**
     * @return list<string>
     */
    private static function files(mixed $files, string $baseDirectory): array
    {
        $files = is_string($files) ? [$files] : $files;
        if (!is_array($files) || $files === [] || !array_is_list($files)) {
            throw new InvalidArgumentException('"files" must be a path or a list of paths.');
        }

        return array_map(static function (mixed $file) use ($baseDirectory): string {
            if (!is_string($file) || $file === '') {
                throw new InvalidArgumentException('"files" must be a path or a list of paths.');
            }

            return str_starts_with($file, '/') || $baseDirectory === '' ? $file : rtrim($baseDirectory, '/') . '/' . $file;
        }, $files);
    }
}
