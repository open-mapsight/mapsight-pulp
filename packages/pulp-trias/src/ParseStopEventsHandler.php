<?php

declare(strict_types=1);

namespace OpenMapsight\pulptrias;

use OpenMapsight\pulp\AbstractHandler;
use OpenMapsight\pulp\File;
use RuntimeException;

/**
 * Transform handler that parses incoming TRIAS StopEventResponse XML files
 * into lists of stop-event records.
 */
class ParseStopEventsHandler extends AbstractHandler
{
    protected function getConstructorParamDefs(): array
    {
        return ['options'];
    }

    public function onFile(File $file): void
    {
        $options = is_array($this->cp->options) ? $this->cp->options : [];
        $xml = (string) $file->content;

        if ((bool) ($options['throwOnErrorMessage'] ?? true)) {
            $error = TriasResponseParser::parseErrorMessage($xml);
            if ($error !== null) {
                throw new RuntimeException('TRIAS error in "' . $file->fileName . '": ' . $error);
            }
        }

        $file->content = TriasResponseParser::parseStopEvents($xml);
        $this->pushFile($file);
    }
}
