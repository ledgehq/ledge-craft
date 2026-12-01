<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use Craft;
use ledgehq\craftledge\checks\CraftVersionCheck;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CraftVersionCheckTest extends TestCase
{
    private mixed $previousApp = null;

    protected function setUp(): void
    {
        $this->previousApp = Craft::$app;
    }

    protected function tearDown(): void
    {
        Craft::$app = $this->previousApp;
    }

    public function testExpiredUpdateStatus(): void
    {
        $this->configureApp($this->update('expired', '5.5.0'));

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertSame('expired', $meta['updateStatus']);
        $this->assertSame('5.5.0', $meta['latest']);
    }

    public function testEligibleUpdateStatus(): void
    {
        $this->configureApp($this->update('eligible', '5.5.0'));

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertSame('eligible', $meta['updateStatus']);
    }

    public function testUpdatesFetchThrowing(): void
    {
        $this->configureApp(null);

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertNull($meta['updateStatus']);
        $this->assertFalse($meta['hasUpdate']);
        $this->assertSame('5.4.0', $meta['current']);
        $this->assertFalse($meta['updatesKnown']);
    }

    public function testUpdatesAreKnownWhenCraftAnswered(): void
    {
        $this->configureApp($this->update('eligible', '5.5.0'), ['cms' => ['releases' => []]]);

        $this->assertTrue((new CraftVersionCheck())->run()->meta['updatesKnown']);
    }

    public function testUpdatesAreUnknownWhenCraftCachedAnEmptyAnswer(): void
    {
        // Craft's API was unreachable: its lookup caches an empty answer,
        // which reads like "nothing pending".
        $nothingPending = new class() {
            public mixed $status = 'eligible';

            public array $releases = [];

            public function getHasReleases(): bool
            {
                return false;
            }
        };

        $this->configureApp($nothingPending, []);

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertFalse($meta['updatesKnown']);
        $this->assertFalse($meta['hasUpdate']);
        $this->assertSame('5.4.0', $meta['current']);
    }

    public function testNothingCachedAndAnAnswerFromTheApiIsKnown(): void
    {
        $this->configureApp($this->update('eligible', '5.5.0'), false, ['cms' => ['releases' => []]]);

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertTrue($meta['updatesKnown']);
        $this->assertSame('5.5.0', $meta['latest']);
    }

    public function testNothingCachedAndAFailingApiIsUnknown(): void
    {
        $nothingPending = new class() {
            public mixed $status = 'eligible';

            public array $releases = [];

            public function getHasReleases(): bool
            {
                return false;
            }
        };

        $this->configureApp($nothingPending, false, new RuntimeException('Connection timed out'));

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertFalse($meta['updatesKnown']);
        $this->assertFalse($meta['hasUpdate']);
    }

    public function testReleasesWithoutNotesAreStillReported(): void
    {
        $update = $this->update('eligible', '5.5.1');
        $update->releases = [
            (object) ['version' => '5.5.1', 'date' => null, 'critical' => true, 'notes' => ''],
            (object) ['version' => '5.5.0', 'date' => new \DateTime('2026-11-29'), 'critical' => false, 'notes' => '<p>Fixed a bug.</p>'],
        ];

        $this->configureApp($update);

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertSame([
            ['version' => '5.5.1', 'date' => null, 'critical' => true, 'notes' => null],
            ['version' => '5.5.0', 'date' => '2026-11-29', 'critical' => false, 'notes' => '<p>Fixed a bug.</p>'],
        ], $meta['notes']);
    }

    public function testNonStringStatusIsNormalizedToNull(): void
    {
        $update = $this->update('eligible', '5.5.0');
        $update->status = 123;

        $this->configureApp($update);

        $meta = (new CraftVersionCheck())->run()->meta;

        $this->assertNull($meta['updateStatus']);
    }

    private function update(string $status, string $latestVersion): object
    {
        return new class($status, $latestVersion) {
            public array $releases = [];

            public function __construct(
                public mixed $status,
                private readonly string $latestVersion,
            ) {
            }

            public function getHasReleases(): bool
            {
                return true;
            }

            public function getLatest(): object
            {
                return new class($this->latestVersion) {
                    public ?string $notes = null;

                    public function __construct(public string $version)
                    {
                    }
                };
            }

            public function getHasCritical(): bool
            {
                return false;
            }
        };
    }

    /**
     * @param mixed $cached what Craft's cache holds for its update info: `false` for nothing, `[]` for the empty answer it caches when its API can't be reached
     * @param mixed $api what Craft's API answers when nothing is cached: the update data, or the exception it throws
     */
    private function configureApp(?object $cmsUpdate, mixed $cached = ['cms' => ['releases' => []]], mixed $api = []): void
    {
        $updatesService = new class($cmsUpdate) {
            public string $cacheKey = 'updates';

            public function __construct(private readonly ?object $cmsUpdate)
            {
            }

            public function getUpdates(bool $forceRefresh): object
            {
                if ($this->cmsUpdate === null) {
                    throw new RuntimeException('Updates unavailable');
                }

                return new class($this->cmsUpdate) {
                    public function __construct(public object $cms)
                    {
                    }
                };
            }

            public function cacheUpdates(array $updateData): object
            {
                return $this->getUpdates(false);
            }
        };

        Craft::$app = new class($updatesService, $cached, $api) {
            public function __construct(
                private readonly object $updates,
                private readonly mixed $cached,
                private readonly mixed $api,
            ) {
            }

            public function getApi(): object
            {
                return new class($this->api) {
                    public function __construct(private readonly mixed $api)
                    {
                    }

                    public function getUpdates(): mixed
                    {
                        if ($this->api instanceof RuntimeException) {
                            throw $this->api;
                        }

                        return $this->api;
                    }
                };
            }

            public function getCache(): object
            {
                return new class($this->cached) {
                    public function __construct(private readonly mixed $cached)
                    {
                    }

                    public function get(string $key): mixed
                    {
                        return $key === 'updates' ? $this->cached : false;
                    }
                };
            }

            public function getVersion(): string
            {
                return '5.4.0';
            }

            public function getEdition(): int
            {
                return 0;
            }

            public function getUpdates(): object
            {
                return $this->updates;
            }
        };
    }
}
