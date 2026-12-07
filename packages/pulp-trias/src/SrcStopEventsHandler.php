<?php

declare(strict_types=1);

namespace OpenMapsight\pulptrias;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use Throwable;

/**
 * Pulp source handler that fetches TRIAS stop events for one or more stop IDs.
 */
class SrcStopEventsHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['client', 'stopPointRefs', 'fileName', 'options'];
    }

    public function onStart(): void
    {
        /** @var TriasClient $client */
        $client = $this->cp->client;
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $stopRefs = $this->cp->stopPointRefs;
        $skipExceptions = (bool) ($options['skipExceptions'] ?? false);

        if (is_string($stopRefs)) {
            $events = $client->stopEvents($stopRefs, $options);
            $file = new File((string) $this->cp->fileName);
            $file->content = [
                'stopId' => $stopRefs,
                'events' => $events,
            ];
            $this->pushFile($file);

            return;
        }

        $list = is_array($stopRefs) ? $stopRefs : [];
        $combine = (bool) ($options['combine'] ?? false);
        $fileNameMapper = isset($options['fileNameMapper']) && is_callable($options['fileNameMapper'])
            ? $options['fileNameMapper']
            : static fn(string $stopId): string => preg_replace('/[^A-Za-z0-9._-]+/', '_', $stopId) . '.json';

        if ($combine) {
            $stops = [];
            foreach ($list as $stopId) {
                $stopId = (string) $stopId;
                try {
                    $stops[$stopId] = $client->stopEvents($stopId, $options);
                } catch (Throwable $exception) {
                    if (!$skipExceptions) {
                        throw $exception;
                    }
                    $this->logException($exception, $options);
                }
            }

            $file = new File((string) $this->cp->fileName);
            $file->content = ['stops' => $stops];
            $this->pushFile($file);

            return;
        }

        foreach ($list as $stopId) {
            $stopId = (string) $stopId;
            try {
                $events = $client->stopEvents($stopId, $options);
            } catch (Throwable $exception) {
                if (!$skipExceptions) {
                    throw $exception;
                }
                $this->logException($exception, $options);
                continue;
            }

            $file = new File((string) $fileNameMapper($stopId));
            $file->content = [
                'stopId' => $stopId,
                'events' => $events,
            ];
            $this->pushFile($file);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function logException(Throwable $exception, array $options): void
    {
        $target = $options['logSkipExceptions'] ?? 'stderr';
        if ($target === false) {
            return;
        }
        $line = 'TRIAS stop-events skipped: ' . $exception->getMessage() . "\n";
        if ($target === 'stdout') {
            fwrite(STDOUT, $line);
        } else {
            fwrite(STDERR, $line);
        }
    }
}
