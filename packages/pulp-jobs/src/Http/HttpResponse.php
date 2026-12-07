<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Http;

use JsonException;

final readonly class HttpResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $headers = [],
        public string $body = '',
    ) {}

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     *
     * @throws JsonException
     */
    public static function json(int $status, array $data, array $headers = []): self
    {
        return new self($status, $headers + [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public static function error(int $status, string $message, array $headers = []): self
    {
        return self::json($status, ['error' => $message], $headers);
    }

    /**
     * Sends the response with PHP's `header()` and `echo`.
     */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $this->body;
    }
}
