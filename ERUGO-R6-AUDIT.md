# Erugo Custom r6 — storage efficiency, crash recovery, cleanup and monitoring

Build: `custom-2026-12-08-r6` · image: `erugo-custom:2026-12-08-r6`

## Scope and compatibility

Baseline: the exact supplied r5 archive. No host disk-capacity limits, disk quotas, filesystem migrations or storage mapping changes. The same `/opt/data` bind mount is used. Retain the existing `.env`, secrets, scanner URL, SMTP settings and connected applications. ConvertX and File Browser controllers, external route definitions, ClamAV multipart protocol, JWT implementation, frontend, download/bandwidth logic, dependency lockfiles and every maintainer migration are unchanged from r5. The rate proxy has been extended solely for recovery/cleanup guards and aggregate monitoring; its existing pacing implementation is retained.

## Publication protocol

The new additive migration creates `upload_publications` (prepared/committed journal, plan, directory ownership flag) and `upload_publication_uploads` (persistent upload guards). No user/share foreign key is used on the journal: recovery must survive deletion of a user or share. The journal's commit marker and share, file ownership, session deletion and invitation completion commit in the same DB transaction. SQLite uses `synchronous=FULL` for publication/recovery operations only; other connections retain upstream settings.

1. Existing locks and antivirus validation run first. Build the complete file move plan and record source device, inode and size. Validate upload ownership and paths.
2. Commit the prepared journal and guards, then exclusively create the destination directory and durably mark its ownership. An unowned directory is never deleted by recovery.
3. Rename each file on the same filesystem, syncing file contents and affected directories. No complete file copies, no hard links. Cross-device moves are refused rather than silently copied.
4. Commit the database transaction and journal marker atomically. Remove obsolete tus metadata and empty bundle directories. Never remove the destination of a committed journal.
5. A crash before commit restores recorded moves in reverse order. A crash after commit only cleans obsolete upload metadata. Ambiguous source/destination or ownership changes stop recovery and preserve bytes. Recovery runs at container startup, every minute through the scheduler, and on a subsequent finalization by the affected user.

`recover-upload-publications` uses nonblocking local user/upload locks, so it does not interrupt an active finalization. The tus proxy prevents PATCH, DELETE and partial concatenation from racing against journal recovery. The existing antivirus scan signature is invalidated and rescanned if a rollback changes file metadata.

## Safe retention cleanup

Retains seven-day retention. Uses user, upload and scanner locks, rechecks ownership, timestamps and journal protection, and removes only temporary data. Cleanup covers stale sessions, recognized tus orphan groups, stale temporary file records and retained `convertx-*` uploads; unknown names are intentionally left alone. Busy uploads and guests with remaining sessions are deferred. The pre-create cumulative-size cancellation path uses the same service and skips busy/protected uploads. No published share is removed by this service.

## Monitoring

The encrypted built-in diagnostics bundle retains its original filenames and response contract. `system.json` gains scanner heartbeat, temporary file verdict counts, configured integration booleans, journal counts, and tus proxy per-process metrics (requests, active requests, body bytes read, limited requests, lock/guard/policy failures). These counters describe bytes read by the proxy, not guaranteed bytes persisted by tusd. `storage.json` includes a bounded, read-only integrity sample, reporting missing/size-mismatched ready files, temporary files, protected journals and legacy ZIP-backed records separately. It does not repair or delete anything. The About-page upload limit no longer treats PHP memory limit as a universal upload ceiling; separate admin, tus, multipart and scanner limits are returned. The original host disk usage statistics remain informational.

Built-in log redaction now also covers common JSON private fields, sensitive headers, configured token values, IPv4 addresses and share/upload paths. Free-form log text cannot be guaranteed anonymous; review exports before sharing. Successful scanner results log size and verdict without URL/filename. The local Supervisor control socket is enabled with mode 0600; no HTTP control endpoint. Blank production APP_ENV defaults to production; explicit nonempty settings are preserved. Caddy routing and configuration are unchanged.

## Deploy and operate

Back up the database, persistent application data and r5 image. Reuse the current `.env`. On a staging copy, run:

```bash
docker compose config --quiet
ERUGO_BUILD_VERSION=custom-2026-12-08-r6 docker compose build app
docker compose up -d --force-recreate app
docker compose logs --tail=200 app
```

A successful boot reports the new migration and recovery summary. The following commands are available:

```bash
docker exec erugo supervisorctl -c /etc/supervisor/conf.d/supervisord.conf status
docker exec -u erugo erugo php artisan check-share-integrity --limit=1000
docker exec -u erugo erugo php artisan recover-upload-publications
```

The integrity command is read-only. Recovery is a repair operation: it may restore moved bytes or remove obsolete upload metadata. The recovery command refuses ambiguous states; do not delete journal rows or guard files manually. Normal cleanup remains scheduled by the maintainer's maintenance job.

## Executed validation

- 19 existing scanner/range/bandwidth checks passed.
- 13 existing antivirus state and locking checks passed.
- 18 existing private-share authorization checks passed.
- 15 new publication/diagnostic checks passed using the actual journal and filesystem code with in-memory DB doubles, including a real subprocess SIGKILL after a rename. These are not real Laravel/SQLite crash tests.
- Frontend: 21 Node test entries passed plus the maintainer static suite.
- Go: 9 tests passed, including guard, concatenation and metrics tests; race detector passed; Linux amd64 and arm64 binaries compiled.
- Simulated external HTTP compatibility verifier passed; not live calls to the user's applications.
- 304 PHP files linted, three Compose YAML files parsed, startup shell scripts syntax checked.
- Added `JournaledPublicationTest.php` for real Laravel publication, recovery guard and cleanup tests; not executed here.

## Limitations and deliberate choices

- Full Laravel/PDO database tests, Docker build/runtime and browser tests cannot be run in this environment (no Composer/vendor, Docker or PHP PDO database driver). The actual database commit/crash window and Alpine directory fsync must be verified on a staging deployment. Filesystem interruption was tested locally; no power-loss certification is claimed.
- Same-filesystem local storage is required for atomic rename; cross-device moves fail safely with original bytes retained. A mount/device identity change or ambiguous filesystem state requires manual inspection. A crash immediately after exclusive mkdir but before the ownership flag can leave an empty directory; it is deliberately not removed automatically.
- New share publication from web/native tus uploads is journaled. ConvertX remains synchronous and unchanged, and add/replace/live-share filesystem operations retain their existing r5 implementation. A crash after commit but before the HTTP response or post-commit email/job dispatch is not an exactly-once notification guarantee. This change does not add idempotency receipts to external APIs.
- Bundled uploads still require extraction space; PHP multipart spooling, legacy ZIPs and other storage consumers remain unchanged. No new host-capacity checks or upload restrictions were added.
- Metrics are sampled and reset when the proxy restarts; filesystem integrity samples are metadata checks, not content checksums, and are not an atomic snapshot. Unknown orphan paths are not deleted automatically. Existing unjournaled r5 staging artifacts cannot be safely distinguished from arbitrary directories and are not automatically deleted.
- The deployment model remains one Erugo container on a local persistent mount. No distributed/multi-host locking claims are made. Existing lock files are retained because unlinking an in-use lock inode would break synchronization.
- The existing Caddy formatting warning was not changed; Caddy is unavailable for runtime validation. No host storage remediation is included, per request.

## Changes from r5

### Modified files
- `app/Http/Controllers/DiagnosticsController.php`
- `app/Http/Controllers/StatsController.php`
- `app/Http/Controllers/TusdHooksController.php`
- `app/Http/Controllers/UploadRateController.php`
- `app/Http/Middleware/SerializeUploadFinalization.php`
- `app/Jobs/maintainDb.php`
- `app/Services/ClamavScanner.php`
- `app/Services/NewSharePublication.php`
- `app/Services/UploadAntivirus.php`
- `docker-compose.yml`
- `docker/alpine/start-container`
- `docker/alpine/supervisord.conf`
- `docker/alpine/tus-rate-proxy/main.go`
- `docker/alpine/tus-rate-proxy/main_test.go`
- `docker/dev/start-container`
- `docker/dev/supervisord.conf`
- `routes/console.php`

### Added files
- `app/Services/DiagnosticsRedactor.php`
- `app/Services/OperationalDiagnostics.php`
- `app/Services/PublicationFilesystem.php`
- `app/Services/PublicationJournal.php`
- `app/Services/TemporaryUploadCleanup.php`
- `database/migrations/2026_12_08_000200_create_upload_publications.php`
- `tests/Feature/JournaledPublicationTest.php`
- `tests/scripts/r6-publication-check.php`
- `ERUGO-R6-AUDIT.md`

No source files were removed. All maintainer tests and dependency lockfiles are retained.
