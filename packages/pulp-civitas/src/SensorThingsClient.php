<?php

declare(strict_types=1);

namespace OpenMapsight\pulpcivitas;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use stdClass;
use Throwable;

/** Read one SensorThings service without following links outside its configured boundary. */
class SensorThingsClient
{
    private readonly UriInterface $baseUri;
    private readonly ClientInterface $client;
    private readonly array $headers;
    private readonly int $maxPages;
    private readonly int $maxItems;
    private readonly int $maxResponseBytes;

    /**
     * @param array{
     *     client?: ClientInterface,
     *     headers?: array<string, string|list<string>>,
     *     maxPages?: int,
     *     maxItems?: int,
     *     maxResponseBytes?: int
     * } $options
     */
    public function __construct(string $baseUrl, array $options = [])
    {
        $this->assertUnambiguousUrl($baseUrl);
        $uri = new Uri(rtrim($baseUrl, '/') . '/');
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === ''
            || $uri->getUserInfo() !== '' || $uri->getQuery() !== '' || $uri->getFragment() !== '') {
            throw new RuntimeException('A SensorThings base URL must be an absolute HTTP(S) URL without credentials, query or fragment.');
        }
        $this->assertUnambiguousPath($uri->getPath());
        if (UriResolver::removeDotSegments($uri->getPath()) !== $uri->getPath()) {
            throw new RuntimeException('A SensorThings base URL must not contain traversal segments.');
        }

        $client = $options['client'] ?? new Client();
        if (!$client instanceof ClientInterface) {
            throw new RuntimeException('The SensorThings client must implement GuzzleHttp\\ClientInterface.');
        }
        $this->baseUri = $uri;
        $this->client = $client;
        $this->headers = $options['headers'] ?? [];
        $this->maxPages = $this->limit($options, 'maxPages', 1000, 10000);
        $this->maxItems = $this->limit($options, 'maxItems', 100000, 1000000);
        $this->maxResponseBytes = $this->limit($options, 'maxResponseBytes', 10000000, 100000000);
    }

    /** @return list<array<string, mixed>> */
    public function things(array $query = []): array
    {
        return $this->collection('Things', $query);
    }

    /** @return list<array<string, mixed>> */
    public function datastreams(int|string $thingId, array $query = []): array
    {
        return $this->collection('Things(' . $this->key($thingId) . ')/Datastreams', $query);
    }

    /** @return list<array<string, mixed>> */
    public function observations(int|string $thingId, int|string $datastreamId, array $query = []): array
    {
        return $this->collection('Things(' . $this->key($thingId) . ')/Datastreams('
            . $this->key($datastreamId) . ')/Observations', $query);
    }

    /**
     * Collect all pages before returning. Failures never return a partial collection.
     *
     * @param array<string, string|int|float|bool> $query
     * @return list<array<string, mixed>>
     */
    public function collection(string $path, array $query = []): array
    {
        $next = $this->resolve($this->baseUri, $path);
        if ($query !== []) {
            if ($next->getQuery() !== '') {
                throw new RuntimeException('Supply collection query parameters either in the path or the query array.');
            }
            $next = $next->withQuery(http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        }
        // The reported total includes rows skipped before the first page.
        $skip = Query::parse($next->getQuery())['$skip'] ?? '0';
        if (!is_string($skip) || !ctype_digit($skip)) {
            throw new RuntimeException('SensorThings $skip must be a nonnegative integer.');
        }
        $rows = [];
        $seen = [];
        $expectedCount = null;
        while ($next !== null) {
            $key = (string) $next;
            if (isset($seen[$key])) {
                throw new RuntimeException('SensorThings pagination repeated a link.');
            }
            if (count($seen) >= $this->maxPages) {
                throw new RuntimeException('SensorThings pagination exceeded the page limit.');
            }
            $seen[$key] = true;
            $page = $this->page($next);
            if (array_key_exists('@iot.count', $page)) {
                $count = $page['@iot.count'];
                if (!is_int($count) || $count < 0 || ($expectedCount !== null && $expectedCount !== $count)) {
                    throw new RuntimeException('SensorThings collection count is invalid or changed during pagination.');
                }
                $expectedCount = $count;
            }
            foreach ($page['value'] as $row) {
                $this->assertCompleteExpansions($row);
                $rows[] = $row;
                if (count($rows) > $this->maxItems) {
                    throw new RuntimeException('SensorThings collection exceeded the item limit.');
                }
            }
            $link = $page['@iot.nextLink'] ?? null;
            if ($link !== null && (!is_string($link) || $link === '')) {
                throw new RuntimeException('SensorThings next links must be nonempty strings.');
            }
            $next = $link === null ? null : $this->resolve($next, $link);
        }
        if ($expectedCount !== null && count($rows) !== max(0, $expectedCount - (int) $skip)) {
            throw new RuntimeException('SensorThings collection is incomplete for its reported count.');
        }

        return $rows;
    }

    private function page(UriInterface $uri): array
    {
        try {
            $response = $this->client->request('GET', $uri, [
                'headers' => array_merge(['Accept' => 'application/json'], $this->headers),
                'allow_redirects' => false,
                'http_errors' => false,
                'connect_timeout' => 15,
                'timeout' => 60,
                'read_timeout' => 60,
                'stream' => true,
            ]);
        } catch (Throwable) {
            throw new RuntimeException('SensorThings request failed.');
        }
        $body = $response->getBody();
        try {
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('SensorThings request returned HTTP ' . $response->getStatusCode() . '.');
            }
            $content = '';
            while (!$body->eof()) {
                $chunk = $body->read(min(8192, $this->maxResponseBytes - strlen($content) + 1));
                if ($chunk === '' && !$body->eof()) {
                    throw new RuntimeException('SensorThings response could not be read completely.');
                }
                $content .= $chunk;
                if (strlen($content) > $this->maxResponseBytes) {
                    throw new RuntimeException('SensorThings response exceeded the byte limit.');
                }
            }
        } finally {
            $body->close();
        }
        try {
            $document = json_decode($content, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (Throwable) {
            throw new RuntimeException('SensorThings response is not valid JSON.');
        }
        if (!$document instanceof stdClass || !isset($document->value) || !is_array($document->value)) {
            throw new RuntimeException('SensorThings response must contain a value array.');
        }
        foreach ($document->value as $row) {
            if (!$row instanceof stdClass) {
                throw new RuntimeException('SensorThings collection entries must be objects.');
            }
        }

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    private function resolve(UriInterface $current, string $link): UriInterface
    {
        $this->assertUnambiguousUrl($link);
        try {
            $reference = new Uri($link);
            $this->assertUnambiguousPath($reference->getPath());
            $resolved = UriResolver::resolve($current, $reference);
        } catch (Throwable) {
            throw new RuntimeException('SensorThings link is not a valid service URL.');
        }
        if ($resolved->getScheme() !== $this->baseUri->getScheme()
            || $resolved->getHost() !== $this->baseUri->getHost()
            || $resolved->getPort() !== $this->baseUri->getPort()
            || $resolved->getUserInfo() !== '' || $resolved->getFragment() !== ''
            || !str_starts_with($resolved->getPath(), $this->baseUri->getPath())) {
            throw new RuntimeException('SensorThings link leaves the configured service boundary.');
        }

        return $resolved;
    }

    private function assertUnambiguousUrl(string $url): void
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw new RuntimeException('SensorThings URLs must not contain whitespace, control characters or backslashes.');
        }
    }

    private function assertUnambiguousPath(string $path): void
    {
        if (preg_match('/%(?:2e|2f|5c|25)/i', $path) === 1) {
            throw new RuntimeException('SensorThings paths must not contain encoded traversal characters.');
        }
    }

    private function key(int|string $id): string
    {
        if (is_int($id)) {
            if ($id < 0) {
                throw new RuntimeException('SensorThings identifiers must not be negative.');
            }

            return (string) $id;
        }
        if ($id === '' || preg_match('/[\x00-\x20\x7f\/\\\\]/', $id) === 1) {
            throw new RuntimeException('SensorThings identifiers must be nonempty keys without path separators.');
        }

        return "'" . rawurlencode(str_replace("'", "''", $id)) . "'";
    }

    private function assertCompleteExpansions(array $row): void
    {
        foreach ($row as $name => $value) {
            if (is_string($name) && str_ends_with($name, '@iot.nextLink') && $value !== null) {
                throw new RuntimeException('Expanded SensorThings collections are paginated; read them through their collection routes.');
            }
            if (is_array($value)) {
                $this->assertCompleteExpansions($value);
            }
        }
    }

    private function limit(array $options, string $name, int $default, int $maximum): int
    {
        $value = $options[$name] ?? $default;
        if (!is_int($value) || $value < 1 || $value > $maximum) {
            throw new RuntimeException($name . ' must be an integer between 1 and ' . $maximum . '.');
        }

        return $value;
    }
}
