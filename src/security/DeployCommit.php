<?php

declare(strict_types=1);

namespace ledgehq\craftledge\security;

/**
 * Which commit is deployed, when the site says so: the `LEDGE_DEPLOY_SHA`
 * env var, else the first line of a `REVISION` or `.revision` file in the
 * project root (deploy tools write these). Anything that isn't a 7 to 40
 * character hex commit hash is ignored.
 */
final class DeployCommit
{
    private const MAX_FILE_BYTES = 1024;

    public static function parse(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $line = strtolower(trim((string)strtok(ltrim($raw), "\r\n")));

        return preg_match('/^[0-9a-f]{7,40}$/', $line) === 1 ? $line : null;
    }

    /**
     * @param string[] $files absolute paths, tried in order
     * @return array{commit: ?string, source: ?string}
     */
    public static function resolve(?string $env, array $files): array
    {
        $commit = self::parse($env);

        if ($commit !== null) {
            return ['commit' => $commit, 'source' => 'env'];
        }

        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }

            $content = @file_get_contents($file, false, null, 0, self::MAX_FILE_BYTES);
            $commit = self::parse(is_string($content) ? $content : null);

            if ($commit !== null) {
                return ['commit' => $commit, 'source' => 'file'];
            }
        }

        return ['commit' => null, 'source' => null];
    }
}
