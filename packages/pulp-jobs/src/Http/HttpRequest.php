<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Http;

/**
 * A request to the jobs API or dashboard, as far as they need it. Frameworks build it from their own
 * request; plain PHP pages use `fromGlobals()`.
 */
final readonly class HttpRequest
{
    /** @var array<string, string> */
    public array $headers;

    /**
     * @param string $path Below the dashboard or API root, such as `/api/jobs` or `` for the root itself.
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param string $base URL path of the root, without a trailing slash, such as `/admin/jobs`.
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public string $body = '',
        array $headers = [],
        public string $base = '',
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    /**
     * Builds the request from PHP's globals, with `$base` as the URL path of the root.
     */
    public static function fromGlobals(string $base): self
    {
        $base = rtrim($base, '/');
        $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = str_starts_with($uri, $base) ? substr($uri, strlen($base)) : $uri;

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && str_starts_with((string) $key, 'HTTP_')) {
                $headers[str_replace('_', '-', strtolower(substr((string) $key, 5)))] = $value;
            }
        }

        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        return new self(
            $method,
            $path,
            $_GET,
            $method === 'POST' ? (string) file_get_contents('php://input') : '',
            $headers,
            $base,
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function withPath(string $path): self
    {
        return new self($this->method, $path, $this->query, $this->body, $this->headers, $this->base);
    }
}
