<?php

declare(strict_types=1);

namespace OpenMapsight;

use OpenMapsight\pulptrias\ParseStopEventsHandler;
use OpenMapsight\pulptrias\TriasRequestBuilder;

class PulpTrias
{
    /**
     * Headers for a TRIAS POST. Merge authentication headers on top.
     */
    public const REQUEST_HEADERS = [
        'Content-Type' => 'text/xml; charset=utf-8',
        'Accept' => 'text/xml, application/xml',
    ];

    /**
     * TRIAS 1.2 `StopEventRequest` XML, for example as the `body` of a `Pulp::srcHttp()` POST.
     *
     * @param array<string, mixed> $options See `TriasRequestBuilder::stopEventRequest()`.
     */
    public static function stopEventRequest(string $stopPointRef, string $requestorRef, array $options = []): string
    {
        return TriasRequestBuilder::stopEventRequest($stopPointRef, $requestorRef, $options);
    }

    /**
     * TRIAS 1.2 `TripRequest` XML, for example as the `body` of a `Pulp::srcHttp()` POST.
     *
     * @param array<string, mixed> $origin See `TriasRequestBuilder::tripRequest()`.
     * @param array<string, mixed> $destination See `TriasRequestBuilder::tripRequest()`.
     * @param array<string, mixed> $options See `TriasRequestBuilder::tripRequest()`.
     */
    public static function tripRequest(array $origin, array $destination, string $requestorRef, array $options = []): string
    {
        return TriasRequestBuilder::tripRequest($origin, $destination, $requestorRef, $options);
    }

    /**
     * Parse incoming TRIAS `StopEventResponse` XML files into lists of stop-event records.
     *
     * ## Options
     * * `throwOnErrorMessage`: throw when the response carries a TRIAS `<ErrorMessage>`,
     *   such as an access error or "no events found". With `false` such a response
     *   parses to its events, usually none. (default: `true`)
     *
     * @param array<string, mixed> $options
     */
    public static function parseStopEvents(array $options = []): ParseStopEventsHandler
    {
        return new ParseStopEventsHandler($options);
    }
}
