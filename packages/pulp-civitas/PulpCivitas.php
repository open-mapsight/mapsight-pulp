<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulpcivitas\SensorThingsClient;
use OpenMapsight\pulpcivitas\SrcSensorThingsHandler;
use OpenMapsight\pulpcivitas\ThingsGeoJsonHandler;

class PulpCivitas
{
    /** Emit one decoded collection after every page has been read successfully. */
    public static function srcSensorThings(
        SensorThingsClient $client,
        string $path,
        string $fileName,
        array $query = [],
    ): SrcSensorThingsHandler {
        return new SrcSensorThingsHandler($client, $path, $fileName, $query);
    }

    /**
     * Project decoded Things with expanded Locations to an explicitly selected feature contract.
     *
     * @param callable(array): int|string $id
     * @param callable(array): array<string, mixed> $properties
     */
    public static function thingsGeoJson(callable $id, callable $properties): ThingsGeoJsonHandler
    {
        return new ThingsGeoJsonHandler($id, $properties);
    }
}
