<?php

declare(strict_types=1);

namespace OpenMapsight\pulpcivitas;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;

class ThingsGeoJsonHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['id', 'properties'];
    }

    public function onFile(File $file): void
    {
        if (!is_array($file->content) || !array_is_list($file->content)) {
            throw new RuntimeException('Things GeoJSON projection expects a decoded collection.');
        }
        $file->content = ThingGeoJson::featureCollection($file->content, $this->cp->id, $this->cp->properties);
        $this->pushFile($file);
    }
}
