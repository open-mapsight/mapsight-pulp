<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgbfs;

use GuzzleHttp\Client;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

/**
 * Pulp source handler that reads a GBFS discovery endpoint and emits one
 * decoded GeoJSON FeatureCollection file for stations, vehicles, or both.
 */
class SrcGbfsHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['discoveryUrl', 'fileName', 'mode', 'options'];
    }

    public function onStart(): void
    {
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $discoveryUrl = (string) $this->cp->discoveryUrl;
        $fileName = (string) $this->cp->fileName;
        $mode = (string) $this->cp->mode;
        $lang = (string) ($options['lang'] ?? 'en');
        $client = $this->resolveClient($options);

        $activeDiscoveryUrl = $discoveryUrl;

        try {
            $feedUrls = $client->feedUrls($activeDiscoveryUrl, $lang);
        } catch (GbfsRegionNotFoundException $exception) {
            $fallbackUrl = $this->resolveCatalogFallback($client, $options);
            if ($fallbackUrl !== null && $fallbackUrl !== $activeDiscoveryUrl) {
                $activeDiscoveryUrl = $fallbackUrl;
                $feedUrls = $client->feedUrls($activeDiscoveryUrl, $lang);
            } elseif ((bool) ($options['emptyOnRegionNotFound'] ?? false)) {
                $file = new File($fileName);
                $file->content = GbfsGeoJsonBuilder::featureCollection([], [
                    'source' => (string) ($options['source'] ?? 'gbfs'),
                    'discoveryUrl' => $activeDiscoveryUrl,
                    'regionFound' => false,
                ]);
                $this->pushFile($file);

                return;
            } else {
                throw $exception;
            }
        }

        $systemInfo = $client->fetchFeed($feedUrls, 'system_information');
        $system = GbfsGeoJsonBuilder::systemFromInformation($systemInfo, $lang);
        $vehicleTypes = $client->fetchFeed($feedUrls, 'vehicle_types');

        $builderOptions = $options;
        $builderOptions['sourceUrl'] ??= $activeDiscoveryUrl;

        $features = [];
        if ($mode === 'stations' || $mode === 'both') {
            $stationInfo = $client->fetchFeed($feedUrls, 'station_information');
            $stationStatus = $client->fetchFeed($feedUrls, 'station_status');
            $features = array_merge(
                $features,
                GbfsGeoJsonBuilder::stationFeatures($system, $stationInfo, $stationStatus, $vehicleTypes, $builderOptions),
            );
        }

        if ($mode === 'vehicles' || $mode === 'both') {
            $vehicleStatus = isset($feedUrls['vehicle_status'])
                ? $client->fetchFeed($feedUrls, 'vehicle_status')
                : $client->fetchFeed($feedUrls, 'free_bike_status');
            $features = array_merge(
                $features,
                GbfsGeoJsonBuilder::vehicleFeatures($system, $vehicleStatus, $vehicleTypes, $builderOptions),
            );
        }

        $file = new File($fileName);
        $file->content = GbfsGeoJsonBuilder::featureCollection($features, [
            'source' => (string) ($options['source'] ?? 'gbfs'),
            'discoveryUrl' => $activeDiscoveryUrl,
            'system' => $system,
            'regionFound' => true,
        ]);
        $this->pushFile($file);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveClient(array $options): GbfsClient
    {
        if (($options['client'] ?? null) instanceof GbfsClient) {
            return $options['client'];
        }

        $httpClient = ($options['client'] ?? null) instanceof Client ? $options['client'] : null;

        return new GbfsClient(
            client: $httpClient,
            timeout: (int) ($options['timeout'] ?? 30),
            proxy: isset($options['proxy']) ? (string) $options['proxy'] : null,
            envProxy: (bool) ($options['envProxy'] ?? false),
            headers: is_array($options['headers'] ?? null) ? $options['headers'] : [],
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveCatalogFallback(GbfsClient $client, array $options): ?string
    {
        $catalogUrl = isset($options['catalogUrl']) ? trim((string) $options['catalogUrl']) : '';
        $slugHints = is_array($options['slugHints'] ?? null) ? $options['slugHints'] : [];
        if ($catalogUrl === '' || $slugHints === []) {
            return null;
        }

        $catalog = $client->fetchJson($catalogUrl);

        return GbfsClient::findDiscoveryUrlInCatalog($catalog, $slugHints);
    }
}
