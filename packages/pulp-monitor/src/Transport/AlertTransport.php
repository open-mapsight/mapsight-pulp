<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Transport;

use OpenMapsight\pulpmonitor\Alert;

/**
 * Delivers an alert. Throw when it could not be delivered; the monitor then tries again on its next
 * run.
 */
interface AlertTransport
{
    public function send(Alert $alert): void;
}
