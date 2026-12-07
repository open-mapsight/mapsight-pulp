<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Store;

use DateTimeImmutable;
use Exception;
use JsonException;
use OpenMapsight\pulpjobs\JobRun;
use OpenMapsight\pulpjobs\Lock\SharedFiles;
use OpenMapsight\pulpjobs\RunStatus;
use RuntimeException;
use ValueError;

/**
 * Keeps the run history in a directory, for hosts without a database:
 *
 * - `runs/<job>.jsonl`: finished runs, one JSON object per line, oldest first;
 * - `running/<job>.json`: the run in progress;
 * - `paused.json`: paused jobs and since when.
 */
final readonly class FileJobStore implements JobStore
{
    /**
     * @param int $keep Finished runs kept per job.
     */
    public function __construct(
        private string $directory,
        private int $keep = 100,
    ) {}

    public function recordStart(JobRun $run): void
    {
        $running = $this->runningRun($run->job);
        if ($running instanceof JobRun && $running->id !== $run->id) {
            $this->append($running->finish(
                RunStatus::Failed,
                new DateTimeImmutable(),
                $running->counts,
                'Interrupted: the run ended without recording a result.',
            ));
        }

        $this->writeAtomically($this->runningPath($run->job), $this->encode($run));
    }

    public function recordFinish(JobRun $run): void
    {
        $this->append($run);

        $running = $this->runningRun($run->job);
        if ($running instanceof JobRun && $running->id === $run->id) {
            @unlink($this->runningPath($run->job));
        }
    }

    public function recentRuns(string $job, int $limit = 20): array
    {
        if ($limit <= 0) {
            return [];
        }

        $runs = [];
        $running = $this->runningRun($job);
        if ($running instanceof JobRun) {
            $runs[] = $running;
        }

        $lines = $this->readLines($this->runsPath($job));
        for ($i = count($lines) - 1; $i >= 0 && count($runs) < $limit; $i--) {
            $run = $this->decode($lines[$i]);
            if ($run instanceof JobRun) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    public function lastRun(string $job): ?JobRun
    {
        return $this->recentRuns($job, 1)[0] ?? null;
    }

    public function isPaused(string $job): bool
    {
        return isset($this->readPaused()[$job]);
    }

    public function setPaused(string $job, bool $paused): void
    {
        $this->withLock($this->directory . '/paused.lock', function () use ($job, $paused): void {
            $state = $this->readPaused();
            if ($paused) {
                $state[$job] ??= (new DateTimeImmutable())->format(DATE_RFC3339);
            } else {
                unset($state[$job]);
            }

            $this->writeAtomically($this->directory . '/paused.json', json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        });
    }

    private function append(JobRun $run): void
    {
        $path = $this->runsPath($run->job);
        $this->withLock($path . '.lock', function () use ($path, $run): void {
            $created = !is_file($path);
            if (file_put_contents($path, $this->encode($run) . "\n", FILE_APPEND) === false) {
                throw new RuntimeException(sprintf('Cannot write "%s".', $path));
            }

            if ($created) {
                SharedFiles::share($path);
            }

            $lines = $this->readLines($path);
            if (count($lines) > 2 * $this->keep) {
                $this->writeAtomically($path, implode("\n", array_slice($lines, -$this->keep)) . "\n");
            }
        });
    }

    private function runningRun(string $job): ?JobRun
    {
        $path = $this->runningPath($job);
        // Another process can finish the run and remove the marker between the check and the read.
        $json = is_file($path) ? @file_get_contents($path) : false;

        return $json === false ? null : $this->decode($json);
    }

    /**
     * @return array<string, string>
     */
    private function readPaused(): array
    {
        $path = $this->directory . '/paused.json';
        if (!is_file($path)) {
            return [];
        }

        try {
            $state = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($state) ? $state : [];
    }

    /**
     * @return list<string>
     */
    private function readLines(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        return array_values(array_filter(explode("\n", (string) file_get_contents($path)), static fn(string $line): bool => $line !== ''));
    }

    private function encode(JobRun $run): string
    {
        return json_encode($run->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private function decode(string $json): ?JobRun
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

            return is_array($data) ? JobRun::fromArray($data) : null;
        } catch (Exception|ValueError) {
            return null;
        }
    }

    private function runsPath(string $job): string
    {
        return $this->directory . '/runs/' . $job . '.jsonl';
    }

    private function runningPath(string $job): string
    {
        return $this->directory . '/running/' . $job . '.json';
    }

    private function writeAtomically(string $path, string $content): void
    {
        SharedFiles::ensureDirectory(dirname($path));
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, $content) === false || !@chmod($temporary, 0o666) || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException(sprintf('Cannot write "%s".', $path));
        }
    }

    /**
     * @param callable(): void $callback
     */
    private function withLock(string $lockPath, callable $callback): void
    {
        SharedFiles::ensureDirectory(dirname($lockPath));
        $created = !is_file($lockPath);
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Cannot open the lock file "%s". Is it owned by another user?', $lockPath));
        }

        if ($created) {
            SharedFiles::share($lockPath);
        }

        try {
            flock($handle, LOCK_EX);
            $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
