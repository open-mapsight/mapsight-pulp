<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Exception;

use RuntimeException;

/**
 * Thrown by jobs that ran a script or console command which reported failure.
 */
final class JobFailed extends RuntimeException {}
