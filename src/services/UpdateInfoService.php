<?php

declare(strict_types=1);

namespace ledgehq\craftledge\services;

use Craft;
use Throwable;
use WeakMap;
use yii\base\Component;

/**
 * Keeps Craft's cached update info fresh for the version checks.
 *
 * Craft caches what its API says about available updates for 24 hours and
 * only re-asks when someone opens the control panel, so a site nobody logs
 * into can report a release as ordinary long after its developer flagged
 * it critical. Health polls refresh it hourly instead, after the response
 * has gone out, so a slow or unreachable API never delays a poll. Ledge
 * can ask for a sooner refresh (see HealthController::REFRESH_HEADER), as
 * when another of its sites just reported a critical release; those come
 * at most every five minutes.
 */
class UpdateInfoService extends Component
{
    /** Cache key holding when the update info was last refreshed. */
    public const REFRESHED_AT_KEY = 'ledge:update-info-refreshed-at';

    /** Cache key holding when the last refresh attempt failed. */
    public const FAILED_AT_KEY = 'ledge:update-info-failed-at';

    /** How old the update info may get before a poll refreshes it. */
    public const MAX_AGE_SECONDS = 3600;

    /** How old the update info may get before a refresh Ledge asked for runs. */
    public const REQUESTED_MAX_AGE_SECONDS = 300;

    /** How long to wait after a failed refresh before trying again. */
    public const FAILURE_BACKOFF_SECONDS = 900;

    private const MUTEX_NAME = 'ledge-update-info-refresh';

    /**
     * What lookup() found, per application instance (one per request).
     *
     * @var WeakMap<object, array{updates: object, known: bool, fetched: ?bool}>|null
     */
    private static ?WeakMap $lookups = null;

    /**
     * Whether a refresh is due: the info is older than an hour (five minutes
     * when Ledge asked for a refresh), or was never refreshed by Ledge, and
     * no attempt failed in the last 15 minutes.
     */
    public function isStale(bool $requested = false): bool
    {
        $cache = Craft::$app->getCache();
        $now = time();

        $failedAt = $cache->get(self::FAILED_AT_KEY);
        if (is_int($failedAt) && $now - $failedAt < self::FAILURE_BACKOFF_SECONDS) {
            return false;
        }

        $refreshedAt = $cache->get(self::REFRESHED_AT_KEY);

        $maxAge = $requested ? self::REQUESTED_MAX_AGE_SECONDS : self::MAX_AGE_SECONDS;

        return !is_int($refreshedAt) || $now - $refreshedAt >= $maxAge;
    }

    /**
     * Craft's update info, and whether it is a real answer.
     *
     * When Craft's API can't be reached, its own lookup hands back an empty
     * answer (and caches it for five minutes) that reads exactly like
     * "nothing is pending". The version checks report that as
     * `updatesKnown: false`, so Ledge keeps what the last good poll knew
     * instead of dropping every pending update.
     *
     * The verdict comes from the data the answer is built from, never from
     * a later look at the cache: the cached array when Craft has one, and
     * otherwise the API call Craft would make, made here so its outcome is
     * seen first-hand (which also holds on a cache that keeps nothing).
     * Both version checks share one lookup per request.
     *
     * @return array{0: \craft\models\Updates, 1: bool} the update info, and whether it is known
     */
    public static function lookup(): array
    {
        $app = Craft::$app;
        self::$lookups ??= new WeakMap();

        if (isset(self::$lookups[$app])) {
            return [self::$lookups[$app]['updates'], self::$lookups[$app]['known']];
        }

        $updates = $app->getUpdates();
        $cache = $app->getCache();
        $cached = $cache->get($updates->cacheKey);
        $fetched = null;

        if ($cached === false) {
            try {
                $data = $app->getApi()->getUpdates();
            } catch (Throwable $e) {
                Craft::warning("Couldn't get updates: " . $e->getMessage(), __METHOD__);
                $data = [];
            }

            $model = $updates->cacheUpdates($data);
            $known = $fetched = $data !== [];
        } else {
            $model = $updates->getUpdates(false);

            // Craft builds that from its own read of the cache. A failed
            // refresh elsewhere can empty the cache between the two reads,
            // so an empty answer at either end leaves the info unknown.
            $known = $cached !== [] && $cache->get($updates->cacheKey) !== [];
        }

        self::$lookups[$app] = ['updates' => $model, 'known' => $known, 'fetched' => $fetched];

        return [$model, $known];
    }

    /**
     * How the lookup's own API call went this request: true when Craft's
     * API answered, false when it didn't, null when nothing was fetched
     * (the info was already cached, or no version check ran).
     */
    public static function fetchOutcome(): ?bool
    {
        $app = Craft::$app;

        return self::$lookups !== null && isset(self::$lookups[$app]) ? self::$lookups[$app]['fetched'] : null;
    }

    /**
     * Whether a refresh can run after the response has gone out: only where
     * PHP hands the response over first (php-fpm, FrankenPHP). Elsewhere a
     * refresh would make the poll wait on Craft's API, so none runs.
     */
    public static function canRefreshAfterResponse(): bool
    {
        return function_exists('fastcgi_finish_request');
    }

    /**
     * Record that the update info was just fetched, as when the version
     * checks found Craft's cache empty and fetched it themselves.
     */
    public function markRefreshed(): void
    {
        $cache = Craft::$app->getCache();
        $cache->set(self::REFRESHED_AT_KEY, time(), 0);
        $cache->delete(self::FAILED_AT_KEY);
    }

    /**
     * Record that Craft's API just failed to answer, so the next attempt
     * waits out the backoff instead of following straight behind.
     */
    public function markFailed(): void
    {
        Craft::$app->getCache()->set(self::FAILED_AT_KEY, time(), self::FAILURE_BACKOFF_SECONDS);
    }

    /**
     * Ask Craft's API for update info and cache it the way Craft would.
     *
     * Only a non-empty answer replaces the cache: Craft's own refresh caches
     * an empty result for five minutes when the API fails, which would make
     * every pending update vanish from the site's report until it expires.
     * Concurrent polls don't stack up, as only one refresh runs at a time.
     */
    public function refresh(bool $requested = false): bool
    {
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire(self::MUTEX_NAME)) {
            return false;
        }

        try {
            // Another poll may have refreshed (or failed) while this one
            // waited its turn.
            if (!$this->isStale($requested)) {
                return false;
            }

            $updateData = Craft::$app->getApi()->getUpdates();

            if (!is_array($updateData) || $updateData === []) {
                $this->markFailed();

                return false;
            }

            Craft::$app->getUpdates()->cacheUpdates($updateData);
            $this->markRefreshed();

            return true;
        } catch (Throwable $e) {
            Craft::warning('Ledge could not refresh update info: ' . $e->getMessage(), __METHOD__);
            $this->markFailed();

            return false;
        } finally {
            $mutex->release(self::MUTEX_NAME);
        }
    }
}
