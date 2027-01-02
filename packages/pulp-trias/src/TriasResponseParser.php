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
            // A stop event also lists PreviousCall and OnwardCall blocks with their own
            // CallAtStop data, so read only direct children of ThisCall and Service.
            $call = self::childNode($event, 'ThisCall/CallAtStop');
            $service = self::childNode($event, 'Service');
            $timing = $call !== null ? self::timingBlock($call) : null;

            $plannedTime = self::childText($timing, ['TimetabledTime']);
            $estimatedTime = self::childText($timing, ['EstimatedTime']);
            $cancelledRaw = self::childText($call, ['Cancelled']);
            if ($cancelledRaw === '') {
                $cancelledRaw = self::childText($service, ['Cancelled']);
            }
            $cancelledRaw = strtolower($cancelledRaw);

            $results[] = [
                'line' => self::childText($service, ['PublishedLineName/Text', 'PublishedLineName', 'LineRef']),
                'direction' => self::childText($service, ['DestinationText/Text', 'DestinationText', 'DirectionRef']),
                'plannedTime' => $plannedTime,
                'estimatedTime' => $estimatedTime,
                'realtime' => $estimatedTime !== '',
                'delaySeconds' => self::computeDelaySeconds($plannedTime, $estimatedTime),
                'cancelled' => $cancelledRaw === 'true' || $cancelledRaw === '1',
                'mode' => self::childText($service, ['Mode/PtMode']),
                'operator' => self::childText($service, ['OperatorRef']),
                'stopPointRef' => self::childText($call, ['StopPointRef']),
                'stopPointName' => self::childText($call, ['StopPointName/Text', 'StopPointName']),
                'plannedBay' => self::childText($call, ['PlannedBay/Text', 'PlannedBay']),
                'estimatedBay' => self::childText($call, ['EstimatedBay/Text', 'EstimatedBay']),
            ];
        }

        return $results;
    }

    /**
     * The departure block of the requested call, or its arrival block at the last stop.
     * Planned and estimated time both come from this one block.
     */
    private static function timingBlock(SimpleXMLElement $call): ?SimpleXMLElement
    {
        foreach (['ServiceDeparture', 'ServiceArrival'] as $name) {
            $block = self::childNode($call, $name);
            if ($block !== null && self::childText($block, ['TimetabledTime', 'EstimatedTime']) !== '') {
                return $block;
            }
        }

        return null;
    }

    private static function childNode(SimpleXMLElement $context, string $localPath): ?SimpleXMLElement
    {
        return self::xpathNodes($context, $localPath, './')[0] ?? null;
    }

    /**
     * First non-empty text at one of the paths below `$context`'s direct children.
     *
     * @param list<string> $paths
     */
    private static function childText(?SimpleXMLElement $context, array $paths): string
    {
        return $context !== null ? self::firstText($context, $paths, './') : '';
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
    private static function xpathNodes(SimpleXMLElement $context, string $localPath, string $axis = './/'): array
    {
        $xpath = self::toLocalNameXPath($localPath, $axis);
        $nodes = $context->xpath($xpath);

        return is_array($nodes) ? $nodes : [];
    }

    /**
     * @param list<string> $paths
     * @param string $axis `.//` searches all descendants, `./` starts at direct children.
     */
    private static function firstText(SimpleXMLElement $context, array $paths, string $axis = './/'): string
    {
        foreach ($paths as $path) {
            $nodes = self::xpathNodes($context, $path, $axis);
            foreach ($nodes as $node) {
                $value = trim((string) $node);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    private static function toLocalNameXPath(string $localPath, string $axis): string
    {
        $segments = array_filter(explode('/', $localPath), static fn(string $s): bool => $s !== '');
        $parts = array_map(static fn(string $name): string => "*[local-name()='{$name}']", $segments);

        return $axis . implode('/', $parts);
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
