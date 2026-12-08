# Erugo Custom r5 — regression remediation and deployment audit

Build: `erugo-custom:2026-12-08-r5` | Baseline: supplied maintainer archive + r4.

**Status: source-level remediation candidate, not runtime-certified.** This package is not the official upstream release. No connected app source has been changed. No live server was accessed. All findings below have a targeted implementation; limits and unexecuted tests are explicitly identified.

## Findings and implementation

| # | Finding | r5 implementation | Remaining qualification |
|---|---|---|---|
| 1 | Stale antivirus cleanup can delete a finalized file | UploadAntivirus no longer deletes file rows or bytes on scan rejection; fresh temporary ownership and complete session membership checks; user/upload locks shared with tus proxy; transactional new-share publication | Offline stale-state reproduction passes. Existing upstream add/replace/live-share filesystem operations are not a fully atomic multi-resource transaction. |
| 2 | Scanner outage destroys uploads | Persistent clean/skipped/infected/unavailable/invalid_response verdicts; 30-second retry schedule; 503 pending retains temporary uploads; browser retries completed IDs | Standard share UI retains retry callback in current page memory, not across page reloads. Other upload UIs and native clients can retry their original finalization request with completed IDs; long outages can require manual retry. ConvertX's one-shot multipart request must be resent if it receives an error. Retention subject to existing seven-day cleanup and upload-limit cleanup. |
| 3 | PHP-FPM exhaustion during antivirus scans | Dedicated supervised CLI scanner, bounded scan timeout (120s default, 5–600s), dedicated finalization pool (2 workers) and legacy integration pool (2 workers); retain upstream normal pool (5 workers) | ConvertX remains synchronous intentionally. Its pool can still queue requests; normal pool isolated from scanner calls, not from shared CPU/disk/database resource pressure. Full container load test required. |
| 4 | Web/native reverse-share inconsistency | Shared ReverseShareFinalization service; explicit optional reverse_share_invite_id, expiry, ownership, finished checks, invite lock, transactional completion | Legacy native clients omitting the ID retain automatic association if exactly one active invite; ambiguous active invites return 409 rather than guessing. Explicit null means normal share for an authenticated non-guest. This compatibility choice retains the single-invite ambiguity for older native clients. |
| 5 | Incomplete private-share session recovery | Sign-in recovery available even when UI thinks logged in; retain share and reload after correct account signs in | Browser/passkey runtime needs staging test. Reverse share remains private. |
| 6 | 24-hour invitation locks | OS flock automatically released on process death, upstream 600s cache lock retained for compatibility | A crash can still leave the short cache lock for up to 10 minutes. A pre-existing r4 24-hour cache lock can survive upgrade; do not forcibly clear a live lock. |
| 7 | ConvertX bypasses limits | Enforce administrator maximum share size (413 on oversized request) and clamp configured expiry to positive administrator maximum | Legitimate requests within configured limits keep the old success schema. This intentionally rejects requests previously allowed above policy. |
| 8 | HEAD/ETag resume inconsistency | HEAD metadata ETag consumes no quota; a matching metadata If-Range obtains a counted GET ticket; existing signed resumption tickets retained | Dedicated Laravel HEAD/quota test included but unexecuted. Range-less legacy compressed entries remain non-resumable as upstream. |
| 9 | Passkey autofill missing on download-page login | Enable conditional passkey discovery when actual download sign-in form shown | WebAuthn browser testing outstanding. |
| 10 | Invalid guest invite blocks normal session | Failed guest exchange falls back to normal session refresh | Offline frontend checks passed; real cookie isolation test pending. |
| 11 | Wrong Docker tag | Explicit r5 image tag and default build version | Set build version explicitly if old .env overrides it. |
| 12 | Hardcoded scanner address | No bundled IP fallback; main Compose requires CLAMAV_URL to be explicitly defined, empty means intentionally disabled | Existing .env with your working endpoint must be reused. |
| 13 | Client-only reverse-upload rate | Loopback Go proxy paces actual POST/PATCH body bytes; rate from authenticated server-owned upload session; snapshots + current invite policy; per-user aggregate scheduler; shared locks on PATCH/DELETE | Single-container/local-filesystem deployment. Strictest outstanding limited invite also applies to ordinary uploads by that user until no longer active; in-flight requests use rate selected when request starts. Real tus protocol/proxy and rate measurement in Docker outstanding. Browser pacing retained. |
| 14 | Incomplete bandwidth translation | Add all custom bandwidth and retry labels to all seven upstream locales | Translation wording not independently native-speaker reviewed; full Vite compile pending. |

## External contracts

The existing routes, token headers, success response shape, multipart fields and ClamAV protocol are retained. The static integration token is not accepted as a native JWT. ConvertX and File Browser do not need a new endpoint or token. ClamAV continues to receive `FILES` on its existing scanner endpoint. The original large-file scan bypass is retained at the configured threshold (1,900,000,000 bytes by default); above that threshold files are not scanned. Antivirus failures now distinguish temporary errors (503) from detected malware (422). Native clients must handle ordinary HTTP failures/retries; no client release has been tested. Existing normal download and reverse invite features remain in the merged source.

## New persistence and deployment details

- One additive migration: `2026_12_08_000100_add_antivirus_state_to_files.php` adds verdict/signature/retry metadata and a server rate snapshot. No existing maintainer migration has been edited.
- Standard and guest new-share publication stages private files before the database transaction; on success commits the share, file ownership, session removal and invitation completion together. Source bytes remain until commit. Copy-based staging temporarily uses additional disk space roughly equal to the upload; process death between staging and commit may leave unreferenced staged data for an administrator to inspect. This is intentionally safer than moving or sharing mutable temporary bytes; not a claim of full power-loss atomicity.
- Infected files cannot be published with scanning enabled; private temporary records are retained for existing cleanup, not automatically deleted by the scanner. Scanner unavailability does not publish an unverified file. Existing published shares are not rescanned automatically.
- ConvertX keeps a synchronous success response. On a transient scanner failure its unpublished bytes are moved to private temporary storage when possible, but the original API contains no retry ID; a client retry must resend the file. On spool filesystem failure retention is not guaranteed. No false success or asynchronous success is returned.
- Two additional PHP-FPM pools and one scanner worker; a loopback tus rate proxy (Go standard library, compiled during Docker build). This increases possible PHP worker count from 5 to 9, so monitor memory, disk and CPU. Existing Docker port 9998, /opt/data mount and 20 GiB multipart ceiling retained. Administrative share-size policy may be lower than the transport ceiling.
- Do not use shared storage with concurrent old/new containers. Locks use a single local filesystem. Do not remove lock files while any worker holds them. If an old r4 lock is blocking an invite, inspect/allow it to expire before considering a targeted offline lock cleanup.

## Validation performed on this exact source

| Check | Result |
|---|---|
| PHP syntax (app/bootstrap/config/database/routes/tests, non-Blade) | 296 files passed |
| Scanner state and lock tests using real service and simulated database | 13/13 passed |
| Earlier scanner/range/bandwidth smoke checks | 19/19 passed |
| Earlier private share policy checks with simulated JWT/framework | 18/18 passed |
| Node test runner (frontend static checks + prior auth/share access + new retry tests) | 22/22 entries passed |
| Go rate proxy tests using local HTTP fixtures, body pacing and concurrent lock | 6/6 passed |
| Go proxy cross-compilation | Linux amd64 and arm64 passed |
| Standalone HTTP compatibility verifier | Passed against simulated endpoints, not Erugo runtime |
| Changed frontend JS/Vue script syntax | 6 scripts passed |
| Compose YAML parsing | 3 files passed |
| Locale JSON parsing | 7 files passed |
| Shell syntax | 3 scripts passed |
| Laravel feature tests (including new AntivirusRecoveryTest and HEAD/ETag test) | Added, not executed |
| Production Vue/Vite build | Not executed; project dependencies unavailable |
| Caddy adaptation / Docker image / real tusd integration | Not executed; Docker, Caddy, Composer and project dependencies unavailable |
| Live SMTP / ClamAV / ConvertX / File Browser | Not executed; no production server access |

Offline checks exercise actual source with controlled fixtures or mocks, not a fully running Erugo. The original maintainer test files remain byte-for-byte identical; all original dependency lockfiles and migrations remain intact. PHP syntax checks cannot validate Laravel behavior, PHP-FPM configuration or actual Docker build. The current environment does not supply PHP 8.4.27+ as required by the maintainer image.

## Staging procedure (before production)

1. Stop old containers before using a cloned data volume. Back up the entire persistent `/opt/data`, database and original `.env`, and keep the r4 image/source. Do not copy `.env.example` over your working `.env` or rotate existing secrets. Use an isolated copy of the data and a different port/container name for staging, never mount the live volume to two instances.
2. Reuse the current scanner URL (`CLAMAV_URL` must be set), API token, integration owner and mail configuration. The new scanner timeout/wait settings are optional. Confirm storage capacity for staged copies and PHP worker memory.
3. Run `docker compose config --quiet` and `ERUGO_BUILD_VERSION=custom-2026-12-08-r5 docker compose build --no-cache app`. Run migrations as part of normal container startup. Validate the running Caddy and FPM configurations and inspect logs for startup errors. Do not use `docker-compose-prod.yml` (maintainer image, no custom integrations).
4. On isolated staging, run all Laravel feature/unit tests against a disposable test DB **and storage**, build Vue, run `python3 scripts/verify-integrations.py --base-url http://STAGING-IP:PORT --create-test-shares` with the existing token, verify returned links and bytes, and verify SMTP. Do not run destructive tests against production.
5. Test standard upload, reverse guest upload in an incognito profile, existing-user invite and two simultaneous finalizations; open the share as intended requester and unrelated account. Test invalid invite with an active session and passkey sign-in. Test native normal upload, explicit reverse invite, and old client without invite ID. Test live shares and add/replace/clone features, zipped and loose-file downloads, HEAD+Range/resumption/quota, and parallel uploads at both unlimited and limited speeds. With a staging-only scanner outage, ensure 503/pending, keep bytes, restore scanner, retry finalization, and check no duplicate shares. Test scanner saturation, background worker restart, and network retry. Confirm a known harmless antivirus test fixture is rejected, not a real malware sample.
6. Only after these pass, deploy on production using `docker compose up -d --force-recreate app`, inspect logs, and retest actual clients. Rollback by stopping r5 and restoring the pre-upgrade data/database snapshot as well as previous image if necessary. Do not assume image-only rollback is sufficient after migrations.

## File inventory

After including this report: **505 files**. Upstream: 475 preserved, 427 byte-identical, 48 modified, 30 new, 0 removed. r4: 492 preserved, 451 unchanged, 41 modified, 13 added, 0 removed.

### Modified versus r4

- `.env.example`
- `app/Http/Controllers/Api/App/AppUploadsController.php`
- `app/Http/Controllers/Concerns/SendsShareFiles.php`
- `app/Http/Controllers/SharesController.php`
- `app/Http/Controllers/TusdHooksController.php`
- `app/Http/Controllers/UploadsController.php`
- `app/Models/File.php`
- `app/Models/ReverseShareInvite.php`
- `app/Models/UploadSession.php`
- `app/Services/ClamavScanner.php`
- `app/Services/SettingsService.php`
- `app/Services/UploadAntivirus.php`
- `config/services.php`
- `docker-compose-dev.yml`
- `docker-compose.yml`
- `docker/alpine/Caddyfile`
- `docker/alpine/Dockerfile`
- `docker/alpine/supervisord.conf`
- `docker/alpine/www.conf`
- `docker/dev/Caddyfile`
- `docker/dev/Dockerfile`
- `docker/dev/supervisord.conf`
- `docker/dev/www.conf`
- `resources/js/App.vue`
- `resources/js/api.js`
- `resources/js/components/auth.vue`
- `resources/js/components/downloader.vue`
- `resources/js/components/reverseInvite.vue`
- `resources/js/components/uploader.vue`
- `resources/js/i18n/de.json`
- `resources/js/i18n/en.json`
- `resources/js/i18n/fr.json`
- `resources/js/i18n/it.json`
- `resources/js/i18n/nl.json`
- `resources/js/i18n/pt-BR.json`
- `resources/js/i18n/pt.json`
- `routes/api.php`
- `routes/api_app.php`
- `routes/console.php`
- `tests/Feature/CustomIntegrationTest.php`
- `tests/frontend/reverse-share-access.mjs`

### Added versus r4

- `ERUGO-R5-AUDIT.md`
- `app/Http/Controllers/UploadRateController.php`
- `app/Http/Middleware/SerializeUploadFinalization.php`
- `app/Services/LocalUploadLock.php`
- `app/Services/NewSharePublication.php`
- `app/Services/ReverseShareFinalization.php`
- `database/migrations/2026_12_08_000100_add_antivirus_state_to_files.php`
- `docker/alpine/antivirus-worker`
- `docker/alpine/tus-rate-proxy/main.go`
- `docker/alpine/tus-rate-proxy/main_test.go`
- `tests/Feature/AntivirusRecoveryTest.php`
- `tests/frontend/finalization-retry.mjs`
- `tests/scripts/r5-antivirus-state-check.php`

### Removed versus r4

None.
