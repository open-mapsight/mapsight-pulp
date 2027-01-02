<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\Streaming;

use OpenMapsight\pulp\File;
use OpenMapsight\pulpgeojson\Utils;
use RuntimeException;
use Throwable;

/**
 * Coordinates constant-memory streaming transforms over GeoJSON FeatureCollection files.
 */
final class GeoJsonStreamHelper
{
    public const DEFAULT_JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * Stream a File through a processor callback writing to an ephemeral temp file,
     * replacing the File's backing path on success and cleaning up on failure.
     *
     * @param callable(resource, resource): void $processor
     */
    public static function processFile(File $file, callable $processor): void
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'pulp-geojson-');
        if ($tmpPath === false) {
            throw new RuntimeException('Unable to create temporary GeoJSON file');
        }

        $inputStream = null;
        $outputStream = null;
        $committed = false;

        try {
            $inputStream = $file->stream();
            $outputStream = @fopen($tmpPath, 'wb');
            if ($outputStream === false) {
                throw new RuntimeException('Unable to open temporary GeoJSON file "' . $tmpPath . '"');
            }

            $processor($inputStream, $outputStream);

            if (fflush($outputStream) === false) {
                throw new RuntimeException('Unable to flush temporary GeoJSON file "' . $tmpPath . '"');
            }

            $closed = fclose($outputStream);
            $outputStream = null;
            if ($closed === false) {
                throw new RuntimeException('Unable to close temporary GeoJSON file "' . $tmpPath . '"');
            }

            if (is_resource($inputStream)) {
                @fclose($inputStream);
                $inputStream = null;
            }

            $file->setContentPath($tmpPath, true);
            $committed = true;
        } finally {
            if (is_resource($inputStream)) {
                @fclose($inputStream);
            }
            if (is_resource($outputStream)) {
                @fclose($outputStream);
            }
            if (!$committed) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * Stream-transform features in a GeoJSON FeatureCollection, preserving all top-level
     * members in order.
     *
     * @param resource $inputStream
     * @param resource $outputStream
     * @param callable(array<string, mixed>): ?array<string, mixed> $transform
     */
    public static function transformFeatureCollectionStream(
        $inputStream,
        $outputStream,
        callable $transform,
        string $fileName = '',
        bool $skipExceptions = false,
        int $jsonFlags = self::DEFAULT_JSON_FLAGS,
        int $chunkSize = 65536,
    ): int {
        $reader = new FeatureCollectionStreamReader($inputStream, $chunkSize);
        $writer = new FeatureCollectionStreamWriter($outputStream, $jsonFlags);
        $startedFeatures = false;

        foreach ($reader->features() as $feature) {
            if (!$startedFeatures) {
                foreach ($reader->getMembersBeforeFeatures() as $member) {
                    $writer->writeMember($member['key'], $member['jsonValue']);
                }
                $writer->beginFeatures();
                $startedFeatures = true;
            }

            self::assertFeatureElement($feature, $fileName);

            try {
                $transformed = $transform($feature);
            } catch (Throwable $err) {
                if (!$skipExceptions) {
                    throw $err;
                }
                $transformed = Utils::createErrorFeature($err);
            }

            if ($transformed !== null) {
                $writer->writeFeature($transformed);
            }
        }

        if (!$startedFeatures) {
            foreach ($reader->getMembersBeforeFeatures() as $member) {
                $writer->writeMember($member['key'], $member['jsonValue']);
            }
            $writer->beginFeatures();
        }

        $writer->endFeatures();

        foreach ($reader->getMembersAfterFeatures() as $member) {
            $writer->writeMember($member['key'], $member['jsonValue']);
        }

        $writer->finish();

        return $writer->getFeatureCount();
    }

    /**
     * @param array<string, mixed> $feature
     */
    public static function assertFeatureElement(array $feature, string $fileName): void
    {
        if (!isset($feature['type'])) {
            throw new RuntimeException('Element has no type in "' . $fileName . '"');
        }

        if ($feature['type'] !== 'Feature') {
            throw new RuntimeException(
                'Unsupported element type("' . (string) $feature['type'] .
                '"; expected "Feature")in "' . $fileName . '"'
            );
        }
    }
}
