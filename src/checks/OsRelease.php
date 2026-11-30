<?php

declare(strict_types=1);

namespace ledgehq\craftledge\checks;

use Throwable;

/**
 * Reads the server's distribution name ("Ubuntu 24.04.2 LTS") from its
 * os-release file, for the environment check's `osName`.
 *
 * Every failure is a `null`: a host with no os-release (macOS, Windows), a
 * file PHP may not read (`open_basedir`), a file that names nothing, or a
 * name that is not valid UTF-8. The last one matters because the health
 * payload is encoded as strict JSON, where one bad string fails the whole
 * response.
 */
final class OsRelease
{
    /**
     * `/usr/lib/os-release` is read only when `/etc/os-release` does not exist.
     */
    public const PATHS = ['/etc/os-release', '/usr/lib/os-release'];

    private const MAX_BYTES = 65536;

    /**
     * @param string[] $paths
     */
    public static function name(array $paths = self::PATHS): ?string
    {
        try {
            foreach ($paths as $path) {
                [$isFile, $refused] = self::watched(static fn(): bool => is_file($path));

                if ($refused) {
                    return null;
                }

                if (!$isFile) {
                    continue;
                }

                [$contents, $failed] = self::watched(
                    static fn() => file_get_contents($path, false, null, 0, self::MAX_BYTES + 1)
                );

                if ($failed || !is_string($contents) || strlen($contents) > self::MAX_BYTES) {
                    return null;
                }

                return self::parse($contents);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Runs a filesystem call and reports whether PHP warned during it.
     *
     * Warnings are caught here instead of silenced with `@`, for two reasons.
     * A warning from the `is_file()` probe means PHP was refused the path
     * (`open_basedir`), not that the file is missing, so the fallback file
     * must not be reported in its place. And a site's own error handler never
     * sees them, so it cannot throw or write into the health response.
     *
     * @template T
     * @param callable(): T $call
     * @return array{0: T, 1: bool}
     */
    private static function watched(callable $call): array
    {
        $warned = false;

        set_error_handler(static function() use (&$warned): bool {
            $warned = true;

            return true;
        });

        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        return [$result, $warned];
    }

    /**
     * `PRETTY_NAME`, or failing that `NAME` with `VERSION` when there is one.
     */
    public static function parse(string $contents): ?string
    {
        $values = [];

        // Not `\R`: without the `u` flag it also breaks on the byte 0x85,
        // which is half of "Å" and many other UTF-8 characters.
        foreach (preg_split('/\r\n|\n|\r/', $contents) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);

            if (!in_array($key, ['PRETTY_NAME', 'NAME', 'VERSION'], true)) {
                continue;
            }

            $value = self::unquote(trim($value));

            if ($value !== null) {
                $values[$key] = trim($value);
            }
        }

        $name = $values['PRETTY_NAME'] ?? '';

        if ($name === '' && ($values['NAME'] ?? '') !== '') {
            $name = trim($values['NAME'] . ' ' . ($values['VERSION'] ?? ''));
        }

        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return null;
        }

        return $name;
    }

    /**
     * Double quotes allow `\"`, `\\`, `` \` `` and `\$`; single quotes are
     * literal; an unquoted value is taken as written. A value that opens a
     * quote and does not close it, or carries anything after the closing
     * quote, is malformed and reads as unset.
     */
    private static function unquote(string $value): ?string
    {
        if ($value === '') {
            return '';
        }

        if ($value[0] === '"') {
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"$/s', $value, $match) !== 1) {
                return null;
            }

            return preg_replace('/\\\\(["\\\\`$])/', '$1', $match[1]);
        }

        if ($value[0] === "'") {
            return preg_match("/^'([^']*)'$/s", $value, $match) === 1 ? $match[1] : null;
        }

        return $value;
    }
}
