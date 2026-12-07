<?php

declare(strict_types=1);

namespace OpenMapsight\pulptrias;

use InvalidArgumentException;

/**
 * VDV 431 TRIAS 1.2 XML request builders.
 */
final class TriasRequestBuilder
{
    public const TRIAS_NAMESPACE = 'http://www.vdv.de/trias';
    public const SIRI_NAMESPACE = 'http://www.siri.org.uk/siri';

    /**
     * Build a TRIAS 1.2 `StopEventRequest` XML payload.
     *
     * Options:
     * - `limit`: max number of results (default `10`, clamped to `>= 1`)
     * - `stopEventType`: `'departure'` (default), `'arrival'`, or `'both'`
     * - `includeRealtimeData`: bool (default `true`)
     * - `depArrTime`: optional ISO-8601 timestamp string for `<DepArrTime>`
     * - `timestamp`: optional ISO-8601 request timestamp (defaults to current UTC time)
     * - `useSiriPrefix`: use `<siri:RequestTimestamp>` / `<siri:RequestorRef>` (default `false`)
     *
     * @param array<string, mixed> $options
     */
    public static function stopEventRequest(string $stopPointRef, string $requestorRef, array $options = []): string
    {
        $stopPointRef = trim($stopPointRef);
        $requestorRef = trim($requestorRef);
        if ($stopPointRef === '') {
            throw new InvalidArgumentException('stopPointRef must not be empty');
        }
        if ($requestorRef === '') {
            throw new InvalidArgumentException('requestorRef must not be empty');
        }

        $limit = max(1, (int) ($options['limit'] ?? 10));
        $stopEventType = (string) ($options['stopEventType'] ?? 'departure');
        if (!in_array($stopEventType, ['departure', 'arrival', 'both'], true)) {
            throw new InvalidArgumentException('Invalid stopEventType "' . $stopEventType . '"');
        }
        $includeRealtime = (bool) ($options['includeRealtimeData'] ?? true) ? 'true' : 'false';
        $depArrTime = isset($options['depArrTime']) && is_string($options['depArrTime']) && trim($options['depArrTime']) !== ''
            ? trim($options['depArrTime'])
            : null;
        $timestamp = isset($options['timestamp']) && is_string($options['timestamp']) && trim($options['timestamp']) !== ''
            ? trim($options['timestamp'])
            : gmdate('Y-m-d\TH:i:s\Z');
        $useSiriPrefix = (bool) ($options['useSiriPrefix'] ?? false);

        $escapedStop = self::xml($stopPointRef);
        $depArrXml = $depArrTime !== null ? "\n          <DepArrTime>" . self::xml($depArrTime) . '</DepArrTime>' : '';

        $payload = <<<XML
                  <StopEventRequest>
                    <Location>
                      <LocationRef>
                        <StopPointRef>{$escapedStop}</StopPointRef>
                      </LocationRef>{$depArrXml}
                    </Location>
                    <Params>
                      <NumberOfResults>{$limit}</NumberOfResults>
                      <StopEventType>{$stopEventType}</StopEventType>
                      <IncludeRealtimeData>{$includeRealtime}</IncludeRealtimeData>
                    </Params>
                  </StopEventRequest>
            XML;

        return self::wrapServiceRequest($payload, $requestorRef, $timestamp, $useSiriPrefix);
    }

    /**
     * Build a TRIAS 1.2 `TripRequest` XML payload.
     *
     * `$origin` and `$destination` each accept one of:
     * - `['stopPointRef' => 'de:00000:1001']`
     * - `['lon' => 9.75, 'lat' => 50.25]`
     * - `['locality' => 'City', 'street' => 'Main St', 'houseNumber' => '1']`
     * Plus an optional `'depArrTime'` ISO-8601 string on either endpoint.
     *
     * Options:
     * - `limit`: int (default `5`)
     * - `algorithmType`: optional string (e.g. `'minChanges'`, `'fastest'`)
     * - `includeFares`: optional bool
     * - `includeTrackSections`: optional bool
     * - `includeIntermediateStops`: optional bool
     * - `timestamp`: optional ISO-8601 request timestamp
     * - `useSiriPrefix`: use `siri:` envelope prefix (default `true`)
     *
     * @param array<string, mixed> $origin
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $options
     */
    public static function tripRequest(array $origin, array $destination, string $requestorRef, array $options = []): string
    {
        $requestorRef = trim($requestorRef);
        if ($requestorRef === '') {
            throw new InvalidArgumentException('requestorRef must not be empty');
        }

        $limit = max(1, (int) ($options['limit'] ?? 5));
        $timestamp = isset($options['timestamp']) && is_string($options['timestamp']) && trim($options['timestamp']) !== ''
            ? trim($options['timestamp'])
            : gmdate('Y-m-d\TH:i:s\Z');
        $useSiriPrefix = (bool) ($options['useSiriPrefix'] ?? true);

        $originXml = self::buildLocationBlock('Origin', $origin);
        $destinationXml = self::buildLocationBlock('Destination', $destination);

        $paramLines = ["          <NumberOfResults>{$limit}</NumberOfResults>"];
        if (isset($options['algorithmType']) && is_string($options['algorithmType']) && trim($options['algorithmType']) !== '') {
            $paramLines[] = '          <AlgorithmType>' . self::xml(trim($options['algorithmType'])) . '</AlgorithmType>';
        }
        if (array_key_exists('includeFares', $options) && $options['includeFares'] !== null) {
            $paramLines[] = '          <IncludeFares>' . ((bool) $options['includeFares'] ? 'true' : 'false') . '</IncludeFares>';
        }
        if (array_key_exists('includeTrackSections', $options) && $options['includeTrackSections'] !== null) {
            $paramLines[] = '          <IncludeTrackSections>' . ((bool) $options['includeTrackSections'] ? 'true' : 'false') . '</IncludeTrackSections>';
        }
        if (array_key_exists('includeIntermediateStops', $options) && $options['includeIntermediateStops'] !== null) {
            $paramLines[] = '          <IncludeIntermediateStops>' . ((bool) $options['includeIntermediateStops'] ? 'true' : 'false') . '</IncludeIntermediateStops>';
        }

        $paramsXml = implode("\n", $paramLines);
        $payload = <<<XML
                  <TripRequest>
            {$originXml}
            {$destinationXml}
                    <Params>
            {$paramsXml}
                    </Params>
                  </TripRequest>
            XML;

        return self::wrapServiceRequest($payload, $requestorRef, $timestamp, $useSiriPrefix);
    }

    /**
     * @param array<string, mixed> $location
     */
    private static function buildLocationBlock(string $tag, array $location): string
    {
        $refLines = [];
        if (isset($location['stopPointRef']) && is_string($location['stopPointRef']) && trim($location['stopPointRef']) !== '') {
            $refLines[] = '            <StopPointRef>' . self::xml(trim($location['stopPointRef'])) . '</StopPointRef>';
        } elseif (isset($location['lon'], $location['lat']) && is_numeric($location['lon']) && is_numeric($location['lat'])) {
            $refLines[] = '            <GeoPosition>';
            $refLines[] = '              <Longitude>' . self::xml((string) $location['lon']) . '</Longitude>';
            $refLines[] = '              <Latitude>' . self::xml((string) $location['lat']) . '</Latitude>';
            $refLines[] = '            </GeoPosition>';
        } elseif (isset($location['locality']) || isset($location['street']) || isset($location['houseNumber'])) {
            $refLines[] = '            <AddressRef>';
            if (isset($location['locality']) && trim((string) $location['locality']) !== '') {
                $refLines[] = '              <LocalityName>' . self::xml(trim((string) $location['locality'])) . '</LocalityName>';
            }
            if (isset($location['street']) && trim((string) $location['street']) !== '') {
                $refLines[] = '              <StreetName>' . self::xml(trim((string) $location['street'])) . '</StreetName>';
            }
            if (isset($location['houseNumber']) && trim((string) $location['houseNumber']) !== '') {
                $refLines[] = '              <HouseNumber>' . self::xml(trim((string) $location['houseNumber'])) . '</HouseNumber>';
            }
            $refLines[] = '            </AddressRef>';
        } else {
            throw new InvalidArgumentException($tag . ' must provide stopPointRef, lon/lat, or address fields');
        }

        $refXml = implode("\n", $refLines);
        $depArr = isset($location['depArrTime']) && is_string($location['depArrTime']) && trim($location['depArrTime']) !== ''
            ? "\n          <DepArrTime>" . self::xml(trim($location['depArrTime'])) . '</DepArrTime>'
            : '';

        return <<<XML
                    <{$tag}>
                      <LocationRef>
            {$refXml}
                      </LocationRef>{$depArr}
                    </{$tag}>
            XML;
    }

    private static function wrapServiceRequest(string $payload, string $requestorRef, string $timestamp, bool $useSiriPrefix): string
    {
        $escapedRef = self::xml($requestorRef);
        $escapedTs = self::xml($timestamp);
        $nsAttrs = 'version="1.2" xmlns="' . self::TRIAS_NAMESPACE . '"';
        $prefix = '';
        if ($useSiriPrefix) {
            $nsAttrs .= ' xmlns:siri="' . self::SIRI_NAMESPACE . '"';
            $prefix = 'siri:';
        }

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <Trias {$nsAttrs}>
              <ServiceRequest>
                <{$prefix}RequestTimestamp>{$escapedTs}</{$prefix}RequestTimestamp>
                <{$prefix}RequestorRef>{$escapedRef}</{$prefix}RequestorRef>
                <RequestPayload>
            {$payload}
                </RequestPayload>
              </ServiceRequest>
            </Trias>
            XML;
    }

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
