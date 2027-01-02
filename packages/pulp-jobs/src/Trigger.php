<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

/**
 * What started a run.
 *
 * Only scheduled runs honour `enabled: false`, pause and the randomized delay. A person who starts
 * a job by hand or from the command line gets it run right away.
 */
enum Trigger: string
{
    case Schedule = 'schedule';
    case Manual = 'manual';
    case Cli = 'cli';
}
