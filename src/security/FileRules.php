<?php

declare(strict_types=1);

namespace ledgehq\craftledge\security;

/**
 * Pure rules for the security report: which files a web server may run as
 * PHP, which files change how it runs them, which lines in those files
 * matter, and which of the site's own files are code worth comparing with
 * its repository.
 */
final class FileRules
{
    public const EXECUTABLE_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phtml', 'phar', 'phps', 'inc'];

    public const SERVER_CONFIG_NAMES = ['.htaccess', '.user.ini', 'web.config'];

    public const DUMP_SUFFIXES = ['.sql', '.sql.gz', '.sql.zip', '.sql.bz2', '.sql.xz', '.dump', '.mysql', '.pgsql', '.sqlite', '.sqlite3'];

    public const BACKUP_SUFFIXES = ['.bak', '.backup', '.old', '.orig', '.db'];

    /** Compression suffixes web servers serve precompressed assets with. */
    public const PRECOMPRESSED_SUFFIXES = ['gz', 'bz2', 'xz', 'br'];

    /** Extensions of static assets that are often shipped precompressed (`app.js.gz`). */
    public const STATIC_ASSET_EXTENSIONS = ['js', 'mjs', 'css', 'map', 'svg', 'html', 'htm', 'json', 'xml', 'txt', 'wasm', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'otf'];

    /** OS files that only look like backups. */
    public const IGNORED_ARCHIVE_NAMES = ['thumbs.db'];

    public const ARCHIVE_SUFFIXES = ['.zip', '.tar', '.tgz', '.tar.gz', '.gz', '.bz2', '.tar.bz2', '.xz', '.tar.xz', '.7z', '.rar'];

    public const MAX_DIRECTIVES = 20;

    public const MAX_DIRECTIVE_LENGTH = 300;

    public const CODE_EXTENSIONS = [
        'templates' => ['twig', 'html', 'htm', 'php', 'inc', 'js'],
        'config' => ['php'],
        'modules' => ['php', 'twig', 'html', 'htm', 'inc'],
    ];

    /** Directory names never walked for code. */
    public const CODE_SKIPPED_DIRS = ['vendor', 'node_modules', 'storage'];

    /**
     * Apache directives only at the start of a (trimmed) line, so XML such
     * as web.config's `<action type="Rewrite">` never matches; the PHP ini
     * settings anywhere (`.user.ini`, `php_value auto_prepend_file …`).
     */
    private const DIRECTIVE_PATTERN = '/^(SetHandler|AddHandler|AddType\s+\S*(php|x-httpd)|php_value|php_flag|ForceType|Action)\b|auto_prepend_file|auto_append_file/i';

    /**
     * The directives that make other files run as PHP or run code before
     * every request; listed before the rest so benign `php_value` lines
     * can never push them past the cap.
     */
    private const DANGEROUS_PATTERN = '/^(SetHandler|AddHandler|AddType\s+\S*(php|x-httpd)|ForceType|Action)\b|auto_prepend_file|auto_append_file/i';

    /**
     * A name the web server may run as PHP: a PHP-family extension, or a
     * name with `.php.` in it (`shell.php.jpg`), which some handler setups
     * run too. Case-insensitive.
     */
    public static function isExecutable(string $name): bool
    {
        $lower = strtolower($name);

        if (str_contains($lower, '.php.')) {
            return true;
        }

        $dot = strrpos($lower, '.');

        if ($dot === false) {
            return false;
        }

        return in_array(substr($lower, $dot + 1), self::EXECUTABLE_EXTENSIONS, true);
    }

    public static function isServerConfig(string $name): bool
    {
        return in_array(strtolower($name), self::SERVER_CONFIG_NAMES, true);
    }

    /**
     * What an archive-like name is, case-insensitive, or null:
     * - `dump`: a database dump (`.sql`, `.sql.gz`, `.dump`, `.sqlite`…)
     * - `backup`: a backup or leftover copy (`.bak`, `.backup`, `.old`,
     *   `.orig`, `.db`), except OS files such as `Thumbs.db`
     * - `archive`: a compressed or bundled archive (`.zip`, `.tar.gz`…),
     *   except precompressed static assets (`app.js.gz`, `site.css.br`)
     * The first that matches wins, in that order.
     */
    public static function archiveType(string $name): ?string
    {
        $lower = strtolower($name);

        if (in_array($lower, self::IGNORED_ARCHIVE_NAMES, true)) {
            return null;
        }

        foreach (self::DUMP_SUFFIXES as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return 'dump';
            }
        }

        foreach (self::BACKUP_SUFFIXES as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return 'backup';
            }
        }

        if (self::isPrecompressedAsset($lower)) {
            return null;
        }

        foreach (self::ARCHIVE_SUFFIXES as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return 'archive';
            }
        }

        return null;
    }

    /**
     * `app.js.gz`, `site.css.br`: a static asset with a compression suffix,
     * which web servers serve in place of the plain file.
     */
    private static function isPrecompressedAsset(string $lower): bool
    {
        $parts = explode('.', $lower);

        if (count($parts) < 3) {
            return false;
        }

        $compression = array_pop($parts);
        $inner = array_pop($parts);

        return in_array($compression, self::PRECOMPRESSED_SUFFIXES, true)
            && in_array($inner, self::STATIC_ASSET_EXTENSIONS, true);
    }

    /**
     * Lines of a server config file that change how PHP runs or which files
     * run as PHP. Comment lines (`#`, `;`) are skipped. Each line is trimmed
     * and cut to MAX_DIRECTIVE_LENGTH; at most MAX_DIRECTIVES are returned.
     *
     * @return string[]
     */
    public static function directives(string $content): array
    {
        return self::scanDirectives($content)[0];
    }

    /**
     * Like directives(), with the dangerous ones (handlers, AddType to PHP,
     * auto_prepend_file / auto_append_file) first, each group in file
     * order, and whether more lines matched than the cap.
     *
     * @return array{0: string[], 1: bool}
     */
    public static function scanDirectives(string $content): array
    {
        $dangerous = [];
        $other = [];

        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }

            if (preg_match(self::DIRECTIVE_PATTERN, $line) !== 1) {
                continue;
            }

            $text = self::text(mb_substr(self::text($line), 0, self::MAX_DIRECTIVE_LENGTH));

            if (preg_match(self::DANGEROUS_PATTERN, $line) === 1) {
                $dangerous[] = $text;
            } else {
                $other[] = $text;
            }
        }

        $all = array_merge($dangerous, $other);

        return [array_slice($all, 0, self::MAX_DIRECTIVES), count($all) > self::MAX_DIRECTIVES];
    }

    /**
     * Whether a file under one of the code roots is code Ledge compares with
     * the repository. `$relative` is the path inside that root, with forward
     * slashes. `config/project/` is Craft's project config, compared
     * elsewhere, and is never included.
     */
    public static function isCodeFile(string $root, string $relative): bool
    {
        $extensions = self::CODE_EXTENSIONS[$root] ?? null;

        if ($extensions === null) {
            return false;
        }

        if ($root === 'config' && ($relative === 'project' || str_starts_with($relative, 'project/'))) {
            return false;
        }

        $dot = strrpos($relative, '.');

        if ($dot === false || str_contains(substr($relative, $dot), '/')) {
            return false;
        }

        return in_array(strtolower(substr($relative, $dot + 1)), $extensions, true);
    }

    /**
     * Directories the code walk skips: dependencies, runtime storage and
     * any dot-directory (`.git`, `.cache`). In `config/`, Craft's project
     * config folder too.
     */
    public static function skipsCodeDir(string $root, string $relative, string $name): bool
    {
        if ($name !== '' && $name[0] === '.') {
            return true;
        }

        if (in_array($name, self::CODE_SKIPPED_DIRS, true)) {
            return true;
        }

        return $root === 'config' && $relative === 'project';
    }

    /**
     * Valid UTF-8 for the JSON response: file names and config lines are
     * whatever bytes the server holds, and one invalid byte would make the
     * whole response fail to encode.
     */
    public static function text(string $value): string
    {
        return mb_scrub($value, 'UTF-8');
    }
}
