<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmobilithek;

use OpenMapsight\Pulp;
use OpenMapsight\pulp\SrcFileHandler;
use OpenMapsight\pulp\SrcHttpHandler;
use OpenMapsight\PulpJSON;
use RuntimeException;

class MobilithekRequest
{
    public const SUBSCRIPTION_URL = 'https://mobilithek.info:8443/mobilithek/api/v1.0/subscription';

    /** @var list<string> */
    public const DEFAULT_PROXY_ENV_VARS = [
        'MOBILITHEK_HTTP_PROXY',
        'HTTPS_PROXY',
        'HTTP_PROXY',
        'https_proxy',
        'http_proxy',
    ];

    /**
     * Read an HTTP proxy URL from standard environment variables.
     *
     * @param ?list<string> $envNames Optional override list of environment variable names.
     */
    public static function proxyFromEnv(?array $envNames = null): string
    {
        foreach ($envNames ?? self::DEFAULT_PROXY_ENV_VARS as $name) {
            $value = getenv($name);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * Read a non-empty `lastModified` cursor from a JSON cache file, or null if absent/invalid.
     * An undecodable file is logged and treated as absent.
     */
    public static function readCacheLastModified(string $cachePath): ?string
    {
        if ($cachePath === '' || !is_file($cachePath)) {
            return null;
        }

        $files = Pulp::start()
            ->pipe(Pulp::srcFile($cachePath))
            ->pipe(PulpJSON::decodeJSON(['skipExceptions' => true]))
            ->run();

        $content = ($files[0] ?? null)?->content;
        $value = is_array($content) ? ($content['lastModified'] ?? null) : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param array<string, mixed> $guzzleOptions Supports `envProxy => true` to inherit proxy from environment when `proxy` is unset.
     * @return array<string, mixed>
     */
    public static function guzzleOptions(
        string $subscriptionId,
        string $certPath,
        string $certPassword,
        ?string $ifModifiedSince = null,
        array $guzzleOptions = [],
    ): array {
        if ($certPath === '' || $certPassword === '') {
            throw new RuntimeException('Mobilithek client certificate path and password must be supplied');
        }

        $envProxy = (bool) ($guzzleOptions['envProxy'] ?? false);
        unset($guzzleOptions['envProxy']);

        $headers = [
            'Accept-Encoding' => 'gzip',
            'Accept' => 'application/json, application/xml, text/xml, */*',
        ];
        if ($ifModifiedSince !== null && $ifModifiedSince !== '') {
            $headers['If-Modified-Since'] = $ifModifiedSince;
        }

        $defaults = [
            'timeout' => 90,
            'decode_content' => true,
            'http_errors' => false,
            'headers' => $headers,
            'query' => ['subscriptionID' => $subscriptionId],
            'curl' => [
                CURLOPT_SSLCERT => $certPath,
                CURLOPT_SSLCERTPASSWD => $certPassword,
                CURLOPT_SSLCERTTYPE => 'P12',
            ],
        ];

        $merged = array_replace($defaults, $guzzleOptions);
        $merged['headers'] = array_replace($defaults['headers'], $guzzleOptions['headers'] ?? []);
        $merged['query'] = array_replace($defaults['query'], $guzzleOptions['query'] ?? []);
        $merged['curl'] = array_replace($defaults['curl'], $guzzleOptions['curl'] ?? []);

        if ($envProxy && (!isset($merged['proxy']) || $merged['proxy'] === '')) {
            $proxy = self::proxyFromEnv();
            if ($proxy !== '') {
                $merged['proxy'] = $proxy;
            }
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $guzzleOptions
     * @param array<string, mixed> $options
     */
    public static function srcHttp(
        string $subscriptionId,
        string $certPath,
        string $certPassword,
        ?string $ifModifiedSince = null,
        string $aliasFileName = 'mobilithek.bin',
        array $guzzleOptions = [],
        array $options = [],
    ): SrcHttpHandler {
        return Pulp::srcHttp(
            'GET',
            self::SUBSCRIPTION_URL,
            self::guzzleOptions(
                $subscriptionId,
                $certPath,
                $certPassword,
                $ifModifiedSince,
                $guzzleOptions
            ),
            $aliasFileName,
            $options
        );
    }

    /**
     * Build either a local fixture `Pulp::srcFile()` or an online `srcHttp()` handler.
     *
     * Uses the local fixture when `$options['offline'] === true`, or automatically
     * when `$options['offline']` is unset, credentials/certificate are unavailable,
     * and `$fixturePath` exists on disk. Online calls default to `sink => true`
     * and `successStatuses => [200, 304]` unless overridden in `$options`.
     *
     * @param array<string, mixed> $guzzleOptions
     * @param array<string, mixed> $options
     */
    public static function srcOrFixture(
        string $subscriptionId,
        string $certPath,
        string $certPassword,
        ?string $fixturePath = null,
        ?string $ifModifiedSince = null,
        string $aliasFileName = 'mobilithek.bin',
        array $guzzleOptions = [],
        array $options = [],
    ): SrcHttpHandler|SrcFileHandler {
        $offlineOption = $options['offline'] ?? null;
        unset($options['offline']);

        $hasFixture = is_string($fixturePath) && $fixturePath !== '' && is_file($fixturePath);
        $hasCredentials = $certPath !== '' && is_file($certPath) && $certPassword !== '';

        $useFixture = $offlineOption === true || ($offlineOption === null && !$hasCredentials && $hasFixture);
        if ($useFixture) {
            if (!$hasFixture) {
                throw new RuntimeException('Mobilithek offline fixture file does not exist: ' . (string) $fixturePath);
            }

            return Pulp::srcFile($fixturePath, $aliasFileName);
        }

        $onlineOptions = array_merge([
            'sink' => true,
            'successStatuses' => [200, 304],
        ], $options);

        return self::srcHttp(
            $subscriptionId,
            $certPath,
            $certPassword,
            $ifModifiedSince,
            $aliasFileName,
            $guzzleOptions,
            $onlineOptions,
        );
    }
}
