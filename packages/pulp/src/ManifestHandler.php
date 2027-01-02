<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

use RuntimeException;

/**
 * Passes every file through and pushes one more file at the end that lists them.
 * See `Pulp::manifest()`.
 */
class ManifestHandler extends AbstractHandler
{
    /** @var list<array> */
    private array $entries = [];

    protected function getConstructorParamDefs(): array
    {
        return ['fileName', 'entryMapper', 'documentMapper'];
    }

    public function onFile(File $file): void
    {
        $entry = $this->cp->entryMapper !== null
            ? $this->cp->entryMapper($file)
            : ['fileName' => $file->fileName];

        if ($entry !== null && !is_array($entry)) {
            throw new RuntimeException(
                'manifest() entry mapper must return an array or null, got ' . get_debug_type($entry)
                . ' for file "' . $file->fileName . '"'
            );
        }

        if ($entry !== null) {
            $this->entries[] = $entry;
        }

        $this->pushFile($file);
    }

    public function onEnd(): void
    {
        $document = $this->cp->documentMapper !== null
            ? $this->cp->documentMapper($this->entries)
            : ['files' => $this->entries];

        if (!is_array($document)) {
            throw new RuntimeException(
                'manifest() document mapper must return an array, got ' . get_debug_type($document)
            );
        }

        $manifest = new File($this->cp->fileName);
        $manifest->content = $document;

        $this->pushFile($manifest);
    }
}
