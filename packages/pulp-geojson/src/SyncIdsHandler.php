<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

/**
 * Mirrors `feature.id` and `properties.id` as identical strings, see {@see Utils::syncFeatureIds()}.
 */
class SyncIdsHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return [
            [
                'key' => 'options',
                'default' => [
                    'prefer' => null,
                ],
                'handler' => 'merge',
            ],
        ];
    }

    public function onFile(File $file): void
    {
        Utils::assertFile($file);

        $prefer = $this->cp->options['prefer'];

        $file->content = Utils::mapFilterFeatures(
            $file->content,
            static fn(array $feature): array => Utils::syncFeatureIds($feature, $prefer)
        );

        $this->pushFile($file);
    }
}
