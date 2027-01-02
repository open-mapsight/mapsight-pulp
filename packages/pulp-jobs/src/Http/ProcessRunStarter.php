<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Http;

use OpenMapsight\pulpjobs\Lock\SharedFiles;
use RuntimeException;
use Throwable;

/**
 * Starts `pulp:run <job> --manual` in a detached process (its own session where `setsid` exists) and returns
 * at once, so a web request does not wait for the run and the run outlives the request.
 *
 * The run records its own result. Output of the process itself, such as a PHP error before the run
 * starts, is appended to `$logFile`.
 */
final readonly class ProcessRunStarter implements RunStarter
{
    private const DETACH = '
        log="$1"; shift
        ( if command -v setsid >/dev/null 2>&1; then exec setsid "$@"; else exec "$@"; fi ) </dev/null >>"$log" 2>&1 &
    ';

    /**
     * @param list<string> $command The console command up to the job name, such as
     *                              `['php', 'vendor/bin/pulp-jobs', 'pulp:run']` or `['php', 'artisan', 'pulp:run']`.
     * @param ?array<string, string> $environment Added to the current environment.
     */
    public function __construct(
        private array $command,
        private ?string $workingDirectory = null,
        private ?array $environment = null,
        private string $logFile = '/dev/null',
    ) {}

    public function start(string $job, array $options = []): void
    {
        $command = [...$this->command, $job, '--quiet', '--manual'];
        foreach ($options as $key => $value) {
            $command[] = '--option=' . $key . '=' . $value;
        }

        $environment = null;
        if ($this->environment !== null) {
            $current = getenv();
            $environment = $this->environment + (is_array($current) ? $current : []);
        }

        // Pipes, not files: PHP opens file descriptors itself, and `/dev/null` is outside a typical
        // open_basedir. The detached run gets its own descriptors from the shell.
        $process = @proc_open(
            ['/bin/sh', '-c', self::DETACH, 'pulp-jobs', $this->writableLog(), ...$command],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->workingDirectory,
            $environment,
        );

        if (!is_resource($process)) {
            throw new RuntimeException(sprintf('Could not start a process for the job "%s".', $job));
        }

        fclose($pipes[0]);
        // The shell exits as soon as the run is in the background, closing both pipes.
        $error = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException(sprintf('Could not start a process for the job "%s"%s', $job, $error !== '' ? ': ' . $error : '.'));
        }
    }

    /**
     * The log file, or `/dev/null` when it cannot be written: the shell would not start the run
     * if the redirection failed.
     */
    private function writableLog(): string
    {
        if ($this->logFile === '/dev/null') {
            return $this->logFile;
        }

        try {
            SharedFiles::ensureDirectory(dirname($this->logFile));
        } catch (Throwable) {
            return '/dev/null';
        }

        if (!is_file($this->logFile) && @touch($this->logFile)) {
            SharedFiles::share($this->logFile);
        }

        if (is_file($this->logFile) && is_writable($this->logFile)) {
            return $this->logFile;
        }

        return '/dev/null';
    }
}
