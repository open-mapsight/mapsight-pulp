<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\File;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\pulpgeojson\ToRssHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleXMLElement;

class ToRssHandlerTest extends TestCase
{
    private static function collection(?string $buildTimestamp = '2026-03-04T05:06:07+00:00'): File
    {
        $content = [
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'id' => 'item-1',
                    'geometry' => ['type' => 'Point', 'coordinates' => [10.25, 50.5]],
                    'properties' => [
                        'id' => 'item-1',
                        'name' => 'Main <b>Street</b> & Side Road',
                        'description' => '<p>Closed ]]> until further notice</p>',
                        'category' => 'closure',
                    ],
                ],
                [
                    'type' => 'Feature',
                    'id' => 'item-2',
                    'geometry' => null,
                    'properties' => ['id' => 'item-2', 'name' => 'Quiet "lane"'],
                ],
            ],
        ];
        if ($buildTimestamp !== null) {
            $content['buildTimestamp'] = $buildTimestamp;
        }

        $file = new File('area.geojson');
        $file->content = $content;

        return $file;
    }

    private static function feed(...$handlers): File
    {
        $pulp = Pulp::start()->pipe(Pulp::src(self::collection()));
        foreach ($handlers as $handler) {
            $pulp->pipe($handler);
        }

        return $pulp->run()[0];
    }

    private static function parse(string $xml): SimpleXMLElement
    {
        $doc = simplexml_load_string($xml);
        self::assertInstanceOf(SimpleXMLElement::class, $doc);

        return $doc;
    }

    public function testDefaultFeedIsValidXmlWithEscapedText(): void
    {
        $file = self::feed(PulpGeoJSON::toRss());
        $rss = self::parse($file->content);

        $this->assertSame('2.0', (string) $rss['version']);
        $this->assertSame('area', (string) $rss->channel->title);
        $this->assertSame('Wed, 04 Mar 2026 05:06:07 +0000', (string) $rss->channel->pubDate);
        $this->assertCount(2, $rss->channel->item);

        $item = $rss->channel->item[0];
        $this->assertSame('Main Street & Side Road', (string) $item->title);
        $this->assertSame('item-1', (string) $item->guid);
        $this->assertSame('false', (string) $item->guid['isPermaLink']);
        $this->assertSame('Wed, 04 Mar 2026 05:06:07 +0000', (string) $item->pubDate);
        $this->assertSame('<p>Closed ]]> until further notice</p>', (string) $item->description);
        $this->assertSame(
            '<p>Closed ]]> until further notice</p>',
            (string) $item->children('http://purl.org/rss/1.0/modules/content/')->encoded
        );
        $this->assertSame('50.5 10.25', (string) $item->children('http://www.georss.org/georss')->point);
        $this->assertSame('Quiet "lane"', (string) $rss->channel->item[1]->title);
    }

    public function testSameInputGivesSameBytes(): void
    {
        $this->assertSame(
            self::feed(PulpGeoJSON::toRss())->content,
            self::feed(PulpGeoJSON::toRss())->content
        );
    }

    public function testStructuredItemsAndChannel(): void
    {
        $file = self::feed(PulpGeoJSON::toRss(
            static fn(array $feature, File $file): ?array => $feature['geometry'] === null ? null : [
                'title' => $feature['properties']['name'],
                'link' => 'https://example.org/#' . $feature['id'],
                'guid' => $feature['id'] . '@example.org',
                'categories' => [$feature['properties']['category'], 'roads'],
                'pubDate' => $file->content['buildTimestamp'],
                'description' => "Line one\nLine two",
            ],
            [
                'title' => 'Example – Area',
                'link' => 'https://example.org/',
                'description' => 'Changes in the area',
                'language' => 'en',
                'generator' => 'example 1.0',
                'ttl' => 360,
                'selfLink' => 'https://example.org/feeds/area.xml',
            ],
            ['fileName' => static fn(File $file): string => 'feeds/' . basename($file->fileName, '.geojson') . '.xml']
        ));

        $this->assertSame('feeds/area.xml', $file->fileName);
        $rss = self::parse($file->content);
        $this->assertSame('Example – Area', (string) $rss->channel->title);
        $this->assertSame('360', (string) $rss->channel->ttl);
        $atom = $rss->channel->children('http://www.w3.org/2005/Atom')->link;
        $this->assertSame('https://example.org/feeds/area.xml', (string) $atom->attributes()['href']);
        $this->assertCount(1, $rss->channel->item);
        $item = $rss->channel->item[0];
        $this->assertSame(['closure', 'roads'], array_map('strval', iterator_to_array($item->category, false)));
        $this->assertSame("Line one\nLine two", (string) $item->description);
        $this->assertSame('', (string) $item->children('http://www.georss.org/georss')->point);
    }

    public function testCallableChannelReturningArray(): void
    {
        $file = self::feed(PulpGeoJSON::toRss(null, static fn(File $file, array $items): array => [
            'title' => count($items) . ' items',
            'link' => 'https://example.org/',
            'description' => 'From ' . $file->fileName,
        ]));

        $rss = self::parse($file->content);
        $this->assertSame('2 items', (string) $rss->channel->title);
        $this->assertCount(2, $rss->channel->item);
    }

    public function testLegacyMappersStillWork(): void
    {
        $file = self::feed(PulpGeoJSON::toRss(
            ToRssHandler::class . '::defaultFeatureToItemMapper',
            ToRssHandler::class . '::defaultChannelMapper'
        ));

        $rss = self::parse(trim($file->content));
        $this->assertCount(2, $rss->channel->item);
        $this->assertSame('Main Street & Side Road', (string) $rss->channel->item[0]->title);
        $this->assertSame('<p>Closed ]]> until further notice</p>', (string) $rss->channel->item[0]->description);
    }

    public function testLegacyChannelWithStructuredItems(): void
    {
        $file = self::feed(PulpGeoJSON::toRss(null, ToRssHandler::class . '::defaultChannelMapper'));

        $rss = self::parse(trim($file->content));
        $this->assertSame('item-2', (string) $rss->channel->item[1]->guid);
    }

    public function testUnknownItemKeyThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('titel');

        self::feed(PulpGeoJSON::toRss(static fn(array $feature): array => ['titel' => 'typo']));
    }

    public function testUnknownChannelKeyThrows(): void
    {
        $this->expectException(RuntimeException::class);

        self::feed(PulpGeoJSON::toRss(null, ['name' => 'typo']));
    }
}
