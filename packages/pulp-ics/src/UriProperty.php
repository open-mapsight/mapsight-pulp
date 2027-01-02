<?php

declare(strict_types=1);

namespace OpenMapsight\pulpics;

use Sabre\VObject\Property\Uri;

/**
 * URI property written as is.
 *
 * sabre/vobject escapes commas in URI values for older vCard readers. RFC 5545 does not
 * escape URI values (section 3.3.13), so calendar clients would read "\," as part of
 * the address.
 */
final class UriProperty extends Uri
{
    public function getRawMimeDirValue(): string
    {
        return (string) (is_array($this->value) ? ($this->value[0] ?? '') : $this->value);
    }
}
