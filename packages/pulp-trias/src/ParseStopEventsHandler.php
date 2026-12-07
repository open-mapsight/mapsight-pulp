<?php

declare(strict_types=1);

namespace OpenMapsight\pulptrias;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;

/**
 * Transform handler that parses incoming TRIAS StopEventResponse XML files
 * into decoded stop-event arrays.
 */
class ParseStopEventsHandler extends AbstractHandler
{
    public function onFile(File $file): void
    {
        $file->content = TriasResponseParser::parseStopEvents((string) $file->content);
        $this->pushFile($file);
    }
}
