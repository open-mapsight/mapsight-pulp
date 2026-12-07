<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Check;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use OpenMapsight\pulpjson\DecodeJSONHandler;
use OpenMapsight\pulpmonitor\Observation;

/**
 * Reads GeoJSON FeatureCollection files. The observation has the features of all files and the
 * oldest timestamp, so one stale file makes the whole feed stale.
 */
final readonly class GeoJsonFileCheck implements Check
{
    public TimestampSource $timestamp;

    /**
     * @param list<string> $files
     * @param ?TimestampSource $timestamp Default: the files' modification times.
     */
    public function __construct(
        public array $files,
        ?TimestampSource $timestamp = null,
    ) {
        if ($files === []) {
            throw new InvalidArgumentException('A GeoJSON check needs at least one file.');
        }

        $this->timestamp = $timestamp ?? TimestampSource::modificationTime();
    }

    public function observe(): Observation
    {
        $features = 0;
        $oldest = null;
        foreach ($this->files as $file) {
            $name = basename($file);
            $json = is_file($file) ? @file_get_contents($file) : false;
            if ($json === false) {
                return Observation::failure(sprintf('%s is missing or cannot be read.', $name));
            }

            try {
                $document = json_decode(
                    DecodeJSONHandler::ensureUtf8Encoding(DecodeJSONHandler::removeUtf8BOM($json)),
                    true,
                    512,
                    JSON_THROW_ON_ERROR,
                );
            } catch (JsonException $exception) {
                return Observation::failure(sprintf('%s is not valid JSON: %s', $name, $exception->getMessage()));
            }

            if (!is_array($document) || ($document['type'] ?? null) !== 'FeatureCollection'
                || !is_array($document['features'] ?? null) || !array_is_list($document['features'])
            ) {
                return Observation::failure(sprintf('%s is not a GeoJSON FeatureCollection.', $name));
            }

            $time = $this->timestamp->read($file, $document);
            if (!$time instanceof DateTimeImmutable) {
                return Observation::failure(sprintf('%s has no timestamp (%s).', $name, $this->timestamp->describe()));
            }

            $features += count($document['features']);
            $oldest = !$oldest instanceof DateTimeImmutable || $time < $oldest ? $time : $oldest;
        }

        return new Observation($oldest, $features, null, ['files' => count($this->files)]);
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
