<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use OpenMapsight\pulpjobs\Exception\JobFailed;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs a PHP script in its own process.
 *
 * The working directory is the script's directory, so relative `require`s keep working. Standard
 * output is logged as info and standard error as warnings, line by line. A non-zero exit code
 * fails the run. The script gets `PULP_JOB` and `PULP_JOB_RUN` in its environment.
 */
final readonly class ScriptJob implements Job
{
    /**
     * @param list<string> $arguments
     * @param ?int $timeout Seconds.
     */
    public function __construct(
        private string $path,
        private array $arguments = [],
        private string $phpBinary = PHP_BINARY,
        private ?int $timeout = null,
    ) {}

    public function run(JobContext $context): void
    {
        if (!is_file($this->path)) {
            throw new JobFailed(sprintf('The script "%s" does not exist.', $this->path));
        }

        $process = new Process(
            [$this->phpBinary, $this->path, ...$this->arguments],
            dirname($this->path),
            ['PULP_JOB' => $context->job, 'PULP_JOB_RUN' => $context->runId],
            null,
            $this->timeout === null ? null : (float) $this->timeout,
        );

        $pending = [Process::OUT => '', Process::ERR => ''];
        $emit = static function (string $type, string $line) use ($context): void {
            if (trim($line) === '') {
                return;
            }

            $type === Process::ERR ? $context->logger->warning(rtrim($line)) : $context->logger->info(rtrim($line));
        };

        try {
            $process->run(static function (string $type, string $buffer) use (&$pending, $emit): void {
                $lines = explode("\n", $pending[$type] . $buffer);
                $pending[$type] = array_pop($lines);
                foreach ($lines as $line) {
                    $emit($type, $line);
                }
            });
        } catch (ProcessTimedOutException) {
            throw new JobFailed(sprintf('The script "%s" was stopped after %d s.', basename($this->path), (int) $this->timeout));
        } finally {
            foreach ($pending as $type => $line) {
                $emit($type, $line);
            }
        }

        if (!$process->isSuccessful()) {
            throw new JobFailed(sprintf('The script "%s" exited with code %d.', basename($this->path), (int) $process->getExitCode()));
        }
    }
}
