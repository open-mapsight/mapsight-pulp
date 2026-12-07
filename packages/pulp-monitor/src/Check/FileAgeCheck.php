<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Check;

use DateTimeImmutable;
use InvalidArgumentException;
use OpenMapsight\pulpmonitor\Observation;

/**
 * Checks that files exist and how old the oldest one is, for outputs that are not GeoJSON, such
 * as feeds in other formats, tiles or search indexes.
 */
final readonly class FileAgeCheck implements Check
{
    /**
     * @param list<string> $files
     */
    public function __construct(
        public array $files,
    ) {
        if ($files === []) {
            throw new InvalidArgumentException('A file check needs at least one file.');
        }
    }

    public function observe(): Observation
    {
        $oldest = null;
        $bytes = 0;
        foreach ($this->files as $file) {
            clearstatcache(true, $file);
            $time = is_file($file) ? @filemtime($file) : false;
            if ($time === false) {
                return Observation::failure(sprintf('%s is missing.', basename($file)));
            }

            $bytes += (int) @filesize($file);
            $oldest = $oldest === null ? $time : min($oldest, $time);
        }

        return new Observation((new DateTimeImmutable())->setTimestamp((int) $oldest), null, null, ['files' => count($this->files), 'bytes' => $bytes]);
    }

    public function countsFeatures(): bool
    {
        return false;
    }

    public function hasTimestamp(): bool
    {
        return true;
    }
}
