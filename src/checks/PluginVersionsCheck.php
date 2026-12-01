<?php

declare(strict_types=1);

namespace ledgehq\craftledge\checks;

use Craft;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\services\UpdateInfoService;
use Throwable;

class PluginVersionsCheck implements CheckInterface
{
    public function getName(): string
    {
        return 'plugins';
    }

    public function run(): ?CheckResult
    {
        try {
            return $this->collect();
        } catch (Throwable $e) {
            Craft::error('Ledge plugins check failed: ' . $e->getMessage(), __METHOD__);
            return CheckResult::degraded($this->getName(), [], 'Check unavailable');
        }
    }

    private function collect(): CheckResult
    {
        $plugins = Craft::$app->getPlugins()->getAllPlugins();

        try {
            [$updates, $updatesKnown] = UpdateInfoService::lookup();
        } catch (Throwable) {
            $updates = null;
            $updatesKnown = false;
        }

        $pluginData = [];
        $outdated = [];
        $hasCritical = false;

        foreach ($plugins as $handle => $plugin) {
            $hasUpdate = false;
            $latestVersion = null;
            $isCritical = false;
            $notes = null;
            $updateStatus = null;

            if ($updates !== null && isset($updates->plugins[$handle])) {
                $pluginUpdates = $updates->plugins[$handle];
                $status = $pluginUpdates->status ?? null;
                $updateStatus = is_string($status) ? $status : null;
                $hasUpdate = $pluginUpdates->getHasReleases();

                if ($hasUpdate) {
                    $latest = $pluginUpdates->getLatest();
                    if ($latest) {
                        $latestVersion = $latest->version;
                        $isCritical = $pluginUpdates->getHasCritical();
                        $notes = $this->buildReleaseNotes($pluginUpdates->releases);

                        if ($isCritical) {
                            $hasCritical = true;
                        }

                        $outdated[$handle] = [
                            'name' => $plugin->name,
                            'current' => $plugin->getVersion(),
                            'latest' => $latestVersion,
                            'isCritical' => $isCritical,
                            'notes' => $notes,
                            'updateStatus' => $updateStatus,
                        ];
                    }
                }
            }

            $pluginData[$handle] = [
                'name' => $plugin->name,
                'version' => $plugin->getVersion(),
                'hasUpdate' => $hasUpdate,
                'latestVersion' => $latestVersion,
                'isCritical' => $isCritical,
                'notes' => $notes,
                'updateStatus' => $updateStatus,
            ];
        }

        $settings = Ledge::currentSettings();
        $updateAvailableStatus = $settings->updateAvailableStatus;
        $criticalUpdateStatus = $settings->criticalUpdateStatus;

        $meta = [
            'installed' => $pluginData,
            'outdated' => $outdated,
            // False when Craft couldn't say what is pending this poll, so
            // "no update" above means "unknown", not "up to date".
            'updatesKnown' => $updatesKnown,
            'thresholds' => [
                'updateAvailableStatus' => $updateAvailableStatus,
                'criticalUpdateStatus' => $criticalUpdateStatus,
            ],
        ];

        if ($hasCritical) {
            $criticalCount = count(array_filter($outdated, fn($p) => $p['isCritical']));
            return new CheckResult($this->getName(), $criticalUpdateStatus, $meta, "{$criticalCount} plugin(s) have critical updates");
        }

        if ($outdated !== []) {
            $count = count($outdated);
            $output = $updateAvailableStatus === CheckResult::STATUS_HEALTHY ? null : "{$count} plugin update(s) available";
            return new CheckResult($this->getName(), $updateAvailableStatus, $meta, $output);
        }

        return CheckResult::healthy($this->getName(), $meta);
    }

    private function buildReleaseNotes(array $releases): ?array
    {
        $notes = [];
        foreach ($releases as $release) {
            // Every release counts, notes or not: a critical release with
            // empty notes is still the one that makes the update critical.
            $notes[] = [
                'version' => $release->version,
                'date' => $release->date?->format('Y-m-d'),
                'critical' => $release->critical,
                'notes' => $release->notes !== null && $release->notes !== '' ? $release->notes : null,
            ];
        }

        return $notes ?: null;
    }
}
