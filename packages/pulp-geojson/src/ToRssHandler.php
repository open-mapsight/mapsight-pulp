<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use geoPHP;
use GeoRSS;
use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;
use XMLWriter;

/**
 * Writes a GeoJSON FeatureCollection as an RSS 2.0 feed.
 *
 * The item mapper `(array $feature, File $file): array|string|null` returns an item description
 * (see ITEM_KEYS), a pre-rendered `<item>` XML string, or null to skip the feature.
 *
 * The channel is an array of channel elements (see CHANNEL_KEYS) or a callable
 * `(File $file, array $items): array|string`. A callable returning a string is the legacy
 * channel mapper: its string becomes the `<channel>` element verbatim.
 *
 * Dates default to the collection's `buildTimestamp` member, so the same input gives the same
 * feed. Without `buildTimestamp` the current time is used.
 */
class ToRssHandler extends AbstractHandler
{
    public const CHANNEL_KEYS = [
        'title',
        'link',
        'description',
        'language',
        'copyright',
        'managingEditor',
        'webMaster',
        'pubDate',
        'lastBuildDate',
        'categories',
        'generator',
        'docs',
        'ttl',
        'selfLink',
    ];

    public const ITEM_KEYS = [
        'title',
        'link',
        'description',
        'author',
        'categories',
        'comments',
        'guid',
        'guidIsPermaLink',
        'pubDate',
        'content',
        'geometry',
    ];

    private const NAMESPACES = [
        'xmlns:content' => 'http://purl.org/rss/1.0/modules/content/',
        'xmlns:atom' => 'http://www.w3.org/2005/Atom',
        'xmlns:georss' => 'http://www.georss.org/georss',
        'xmlns:gml' => 'http://www.opengis.net/gml',
    ];

    /**
     * @throws Exception
     */
    protected static function mapGeometry($geoJsonGeometry): string
    {
        $geometry = geoPHP::load($geoJsonGeometry, 'json');

        return (new GeoRSS())->write($geometry, 'georss');
    }

    /**
     * Default item: `name` as title, the feature id as guid, `description` as description and
     * `content:encoded`, the geometry as GeoRSS and the collection's `buildTimestamp` as date.
     */
    public static function defaultItem(array $feature, ?File $file = null): array
    {
        $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
        $id = $feature['id'] ?? $properties['id'] ?? null;
        $description = isset($properties['description']) ? (string) $properties['description'] : null;

        return [
            'title' => strip_tags((string) ($properties['name'] ?? '')),
            'guid' => $id !== null ? (string) $id : null,
            'pubDate' => self::referenceDate($file),
            'description' => $description ?? '',
            'content' => $description,
            'geometry' => $feature['geometry'] ?? null,
        ];
    }

    /**
     * Legacy item mapper returning a pre-rendered `<item>` string.
     *
     * @deprecated Return an item array instead, see {@see self::defaultItem()}.
     * @throws Exception
     */
    public static function defaultFeatureToItemMapper(array $feature): string
    {
        $dateTimeString = (new DateTime())->format(DateTimeInterface::RSS);
        $id = self::escape((string) ($feature['properties']['id'] ?? ''));
        $title = self::escape(strip_tags((string) ($feature['properties']['name'] ?? '')));
        $description = self::cdata((string) ($feature['properties']['description'] ?? ''));
        $geometryString = isset($feature['geometry']) ? self::mapGeometry(json_encode($feature['geometry'])) : '';

        return <<<XML
            		<item>
            			<guid isPermaLink="false">$id</guid>
            			<pubDate>$dateTimeString</pubDate>
            			<title>$title</title>
            			<description>$description</description>
            			<content:encoded>$description</content:encoded>
            			$geometryString
            		</item>
            XML;
    }

    /**
     * Legacy channel mapper returning a pre-rendered `<channel>` string.
     *
     * @deprecated Pass a channel array instead.
     */
    public static function defaultChannelMapper($file, $items): string
    {
        $itemsString = implode("\n\r", $items);
        $dateTimeString = (new DateTime())->format(DateTimeInterface::RSS);

        return <<<XML
            	<channel>
            		<pubDate>$dateTimeString</pubDate>
            		<lastBuildDate>$dateTimeString</lastBuildDate>

            		$itemsString
            	</channel>
            XML;
    }

    protected function getConstructorParamDefs(): array
    {
        return [
            'featureToItemsMapper',
            'channelMapper',
            [
                'key' => 'options',
                'default' => [
                    'fileName' => null,
                ],
                'handler' => 'merge',
            ],
        ];
    }

    /**
     * @throws Exception
     */
    public function onFile(File $file): void
    {
        Utils::assertGeoJSONFile($file);

        /** @var array $data */
        $data = $file->content;

        $itemMapper = $this->cp->featureToItemsMapper ?? self::defaultItem(...);
        if (!is_callable($itemMapper)) {
            throw new RuntimeException('RSS item mapper is not callable');
        }

        $items = [];
        foreach (Utils::extractFeatures($data) as $feature) {
            $item = $itemMapper($feature, $file);

            if ($item === null || $item === false) {
                continue;
            }

            if (!is_array($item) && !is_string($item)) {
                throw new RuntimeException('RSS item mapper must return an array, a string or null');
            }

            $items[] = $item;
        }

        $channel = $this->cp->channelMapper ?? [];
        if (!is_array($channel) || is_callable($channel)) {
            if (!is_callable($channel)) {
                throw new RuntimeException('RSS channel must be an array or a callable');
            }

            // Channel callables get rendered `<item>` strings, as the legacy channel mappers expect.
            $channel = $channel($file, array_map(
                static fn(array|string $item): string => is_string($item) ? $item : self::renderItem($item),
                $items
            ));
        }

        if (is_string($channel)) {
            $content = self::legacyDocument($channel);
        } elseif (is_array($channel)) {
            $content = $this->document($file, $channel, $items);
        } else {
            throw new RuntimeException('RSS channel mapper must return an array or a string');
        }

        $fileName = $this->cp->options['fileName'] ?? null;
        if ($fileName !== null) {
            $file->fileName = is_callable($fileName) ? $fileName($file) : (string) $fileName;
        }

        $file->content = $content;
        $this->pushFile($file);
    }

    /**
     * @param list<array|string> $items
     * @throws Exception
     */
    private function document(File $file, array $channel, array $items): string
    {
        $unknown = array_diff(array_keys($channel), self::CHANNEL_KEYS);
        if ($unknown !== []) {
            throw new RuntimeException('Unknown RSS channel element(s): ' . implode(', ', $unknown));
        }

        $date = self::referenceDate($file);
        $channel += [
            'title' => preg_replace('/\.[^.]*$/', '', basename((string) $file->fileName)),
            'description' => '',
            'pubDate' => $date,
            'lastBuildDate' => $date,
        ];

        $x = new XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->setIndentString('  ');
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('rss');
        $x->writeAttribute('version', '2.0');
        foreach (self::NAMESPACES as $name => $uri) {
            $x->writeAttribute($name, $uri);
        }
        $x->startElement('channel');

        foreach (['title', 'link', 'description', 'language', 'copyright', 'managingEditor', 'webMaster'] as $key) {
            self::writeText($x, $key, $channel[$key] ?? null);
        }
        self::writeDate($x, 'pubDate', $channel['pubDate'] ?? null);
        self::writeDate($x, 'lastBuildDate', $channel['lastBuildDate'] ?? null);
        foreach (self::listOf($channel['categories'] ?? null) as $category) {
            self::writeText($x, 'category', $category);
        }
        foreach (['generator', 'docs', 'ttl'] as $key) {
            self::writeText($x, $key, $channel[$key] ?? null);
        }
        if (($channel['selfLink'] ?? null) !== null) {
            $x->startElement('atom:link');
            $x->writeAttribute('href', (string) $channel['selfLink']);
            $x->writeAttribute('rel', 'self');
            $x->writeAttribute('type', 'application/rss+xml');
            $x->endElement();
        }

        foreach ($items as $item) {
            if (is_string($item)) {
                $x->writeRaw("\n" . $item . "\n");
            } else {
                self::writeItem($x, $item);
            }
        }

        $x->endElement();
        $x->endElement();
        $x->endDocument();

        return $x->outputMemory();
    }

    /**
     * @throws Exception
     */
    private static function writeItem(XMLWriter $x, array $item): void
    {
        $unknown = array_diff(array_keys($item), self::ITEM_KEYS);
        if ($unknown !== []) {
            throw new RuntimeException('Unknown RSS item element(s): ' . implode(', ', $unknown));
        }

        $x->startElement('item');
        foreach (['title', 'link', 'description', 'author'] as $key) {
            self::writeText($x, $key, $item[$key] ?? null);
        }
        foreach (self::listOf($item['categories'] ?? null) as $category) {
            self::writeText($x, 'category', $category);
        }
        self::writeText($x, 'comments', $item['comments'] ?? null);
        if (($item['guid'] ?? null) !== null) {
            $x->startElement('guid');
            $x->writeAttribute('isPermaLink', ($item['guidIsPermaLink'] ?? false) === true ? 'true' : 'false');
            $x->text((string) $item['guid']);
            $x->endElement();
        }
        self::writeDate($x, 'pubDate', $item['pubDate'] ?? null);
        if (($item['content'] ?? null) !== null) {
            $x->startElement('content:encoded');
            $x->writeRaw(self::cdata((string) $item['content']));
            $x->endElement();
        }
        if (($item['geometry'] ?? null) !== null) {
            self::writeGeoRss($x, self::mapGeometry(json_encode($item['geometry'], JSON_THROW_ON_ERROR)));
        }
        $x->endElement();
    }

    /**
     * @throws Exception
     */
    private static function renderItem(array $item): string
    {
        $x = new XMLWriter();
        $x->openMemory();
        self::writeItem($x, $item);

        return $x->outputMemory();
    }

    /**
     * Writes simple GeoRSS elements through the writer (keeps indentation and escaping),
     * anything more complex verbatim.
     */
    private static function writeGeoRss(XMLWriter $x, string $geoRss): void
    {
        $pattern = '~<(georss:[a-z]+)>([^<]*)</\\1>~';
        if (preg_replace($pattern, '', $geoRss) === '' && preg_match_all($pattern, $geoRss, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $x->writeElement($match[1], $match[2]);
            }

            return;
        }

        $x->writeRaw($geoRss);
    }

    private static function writeText(XMLWriter $x, string $name, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        $x->writeElement($name, (string) $value);
    }

    /**
     * @throws Exception
     */
    private static function writeDate(XMLWriter $x, string $name, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        if (!$value instanceof DateTimeInterface) {
            $value = new DateTimeImmutable((string) $value);
        }

        $x->writeElement($name, $value->format(DateTimeInterface::RSS));
    }

    /**
     * @return list<string>
     */
    private static function listOf(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        return array_values(array_map('strval', is_array($value) ? $value : [$value]));
    }

    /**
     * The collection's `buildTimestamp`, or now when it has none.
     *
     * @throws Exception
     */
    private static function referenceDate(?File $file): DateTimeImmutable
    {
        $content = $file?->content;
        $timestamp = is_array($content) ? ($content['buildTimestamp'] ?? null) : null;

        return is_string($timestamp) && $timestamp !== ''
            ? new DateTimeImmutable($timestamp)
            : new DateTimeImmutable();
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function cdata(string $value): string
    {
        return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $value) . ']]>';
    }

    private static function legacyDocument(string $channelString): string
    {
        $xml = /** @lang XML */
            <<<XML
                	<rss
                		version="2.0"
                		xmlns:content="http://purl.org/rss/1.0/modules/content/"
                		xmlns:atom="http://www.w3.org/2005/Atom"
                		xmlns:georss="http://www.georss.org/georss"
                		xmlns:gml="http://www.opengis.net/gml"
                	>
                		$channelString
                	</rss>
                XML;

        return '<?xml version="1.0" encoding="utf-8"?>' . "\n\r" . $xml;
    }
}
