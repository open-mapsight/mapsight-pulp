<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgbfs;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;

/**
 * Replaces decoded GBFS feed files with one GeoJSON FeatureCollection built by
 * `GbfsGeoJsonBuilder`. See `PulpGbfs::toGeoJSON()`.
 */
class ToGeoJSONHandler extends AbstractHandler
{
    /** Feeds this step reads, matched against the file name without directory and extension. */
    public const FEEDS = [
        'system_information',
        'vehicle_types',
        'station_information',
        'station_status',
        'vehicle_status',
        'free_bike_status',
    ];

    /** @var array<string, array<mixed>> */
    private array $feeds = [];

    protected function getConstructorParamDefs(): array
    {
        return ['fileName', 'options'];
    }

    public function onFile(File $file): void
    {
        $feed = pathinfo((string) $file->fileName, PATHINFO_FILENAME);
        if (!in_array($feed, self::FEEDS, true)) {
            $this->pushFile($file);

            return;
        }

        $content = $file->content;
        if (!is_array($content)) {
            throw new RuntimeException(
                'toGeoJSON() expects decoded GBFS JSON in "' . $file->fileName
                . '". Decode it with PulpJSON::decodeJSON() first.'
            );
        }
        if (isset($this->feeds[$feed])) {
            throw new RuntimeException(
                'toGeoJSON() got the ' . $feed . ' feed twice ("' . $file->fileName
                . '"). Build one GBFS system per step.'
            );
        }

        $this->feeds[$feed] = $content;
    }

    public function onEnd(): void
    {
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $lang = (string) ($options['lang'] ?? 'en');
        $system = GbfsGeoJsonBuilder::systemFromInformation($this->feeds['system_information'] ?? [], $lang);
        $vehicleTypes = $this->feeds['vehicle_types'] ?? [];

        $features = [];
        if (isset($this->feeds['station_information'])) {
            $features = GbfsGeoJsonBuilder::stationFeatures(
                $system,
                $this->feeds['station_information'],
                $this->feeds['station_status'] ?? [],
                $vehicleTypes,
                $options,
            );
        }

        $vehicleStatus = $this->feeds['vehicle_status'] ?? $this->feeds['free_bike_status'] ?? null;
        if ($vehicleStatus !== null) {
            $features = array_merge(
                $features,
                GbfsGeoJsonBuilder::vehicleFeatures($system, $vehicleStatus, $vehicleTypes, $options),
            );
        }

        $file = new File((string) $this->cp->fileName);
        $file->content = GbfsGeoJsonBuilder::featureCollection($features, [
            'source' => (string) ($options['source'] ?? 'gbfs'),
            'system' => $system,
        ]);
        $this->pushFile($file);
    }
}
