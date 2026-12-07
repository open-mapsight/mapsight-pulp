<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor;

enum AlertKind: string
{
    case Outage = 'outage';
    case Recovery = 'recovery';
}
