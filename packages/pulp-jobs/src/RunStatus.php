<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

enum RunStatus: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
