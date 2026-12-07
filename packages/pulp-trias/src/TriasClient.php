<?php

declare(strict_types=1);

namespace OpenMapsight\pulptrias;

use GuzzleHttp\Client;
use InvalidArgumentException;
use RuntimeException;

/**
 * HTTP client for VDV 431 TRIAS 1.2 XML services.
 */
class TriasClient
{
    private readonly Client $client;
    private readonly string $endpointUrl;
    private readonly string $requestorRef;

    /**
     * Options:
     * - `timeout`: int seconds (default `20`)
     * - `authorization`: raw `Authorization` header value
     * - `bearerToken`: bearer token (sets `Authorization: Bearer ...`)
     * - `username` / `password`: HTTP Basic credentials
     * - `contentType`: request `Content-Type` (default `'application/xml; charset=utf-8'`)
     * - `headers`: extra request headers
     * - `proxy`: explicit HTTP proxy URL
     * - `envProxy`: read proxy from `HTTPS_PROXY`/`HTTP_PROXY` when `true` (default `false`)
     *
     * @param array<string, mixed> $options
     */
    public function __construct(
        string $endpointUrl,
        string $requestorRef,
        ?Client $client = null,
        private readonly array $options = [],
    ) {
        $endpointUrl = trim($endpointUrl);
        $requestorRef = trim($requestorRef);

        if ($endpointUrl === '' || filter_var($endpointUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('TRIAS endpointUrl must be a valid URL');
        }
        if ($requestorRef === '') {
            throw new InvalidArgumentException('TRIAS requestorRef must not be empty');
        }

        $this->endpointUrl = $endpointUrl;
        $this->requestorRef = $requestorRef;
        $this->client = $client ?? new Client();
    }

    public function getEndpointUrl(): string
    {
        return $this->endpointUrl;
    }

    public function getRequestorRef(): string
    {
        return $this->requestorRef;
    }

    /**
     * Send a raw TRIAS XML request and return the raw XML response body.
     */
    public function postXml(string $requestXml): string
    {
        $headers = [
            'Content-Type' => (string) ($this->options['contentType'] ?? 'application/xml; charset=utf-8'),
            'Accept' => 'application/xml',
        ];

        $authorization = isset($this->options['authorization']) ? trim((string) $this->options['authorization']) : '';
        $bearerToken = isset($this->options['bearerToken']) ? trim((string) $this->options['bearerToken']) : '';
        if ($authorization !== '') {
            $headers['Authorization'] = $authorization;
        } elseif ($bearerToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $bearerToken;
        }

        if (isset($this->options['headers']) && is_array($this->options['headers'])) {
            $headers = array_merge($headers, $this->options['headers']);
        }

        $requestOptions = [
            'timeout' => (int) ($this->options['timeout'] ?? 20),
            'http_errors' => true,
            'headers' => $headers,
            'body' => $requestXml,
        ];

        if (!isset($headers['Authorization'])) {
            $username = isset($this->options['username']) ? (string) $this->options['username'] : '';
            $password = isset($this->options['password']) ? (string) $this->options['password'] : '';
            if ($username !== '' && $password !== '') {
                $requestOptions['auth'] = [$username, $password];
            }
        }

        $proxy = $this->resolveProxy();
        if ($proxy !== '') {
            $requestOptions['proxy'] = $proxy;
        }

        $response = $this->client->request('POST', $this->endpointUrl, $requestOptions);

        return (string) $response->getBody();
    }

    /**
     * Query TRIAS `StopEventRequest` and return the raw XML response.
     *
     * @param array<string, mixed> $requestOptions See `TriasRequestBuilder::stopEventRequest()`.
     */
    public function stopEventsRaw(string $stopPointRef, array $requestOptions = []): string
    {
        $xml = TriasRequestBuilder::stopEventRequest($stopPointRef, $this->requestorRef, $requestOptions);

        return $this->postXml($xml);
    }

    /**
     * Query TRIAS `StopEventRequest` and return parsed stop-event arrays.
     *
     * @param array<string, mixed> $requestOptions See `TriasRequestBuilder::stopEventRequest()`, plus `throwOnErrorMessage` (default `true`).
     * @return list<array<string, mixed>>
     */
    public function stopEvents(string $stopPointRef, array $requestOptions = []): array
    {
        $raw = $this->stopEventsRaw($stopPointRef, $requestOptions);
        if ((bool) ($requestOptions['throwOnErrorMessage'] ?? true)) {
            $error = TriasResponseParser::parseErrorMessage($raw);
            if ($error !== null) {
                throw new RuntimeException('TRIAS error: ' . $error);
            }
        }

        return TriasResponseParser::parseStopEvents($raw);
    }

    /**
     * Query TRIAS `TripRequest` and return the raw XML response.
     *
     * @param array<string, mixed> $origin
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $requestOptions See `TriasRequestBuilder::tripRequest()`.
     */
    public function tripRaw(array $origin, array $destination, array $requestOptions = []): string
    {
        $xml = TriasRequestBuilder::tripRequest($origin, $destination, $this->requestorRef, $requestOptions);

        return $this->postXml($xml);
    }

    private function resolveProxy(): string
    {
        if (isset($this->options['proxy']) && is_string($this->options['proxy']) && trim($this->options['proxy']) !== '') {
            return trim($this->options['proxy']);
        }
        if ((bool) ($this->options['envProxy'] ?? false)) {
            foreach (['HTTPS_PROXY', 'HTTP_PROXY', 'https_proxy', 'http_proxy'] as $key) {
                $value = getenv($key);
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
        }

        return '';
    }
}
