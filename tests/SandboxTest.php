<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\variables\LedgeVariable;
use PHPUnit\Framework\TestCase;

final class SandboxTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('LEDGE_SANDBOX');
        unset($_SERVER['LEDGE_SANDBOX'], $_ENV['LEDGE_SANDBOX']);
    }

    public function testNotASandboxWithoutTheFlag(): void
    {
        self::assertFalse(Ledge::isSandbox());
        self::assertFalse((new LedgeVariable())->isSandbox());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function flags(): array
    {
        return [
            'true' => ['true', true],
            'one' => ['1', true],
            'false' => ['false', false],
            'zero' => ['0', false],
            'empty' => ['', false],
        ];
    }

    /**
     * @dataProvider flags
     */
    public function testTheRunnersFlagIsRead(string $value, bool $expected): void
    {
        putenv("LEDGE_SANDBOX={$value}");

        self::assertSame($expected, Ledge::isSandbox());
        self::assertSame($expected, (new LedgeVariable())->isSandbox());
    }
}
