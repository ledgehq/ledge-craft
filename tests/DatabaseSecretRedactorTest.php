<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use craft\errors\ShellCommandException;
use ledgehq\craftledge\acquire\DatabaseSecretRedactor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseSecretRedactorTest extends TestCase
{
    private const PASSWORD = 's3cr3t-Pa55word';

    public function testAFailedCommandIsDescribedWithoutItsCommandLine(): void
    {
        $command = "PGPASSWORD='" . self::PASSWORD . "' pg_dump '--dbname'='craft' '--host'='db.internal' '--username'='craft'";
        $e = new ShellCommandException($command, 1, "pg_dump: error: server version mismatch\n");

        $this->assertStringContainsString(self::PASSWORD, $e->getMessage());
        $this->assertSame(
            'command exited with code 1: pg_dump: error: server version mismatch',
            (new DatabaseSecretRedactor([self::PASSWORD]))->describe($e),
        );
    }

    public function testAFailedCommandIsDescribedWithoutItsCommandLineWhenNoSecretIsKnown(): void
    {
        $e = new ShellCommandException("PGPASSWORD='" . self::PASSWORD . "' pg_dump", 127);

        $this->assertSame('command exited with code 127', (new DatabaseSecretRedactor([]))->describe($e));
    }

    public function testStderrThatEchoesThePasswordIsRedacted(): void
    {
        $e = new ShellCommandException('mysqldump', 2, 'mysqldump: unknown option --password=' . self::PASSWORD);

        $this->assertSame(
            'command exited with code 2: mysqldump: unknown option --password=[redacted]',
            (new DatabaseSecretRedactor([self::PASSWORD]))->describe($e),
        );
    }

    public function testOtherExceptionsKeepTheirMessageMinusSecrets(): void
    {
        $redactor = new DatabaseSecretRedactor([self::PASSWORD]);

        $this->assertSame(
            'could not connect with [redacted]',
            $redactor->describe(new RuntimeException('could not connect with ' . self::PASSWORD)),
        );
        $this->assertSame('disk full', $redactor->describe(new RuntimeException('disk full')));
    }

    public function testRedactsTheShellEscapedFormOfAPasswordWithAQuote(): void
    {
        $redactor = new DatabaseSecretRedactor(["pa'ss-word"]);

        $this->assertSame(
            "PGPASSWORD='[redacted]' pg_dump and [redacted]",
            $redactor->redact("PGPASSWORD='pa'\"'\"'ss-word' pg_dump and pa'ss-word"),
        );
    }

    public function testRedactsEverySecretAndIgnoresEmptyOnes(): void
    {
        $redactor = new DatabaseSecretRedactor([null, '', 'config-password', 'dsn-password']);

        $this->assertSame('[redacted] / [redacted] / kept', $redactor->redact('config-password / dsn-password / kept'));
    }
}
