<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmapsight;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;

class FeatureSourcesHandler extends AbstractHandler
{
    /** @var array<string, array<string, mixed>> */
    private array $sources = [];

    protected function getConstructorParamDefs(): array
    {
        return ['origin', 'options'];
    }

    public function onFile(File $file): void
    {
        $origin = rtrim((string) $this->cp->origin, '/');
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new RuntimeException('Origin "' . $origin . '" has no host');
        }

        $localPaths = is_array($this->cp->options['localPaths'] ?? null)
            ? $this->cp->options['localPaths']
            : null;

        foreach (FeatureSources::fromHtml(
            (string) $file->content,
            $host,
            (string) ($this->cp->options['attribute'] ?? 'data-dehydrated-state'),
            $this->cp->options['types'] ?? ['xhr-json'],
        ) as $path => $source) {
            if (!isset($this->sources[$path])) {
                $entry = [
                    'url' => $origin . $path,
                    'path' => $path,
                    'featureSourceIds' => [],
                    'titles' => [],
                ];
                if ($localPaths !== null) {
                    $entry['file'] = FeatureSources::resolveLocalPath($path, $localPaths);
                }
                $this->sources[$path] = $entry;
            }

            $this->sources[$path]['featureSourceIds'] = array_values(array_unique([
                ...$this->sources[$path]['featureSourceIds'],
                ...$source['featureSourceIds'],
            ]));
            $this->sources[$path]['titles'] = array_values(array_unique([
                ...$this->sources[$path]['titles'],
                ...$source['titles'],
            ]));
        }
    }

    public function onEnd(): void
    {
        foreach ($this->sources as $path => $source) {
            $file = new File($path);
            $file->content = $source;
            $this->pushFile($file);
        }
    }
}
