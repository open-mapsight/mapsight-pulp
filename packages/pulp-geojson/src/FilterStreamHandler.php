<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use OpenMapsight\pulpgeojson\Streaming\GeoJsonStreamHelper;

/**
 * Constant-memory streaming GeoJSON feature filter handler.
 *
 * Reads raw GeoJSON directly from `$file->stream()`, keeps features where the predicate
 * returns truthy, and writes the filtered FeatureCollection to an ephemeral temp file.
 */
class FilterStreamHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['cb', 'options'];
    }

    public function onFile(File $file): void
    {
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $skipExceptions = ($options['skipExceptions'] ?? false) === true;
        $jsonFlags = isset($options['jsonFlags']) && is_int($options['jsonFlags'])
            ? $options['jsonFlags']
            : GeoJsonStreamHelper::DEFAULT_JSON_FLAGS;
        $chunkSize = isset($options['chunkSize']) && is_int($options['chunkSize'])
            ? $options['chunkSize']
            : 65536;

        $fileName = (string) $file->fileName;
        $predicate = fn(array $feature): ?array => $this->cp->cb($feature) ? $feature : null;

        GeoJsonStreamHelper::processFile(
            $file,
            static function ($inputStream, $outputStream) use (
                $predicate,
                $fileName,
                $skipExceptions,
                $jsonFlags,
                $chunkSize,
            ): void {
                GeoJsonStreamHelper::transformFeatureCollectionStream(
                    $inputStream,
                    $outputStream,
                    $predicate,
                    $fileName,
                    $skipExceptions,
                    $jsonFlags,
                    $chunkSize,
                );
            }
        );

        $this->pushFile($file);
    }
}
