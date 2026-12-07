<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\Streaming;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * Constant-memory streaming writer for GeoJSON FeatureCollection documents.
 */
final class FeatureCollectionStreamWriter
{
    /** @var resource */
    private $stream;

    private readonly int $jsonFlags;
    private bool $opened = false;
    private bool $hasMember = false;
    private bool $inFeatures = false;
    private bool $featuresClosed = false;
    private bool $finished = false;
    private int $featureCount = 0;

    /**
     * @param resource $stream
     */
    public function __construct($stream, int $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
    {
        if (!is_resource($stream)) {
            throw new InvalidArgumentException('Expected a writable stream resource');
        }

        $this->stream = $stream;
        $this->jsonFlags = $jsonFlags | JSON_THROW_ON_ERROR;
    }

    public function writeMember(string $key, mixed $value): void
    {
        if ($this->finished || $this->inFeatures) {
            throw new RuntimeException('Cannot write top-level member in current writer state');
        }

        $this->ensureOpened();
        $prefix = $this->hasMember ? ',' : '';
        $this->hasMember = true;

        $encodedKey = $this->encodeJson($key);
        $encodedValue = $this->encodeJson($value);
        $this->writeAll($prefix . $encodedKey . ':' . $encodedValue);
    }

    public function beginFeatures(): void
    {
        if ($this->finished || $this->inFeatures || $this->featuresClosed) {
            throw new RuntimeException('Cannot begin features array in current writer state');
        }

        $this->ensureOpened();
        $prefix = $this->hasMember ? ',' : '';
        $this->hasMember = true;
        $this->inFeatures = true;

        $this->writeAll($prefix . '"features":[');
    }

    /**
     * @param array<string, mixed> $feature
     */
    public function writeFeature(array $feature): void
    {
        if (!$this->inFeatures) {
            throw new RuntimeException('Cannot write feature before beginFeatures()');
        }

        // Preserve valid RFC 7946 empty object `{}` for empty feature properties
        if (array_key_exists('properties', $feature) && $feature['properties'] === []) {
            $feature['properties'] = new stdClass();
        }

        $encoded = $this->encodeJson($feature);
        $prefix = $this->featureCount > 0 ? ',' : '';
        $this->featureCount++;

        $this->writeAll($prefix . $encoded);
    }

    public function endFeatures(): void
    {
        if (!$this->inFeatures) {
            throw new RuntimeException('Cannot end features array before beginFeatures()');
        }

        $this->inFeatures = false;
        $this->featuresClosed = true;
        $this->writeAll(']');
    }

    public function finish(): void
    {
        if ($this->finished) {
            return;
        }

        if ($this->inFeatures) {
            $this->endFeatures();
        }

        $this->ensureOpened();
        $this->writeAll('}');
        $this->finished = true;

        if (fflush($this->stream) === false) {
            throw new RuntimeException('Unable to flush GeoJSON output stream');
        }
    }

    public function getFeatureCount(): int
    {
        return $this->featureCount;
    }

    private function ensureOpened(): void
    {
        if (!$this->opened) {
            $this->opened = true;
            $this->writeAll('{');
        }
    }

    private function encodeJson(mixed $value): string
    {
        try {
            return json_encode($value, $this->jsonFlags);
        } catch (JsonException $err) {
            throw new RuntimeException('Unable to encode GeoJSON: ' . $err->getMessage(), 0, $err);
        }
    }

    private function writeAll(string $data): void
    {
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $chunk = $written === 0 ? $data : substr($data, $written);
            $bytes = @fwrite($this->stream, $chunk);
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('Unable to write to GeoJSON output stream');
            }
            $written += $bytes;
        }
    }
}
