<?php

/**
 * Ledge configuration
 *
 * Copy this file to `config/ledge.php` in your project (or run
 * `./craft ledge/publish-config`) and uncomment the options you want to change.
 *
 * Every option resolves in the same order:
 *
 *   1. an explicit key in this file
 *   2. the matching `LEDGE_*` env var (the key in SCREAMING_SNAKE_CASE, so
 *      `diskUnhealthyAt` reads `LEDGE_DISK_UNHEALTHY_AT`)
 *   3. the default shown below
 *
 * Values may also be `$VAR` references, e.g. `'diskUnhealthyAt' => '$LEDGE_DISK_UNHEALTHY_AT'`.
 *
 * Thresholds come in `DegradedAt` / `UnhealthyAt` pairs. A check trips a tier
 * when its measured value is greater than or equal to that tier's value. Set a
 * tier to `null` (or its env var to empty / `off`) to disable it: with
 * `diskDegradedAt => null` the disk check only ever reports healthy or unhealthy.
 *
 * Status-level options accept `'healthy'`, `'degraded'`, or `'unhealthy'`.
 * `'healthy'` means the condition is still reported in the check's data but
 * never affects the overall status.
 *
 * Every check echoes the values it actually used under a `thresholds` key in
 * its result, so the Ledge dashboard can show why a site tripped.
 *
 * For per-environment differences, prefer the `LEDGE_*` env vars (or
 * `App::env()` calls in this file) over separate config files.
 */

use craft\helpers\App;

return [
    // ---------------------------------------------------------------------
    // Authentication & endpoints
    // ---------------------------------------------------------------------

    // Shared secret expected in the key header.
    // Generate one with `./craft ledge/generate-key`. Env: LEDGE_SECRET_KEY
    // 'secretKey' => App::env('LEDGE_SECRET_KEY'),

    // Name of the request header that carries the shared secret. Applies to
    // every Ledge endpoint, including acquire.
    // 'keyHeader' => 'X-Ledge-Key',

    // Also accept the key as a `?key=` query parameter. Off by default so the
    // key never lands in URLs or access logs; the `X-Ledge-Key` header is the
    // only way in. Turn on only for clients that cannot send headers.
    // 'allowQueryKey' => false,
    // Name of that query parameter, when enabled.
    // 'queryKeyParam' => 'key',

    // Site-relative path of the health endpoint.
    // 'endpointPath' => '_ledge/health',

    // Installed Composer package inventory for security-advisory matching.
    // On by default; when off the route is a 404 and the health payload omits
    // `dependenciesHash` and `composerLockHash`.
    // 'dependenciesEnabled' => true,
    // 'dependenciesPath' => '_ledge/dependencies',

    // Complete crawlable public URL map. Off by default because it exposes
    // live-but-unlinked pages.
    // 'urisEnabled' => false,
    // 'urisPath' => '_ledge/uris',

    // Content checks for Ledge's accessibility view: image assets with no
    // alt text, and image assets whose title is just the filename. Not a
    // health check; it never appears in `/health`. On by default; when off
    // the route is a 404.
    // 'contentEnabled' => true,
    // 'contentPath' => '_ledge/content',
    // Handle of an asset custom field that holds alt text. null = Craft's
    // native Alternative Text. A handle no checked volume's field layout has
    // is logged and native alt is used; a volume without the field is
    // checked on native alt.
    // 'contentAltField' => null,
    // Volume handles to check. null = all volumes. Env: comma-separated.
    // 'contentVolumes' => null,
    // Example assets listed per issue (0-100).
    // 'contentSampleLimit' => 25,
    // Seconds the counts are cached for. 0 = recompute on every request.
    // 'contentCacheTtl' => 3600,

    // Security report for Ledge's Security page: PHP files in the web root
    // and local upload folders, .htaccess / .user.ini / web.config files and
    // the lines in them that change how PHP runs, hashes of the entry points
    // and of the site's own templates, config and modules (for comparison
    // with its repository), admin accounts, PHP's auto_prepend_file /
    // auto_append_file, and the deployed commit when LEDGE_DEPLOY_SHA or a
    // REVISION file says which. Read-only; file contents are never sent.
    // Not a health check. On by default; when off the route is a 404.
    // 'securityEnabled' => true,
    // 'securityPath' => '_ledge/security',
    // Files and folders walked per folder before the report stops (min 1000).
    // 'securityFileLimit' => 100000,
    // Seconds the report may take before it stops and reports itself
    // incomplete (5-120). The report is built fresh on every request, one
    // at a time; a request while one is running gets a 409 with this many
    // seconds in Retry-After.
    // 'securityTimeBudget' => 20,

    // ---------------------------------------------------------------------
    // Checks
    // ---------------------------------------------------------------------

    // Turn individual checks off. Keys omitted here stay enabled.
    // Env alternative: LEDGE_DISABLED_CHECKS=formie,freeform
    // 'enabledChecks' => [
    //     'database' => true,
    //     'queue' => true,
    //     'disk' => true,
    //     'memory' => true,
    //     'craftVersion' => true,
    //     'plugins' => true,
    //     'debugMode' => true,
    //     'failedLogins' => true,
    //     'license' => true,
    //     'environment' => true,
    //     'formie' => true,
    //     'freeform' => true,
    //     'phpVersion' => true,
    // ],

    // Disk: percentage of the @storage volume in use.
    // 'diskDegradedAt' => 80,
    // 'diskUnhealthyAt' => 90,
    // Absolute floor in bytes; unhealthy when free space drops below it
    // regardless of percentage. Useful on very large volumes. null = off.
    // 'diskMinFreeBytes' => null,

    // Memory: percentage of PHP's memory_limit in use by the health request.
    // 'memoryDegradedAt' => 75,
    // 'memoryUnhealthyAt' => 90,

    // Queue: a job is "stale" when it has waited longer than this many
    // seconds without being picked up.
    // 'queueStaleAfter' => 300,
    // Number of failed jobs that trips each tier (null = tier disabled).
    // 'queueFailedDegradedAt' => null,
    // 'queueFailedUnhealthyAt' => 1,
    // Number of stale jobs that trips each tier.
    // 'queueStaleDegradedAt' => null,
    // 'queueStaleUnhealthyAt' => 1,

    // Failed logins: users with failed attempts inside the window (seconds).
    // 'failedLoginsWindow' => 86400,
    // 'failedLoginsDegradedAt' => 10,
    // 'failedLoginsUnhealthyAt' => 50,

    // Formie: failed notification count.
    // 'formieDegradedAt' => 1,
    // 'formieUnhealthyAt' => 11,

    // Freeform: error log line count.
    // 'freeformDegradedAt' => 1,
    // 'freeformUnhealthyAt' => 11,

    // Craft and plugin updates. Applies to the craftVersion and plugins checks.
    // 'updateAvailableStatus' => 'healthy',
    // 'criticalUpdateStatus' => 'unhealthy',

    // Status when devMode is on.
    // 'devModeStatus' => 'degraded',

    // Status when config files reference env vars that are not defined.
    // 'missingEnvVarsStatus' => 'degraded',
    // Env var names the environment check should not report as missing.
    // 'ignoredEnvVars' => [],

    // Status when a Craft or plugin license is invalid, mismatched, or astray.
    // 'licenseIssueStatus' => 'unhealthy',

    // PHP branch in its security-fixes-only phase / past end of life, per
    // php.net's release calendar. Security-only is healthy by default: the
    // status follows the days left before end of life, below.
    // 'phpSecurityOnlyStatus' => 'healthy',
    // 'phpEolStatus' => 'unhealthy',
    // Days before end of life that trip each tier, whatever the phase
    // (null = tier disabled).
    // 'phpEolDegradedWithinDays' => 180,
    // 'phpEolUnhealthyWithinDays' => 90,

    // ---------------------------------------------------------------------
    // Acquire (automated update testing & backups)
    // ---------------------------------------------------------------------

    // Off by default. See docs/acquire-protocol.md.
    // 'acquireEnabled' => false,
    // 'acquirePath' => '_ledge/acquire',

    // Hosts that bundle uploads and callbacks may be sent to. Replaces the
    // default entirely when set.
    // 'acquireAllowedHosts' => ['ledgehq.app', '*.ledgehq.app'],

    // fnmatch patterns of env vars to leave out of the acquisition manifest.
    // The plugin's own LEDGE_* auth material is always excluded (all LEDGE_*
    // variables except LEDGE_SANDBOX_EMAIL_CAPTURE).
    // 'acquireEnvDenylist' => ['DB_*', 'CRAFT_DB_*', '*_PASSWORD*', '*_SECRET*', '*_TOKEN*', '*_API_KEY*'],

    // 'acquireMaxBundleBytes' => 524288000,
    // 'acquireJobTtr' => 3600,
    // Queue priority of the bundle job; lower runs first and Craft's default
    // is 1024, so 15 runs ahead of a resave backlog. Only Craft's database
    // queue honours it; Craft Cloud's SQS queue and other drivers ignore it.
    // To keep Formie notifications ahead of it, set Formie's `queuePriority`
    // below this value.
    // 'acquireJobPriority' => 15,

    // Base URL of the Ledge service used to discover command-signing keys.
    // File-config only (never read from the environment) because it is a
    // trust anchor. You should not need to change this.
    // 'ledgeBaseUrl' => 'https://my.ledgehq.app',

    // ---------------------------------------------------------------------
    // Sandbox email
    // ---------------------------------------------------------------------

    // In a Ledge sandbox (LEDGE_SANDBOX=true), catch the email the site sends
    // and show it on the update run in Ledge instead of sending it. Off leaves
    // mail to the site's own mail settings, so without an environment
    // override of those it sends for real. Set it here (committed, so the
    // sandbox has it) or as LEDGE_SANDBOX_EMAIL_CAPTURE in the site's
    // environment overrides in Ledge. Has no effect outside a sandbox.
    // 'sandboxEmailCapture' => true,
];
