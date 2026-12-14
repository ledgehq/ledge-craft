<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\mail\Ulid;
use PHPUnit\Framework\TestCase;

final class UlidTest extends TestCase
{
    public function testItIsATwentySixCharacterCrockfordUlid(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $ulid = Ulid::generate();
            self::assertMatchesRegularExpression('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/', $ulid);
            self::assertTrue(Ulid::isValid($ulid));
        }
    }

    public function testTheFirstTenCharactersEncodeTheMilliseconds(): void
    {
        $time = 1765708800.123;
        $ulid = Ulid::generate($time);

        $milliseconds = 0;
        foreach (str_split(substr($ulid, 0, 10)) as $character) {
            $milliseconds = $milliseconds * 32 + strpos('0123456789ABCDEFGHJKMNPQRSTVWXYZ', $character);
        }

        self::assertSame(1765708800123, $milliseconds);
        self::assertStringStartsWith(substr($ulid, 0, 10), Ulid::generate($time));
    }

    public function testIdsAreUniqueWithinTheSameMillisecond(): void
    {
        $ids = [];
        for ($i = 0; $i < 1000; $i++) {
            $ids[] = Ulid::generate(1765708800.0);
        }

        self::assertCount(1000, array_unique($ids));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIds(): array
    {
        return [
            'too short' => ['01J0000000000000000000000'],
            'lowercase' => ['01j00000000000000000000000'],
            'excluded letter' => ['01I00000000000000000000000'],
            'past the 48-bit time' => ['81J00000000000000000000000'],
            'path traversal' => ['../../../../etc/passwd00000'],
            'trailing newline' => ["01J00000000000000000000000\n"],
        ];
    }

    /**
     * @dataProvider invalidIds
     */
    public function testInvalidIdsAreRejected(string $id): void
    {
        self::assertFalse(Ulid::isValid($id));
    }
}
