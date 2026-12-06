<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

/**
 * Joins each feature with the features of a side input (the `source` parameter).
 *
 * A Pulp pipeline or array side input becomes a SpatialIndex once, on the first file, so
 * a pipeline that receives no files never runs it.
 */
abstract class AbstractSpatialJoinHandler extends AbstractHandler
{
    private ?SpatialIndex $index = null;

    abstract protected function joinFeature(array $feature, SpatialIndex $index): array;

    public function onFile(File $file): void
    {
        Utils::assertFile($file);
        SpatialGeometry::assertWgs84($file->content, 'File "' . $file->fileName . '"');

        if (!$this->index instanceof SpatialIndex) {
            $this->index = $this->toIndex($this->cp->source);
            // The index holds what is needed; let the side input's files go.
            unset($this->cp->source);
        }

        $index = $this->index;
        $file->content = Utils::mapFilterFeatures(
            $file->content,
            fn(array $feature): array => $this->joinFeature($feature, $index)
        );

        $this->pushFile($file);
    }

    protected static function setProperty(array $feature, string $property, array $value): array
    {
        if (!is_array($feature['properties'] ?? null)) {
            $feature['properties'] = [];
        }

        $feature['properties'][$property] = $value;

        return $feature;
    }

    private function toIndex(Pulp|SpatialIndex|array $source): SpatialIndex
    {
        if ($source instanceof SpatialIndex) {
            return $source;
        }

        if ($source instanceof Pulp) {
            return SpatialIndex::fromPulp($source);
        }

        return isset($source['type'])
            ? SpatialIndex::fromFeatureCollection($source)
            : SpatialIndex::fromFeatures($source);
    }
}
