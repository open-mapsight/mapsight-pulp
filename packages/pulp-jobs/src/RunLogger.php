<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

/**
 * The logger a job gets: forwards to the application logger with the job and run in the context,
 * and keeps the last lines for the run history.
 */
final class RunLogger extends AbstractLogger
{
    /** @var list<string> */
    private array $lines = [];

    private int $dropped = 0;

    /**
     * @param array<string, string> $context Added to every record sent to `$logger`.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly array $context = [],
        private readonly ?LoggerInterface $observer = null,
        private readonly int $maxLines = 100,
        private readonly int $maxLineLength = 300,
    ) {}

    /**
     * @param mixed $level
     * @param array<string, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->logger->log($level, $message, $context + $this->context);
        $this->observer?->log($level, $message, $context);

        foreach (explode("\n", $this->interpolate((string) $message, $context)) as $line) {
            if (trim($line) === '') {
                continue;
            }

            $this->lines[] = sprintf('[%s] %s', (string) $level, mb_strimwidth(rtrim($line), 0, $this->maxLineLength, '…'));
            if (count($this->lines) > $this->maxLines) {
                array_shift($this->lines);
                $this->dropped++;
            }
        }
    }

    /**
     * The kept lines, oldest first.
     */
    public function output(): string
    {
        $prefix = $this->dropped > 0 ? sprintf("[…] %d earlier lines not kept\n", $this->dropped) : '';

        return $prefix . implode("\n", $this->lines);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function interpolate(string $message, array $context): string
    {
        if (!str_contains($message, '{')) {
            return $message;
        }

        $replacements = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof Stringable) {
                $replacements['{' . $key . '}'] = (string) $value;
            }
        }

        return strtr($message, $replacements);
    }
}
