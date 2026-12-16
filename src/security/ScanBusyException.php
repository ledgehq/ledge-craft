<?php

declare(strict_types=1);

namespace ledgehq\craftledge\security;

use RuntimeException;

/**
 * Another request is already building the security report on this site.
 */
final class ScanBusyException extends RuntimeException
{
}
