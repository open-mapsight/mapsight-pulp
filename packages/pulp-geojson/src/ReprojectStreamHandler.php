<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use OpenMapsight\GeoJsonReproject;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use OpenMapsight\pulpgeojson\Streaming\FeatureCollectionStreamReader;
use OpenMapsight\pulpgeojson\Streaming\FeatureCollectionStreamWriter;
use OpenMapsight\pulpgeojson\Streaming\GeoJsonStreamHelper;
use RuntimeException;

/**
 * Constant-memory streaming GeoJSON FeatureCollection reprojection handler.
 *
 * Reads raw GeoJSON directly from `$file->stream()`, reprojects one feature at a time,
 * writes the resulting FeatureCollection to an ephemeral temp file, and replaces the
 * File's backing path without loading the document into memory.
 */
class ReprojectStreamHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return [
            'destProjection',
            [
                'key' => 'options',
                'default' => [
                    'includeZCoordinate' => true,
                    'useIntegerCoordinates' => false,
                ],
                'handler' => 'merge',
            ],
        ];
    }

    public function onFile(File $file): void
    {
        $destProjection = (string) ($this->cp->destProjection ?? 'EPSG:4326');
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $fileName = (string) $file->fileName;

        GeoJsonStreamHelper::processFile(
            $file,
            static function ($inputStream, $outputStream) use ($destProjection, $options, $fileName): void {
                self::reprojectStream($inputStream, $outputStream, $destProjection, $options, $fileName);
            }
        );

        $this->pushFile($file);
    }

    /**
     * Reproject a GeoJSON FeatureCollection stream into an output stream in constant memory.
     *
     * @param resource $inputStream
     * @param resource $outputStream
     * @param array<string, mixed> $options
     */
    public static function reprojectStream(
        $inputStream,
        $outputStream,
        string $destProjection = 'EPSG:4326',
        array $options = [],
        string $fileName = '',
    ): int {
        $jsonFlags = isset($options['jsonFlags']) && is_int($options['jsonFlags'])
            ? $options['jsonFlags']
            : GeoJsonStreamHelper::DEFAULT_JSON_FLAGS;
        $chunkSize = isset($options['chunkSize']) && is_int($options['chunkSize'])
            ? $options['chunkSize']
            : 65536;

        $reprojectOptions = [
            'includeZCoordinate' => $options['includeZCoordinate'] ?? true,
            'useIntegerCoordinates' => $options['useIntegerCoordinates'] ?? false,
        ];
        $defaultSrcProj = isset($options['srcProj']) && is_string($options['srcProj'])
            ? $options['srcProj']
            : 'EPSG:4326';

        $reader = new FeatureCollectionStreamReader($inputStream, $chunkSize);
        $writer = new FeatureCollectionStreamWriter($outputStream, $jsonFlags);

        $startedFeatures = false;
        $effectiveSrcProj = $defaultSrcProj;
        $featuresProcessed = 0;

        foreach ($reader->features() as $feature) {
            if (!$startedFeatures) {
                $crsBefore = $reader->getCrsBeforeFeatures();
                if ($crsBefore !== null) {
                    $detected = GeoJsonReproject::getProjection(['crs' => $crsBefore]);
                    if ($detected !== null) {
                        $effectiveSrcProj = $detected;
                    }
                }

                foreach ($reader->getMembersBeforeFeatures() as $member) {
                    if ($member['key'] === 'crs') {
                        continue;
                    }
                    $writer->writeMember($member['key'], $member['jsonValue']);
                }

                $writer->beginFeatures();
                $startedFeatures = true;
            }

            GeoJsonStreamHelper::assertFeatureElement($feature, $fileName);

            $reprojected = GeoJsonReproject::reprojectFeature(
                $feature,
                $destProjection,
                array_merge($reprojectOptions, ['srcProj' => $effectiveSrcProj])
            );
            $writer->writeFeature($reprojected);
            $featuresProcessed++;
        }

        if (!$startedFeatures) {
            foreach ($reader->getMembersBeforeFeatures() as $member) {
                if ($member['key'] === 'crs') {
                    continue;
                }
                $writer->writeMember($member['key'], $member['jsonValue']);
            }
            $writer->beginFeatures();
        }

        $writer->endFeatures();

        $crsAfter = $reader->getCrsAfterFeatures();
        if ($crsAfter !== null && $featuresProcessed > 0) {
            $trailingProj = GeoJsonReproject::getProjection(['crs' => $crsAfter]);
            if ($trailingProj !== null && $trailingProj !== $effectiveSrcProj) {
                throw new RuntimeException(
                    'Top-level "crs" appears after "features" and cannot be applied in single-pass streaming reprojection'
                );
            }
        }

        foreach ($reader->getMembersAfterFeatures() as $member) {
            if ($member['key'] === 'crs') {
                continue;
            }
            $writer->writeMember($member['key'], $member['jsonValue']);
        }

        $writer->writeMember('crs', [
            'type' => 'name',
            'properties' => [
                'name' => $destProjection,
            ],
        ]);
        $writer->finish();

        return $writer->getFeatureCount();
    }
}
