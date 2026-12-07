<?php

declare(strict_types=1);

namespace OpenMapsight\pulpconcert\Ocpi2;

use RuntimeException;
use SoapClient;
use SoapFault;
use SoapParam;
use SoapVar;
use Throwable;

/**
 * Pure, testable HTTP-to-SOAP relay for OCPI2 / OCIT-C `get` endpoints.
 *
 * Authenticates incoming JSON POST requests using a timing-safe Bearer token
 * (or `X-Proxy-Key` header), enforces an `allowedObjectTypes` allowlist,
 * performs the upstream SOAP `get` call, and returns the raw SOAP XML response.
 */
final class Ocpi2SoapRelay
{
    /** @var list<string> */
    public const DEFAULT_ALLOWED_OBJECT_TYPES = [
        'TrafficData_trafficSubSection_losValue',
        'TrafficData_trafficSubSection__Description',
        'TrafficData_detectorGroup_currentValue',
        'TrafficMessage_Incidents',
        'TrafficMessage_RoadWorks',
        'ParkingFacility_Values',
    ];

    /** @var callable(array<string, mixed>, string, string|int): string */
    private $soapCaller;

    /**
     * Config keys:
     * - `proxyKey`: shared secret expected in `Authorization: Bearer <key>` or `X-Proxy-Key`
     * - `apiUrl`: upstream OCPI2 SOAP endpoint URL
     * - `username`: upstream OCPI2 username
     * - `password`: upstream OCPI2 password
     * - `allowedObjectTypes`: allowlist of permitted `objectType` values (defaults to `DEFAULT_ALLOWED_OBJECT_TYPES`)
     *
     * @param array<string, mixed> $config
     * @param ?callable(array<string, mixed>, string, string|int): string $soapCaller Injectable SOAP transport for testing.
     */
    public function __construct(
        private readonly array $config,
        ?callable $soapCaller = null,
    ) {
        $this->soapCaller = $soapCaller ?? self::defaultSoapCaller();
    }

    /**
     * Handle one HTTP request and return `[status, headers, body]`.
     *
     * @param array<string, mixed> $server Server/header map (e.g. `$_SERVER`).
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function handle(string $method, array $server, string $rawBody): array
    {
        foreach (['proxyKey', 'apiUrl', 'username', 'password'] as $key) {
            if (!is_string($this->config[$key] ?? null) || $this->config[$key] === '') {
                return self::jsonError(500, 'Proxy is not configured');
            }
        }

        if (strtoupper($method) !== 'POST') {
            return self::jsonError(405, 'Method not allowed', ['Allow' => 'POST']);
        }

        $token = self::extractToken($server);
        if (!hash_equals($this->config['proxyKey'], $token)) {
            return self::jsonError(401, 'Unauthorized');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return self::jsonError(400, 'Expected JSON request body');
        }

        $soapMethod = $payload['method'] ?? 'get';
        if ($soapMethod !== 'get') {
            return self::jsonError(400, 'Unsupported SOAP method');
        }

        $objectType = $payload['objectType'] ?? null;
        if (!is_string($objectType) || $objectType === '') {
            return self::jsonError(400, 'Missing objectType');
        }

        $allowed = is_array($this->config['allowedObjectTypes'] ?? null)
            ? $this->config['allowedObjectTypes']
            : self::DEFAULT_ALLOWED_OBJECT_TYPES;
        if (!in_array($objectType, $allowed, true)) {
            return self::jsonError(403, 'Object type is not allowed');
        }

        $position = $payload['position'] ?? 'INTERNET';
        if (!is_string($position) && !is_int($position)) {
            return self::jsonError(400, 'Invalid position');
        }

        try {
            $xml = ($this->soapCaller)($this->config, $objectType, $position);
        } catch (Throwable $exception) {
            return self::jsonError(502, 'SOAP request failed: ' . $exception->getMessage());
        }

        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => 'text/xml; charset=utf-8',
                'Content-Length' => (string) strlen($xml),
            ],
            'body' => $xml,
        ];
    }

    /**
     * Handle the current PHP HTTP request from superglobals and emit status, headers, and body.
     */
    public function emitFromGlobals(): void
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $rawBody = (string) file_get_contents('php://input');
        $response = $this->handle($method, $_SERVER, $rawBody);

        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $response['body'];
    }

    /**
     * Extract a Bearer token from `HTTP_AUTHORIZATION` / `REDIRECT_HTTP_AUTHORIZATION`
     * or fallback to `HTTP_X_PROXY_KEY`.
     *
     * @param array<string, mixed> $server
     */
    public static function extractToken(array $server): string
    {
        $header = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $match) === 1) {
            return trim($match[1]);
        }

        return is_string($server['HTTP_X_PROXY_KEY'] ?? null) ? $server['HTTP_X_PROXY_KEY'] : '';
    }

    /**
     * @return callable(array<string, mixed>, string, string|int): string
     */
    private static function defaultSoapCaller(): callable
    {
        return static function (array $config, string $objectType, string|int $position): string {
            if (!extension_loaded('soap')) {
                throw new RuntimeException('PHP soap extension is required');
            }

            try {
                $client = new SoapClient(null, [
                    'trace' => 1,
                    'location' => (string) $config['apiUrl'],
                    'uri' => (string) $config['apiUrl'],
                    'exceptions' => true,
                ]);

                $client->__soapCall('get', [
                    new SoapParam(new SoapVar((string) $config['username'], XSD_NMTOKEN), 'userName'),
                    new SoapParam((string) $config['password'], 'passWord'),
                    new SoapParam(new SoapVar($objectType, XSD_NMTOKEN), 'objectType'),
                    new SoapParam(new SoapVar($position, XSD_UNSIGNEDINT), 'position'),
                ]);

                return (string) $client->__getLastResponse();
            } catch (SoapFault $fault) {
                throw new RuntimeException($fault->getMessage(), 0, $fault);
            }
        };
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function jsonError(int $status, string $message, array $extraHeaders = []): array
    {
        return [
            'status' => $status,
            'headers' => array_merge(['Content-Type' => 'application/json; charset=utf-8'], $extraHeaders),
            'body' => (string) json_encode(['error' => $message], JSON_UNESCAPED_SLASHES),
        ];
    }
}
