<?php

declare(strict_types=1);

namespace OpenMapsight\pulpconcert\Ocpi2;

use InvalidArgumentException;
use OpenMapsight\Pulp;
use OpenMapsight\pulp\Handler;
use OpenMapsight\PulpSoap;
use RuntimeException;
use SoapParam;
use SoapVar;

/**
 * Factory for OCPI2 / OCIT-C `get` SOAP requests via direct SOAP or a Bearer-authenticated HTTP relay.
 */
final class Ocpi2Source
{
    /**
     * True when `$config` specifies both `proxyUrl` and `proxyKey`.
     *
     * @param array<string, mixed> $config
     */
    public static function usesProxy(array $config): bool
    {
        return self::nonEmptyString($config['proxyUrl'] ?? null) !== ''
            && self::nonEmptyString($config['proxyKey'] ?? null) !== '';
    }

    /**
     * Build a Pulp source handler fetching one OCPI2 `objectType`.
     *
     * Config keys:
     * - Relay mode: `proxyUrl`, `proxyKey`, optional `timeout` (default `30`), optional `httpOptions` (forwarded to `Pulp::srcHttp()`)
     * - Direct SOAP mode: `apiUrl`, `username`, `password`
     *
     * @param array<string, mixed> $config
     */
    public static function srcGet(
        string $fileName,
        string $objectType,
        array $config,
        string|int $position = 'INTERNET',
    ): Handler {
        if (trim($objectType) === '') {
            throw new InvalidArgumentException('OCPI2 objectType must not be empty');
        }

        if (self::usesProxy($config)) {
            $proxyUrl = self::nonEmptyString($config['proxyUrl'] ?? null);
            $proxyKey = self::nonEmptyString($config['proxyKey'] ?? null);
            $timeout = (int) ($config['timeout'] ?? 30);
            $httpOptions = is_array($config['httpOptions'] ?? null) ? $config['httpOptions'] : [];

            return Pulp::srcHttp(
                'POST',
                $proxyUrl,
                [
                    'headers' => [
                        'Accept' => 'text/xml',
                        'Authorization' => 'Bearer ' . $proxyKey,
                    ],
                    'json' => [
                        'method' => 'get',
                        'objectType' => $objectType,
                        'position' => $position,
                    ],
                    'timeout' => $timeout,
                ],
                $fileName,
                $httpOptions,
            );
        }

        $apiUrl = self::nonEmptyString($config['apiUrl'] ?? null);
        $username = self::nonEmptyString($config['username'] ?? null);
        $password = self::nonEmptyString($config['password'] ?? null);

        if ($apiUrl === '' || $username === '' || $password === '') {
            throw new InvalidArgumentException(
                'OCPI2 source requires either (proxyUrl, proxyKey) or (apiUrl, username, password)',
            );
        }

        if (!extension_loaded('soap')) {
            throw new RuntimeException('Direct OCPI2 SOAP mode requires the PHP soap extension');
        }
        if (!class_exists(PulpSoap::class)) {
            throw new RuntimeException('Direct OCPI2 SOAP mode requires mapsight/pulp-soap');
        }

        return PulpSoap::srcSoap($fileName, $apiUrl, [
            new SoapParam(new SoapVar($username, XSD_NMTOKEN), 'userName'),
            new SoapParam($password, 'passWord'),
            new SoapParam(new SoapVar($objectType, XSD_NMTOKEN), 'objectType'),
            new SoapParam(new SoapVar($position, XSD_UNSIGNEDINT), 'position'),
        ]);
    }

    private static function nonEmptyString(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
