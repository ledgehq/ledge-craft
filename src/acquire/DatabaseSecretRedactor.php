<?php

declare(strict_types=1);

namespace ledgehq\craftledge\acquire;

use craft\errors\ShellCommandException;
use Throwable;

/**
 * Keeps database credentials out of failure text that leaves the job: the
 * failed callback, the Craft log and the queue's error column. Craft's backup
 * error quotes the whole command line, which carries the password on
 * PostgreSQL and in any custom backupCommand using {password}, so a failed
 * command is described by its exit code and stderr only.
 */
class DatabaseSecretRedactor
{
    /** @var array<string, string> */
    private array $replacements = [];

    /**
     * @param array<string|null> $secrets replaced wherever they appear, as
     * given and in the single-quote-escaped form Craft puts on a command line
     */
    public function __construct(array $secrets)
    {
        foreach ($secrets as $secret) {
            if (!is_string($secret) || $secret === '') {
                continue;
            }

            $this->replacements[$secret] = SignedUrlRedactor::MARKER;
            $this->replacements[str_replace("'", "'\"'\"'", $secret)] = SignedUrlRedactor::MARKER;
        }
    }

    public function redact(string $text): string
    {
        return $this->replacements === [] ? $text : strtr($text, $this->replacements);
    }

    public function describe(Throwable $e): string
    {
        if (!$e instanceof ShellCommandException) {
            return $this->redact($e->getMessage());
        }

        $stderr = trim((string)$e->error);

        return $this->redact("command exited with code {$e->exitCode}" . ($stderr !== '' ? ": {$stderr}" : ''));
    }
}
