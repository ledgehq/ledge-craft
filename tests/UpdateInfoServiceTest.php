<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use Craft;
use ledgehq\craftledge\services\UpdateInfoService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use yii\caching\ArrayCache;

final class UpdateInfoServiceTest extends TestCase
{
    private mixed $previousApp = null;

    private ArrayCache $cache;

    /** @var array{api: mixed, cached: array<int, array<mixed>>, mutexFree: bool, released: int} */
    private array $state;

    protected function setUp(): void
    {
        $this->previousApp = Craft::$app;
        $this->cache = new ArrayCache();
        $this->state = ['api' => ['cms' => ['releases' => []]], 'cached' => [], 'mutexFree' => true, 'released' => 0];
        $this->configureApp();
    }

    protected function tearDown(): void
    {
        Craft::$app = $this->previousApp;
    }

    public function testNeverRefreshedIsStale(): void
    {
        $this->assertTrue((new UpdateInfoService())->isStale());
    }

    public function testFreshWithinTheHourAndStaleAfter(): void
    {
        $service = new UpdateInfoService();

        $this->cache->set(UpdateInfoService::REFRESHED_AT_KEY, time() - 60);
        $this->assertFalse($service->isStale());

        $this->cache->set(UpdateInfoService::REFRESHED_AT_KEY, time() - UpdateInfoService::MAX_AGE_SECONDS);
        $this->assertTrue($service->isStale());
    }

    public function testRecentFailureBacksOff(): void
    {
        $this->cache->set(UpdateInfoService::FAILED_AT_KEY, time() - 60);

        $this->assertFalse((new UpdateInfoService())->isStale());
    }

    public function testRefreshCachesTheApiAnswer(): void
    {
        $this->cache->set(UpdateInfoService::FAILED_AT_KEY, time() - 3000);

        $this->assertTrue((new UpdateInfoService())->refresh());

        $this->assertSame([['cms' => ['releases' => []]]], $this->state['cached']);
        $this->assertIsInt($this->cache->get(UpdateInfoService::REFRESHED_AT_KEY));
        $this->assertFalse($this->cache->get(UpdateInfoService::FAILED_AT_KEY));
        $this->assertSame(1, $this->state['released']);
    }

    public function testEmptyAnswerKeepsTheCacheAndBacksOff(): void
    {
        $this->state['api'] = [];

        $this->assertFalse((new UpdateInfoService())->refresh());

        $this->assertSame([], $this->state['cached']);
        $this->assertIsInt($this->cache->get(UpdateInfoService::FAILED_AT_KEY));
        $this->assertFalse((new UpdateInfoService())->isStale());
    }

    public function testApiFailureKeepsTheCacheAndBacksOff(): void
    {
        $this->state['api'] = new RuntimeException('Connection timed out');

        $this->assertFalse((new UpdateInfoService())->refresh());

        $this->assertSame([], $this->state['cached']);
        $this->assertIsInt($this->cache->get(UpdateInfoService::FAILED_AT_KEY));
        $this->assertSame(1, $this->state['released']);
    }

    public function testARefreshThatLandedWhileWaitingIsNotRepeated(): void
    {
        $this->cache->set(UpdateInfoService::REFRESHED_AT_KEY, time() - 5);

        $this->assertFalse((new UpdateInfoService())->refresh());

        $this->assertSame([], $this->state['cached']);
        $this->assertSame(1, $this->state['released']);
    }

    public function testMarkRefreshedClearsAFailure(): void
    {
        $this->cache->set(UpdateInfoService::FAILED_AT_KEY, time() - 60);

        (new UpdateInfoService())->markRefreshed();

        $this->assertFalse($this->cache->get(UpdateInfoService::FAILED_AT_KEY));
        $this->assertFalse((new UpdateInfoService())->isStale());
    }

    public function testAnotherRefreshInFlightIsLeftAlone(): void
    {
        $this->state['mutexFree'] = false;

        $this->assertFalse((new UpdateInfoService())->refresh());

        $this->assertSame([], $this->state['cached']);
        $this->assertSame(0, $this->state['released']);
    }

    private function configureApp(): void
    {
        $state = &$this->state;

        Craft::$app = new class($this->cache, $state) {
            /** @param array<string, mixed> $state */
            public function __construct(private readonly ArrayCache $cache, private array &$state)
            {
            }

            public function getCache(): ArrayCache
            {
                return $this->cache;
            }

            public function getMutex(): object
            {
                return new class($this->state) {
                    /** @param array<string, mixed> $state */
                    public function __construct(private array &$state)
                    {
                    }

                    public function acquire(string $name): bool
                    {
                        return $this->state['mutexFree'];
                    }

                    public function release(string $name): void
                    {
                        $this->state['released']++;
                    }
                };
            }

            public function getApi(): object
            {
                return new class($this->state) {
                    /** @param array<string, mixed> $state */
                    public function __construct(private array &$state)
                    {
                    }

                    public function getUpdates(): mixed
                    {
                        if ($this->state['api'] instanceof RuntimeException) {
                            throw $this->state['api'];
                        }

                        return $this->state['api'];
                    }
                };
            }

            public function getUpdates(): object
            {
                return new class($this->state) {
                    /** @param array<string, mixed> $state */
                    public function __construct(private array &$state)
                    {
                    }

                    public function cacheUpdates(array $updateData): void
                    {
                        $this->state['cached'][] = $updateData;
                    }
                };
            }
        };
    }
}
