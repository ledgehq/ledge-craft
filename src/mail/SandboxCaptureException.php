<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

use RuntimeException;

/**
 * Thrown from a mailer event when Ledge can't put its capture transport in
 * place, so the send aborts with an error instead of going out through the
 * site's own transport. Its message names no address or subject.
 */
final class SandboxCaptureException extends RuntimeException
{
}
