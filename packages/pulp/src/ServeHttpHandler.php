<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

class ServeHttpHandler extends AbstractHandler
{
    private bool $served = false;

    /**
     * @return list<string>
     */
    protected function getConstructorParamDefs(): array
    {
        return ['options'];
    }

    public function onFile(File $file): void
    {
        // One response per request: with `exit => false` later files would append
        // to or replace the first response, so ignore them.
        if ($this->served) {
            return;
        }
        $this->served = true;

        $options = is_array($this->cp->options ?? null) ? $this->cp->options : [];
        $bytes = $this->readBytes($file);

        $emitHeader = $options['emitHeader'] ?? static function (string $headerLine): void {
            header($headerLine);
        };
        $emitStatus = $options['emitStatus'] ?? static function (int $status): void {
            http_response_code($status);
        };
        $emitBody = $options['emitBody'] ?? static function (string $body): void {
            if (ob_get_level() > 0) {
                ob_clean();
            }
            flush();
            echo $body;
        };

        $contentType = $options['contentType'] ?? null;
        if (is_string($contentType) && $contentType !== '') {
            $emitHeader('Content-Type: ' . $contentType);
        }

        $disposition = array_key_exists('disposition', $options) ? $options['disposition'] : 'inline';
        if (is_string($disposition) && $disposition !== '') {
            $safeName = str_replace(['"', "\r", "\n"], '', basename($file->fileName));
            $emitHeader('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
        }

        $cacheControl = $options['cacheControl'] ?? null;
        if (is_string($cacheControl) && $cacheControl !== '') {
            $emitHeader('Cache-Control: ' . $cacheControl);
        }

        $extraHeaders = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        foreach ($extraHeaders as $name => $value) {
            if (is_string($name) && $name !== '' && is_string($value)) {
                $emitHeader($name . ': ' . $value);
            }
        }

        $useEtag = ($options['etag'] ?? false) === true;
        $shouldExit = ($options['exit'] ?? true) === true;

        if ($useEtag) {
            $etag = '"' . hash('sha256', $bytes) . '"';
            $emitHeader('ETag: ' . $etag);

            $ifNoneMatch = $this->readIfNoneMatch($options);
            if ($this->etagMatches($ifNoneMatch, $etag)) {
                $emitStatus(304);
                if ($shouldExit) {
                    exit;
                }

                return;
            }
        }

        $emitHeader('Content-Length: ' . strlen($bytes));
        $emitBody($bytes);

        if ($shouldExit) {
            exit;
        }
    }

    private function readBytes(File $file): string
    {
        if ($file->hasStringContent()) {
            return $file->content;
        }

        $stream = $file->stream();
        try {
            $contents = stream_get_contents($stream);

            return is_string($contents) ? $contents : '';
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function readIfNoneMatch(array $options): string
    {
        if (is_array($options['requestHeaders'] ?? null)) {
            foreach ($options['requestHeaders'] as $name => $value) {
                if (is_string($name) && strcasecmp($name, 'If-None-Match') === 0 && is_string($value)) {
                    return trim($value);
                }
            }

            return '';
        }

        $raw = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';

        return is_string($raw) ? trim($raw) : '';
    }

    private function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        if ($ifNoneMatch === '') {
            return false;
        }
        if ($ifNoneMatch === '*') {
            return true;
        }

        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === $etag || $trimmed === 'W/' . $etag) {
                return true;
            }
        }

        return false;
    }
}
