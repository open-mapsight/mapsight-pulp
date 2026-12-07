<?php

declare(strict_types=1);

use OpenMapsight\pulpmonitor\Check\Check;
use OpenMapsight\pulpmonitor\Observation;
use PHPUnit\Framework\TestCase;

/**
 * A check that returns whatever the test sets.
 */
final class PulpMonitorTestCheck implements Check
{
    public ?Observation $next = null;

    public ?Throwable $throw = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(public array $options = []) {}

    public function observe(): Observation
    {
        if ($this->throw instanceof Throwable) {
            throw $this->throw;
        }

        return $this->next ?? new Observation(new DateTimeImmutable(), 10);
    }

    public function countsFeatures(): bool
    {
        return true;
    }

    public function hasTimestamp(): bool
    {
        return true;
    }
}

abstract class PulpMonitorTestCase extends TestCase
{
    protected string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pulp-monitor-test-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path) && !is_link($path)) {
                foreach (scandir($path) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $remove($path . '/' . $entry);
                    }
                }

                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        };
        $remove($this->directory);
    }

    /**
     * @param array<string, mixed> $members
     */
    protected function writeGeoJson(string $name, int $features, array $members = [], ?int $mtime = null): string
    {
        $path = $this->directory . '/' . $name;
        $list = [];
        for ($i = 0; $i < $features; $i++) {
            $list[] = ['type' => 'Feature', 'id' => 'f' . $i, 'geometry' => ['type' => 'Point', 'coordinates' => [0.1 * $i, 0.2]], 'properties' => []];
        }

        file_put_contents($path, json_encode(['type' => 'FeatureCollection'] + $members + ['features' => $list], JSON_THROW_ON_ERROR));
        if ($mtime !== null) {
            touch($path, $mtime);
        }

        return $path;
    }

    protected static function time(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time);
    }
}
