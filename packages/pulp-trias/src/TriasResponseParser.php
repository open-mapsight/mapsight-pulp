<?php

declare(strict_types=1);

namespace OpenMapsight\pulptrias;

use DateTimeImmutable;
use DOMDocument;
use RuntimeException;
use SimpleXMLElement;

/**
 * Parser for VDV 431 TRIAS 1.2 XML responses.
 */
final class TriasResponseParser
{
    /**
     * Parse a TRIAS `StopEventResponse` XML string into normalized stop-event records.
     *
     * @return list<array{
     *     line: string,
     *     direction: string,
     *     plannedTime: string,
     *     estimatedTime: string,
     *     realtime: bool,
     *     delaySeconds: ?int,
     *     cancelled: bool,
     *     mode: string,
     *     operator: string,
     *     stopPointRef: string,
     *     stopPointName: string,
     *     plannedBay: string,
     *     estimatedBay: string,
     * }>
     */
    public static function parseStopEvents(string $xml): array
    {
        $document = self::loadXml($xml);
        $events = self::xpathNodes($document, 'StopEventResult/StopEvent');

        $results = [];
        foreach ($events as $event) {
            $plannedTime = self::firstText($event, [
                'ServiceDeparture/TimetabledTime',
                'ServiceArrival/TimetabledTime',
            ]);
            $estimatedTime = self::firstText($event, [
                'ServiceDeparture/EstimatedTime',
                'ServiceArrival/EstimatedTime',
            ]);
            $line = self::firstText($event, [
                'Service/PublishedLineName/Text',
                'Service/PublishedLineName',
                'Service/LineRef',
            ]);
            $direction = self::firstText($event, [
                'Service/DestinationText/Text',
                'Service/DestinationText',
                'Service/DirectionRef',
            ]);
            $cancelledRaw = strtolower(self::firstText($event, [
                'ThisCall/CallAtStop/Cancelled',
                'Service/Cancelled',
            ]));

            $results[] = [
                'line' => $line,
                'direction' => $direction,
                'plannedTime' => $plannedTime,
                'estimatedTime' => $estimatedTime,
                'realtime' => $estimatedTime !== '',
                'delaySeconds' => self::computeDelaySeconds($plannedTime, $estimatedTime),
                'cancelled' => $cancelledRaw === 'true' || $cancelledRaw === '1',
                'mode' => self::firstText($event, ['Service/Mode/PtMode']),
                'operator' => self::firstText($event, ['Service/OperatorRef']),
                'stopPointRef' => self::firstText($event, ['ThisCall/CallAtStop/StopPointRef']),
                'stopPointName' => self::firstText($event, [
                    'ThisCall/CallAtStop/StopPointName/Text',
                    'ThisCall/CallAtStop/StopPointName',
                ]),
                'plannedBay' => self::firstText($event, [
                    'ThisCall/CallAtStop/PlannedBay/Text',
                    'ThisCall/CallAtStop/PlannedBay',
                ]),
                'estimatedBay' => self::firstText($event, [
                    'ThisCall/CallAtStop/EstimatedBay/Text',
                    'ThisCall/CallAtStop/EstimatedBay',
                ]),
            ];
        }

        return $results;
    }

    /**
     * Extract a protocol-level `<ErrorMessage>` from a TRIAS XML response, if present.
     */
    public static function parseErrorMessage(string $xml): ?string
    {
        $document = self::loadXml($xml);
        $text = self::firstText($document, [
            'ErrorMessage/Text/Text',
            'ErrorMessage/Text',
            'ErrorMessage/Code',
        ]);

        return $text !== '' ? $text : null;
    }

    /**
     * Pretty-print a TRIAS XML payload; returns the input unchanged if it cannot be parsed.
     */
    public static function formatXml(string $xml): string
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $document->preserveWhiteSpace = false;
            $document->formatOutput = true;

            if (!@$document->loadXML($xml)) {
                return $xml;
            }

            return $document->saveXML() ?: $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function loadXml(string $xml): SimpleXMLElement
    {
        $trimmed = trim($xml);
        if ($trimmed === '') {
            throw new RuntimeException('Empty TRIAS XML response');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = simplexml_load_string($trimmed);
            if (!$document instanceof SimpleXMLElement) {
                $errors = libxml_get_errors();
                $message = $errors !== [] ? trim($errors[0]->message) : 'malformed XML';
                throw new RuntimeException('Invalid TRIAS XML response: ' . $message);
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return list<SimpleXMLElement>
     */
    private static function xpathNodes(SimpleXMLElement $context, string $localPath): array
    {
        $xpath = self::toLocalNameXPath($localPath);
        $nodes = $context->xpath($xpath);

        return is_array($nodes) ? $nodes : [];
    }

    /**
     * @param list<string> $paths
     */
    private static function firstText(SimpleXMLElement $context, array $paths): string
    {
        foreach ($paths as $path) {
            $nodes = self::xpathNodes($context, $path);
            foreach ($nodes as $node) {
                $value = trim((string) $node);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    private static function toLocalNameXPath(string $localPath): string
    {
        $segments = array_filter(explode('/', $localPath), static fn(string $s): bool => $s !== '');
        $parts = array_map(static fn(string $name): string => "*[local-name()='{$name}']", $segments);

        return './/' . implode('/', $parts);
    }

    private static function computeDelaySeconds(string $plannedTime, string $estimatedTime): ?int
    {
        if ($plannedTime === '' || $estimatedTime === '') {
            return null;
        }

        try {
            $planned = new DateTimeImmutable($plannedTime);
            $estimated = new DateTimeImmutable($estimatedTime);

            return $estimated->getTimestamp() - $planned->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
