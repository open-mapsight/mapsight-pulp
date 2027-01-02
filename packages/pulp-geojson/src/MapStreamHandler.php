<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use OpenMapsight\pulpgeojson\Streaming\GeoJsonStreamHelper;

/**
 * Constant-memory streaming GeoJSON feature map handler.
 *
 * Reads raw GeoJSON directly from `$file->stream()`, passes each feature array to the
 * callback (dropping features when the callback returns `null`), and writes the output
 * FeatureCollection to an ephemeral temp file.
 */
class MapStreamHandler extends AbstractHandler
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
        $callback = fn(array $feature): ?array => $this->cp->cb($feature);

        GeoJsonStreamHelper::processFile(
            $file,
            static function ($inputStream, $outputStream) use (
                $callback,
                $fileName,
                $skipExceptions,
                $jsonFlags,
                $chunkSize,
            ): void {
                GeoJsonStreamHelper::transformFeatureCollectionStream(
                    $inputStream,
                    $outputStream,
                    $callback,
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
