<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Console;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\Output;

/**
 * Console output that logs each line it gets as info, so a command's output ends up in the run
 * history.
 */
final class LoggerOutput extends Output
{
    private string $pending = '';

    public function __construct(private readonly LoggerInterface $logger)
    {
        parent::__construct(self::VERBOSITY_NORMAL, false);
    }

    /**
     * Logs a last line that did not end with a newline.
     */
    public function flush(): void
    {
        if (trim($this->pending) !== '') {
            $this->logger->info(rtrim($this->pending));
        }

        $this->pending = '';
    }

    protected function doWrite(string $message, bool $newline): void
    {
        $lines = explode("\n", $this->pending . $message . ($newline ? "\n" : ''));
        $this->pending = array_pop($lines);
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $this->logger->info(rtrim($line));
            }
        }
    }
}
