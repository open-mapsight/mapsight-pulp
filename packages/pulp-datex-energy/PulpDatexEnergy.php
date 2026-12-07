<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulp\SrcFileHandler;
use OpenMapsight\pulp\SrcHttpHandler;
use OpenMapsight\pulpdatexenergy\AccumulateStatusHandler;
use OpenMapsight\pulpdatexenergy\CombineCoincidentHandler;
use OpenMapsight\pulpdatexenergy\DatexEnergySiteMerger;
use OpenMapsight\pulpdatexenergy\DatexEnergySitesBuilder;
use OpenMapsight\pulpdatexenergy\DatexEnergyStatus;
use OpenMapsight\pulpdatexenergy\GeoJsonHandler;
use OpenMapsight\pulpdatexenergy\MergeStatusHandler;
use OpenMapsight\pulpdatexenergy\StatusHandler;

class PulpDatexEnergy
{
    public const SUBSCRIPTION_URL = PulpMobilithek::SUBSCRIPTION_URL;

    /**
     * Configures `Pulp::srcHttp` for a Mobilithek subscription GET.
     *
     * Same helper as `PulpMobilithek::srcMobilithek()`. Certificate path,
     * password, and subscription ID stay caller-supplied.
     *
     * @param array<string, mixed> $guzzleOptions
     * @param array<string, mixed> $options
     */
    public static function srcMobilithek(
        string $subscriptionId,
        string $certPath,
        string $certPassword,
        ?string $ifModifiedSince = null,
        string $aliasFileName = 'mobilithek.json',
        array $guzzleOptions = [],
        array $options = [],
    ): SrcHttpHandler {
        return PulpMobilithek::srcMobilithek(
            $subscriptionId,
            $certPath,
            $certPassword,
            $ifModifiedSince,
            $aliasFileName,
            $guzzleOptions,
            $options
        );
    }

    /**
     * Source from a Mobilithek subscription or fall back to an offline fixture file.
     *
     * @param array<string, mixed> $guzzleOptions
     * @param array<string, mixed> $options
     */
    public static function srcMobilithekOrFixture(
        string $subscriptionId,
        string $certPath,
        string $certPassword,
        ?string $fixturePath = null,
        ?string $ifModifiedSince = null,
        string $aliasFileName = 'mobilithek.json',
        array $guzzleOptions = [],
        array $options = [],
    ): SrcHttpHandler|SrcFileHandler {
        return PulpMobilithek::srcOrFixture(
            $subscriptionId,
            $certPath,
            $certPassword,
            $fixturePath,
            $ifModifiedSince,
            $aliasFileName,
            $guzzleOptions,
            $options,
        );
    }

    /**
     * Default Mobilithek Guzzle options: gzip, P12 client cert, subscription query.
     *
     * @param array<string, mixed> $guzzleOptions
     * @return array<string, mixed>
     */
    public static function mobilithekGuzzleOptions(
        string $subscriptionId,
        string $certPath,
        string $certPassword,
        ?string $ifModifiedSince = null,
        array $guzzleOptions = [],
    ): array {
        return PulpMobilithek::mobilithekGuzzleOptions(
            $subscriptionId,
            $certPath,
            $certPassword,
            $ifModifiedSince,
            $guzzleOptions
        );
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $bbox
     * @param array<string, mixed> $options
     */
    public static function sitesGeoJson(
        array $bbox,
        string $sourceUrl = '',
        string $sourceName = 'DATEX Energy',
        ?string $documentationUrl = null,
        ?string $publicSourceUrl = null,
        array $options = [],
    ): GeoJsonHandler {
        return new GeoJsonHandler(
            $bbox,
            $sourceUrl,
            $sourceName,
            $documentationUrl,
            $publicSourceUrl,
            $options
        );
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $bbox
     * @param array<string, mixed> $options
     */
    public static function sitesBuilder(
        array $bbox,
        string $sourceUrl = '',
        string $sourceName = 'DATEX Energy',
        ?string $documentationUrl = null,
        ?string $publicSourceUrl = null,
        array $options = [],
    ): DatexEnergySitesBuilder {
        return new DatexEnergySitesBuilder(
            $bbox,
            $sourceUrl,
            $sourceName,
            $documentationUrl,
            $publicSourceUrl,
            isset($options['preferredLang']) ? (string) $options['preferredLang'] : null
        );
    }

    public static function statusRecords(): StatusHandler
    {
        return new StatusHandler();
    }

    /**
     * SNAPSHOT/DELTA accumulator that reads and writes `$cachePath`.
     * Applies files in order; HTTP 304/204 leave the cache as-is.
     * Detects snapshots from DATEX metadata, guards against older point updates,
     * and atomically commits after the source completes. Serialize cache writers.
     * Head probes marked mobilithekAdvanceCursor=false do not advance the cursor.
     */
    public static function accumulateStatus(string $cachePath): AccumulateStatusHandler
    {
        return new AccumulateStatusHandler($cachePath);
    }

    /**
     * @param array<string, array{evseId: string, status: string, lastUpdated: string, siteId: string, stationId: string}> $statusByEvse
     */
    public static function mergeStatus(array $statusByEvse): MergeStatusHandler
    {
        return new MergeStatusHandler($statusByEvse);
    }

    /**
     * @param array<string, mixed> $publication
     * @return list<array{evseId: string, status: string, lastUpdated: string, siteId: string, stationId: string}>
     */
    public static function extractPointStatuses(array $publication): array
    {
        return DatexEnergyStatus::extractPointStatuses($publication);
    }

    /**
     * @param array<string, mixed> $cache
     * @param list<array{evseId: string, status: string, lastUpdated: string, siteId: string, stationId: string}> $points
     * @return array<string, mixed>
     */
    public static function applyPacketToCache(array $cache, array $points, string $packetType, string $lastModified): array
    {
        return DatexEnergyStatus::applyPacketToCache($cache, $points, $packetType, $lastModified);
    }

    /**
     * Merge local and remote charging site features by spatial proximity within `$meters`.
     *
     * @param list<array<string, mixed>> $localFeatures
     * @param list<array<string, mixed>> $remoteFeatures
     * @param ?callable(array<string, mixed>, array<string, mixed>, float): array<string, mixed> $onMatch
     * @return list<array<string, mixed>>
     */
    public static function mergeLocalSites(
        array $localFeatures,
        array $remoteFeatures,
        float $meters = DatexEnergySiteMerger::DEFAULT_MATCH_METERS,
        ?callable $onMatch = null,
    ): array {
        return DatexEnergySiteMerger::mergeLocalAndRemote($localFeatures, $remoteFeatures, $meters, $onMatch);
    }

    /**
     * Collapse coincident charging site features within `$meters` into single features.
     *
     * @param list<array<string, mixed>> $features
     * @param ?callable(list<array<string, mixed>>): array<string, mixed> $combiner
     * @return list<array<string, mixed>>
     */
    public static function combineCoincidentSites(
        array $features,
        float $meters = DatexEnergySiteMerger::DEFAULT_COMBINE_METERS,
        ?callable $combiner = null,
    ): array {
        return DatexEnergySiteMerger::combineCoincident($features, $meters, $combiner);
    }

    /**
     * Transform handler that collapses coincident point features in incoming GeoJSON FeatureCollections.
     *
     * @param ?callable(list<array<string, mixed>>): array<string, mixed> $combiner
     */
    public static function combineCoincident(
        float $meters = DatexEnergySiteMerger::DEFAULT_COMBINE_METERS,
        ?callable $combiner = null,
    ): CombineCoincidentHandler {
        return new CombineCoincidentHandler($meters, $combiner);
    }

    /**
     * @param array<string, mixed> $featureCollection
     * @param array<string, array{evseId: string, status: string, lastUpdated: string, siteId: string, stationId: string}> $statusByEvse
     * @return array{featureCollection: array<string, mixed>, matched: int, unmatched: int}
     */
    public static function mergeStatusIntoFeatureCollection(array $featureCollection, array $statusByEvse): array
    {
        return DatexEnergyStatus::mergeStatusIntoFeatureCollection($featureCollection, $statusByEvse);
    }
}
