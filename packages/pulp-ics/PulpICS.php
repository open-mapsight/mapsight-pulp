<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulpics\FromGeoJsonHandler;

class PulpICS
{
    /**
     * Write each decoded GeoJSON FeatureCollection as one iCalendar (RFC 5545) file.
     *
     * @param callable(array $feature, array $collection): ?array $featureToEvent
     *        Returns the event description for a feature, or null to leave the feature out.
     * @param array<string, mixed>|callable(array $collection, pulp\File $file): array<string, mixed> $calendar
     *        Calendar properties: prodId, name, description, refreshInterval, method.
     * @param array<string, mixed> $options fileName, emptyCalendar, timeZone, dtstamp.
     */
    public static function fromGeoJSON(
        callable $featureToEvent,
        array|callable $calendar = [],
        array $options = [],
    ): FromGeoJsonHandler {
        return new FromGeoJsonHandler($featureToEvent, $calendar, $options);
    }
}
