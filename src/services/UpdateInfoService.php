<?php

declare(strict_types=1);

namespace ledgehq\craftledge\services;

use Craft;
use Throwable;
use yii\base\Component;

/**
 * Keeps Craft's cached update info fresh for the version checks.
 *
 * Craft caches what its API says about available updates for 24 hours and
 * only re-asks when someone opens the control panel, so a site nobody logs
 * into can report a release as ordinary long after its developer flagged
 * it critical. Health polls refresh it hourly instead, after the response
 * has gone out, so a slow or unreachable API never delays a poll.
 */
class UpdateInfoService extends Component
{
    /** Cache key holding when the update info was last refreshed. */
    public const REFRESHED_AT_KEY = 'ledge:update-info-refreshed-at';

    /** Cache key holding when the last refresh attempt failed. */
    public const FAILED_AT_KEY = 'ledge:update-info-failed-at';

    /** How old the update info may get before a poll refreshes it. */
    public const MAX_AGE_SECONDS = 3600;

    /** How long to wait after a failed refresh before trying again. */
    public const FAILURE_BACKOFF_SECONDS = 900;

    private const MUTEX_NAME = 'ledge-update-info-refresh';

    /**
     * Whether a refresh is due: the info is older than an hour (or was never
     * refreshed by Ledge) and no attempt failed in the last 15 minutes.
     */
    public function isStale(): bool
    {
        $cache = Craft::$app->getCache();
        $now = time();

        $failedAt = $cache->get(self::FAILED_AT_KEY);
        if (is_int($failedAt) && $now - $failedAt < self::FAILURE_BACKOFF_SECONDS) {
            return false;
        }

        $refreshedAt = $cache->get(self::REFRESHED_AT_KEY);

        return !is_int($refreshedAt) || $now - $refreshedAt >= self::MAX_AGE_SECONDS;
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
     * Ask Craft's API for update info and cache it the way Craft would.
     *
     * Only a non-empty answer replaces the cache: Craft's own refresh caches
     * an empty result for five minutes when the API fails, which would make
     * every pending update vanish from the site's report until it expires.
     * Concurrent polls don't stack up, as only one refresh runs at a time.
     */
    public function refresh(): bool
    {
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire(self::MUTEX_NAME)) {
            return false;
        }

        $cache = Craft::$app->getCache();

        try {
            // Another poll may have refreshed (or failed) while this one
            // waited its turn.
            if (!$this->isStale()) {
                return false;
            }

            $updateData = Craft::$app->getApi()->getUpdates();

            if (!is_array($updateData) || $updateData === []) {
                $cache->set(self::FAILED_AT_KEY, time(), self::FAILURE_BACKOFF_SECONDS);

                return false;
            }

            Craft::$app->getUpdates()->cacheUpdates($updateData);
            $this->markRefreshed();

            return true;
        } catch (Throwable $e) {
            Craft::warning('Ledge could not refresh update info: ' . $e->getMessage(), __METHOD__);
            $cache->set(self::FAILED_AT_KEY, time(), self::FAILURE_BACKOFF_SECONDS);

            return false;
        } finally {
            $mutex->release(self::MUTEX_NAME);
        }
    }
}
