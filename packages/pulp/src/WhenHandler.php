<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

use OpenMapsight\Pulp;
use RuntimeException;
use Throwable;

/**
 * Sends the files that match a condition through a branch pipeline. The other files
 * pass through unchanged, and with `keepInput` the matching files do as well. See
 * `Pulp::when()`.
 */
class WhenHandler extends AbstractHandler
{
    private ?Pulp $branch = null;
    private bool $failed = false;

    protected function getConstructorParamDefs(): array
    {
        return ['condition', 'branch', 'options'];
    }

    public function onStart(): void
    {
        $condition = $this->cp->condition;
        if (!is_bool($condition) && !is_callable($condition)) {
            throw new RuntimeException('when() condition must be a bool or a callable');
        }

        if ($condition === false) {
            return;
        }

        try {
            $branch = $this->cp->branch;
            if (is_callable($branch)) {
                $branch = $branch(Pulp::start());
            }

            if (!$branch instanceof Pulp) {
                throw new RuntimeException('when() branch must be a Pulp instance or callable returning Pulp');
            }

            $this->branch = $branch;
        } catch (Throwable $err) {
            $this->fail(new RuntimeException('when() branch could not be built', 0, $err));
        }
    }

    public function onFile(File $file): void
    {
        if (!$this->matches($file)) {
            $this->pushFile($file);

            return;
        }

        $keepInput = ($this->cp->options['keepInput'] ?? false) === true;

        if (!$this->failed && $this->branch instanceof Pulp) {
            // With `keepInput` the branch works on a copy, so it cannot change the file that passes.
            $branchFile = $keepInput ? clone $file : $file;

            try {
                if (($firstHandler = $this->branch->getFirstHandler()) instanceof Handler) {
                    $firstHandler->handleFile($branchFile);
                } else {
                    $this->branch->addResultFile($branchFile);
                }
            } catch (Throwable $err) {
                $this->fail(new RuntimeException('when() branch failed on file "' . $file->fileName . '"', 0, $err));
            }
        }

        // Without `keepInput`, a file whose branch failed with `skipExceptions` is dropped like
        // the branch's output.
        if ($keepInput) {
            $this->pushFile($file);
        }
    }

    public function onEnd(): void
    {
        if ($this->failed || !$this->branch instanceof Pulp) {
            return;
        }

        try {
            if (($firstHandler = $this->branch->getFirstHandler()) instanceof Handler) {
                $firstHandler->handleFile();
            }
        } catch (Throwable $err) {
            $this->fail(new RuntimeException('when() branch failed at the end of the stream', 0, $err));

            return;
        }

        // not in the try block to not catch exceptions from other handlers
        foreach ($this->branch->getResultFiles() as $result) {
            $this->pushFile($result);
        }
    }

    private function matches(File $file): bool
    {
        $condition = $this->cp->condition;
        if (is_bool($condition)) {
            return $condition;
        }

        $matches = $condition($file);
        if (!is_bool($matches)) {
            throw new RuntimeException(
                'when() condition must return a bool, got ' . get_debug_type($matches)
                . ' for file "' . $file->fileName . '"'
            );
        }

        return $matches;
    }

    /**
     * Logs and remembers the failure with `skipExceptions`, otherwise throws.
     */
    private function fail(RuntimeException $err): void
    {
        if (!($this->cp->options['skipExceptions'] ?? false)) {
            throw $err;
        }

        Utils::log($this->cp->options['logSkipExceptions'] ?? 'stderr', $err);
        $this->failed = true;
    }
}
