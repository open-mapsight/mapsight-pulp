<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use Exception;
use OpenMapsight\pulp;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

class FilterHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['cb', 'options'];
    }

    /**
     * @param pulp\File $file
     * @throws Exception
     */
    public function onFile(File $file): void
    {
        Utils::assertFile($file);

        $withFile = ($this->cp->options['withFile'] ?? false) === true;

        $file->content = Utils::mapFilterFeatures(
            $file->content,
            fn($feature) => ($withFile ? $this->cp->cb($feature, $file) : $this->cp->cb($feature)) ? $feature : null,
            ($this->cp->options['skipExceptions'] ?? false) === true
        );

        $this->pushFile($file);
    }
}
