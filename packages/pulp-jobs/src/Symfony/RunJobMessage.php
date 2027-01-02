<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Symfony;

/**
 * Asks Symfony Messenger to run a job. `JobScheduleProvider` sends it on schedule; send it yourself
 * to run a job from a controller or another handler.
 */
final readonly class RunJobMessage
{
    /**
     * @param array<string, string> $options
     */
    public function __construct(
        public string $job,
        public bool $scheduled = false,
        public array $options = [],
    ) {}
}
