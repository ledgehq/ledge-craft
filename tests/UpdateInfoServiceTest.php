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

    /** @var array{api: mixed, apiCalls: int, cached: array<int, array<mixed>>, mutexFree: bool, released: int, onCraftRead: ?\Closure} */
    private array $state;

    protected function setUp(): void
    {
        $this->previousApp = Craft::$app;
        $this->cache = new ArrayCache();
        $this->state = ['api' => ['cms' => ['releases' => []]], 'apiCalls' => 0, 'cached' => [], 'mutexFree' => true, 'released' => 0, 'onCraftRead' => null];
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

    public function testARequestedRefreshIsDueAfterFiveMinutes(): void
    {
        $service = new UpdateInfoService();

        $this->cache->set(UpdateInfoService::REFRESHED_AT_KEY, time() - 60);
        $this->assertFalse($service->isStale(true));

        $this->cache->set(UpdateInfoService::REFRESHED_AT_KEY, time() - UpdateInfoService::REQUESTED_MAX_AGE_SECONDS);
        $this->assertTrue($service->isStale(true));
        $this->assertFalse($service->isStale());
    }

    public function testARequestedRefreshStillWaitsOutAFailure(): void
    {
        $this->cache->set(UpdateInfoService::REFRESHED_AT_KEY, time() - 3000);
        $this->cache->set(UpdateInfoService::FAILED_AT_KEY, time() - 60);

        $this->assertFalse((new UpdateInfoService())->isStale(true));
        $this->assertFalse((new UpdateInfoService())->refresh(true));
        $this->assertSame([], $this->state['cached']);
    }

    public function testARequestedRefreshFetchesInfoUnderAnHourOld(): void
    {
        $this->cache->set(UpdateInfoService::REFRESHED_AT_KEY, time() - 600);

        $this->assertFalse((new UpdateInfoService())->refresh());
        $this->assertTrue((new UpdateInfoService())->refresh(true));

        $this->assertSame([['cms' => ['releases' => []]]], $this->state['cached']);
        $this->assertSame(1, $this->state['apiCalls']);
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

    public function testACachedAnswerIsKnownWithoutAskingTheApi(): void
    {
        $this->cache->set('updates', ['cms' => ['releases' => []]]);

        [$updates, $known] = UpdateInfoService::lookup();

        $this->assertTrue($known);
        $this->assertSame(['cms' => ['releases' => []]], $updates->data);
        $this->assertSame(0, $this->state['apiCalls']);
        $this->assertNull(UpdateInfoService::fetchOutcome());
    }

    public function testACachedEmptyAnswerIsUnknown(): void
    {
        // What Craft caches for five minutes when its API can't be reached.
        $this->cache->set('updates', []);

        [, $known] = UpdateInfoService::lookup();

        $this->assertFalse($known);
        $this->assertSame(0, $this->state['apiCalls']);
        $this->assertNull(UpdateInfoService::fetchOutcome());
    }

    public function testNothingCachedAsksTheApiAndKnowsItsAnswer(): void
    {
        [$updates, $known] = UpdateInfoService::lookup();

        $this->assertTrue($known);
        $this->assertSame(['cms' => ['releases' => []]], $updates->data);
        $this->assertSame([['cms' => ['releases' => []]]], $this->state['cached']);
        $this->assertTrue(UpdateInfoService::fetchOutcome());
    }

    public function testNothingCachedAndAFailingApiIsUnknown(): void
    {
        $this->state['api'] = new RuntimeException('Connection timed out');

        [$updates, $known] = UpdateInfoService::lookup();

        $this->assertFalse($known);
        $this->assertSame([], $updates->data);
        // Cached the way Craft caches a failed lookup.
        $this->assertSame([[]], $this->state['cached']);
        $this->assertFalse(UpdateInfoService::fetchOutcome());
    }

    public function testNothingCachedAndAnEmptyApiAnswerIsUnknown(): void
    {
        $this->state['api'] = [];

        $this->assertFalse(UpdateInfoService::lookup()[1]);
        $this->assertFalse(UpdateInfoService::fetchOutcome());
    }

    public function testACacheEmptiedWhileCraftReadItIsUnknown(): void
    {
        // A failed refresh elsewhere replaces good info with the empty
        // answer between this lookup's read and Craft's own.
        $this->cache->set('updates', ['cms' => ['releases' => []]]);
        $this->state['onCraftRead'] = fn() => $this->cache->set('updates', []);

        [$updates, $known] = UpdateInfoService::lookup();

        $this->assertSame([], $updates->data);
        $this->assertFalse($known);
    }

    public function testOneLookupServesTheWholeRequest(): void
    {
        // This cache keeps nothing Craft writes (the fake only records it),
        // so a second lookup could only repeat the API call.
        $first = UpdateInfoService::lookup();
        $second = UpdateInfoService::lookup();

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->state['apiCalls']);
    }

    public function testNoLookupMeansNoFetchOutcome(): void
    {
        $this->assertNull(UpdateInfoService::fetchOutcome());
    }

    public function testMarkFailedStartsTheBackoff(): void
    {
        (new UpdateInfoService())->markFailed();

        $this->assertIsInt($this->cache->get(UpdateInfoService::FAILED_AT_KEY));
        $this->assertFalse((new UpdateInfoService())->isStale());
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
                        $this->state['apiCalls']++;

                        if ($this->state['api'] instanceof RuntimeException) {
                            throw $this->state['api'];
                        }

                        return $this->state['api'];
                    }
                };
            }

            public function getUpdates(): object
            {
                return new class($this->cache, $this->state) {
                    public string $cacheKey = 'updates';

                    /** @param array<string, mixed> $state */
                    public function __construct(private ArrayCache $cache, private array &$state)
                    {
                    }

                    /** Craft's own read of its cache, as getUpdates(false) does on a hit. */
                    public function getUpdates(bool $refresh): object
                    {
                        if ($this->state['onCraftRead'] !== null) {
                            ($this->state['onCraftRead'])();
                        }

                        return (object) ['data' => $this->cache->get($this->cacheKey)];
                    }

                    public function cacheUpdates(array $updateData): object
                    {
                        $this->state['cached'][] = $updateData;

                        return (object) ['data' => $updateData];
                    }
                };
            }
        };
    }
}
