<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

/**
 * Deletes a temp path when the last reference is released.
 *
 * File clones share one instance, so a shallow clone does not unlink early.
 */
final class SharedTempPath
{
    private bool $kept = false;

    public function __construct(private readonly string $path) {}

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Leave the path on disk when the last reference is released.
     */
    public function keep(): void
    {
        $this->kept = true;
    }

    public function __destruct()
    {
        if (!$this->kept) {
            @unlink($this->path);
        }
    }
}
