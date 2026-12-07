<?php

declare(strict_types=1);

namespace OpenMapsight;

use GuzzleHttp\Client;
use OpenMapsight\pulptrias\ParseStopEventsHandler;
use OpenMapsight\pulptrias\SrcStopEventsHandler;
use OpenMapsight\pulptrias\TriasClient;

class PulpTrias
{
    /**
     * Create a configured TRIAS 1.2 HTTP client.
     *
     * @param array<string, mixed> $options See `TriasClient::__construct()`.
     */
    public static function client(
        string $endpointUrl,
        string $requestorRef,
        array $options = [],
        ?Client $httpClient = null,
    ): TriasClient {
        return new TriasClient($endpointUrl, $requestorRef, $httpClient, $options);
    }

    /**
     * Fetch TRIAS stop events for one stop ID (emitting `['stopId' => ..., 'events' => [...]]`)
     * or a list of stop IDs (emitting one file per stop, or one combined file when `combine => true`).
     *
     * @param string|list<string> $stopPointRefs
     * @param array<string, mixed> $options
     */
    public static function srcStopEvents(
        TriasClient $client,
        string|array $stopPointRefs,
        string $fileName = 'departures.json',
        array $options = [],
    ): SrcStopEventsHandler {
        return new SrcStopEventsHandler($client, $stopPointRefs, $fileName, $options);
    }

    /**
     * Transform handler that parses incoming TRIAS `StopEventResponse` XML files into arrays.
     */
    public static function parseStopEvents(): ParseStopEventsHandler
    {
        return new ParseStopEventsHandler();
    }
}
