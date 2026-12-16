# Release Notes for Ledge

## 4.22.0 - 2026-12-16
- Added a read-only `_ledge/security` endpoint, authenticated with your existing secret key, to feed Ledge's Security page without affecting `/health`. It never sends file contents, reporting only names, hashes, and the risky lines of server config files.
- Scans the web root and local upload folders for PHP files and server config files (`.htaccess`, `.user.ini`, `web.config`). It also lists backup archives, backup copies, and database dumps in those folders by name, size, and date only, without ever reading them.
- Hashes your entry points, templates, config, and modules so Ledge can compare them against your repository. It also reports admin accounts, PHP's `auto_prepend_file` and `auto_append_file` settings, and the deployed commit when `LEDGE_DEPLOY_SHA` or a `REVISION` file is present.
- Each request builds a fresh, time-limited report with no caching. Only one scan runs at a time, and a second request while one is running gets a 409 with `Retry-After`.
- On by default, and configurable with `securityEnabled`, `securityPath`, `securityFileLimit`, and `securityTimeBudget` (each with a `LEDGE_*` environment variable fallback). Disabling it removes the route so requests return 404.

## 4.21.0 - 2026-12-14
- In a Ledge sandbox, the plugin now catches the email the site sends instead of letting it go out, so Ledge can show it on the update run. With `LEDGE_SANDBOX` set and the new `sandboxEmailCapture` setting on (the default), every mailer on the Symfony mailer bridge, the app mailer and fresh ones such as the one Craft's "Test email settings" builds, sends through a capture transport that writes each message as one JSON file to the directory the Ledge runner names in `LEDGE_SANDBOX_MAIL_DIR`. `send()` still returns `true`. Outside a sandbox, or with the setting off, nothing is registered and mail behaves as the site configures it
- **Behavior change:** a site whose mailer sent real email from the sandbox (an SMTP or API transport in its email settings) no longer does while capture is on. Turn it off with `'sandboxEmailCapture' => false` in `config/ledge.php` or `LEDGE_SANDBOX_EMAIL_CAPTURE=false`, and sandbox mail goes through the site's own mail settings again
- The swap happens in `craft\mail\Mailer::EVENT_BEFORE_PREP` (prepended) and again in `yii\mail\BaseMailer::EVENT_BEFORE_SEND` (prepended, and appended to undo a transport change made by an earlier handler; once every plugin has loaded, the appended check is moved behind the handlers they registered); `useFileTransport` is turned off. The handlers are registered in `Ledge::init()` rather than once Craft has initialised, so mail sent by plugins that load after Ledge is caught. A mailer that isn't on the Symfony bridge is left alone and counted
- Capture fails closed: if a mailer's transport can't be swapped (its `setTransport()` throws), in `EVENT_BEFORE_PREP` or `EVENT_BEFORE_SEND`, the failure is counted and the handler throws `ledgehq\craftledge\mail\SandboxCaptureException`, so that send aborts with an error (Craft catches only transport exceptions around a send) and never reaches the site's own transport, whatever other handlers do; in `sendMultiple()` it stops the remaining messages too
- Each file holds `version`, `id` (a ULID), `captured_at`, `context` (`web` or `console`) and `request_uri`, `message_id`, `subject`, `from`, `to`, `cc`, `bcc`, `reply_to`, `envelope` (`sender`, `recipients`, so Bcc survives), up to 20 selected `headers` (`Date`, `Message-ID`, `List-Unsubscribe`, `X-*` and similar), `html`, `text`, `truncated`, `attachments` (`filename`, `content_type`, `size_bytes`, `inline`; contents are never read, and the size is `null` when it can't be known without reading), `body_unavailable` (`signed or encrypted` when only a signed or encrypted copy of the message is available, see below) and `omitted` (how many addresses, headers or attachments past the limits were left out). The subject and header values are stored as UTF-8 text, with RFC 2047 encoded-words decoded. Limits: subject 1 KB, 100 addresses per field, 20 headers of 1 KB, 50 attachments, HTML 512 KB, text 256 KB, and the encoded file under 900 KB (the HTML, then the text, is cut further, in proportion to how much escaping made it grow)
- DKIM-signed and S/MIME signed or encrypted mail keeps its body, attachments list and Bcc: the mailer signs and encrypts before calling the transport, so the `beforePrep`/`beforeSend` handlers hand each send's Symfony `Email` to the capture transport first, held weakly, and Ledge's final `beforeSend` check, after the site's own handlers, gives an `Email` without a Message-ID one, which the signed or encrypted copy keeps. The transport captures the copy from its `Email` only when the copy has a Message-ID and exactly one handed-over `Email` has the same Message-ID, From, To, Cc, Reply-To and Subject (and Bcc, when the copy still has it). When none or several match, the record keeps the copy's headers and envelope and sets `body_unavailable`, so a body or Bcc is never taken from another message, a cancelled nested send included
- Files are written atomically (temp file and rename) and made `0600` before anything is written to them; if that mode can't be set, the message is discarded and counted as a write failure. At most 20 files wait for upload: counting them and publishing a new one happen under an exclusive `flock()` on `.lock` in the same directory, so parallel PHP-FPM workers and console processes can't overshoot. Past that limit, and when `LEDGE_SANDBOX_MAIL_DIR` is missing or not writable, a message is discarded rather than sent. Discarded messages, write failures, aborted sends and sends by mailers Ledge can't capture are appended to `.events`, one JSON line each (`{"event": "dropped", "reason": "pending_limit"}` or `"spool_unavailable"`, `{"event": "write_failed"}`, `{"event": "write_failed", "reason": "swap_failed"}`, `{"event": "uncaptured", "mailer": "…"}`), naming no address or subject. The capture transport's `send()` never throws: any failure while capturing, Symfony's own envelope and message checks included, is logged as a warning naming only the exception class, and the send still returns normally; the site's own transport is never restored as a fallback
- While capture is on, Yii's "Sending email" log line (category `yii\mail\BaseMailer::send`), which names the subject and recipients, is kept out of the site's logs
- `SandboxMailCapture::status()` reports `supported`, `sandbox`, `enabled`, `active` and `spoolWritable` for the Ledge runner's probe, and `/health` adds `sandboxEmailCaptureSupported: true`
- The acquired environment now keeps `LEDGE_SANDBOX_EMAIL_CAPTURE`, by exact name, so a production opt-out reaches the sandbox. Every other `LEDGE_*` variable is still left out, and `acquireEnvDenylist` still applies to it

## 4.20.0 - 2026-12-14
- `Ledge::isSandbox()` (and `craft.ledge.isSandbox` in Twig) tells a site it is running in a Ledge sandbox, the copy of the site an update test rehearses on, so it can hold back side effects such as payments, CRM syncs, outgoing webhooks or analytics. It reads the `LEDGE_SANDBOX` env var the Ledge runner sets. `CRAFT_ENVIRONMENT` stays `production` in the sandbox, so config keeps behaving as it does on the live site

## 4.19.0 - 2026-12-11
- Ledge can now ask for Craft's update info to be refreshed sooner than the hourly refresh. A health poll that sends `X-Ledge-Refresh-Updates: 1` (after passing the secret key check) refreshes the info once it is five minutes old instead of an hour, still after the response has been sent, still one refresh at a time and still waiting out the 15-minute backoff after a failure. Ledge asks when you press "Check now" and when another of your sites has just reported a critical release, then polls again a minute or two later to read the refreshed info, so a release newly flagged `[CRITICAL]` shows within minutes instead of within the hour
- A poll that asks for a refresh reports `updateRefreshScheduled`: `true` when the refresh will run once the response has gone out, `false` when it won't (the info is under five minutes old, the backoff is running, the version checks just fetched it themselves, or the server can't send the response first, as without `fastcgi_finish_request()`). Ledge polls again only after a refresh that runs. Other polls don't carry the field

## 4.18.1 - 2026-12-10
- LICENSE.md now carries the Craft License text word for word, as the Plugin Store requires
- The documentation URL (`support.docs` and `extra.documentationUrl` in composer.json) is now https://ledgehq.app/docs

## 4.18.0 - 2026-12-01
- The `craftVersion` and `plugins` checks now report `updatesKnown`: `false` when Craft could not say what is pending on this poll, `true` otherwise. When Craft's API can't be reached, its update lookup returns an empty answer (and caches it for five minutes) that reads exactly like "nothing is pending", so every pending and critical update disappeared from the site's report until the API came back. With the flag, Ledge keeps what the last good poll knew. `hasUpdate`, `latestVersion`, `isCritical` and `notes` are reported as before
- `updatesKnown` is decided from the same data the checks report, once per request: `false` when Craft's cache holds that empty answer, when nothing was cached and Craft's API failed to answer, or when the lookup threw. When nothing is cached the checks now make the API call Craft would have made, so they see first-hand whether it answered, which also holds on a cache that keeps nothing
- A poll whose version checks asked Craft's API and got no answer no longer counts as a refresh of Craft's update info. It starts the 15-minute failure backoff instead, so the refresh after the response doesn't repeat a call that failed a moment earlier

## 4.17.1 - 2026-11-30
- Fixed (security): a failed database dump during an acquire run put Craft's backup error into the `acquire.failed` `detail`, the Craft log and the queue's error column. That error quotes the whole backup command, which on PostgreSQL begins `PGPASSWORD='<password>' pg_dump …` (Craft only redacts the double-quoted form), so any `pg_dump` failure sent the database password to Ledge in plaintext and wrote it to the site's logs. Default MySQL was not affected (`--defaults-file`); a custom `backupCommand` using `{password}` was, on either driver
- **Behavior change:** a `dump_failed` `detail` is now `command exited with code <n>: <stderr>` and never includes the command line. The reason code is unchanged
- The configured database password, and one carried in the DSN, are replaced with `[redacted]` in every failure `detail`, raw or in the quote-escaped form Craft puts on a command line. A failure whose message named the password, at any step including `unexpected_error`, is rethrown to the queue as an `AcquireException` with the redacted text, so the queue table and Craft's exception log do not carry it either

## 4.17.0 - 2026-11-30
- The `environment` check now reports the server's distribution as `osName` (for example `Ubuntu 24.04.2 LTS` or `Debian GNU/Linux 12 (bookworm)`), so Ledge can show which OS release a site runs on instead of only its kernel. `os` is unchanged and still carries the kernel string (`Linux 6.8.0-45-generic`)
- The name is `PRETTY_NAME` from `/etc/os-release`, or `NAME` and `VERSION` when there is no pretty name; `/usr/lib/os-release` is read only when `/etc/os-release` does not exist. `osName` is left out of the check entirely when there is nothing to report: a host with no os-release file (macOS, Windows), a file PHP may not read (`open_basedir`, in which case the fallback file is not read either), a file over 64 KB, a file that names nothing, or a name that is not valid UTF-8 or contains control characters. A failed read leaves the check's status, `missing` and `output` exactly as they were, and its warnings never reach the site's error handler
- The name comes from the os-release file PHP can see, so a containerised site normally reports its image's distribution, not the host's

## 4.16.0 - 2026-11-30
- Craft's update info is now refreshed at most hourly by the health poll instead of waiting for someone to open the control panel. Craft caches what its API says about available updates for 24 hours and only re-asks from the CP, so a site nobody logs into kept reporting a release as ordinary for up to a day after its developer flagged it `[CRITICAL]`. The refresh runs after the health response has been sent (php-fpm and FrankenPHP, via `fastcgi_finish_request()`), so a slow or unreachable API never delays a poll; that poll reports the cached info and the next one reports the refreshed info. On servers without `fastcgi_finish_request()` nothing changes and Craft's own daily refresh stands
- The refresh is skipped while Craft's info is under an hour old, and when the version checks found Craft's cache empty and fetched it themselves. Only one refresh runs at a time (Craft mutex `ledge-update-info-refresh`), a failed or empty answer is never cached (Craft's own refresh caches an empty result for five minutes, which would hide every pending update) and backs off for 15 minutes, and a failing cache never costs the poll its answer
- The `craftVersion` and `plugins` checks now report every pending release in `notes`, including releases with empty release notes (their `notes` is `null`). A critical release with no notes was previously left out, so Ledge couldn't tell which release made the update critical
- Same as 5.16.0

## 4.15.0 - 2026-11-30
- Added the plugin icon (`src/icon.svg`): the Ledge wordmark in cream on the orange square. Craft shows it in the control panel under Settings → Plugins, and the Plugin Store uses it for the listing. No code or behavior change
- Same as 5.15.0

## 4.14.0 - 2026-11-24
- **Behavior change:** the acquire bundle upload is retried instead of failing the run on the first error, for every profile. Transport failures with no response (connect errors, resets, timeouts) and HTTP `408`, `429`, `500`, `502`, `503` and `504` are retried, up to 5 attempts in all, waiting 2s, 6s, 18s and 54s, each with ±25% jitter (about 80s in all); a longer `Retry-After` (seconds or HTTP-date) is honoured up to 60s. `413` (`bundle_too_large`), `409` (`run_already_finished`) and every other status, including `403` and `501` (`upload_failed`), stay terminal with the same reason codes. Each attempt reopens the already-encrypted bundle and sends the whole body with the same `Content-Length`; nothing is re-dumped or re-encrypted
- Retries fit inside the upload URL's validity: the job records when the command was accepted (`acceptedAt`, set in `AcquireService`), no retry starts at or after accepted + 55 minutes (`AcquireBundleJob::UPLOAD_DEADLINE_SECONDS`), and each attempt's timeout is clipped to `max(30s, min(600s, time left))`. Jobs queued before upgrading carry no accepted time and upload without the deadline. Independently, no new attempt starts once the time since the first one began would exceed 600s. A run that gives up says why in its `detail`, e.g. `upload target responded with HTTP 503 after 5 attempts`
- Added `acquire.upload_retried` (step `upload`), sent before each retry wait with `{reason, max_attempts, retry_in_ms, upload_attempts, upload_attempt}`; a failed or throwing callback neither fails the job nor uses up an attempt. `acquire.failed` is still sent once, after retries are exhausted or on a terminal status. `reason` is a one-line summary of the attempt, always under 255 characters (`attempt 2/5: HTTP 503 SlowDown, request-id abc123, 412 ms, sent 0/26214400 bytes, retry-after 1`), since `detail.reason` is what Ledge stores as the event's reason; `upload_attempt` is the attempt that just failed, `{attempt, started_at, status, error, curl_errno, error_code, request_id, request_ids, retry_after, duration_ms, bytes_sent, remote_ip, body, retry_in_ms}`, with the S3 `<Code>` parsed from the body, request-id headers only (`x-amz-request-id`, anything containing `request-id` or `amz-id`, `cf-ray`; at most 5) and at most 300 bytes of a non-2xx body. Each event carries one attempt, never the history: Ledge keeps at most 1500 bytes of an event's other `detail` keys after bounding and drops all of them past that, so the plugin keeps that part under 1400 bytes, shedding the attempt's `body`, then `request_ids`, then cutting `error` and `detail` to 120 characters when a worst-case attempt would not fit (a typical S3 `503 SlowDown` attempt fits whole)
- **Behavior change:** an `upload_failed` `acquire.failed` now has `reason` `upload_failed: <summary of the last attempt>` (e.g. `upload_failed: attempt 5/5: HTTP 503 SlowDown, …`) instead of the bare code; Ledge matches `upload_failed` by prefix. Every other code, including the upload step's `bundle_too_large` and `run_already_finished`, keeps the bare code as `reason`, and the status endpoint still records the bare code. Every `acquire.failed` gains `reason_code` with the bare code and whichever of `dump_duration_ms`, `encrypt_duration_ms` and `upload_duration_ms` had been measured, plus `peak_memory_bytes`; a failure at the upload step adds `upload_attempts` and `upload_attempt` (the last attempt, absent when none was made)
- `acquire.completed` (both profiles) keeps its existing keys and adds `encrypt_duration_ms`, `upload_duration_ms`, `upload_attempts` (int) and `peak_memory_bytes`; earlier failed attempts of a run that then succeeded were reported by their own `acquire.upload_retried` events
- Fixed: a transport error during the upload put Guzzle's message, which ends with the full signed `upload_url` including its signature, into the `acquire.failed` `detail` and the Craft log. The URL is now reduced to scheme, host and path everywhere it could appear, and its query string and long values, the callback token and the bundle public key are replaced with `[redacted]` in echoed headers, bodies and messages
- `AcquireException` takes an optional fourth `context` array (the upload carries its `UploadDiagnostics` in `context['upload']`); `BundleUploader::upload()` returns `UploadDiagnostics` and accepts a retry hook, a deadline and extra secrets to redact
- Same as 5.14.0

## 4.13.0 - 2026-11-13
- Added `GET /_ledge/content` (shared-key auth, configurable `contentPath`): content checks for Ledge's accessibility view. Returns `{generatedAt, altSource, images: {total, missingAlt, filenameTitles, volumes: [{handle, name, total, missingAlt, filenameTitles}], samples: {missingAlt, filenameTitles}}}`, each sample `{id, filename, title, volume, url, cpEditUrl}` (`url` is `null` for volumes without public URLs). It is not a health check: nothing is added to `/health` and the health status is unaffected
  - `missingAlt` counts image assets whose alt text is empty or only whitespace. Native alt text is Craft 4's Alternative Text, which is not translatable, so it is read from the asset itself. `contentAltField` (default `null`, native) reads a custom asset field instead; a handle that no checked volume's field layout has is logged and native alt is used, and a volume whose layout lacks the field is checked on native alt. `altSource` reports `native` or the field handle in use
  - `filenameTitles` counts image assets whose title is just the filename: camera and screenshot names (`IMG 4032`, `Dsc 0091`, `Screenshot 2026 01 04 At 10.22.11`), Figma and stock exports, bare numbers, hashes, pasted slugs (`hero-banner-final-v2`), or a title generated from the filename that still carries a revision suffix, stock-site name, date or long number. Deliberately conservative: a readable title generated from a descriptive filename (`team-photo.jpg` → `Team photo`) is not flagged
  - Each image is counted once, in the primary site, whatever the number of sites. Counts are COUNT queries and titles are read in batches of a few columns, never as loaded elements, so large libraries stay cheap; the report is cached for `contentCacheTtl` seconds (default `3600`, `0` = no cache) and `generatedAt` is when it was computed
  - `contentVolumes` (default `null`, all volumes) limits the check to a list of volume handles; unknown handles are logged and skipped. `contentSampleLimit` (default `25`, `0`-`100`) caps each sample list, newest first
  - On by default; `contentEnabled => false` (or `LEDGE_CONTENT_ENABLED=false`) leaves the route unregistered, so a 404 means the feature is off or the plugin predates it. Every option has a `LEDGE_*` env fallback; `LEDGE_CONTENT_VOLUMES` is a comma list. A failure while building the report returns a 503 with an `error` body
- Same as 5.13.0, except where Craft 4 stores native alt text

## 4.12.0 - 2026-11-10
- **Behavior change:** the `phpVersion` check's defaults now follow the time left before end of life instead of the support phase. `phpSecurityOnlyStatus` defaults to `healthy` (was `degraded`) and `phpEolDegradedWithinDays` to `180` (was `null`, off); `phpEolStatus` (`unhealthy`) and `phpEolUnhealthyWithinDays` (`90`) are unchanged. With the defaults a security-only branch is healthy until 180 days before end of life, degraded from 180 days, unhealthy from 90 days, and unhealthy once past end of life. Previously a site went degraded the day active support ended and stayed there for the two years of security fixes; PHP 8.3, for example, now stays healthy until 2027-07-03 and turns degraded on 2027-07-04. Sites that set either option, in `config/ledge.php` or through `LEDGE_PHP_SECURITY_ONLY_STATUS` / `LEDGE_PHP_EOL_DEGRADED_WITHIN_DAYS`, keep their configured behavior; set `phpSecurityOnlyStatus` to `degraded` and `phpEolDegradedWithinDays` to `null` to restore the previous defaults. The check's meta is unchanged: `phase`, `activeSupportUntil`, `securitySupportUntil`, `daysUntilEol` and `thresholds` are still reported. Same as 5.12.0

## 4.11.0 - 2026-11-05
- Added `acquireJobPriority` (default `15`, env `LEDGE_ACQUIRE_JOB_PRIORITY`): the queue priority the acquire bundle job is pushed with. Lower runs first and Craft's default is 1024, so backups and update-test bundles no longer wait behind a backlog such as a large resave. Priority only orders waiting jobs; nothing running is interrupted. Honoured by Craft's database queue; Craft Cloud's SQS queue and other drivers ignore it. **Behavior change:** the job previously used Craft's default (1024), so it now runs ahead of jobs pushed without a priority, including Formie notifications; set Formie's `queuePriority` below this value to keep them first
- Same as 5.11.0. From this release the 4.x and 5.x lines share major.minor version numbers (4.8.0–4.10.0 were skipped to realign)

## 4.7.0 - 2026-10-29
- The `phpVersion` check now trips when the running branch is close to end of life, whatever its phase: `phpEolUnhealthyWithinDays` (default `90`) and `phpEolDegradedWithinDays` (default `null`, off) count days until the branch's security support ends, inclusive, with `LEDGE_*` env fallbacks. The worse of this and the phase status wins. Adds `daysUntilEol` to the check's meta (`null` for an unknown or end-of-life branch) and both values to `thresholds`. Same behavior as 5.10.0. **Behavior change:** sites on PHP 8.2, which reaches end of life on 2026-12-31, report `unhealthy` as soon as they upgrade. Set `phpEolUnhealthyWithinDays` to `null` to keep the previous behavior

## 4.6.0 - 2026-10-22
- Added the `phpVersion` check: the running PHP branch's support phase against php.net's release calendar (`active`, `security`, `eol`, or `unknown` for a branch the plugin does not know yet), with `activeSupportUntil` / `securitySupportUntil` dates. Security-only reports `phpSecurityOnlyStatus` (default `degraded`), end of life reports `phpEolStatus` (default `unhealthy`); both have `LEDGE_*` env fallbacks. Same check and payload shape as the 5.x plugin and the Laravel package

## 4.5.1 - 2026-09-03
- Fixed: a boolean option given a value that is not a recognisable boolean (e.g. `'dependenciesEnabled' => 'enabled'`, or a `$VAR` reference to an unset env var) silently became `false`. It is now logged and the default is kept, matching how invalid ints and status levels are already handled

## 4.5.0 - 2026-09-03
(Ports 5.2.0's dependencies endpoint and everything from 5.6.0 through 5.8.0 to the Craft 4 line.)
- Added `GET /_ledge/dependencies` (shared-key auth, configurable `dependenciesPath`): returns `{composer: [{name, version}], generatedAt, hash}` — the installed Composer package set for Ledge's security-advisory matching. Sourced strictly from Composer's runtime data (`InstalledVersions`), never a lockfile, so it reflects what is actually deployed and dev dependencies are absent on `--no-dev` production installs. On by default (`dependenciesEnabled`); see below for the hash and toggle
- Added `composerLockHash` to the health payload root: SHA-256 of the raw bytes of the project's `composer.lock`, `null` when the file is absent or unreadable. This is a deployment-drift signal for Ledge to compare against the lockfile at the linked repository's branch head; it is deliberately separate from `dependenciesHash`, which fingerprints Composer's runtime data and drives fetch-on-change. Omitted alongside `dependenciesHash` when `dependenciesEnabled` is off
- `GET /_ledge/dependencies` now returns a 503 with an `error` body when Composer's runtime data cannot be read, instead of a 500
- Package normalization is a dedicated `DependenciesService::normalizePackages()` step and is covered by tests that pin the `dependenciesHash` for a fixed inventory
- Every check threshold and status level is now configurable, with a `LEDGE_*` env var fallback for each option. The annotated list of options ships as `src/config.php`; copy it to `config/ledge.php` or run `./craft ledge/publish-config` (`--force` to overwrite). Resolution order for every option: explicit config key → `LEDGE_<KEY_IN_SCREAMING_SNAKE_CASE>` env var → default. Config values may be `$VAR` references (`ledgeBaseUrl` stays file-config only)
- Thresholds are `DegradedAt` / `UnhealthyAt` pairs, inclusive (value ≥ tier), and `null` (env: empty / `off`) disables a tier. New options, defaults matching previous behavior: `diskDegradedAt` 80 / `diskUnhealthyAt` 90 / `diskMinFreeBytes` null (new absolute floor), `memoryDegradedAt` 75 / `memoryUnhealthyAt` 90, `failedLoginsDegradedAt` 10 / `failedLoginsUnhealthyAt` 50, `formieDegradedAt` 1 / `formieUnhealthyAt` 11, `freeformDegradedAt` 1 / `freeformUnhealthyAt` 11, `queueFailedDegradedAt` null / `queueFailedUnhealthyAt` 1, `queueStaleDegradedAt` null / `queueStaleUnhealthyAt` 1. `diskSpaceThreshold` is replaced by the pair. `queueAgeThreshold` is renamed `queueStaleAfter` and `failedLoginWindow` is renamed `failedLoginsWindow` so the names line up with their `DegradedAt` / `UnhealthyAt` pairs; the old keys are no longer read
- Condition checks take a status level (`healthy` / `degraded` / `unhealthy`): `updateAvailableStatus` (default `healthy`) and `criticalUpdateStatus` (`unhealthy`) for the `craftVersion` and `plugins` checks, `devModeStatus` (`degraded`), `missingEnvVarsStatus` (`degraded`), `licenseIssueStatus` (`unhealthy`). Setting `updateAvailableStatus` to `degraded` closes the long-standing "configurable status for non-critical updates" item; the `plugins` check now reports that status whenever any plugin is outdated
- Every check echoes the values it actually used under a `thresholds` key in its result (e.g. `disk.thresholds: {degradedAt, unhealthyAt, minFreeBytes}`, `queue.thresholds: {failed: {...}, stale: {..., ageSeconds}}`, `plugins.thresholds: {updateAvailableStatus, criticalUpdateStatus}`), so Ledge can display the rule alongside the result instead of assuming defaults. Additive; absent on older plugin versions
- The dependencies endpoint can now be turned off with `dependenciesEnabled` / `LEDGE_DEPENDENCIES_ENABLED=false` (default on). While off the route is not registered (404) and the health payload omits `dependenciesHash` and `composerLockHash`
- `LEDGE_DISABLED_CHECKS` (comma-separated check names) disables checks from the environment when `enabledChecks` is not set in the config file
- **Breaking:** the health, dependencies, and uris endpoints no longer accept the shared key as a `?key=` query parameter by default; the `X-Ledge-Key` header is the only method out of the box, so the key never lands in URLs or access logs. Opt back in with `allowQueryKey => true` (env `LEDGE_ALLOW_QUERY_KEY=true`) for clients that cannot send headers. Cache-busting query strings that do not carry the key keep working. The three endpoints now share one validator (`AuthenticatesWithSecretKey`) instead of three copies
- Added `keyHeader` (default `X-Ledge-Key`, env `LEDGE_KEY_HEADER`): the request header every Ledge endpoint, acquire included, reads the shared secret from; and `queryKeyParam` (default `key`, env `LEDGE_QUERY_KEY_PARAM`): the query parameter name used when `allowQueryKey` is on
- Invalid option values (an unknown status level, a percentage over 100, a negative count) are now logged and replaced by the default instead of being passed through to the checks
- `acquireEnabled => false` and `urisEnabled => false` in the config file now win over `LEDGE_ACQUIRE_ENABLED=true` / `LEDGE_URIS_ENABLED=true`, matching the config-beats-env rule every other option follows. Previously the env var could re-enable a capability the config file had turned off
- `ledge/generate-key` now writes only `LEDGE_SECRET_KEY` to `.env`; the commented-out block of optional env vars it used to append is gone, since `src/config.php` is the reference for every option
- The queue check now reports both failed and stale problems in one message when both apply, instead of only the first
- `/health` root now includes `dependenciesHash`: the same SHA-256 that `GET /_ledge/dependencies` returns as `hash`, computed over the installed Composer package set. Ledge can compare it against the last value it stored and only fetch the full package list when it changes, instead of polling the dependencies endpoint on a schedule or inlining a few hundred packages into every health poll. `null` if the inventory cannot be read; absent on older plugin versions. Package enumeration moved to a shared `DependenciesService` so both places hash identical input

## 4.4.0 - 2026-08-28
- The bundle manifest and `GET /_ledge/uris` now include `sites`: every Craft site as `{handle, primary, enabled, language, baseUrl, host, path}`, with `baseUrl` resolved (aliases/env vars expanded) and `host`/`path` pre-split from it (`example.com` + `/fr` for a path-mounted site, `fr.example.com` + `/` for a host-distinguished one) so a consumer can re-home sites onto sandbox hosts without re-parsing. Previously `uris` carried only a `site` handle with nothing to resolve it against, so consumers requested every URI under the primary site's host and non-primary-only pages on multi-site installs (e.g. French-only entries) showed up as 404s. Additive and absent on older plugins; the `sites` fact is omitted (never emitted empty) on enumeration failure the same way `uris` is, and consumers must treat absence as single-site

## 4.3.0 - 2026-08-19
- The `craftVersion` check and each entry in `plugins.installed`/`plugins.outdated` now include `updateStatus`: the raw status string from Craft's update info (`eligible` / `expired` / `breakpoint`), or `null` when update info is unavailable. `expired` means an update exists but the license's one-year update window has lapsed (`craft update` would silently skip the package) — distinct from `licenseKeyStatus`, which stays `valid` in that case. Lets Ledge badge expired packages and exclude them from update runs instead of discovering the skip after a no-op update (ported from 5.4.0)

## 4.2.0 - 2026-08-18
- `/health` root now includes `cpUrl`: the site's control panel base URL (`UrlHelper::cpUrl()` with the trailing slash trimmed), so Ledge can render an "Open Control Panel" button instead of guessing `/admin`. Craft's helper handles a renamed `cpTrigger`, a `baseCpUrl` on a different domain, and `cpTrigger: null`. The value only appears in the key-authenticated health payload, so an obscured CP trigger is not exposed publicly; its presence doubles as the capability signal (absent on older plugin versions; ported from 5.3.0)

## 4.1.4 - 2026-07-16
- `ledge/default/generate-key` now also appends the other Ledge env options to `.env` as commented-out lines with their defaults (`LEDGE_ACQUIRE_ENABLED`, `LEDGE_ACQUIRE_ALLOWED_HOSTS`, `LEDGE_ACQUIRE_ENV_DENYLIST`, `LEDGE_URIS_ENABLED`), skipping any already present, so the available toggles are discoverable at setup time (ported from 5.2.4)

## 4.1.3 - 2026-07-14
- The acquire host allowlist now defaults to `['ledgehq.app', '*.ledgehq.app']`, so acquire + backups work against the Ledge service out of the box once `acquireEnabled` is on (previously an empty allowlist rejected every command). Setting `acquireAllowedHosts` or `LEDGE_ACQUIRE_ALLOWED_HOSTS` still replaces the default entirely (ported from 5.2.3)

## 4.1.2 - 2026-07-14
- Plugin critical updates now report the `plugins` check as `unhealthy` instead of `degraded`, matching the urgency of the Craft CP's critical-update banner (and the `craftVersion` check's existing behavior for critical Craft updates; ported from 5.2.2)

## 4.1.1 - 2026-07-14
- Craft and plugin version checks now flag critical updates the same way the Craft control panel does (`Update::getHasCritical()`, any release between installed and latest), instead of only checking the latest release's `critical` flag. Previously a site could show Craft's red "A critical update is available" banner while Ledge reported `isCritical: false` because the newest release itself wasn't critical (ported from 5.2.1)

## 4.1.0 - 2026-07-07
- Ported the acquire + backup capability from the 5.x line to Craft 4 / PHP 8.0.2 (feature parity; same wire protocol)
- Added the acquire capability: Ledge can command the site to produce an encrypted bundle (full DB dump + env manifest) and push it to object storage for automated update testing
  - Off by default: the whole capability is gated behind an `acquireEnabled` setting (env fallback `LEDGE_ACQUIRE_ENABLED`); while disabled the acquire routes are not registered (404) and the plugin behaves exactly as before
  - `POST /_ledge/acquire` accepts Ed25519-signed commands (`{command, signature}`, detached signature over canonical JSON minus `callback_token`); signing keys are discovered from Ledge's `/.well-known/ledge-keys` keyset (keyed by `key_id`) — the keyset base URL (`ledgeBaseUrl`) is file-config only and never derived from a command. Learned key pins never expire: a known `key_id` is never re-mapped to different key material (rotation = new `key_id`); only the fetched-keyset discovery cache has a TTL (24h)
  - Verification chain: shared key → key discovery → signature → expiry → replay protection (seen `run_id`s tracked in Craft's cache with a TTL of the command's validity window — no database table) → host allowlist (`acquireAllowedHosts`) for both `upload_url` and `callback_url`; failures return machine-readable reasons and are logged; with no allowlist configured every command is rejected
  - Bundling runs as `AcquireBundleJob` on Craft's queue: preflight (dump command, disk headroom, tmp dir, sodium) → `mysqldump` via Craft's backup pipeline → env/facts manifest (all env vars by default, narrowed by an operator-configured `acquireEnvDenylist`; the plugin's own `LEDGE_*` auth material is always excluded; plus a complete `uris` list of every crawlable URL enumerated across all URL-enabled element types and sites via Craft's element API, so the runner can crawl for regressions without raw SQL) → gzipped tar encrypted with a sealed-key + secretstream construction to the command's `bundle_pubkey` → streamed PUT to `upload_url`; temp files cleaned up on success and failure
  - Best-effort bearer-authenticated callbacks (`acquire.accepted|started|progress|completed|failed`) plus a `GET /_ledge/acquire/<run_id>` status endpoint as pull fallback (run state is cache-backed, ~24h TTL — the plugin keeps no persistent run history; Ledge is the system of record)
  - See `docs/acquire-protocol.md` for the wire protocol, bundle format, and signing snippets
  - `profile: "backup"` — the same signed command, verification, encryption, and signed-upload flow produce a scheduled backup instead of an update-test bundle. The backup bundle is **the database and nothing else** (`dump.sql` only): no env manifest, no metadata sidecar, no project config — the env manifest that packages potentially secret-bearing environment variables is `full`-only and is never built for backups. The bare dump still restores (Craft's project config + schema version live inside the dump). Backup runs report richer `acquire.completed` telemetry (`compressed_size`, `uncompressed_size`, `dump_duration_ms`, `table_count`, `sha256`) — sizes/timing only, no site data. Distinct `run_id`s queue independently; the replay guard only fires on a repeated `run_id`
- Added `GET /_ledge/uris` (shared-key auth, configurable `urisPath`): returns `{count, uris}` — the site's complete crawlable public URL map (`{uri, site, section}` across all URL-enabled element types and sites) on demand, so Ledge can fetch it without triggering an acquisition and decide which pages to check. Off by default (it exposes the full public URL map, including live-but-unlinked pages); enable via `urisEnabled` / `LEDGE_URIS_ENABLED`, while disabled the route is a 404. Enumeration is a reusable `AcquireService::getPublicUris()` method, shared with the `full`-profile bundle manifest
- `/health` root now includes: `platform` (`{name: "craftcms", version, edition}` so Ledge can identify the site type/version without digging into the checks), the project-config `configVersion` (staleness signal for open update PRs), `acquireEnabled` (whether acquire is configured and runnable on this site, so Ledge knows per-project whether it can issue acquire commands), and `backupProfileSupported` (advertises backup-profile support so Ledge can gate scheduling on it)
- Added a PHPUnit test suite covering the acquire protocol core (`composer test`)

## 4.0.7.2 - 2026-07-07
- Queue check now resolves the queue's effective `channel` the way Craft does internally (falling back to the application component ID when `Queue::$channel` is null) instead of reading the public `$channel` property directly. Previously the property was `null`, so the stale-jobs query filtered on an empty channel and matched no rows — reporting `stale: 0` and `healthy` even when hundreds of jobs were stuck
- Queue check now also flags reserved-but-abandoned jobs as stale (a job whose reservation has expired, `timeUpdated + ttr <= now`), not just jobs that were never reserved

## 4.0.7 - 2026-06-15
- Health endpoint now sends no-cache headers so it is never served from Craft Cloud's static page cache

## 4.0.6 - 2026-06-11
- Formie check now excludes trashed (soft-deleted) sent notifications from its failed-notification count by joining `elements` and filtering on `dateDeleted`, so resolving failures by trashing them in the Formie control panel clears the check

## 4.0.5 - 2026-06-02
- Environment check no longer reports a var as missing when another scanned config file resolves it (cross-file resolution)
- Freeform and environment checks now explicitly null-guard `Freeform::getInstance()` / `Ledge::getInstance()` and report a clearer degraded result on cold-path failures instead of relying on the outer `Throwable` catch

## 4.0.4 - 2026-06-02
- Freeform check now reads error counts from Freeform's logs via `LoggerService` (`getCombinedLogLineCount(['error'])`) instead of querying nonexistent `freeform_*` tables, fixing the bogus `degraded` "Unable to query Freeform data" result; per-log line totals are reported in the output as context

## 4.0.3 - 2026-06-02
- License check now reads real plugin statuses via `Plugins::getPluginInfo()` (richer per-plugin metadata than `$plugin->licenseKeyStatus` alone)
- Craft license status now read from the `licenseInfo` cache (`App::CACHE_KEY_LICENSE_INFO`) instead of a nonexistent cache key, fixing the bogus `status: false`
- Plugin `licenseKeyStatus` of `unknown` is now resolved to `none` (no license key) or `unverified` (key present but not yet validated by Craft)
- Craft license `mismatched`/`astray` statuses now flag the check as unhealthy (previously only `invalid` did)
- Licensed edition is now read from the `licenseInfo` cache (a string) rather than `getLicensedEdition()`; a mismatch between the licensed and running edition still flags the check unhealthy
- Per-plugin output now includes version, licensed edition, active edition, trial flag, license issues, and last-checked timestamp; the raw license key is intentionally excluded (a `hasLicenseKey` boolean is reported instead)
- Environment check now treats a referenced var as defined when its `CRAFT_`-prefixed equivalent is set (or vice versa), preventing false positives for sites using `CRAFT_DB_*` style env vars
- Environment check returns `degraded` instead of `unhealthy` when variables are referenced but not defined
- Added an `ignoredEnvVars` setting to suppress specific environment variables from the check
- `craftVersion` check now wraps edition retrieval in try/catch, returning a `degraded` "Check unavailable" result on failure instead of bubbling the exception

## 4.0.0 - 2026-05-27
- Renamed plugin from Pulse to Ledge
- Versioning now tracks the Craft major version (this is the Craft 4 line; see the `5.x` branch for Craft 5)
- Requires Craft CMS 4 and PHP 8.0.2+
- Package renamed to `ledgehq/ledge-craft` (previously `borders-dev/craft-pulse`)
- Namespace changed to `ledgehq\craftledge`; main class is now `Ledge`
- Plugin handle changed to `ledge` (config file is now `config/ledge.php`)
- Auth env var is now `LEDGE_SECRET_KEY`, header is `X-Ledge-Key`, default endpoint is `/_ledge/health`
- Each health check now runs inside its own try/catch; a failing check returns a "Check unavailable" result instead of bringing down the endpoint
- Added a service-level try/catch backstop in `HealthService` so unexpected exceptions can never 500 the response
- Exception messages no longer appear in the response body (they could leak DSN fragments and other sensitive detail); details are written to `Craft::error()` instead
- `/health` now returns `503` when the overall status is `unhealthy` (previously always `200`); `healthy` and `degraded` still return `200`
- Cleaned up the 401 response in `HealthController::beforeAction` to use idiomatic Yii response data flow
- Fix queue check accessing `$queue->channel` as a property instead of calling it as a method

## 0.5.3 - 2026-05-27
- Fix queue check: detect stale jobs via direct DB query (previously `timePushed` was not exposed by `getJobInfo()`)
- Replace stuck threshold with configurable `queueAgeThreshold` (default 5 minutes)
- Switch from CP settings page to `config/pulse.php` config file

## 0.5.2 - 2026-02-03
- Run `./craft pulse/generate-key` to generate a key and save it to your `.env` file automatically
- Always return 200 HTTP code on the endpoint

## 0.5.1 - 2026-01-29
- Omit formie/freeform checks from response when plugin not installed
- Include full release notes for all versions between current and latest
- Non-critical Craft/plugin updates now report healthy instead of degraded

## 0.5.0 - 2026-01-29
- Drop Craft 3 support (use v3 branch / 1.x releases for Craft 3)
- Restore typed properties on plugin class and controller
- Remove Craft 3 compatibility shims
- Remove Freeform 3 support (Freeform 4+ only)
- Use `App::parseEnv()` and `App::env()` instead of deprecated `Craft::parseEnv()`
- Normalize edition values for consistent JSON output across Craft 4/5
- Require Craft 4.0+ or 5.0+

## 0.4.0 - 2026-01-28
- Split combined "forms" check into separate "formie" and "freeform" checks
- Return degraded status when form plugin data cannot be queried

## 0.3.3 - 2026-01-28
- Set plugin display name to "Pulse"

## 0.3.2 - 2026-01-28
- Only report degraded status for plugins with critical updates
- Add OS version and database version to environment check

## 0.3.1 - 2026-01-28
- Change default endpoint from `/health` to `/_pulse/health`

## 0.2.1 - 2026-01-28
- Remove type declarations from plugin properties for Craft 3 compatibility
- Remove type declaration from `$allowAnonymous` controller property for Craft 3 compatibility
- Add `method_exists()` check for `onInit()` (not available in Craft 3)
- Use `setComponents()` for Craft 3 component registration compatibility
- Fix `getSecretKey()` to properly detect missing env var
- Improve error messages for authentication failures
- Add Freeform 3 support using native Freeform APIs with error details in response
- Remove time window filter from form checks (report all errors)

## 0.2.0 - 2026-01-28
- Add Craft 3.7+ support
- Add `method_exists()` check for `getLicensedEdition()` (not available in Craft 3)

## 0.1.0 - 2026-01-28
- Initial release
- Health endpoint with secret key authentication
- Database connectivity check
- Queue monitoring (pending, stuck, failed jobs)
- Disk space monitoring
- Memory usage monitoring
- Craft CMS version check with update detection
- Plugin version check with update detection
- Debug mode detection
- Failed login attempt monitoring
- License status check
- Environment variable validation
- Form plugin monitoring (Formie/Freeform failed notifications)
- Craft 4 and 5 support
- PHP 8.0.2+ support
