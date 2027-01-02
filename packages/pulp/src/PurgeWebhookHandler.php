<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use RuntimeException;
use Throwable;

/**
 * Posts JSON cache-purge / webhook notifications (`{"urls": [...]}`) for files
 * passing through the stream, while forwarding every file unchanged.
 *
 * Defaults to fail-open (`failOpen => true`) so a temporarily unavailable
 * webhook or SSR sidecar cannot abort a data pipeline.
 */
class PurgeWebhookHandler extends AbstractHandler
{
    /** @var list<string> */
    private array $batchedUrls = [];
    private bool $batchedWildcard = false;
    private bool $sawAnyFile = false;

    /**
     * @return list<string>
     */
    protected function getConstructorParamDefs(): array
    {
        return ['endpointUrl', 'urlsForFile', 'options'];
    }

    public function onFile(File $file): void
    {
        $options = is_array($this->cp->options ?? null) ? $this->cp->options : [];
        $endpointUrl = trim((string) $this->cp->endpointUrl);
        if ($endpointUrl !== '') {
            $urlsForFile = $this->cp->urlsForFile;
            $urls = is_callable($urlsForFile) ? $urlsForFile($file) : null;
            if ($urls === null || (is_array($urls) && $urls !== [])) {
                $this->sawAnyFile = true;
                if (($options['batch'] ?? false) === true) {
                    if ($urls === null) {
                        $this->batchedWildcard = true;
                    } else {
                        foreach ($urls as $url) {
                            if (is_string($url) && $url !== '') {
                                $this->batchedUrls[] = $url;
                            }
                        }
                    }
                } else {
                    $normalized = $urls === null ? null : $this->normalizeUrls($urls);
                    if ($normalized === null || $normalized !== []) {
                        $this->send($endpointUrl, $normalized, $options);
                    }
                }
            }
        }

        $this->pushFile($file);
    }

    public function onEnd(): void
    {
        $options = is_array($this->cp->options ?? null) ? $this->cp->options : [];
        $endpointUrl = trim((string) $this->cp->endpointUrl);
        if ($endpointUrl === '' || ($options['batch'] ?? false) !== true || !$this->sawAnyFile) {
            return;
        }

        $urls = $this->batchedWildcard ? null : $this->normalizeUrls($this->batchedUrls);
        if ($urls === null || $urls !== []) {
            $this->send($endpointUrl, $urls, $options);
        }
    }

    /**
     * @param array<mixed> $urls
     * @return list<string>
     */
    private function normalizeUrls(array $urls): array
    {
        $clean = [];
        foreach ($urls as $url) {
            if (is_string($url) && trim($url) !== '') {
                $clean[] = trim($url);
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * @param list<string>|null $urls
     * @param array<string, mixed> $options
     */
    private function send(string $endpointUrl, ?array $urls, array $options): void
    {
        // A full purge is an empty JSON object, not an empty array.
        $payload = $urls !== null ? ['urls' => $urls] : new \stdClass();

        $headers = array_replace(
            [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            is_array($options['headers'] ?? null) ? $options['headers'] : []
        );

        $timeout = isset($options['timeout']) ? (float) $options['timeout'] : 2.0;
        $connectTimeout = isset($options['connectTimeout']) ? (float) $options['connectTimeout'] : 0.5;
        $failOpen = array_key_exists('failOpen', $options) ? (bool) $options['failOpen'] : true;
        $client = ($options['client'] ?? null) instanceof ClientInterface
            ? $options['client']
            : new Client();

        try {
            // Encoding fails on invalid UTF-8 in a URL; that follows `failOpen` like a failed POST.
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $response = $client->request('POST', $endpointUrl, [
                'headers' => $headers,
                'body' => $body,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'http_errors' => false,
            ]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('Purge webhook returned HTTP status ' . $status);
            }
        } catch (Throwable $err) {
            if (!$failOpen) {
                throw new RuntimeException('Purge webhook POST to "' . $endpointUrl . '" failed', 0, $err);
            }
            $logTarget = array_key_exists('logErrors', $options) ? $options['logErrors'] : 'stderr';
            Utils::log($logTarget, $err);
        }
    }
}
