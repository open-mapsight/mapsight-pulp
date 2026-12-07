<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgbfs;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use JsonException;
use RuntimeException;

/**
 * HTTP client and discovery parser for GBFS v2 and v3 feeds.
 */
class GbfsClient
{
    private readonly Client $client;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        ?Client $client = null,
        private readonly int $timeout = 30,
        private readonly ?string $proxy = null,
        private readonly bool $envProxy = false,
        private readonly array $headers = [],
    ) {
        $this->client = $client ?? new Client();
    }

    /**
     * Fetch and decode a GBFS JSON endpoint.
     *
     * @param array<string, mixed> $options Optional per-request overrides: `timeout`, `proxy`, `headers`.
     * @return array<string, mixed>
     */
    public function fetchJson(string $url, array $options = []): array
    {
        $headers = array_merge([
            'Accept' => 'application/json',
            'Accept-Encoding' => 'gzip',
        ], $this->headers, is_array($options['headers'] ?? null) ? $options['headers'] : []);

        $requestOptions = [
            'timeout' => (int) ($options['timeout'] ?? $this->timeout),
            'http_errors' => true,
            'headers' => $headers,
        ];

        $proxy = $options['proxy'] ?? $this->resolveProxy();
        if (is_string($proxy) && $proxy !== '') {
            $requestOptions['proxy'] = $proxy;
        }

        try {
            $response = $this->client->request('GET', $url, $requestOptions);
        } catch (RequestException $exception) {
            $status = $exception->getResponse()?->getStatusCode() ?? 0;
            if ($status === 404) {
                throw new GbfsRegionNotFoundException($url, $exception);
            }

            throw $exception;
        }

        $raw = (string) $response->getBody();

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('GBFS response from ' . $url . ' is not JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('GBFS response from ' . $url . ' must be a JSON object');
        }

        return $decoded;
    }

    /**
     * Fetch a GBFS discovery document (`gbfs.json`) and return `[feedName => feedUrl]`.
     *
     * Supports both GBFS v3 (`data.feeds`) and GBFS v2 (`data.<lang>.feeds`).
     *
     * @return array<string, string>
     */
    public function feedUrls(string $discoveryUrl, string $preferredLang = 'en'): array
    {
        $discovery = $this->fetchJson($discoveryUrl);

        return self::extractFeedUrls($discovery, $preferredLang, $discoveryUrl);
    }

    /**
     * Extract `[feedName => feedUrl]` from a decoded GBFS v2 or v3 discovery document.
     *
     * @param array<string, mixed> $discovery
     * @return array<string, string>
     */
    public static function extractFeedUrls(array $discovery, string $preferredLang = 'en', string $contextUrl = ''): array
    {
        $data = $discovery['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('GBFS discovery has no data object' . ($contextUrl !== '' ? ': ' . $contextUrl : ''));
        }

        $feeds = null;
        if (isset($data['feeds']) && is_array($data['feeds'])) {
            $feeds = $data['feeds'];
        } else {
            $preferred = $data[$preferredLang]['feeds'] ?? null;
            if (is_array($preferred)) {
                $feeds = $preferred;
            } else {
                foreach ($data as $lang => $language) {
                    if (is_string($lang) && strcasecmp($lang, $preferredLang) === 0 && is_array($language) && is_array($language['feeds'] ?? null)) {
                        $feeds = $language['feeds'];
                        break;
                    }
                }
            }
            if (!is_array($feeds)) {
                foreach ($data as $language) {
                    if (is_array($language) && is_array($language['feeds'] ?? null)) {
                        $feeds = $language['feeds'];
                        break;
                    }
                }
            }
        }

        if (!is_array($feeds)) {
            throw new RuntimeException('GBFS discovery has no feeds' . ($contextUrl !== '' ? ': ' . $contextUrl : ''));
        }

        $urls = [];
        foreach ($feeds as $feed) {
            if (!is_array($feed)) {
                continue;
            }
            $name = (string) ($feed['name'] ?? '');
            $url = (string) ($feed['url'] ?? '');
            if ($name !== '' && $url !== '') {
                $urls[$name] = $url;
            }
        }

        return $urls;
    }

    /**
     * Fetch a named feed from a resolved feed URL map; returns `[]` if absent.
     *
     * @param array<string, string> $feedUrls
     * @return array<string, mixed>
     */
    public function fetchFeed(array $feedUrls, string $name): array
    {
        $url = $feedUrls[$name] ?? '';
        if ($url === '') {
            return [];
        }

        return $this->fetchJson($url);
    }

    /**
     * Collect all string `url` entries found recursively in a GBFS master catalog document.
     *
     * @param array<string, mixed> $catalog
     * @return list<string>
     */
    public static function catalogUrls(array $catalog): array
    {
        $urls = [];
        $walk = static function (mixed $node) use (&$walk, &$urls): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['url']) && is_string($node['url']) && $node['url'] !== '') {
                $urls[] = $node['url'];
            }
            foreach ($node as $value) {
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($catalog);

        return $urls;
    }

    /**
     * Locate a region's `gbfs.json` discovery URL inside a master catalog using path slug hints.
     *
     * @param array<string, mixed> $catalog
     * @param list<string> $slugHints
     */
    public static function findDiscoveryUrlInCatalog(array $catalog, array $slugHints): ?string
    {
        $normalizedHints = [];
        foreach ($slugHints as $hint) {
            $trimmed = strtolower(trim($hint));
            if ($trimmed !== '') {
                $normalizedHints[] = $trimmed;
            }
        }
        if ($normalizedHints === []) {
            return null;
        }

        foreach (self::catalogUrls($catalog) as $url) {
            $lower = strtolower($url);
            foreach ($normalizedHints as $hint) {
                $quoted = preg_quote($hint, '~');
                if (preg_match('~/' . $quoted . '/gbfs\.json(?:\?|$)~', $lower) === 1) {
                    return $url;
                }
                if (preg_match('~^(https?://[^/]+(?:/[^/?#]+)*/' . $quoted . ')/~i', $url, $matches) === 1) {
                    return $matches[1] . '/gbfs.json';
                }
            }
        }

        return null;
    }

    /**
     * Read HTTP proxy URL from standard environment variables (`HTTPS_PROXY`, `HTTP_PROXY`, lowercase variants).
     */
    public static function proxyFromEnv(): string
    {
        foreach (['HTTPS_PROXY', 'HTTP_PROXY', 'https_proxy', 'http_proxy'] as $key) {
            $value = getenv($key);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    private function resolveProxy(): string
    {
        if ($this->proxy !== null && $this->proxy !== '') {
            return $this->proxy;
        }

        return $this->envProxy ? self::proxyFromEnv() : '';
    }
}
