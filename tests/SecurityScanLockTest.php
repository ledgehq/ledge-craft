<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\security\ScanBusyException;
use ledgehq\craftledge\services\SecurityService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use yii\mutex\Mutex;

final class SecurityScanLockTest extends TestCase
{
    public function testTheScanRunsHoldingTheLockAndReleasesIt(): void
    {
        $mutex = $this->mutex();

        $result = SecurityService::withScanLock($mutex, function() use ($mutex): array {
            $this->assertSame([SecurityService::MUTEX_NAME], $mutex->held);

            return ['ok' => true];
        });

        $this->assertSame(['ok' => true], $result);
        $this->assertSame([[SecurityService::MUTEX_NAME, 0]], $mutex->acquired);
        $this->assertSame([], $mutex->held);
    }

    public function testContentionThrowsWithoutScanning(): void
    {
        $mutex = $this->mutex();
        $mutex->held = [SecurityService::MUTEX_NAME];
        $ran = false;

        try {
            SecurityService::withScanLock($mutex, function() use (&$ran): array {
                $ran = true;

                return [];
            });
            $this->fail('Expected ScanBusyException');
        } catch (ScanBusyException) {
            $this->assertFalse($ran);
            $this->assertSame([SecurityService::MUTEX_NAME], $mutex->held, 'the running scan keeps its lock');
        }
    }

    public function testABrokenLockFailsOpen(): void
    {
        $mutex = $this->mutex();
        $mutex->acquireFails = true;

        $this->assertSame(['ran' => true], SecurityService::withScanLock($mutex, fn(): array => ['ran' => true]));
    }

    public function testAFailedReleaseNeverReplacesTheReport(): void
    {
        $mutex = $this->mutex();
        $mutex->releaseFails = true;

        $this->assertSame(['ran' => true], SecurityService::withScanLock($mutex, fn(): array => ['ran' => true]));
    }

    public function testTheLockIsReleasedWhenTheScanThrows(): void
    {
        $mutex = $this->mutex();

        try {
            SecurityService::withScanLock($mutex, function(): array {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected the scan exception');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame([], $mutex->held);
    }

    /**
     * @return Mutex&object{held: string[], acquired: list<array{0: string, 1: int}>, acquireFails: bool, releaseFails: bool}
     */
    private function mutex(): Mutex
    {
        return new class(['autoRelease' => false]) extends Mutex {
            /** @var string[] */
            public array $held = [];

            /** @var list<array{0: string, 1: int}> */
            public array $acquired = [];

            public bool $acquireFails = false;

            public bool $releaseFails = false;

            protected function acquireLock($name, $timeout = 0): bool
            {
                if ($this->acquireFails) {
                    throw new RuntimeException('Too many connections');
                }

                $this->acquired[] = [$name, $timeout];

                if (in_array($name, $this->held, true)) {
                    return false;
                }

                $this->held[] = $name;

                return true;
            }

            protected function releaseLock($name): bool
            {
                if ($this->releaseFails) {
                    throw new RuntimeException('Gone away');
                }

                $this->held = array_values(array_diff($this->held, [$name]));

                return true;
            }
        };
    }
}
