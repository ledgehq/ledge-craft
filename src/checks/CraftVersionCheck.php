<?php

declare(strict_types=1);

namespace ledgehq\craftledge\checks;

use Craft;
use craft\helpers\App;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\services\UpdateInfoService;
use Throwable;

class CraftVersionCheck implements CheckInterface
{
    public function getName(): string
    {
        return 'craftVersion';
    }

    public function run(): ?CheckResult
    {
        try {
            $currentVersion = Craft::$app->getVersion();
            $edition = App::editionName(Craft::$app->getEdition());
        } catch (Throwable $e) {
            Craft::error('Ledge craftVersion check failed: ' . $e->getMessage(), __METHOD__);
            return CheckResult::degraded($this->getName(), [], 'Check unavailable');
        }

        try {
            [$updates, $updatesKnown] = UpdateInfoService::lookup();
            $craftUpdates = $updates->cms;

            $status = $craftUpdates->status ?? null;
            $updateStatus = is_string($status) ? $status : null;
            $hasUpdate = $craftUpdates->getHasReleases();
            $latestVersion = null;
            $isCritical = false;
            $notes = null;

            if ($hasUpdate) {
                $latest = $craftUpdates->getLatest();
                if ($latest) {
                    $latestVersion = $latest->version;
                }
                $isCritical = $craftUpdates->getHasCritical();
                $notes = $this->buildReleaseNotes($craftUpdates->releases);
            }
        } catch (Throwable) {
            return CheckResult::healthy($this->getName(), [
                'current' => $currentVersion,
                'edition' => $edition,
                'latest' => null,
                'hasUpdate' => false,
                'isCritical' => false,
                'notes' => null,
                'updateStatus' => null,
                'updatesKnown' => false,
            ]);
        }

        $settings = Ledge::currentSettings();
        $updateAvailableStatus = $settings->updateAvailableStatus;
        $criticalUpdateStatus = $settings->criticalUpdateStatus;

        $meta = [
            'current' => $currentVersion,
            'edition' => $edition,
            'latest' => $latestVersion,
            'hasUpdate' => $hasUpdate,
            'isCritical' => $isCritical,
            'notes' => $notes,
            'updateStatus' => $updateStatus,
            // False when Craft couldn't say what is pending this poll, so
            // "no update" above means "unknown", not "up to date".
            'updatesKnown' => $updatesKnown,
            'thresholds' => [
                'updateAvailableStatus' => $updateAvailableStatus,
                'criticalUpdateStatus' => $criticalUpdateStatus,
            ],
        ];

        if ($isCritical) {
            return new CheckResult($this->getName(), $criticalUpdateStatus, $meta, "Critical update available: {$latestVersion}");
        }

        if ($hasUpdate) {
            return new CheckResult($this->getName(), $updateAvailableStatus, $meta, "Update available: {$latestVersion}");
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
