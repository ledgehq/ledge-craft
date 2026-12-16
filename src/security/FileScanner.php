<?php

declare(strict_types=1);

namespace ledgehq\craftledge\security;

use DateTimeImmutable;

/**
 * Walks folders for the security report. Reads directories one entry at a
 * time, checks the entry limit and the time budget before every entry and
 * before opening every directory (the section is then `truncated`), never
 * follows a symlinked directory (except package folders in vendor/ when
 * matching published files) and never reads a file except to hash it or to
 * read a server config file's first 256 KB.
 *
 * Every file it reports carries `symlink` and `tooLarge`, so a missing
 * `sha256` always has a stated reason (or the file couldn't be read). A
 * start folder that is missing, unreadable or itself a symlink counts as
 * unreadable, so the section is never reported as fully checked.
 */
final class FileScanner
{
    public const MAX_EXECUTABLE_FILES = 500;

    public const MAX_SERVER_CONFIG_FILES = 200;

    public const MAX_ARCHIVE_FILES = 200;

    public const MAX_CODE_FILES = 20000;

    public const MAX_HASH_BYTES = 5242880;

    public const MAX_CONFIG_READ_BYTES = 262144;

    /** vendor/<vendor>/<package>: the depth of Composer path-repository links. */
    private const PACKAGE_DEPTH = 2;

    private ScanBudget $budget;

    private int $entryLimit;

    public function __construct(ScanBudget $budget, int $entryLimit)
    {
        $this->budget = $budget;
        $this->entryLimit = $entryLimit;
    }

    /**
     * Files under `$folder` the web server may run as PHP, server config
     * files, and archives and database dumps (listed by name only, never
     * read or hashed), with their paths mapped by `$map`, sorted by path.
     *
     * @return array{filesScanned: int, truncated: bool, executableFiles: list<array<string, mixed>>, serverConfigFiles: list<array<string, mixed>>, archiveFiles: list<array<string, mixed>>, unreadable: int, timedOut: bool}
     */
    public function scanRisks(string $folder, PathMap $map): array
    {
        $executable = [];
        $config = [];
        $archives = [];
        $listCapped = false;

        $walk = $this->walk($folder, function(string $path, string $name, bool $isLink) use ($map, &$executable, &$config, &$archives, &$listCapped): void {
            if (FileRules::isExecutable($name)) {
                $relative = $map->relative($path);

                if ($relative === null) {
                    return;
                }

                if (count($executable) >= self::MAX_EXECUTABLE_FILES) {
                    $listCapped = true;
                    return;
                }

                $executable[] = ['path' => $relative] + self::facts($path, $isLink);
                return;
            }

            if (FileRules::isServerConfig($name)) {
                $relative = $map->relative($path);

                if ($relative === null) {
                    return;
                }

                if (count($config) >= self::MAX_SERVER_CONFIG_FILES) {
                    $listCapped = true;
                    return;
                }

                $facts = self::facts($path, $isLink);
                [$directives, $directivesTruncated] = $isLink ? [[], false] : FileRules::scanDirectives(self::head($path));
                $config[] = ['path' => $relative] + $facts + [
                    'directives' => $directives,
                    'directivesTruncated' => $directivesTruncated,
                    'readLimited' => !$isLink && $facts['size'] !== null && $facts['size'] > self::MAX_CONFIG_READ_BYTES,
                ];
                return;
            }

            $type = FileRules::archiveType($name);

            if ($type !== null) {
                $relative = $map->relative($path);

                if ($relative === null) {
                    return;
                }

                if (count($archives) >= self::MAX_ARCHIVE_FILES) {
                    $listCapped = true;
                    return;
                }

                $stat = @lstat($path);
                $archives[] = [
                    'path' => $relative,
                    'size' => is_array($stat) ? (int)$stat['size'] : null,
                    'mtime' => is_array($stat) ? self::iso((int)$stat['mtime']) : null,
                    'type' => $type,
                    'symlink' => $isLink,
                ];
            }
        });

        return [
            'filesScanned' => $walk['files'],
            'truncated' => $walk['truncated'] || $listCapped,
            'executableFiles' => self::sortByPath($executable),
            'serverConfigFiles' => self::sortByPath($config),
            'archiveFiles' => self::sortByPath($archives),
            'unreadable' => $walk['unreadable'],
            'timedOut' => $walk['timedOut'],
        ];
    }

    /**
     * The site's own code under each root, hashed for comparison with its
     * repository. Each root's rules come from its kind (`templates`,
     * `config`, `modules`), whatever folder it lives in.
     *
     * @param list<array{kind: string, folder: string}> $roots
     * @return array{files: list<array<string, mixed>>, filesScanned: int, truncated: bool, unreadable: int, timedOut: bool}
     */
    public function scanCode(array $roots, PathMap $map): array
    {
        $files = [];
        $scanned = 0;
        $truncated = false;
        $unreadable = 0;
        $timedOut = false;

        foreach ($roots as $root) {
            if ($timedOut || count($files) >= self::MAX_CODE_FILES) {
                $truncated = true;
                break;
            }

            $kind = $root['kind'];
            $base = PathMap::normalise($root['folder']);

            $walk = $this->walk(
                $base,
                function(string $path, string $name, bool $isLink) use ($kind, $base, $map, &$files, &$truncated): void {
                    $inRoot = PathMap::inside(PathMap::normalise($path), $base);

                    if ($inRoot === null || !FileRules::isCodeFile($kind, $inRoot)) {
                        return;
                    }

                    $relative = $map->relative($path);

                    if ($relative === null) {
                        return;
                    }

                    if (count($files) >= self::MAX_CODE_FILES) {
                        $truncated = true;
                        return;
                    }

                    $facts = self::facts($path, $isLink);
                    $files[] = [
                        'path' => $relative,
                        'sha256' => $facts['sha256'],
                        'symlink' => $facts['symlink'],
                        'tooLarge' => $facts['tooLarge'],
                    ];
                },
                function(string $path, string $name) use ($kind, $base): bool {
                    $inRoot = PathMap::inside(PathMap::normalise($path), $base);

                    return FileRules::skipsCodeDir($kind, (string)$inRoot, $name);
                },
            );

            $scanned += $walk['files'];
            $unreadable += $walk['unreadable'];
            $truncated = $truncated || $walk['truncated'];
            $timedOut = $walk['timedOut'];
        }

        return [
            'files' => self::sortByPath($files),
            'filesScanned' => $scanned,
            'truncated' => $truncated,
            'unreadable' => $unreadable,
            'timedOut' => $timedOut,
        ];
    }

    /**
     * Craft publishes asset bundles into its resources folder
     * (`web/cpresources/<hash>/…`), and some plugins ship PHP inside them.
     * For each executable file under `$resources` (a report path such as
     * `web/cpresources`), sets `publishedFrom` to the `vendor/…` path of a
     * byte-identical file whose path ends with the same path below the
     * `<hash>/` folder, else null. Other files are returned untouched (no
     * `publishedFrom` key). vendor/ is only walked when there is something
     * to look up, and only files with a wanted name are hashed. Symlinked
     * package folders (`vendor/<vendor>/<package>`, Composer path
     * repositories) are followed once each; deeper symlinked folders never.
     *
     * `finished` is false when the search was cut short: a null
     * `publishedFrom` then means "not checked", not "no match".
     *
     * @param list<array<string, mixed>> $files executable files from scanRisks()
     * @return array{files: list<array<string, mixed>>, finished: bool, truncated: bool, timedOut: bool, unreadable: int, walkedVendor: bool}
     */
    public function matchPublished(array $files, string $resources, string $vendorFolder, PathMap $map): array
    {
        $wanted = [];

        foreach ($files as $index => $file) {
            $inside = PathMap::inside((string)$file['path'], $resources);

            if ($inside === null) {
                continue;
            }

            $files[$index]['publishedFrom'] = null;
            $slash = strpos($inside, '/');

            if ($slash === false || !is_string($file['sha256'] ?? null)) {
                continue;
            }

            $wanted[$index] = substr($inside, $slash + 1);
        }

        if ($wanted === []) {
            return ['files' => $files, 'finished' => true, 'truncated' => false, 'timedOut' => false, 'unreadable' => 0, 'walkedVendor' => false];
        }

        $names = [];
        foreach ($wanted as $tail) {
            $names[basename($tail)] = true;
        }

        $candidates = [];
        $walk = $this->walk(
            $vendorFolder,
            function(string $path, string $name, bool $isLink) use ($names, $map, &$candidates): void {
                if ($isLink || !isset($names[$name])) {
                    return;
                }

                $relative = $map->relative($path);

                if ($relative !== null) {
                    $candidates[$relative] = $path;
                }
            },
            null,
            self::PACKAGE_DEPTH,
        );

        ksort($candidates);
        $hashes = [];
        $timedOut = $walk['timedOut'];

        foreach ($wanted as $index => $tail) {
            if ($timedOut) {
                break;
            }

            foreach ($candidates as $relative => $path) {
                if (!str_ends_with($relative, '/' . $tail)) {
                    continue;
                }

                if ($this->budget->expired()) {
                    $timedOut = true;
                    break;
                }

                $hashes[$relative] ??= self::hash($path);

                if ($hashes[$relative] !== null && $hashes[$relative] === $files[$index]['sha256']) {
                    $files[$index]['publishedFrom'] = $relative;
                    break;
                }
            }
        }

        $truncated = $walk['truncated'] || $timedOut;

        return [
            'files' => $files,
            'finished' => !$truncated && $walk['unreadable'] === 0,
            'truncated' => $truncated,
            'timedOut' => $timedOut,
            'unreadable' => $walk['unreadable'],
            'walkedVendor' => true,
        ];
    }

    /**
     * One file the site always has (index.php, the craft script, .htaccess):
     * its hash, size, mtime, `symlink` and `tooLarge`, or null when it
     * doesn't exist. A symlink is reported, never read.
     *
     * @return array<string, mixed>|null
     */
    public static function entryPoint(string $path, PathMap $map): ?array
    {
        $isLink = is_link($path);

        if (!$isLink && !is_file($path)) {
            return null;
        }

        if ($isLink && is_dir($path)) {
            return null;
        }

        $relative = $map->relative($path);

        if ($relative === null) {
            return null;
        }

        return ['path' => $relative] + self::facts($path, $isLink);
    }

    /**
     * sha256 of a regular file up to MAX_HASH_BYTES, else null.
     */
    public static function hash(string $path): ?string
    {
        $size = @filesize($path);

        if ($size === false || $size > self::MAX_HASH_BYTES) {
            return null;
        }

        $hash = @hash_file('sha256', $path);

        return is_string($hash) ? $hash : null;
    }

    public static function iso(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))->format(DATE_ATOM);
    }

    /**
     * Size and mtime from lstat (a symlink's own, never its target's), the
     * hash of a regular file up to MAX_HASH_BYTES, and why a hash is
     * missing: `symlink` (never read) or `tooLarge`.
     *
     * @return array{size: ?int, mtime: ?string, sha256: ?string, symlink: bool, tooLarge: bool}
     */
    private static function facts(string $path, bool $isLink): array
    {
        $stat = @lstat($path);
        $size = is_array($stat) ? (int)$stat['size'] : null;
        $tooLarge = !$isLink && $size !== null && $size > self::MAX_HASH_BYTES;

        return [
            'size' => $size,
            'mtime' => is_array($stat) ? self::iso((int)$stat['mtime']) : null,
            'sha256' => $isLink || $tooLarge ? null : self::hash($path),
            'symlink' => $isLink,
            'tooLarge' => $tooLarge,
        ];
    }

    private static function head(string $path): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        $content = @fread($handle, self::MAX_CONFIG_READ_BYTES);
        fclose($handle);

        return is_string($content) ? $content : '';
    }

    /**
     * @param list<array<string, mixed>> $list
     * @return list<array<string, mixed>>
     */
    private static function sortByPath(array $list): array
    {
        usort($list, static function(array $a, array $b): int {
            return strcmp((string)$a['path'], (string)$b['path']);
        });

        return $list;
    }

    /**
     * Depth-first walk, reading each directory one entry at a time so a huge
     * flat folder never has to fit in memory. `$onFile` gets every regular
     * file and every symlink that isn't a directory. Symlinked directories
     * are not entered, except at depth `$followLinksAtDepth` (1 = entries of
     * the folder itself), where each target is entered once (by realpath, so
     * a link back into a walked folder can't loop). Stops when more than
     * `entryLimit` entries have been seen or the budget has run out, which
     * is checked before every entry and before opening every directory.
     *
     * @param callable(string, string, bool): void $onFile
     * @param (callable(string, string): bool)|null $skipDir
     * @return array{files: int, truncated: bool, unreadable: int, timedOut: bool}
     */
    private function walk(string $folder, callable $onFile, ?callable $skipDir = null, ?int $followLinksAtDepth = null): array
    {
        $files = 0;
        $entries = 0;
        $unreadable = 0;
        $truncated = false;
        $timedOut = false;
        $start = PathMap::normalise($folder);

        if (!is_dir($start) || is_link($start)) {
            return ['files' => 0, 'truncated' => false, 'unreadable' => 1, 'timedOut' => false];
        }

        $visited = [];
        $real = realpath($start);
        if ($real !== false) {
            $visited[$real] = true;
        }

        /** @var list<array{0: string, 1: int}> $stack */
        $stack = [[$start, 0]];

        while ($stack !== []) {
            [$dir, $depth] = array_pop($stack);

            if ($this->budget->expired()) {
                $truncated = true;
                $timedOut = true;
                break;
            }

            $handle = @opendir($dir);

            if ($handle === false) {
                $unreadable++;
                continue;
            }

            try {
                while (($name = readdir($handle)) !== false) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }

                    $entries++;

                    if ($entries > $this->entryLimit) {
                        $truncated = true;
                        break 2;
                    }

                    if ($this->budget->expired()) {
                        $truncated = true;
                        $timedOut = true;
                        break 2;
                    }

                    $path = ($dir === '/' ? '' : $dir) . '/' . $name;

                    if (is_link($path)) {
                        if (!is_dir($path)) {
                            $files++;
                            $onFile($path, $name, true);
                            continue;
                        }

                        if ($followLinksAtDepth !== null && $depth + 1 === $followLinksAtDepth) {
                            $target = realpath($path);

                            if ($target !== false && !isset($visited[$target])) {
                                $visited[$target] = true;
                                $stack[] = [$path, $depth + 1];
                            }
                        }

                        continue;
                    }

                    if (is_dir($path)) {
                        if ($skipDir === null || !$skipDir($path, $name)) {
                            $stack[] = [$path, $depth + 1];
                        }
                        continue;
                    }

                    if (is_file($path)) {
                        $files++;
                        $onFile($path, $name, false);
                    }
                }
            } finally {
                closedir($handle);
            }
        }

        return ['files' => $files, 'truncated' => $truncated, 'unreadable' => $unreadable, 'timedOut' => $timedOut];
    }
}
