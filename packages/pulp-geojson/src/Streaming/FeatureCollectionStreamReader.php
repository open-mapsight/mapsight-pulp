<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\Streaming;

use Generator;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Constant-memory incremental parser for GeoJSON FeatureCollection streams.
 *
 * Reads top-level members and yields one decoded Feature array at a time without
 * loading the entire JSON document into memory.
 */
final class FeatureCollectionStreamReader
{
    private const MAX_DEPTH = 512;

    /** @var resource */
    private $stream;

    private readonly int $chunkSize;
    private string $buffer = '';
    private int $pos = 0;
    private int $len = 0;
    private bool $eof = false;

    /** @var array<string, array{key: string, value: mixed, jsonValue: mixed}> */
    private array $membersBeforeFeatures = [];

    /** @var array<string, array{key: string, value: mixed, jsonValue: mixed}> */
    private array $membersAfterFeatures = [];

    /**
     * @param resource $stream
     */
    public function __construct($stream, int $chunkSize = 65536)
    {
        if (!is_resource($stream)) {
            throw new InvalidArgumentException('Expected a readable stream resource');
        }
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be at least 1 byte');
        }

        $this->stream = $stream;
        $this->chunkSize = $chunkSize;
    }

    /**
     * Iterate over features one at a time.
     *
     * Top-level members preceding `"features"` are available via
     * `getMembersBeforeFeatures()` as soon as the first feature is yielded (or
     * once iteration completes for empty collections). Top-level members following
     * `"features"` are available via `getMembersAfterFeatures()` once iteration
     * completes.
     *
     * @return Generator<int, array<string, mixed>, void, void>
     */
    public function features(): Generator
    {
        $this->membersBeforeFeatures = [];
        $this->membersAfterFeatures = [];

        $this->stripBom();
        $this->skipWhitespace();
        $this->expectByte('{');
        $this->skipWhitespace();

        $seenFeatures = false;
        $seenType = false;
        $expectMember = false;

        while (true) {
            $ch = $this->peekByte();
            if ($ch === null) {
                throw new RuntimeException('Malformed GeoJSON: unexpected end of root object');
            }

            if ($ch === '}') {
                if ($expectMember) {
                    throw new RuntimeException('Malformed GeoJSON: trailing comma in root object');
                }
                $this->consumeByte();
                break;
            }

            if ($ch !== '"') {
                throw new RuntimeException('Malformed GeoJSON: expected property name in root object');
            }

            $key = $this->readString();
            $this->skipWhitespace();
            $this->expectByte(':');
            $this->skipWhitespace();

            if ($key === 'features') {
                if ($seenFeatures) {
                    throw new RuntimeException('Malformed GeoJSON: duplicate "features" member');
                }
                $seenFeatures = true;

                $this->expectByte('[');
                $this->skipWhitespace();

                $expectFeature = false;
                while (true) {
                    $featureCh = $this->peekByte();
                    if ($featureCh === null) {
                        throw new RuntimeException('Malformed GeoJSON: unexpected end of "features" array');
                    }

                    if ($featureCh === ']') {
                        if ($expectFeature) {
                            throw new RuntimeException('Malformed GeoJSON: trailing comma in "features" array');
                        }
                        $this->consumeByte();
                        break;
                    }

                    if ($featureCh !== '{') {
                        throw new RuntimeException('Malformed GeoJSON: expected Feature object in "features" array');
                    }

                    $rawFeature = $this->readRawComposite('{');
                    $feature = $this->decodeJson($rawFeature, true);
                    if (!is_array($feature)) {
                        throw new RuntimeException('Malformed GeoJSON: expected Feature object');
                    }

                    yield $feature;

                    $this->skipWhitespace();
                    $sep = $this->peekByte();
                    if ($sep === ',') {
                        $this->consumeByte();
                        $this->skipWhitespace();
                        $expectFeature = true;
                    } elseif ($sep === ']') {
                        $expectFeature = false;
                    } else {
                        throw new RuntimeException('Malformed GeoJSON: expected "," or "]" in "features" array');
                    }
                }
            } else {
                $rawValue = $this->readRawValue();
                $assocValue = $this->decodeJson($rawValue, true);
                $objectValue = $this->decodeJson($rawValue, false);

                if ($key === 'type') {
                    $seenType = true;
                    if ($assocValue !== 'FeatureCollection') {
                        $typeDesc = is_scalar($assocValue) ? (string) $assocValue : gettype($assocValue);
                        throw new RuntimeException('Unsupported root element type("' . $typeDesc . '")');
                    }
                }

                $entry = [
                    'key' => $key,
                    'value' => $assocValue,
                    'jsonValue' => $objectValue,
                ];
                if (!$seenFeatures) {
                    $this->membersBeforeFeatures[$key] = $entry;
                } else {
                    $this->membersAfterFeatures[$key] = $entry;
                }
            }

            $this->skipWhitespace();
            $sep = $this->peekByte();
            if ($sep === ',') {
                $this->consumeByte();
                $this->skipWhitespace();
                $expectMember = true;
            } elseif ($sep === '}') {
                $expectMember = false;
            } else {
                throw new RuntimeException('Malformed GeoJSON: expected "," or "}" in root object');
            }
        }

        $this->skipWhitespace();
        if ($this->peekByte() !== null) {
            throw new RuntimeException('Malformed GeoJSON: unexpected trailing content');
        }

        if (!$seenType) {
            throw new RuntimeException('Undefined type in GeoJSON');
        }

        if (!$seenFeatures) {
            throw new RuntimeException('Missing "features" member in GeoJSON FeatureCollection');
        }
    }

    /**
     * @return array<string, array{key: string, value: mixed, jsonValue: mixed}>
     */
    public function getMembersBeforeFeatures(): array
    {
        return $this->membersBeforeFeatures;
    }

    /**
     * @return array<string, array{key: string, value: mixed, jsonValue: mixed}>
     */
    public function getMembersAfterFeatures(): array
    {
        return $this->membersAfterFeatures;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCrsBeforeFeatures(): ?array
    {
        $crs = $this->membersBeforeFeatures['crs']['value'] ?? null;

        return is_array($crs) ? $crs : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCrsAfterFeatures(): ?array
    {
        $crs = $this->membersAfterFeatures['crs']['value'] ?? null;

        return is_array($crs) ? $crs : null;
    }

    private function fillBuffer(): bool
    {
        while ($this->pos >= $this->len) {
            if ($this->eof) {
                return false;
            }

            $chunk = @fread($this->stream, $this->chunkSize);
            if ($chunk === false) {
                throw new RuntimeException('Unable to read GeoJSON stream');
            }

            if ($chunk === '') {
                $this->eof = true;

                return false;
            }

            $this->buffer = $chunk;
            $this->pos = 0;
            $this->len = strlen($chunk);
        }

        return true;
    }

    private function stripBom(): void
    {
        $prefix = '';
        while (strlen($prefix) < 3 && $this->fillBuffer()) {
            $need = 3 - strlen($prefix);
            $take = min($need, $this->len - $this->pos);
            $prefix .= substr($this->buffer, $this->pos, $take);
            $this->pos += $take;
        }

        if ($prefix === "\xEF\xBB\xBF") {
            return;
        }

        if ($prefix !== '') {
            $this->buffer = $prefix . substr($this->buffer, $this->pos);
            $this->pos = 0;
            $this->len = strlen($this->buffer);
        }
    }

    private function skipWhitespace(): void
    {
        while ($this->fillBuffer()) {
            $span = strspn($this->buffer, " \t\n\r", $this->pos);
            $this->pos += $span;
            if ($this->pos < $this->len) {
                return;
            }
        }
    }

    private function peekByte(): ?string
    {
        if (!$this->fillBuffer()) {
            return null;
        }

        return $this->buffer[$this->pos];
    }

    private function consumeByte(): string
    {
        if (!$this->fillBuffer()) {
            throw new RuntimeException('Malformed GeoJSON: unexpected end of stream');
        }

        return $this->buffer[$this->pos++];
    }

    private function expectByte(string $expected): void
    {
        $actual = $this->consumeByte();
        if ($actual !== $expected) {
            throw new RuntimeException(sprintf('Malformed GeoJSON: expected "%s", got "%s"', $expected, $actual));
        }
    }

    private function readRawString(): string
    {
        $this->expectByte('"');
        $raw = '"';
        $escaped = false;

        while ($this->fillBuffer()) {
            if ($escaped) {
                $raw .= $this->buffer[$this->pos++];
                $escaped = false;
                continue;
            }

            $span = strcspn($this->buffer, '"\\', $this->pos);
            if ($span > 0) {
                $raw .= substr($this->buffer, $this->pos, $span);
                $this->pos += $span;
            }

            if ($this->pos >= $this->len) {
                continue;
            }

            $ch = $this->buffer[$this->pos++];
            $raw .= $ch;
            if ($ch === '"') {
                return $raw;
            }

            $escaped = true;
        }

        throw new RuntimeException('Malformed GeoJSON: unterminated string');
    }

    private function readString(): string
    {
        $decoded = $this->decodeJson($this->readRawString(), true);
        if (!is_string($decoded)) {
            throw new RuntimeException('Malformed GeoJSON: expected string');
        }

        return $decoded;
    }

    private function readRawComposite(string $openChar): string
    {
        $this->expectByte($openChar);
        $raw = $openChar;
        $depth = 1;
        $inString = false;
        $escaped = false;

        while ($depth > 0) {
            if (!$this->fillBuffer()) {
                throw new RuntimeException('Malformed GeoJSON: unexpected end of stream');
            }

            if ($inString) {
                if ($escaped) {
                    $raw .= $this->buffer[$this->pos++];
                    $escaped = false;
                    continue;
                }

                $span = strcspn($this->buffer, '"\\', $this->pos);
                if ($span > 0) {
                    $raw .= substr($this->buffer, $this->pos, $span);
                    $this->pos += $span;
                }

                if ($this->pos >= $this->len) {
                    continue;
                }

                $ch = $this->buffer[$this->pos++];
                $raw .= $ch;
                if ($ch === '"') {
                    $inString = false;
                } else {
                    $escaped = true;
                }
                continue;
            }

            $span = strcspn($this->buffer, '"{}[]', $this->pos);
            if ($span > 0) {
                $raw .= substr($this->buffer, $this->pos, $span);
                $this->pos += $span;
            }

            if ($this->pos >= $this->len) {
                continue;
            }

            $ch = $this->buffer[$this->pos++];
            $raw .= $ch;
            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{' || $ch === '[') {
                $depth++;
                if ($depth > self::MAX_DEPTH) {
                    throw new RuntimeException('Malformed GeoJSON: maximum nesting depth exceeded');
                }
            } elseif ($ch === '}' || $ch === ']') {
                $depth--;
            }
        }

        return $raw;
    }

    private function readRawPrimitive(): string
    {
        $raw = '';
        while ($this->fillBuffer()) {
            $span = strcspn($this->buffer, " \t\n\r,}]", $this->pos);
            if ($span > 0) {
                $raw .= substr($this->buffer, $this->pos, $span);
                $this->pos += $span;
            }

            if ($this->pos < $this->len) {
                break;
            }
        }

        if ($raw === '') {
            throw new RuntimeException('Malformed GeoJSON: expected JSON value');
        }

        return $raw;
    }

    private function readRawValue(): string
    {
        $this->skipWhitespace();
        $ch = $this->peekByte();
        if ($ch === null) {
            throw new RuntimeException('Malformed GeoJSON: unexpected end of stream');
        }

        if ($ch === '{' || $ch === '[') {
            return $this->readRawComposite($ch);
        }

        if ($ch === '"') {
            return $this->readRawString();
        }

        return $this->readRawPrimitive();
    }

    private function decodeJson(string $raw, bool $associative): mixed
    {
        try {
            return json_decode($raw, $associative, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $err) {
            throw new RuntimeException('Malformed GeoJSON: ' . $err->getMessage(), 0, $err);
        }
    }
}
