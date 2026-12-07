<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmapsight;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;

class ProjectFeatureSourcesHandler extends AbstractHandler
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

        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $data = $file->content;
        if (!is_array($data)) {
            throw new RuntimeException(
                'projectFeatureSources() expects decoded JSON in "' . $file->fileName
                . '". Decode it with PulpJSON::decodeJSON() first.'
            );
        }

        $projects = [];
        if (isset($options['extractProjects']) && is_callable($options['extractProjects'])) {
            foreach (($options['extractProjects'])($data, $file) as $project) {
                if (is_array($project)) {
                    $projects[] = $project;
                }
            }
        } elseif (is_array($data)) {
            $projects[] = $data;
        }

        $localPaths = is_array($options['localPaths'] ?? null)
            ? $options['localPaths']
            : null;

        $projectOptions = [];
        if (isset($options['urlBases']) && is_array($options['urlBases'])) {
            $projectOptions['urlBases'] = $options['urlBases'];
        }
        if (array_key_exists('types', $options)) {
            $projectOptions['types'] = $options['types'];
        }

        foreach ($projects as $project) {
            foreach (FeatureSources::fromProject($project, $host, $projectOptions) as $path => $source) {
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
