<?php

declare(strict_types=1);

namespace OpenMapsight\pulpdatexenergy;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

/**
 * Transform handler that collapses coincident point features in an incoming
 * GeoJSON FeatureCollection using `DatexEnergySiteMerger::combineCoincident()`.
 */
class CombineCoincidentHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['meters', 'combiner'];
    }

    public function onFile(File $file): void
    {
        $content = $file->content;
        if (is_string($content)) {
            $decoded = json_decode($content, true);
            $content = is_array($decoded) ? $decoded : $content;
        }

        if (!is_array($content) || !is_array($content['features'] ?? null)) {
            $this->pushFile($file);

            return;
        }

        $meters = (float) ($this->cp->meters ?? DatexEnergySiteMerger::DEFAULT_COMBINE_METERS);
        $combiner = is_callable($this->cp->combiner) ? $this->cp->combiner : null;

        $content['features'] = DatexEnergySiteMerger::combineCoincident(
            $content['features'],
            $meters,
            $combiner,
        );

        $file->content = $content;
        $this->pushFile($file);
    }
}
