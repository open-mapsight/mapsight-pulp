<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulpgbfs\SrcGbfsHandler;

class PulpGbfs
{
    /**
     * Fetch GBFS stations (`station_information` + `station_status`) and emit one
     * decoded GeoJSON FeatureCollection file.
     *
     * @param array<string, mixed> $options See `SrcGbfsHandler` / `GbfsGeoJsonBuilder`.
     */
    public static function srcStations(
        string $discoveryUrl,
        string $fileName = 'stations.geojson',
        array $options = [],
    ): SrcGbfsHandler {
        return new SrcGbfsHandler($discoveryUrl, $fileName, 'stations', $options);
    }

    /**
     * Fetch GBFS free-floating or docked vehicles (`vehicle_status` / `free_bike_status`)
     * and emit one decoded GeoJSON FeatureCollection file.
     *
     * @param array<string, mixed> $options See `SrcGbfsHandler` / `GbfsGeoJsonBuilder`.
     */
    public static function srcVehicles(
        string $discoveryUrl,
        string $fileName = 'vehicles.geojson',
        array $options = [],
    ): SrcGbfsHandler {
        return new SrcGbfsHandler($discoveryUrl, $fileName, 'vehicles', $options);
    }

    /**
     * Fetch both stations and vehicles from a GBFS discovery endpoint and emit one
     * combined decoded GeoJSON FeatureCollection file.
     *
     * @param array<string, mixed> $options See `SrcGbfsHandler` / `GbfsGeoJsonBuilder`.
     */
    public static function srcGbfs(
        string $discoveryUrl,
        string $fileName = 'gbfs.geojson',
        array $options = [],
    ): SrcGbfsHandler {
        return new SrcGbfsHandler($discoveryUrl, $fileName, 'both', $options);
    }
}
