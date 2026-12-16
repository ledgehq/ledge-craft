<?php

declare(strict_types=1);

namespace ledgehq\craftledge\security;

/**
 * Turns absolute paths into the report's paths: relative to the project
 * root with forward slashes, or `[label]/…` for a scanned folder outside
 * the root (`[volume:images]/a.php`, `[webroot]/index.php`). Paths outside
 * every known folder map to null and are never reported, so the report
 * can't disclose the server's layout.
 */
final class PathMap
{
    private string $root;

    /** @var array<string, string> label => absolute folder, longest first */
    private array $outside = [];

    /**
     * @param array<string, string> $outside label (without brackets) => absolute folder outside the root
     */
    public function __construct(string $root, array $outside = [])
    {
        $this->root = self::normalise($root);

        foreach ($outside as $label => $folder) {
            $this->outside[$label] = self::normalise($folder);
        }

        uasort($this->outside, static function(string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });
    }

    public function relative(string $absolute): ?string
    {
        $absolute = self::normalise($absolute);

        $inside = self::inside($absolute, $this->root);

        if ($inside !== null) {
            return FileRules::text($inside);
        }

        foreach ($this->outside as $label => $folder) {
            $inside = self::inside($absolute, $folder);

            if ($inside !== null) {
                return FileRules::text('[' . $label . ']' . ($inside === '' ? '' : '/' . $inside));
            }
        }

        return null;
    }

    /**
     * Whether a folder is the root or inside it.
     */
    public function isUnderRoot(string $absolute): bool
    {
        return self::inside(self::normalise($absolute), $this->root) !== null;
    }

    public static function normalise(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return $path === '/' ? $path : rtrim($path, '/');
    }

    /**
     * Whether `$path` is `$folder` or inside it: `$path` relative to it (''
     * for the folder itself), else null.
     */
    public static function inside(string $path, string $folder): ?string
    {
        if ($path === $folder) {
            return '';
        }

        $prefix = $folder === '/' ? '/' : $folder . '/';

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : null;
    }
}
