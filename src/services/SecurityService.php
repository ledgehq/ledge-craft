<?php

declare(strict_types=1);

namespace ledgehq\craftledge\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\fs\Local;
use craft\helpers\App;
use craft\models\Volume;
use DateTimeImmutable;
use DateTimeZone;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\security\DeployCommit;
use ledgehq\craftledge\security\FileScanner;
use ledgehq\craftledge\security\PathMap;
use ledgehq\craftledge\security\ScanBudget;
use ledgehq\craftledge\security\ScanBusyException;
use ReflectionClass;
use RuntimeException;
use Throwable;
use yii\base\Component;
use yii\mutex\Mutex;

/**
 * Security report for Ledge's Security page: files the web server may run
 * as PHP in the web root and upload folders, server config files that
 * change how PHP runs, the site's entry points, the site's own code
 * (hashed, for comparison with its repository), admin accounts, PHP's
 * prepend/append settings and the deployed commit when the site states it.
 *
 * Not a health check: nothing here feeds `/health`. Read-only: it never
 * changes a file. Paths are relative to the project root; file contents
 * are never sent, only hashes and the matched lines of server config
 * files. Every section is isolated: a failure is reported in `errors` and
 * the rest of the report still comes back.
 */
class SecurityService extends Component
{
    public const MUTEX_NAME = 'ledge-security-scan';
    public const REPORT_VERSION = 1;
    public const MAX_ADMINS = 200;
    public const MAX_VOLUMES = 100;

    public const STATUS_OK = 'ok';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_FAILED = 'failed';

    /** Every section, in the order they run; each reports ok, partial or failed in `sections`. */
    public const SECTIONS = ['php', 'deploy', 'admins', 'entryPoints', 'webroot', 'volumes', 'published', 'code'];

    /**
     * A fresh report, built by one request at a time: Ledge asks once a day
     * or on request, so nothing is cached, and a second request while one
     * is running gets ScanBusyException instead of a second walk of the
     * same disk.
     *
     * @return array<string, mixed>
     * @throws ScanBusyException
     */
    public function getReport(): array
    {
        return self::withScanLock(Craft::$app->getMutex(), fn(): array => $this->buildReport());
    }

    /**
     * Runs `$build` while holding the scan lock, never waiting for it.
     * Contention throws ScanBusyException. If the lock itself fails (the
     * mutex's database or file is unavailable), that is logged and the scan
     * runs anyway: a broken lock must not take the report down. A failed
     * release is logged and never replaces the report.
     *
     * @template T
     * @param callable(): T $build
     * @return T
     * @throws ScanBusyException
     */
    public static function withScanLock(Mutex $mutex, callable $build): mixed
    {
        try {
            $acquired = $mutex->acquire(self::MUTEX_NAME, 0);
        } catch (Throwable $e) {
            Craft::warning('Ledge security scan lock unavailable (' . get_class($e) . '); scanning without it.', __METHOD__);

            return $build();
        }

        if (!$acquired) {
            throw new ScanBusyException('A scan is already running');
        }

        try {
            return $build();
        } finally {
            try {
                $mutex->release(self::MUTEX_NAME);
            } catch (Throwable $e) {
                Craft::warning('Ledge security scan lock could not be released (' . get_class($e) . ').', __METHOD__);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function buildReport(): array
    {
        $started = microtime(true);
        $settings = Ledge::currentSettings();
        $budget = new ScanBudget((float)$settings->securityTimeBudget);
        $scanner = new FileScanner($budget, $settings->securityFileLimit);
        $errors = [];
        $sections = array_fill_keys(self::SECTIONS, self::STATUS_OK);

        $root = self::folder((string)Craft::getAlias('@root'));

        if ($root === null) {
            throw new RuntimeException('Project root not found');
        }

        $webroot = $this->webroot();
        $volumes = $this->section('volumes', function() use (&$errors, &$sections): array {
            [$volumes, $overflow] = self::limitVolumes($this->volumeFolders());

            if ($overflow) {
                $errors[] = ['section' => 'volumes', 'message' => 'Only the first ' . self::MAX_VOLUMES . ' volumes were checked'];
                self::mark($sections, 'volumes', self::STATUS_PARTIAL);
            }

            return $volumes;
        }, [], $errors, $sections);

        $outside = [];

        if ($webroot !== null && PathMap::inside($webroot, $root) === null) {
            $outside['webroot'] = $webroot;
        }

        foreach ($volumes as $volume) {
            if ($volume['folder'] !== null && PathMap::inside($volume['folder'], $root) === null) {
                $outside['volume:' . $volume['handle']] = $volume['folder'];
            }
        }

        $map = new PathMap($root, $outside);

        $php = $this->section('php', fn(): array => self::phpFacts(), [
            'sapi' => PHP_SAPI,
            'autoPrependFile' => null,
            'autoAppendFile' => null,
        ], $errors, $sections);

        $deploy = $this->section('deploy', fn(): array => DeployCommit::resolve(
            App::env('LEDGE_DEPLOY_SHA'),
            [$root . '/REVISION', $root . '/.revision'],
        ), ['commit' => null, 'source' => null], $errors, $sections);

        $admins = $this->section('admins', function() use (&$sections): array {
            $admins = $this->admins();

            if (count($admins) > self::MAX_ADMINS) {
                self::mark($sections, 'admins', self::STATUS_PARTIAL);
                $admins = array_slice($admins, 0, self::MAX_ADMINS);
            }

            return $admins;
        }, [], $errors, $sections);

        $entryPoints = $this->section('entryPoints', fn(): array => self::entryPoints($root, $webroot, $map), [], $errors, $sections);

        $resourcesPath = $this->section('webroot', fn(): ?string => $this->resourcesPath($map), null, $errors, $sections);

        $webrootSection = $this->section('webroot', function() use ($scanner, $webroot, $root, $map, $resourcesPath, &$errors, &$sections): array {
            if ($webroot === null) {
                $errors[] = ['section' => 'webroot', 'message' => 'Web root not found'];
                self::mark($sections, 'webroot', self::STATUS_FAILED);

                return self::emptyRiskSection(null, $resourcesPath);
            }

            $scan = $scanner->scanRisks($webroot, $map);
            $this->noteWalk('webroot', $scan, $errors, $sections);

            return [
                'path' => PathMap::inside($webroot, $root),
                'resourcesPath' => $resourcesPath,
                'filesScanned' => $scan['filesScanned'],
                'truncated' => $scan['truncated'],
                'executableFiles' => $scan['executableFiles'],
                'serverConfigFiles' => $scan['serverConfigFiles'],
                'archiveFiles' => $scan['archiveFiles'],
            ];
        }, self::emptyRiskSection(null, $resourcesPath), $errors, $sections);

        $volumeSection = $this->section('volumes', function() use ($scanner, $volumes, $root, $webroot, $map, &$errors, &$sections): array {
            $report = [];

            foreach ($volumes as $volume) {
                $report[] = $this->scanVolume($scanner, $volume, $root, $webroot, $map, $errors, $sections);
            }

            return $report;
        }, [], $errors, $sections);

        if ($resourcesPath !== null && $webrootSection['executableFiles'] !== []) {
            $files = $webrootSection['executableFiles'];
            $webrootSection['executableFiles'] = $this->section('published', function() use ($scanner, $files, $resourcesPath, $root, $map, &$errors, &$sections): array {
                $match = $scanner->matchPublished($files, $resourcesPath, $this->vendorFolder($root), $map);

                if ($match['walkedVendor']) {
                    $this->noteWalk('published', $match, $errors, $sections);
                }

                if (!$match['finished']) {
                    self::mark($sections, 'published', self::STATUS_PARTIAL);
                }

                return $match['files'];
            }, self::unpublished($files, $resourcesPath), $errors, $sections);
        }

        $code = $this->section('code', function() use ($scanner, $root, $map, &$errors, &$sections): array {
            $roots = self::codeRootEntries([
                'templates' => Craft::$app->getPath()->getSiteTemplatesPath(),
                'config' => Craft::$app->getPath()->getConfigPath(),
                'modules' => $root . '/modules',
            ], $root);

            $existing = [];
            $labels = [];
            $linked = 0;
            foreach ($roots as $codeRoot) {
                $labels[] = [
                    'path' => $codeRoot['path'],
                    'kind' => $codeRoot['kind'],
                    'exists' => $codeRoot['exists'],
                    'symlink' => $codeRoot['symlink'],
                ];

                if ($codeRoot['symlink']) {
                    $linked++;
                } elseif ($codeRoot['exists']) {
                    $existing[] = ['kind' => $codeRoot['kind'], 'folder' => $codeRoot['folder']];
                }
            }

            if ($linked > 0) {
                $errors[] = ['section' => 'code', 'message' => "{$linked} folder(s) could not be read"];
                self::mark($sections, 'code', self::STATUS_PARTIAL);
            }

            $scan = $scanner->scanCode($existing, $map);
            $this->noteWalk('code', $scan, $errors, $sections);

            return [
                'roots' => $labels,
                'files' => $scan['files'],
                'filesScanned' => $scan['filesScanned'],
                'truncated' => $scan['truncated'],
            ];
        }, ['roots' => [], 'files' => [], 'filesScanned' => 0, 'truncated' => false], $errors, $sections);

        return [
            'version' => self::REPORT_VERSION,
            'generatedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'durationMs' => (int)round((microtime(true) - $started) * 1000),
            'complete' => !in_array(self::STATUS_PARTIAL, $sections, true) && !in_array(self::STATUS_FAILED, $sections, true),
            'sections' => $sections,
            'deploy' => $deploy,
            'php' => $php,
            'webroot' => $webrootSection,
            'volumes' => $volumeSection,
            'entryPoints' => $entryPoints,
            'code' => $code,
            'admins' => $admins,
            'errors' => $errors,
        ];
    }

    /**
     * The first MAX_VOLUMES volumes, and whether there were more (the
     * volumes section is then partial: the rest were never checked).
     *
     * @template T
     * @param list<T> $volumes
     * @return array{0: list<T>, 1: bool}
     */
    public static function limitVolumes(array $volumes): array
    {
        return [array_slice($volumes, 0, self::MAX_VOLUMES), count($volumes) > self::MAX_VOLUMES];
    }

    /**
     * Records a section's status, keeping the worst seen: a section can be
     * marked partial by one step and failed by another, never back to ok.
     *
     * @param array<string, string> $sections
     */
    public static function mark(array &$sections, string $name, string $status): void
    {
        $rank = [self::STATUS_OK => 0, self::STATUS_PARTIAL => 1, self::STATUS_FAILED => 2];
        $current = $sections[$name] ?? self::STATUS_OK;

        if ($rank[$status] > $rank[$current]) {
            $sections[$name] = $status;
        }
    }

    /**
     * Where a volume sits relative to the project root and web root:
     * `path` is relative to the root, `[volume:<handle>]` outside it, or
     * null when the volume isn't on a local filesystem; `inWebroot` when
     * its folder is inside the web root (its files are walked there).
     *
     * @return array{path: ?string, inWebroot: bool}
     */
    public static function volumePlacement(string $handle, ?string $folder, ?string $webroot, string $root): array
    {
        if ($folder === null) {
            return ['path' => null, 'inWebroot' => false];
        }

        $folder = PathMap::normalise($folder);
        $relative = PathMap::inside($folder, PathMap::normalise($root));

        return [
            'path' => $relative !== null ? $relative : '[volume:' . $handle . ']',
            'inWebroot' => $webroot !== null && PathMap::inside($folder, PathMap::normalise($webroot)) !== null,
        ];
    }

    /**
     * One admin row for the report, with dates as UTC ISO 8601 (Craft
     * stores them in UTC).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function admin(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'username' => isset($row['username']) ? mb_scrub((string)$row['username'], 'UTF-8') : null,
            'email' => isset($row['email']) ? mb_scrub((string)$row['email'], 'UTF-8') : null,
            'dateCreated' => self::utc($row['dateCreated'] ?? null),
            'lastLoginDate' => self::utc($row['lastLoginDate'] ?? null),
            'suspended' => (bool)($row['suspended'] ?? false),
            'locked' => (bool)($row['locked'] ?? false),
        ];
    }

    /**
     * @return array{sapi: string, autoPrependFile: ?string, autoAppendFile: ?string}
     */
    public static function phpFacts(): array
    {
        return [
            'sapi' => PHP_SAPI,
            'autoPrependFile' => self::iniPath('auto_prepend_file'),
            'autoAppendFile' => self::iniPath('auto_append_file'),
        ];
    }

    /**
     * Entry points that exist, in a fixed order.
     *
     * @return list<array<string, mixed>>
     */
    public static function entryPoints(string $root, ?string $webroot, PathMap $map): array
    {
        $candidates = [];

        if ($webroot !== null) {
            $candidates[] = $webroot . '/index.php';
        }

        $candidates[] = $root . '/craft';
        $candidates[] = $root . '/bootstrap.php';

        if ($webroot !== null) {
            $candidates[] = $webroot . '/.htaccess';
            $candidates[] = $webroot . '/.user.ini';
        }

        $candidates[] = $root . '/.user.ini';

        if ($webroot !== null) {
            $candidates[] = $webroot . '/web.config';
        }

        $found = [];

        foreach (array_unique($candidates) as $candidate) {
            $entry = FileScanner::entryPoint($candidate, $map);

            if ($entry !== null) {
                $found[] = $entry;
            }
        }

        return $found;
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyRiskSection(?string $path, ?string $resourcesPath): array
    {
        return [
            'path' => $path,
            'resourcesPath' => $resourcesPath,
            'filesScanned' => 0,
            'truncated' => false,
            'executableFiles' => [],
            'serverConfigFiles' => [],
            'archiveFiles' => [],
        ];
    }

    /**
     * Executable files under the resources folder, each with
     * `publishedFrom: null`, for when matching against vendor/ failed.
     *
     * @param list<array<string, mixed>> $files
     * @return list<array<string, mixed>>
     */
    private static function unpublished(array $files, string $resourcesPath): array
    {
        foreach ($files as $index => $file) {
            if (PathMap::inside((string)$file['path'], $resourcesPath) !== null) {
                $files[$index]['publishedFrom'] = null;
            }
        }

        return $files;
    }

    /**
     * Craft's published asset bundle folder (`resourceBasePath`, by default
     * `@webroot/cpresources`) as a report path, or null when it doesn't
     * exist or is outside the project root and web root.
     */
    private function resourcesPath(PathMap $map): ?string
    {
        $folder = self::folder((string)Craft::getAlias(Craft::$app->getConfig()->getGeneral()->resourceBasePath, false));

        return $folder !== null ? $map->relative($folder) : null;
    }

    private function vendorFolder(string $root): string
    {
        $alias = Craft::getAlias('@vendor', false);
        $folder = is_string($alias) ? self::folder($alias) : null;

        return $folder ?? $root . '/vendor';
    }

    /**
     * @param array{handle: string, name: string, local: bool, folder: ?string} $volume
     * @param list<array{section: string, message: string}> $errors
     * @return array<string, mixed>
     */
    private function scanVolume(FileScanner $scanner, array $volume, string $root, ?string $webroot, PathMap $map, array &$errors, array &$sections): array
    {
        $placement = $volume['local']
            ? self::volumePlacement($volume['handle'], $volume['folder'], $webroot, $root)
            : ['path' => null, 'inWebroot' => false];

        $entry = [
            'handle' => $volume['handle'],
            'name' => $volume['name'],
            'local' => $volume['local'],
            'path' => $placement['path'],
            'inWebroot' => $placement['inWebroot'],
            'scanned' => false,
            'filesScanned' => 0,
            'truncated' => false,
            'executableFiles' => [],
            'serverConfigFiles' => [],
            'archiveFiles' => [],
        ];

        if (!$volume['local'] || $placement['inWebroot']) {
            return $entry;
        }

        if ($volume['folder'] === null || !is_dir($volume['folder'])) {
            $errors[] = ['section' => 'volumes', 'message' => "Folder not found for volume {$volume['handle']}"];
            self::mark($sections, 'volumes', self::STATUS_PARTIAL);

            return $entry;
        }

        $scan = $scanner->scanRisks($volume['folder'], $map);
        $this->noteWalk('volumes', $scan, $errors, $sections);

        return array_merge($entry, [
            'scanned' => true,
            'filesScanned' => $scan['filesScanned'],
            'truncated' => $scan['truncated'],
            'executableFiles' => $scan['executableFiles'],
            'serverConfigFiles' => $scan['serverConfigFiles'],
            'archiveFiles' => $scan['archiveFiles'],
        ]);
    }

    /**
     * A walk cut short by the budget or the entry limit, a capped list, or
     * folders it couldn't read leave the section partial.
     *
     * @param array{truncated: bool, unreadable: int, timedOut: bool} $scan
     * @param list<array{section: string, message: string}> $errors
     * @param array<string, string> $sections
     */
    private function noteWalk(string $section, array $scan, array &$errors, array &$sections): void
    {
        if ($scan['truncated'] || $scan['unreadable'] > 0) {
            self::mark($sections, $section, self::STATUS_PARTIAL);
        }

        if ($scan['timedOut']) {
            $errors[] = ['section' => $section, 'message' => 'Stopped at the time limit'];
        }

        if ($scan['unreadable'] > 0) {
            $errors[] = ['section' => $section, 'message' => "{$scan['unreadable']} folder(s) could not be read"];
        }
    }

    /**
     * Runs one section; a failure is logged, recorded in `errors` (exception
     * class only, never its message, which may hold paths or secrets) and
     * the section's fallback is used.
     *
     * @template T
     * @param callable(): T $build
     * @param T $fallback
     * @param list<array{section: string, message: string}> $errors
     * @param array<string, string> $sections
     * @return T
     */
    private function section(string $name, callable $build, mixed $fallback, array &$errors, array &$sections): mixed
    {
        try {
            return $build();
        } catch (Throwable $e) {
            Craft::error("Ledge security report section {$name} failed: " . get_class($e), __METHOD__);
            $errors[] = ['section' => $name, 'message' => 'Failed (' . (new ReflectionClass($e))->getShortName() . ')'];
            self::mark($sections, $name, self::STATUS_FAILED);

            return $fallback;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function admins(): array
    {
        $rows = (new Query())
            ->select(['users.id', 'users.username', 'users.email', 'users.dateCreated', 'users.lastLoginDate', 'users.suspended', 'users.locked'])
            ->from(['users' => Table::USERS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[users.id]]')
            ->where(['users.admin' => true, 'elements.dateDeleted' => null])
            ->orderBy(['users.id' => SORT_ASC])
            ->limit(self::MAX_ADMINS + 1)
            ->all();

        return array_map(static fn(array $row): array => self::admin($row), $rows);
    }

    /**
     * Every volume with its local folder (filesystem root plus the volume's
     * subpath), resolved through symlinks; null for non-local filesystems.
     *
     * @return list<array{handle: string, name: string, local: bool, folder: ?string}>
     */
    private function volumeFolders(): array
    {
        $volumes = [];

        foreach (array_slice(Craft::$app->getVolumes()->getAllVolumes(), 0, self::MAX_VOLUMES + 1) as $volume) {
            /** @var Volume $volume */
            $fs = $volume->getFs();
            $local = $fs instanceof Local;
            $folder = null;

            if ($local) {
                $path = rtrim($fs->getRootPath(), '/\\') . '/' . ltrim($volume->getSubpath(), '/\\');
                $folder = self::folder($path) ?? PathMap::normalise($path);
            }

            $volumes[] = [
                'handle' => mb_scrub((string)$volume->handle, 'UTF-8'),
                'name' => mb_scrub((string)$volume->name, 'UTF-8'),
                'local' => $local,
                'folder' => $folder,
            ];
        }

        return $volumes;
    }

    /**
     * Every expected code root (the site templates folder, the config
     * folder, modules/) that is, or would be, under the project root, with
     * its kind, whether it exists and whether it is a symlink. The expected
     * path is resolved through its parent's realpath only, so a symlinked
     * root is seen as the link (never walked; the caller makes the code
     * section partial) instead of being followed or dropped. A root that
     * doesn't exist is still reported, so Ledge keeps expecting its
     * committed files; it adds no files and doesn't make the section
     * partial. A root outside the project root is left out: it can't be
     * compared with the repository.
     *
     * @param array<string, string> $candidates kind => absolute path
     * @return list<array{kind: string, path: string, exists: bool, symlink: bool, folder: string}>
     */
    public static function codeRootEntries(array $candidates, string $root): array
    {
        $root = PathMap::normalise($root);
        $entries = [];

        foreach ($candidates as $kind => $path) {
            $path = PathMap::normalise($path);
            $parent = self::folder(dirname($path));
            $expected = $parent !== null ? $parent . '/' . basename($path) : $path;
            $symlink = is_link($expected);
            $exists = $symlink || (is_dir($expected) && self::folder($expected) !== null);
            $relative = PathMap::inside($expected, $root);

            if ($relative === null || $relative === '') {
                continue;
            }

            $entries[] = ['kind' => $kind, 'path' => $relative, 'exists' => $exists, 'symlink' => $symlink, 'folder' => $expected];
        }

        return $entries;
    }

    private function webroot(): ?string
    {
        $alias = Craft::getAlias('@webroot', false);

        if (is_string($alias) && $alias !== '') {
            $folder = self::folder($alias);

            if ($folder !== null) {
                return $folder;
            }
        }

        $root = $this->rootFolder();

        return $root !== '' ? self::folder($root . '/web') : null;
    }

    private function rootFolder(): string
    {
        return self::folder((string)Craft::getAlias('@root')) ?? '';
    }

    private static function folder(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        $real = realpath($path);

        return $real !== false && is_dir($real) ? PathMap::normalise($real) : null;
    }

    private static function iniPath(string $name): ?string
    {
        $value = ini_get($name);

        return is_string($value) && trim($value) !== '' ? mb_scrub($value, 'UTF-8') : null;
    }

    private static function utc(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format(DATE_ATOM);
        } catch (Throwable) {
            return null;
        }
    }
}
