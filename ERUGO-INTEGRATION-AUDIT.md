# Erugo custom integrations — upstream port

Build label: `custom-2026-12-08-r4` (local build label, not an official upstream release).

## Release r4: private reverse-share recipient access

Reported symptom: a completed reverse share is listed as **Shared with you** in My Shares, but its download page displays **The share you are looking for was not found. You may need to log in to see it.** This does not indicate missing uploaded data. My Shares is authorized using an in-memory access JWT, while opening a new tab, downloading, and fetching thumbnails use the HttpOnly refresh cookie. A guest invitation opened in the same browser profile can replace that cookie, and guest completion clears it. Also, the inherited web access check used the JWT guard's current user rather than the explicit refresh-token validator. The actual NAS request/cookie state was not observed, so the precise deployed cause remains unconfirmed.

Changes:
- `SharesController::checkShareAccess()` validates the refresh cookie through `AuthTokens::userFromRefreshToken()`, checks the active account and invite creator ID, and respects the current MFA policy and SSO exemption. The existing public-share behavior and recipient-only private-share policy remain intact. Missing, revoked, malformed or expired credentials are not bypassed; admin status alone does not grant private-share access. The same check applies to metadata, downloads and thumbnails.
- The download page waits for a pending session check, re-fetches on account/sign-in changes and ignores obsolete responses. It provides explicit retry and sign-in controls on the not-found page. Logout/account changes clear previous share data, previews, selection, password and title. Requests explicitly carry same-origin cookies and do not cache lookups. A missing cookie still requires actual authentication; no tokens are placed in share URLs. External identity-provider redirects retain upstream behavior and may require reopening the share after sign-in.
- `docker-compose.yml` uses the r4 image and build label. No changes to database migrations, storage layout, the r3 tus uploader, external integration routes, integration authentication, scanner, bandwidth logic or native app controllers.

Validation executed: all 288 PHP files passed syntax checking; changed JS and Vue script syntax passed; English translation JSON parsed; 18 new offline PHP policy checks passed with simulated framework/JWT inputs; 9 new frontend lookup/session checks passed with lightweight ref/watch fixtures; 9 previous tus authentication tests passed; the 19 scanner/bandwidth checks, frontend static checks and HTTP verifier fixtures passed. `tests/Feature/ReverseShareRecipientAccessTest.php` adds the real File Browser guest-invitation/completed-upload flow, recipient metadata/download authorization, native Bearer compatibility, invalid credentials, token revocation, inactive accounts, and MFA/SSO coverage. Full Laravel execution, the actual Vite build, Docker build and NAS/browser verification remain unexecuted because dependencies, Composer and Docker are unavailable locally. The offline checks do not prove live JWT parsing or browser interoperability.

Deployment: rebuild r4 with the existing `.env` and `/opt/data`. Log out of the requester session, sign back in to the same account that requested the reverse share, and reopen the existing share. For future guest tests, open the invitation in an incognito window or a separate browser profile, not another tab of the requester browser. Existing shares should not need recreation. No other applications need configuration changes for this update.

Inventory versus r3: 7 modified files (share controller, App.vue, downloader.vue, api.js, en.json, compose and this audit); 3 new regression test files; no files removed. Historical r3/r2 notes follow.

## Release r3: fix reverse-share and normal tus upload authentication

**Symptom:** POST `/files/` fails at 0% with HTTP 500 wrapping the hook's `401 Unauthorized: Invalid token`. The r2 uploader supplied Authorization as a static tus option and set it again in `onBeforeRequest`. XMLHttpRequest appends repeated header values, yielding `Bearer TOKEN, Bearer TOKEN`. The server correctly rejects it. The error is not an invalid hook secret (which would return 403), a size limit or a scanner rejection.

- Send one Authorization header per tus request after refresh; use the current JWT for POST, PATCH, HEAD and parallel parts.
- Share a single in-flight refresh between concurrent upload/API requests, persist the replacement JWT, and refuse a different account or an already-rejected replacement JWT.
- Exchange the guest invitation before attempting ordinary cookie refresh, avoiding overlapping sessions; gate upload startup until session verification completes.
- No backend authentication bypass or relaxed token validation. The PHP application, routes, database migrations, scanner code, bandwidth rules, Caddy and existing integration contracts are byte-for-byte unchanged from r2.
- No changes required to other applications, existing integration credentials, ClamAV settings, persistent storage, or port mappings.

### r3 verification

The dependency-free frontend test exercises the actual uploader source using an XHR-style mock. It reproduces the duplicate header in r2, and all 9 r3 checks pass, including guest invitation startup, refresh concurrency, bounded auth recovery, account isolation, stale token rejection, and single-connection speed limiting. Existing frontend static checks, all 19 offline scanner/bandwidth checks, and the HTTP verifier fixture tests pass. PHP syntax passes for the new guest integration test. The additional Laravel test uses the real File Browser invite API, guest acceptance and tus hook endpoints, and verifies that the duplicate token and invalid hook secret remain rejected. That Laravel test and the Vite/Docker runtime build were not executed here (dependencies, Composer and Docker unavailable). The deployed NAS was not accessed.

Run `node --test tests/frontend/tus-auth-regression.mjs` for the offline regression tests. On an isolated test database and storage volume, run `php artisan test --filter=TusdGuestAuthenticationTest`.

Deploy r3 by rebuilding the image (`docker compose build --no-cache app` then `docker compose up -d --force-recreate app`), keeping your current `.env` and `/opt/data`. Reopen the unfinished guest invitation in a private window to ensure new frontend assets are loaded.

### r3 file inventory

From r2: 6 modified files (compose, 4 frontend files and this audit); 3 new files (session helper and 2 tests); no removed files; 489 files total. The r2 inventory and deployment notes below are retained for historical comparison. The r3 image tag is `erugo-custom:2026-12-08-r3`.

## Source and merge inventory

- Maintainer archive: `Erugo-main.zip` (SHA-256 `9f9cd1ac01387ecf68a86fec9812e4f75b08c684e7482008603b45fa7c3d6f2c`)
- Customized archive: `erugo.zip` (SHA-256 `1564c37d4e19902effb5e2900fc71b121fc761d80f637bac1a5df5051451afa0`)
- All 475 upstream files are present. 448 are byte-for-byte identical; 27 were adapted. 11 additional files (including this report) were added; 486 files total.
- The upstream Docker development compose is retained as `docker-compose-dev.yml`. The main compose builds the custom image locally. The upstream production-image compose is retained for reference, not for deploying these customizations.
- This is a source-based port, not a fully certified production release. The other applications' live code and endpoints were not supplied.

## External API contract

| Caller | Endpoint | Authentication and input | Response |
|---|---|---|---|
| ConvertX | POST `/api/integrations/convertx/share` | `X-Erugo-Api-Token` or `Authorization: Bearer <token>`; multipart `file`, optional `name`, `description`, `recipient_email`/`recipientEmail`, `recipient_name`/`recipientName`, `download_speed_limit_kbps` | HTTP 200; `status`, `message`, `share_url`, `email_sent`, `data.share.id`, `data.share.long_id`, `data.share.url`, `data.share.download_speed_limit_kbps` |
| File Browser | POST `/api/integrations/filebrowser/reverse-share` | Same token; JSON `recipient_name`, `recipient_email`, optional `message`, `upload_speed_limit_kbps` | HTTP 200; `status`, `message`, `data.invite.id`, `recipient_email`, `recipient_name`, `upload_speed_limit_kbps`, `expires_at` |
| Erugo -> ClamAV | POST configured `CLAMAV_URL` | multipart `FILES`; scan checks `data.result[].is_infected` | clean result accepted; infected, malformed or unavailable scanner rejected when scanning is enabled |

Token names, URL paths, bandwidth units (decimal kbps), optional mail fields and success responses preserve the existing trusted backend contract. Missing/incorrect tokens are refused. Integration owner must be an active, unrestricted non-guest account; normal default is first non-guest account when no owner is specified. New ConvertX shares use upstream's ready, loose-file storage instead of the removed upload-time ZIP job. `email_sent` means successfully queued/dispatched, not proof of mailbox delivery. Preserve the existing `CONVERTX_INTEGRATION_TOKEN`, `CONVERTX_INTEGRATION_USER_ID`, `CONVERTX_DEFAULT_EXPIRY_HOURS`, `CLAMAV_URL`, `CLAMAV_MAX_FILE_SIZE_BYTES` and email settings.

## Feature preservation and changes

- ClamAV scans the original ConvertX endpoint, normal and bundled tus uploads, and the maintainer's newer add-file, replace-file and live-share paths (web and native-app upload finalization). Rejected temporary files/sessions are removed without deleting already-shared files. A successful response without a valid explicit infection result is now rejected. Responses without a top-level `success` field remain supported when they have valid `data.result` entries.
- Original large-file bypass retained: files over 1,900,000,000 bytes by default are **not scanned**; disabled ClamAV URL also bypasses scanning. This is intentionally not full antivirus coverage. Scanner errors otherwise fail closed.
- Download bandwidth caps retained for complete shares and individual files, including the upstream ZIP streaming path and native app download endpoints. The same share key coordinates simultaneous workers on a single shared filesystem. No `iconv` requirement. Direct files support byte ranges; generated ZIP resumes require upstream CRC data. Old individual ZIP entry streams retain upstream non-resumable behavior. HEAD does not consume quota.
- Reverse invite bandwidth limits, exact invite association, existing users and guest accounts retained. Exact ID survives login/reload until upload succeeds or the user explicitly cancels the invitation. Upstream guest token issuance and POST-only acceptance are retained. Old expired invitation tokens must be reissued; do not weaken upstream token validation.
- Upload speed pacing applies to the supplied web client, including bundled uploads; limited uploads use one connection and no parallel parts. This is not a server-enforced network rate limit, and independent/native/modified clients can bypass it. Native app upload controls were not extended to expose the custom limit selector.
- Maintainer security mechanisms, composer/package lockfiles, themes, native API, clone/file replacement, live-share code, and legacy ZIP conversion jobs retained. Integration routes remain separate from upstream native app authentication. Upstream origin-restricted Laravel CORS and tusd CORS handling replace old blanket wildcard Caddy headers. Cross-origin browser callers must have the proper Erugo-side `CORS_ORIGIN`; server-side clients do not need CORS. This is not a request to modify the other applications. The original CORS wildcard is intentionally not restored. New Caddy 25 GB request-body allowance is specific to the ConvertX integration; other requests retain upstream 500 MB allowance. Ordinary tus uploads are chunked. PHP permits 20 GiB files and 21 GiB multipart bodies.
- Existing migration filename retained and adds columns only if absent, so already-migrated databases should not receive duplicate-column errors. Upstream migrations and ZIP conversion still need live staging validation. A missing `.setup-lock` on a populated deployment now aborts safely instead of wiping storage. No existing data or secrets are packaged.

## Release r2: no changes required in existing server-side callers

The two input ZIP archives were reopened and verified byte-for-byte against the extracted source trees. The r2 legacy controllers, API routes, ClamAV client, download limiter and upload antivirus service are byte-for-byte the same as the prior compatibility port. The native application API is kept separate and retains the maintainer's JWT flow. Do not change ConvertX or File Browser to use native login or tus just because the maintainer provides a new API. Keep the existing ClamAV scanner unchanged.

Additional r2 changes:

- Filter `X-Erugo-Api-Token` out of Caddy access, dedicated error and default runtime logs in the production/development configuration. This preserves incoming authentication, not the credential's visibility in logs. Historical Caddy logs from older deployments may still contain the token; restrict those logs, including backups and diagnostics. Caddy filter syntax checked against its documentation; actual Caddy startup and redaction remain to be verified on the staging host. See https://caddyserver.com/docs/caddyfile/directives/log#filter.
- Pass the selected version to the existing Docker Hub publication script. The default local build uses the new image tag `erugo-custom:2026-12-08-r2`, leaving the previous local tag available for rollback.
- Extend the Laravel integration tests with token/JWT separation, exact public download content, byte ranges, HEAD, native downloads of legacy-created shares, zero bandwidth caps and legacy error envelopes.
- Add `scripts/verify-integrations.py`, a standard-library HTTP contract verifier. By default it checks health and native config. With explicit write-test opt-in, it creates two disposable test shares using the existing custom header and bearer authentication, checks the response fields and exact file bytes, validates full/range/HEAD/native downloads, and optionally checks the scanner endpoint and sends controlled test notifications/invitations. No token is stored in the package or passed in command-line arguments. The script refuses redirects to avoid forwarding credentials. The local fixture test `tests/scripts/test-verify-integrations.py` tests the verifier itself, not Laravel or the live apps.

### Run the staging HTTP contract checks

Use the existing public origin or staging origin with the expected host and reverse-proxy settings. This verifies the actual share URL host instead of assuming it. Use HTTPS for remote hosts. Do not point the write tests at production unless you deliberately want to create test shares/invitations there.

```sh
python3 scripts/verify-integrations.py --base-url http://STAGING-HOST:STAGING-PORT
python3 scripts/verify-integrations.py --base-url http://STAGING-HOST:STAGING-PORT --create-test-shares
```

The second command securely prompts for the existing integration token if `CONVERTX_INTEGRATION_TOKEN` is not present in the environment. The two test shares are intentionally not automatically deleted; delete the printed test objects using the staging UI. Optional arguments `--clamav-url`, `--recipient` and `--reverse-recipient` exercise a clean scanner request, share notification and reverse-share invitation respectively. Only use test mailboxes you control; a queued response does not prove delivery. Complete the reverse invite manually, check the configured upload rate, and confirm requester email. For antivirus enforcement, also test a scanner-provided safe positive fixture and scanner outage in an isolated environment; the standalone clean scanner probe cannot prove Erugo itself scanned the file.

## Validation performed

PHP lint: 286 non-Blade PHP files passed
Compose YAML: 3 parsed
JavaScript syntax: 4 modules/scripts passed
Shell syntax: 2 startup scripts and publish script passed

PASS: clean scanner response
PASS: multipart field and bytes unchanged
PASS: legacy numeric response without success field
PASS: infected file rejected
PASS: empty result rejected
PASS: unknown status rejected
PASS: explicit scanner failure rejected
PASS: HTTP error rejected
PASS: scanner exception rejected
PASS: missing file rejected
PASS: configured oversize bypass
PASS: scanner-disabled mode
PASS: partial range headers
PASS: exact range bytes
PASS: suffix range
PASS: invalid range rejected
PASS: stale If-Range restarts download
PASS: HEAD response
PASS: shared bandwidth scheduling
19 offline checks passed.

all frontend static checks passed


Added Laravel feature tests in `tests/Feature/CustomIntegrationTest.php` for token authentication, ConvertX storage and response contract, mail queue, rejection of infected/invalid results, large-file bypass, and both reverse-share user types. These tests are written but **not executed** here. PHP/JS syntax checks and the upstream frontend static checks passed; offline scanner and rate-limiter tests use stubs and do not test Laravel routing or actual HTTP networking.

r2 source verification: both original ZIPs matched their extracted contents; all upstream file paths retained. PHP lint (286 non-Blade PHP files), YAML, JS, shell and the original 19 offline checks rerun successfully. The new HTTP verifier passed against a local fixture server, including detection of an intentionally broken native-auth boundary. npm ci --offline failed with ENOTCACHED (yargs-parser 18.1.3); the frontend bundle was not built. No Composer, Docker, Caddy or required project dependencies available in this environment. Therefore the Vite production build, Caddy validation, Laravel migration and PHPUnit suite, Docker startup and live ConvertX/ClamAV/SMTP calls are **not verified**. Do not treat this as guaranteed production-ready.

## Deployment and rollback

1. Keep the existing deployed `.env` (not the example). It contains your real token, scanner address and email settings. The input custom archive contained live-looking credentials; no actual `.env` is included in this package. If they were shared outside a trusted environment, rotate them on both the caller and Erugo in a coordinated manner.
2. Before deploying, take a complete consistent backup of the current compose/source, old image, external database if applicable, and `/opt/data` including `.setup-lock`, `app.key`, `jwt.secret`, SQLite DB and existing files. Stop Erugo for a consistent SQLite/data backup. If your installation uses a different bind mount or external database, adapt the backup accordingly. Do not run `docker compose down -v`.
3. First test on a separate host or staging copy with a different container name, port, storage path, and isolated database and mail recipients. Existing production data must not be used by PHPUnit (upstream tests can remove files in the shares directory). With Composer/NPM dependencies available, run `composer install`, `npm ci`, `npm run build`, `php artisan test`, `php tests/scripts/custom-offline-check.php`, and `node tests/frontend/static-checks.mjs` in a disposable checkout with test storage. Build and validate the actual Docker/Caddy configuration on the staging host.
4. Exercise the following before promoting: normal and bundle tus uploads; clean, infected, and unavailable scanner; file over scan cap; ConvertX conversion -> share creation -> download and optional email; File Browser existing-user/guest invite -> login -> upload -> requester notification; range download, aggregate speed, existing share links; add/replace/clone; if enabled, live shares; existing settings and authentication. Verify migrations and logs, old links, quota accounting, reverse-proxy timeouts, and health. An actual 20 GiB test requires sufficient disk and time.
5. From the extracted source directory, with the original `.env` in place and after staging succeeds:

```sh
docker compose config --quiet
docker compose build --pull app
docker compose up -d --force-recreate app
docker compose logs --tail=200 app
```

The main compose keeps the prior `erugo` container name, port `9998:80`, `/opt/data:/var/www/html/storage` and builds image `erugo-custom:2026-12-08-r2`. Do not deploy the maintainer-only image instead.

6. If migrations or the upgrade fail, stop the new container. Restore the consistent backup and old image/configuration together; do not merely switch back to the old image against a newly migrated database or modified file layout. Do not try to reverse the custom bandwidth migration on production without a backup.

## Upstream files adapted

- `.env.example`
- `app/Http/Controllers/Api/App/AppLivesharesController.php`
- `app/Http/Controllers/Api/App/AppUploadsController.php`
- `app/Http/Controllers/AuthController.php`
- `app/Http/Controllers/Concerns/SendsShareFiles.php`
- `app/Http/Controllers/LivesharesController.php`
- `app/Http/Controllers/ReverseSharesController.php`
- `app/Http/Controllers/SharesController.php`
- `app/Http/Controllers/UploadsController.php`
- `app/Models/ReverseShareInvite.php`
- `app/Models/Share.php`
- `app/Services/ShareDownloads.php`
- `config/cors.php`
- `config/services.php`
- `docker-compose.yml`
- `docker/alpine/Caddyfile`
- `docker/alpine/php.ini`
- `docker/alpine/start-container`
- `docker/dev/Caddyfile`
- `docker/dev/php.ini`
- `docker/dev/start-container`
- `resources/js/api.js`
- `resources/js/components/auth.vue`
- `resources/js/components/reverseInvite.vue`
- `resources/js/components/uploader.vue`
- `routes/api.php`
- `routes/api_app.php`

## Added source/test files

- `scripts/verify-integrations.py`
- `tests/scripts/test-verify-integrations.py`

- `app/Services/BandwidthLimiter.php`
- `app/Services/ClamavScanner.php`
- `app/Services/UploadAntivirus.php`
- `database/migrations/2026_06_14_000001_add_bandwidth_limits.php`
- `docker-compose-dev.yml`
- `publish-docker-image.sh`
- `tests/Feature/CustomIntegrationTest.php`
- `tests/scripts/custom-offline-check.php`
