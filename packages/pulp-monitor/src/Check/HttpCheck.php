<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Check;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenMapsight\pulpmonitor\Observation;
use RuntimeException;
use Throwable;

/**
 * Requests a URL and checks the response status. With `lastModified` the response's
 * `Last-Modified` header is the feed's timestamp, so the age thresholds apply.
 *
 * The default client uses PHP's HTTP stream wrapper and follows up to five redirects. Pass `fetch`
 * to use another client.
 */
final readonly class HttpCheck implements Check
{
    /**
     * @param list<int> $expectStatus
     * @param array<string, string> $headers
     * @param float $timeout Seconds.
     * @param ?Closure(string, string, array<string, string>, float): array{status: int, headers: array<string, string>} $fetch
     *        Gets method, URL, request headers and timeout; returns the status and the response
     *        headers with lower-case names. Throw when there is no response.
     */
    public function __construct(
        public string $url,
        public string $method = 'GET',
        public array $expectStatus = [200],
        public array $headers = [],
        public float $timeout = 10.0,
        public bool $lastModified = false,
        private ?Closure $fetch = null,
    ) {
        $parsedUrl = parse_url($url);
        if (!preg_match('#^https?://#i', $url) || !is_array($parsedUrl) || ($parsedUrl['host'] ?? '') === '' || preg_match('/[\r\n]/', $url) === 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not an http or https URL.', $url));
        }

        if (!in_array($method, ['GET', 'HEAD'], true)) {
            throw new InvalidArgumentException('An HTTP check uses GET or HEAD.');
        }

        if ($expectStatus === [] || $timeout <= 0) {
            throw new InvalidArgumentException('An HTTP check needs expected statuses and a positive timeout.');
        }

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) || !is_string($value) || preg_match('/[\r\n]/', $value) === 1) {
                throw new InvalidArgumentException(sprintf('"%s" is not a valid HTTP header.', is_string($name) ? $name : get_debug_type($name)));
            }
        }
    }

    public function observe(): Observation
    {
        $host = (string) parse_url($this->url, PHP_URL_HOST);
        $started = hrtime(true);
        try {
            $response = ($this->fetch ?? $this->streamFetch(...))($this->method, $this->url, $this->headers, $this->timeout);
        } catch (Throwable $exception) {
            return Observation::failure(sprintf('No response from %s: %s', $host, $exception->getMessage()));
        }

        $details = [
            'status' => $response['status'],
            'milliseconds' => (int) round((hrtime(true) - $started) / 1e6),
        ];

        if (!in_array($response['status'], $this->expectStatus, true)) {
            return Observation::failure(sprintf('%s answered with HTTP %d.', $host, $response['status']), $details);
        }

        $timestamp = null;
        if ($this->lastModified) {
            $header = $response['headers']['last-modified'] ?? '';
            $timestamp = $header !== '' ? DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \\G\\M\\T', $header, new DateTimeZone('UTC')) : false;
            if ($timestamp === false) {
                return Observation::failure(sprintf('%s sent no valid Last-Modified header.', $host), $details);
            }
        }

        return new Observation($timestamp, null, null, $details);
    }

    public function countsFeatures(): bool
    {
        return false;
    }

    public function hasTimestamp(): bool
    {
        return $this->lastModified;
    }

    /**
     * Parses the HTTP wrapper header lines from `stream_get_meta_data()['wrapper_data']`. After
     * redirects the list holds every response; the last status line starts the final one.
     *
     * @return array{status: int, headers: array<string, string>}
     *
     * @internal
     */
    public static function parseResponseHeaders(mixed $raw): array
    {
        $status = 0;
        $parsed = [];
        foreach (is_array($raw) ? $raw : [] as $line) {
            if (!is_string($line)) {
                continue;
            }

            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
                $status = (int) $match[1];
                $parsed = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsed[strtolower(trim($name))] = trim($value);
            }
        }

        if ($status === 0) {
            throw new RuntimeException('the response had no status line');
        }

        return ['status' => $status, 'headers' => $parsed];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, string>}
     */
    private function streamFetch(string $method, string $url, array $headers, float $timeout): array
    {
        $hasUserAgent = false;
        $lines = [];
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'User-Agent') === 0) {
                $hasUserAgent = true;
            }

            $lines[] = $name . ': ' . $value;
        }

        if (!$hasUserAgent) {
            array_unshift($lines, 'User-Agent: pulp-monitor');
        }

        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 1,
            // PHP counts the initial request, so 6 allows up to 5 redirects.
            'max_redirects' => 6,
        ]]);

        error_clear_last();
        $handle = @fopen($url, 'rb', false, $context);
        if ($handle === false) {
            throw new RuntimeException(error_get_last()['message'] ?? 'the request failed');
        }

        try {
            $raw = stream_get_meta_data($handle)['wrapper_data'] ?? [];
        } finally {
            fclose($handle);
        }

        return self::parseResponseHeaders($raw);
    }
}
