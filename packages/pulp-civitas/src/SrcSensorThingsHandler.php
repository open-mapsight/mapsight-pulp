<?php

declare(strict_types=1);

namespace OpenMapsight\pulpcivitas;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

class SrcSensorThingsHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['client', 'path', 'fileName', 'query'];
    }

    public function onEnd(): void
    {
        $rows = $this->cp->client->collection($this->cp->path, $this->cp->query);
        $file = new File($this->cp->fileName);
        $file->content = $rows;
        $this->pushFile($file);
    }
}
