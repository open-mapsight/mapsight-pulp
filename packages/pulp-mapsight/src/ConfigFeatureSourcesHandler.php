<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmapsight;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;

/**
 * Replaces decoded Mapsight configs with one file per feature source path. See
 * `PulpMapsight::configFeatureSources()`.
 */
class ConfigFeatureSourcesHandler extends AbstractHandler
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
        $parts = parse_url($origin);
        if (empty($parts['host'])) {
            throw new RuntimeException('Origin "' . $origin . '" has no host');
        }
        if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('Expected an HTTP(S) origin with only a scheme, host and optional port.');
        }

        $data = $file->content;
        if (!is_array($data)) {
            throw new RuntimeException(
                'configFeatureSources() expects decoded JSON in "' . $file->fileName
                . '". Decode it with PulpJSON::decodeJSON() first.'
            );
        }

        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $configs = [$data];
        if (isset($options['extractConfigs']) && is_callable($options['extractConfigs'])) {
            $configs = [];
            foreach (($options['extractConfigs'])($data, $file) as $config) {
                if (is_array($config)) {
                    $configs[] = $config;
                }
            }
        }

        $types = isset($options['types']) && is_array($options['types']) ? $options['types'] : null;
        $localPaths = is_array($options['localPaths'] ?? null) ? $options['localPaths'] : null;

        foreach ($configs as $config) {
            foreach (FeatureSources::fromConfig($config, $origin, $types) as $path => $source) {
                if (!isset($this->sources[$path])) {
                    $this->sources[$path] = [
                        'url' => $origin . $path,
                        'path' => $path,
                        'featureSourceIds' => [],
                        'titles' => [],
                    ];
                    if ($localPaths !== null) {
                        $this->sources[$path]['file'] = FeatureSources::resolveLocalPath($path, $localPaths);
                    }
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
