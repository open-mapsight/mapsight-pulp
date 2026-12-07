<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;

/**
 * Sets top-level members of a FeatureCollection or Feature, e.g. build metadata or attribution.
 *
 * `members` is an array, or a callable `(array $geoJson, File $file): array` returning one.
 * Members replace existing members of the same name; a `null` value removes the member.
 * `type` and `features` cannot be set.
 */
class SetMembersHandler extends AbstractHandler
{
    private const RESERVED = ['type', 'features'];

    protected function getConstructorParamDefs(): array
    {
        return ['members'];
    }

    public function onFile(File $file): void
    {
        Utils::assertGeoJSONFile($file);

        /** @var array $data */
        $data = $file->content;

        $members = $this->cp->members;
        if (is_callable($members)) {
            $members = $members($data, $file);
        }

        if (!is_array($members)) {
            throw new RuntimeException('Members for "' . $file->fileName . '" must be an array');
        }

        foreach ($members as $name => $value) {
            $name = (string) $name;
            if (in_array($name, self::RESERVED, true)) {
                throw new RuntimeException('Member "' . $name . '" cannot be set in "' . $file->fileName . '"');
            }

            if ($value === null) {
                unset($data[$name]);
            } else {
                $data[$name] = $value;
            }
        }

        $file->content = $data;

        $this->pushFile($file);
    }
}
