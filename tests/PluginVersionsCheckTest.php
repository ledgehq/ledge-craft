<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use Craft;
use ledgehq\craftledge\checks\PluginVersionsCheck;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PluginVersionsCheckTest extends TestCase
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
        $this->configureApp(
            ['hyper' => $this->plugin('Hyper', '1.2.0')],
            ['hyper' => $this->update('expired', '1.3.0')],
        );

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertSame('expired', $meta['installed']['hyper']['updateStatus']);
        $this->assertSame('expired', $meta['outdated']['hyper']['updateStatus']);
    }

    public function testReleasesWithoutNotesAreStillReported(): void
    {
        $update = $this->update('eligible', '4.2.0');
        $update->releases = [
            (object) ['version' => '4.2.0', 'date' => new \DateTime('2026-11-29'), 'critical' => true, 'notes' => null],
            (object) ['version' => '4.1.1', 'date' => null, 'critical' => false, 'notes' => '<p>Fixed a bug.</p>'],
        ];

        $this->configureApp(['formie' => $this->plugin('Formie', '4.1.0')], ['formie' => $update]);

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertSame([
            ['version' => '4.2.0', 'date' => '2026-11-29', 'critical' => true, 'notes' => null],
            ['version' => '4.1.1', 'date' => null, 'critical' => false, 'notes' => '<p>Fixed a bug.</p>'],
        ], $meta['installed']['formie']['notes']);
    }

    public function testEligibleUpdateStatus(): void
    {
        $this->configureApp(
            ['formie' => $this->plugin('Formie', '2.0.0')],
            ['formie' => $this->update('eligible', '2.1.0')],
        );

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertSame('eligible', $meta['installed']['formie']['updateStatus']);
        $this->assertSame('eligible', $meta['outdated']['formie']['updateStatus']);
    }

    public function testUpdatesFetchThrowing(): void
    {
        $this->configureApp(['formie' => $this->plugin('Formie', '2.0.0')], null);

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertNull($meta['installed']['formie']['updateStatus']);
        $this->assertFalse($meta['installed']['formie']['hasUpdate']);
    }

    public function testPluginWithoutUpdateEntry(): void
    {
        $this->configureApp(['formie' => $this->plugin('Formie', '2.0.0')], []);

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertNull($meta['installed']['formie']['updateStatus']);
    }

    public function testNonStringStatusIsNormalizedToNull(): void
    {
        $update = $this->update('eligible', '2.1.0');
        $update->status = 123;

        $this->configureApp(['formie' => $this->plugin('Formie', '2.0.0')], ['formie' => $update]);

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertNull($meta['installed']['formie']['updateStatus']);
    }

    private function plugin(string $name, string $version): object
    {
        return new class($name, $version) {
            public function __construct(
                public string $name,
                private readonly string $version,
            ) {
            }

            public function getVersion(): string
            {
                return $this->version;
            }
        };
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

    public function testUpdatesAreKnownWhenCraftAnswered(): void
    {
        $this->configureApp(
            ['hyper' => $this->plugin('Hyper', '1.2.0')],
            ['hyper' => $this->update('eligible', '1.3.0')],
            ['cms' => ['releases' => []]],
        );

        $this->assertTrue((new PluginVersionsCheck())->run()->meta['updatesKnown']);
    }

    public function testUpdatesAreUnknownWhenCraftCachedAnEmptyAnswer(): void
    {
        // Craft's API was unreachable: its lookup returns no plugins at all
        // and caches that empty answer, which reads like "nothing pending".
        $this->configureApp(['hyper' => $this->plugin('Hyper', '1.2.0')], [], []);

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertFalse($meta['updatesKnown']);
        $this->assertFalse($meta['installed']['hyper']['hasUpdate']);
        $this->assertSame('1.2.0', $meta['installed']['hyper']['version']);
    }

    public function testUpdatesAreUnknownWhenTheLookupThrows(): void
    {
        $this->configureApp(['hyper' => $this->plugin('Hyper', '1.2.0')], null);

        $this->assertFalse((new PluginVersionsCheck())->run()->meta['updatesKnown']);
    }

    public function testNothingCachedAndAnAnswerFromTheApiIsKnown(): void
    {
        $this->configureApp(
            ['hyper' => $this->plugin('Hyper', '1.2.0')],
            ['hyper' => $this->update('eligible', '1.3.0')],
            false,
            ['cms' => ['releases' => []]],
        );

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertTrue($meta['updatesKnown']);
        $this->assertSame('1.3.0', $meta['installed']['hyper']['latestVersion']);
    }

    public function testNothingCachedAndAFailingApiIsUnknown(): void
    {
        // Craft's API fails on the spot: no plugin has an update entry, and
        // that must not read as every plugin being up to date.
        $this->configureApp(['hyper' => $this->plugin('Hyper', '1.2.0')], [], false, new RuntimeException('Connection timed out'));

        $meta = (new PluginVersionsCheck())->run()->meta;

        $this->assertFalse($meta['updatesKnown']);
        $this->assertFalse($meta['installed']['hyper']['hasUpdate']);
    }

    /**
     * @param mixed $cached what Craft's cache holds for its update info: `false` for nothing, `[]` for the empty answer it caches when its API can't be reached
     * @param mixed $api what Craft's API answers when nothing is cached: the update data, or the exception it throws
     */
    private function configureApp(array $plugins, ?array $pluginUpdates, mixed $cached = ['cms' => ['releases' => []]], mixed $api = []): void
    {
        $pluginsService = new class($plugins) {
            public function __construct(private readonly array $plugins)
            {
            }

            public function getAllPlugins(): array
            {
                return $this->plugins;
            }
        };

        $updatesService = new class($pluginUpdates) {
            public string $cacheKey = 'updates';

            public function __construct(private readonly ?array $pluginUpdates)
            {
            }

            public function getUpdates(bool $forceRefresh): object
            {
                if ($this->pluginUpdates === null) {
                    throw new RuntimeException('Updates unavailable');
                }

                return new class($this->pluginUpdates) {
                    public function __construct(public array $plugins)
                    {
                    }
                };
            }

            public function cacheUpdates(array $updateData): object
            {
                return $this->getUpdates(false);
            }
        };

        Craft::$app = new class($pluginsService, $updatesService, $cached, $api) {
            public function __construct(
                private readonly object $plugins,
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

            public function getPlugins(): object
            {
                return $this->plugins;
            }

            public function getUpdates(): object
            {
                return $this->updates;
            }
        };
    }
}
