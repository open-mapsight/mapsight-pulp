<?php

declare(strict_types=1);

namespace OpenMapsight\pulp;

use RuntimeException;
use Throwable;

class DestHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['directory', 'options'];
    }

    public function onFile(File $file): void
    {
        try {
            $this->writeFile($file);
        } catch (Throwable $err) {
            $err = new RuntimeException(
                'Writing file "' . $file->fileName . '" failed',
                0,
                $err
            );

            if ($this->cp->options['skipExceptions'] ?? false === true) {
                Utils::log($this->cp->options['logSkipExceptions'] ?? 'stderr', $err);
            } else {
                throw $err;
            }
        }

        $this->pushFile($file);
    }

    private function writeFile(File $file): void
    {
        $dest = $this->cp->directory . '/' . $file->fileName;
        Utils::ensureDirectory(dirname($dest), 0o777);

        // Write through a symlinked target like a plain fopen() would, instead of
        // replacing the link itself with the renamed temporary file.
        if (is_link($dest)) {
            $resolved = realpath($dest);
            if ($resolved !== false) {
                $dest = $resolved;
            }
        }
        $destDir = dirname($dest);

        if (
            isset(
                $this->cp->options['handleLogicallyEmpty'],
                $file->isLogicallyEmpty
            ) &&
            $this->cp->options['handleLogicallyEmpty'] === true &&
            $file->isLogicallyEmpty === true
        ) {
            $emptyContent = $this->cp->options['logicallyEmptyContent'] ?? '';

            $file->content = $emptyContent;

            if (is_file($dest) && @filesize($dest) === strlen($emptyContent)) {
                return;
            }
        }

        $source = null;
        $stringContent = null;
        if ($file->hasStringContent()) {
            $stringContent = $file->content;
        } else {
            $source = $file->stream();
        }

        $tmpPath = null;
        $handle = null;
        $renamed = false;
        $umask = umask();

        try {
            [$tmpPath, $handle] = $this->createTempFile($destDir, basename($dest));

            if ($stringContent !== null) {
                $this->writeAll($handle, $stringContent, $dest);
            } else {
                $this->copyStream($source, $handle, $dest);
            }

            if (fflush($handle) === false) {
                throw new RuntimeException('Unable to flush file "' . $dest . '"');
            }

            $meta = stream_get_meta_data($handle);
            $isPlainFile = ($meta['wrapper_type'] ?? '') === 'plainfile';

            if (
                isset($this->cp->options['flush'])
                && $this->cp->options['flush'] === true
                && $isPlainFile
                && function_exists('fsync')
                && @fsync($handle) === false
            ) {
                throw new RuntimeException('Unable to sync file "' . $dest . '"');
            }

            $closed = fclose($handle);
            $handle = null;
            if ($closed === false) {
                throw new RuntimeException('Unable to close temporary file for "' . $dest . '"');
            }

            if (is_resource($source)) {
                @fclose($source);
                $source = null;
            }

            if ($isPlainFile) {
                // The temporary file was created private; publish it with the
                // permissions of the file it replaces, or the umask default.
                $mode = 0o666 & ~$umask;
                if (is_file($dest)) {
                    $existingPerms = @fileperms($dest);
                    if ($existingPerms !== false) {
                        $mode = $existingPerms & 0o777;
                    }
                }

                if (@chmod($tmpPath, $mode) === false) {
                    throw new RuntimeException('Unable to set permissions on temporary file for "' . $dest . '"');
                }
            }

            if (@rename($tmpPath, $dest) === false) {
                throw new RuntimeException('Unable to move temporary file into place for "' . $dest . '"');
            }

            $renamed = true;
        } finally {
            if (is_resource($source)) {
                @fclose($source);
            }
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if (!$renamed && $tmpPath !== null) {
                @unlink($tmpPath);
            }
        }

        $onWrite = $this->cp->options['onWrite'] ?? null;
        if (is_callable($onWrite)) {
            $onWrite($dest, $file);
        }
    }

    /**
     * Create a unique temporary file in the destination directory so `rename()` is atomic
     * on the same filesystem. Local files are created owner-only so content is never
     * readable by others before the final permissions are applied.
     *
     * @return array{0: string, 1: resource}
     */
    private function createTempFile(string $directory, string $targetBaseName): array
    {
        $safeBase = preg_replace('/[^A-Za-z0-9._-]/', '_', $targetBaseName) ?? 'pulp';
        if (in_array($safeBase, ['', '.', '..'], true)) {
            $safeBase = 'pulp';
        }
        $safeBase = substr($safeBase, 0, 100);

        for ($attempt = 0; $attempt < 16; $attempt++) {
            $tmpPath = $directory . '/.' . $safeBase . '.pulp-tmp-' . getmypid() . '-' . bin2hex(random_bytes(8));
            $previousUmask = umask(0o077);
            try {
                $handle = @fopen($tmpPath, 'xb');
            } finally {
                umask($previousUmask);
            }
            if ($handle !== false) {
                return [$tmpPath, $handle];
            }
            if (!file_exists($tmpPath)) {
                break;
            }
        }

        throw new RuntimeException('Unable to create temporary file in "' . $directory . '"');
    }

    /**
     * @param resource $source
     * @param resource $target
     */
    private function copyStream($source, $target, string $dest): void
    {
        while (!feof($source)) {
            $chunk = @fread($source, 65536);
            if ($chunk === false || ($chunk === '' && !feof($source))) {
                throw new RuntimeException('Unable to read source content for "' . $dest . '"');
            }
            if ($chunk !== '') {
                $this->writeAll($target, $chunk, $dest);
            }
        }
    }

    /**
     * @param resource $handle
     */
    private function writeAll($handle, string $data, string $dest): void
    {
        $length = strlen($data);
        $written = 0;

        while ($written < $length) {
            $chunk = $written === 0 ? $data : substr($data, $written);
            $bytes = @fwrite($handle, $chunk);
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('Unable to write to file "' . $dest . '"');
            }
            $written += $bytes;
        }
    }
}
