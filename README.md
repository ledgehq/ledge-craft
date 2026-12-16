# Ledge

The missing Craft CMS updater: sandbox-tested updates delivered as pull requests, plus health, uptime and scheduled task monitoring.

[![Watch a 14-minute walkthrough of Ledge](https://cdn.loom.com/sessions/thumbnails/46a9abc660cf4a4da0d36486683657fe-87525073fd5a9e5b.gif)](https://www.loom.com/share/46a9abc660cf4a4da0d36486683657fe)

[Watch a 14-minute walkthrough](https://www.loom.com/share/46a9abc660cf4a4da0d36486683657fe) of updates, health checks, alerts and backups.

## Requirements

This plugin requires Craft CMS 4.0.0 or later, and PHP 8.0.2 or later.

> For Craft CMS 5, install the `5.x` line.

## Installation

You can install this plugin from the Plugin Store or with Composer.

#### From the Plugin Store

Go to the Plugin Store in your project’s Control Panel and search for “Ledge”. Then press “Install”.

#### With Composer

Open your terminal and run the following commands:

```bash
# go to the project directory
cd /path/to/my-project.test

# tell Composer to load the plugin
composer require ledgehq/ledge-craft

# tell Craft to install the plugin
./craft plugin/install ledge

# generate a secret key for the health endpoint
./craft ledge/generate-key
```

## Configuration

Ledge requires a secret key to authenticate requests to the `/_ledge/health` endpoint. You can either:

- Run `./craft ledge/generate-key` to generate a key and save it to your `.env` file automatically
- Add your own key to `.env` manually: `LEDGE_SECRET_KEY=your-secret-key`

The health endpoint can then be accessed by including the key in the `X-Ledge-Key` header:

```bash
curl -H "X-Ledge-Key: your-secret-key" https://your-site.com/_ledge/health
```

The header is the only accepted method by default, which keeps the key out of URLs and access logs. The header name is configurable with `keyHeader` (or `LEDGE_KEY_HEADER`). If a client cannot send headers, set `allowQueryKey` to `true` (or `LEDGE_ALLOW_QUERY_KEY=true`) to also accept a `?key=` query parameter; the parameter name is configurable with `queryKeyParam`.

### Connect the site to Ledge

Add the site in [Ledge](https://my.ledgehq.app) with a health check. The health check URL fills in as your site's URL followed by `/_ledge/health`; paste the key from above as its secret key and save. The [install guide](https://ledgehq.app/docs/craft/install) walks through it, including turning on update runs and backups.

The endpoint is plain JSON behind the key, so your own monitoring can poll it as well. It answers `200` when the site is healthy or degraded and `503` when any check is unhealthy. A missing or wrong key gets `401`.

### Options

Every threshold, status level, endpoint path, and toggle is configurable. The annotated list of options with their defaults lives in [src/config.php](src/config.php). To customise, copy it to `config/ledge.php` in your project, or run:

```bash
./craft ledge/publish-config
```

Each option resolves in the same order: an explicit key in `config/ledge.php` wins, then the matching `LEDGE_*` env var, then the default. The env var name is the option name in SCREAMING_SNAKE_CASE, so `diskUnhealthyAt` reads `LEDGE_DISK_UNHEALTHY_AT`. Config values may also be `$VAR` references. `ledgeBaseUrl` is the one exception and is never read from the environment.

Thresholds come in `DegradedAt` / `UnhealthyAt` pairs. A check trips a tier when its measured value is greater than or equal to that tier. Set a tier to `null` (or its env var to empty or `off`) to disable it. Checks that report a condition rather than a number (`devMode`, missing env vars, license issues, available updates, the PHP support phase) take a status level instead: `healthy`, `degraded`, or `unhealthy`.

```php
// config/ledge.php
return [
    'diskDegradedAt' => 85,
    'diskUnhealthyAt' => 95,
    'diskMinFreeBytes' => 10 * 1024 ** 3,
    'updateAvailableStatus' => 'degraded',
    'enabledChecks' => ['freeform' => false],
];
```

```bash
# or, in .env
LEDGE_DISK_UNHEALTHY_AT=95
LEDGE_DISABLED_CHECKS=freeform
```

Every check echoes the values it actually used under a `thresholds` key in its result, so Ledge can show why a site tripped rather than assuming the defaults.

## Checks

| Check | What it reports |
|---|---|
| `database` | Connectivity and response time |
| `queue` | Failed and stale jobs on Craft's queue |
| `disk` | Usage of the `@storage` volume, plus an optional absolute free-bytes floor |
| `memory` | PHP memory usage against `memory_limit` |
| `craftVersion` | Available and critical Craft updates, with the license's update eligibility |
| `plugins` | Installed plugins with available or critical updates |
| `debugMode` | `devMode` and `allowAdminChanges` |
| `failedLogins` | Users with failed login attempts inside `failedLoginsWindow` |
| `license` | Craft and plugin license status |
| `environment` | Env vars referenced from config files that are not defined |
| `formie` | Failed Formie notifications (when Formie is installed) |
| `freeform` | Freeform error log lines (when Freeform is installed) |
| `phpVersion` | Support phase of the running PHP branch (`active`, `security`, `eol`) against php.net's release calendar, and days until its end of life (`degraded` within 180 and `unhealthy` within 90 by default) |

Turn a check off with `enabledChecks` or `LEDGE_DISABLED_CHECKS`.

## Dependencies

The shared key also unlocks `GET /_ledge/dependencies`, which returns the installed Composer package set (`{composer: [{name, version}], generatedAt, hash}`) so the Ledge service can match your site against published security advisories. It reads Composer's runtime data rather than `composer.lock`, so it reflects what is actually deployed and omits dev packages on `--no-dev` installs. It is on by default; it exposes the same class of information the health payload's plugin check already does.

The health payload includes the same `hash` as `dependenciesHash`, so the service only fetches the full package list when it changes. It also carries `composerLockHash`, the SHA-256 of the raw bytes of the project's `composer.lock` (`null` when the file is absent or unreadable), so the service can tell whether what is deployed matches the lockfile committed to the linked repository. The path is configurable with `dependenciesPath` (default `_ledge/dependencies`), and the endpoint can be turned off with `dependenciesEnabled` / `LEDGE_DEPENDENCIES_ENABLED=false`, in which case the route is a 404 and both hashes are omitted from the health payload.

## Content checks

`GET /_ledge/content` (same shared key) reports two accessibility problems with image assets, for Ledge's accessibility view. It is not a health check: it never appears in `/health` and never changes the health status.

- **Missing alt text**: images whose alt text is empty or only whitespace. By default this reads Craft's native Alternative Text; set `contentAltField` to the handle of an asset field if your alt text lives in a custom field.
- **Filename titles**: images whose title is just the filename, such as `IMG 4032`, `Dsc 0091`, `hero-banner-final-v2` or `Screenshot 2026 01 04 At 10.22.11`. The check is conservative: a readable title generated from a descriptive filename (`team-photo.jpg` → `Team photo`) is not flagged.

```json
{
  "generatedAt": "2026-11-13T10:00:00+00:00",
  "altSource": "native",
  "images": {
    "total": 1930,
    "missingAlt": 412,
    "filenameTitles": 77,
    "volumes": [{"handle": "images", "name": "Images", "total": 1200, "missingAlt": 300, "filenameTitles": 40}],
    "samples": {
      "missingAlt": [{"id": 123, "filename": "a.jpg", "title": "A", "volume": "images", "url": "https://…", "cpEditUrl": "https://…"}],
      "filenameTitles": []
    }
  }
}
```

Each image is counted once, in the primary site, however many sites you have. Samples are the newest affected images, up to `contentSampleLimit` (default 25) per list; `url` is `null` for volumes without public URLs. The report is cached for `contentCacheTtl` seconds (default 3600), so `generatedAt` is when it was computed. Limit the check to some volumes with `contentVolumes` (or `LEDGE_CONTENT_VOLUMES=images,photos`), change the path with `contentPath`, or turn it off with `contentEnabled` / `LEDGE_CONTENT_ENABLED=false`, which makes the route a 404.

## Security report

`GET /_ledge/security` (same shared key) feeds Ledge's Security page. It is read-only and not a health check: it never appears in `/health` and never changes the health status. It reports:

- PHP files (`.php`, `.phtml`, `.phar` and similar, or names like `x.php.jpg`) in the web root and in local upload folders, with their size, modified time and sha256. A PHP file in Craft's published resources folder (`cpresources`) names the identical file under `vendor/` it was copied from, when there is one.
- Database dumps (`.sql`, `.sql.gz`, `.dump`…), backups and leftover copies (`.bak`, `.old`, `.orig`, `.db`) and archives (`.zip`, `.tar.gz`…) in the web root and local upload folders, by name, size and modified time only; they are never opened. Precompressed static assets such as `app.js.gz` and `Thumbs.db` are left out.
- `.htaccess`, `.user.ini` and `web.config` files, and only the lines in them that change how PHP runs (`auto_prepend_file`, `AddHandler`, `SetHandler`, `php_value` and similar).
- The sha256 of the entry points (`web/index.php`, `craft`, `bootstrap.php`, `.htaccess`, `.user.ini`) and of your own templates, `config/*.php` and `modules/`, so Ledge can compare them with your repository. File contents are never sent.
- Admin accounts (id, username, email, created, last login), PHP's `auto_prepend_file` / `auto_append_file`, and the deployed commit when `LEDGE_DEPLOY_SHA` or a `REVISION` file in the project root names it.

Paths are relative to the project root. Symlinked folders are never followed, except package folders in `vendor/` (Composer path repositories) when matching published resources, and symlinked files are listed but never read. The report stops after `securityTimeBudget` seconds (default 20) or `securityFileLimit` entries per folder (default 100000), and `sections` says which parts finished (`ok`), were cut short (`partial`) or failed. Nothing is cached: every request builds a fresh report, one at a time, and a request while one is running gets `409` with `{"code": "scan_busy"}` and a `Retry-After` of `securityTimeBudget` seconds. Change the path with `securityPath`, or turn it off with `securityEnabled` / `LEDGE_SECURITY_ENABLED=false`, which makes the route a 404.

## Detecting a Ledge sandbox

When Ledge tests an update, it runs a copy of your site in a sandbox. The sandbox keeps `CRAFT_ENVIRONMENT` set to `production`, so your config behaves exactly as it does on the live site. To hold back side effects there (email sent outside Craft's mailer, payments, CRM or ERP syncs, outgoing webhooks, scheduled imports, search indexing), check for the sandbox:

```php
use ledgehq\craftledge\Ledge;

if (Ledge::isSandbox()) {
    return; // don't push this order to the ERP from a rehearsal
}
```

In Twig, `craft.ledge.isSandbox` keeps analytics, chat widgets and tracking pixels off preview pages:

```twig
{% if not craft.ledge.isSandbox %}
    {# analytics snippet #}
{% endif %}
```

Both read the `LEDGE_SANDBOX` env var, which the Ledge runner sets to `true` for web requests, console commands and queue jobs in the sandbox, so code that can't depend on the plugin can check `getenv('LEDGE_SANDBOX')` directly. Guard side effects rather than whole features: everything you skip in the sandbox is something the update test no longer checks.

### Sandbox email

Ledge catches the email your site sends in the sandbox and shows it on the update run, so you can submit a form or place a test order in the preview and read the notification before you approve the pull request. Nothing is delivered: every mailer built on Craft's mailer (the app mailer, and a fresh one such as the one "Test email settings" builds) sends through a capture transport that writes each message to a file Ledge collects, and `send()` still returns `true`, so the site carries on as if it had sent. Attachments are listed by name, type and size; their contents are never read or kept. DKIM-signed and S/MIME signed or encrypted mail is captured as it was before signing, with its body and Bcc, when Ledge can tell exactly which message it is; otherwise it is kept as headers and recipients only. When Craft's `testToEmailAddress` is set, the capture shows the rewritten recipients. A message that can't be captured is discarded and counted, never sent. If Ledge can't put its capture transport on a mailer at all, the send aborts with an error (a `SandboxCaptureException`) rather than go out through your own mail settings.

Capture is on by default. To let sandbox mail go through your own mail settings instead (your own test inbox, through an environment override of your mail settings; without one it sends for real), turn it off:

```php
// config/ledge.php (committed, so the sandbox has it)
return [
    'sandboxEmailCapture' => false,
];
```

or set `LEDGE_SANDBOX_EMAIL_CAPTURE=false` as an environment override on the site in Ledge. Setting it in production's environment also works once production runs this release: the acquired environment drops every other `LEDGE_*` variable but carries this one. The setting does nothing outside a sandbox.

Mail is caught when it goes through a Yii or Craft mailer on the Symfony mailer bridge in the normal way. It is not caught when:

- the mail is sent before Ledge loads: from a module bootstrapped in `config/app.php`, or from the `init()` of a plugin whose handle sorts before `ledge`;
- code calls the Symfony mailer directly (`getSymfonyMailer()->send()` on Craft 4), or a mailer class overrides `send()`, `sendMessage()` or `beforeSend()` to deliver the mail itself;
- a `beforeSend` handler attached after Craft has finished loading plugins swaps the transport back (handlers attached while plugins load run before Ledge's final check), or, on a mailer that isn't Craft's, an instance-level `beforeSend` handler or a class-level one on a mailer subclass stops the event before Ledge's handlers run (Craft's mailer swaps earlier, in `beforePrep`, so stopping the event alone doesn't apply to it). On any mailer, Craft's included, an instance-level or `craft\mail\Mailer`-level `beforeSend` handler that swaps the transport back and sets `handled = true` also bypasses Ledge's final check, as does a handler that stops `beforePrep` as well as `beforeSend` (for example a wildcard `before*` instance handler setting `handled`);
- the mailer isn't on the Symfony bridge (Ledge counts these sends and leaves them alone), or the mail is sent without Craft's mailer at all, through a provider's API SDK, PHPMailer or PHP's `mail()`. Guard those with `Ledge::isSandbox()`.

## Acquire (automated update testing & backups)

Beyond `/health`, Ledge can act as an **acquisition agent**: on a signed command from the Ledge service, the plugin produces an encrypted bundle of the site (a database dump — plus an environment + crawlable-URL manifest for update-test runs) and uploads it to object storage. This powers automated "does this update break the site?" testing and scheduled database backups.

This capability is **off by default** and higher-privilege than `/health`: every command must carry an Ed25519 signature (verified against Ledge's published keyset) on top of the shared key, and nothing is registered until an operator opts in. To enable it:

```php
// config/ledge.php
return [
    'secretKey' => '$LEDGE_SECRET_KEY',
    'acquireEnabled' => true, // or LEDGE_ACQUIRE_ENABLED=true
];
```

Bundle uploads and callbacks may only be sent to allowlisted hosts; the allowlist defaults to `['ledgehq.app', '*.ledgehq.app']` and can be overridden with `acquireAllowedHosts` (or `LEDGE_ACQUIRE_ALLOWED_HOSTS`) for self-hosted or dev setups.

While disabled, the acquire routes return `404` and the plugin behaves exactly as a health-only install. A companion opt-in endpoint, `GET /_ledge/uris` (enabled with `urisEnabled` / `LEDGE_URIS_ENABLED`), returns the site's crawlable public URL map on demand.

Acquire builds the database dump with `mysqldump` or `pg_dump` (or Craft's `backupCommand` if you've set one), so the dump tool must be on the queue worker's `PATH`. **Craft Cloud doesn't include `mysqldump`**, so acquire, and with it update testing and backups, doesn't work on Craft Cloud. Leave `acquireEnabled` off there. `/health` works as usual.

See [docs/acquire-protocol.md](docs/acquire-protocol.md) for the full wire protocol, bundle format, callback events, and command-signing snippets.
