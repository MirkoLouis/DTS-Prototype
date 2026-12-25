# Changelog

All notable changes to this project will be documented in this file.

## 2026-12-25

**Version:** 2.7.28

### Security
- **TLS 1.2 offers only ciphers with forward secrecy** (`ssl_ciphers ECDHE+AESGCM:ECDHE+CHACHA20` in `nginx/site.conf`). An Nmap scan showed that the old list (`HIGH`) also allowed 14 suites with plain RSA key exchange: traffic recorded over one of them could be decrypted later by someone who obtains the server's private key. TLS 1.3 is unchanged. Clients that support none of these ciphers can no longer connect. A running server uses the new list after its next `composer run dev` or `composer run prod` start.
- **Three more security headers on every response**, after an OWASP ZAP baseline scan reported them missing: `Permissions-Policy` (camera for this site only, no microphone or location), `Cross-Origin-Opener-Policy: same-origin` and `Cross-Origin-Resource-Policy: same-origin`.

### Changed
- **`composer run dev` confirms a worker restart.** After "Queue worker is not running; restarting it", the terminal prints "Queue worker restarted successfully (PID n)" once the next check, about 5 seconds later, finds the worker still running. A worker that exits again, for example because MySQL is down, gets the warning again instead.

## 2026-12-25

**Version:** 2.7.27

### Security
- **A document without log entries counts as tampered** on a sealed database. Someone with write access to the database could invent a document, or empty and edit a real one, and an officer could still act on it.
- **Restoring a backup no longer seals an account whose seal was removed.** Missing account seals are filled in only when the backup was made before the accounts were first sealed. Otherwise the restore names the accounts.
- **An older entry without its seal stops the document** before the next action. Only the Integrity Check noticed it before.

### Fixed
- **An entry that would never verify is not written.** After a clock correction or a PIN reset during an action, a valid document froze and could not be recovered.
- **A changed signing key no longer freezes the documents it signed.** Actions on them are refused until the key is back.
- **The Integrity Check reads documents and their entries from one snapshot**, so an action finished during the check is not reported as a mismatch.

### Tests
- New cases in `AccountSealTest`, `ChainSealTest`, `RestoreBackupJobTest` and `UnfreezeStatusTest`.

## 2026-12-23

**Version:** 2.7.26

### Security
- **Queued jobs are signed.** The worker ran any row of the `jobs` table, so someone with write access to the database could edit a document, remove its seals and have the worker seal it again, without a key or a PIN. Jobs now carry an HMAC, are limited to five known classes, expire after a day and run once. An expired job releases the report or documents it was holding and tells the requester.
- **A document whose workflow state was edited is no longer sealed.** Sealing compares the status with the signed entries, and the step, holder, decline reason and release with the newest entry's snapshot.
- **Accounts and signing keys carry seals.** A role, credential or public key written with SQL is refused and listed by the Integrity Check as "Changed accounts". Nothing is enforced until `php scripts/seal-accounts.php` has been run once.
- **Deleted and rolled back entries stay reported.** A missing chain head is carried into later checkpoints instead of being forgotten, and entries written between checkpoints are kept in `storage/logs/chain-heads.log`. `php scripts/create-checkpoint.php` lists the documents concerned, and `--accept-missing` accepts a known loss. Only one checkpoint is written at a time, and every missing entry stays on record until it is back or accepted, as do the entries written in the meantime.
- **Sealing fails when it cannot be recorded** in the system audit log. `seal-chains.php` used to report success, and removed seals then did not count as tampering.
- **The pre-action check verifies every log entry**, so an edited remark, action, time or signer stops the document before the next action. An edited entry cannot be repaired: Unfreeze and Auto-resolve refuse, and a backup has to be restored.
- **The worker runs an Integrity Check every day** and notifies every administrator when it finds a problem. It waits for a check that is already running and starts its own afterwards. Accounts that were never sealed count as a problem.
- **Account changes need the admin's Security PIN** (create, edit, deactivate, reactivate) and are recorded in the system audit log, as are refused document actions. An account change that cannot be recorded is undone, and one that cannot be sealed leaves no event. `DELETE /users/{id}` carries no PIN and is now refused.
- **Submission and decline dates are checked** against the signed entries and restored by recovery. The account seal covers the display name.
- **New installations are recorded as sealed** by `seed:prod`, so removing a document's seals counts as tampering from the start.

### Fixed
- **Unfreeze and Auto-resolve restore the release date** from the verified entry. They used to keep, and seal, a forged one.
- **Simultaneous requests on a tampered document write one freeze entry.** Each used to add its own with the same parent, which broke the chain.

- **`fast-seed.php` writes documents that match their log.** A "processing" document could end on a completed step, and a document could be dated later than now. The new checks report both on data seeded by an older version: seed again.

### Changed
- `documentation/CHAIN_SEAL.md` and `documentation/TESTING.md` describe the above and correct two claims about what someone with only database access can do.

### Upgrade note
1. Let the queue run empty before stopping the worker: jobs queued by an older version are refused.
2. Run the master migration (two new nullable columns).
3. Check the Users page, then run `php scripts/seal-accounts.php`. If the system audit log does not verify (after an earlier key change, for example), nobody can sign in until this has run: use `--all --database=<name>`.

### Tests
- `AccountSealTest` (`composer run test:account-seal`), and new cases in `QueueServiceTest`, `ChainCheckpointHeadsTest`, `UnfreezeStatusTest`, `SealUnsealedJobTest`, `SessionRefreshTest`, `UserDeactivationTest`, `UserServiceTest` and `WorkerScheduleTest`.
- The shared-data system test (`composer run test:system`) checks that every wrong-department attempt is recorded as one refused action on its own document, and that the system audit log holds no other event.

## 2026-12-18

**Version:** 2.7.25

### Added
- **Shared-data system test** (`composer run test:system`, opt-in, PHPUnit group `system`): takes the routes of documents from the legacy routing export through the whole lifecycle over HTTP on one shared test database, verifies the result with an integrity audit, runs 25 tamper tactics on it, and writes `environment.json`, `system-test.csv`, `system-test-tamper.csv` and `system-test-summary.md` to the run folder. Settings: `SYSTEM_EXPORT` and `SYSTEM_COMPARE_DB` (required), `SYSTEM_DOCS` (default 100) and `SYSTEM_SEED` (default 1). A missing or invalid setting fails with the reason; the test never skips and never runs on fewer documents. Only section names, the purpose category and the order of documents are read from the export; results contain no section names.
- Support classes with their own tests on synthetic data: `SystemTestSettings`, `SystemEnvironment`, `SystemTestData`, `LifecycleDriver`, `TestSnapshot` (verified snapshot and restore of the test data), `SchemaSignature`, `TamperFindings`, `SystemTestReport`.
- A tactic must be reported on the channels the matrix names: `append_forged_log_recomputed_hash_bad_signature` must be reported on the `log_entry` channel as well (`TamperMatrix::requiredChannels()`), so a signature check that always passes is caught.

### Changed
- The tamper matrix and the detection code moved out of `TamperInjectionTest` into `TamperMatrix` and `TamperDetection`, read by both tests. In the system test, the flagged documents of a tactic must equal the tampered document plus the documents with an entry signed by an account whose key the tactic planted, dated in that key's period.
- `documentation/TESTING.md` describes the system test: command, settings, results files, known differences and that the run fails instead of skipping.

### Tests
- Mutation checks of the system test on a copy of the code: `verifySignature()` always valid, always invalid, a restore that skips the dump, and a tactic that also edits a second document each fail the run.

## 2026-12-18

**Version:** 2.7.24

### Added
- **Status filter on the Users page**: Active (the default), Deactivated or All Statuses, combined with the search and role filters. Deactivated accounts no longer appear among the active ones. An unknown value lists active accounts.

### Changed
- Deactivating an account says where to find it afterwards, and a username held by a deactivated account is refused with that reason on create and edit (`UserService::usernameConflict()`, one check for both).
- The table filter component accepts a `default` option for a select.

### Tests
- `UserListFilterTest`: the default, each status, unknown and array values, and status together with role and search. `UserDeactivationTest`: the deactivation message and the username refusal.

## 2026-12-18

**Version:** 2.7.23 (dependencies only)

### Security
- **`symfony/cache` removed**, with the packages only it needed. No application code used it (`App\Common\Cache\Cache` is the project's own). This also ends advisories CVE-2026-149635 and CVE-2026-149637 (Redis connections without TLS; the system has no Redis).
- **`masterminds/html5` 2.10.1 → 2.13.0** (used by dompdf for the tracking slip), which fixes GHSA-pj59-fvjc-74pp and GHSA-6c7p-58mg-f5jv. Other locked packages moved to their newest compatible versions.

### Changed
- **`composer.json` resolves dependencies for PHP 8.3.0** (`config.platform.php`), the stated minimum. Without it, `composer update` on PHP 8.5 locked packages that need PHP 8.4, and an installation on PHP 8.3 would fail.

## 2026-12-15

**Version:** 2.7.23

### Added
- **Backups carry a manifest.** Every backup zip (daily, manual and the pre-restore safety backup) holds `manifest.json` beside the dump: `app_version`, `log_format` (2), `chain_seal_format` (2), `created_at` (ISO 8601, +08:00) and `database`. It is encrypted with `BACKUP_PASSWORD` like the dump, so it cannot be read or edited without the password.
- **A restore refuses a backup made by a newer version.** The manifest is read before anything is saved or replaced. A newer `app_version` (compared as numbers: 2.10.0 is newer than 2.9.9), or a manifest that is unreadable (not JSON, not an object, over 64 KiB, no valid version), is refused: no safety backup, nothing replaced, `backup_restore_refused` in the system audit log, and a "Backup restore refused" notification naming both versions. A manifest that cannot be decrypted fails the restore (`backup_restore_failed`, naming `BACKUP_PASSWORD`) before the safety backup. Same or older versions, and backups without a manifest (2.7.22 and earlier, version unknown), restore as before; `backup_restored` records `backup_app_version`.
- **`working-php/VERSION`** is the single source of the app version (`AppVersion`); a test keeps the README badge equal to it.
- `CHAIN_SEAL.md`, "Formats are versioned, never re-hashed": hashed and signed formats are never changed in place, the plan for `document_logs.format_version`, the manifest, what a restore rolls back, and why "Checkpoint heads missing" rises after restoring an older backup. The admin manual describes the refusal.

### Changed
- `BackupService::extract()` accepts one `.sql` file plus at most one `manifest.json`, and extracts only the `.sql`; anything else is still "unexpected contents". Versions before 2.7.23 accept exactly one file, so they refuse a backup with a manifest.
- `HashChainService::LOG_FORMAT_VERSION` and `ChainSealService::CHAIN_SEAL_VERSION` (both 2) name the current formats; the `chain_seals_upgraded` records use the constant.

### Tests
- `AppVersionTest`: the VERSION file, the README badge, `MAJOR.MINOR.PATCH` only, numeric comparison, missing or invalid file refused.
- `BackupServiceTest`: the manifest's fields and encryption, no manifest reads as none, extract takes only the dump and refuses extra, nested or doubled entries, unreadable and undecryptable manifests.
- `RestoreBackupJobTest`: a newer or unreadable manifest is refused with nothing changed and no safety backup; an undecryptable one fails before the safety backup; older and manifest-less backups restore with their version recorded.

## 2026-12-14

**Version:** 2.7.22

### Changed
- **`.env.example` sets the PIN cache to 4 hours** (`PIN_CACHE_DURATION=14400`, was 72000 = 20 hours), the value the manuscript states for the final build. Existing `.env` files keep their own value.
- **Backups need `BACKUP_PASSWORD`.** Without it no backup is written, so no unencrypted copy of the database is made: the backup job refuses before dumping (this also stops the daily backup), Create and Restore are refused before anything is queued or recorded (a restore first backs up the current database), and the Backups page disables **Create Database Backup Now** and says why, in place of the old "stored unencrypted" warning. Older unencrypted backups can still be restored and downloaded. `SECURITY_BASELINES.md` also now covers MySQL's bind address, what is and is not encrypted where it is stored, and the binary log.
- **CI tests the evaluated versions and the stated minimum.** Every push and pull request to main runs the full suite twice in parallel: PHP 8.5 with MySQL 8.4 (the versions the system is developed and evaluated on) and PHP 8.3 with MySQL 8.0 (the minimum in the README and manuscript). Each can also be started alone from Actions > CI > Run workflow. Each job fails if setup gave it other versions than asked for. The job lives in `.github/workflows/tests.yml`, called from `ci.yml`.
- **`composer.json` states the real platform.** PHP `>=8.3 <8.6` (OpenSpout 5.3 installs only on 8.3 to 8.5) and the extensions the system uses (dom, gd, mbstring, openssl, pcntl, pdo_mysql, posix, sodium, zip), so `composer install` names a missing one instead of the app failing later. The README lists the same.
- **One Integrity Check at a time, owned by the server.** Starting a check while one is queued or running attaches to that check instead of queuing another (a MySQL named lock makes the find-or-start one step; the check row and its job are inserted in one transaction). System Overview asks `GET /api/system-health/integrity-active` on every load and shows the running check's progress, so the Back button, another tab or a restarted browser all find it; the elapsed time comes from the server. The progress window is no longer closed by a click outside or Escape: only **Cancel Verification** or the end of the check closes it. A check whose job is gone (worker stopped) is marked failed instead of being waited for.
- **The issues table and Freeze All recheck seal failures.** Invalid Entry Seal and Chain Seal Mismatch rows of documents sealed since the check are no longer listed (a note counts them and says to run the check again), and Freeze All no longer freezes those documents (`SealRecheck`). Hash-link and live-state rows are not rechecked: sealing does not fix them.
- **System Overview refreshes when sealing reports back.** The "Sealing finished" / "Sealing failed" notifications link to System Overview, and the notification poll announces new notifications as a `dts:notification` event; System Overview reloads on one linking to it (after any open dialog closes, never during a check), so the seal panel and the issues table update by themselves.

### Fixed
- A check cancelled while still queued no longer starts anyway, and a cancelled check is no longer recorded as failed.
- A cancel always wins: the job looks for it every 100 documents (was 500), and finishing is claimed in one step (`processing` → `finishing`), so a check cancelled after the job's last look writes no results and stays cancelled. A new check is refused (409) while a cancelled one is still stopping, and a cancel that comes too late (finishing) is refused and shown instead of being reported as done.
- Back or Forward restoring System Overview from the browser's memory reloads it, so it shows the running check and the current state.
- The issues table recheck keeps the stored list when the integrity key is missing instead of failing the page.
- **Browsers no longer run a stale copy of a script or stylesheet after a change.** Static files are served without `Cache-Control`, so a browser could reuse an old `system-overview.js` against new pages (the progress window still closed on an outside click, and nothing reattached after a reload). Every layout now loads `/js` and `/css` files through `asset()`, which adds the file's modification time (`?v=…`): a changed file gets a new URL.
- The Verification Status panel keeps the check's numbers for invalid entry seals and chain seal mismatches and adds "N sealed since the check" under each; the overall status still waits for a new check.

### Tests
- **Test runs cannot overlap.** Every run drops and resets the same `deped_dts_test` database and `.test` folder, so a second run started during another wiped it (one such overlap produced 692 errors). A run now holds a MySQL named lock on the test database from start to end; a second run stops before dropping anything and names the connection holding the lock. `TestLifecycleTest` covers refusal, release and a repeated start.
- `IntegrityCheckRunTest`: attach instead of a second check, the active-check endpoint, an orphaned check marked failed, a new check after one finished, cancelled stays cancelled. `SealUnsealedTest`: rows sealed since the check leave the table and are not frozen by Freeze All.

## 2026-12-14

**Version:** 2.7.21

### Changed
- **Seal N documents** cannot be queued twice: while its job runs, System Overview shows "Sealing N documents in the background" instead of the button, and a second request is refused. When the job ends, sealed documents leave the counts and skipped ones stay; a failed job leaves the list as it was.
- The sealing state files (`integrity-sealable.json`, `integrity-review.json`) are read and changed under a file lock through one helper, `LockedJsonFile`, so a request never sees a half-written file and a request and a job never lose each other's change.

### Tests
- `LockedJsonFileTest`: two processes changing one file lose no change; queued bulk seal refused a second time; the job settles or releases the sealable list.

## 2026-12-12

**Version:** 2.7.20

### Added
- **Needs-review modal** on System Overview. **Review N documents** pages through every review document of the newest Integrity Check (25 per page, with the reason and a link to the document; no longer capped at 1,000). Select rows, a whole page, or all of them, then **Seal selected** (Security PIN) queues one background job. The job keeps only ids on that check's review list (also for "select all", resolved on the server) and seals each on locked rows while its chain still verifies; recorded as `chain_seals_written` with `source: system_overview_review`. Queued documents leave the list and the count at once; when the job ends, sealed ones stay off it and skipped ones (or all, if the job fails) come back. The finished notification counts already-sealed documents apart from skipped ones.

### Changed
- `QueueService::dispatch()` queues every background job (integrity check, report, backup, restore, sealing) instead of five copies of the same insert, and refuses an unknown job class.

### Removed
- The per-document Seal button and `POST /system-health/seal-document/{code}`: the review modal seals one or many.

### Tests
- Full Integrity Check runs with an altered audit log and on a never-sealed database; the notification poll order test no longer depends on the clock crossing a second between inserts.

## 2026-12-12

**Version:** 2.7.19

### Added
- **Seal from the Integrity Check.** The check now sorts every document with a missing seal into Expected, Expected (matches the checkpoint), Needs review and Refused. It uses the earliest `database_sealed` time in the system audit log as the cutoff, partial seals, the newest signed checkpoint and the newest backup restore. System Overview shows the groups, a **Seal N documents** button for both Expected groups (Security PIN; a background job that sorts each document again on rows locked until it is sealed, skips any changed since the check, and notifies on success or failure), a **Seal** button per review document (Security PIN), and the refused documents with their reasons. Both actions are recorded as `chain_seals_written` with their `source`. No command line is needed after restoring an old backup.

### Changed
- The restore notification for unsealed documents points to the Integrity Check and System Overview instead of the `seal-chains.php` command; the audit record still carries the command.
- `SystemAuditService::lookup()` also returns the time of the earliest match; new `latest()` returns the newest. `ChainCheckpointJob::latestIntactHeads()` returns the newest checkpoint's heads when it verifies.

### Tests
- `test:chain-checkpoint-heads`, `test:unsealed-document-classifier`, `test:integrity-check-sealing-groups`, `test:seal-unsealed-job`, `test:seal-unsealed`.

## 2026-12-12

**Version:** 2.7.18

### Added
- **Export chain heads** on System Overview (Admin Utilities). After the Security PIN, the admin downloads `chain-heads-<date_time>.zip`: a fresh signed checkpoint (also kept in `storage/checkpoints/`), `system-public-key.txt`, a copy of the system audit log and `README.txt` with a PHP + sodium snippet that checks the root and the Ed25519 signature on another machine. Kept off the server, an export proves later deletions or rollbacks of log entries, even by someone who holds the integrity key. Each export is recorded as `chain_heads_exported` (before the zip is built, so the exported log contains it). SECURITY_BASELINES section 5 and the admin manual now point to the button instead of copying files by hand.

### Tests
- `test:chain-head-export-service` and `test:chain-head-export`.

## 2026-12-12

**Version:** 2.7.17

### Fixed
- Searching on the Users page (`/users?search=…`) always failed with an internal server error. The query bound one named placeholder (`:search`) twice, which native prepared statements (`PDO::ATTR_EMULATE_PREPARES => false`) refuse with SQLSTATE HY093. Name and email now have their own placeholders.
- A list filter given an array in the query string (for example `?search[]=x`) failed with an internal server error, because `components/table-filters.php` passed it to `htmlspecialchars()`. Non-string values now fall back to the filter's default; the users search ignores them too.

### Tests
- `test:user-list-filter` covers search, search with a role filter, and an array search value.

## 2026-12-12

**Version:** 2.7.16

### Fixed
- The seeders (`fast-seed.php`, `import-legacy.php`) sealed nothing when the system audit log already recorded the database as sealed, for example on a reseed after the first sealing. `sealExisting()` then lists every missing seal for review instead of sealing it, so the next integrity check reported every seeded entry as an invalid entry seal and every document as a chain seal mismatch (seen on 2026-12-12: 633,245 and 100,000 on `deped_dts`, repaired with `php scripts/seal-chains.php --seal-missing-on-sealed-database --database=deped_dts`). Both seeders now call `ChainSealService::sealFreshlySeeded()`, which allows missing seals (the seeder has just truncated the tables and written every chain itself) and stops with an error if anything is left unsealed.

### Tests
- `test:seal-freshly-seeded` and `test:seeder-sealed-database`.

## 2026-11-18

**Version:** 2.7.15

### Security
- The chain seal now covers `documents.released_at`. Neither the state hash nor the chain seal covered the release date, so someone with database access could change it undetected, which shortens or lengthens the turnaround times on the dashboard and in reports. The pre-action check and the integrity check now catch an edited release date.
- The chain seal input is versioned: v2 starts with the marker `"chain-seal-v2"` and adds `released_at`; the old input is kept as v1 in `ChainSealService::chainSealInputV1()`. New writes (`createLog`, `sealExisting`) always produce v2.

### Added
- `php scripts/seal-chains.php --upgrade-chain-seals --database=<name>` re-seals every document whose current chain seal verifies under v1 (proof that it was untampered under the old rules) with the v2 seal. A document that verifies under neither version is listed and left untouched (exit code 2); a document already on v2 is skipped, so a second run changes nothing. Entry seals are never touched. It runs in batches, one transaction per batch, needs `--database` to match `.env` and a valid key, and records `chain_seals_upgraded` (with counts) in the system audit log.
- Integrity check result `chain_seals_old_version` and a System Overview row "Chain seals on the old version", counted apart from chain seal mismatches.

### Changed
- Until the upgrade has run, a document whose chain seal verifies under v1 but not v2 is refused with "Seals need upgrading: an administrator must run php scripts/seal-chains.php --upgrade-chain-seals", is not frozen and is not counted as tampered (the same path as "not sealed yet"). A document matching neither version is a mismatch as before.
- Once `chain_seals_upgraded` is recorded in the system audit log for the database (by the upgrade, or by the first sealing with this version), v1 seals are never accepted again (a restore upgrades the restored data itself, see below). A log that fails verification counts as upgraded (fail closed).
- The upgrade runs once. After `chain_seals_upgraded` is recorded, `--upgrade-chain-seals` upgrades nothing and lists every document whose seal verifies only under v1 as "v1 seal after the upgrade was recorded: investigate" (exit code 2). It refuses (exit code 1, nothing changed) when the system audit log does not verify. Its `UPDATE` is a compare-and-set; a zero row count is reported as "changed concurrently, run again".
- While the audit log does not verify, an action on a document with a v1 seal is refused with "The system audit log does not verify; seals cannot be upgraded until it is restored" (same path as "not sealed yet": not frozen, not blessed).
- `sealExisting()` records `chain_seals_upgraded` on a first full sealing only when it found no v1 seal.
- A backup restore upgrades the restored data's v1 chain seals itself, right after the import and the master migration, with the same code as the command (restore mode, which the command line cannot reach; only seals that verify under v1 become v2). The `backup_restored` audit record (`chain_seals_upgraded`, `chain_seals_left_untouched`) and the "Backup restored" notification give the counts. It does not reopen v1 acceptance for other documents.
- `SystemAuditService::verify()` is cached per process (keyed by file path, size, modification time and key; dropped by `record()`), so a bulk caller does not re-read the whole log per document.
- `seal-chains.php` header comment: the "database is sealed" rule is the `database_sealed` audit-log record, not "any document has a chain seal".

### Upgrade note
- A database sealed by 2.7.12 to 2.7.14 must be upgraded before use: stop the app and worker, back up, run `php scripts/seal-chains.php --upgrade-chain-seals --database=<name>`, run the Integrity Check (0 chain seal mismatches, 0 on the old version), restart. Until then every action on an existing document is refused (nothing is frozen).
- The upgrade runs once; a restore upgrades the restored data itself; after the upgrade v1 seals are never accepted.
- v1 never covered `released_at`: a release date edited before the FIRST upgrade cannot be seen by the upgrade and is sealed as it is. After it, this limit no longer applies.

### Tests
- Tamper matrix row `edit_released_at` (guard and audit). `SealChainsScriptTest`: a database sealed with v1 refuses actions without freezing and reports "old version"; the upgrade converts, leaves entry seals alone and is idempotent; a document edited before the upgrade is listed, not upgraded; after the upgrade a v1 seal is a mismatch (exact counts) and is frozen; the command after the record upgrades nothing and lists a replayed v1 seal; a damaged audit log makes the command refuse and an action refused without freezing; a first sealing over v1 seals does not record the upgrade; the compare-and-set conflict. `RestoreBackupJobTest`: a v1-sealed backup restored on an upgraded database is upgraded by the restore, and a replayed v1 seal on a non-restored document is a mismatch (frozen); refusals without `--database`, with a wrong name and without a key. Golden test for the v2 input.

## 2026-11-18

**Version:** 2.7.14

### Fixed
- `database.sql` no longer starts with `SET FOREIGN_KEY_CHECKS = 0;` and `DROP TABLE IF EXISTS <every table>;`. Running it by accident against a database that holds data wiped every table. It now only creates tables (`CREATE TABLE` without `IF NOT EXISTS`, `departments` first), so on a database that already has them it stops with "Table 'departments' already exists" before changing anything. It builds a new, empty database only; existing databases use `scripts/migrations/master-migration.sql`.

### Changed
- `seed-database.js` `rebuildSchema()` (used by `setup-production-db.js`, only after the seed guard allowed it, i.e. an empty database or `--force`) drops the app's own tables before it builds the schema, instead of relying on the file's `DROP`. It never drops the database: the table list is read from the `CREATE TABLE` statements of `database.sql` plus the legacy names (`job_batches`, `password_reset_tokens`, `sessions`, `prediction_keywords`), foreign key checks are off only for that one `DROP TABLE` in the session, and `CREATE DATABASE IF NOT EXISTS` still creates a missing database. Before anything changes it refuses a system schema (`mysql`, `sys`, `information_schema`, `performance_schema`) always, and a database that holds a table that is not in the list unless `--force` is passed (the message names the tables; with `--force` those tables are kept).
- README: setup and update text say that `database.sql` is for a new empty database only.

### Tests
- `DatabaseSchemaFileTest` (`composer test:database-schema-file`): `database.sql` contains no `DROP`, `TRUNCATE` or `DELETE`; running it again on a populated database (through the `mysql` client and through `SqlScriptRunner`) fails with "already exists" and leaves every row and table unchanged. `SeedGuardTest` checks `rebuildSchema()` on throwaway `_test` databases: leftover tables with the app's names are replaced, a foreign table is refused without `--force` and kept with it, system schemas are refused even with `--force`, and the table list follows `database.sql`.

## 2026-11-18

**Version:** 2.7.13

### Added
- Indexes (in `database.sql` and idempotently in `scripts/migrations/master-migration.sql`), each added because a query in the code uses it (EXPLAIN on the test database, see `IndexUsageTest`): `notifications (department_id, is_read, created_at)` (`idx_notifications_dept_unread`, the unread poll), `jobs (reserved_at, available_at)` (`idx_jobs_claim`, the job claim), `cache (expiration)` (`idx_cache_expiration`, the purge), `purposes (name)` (`idx_purposes_name`, lookups and name-ordered lists) and `departments (name)` UNIQUE (`uq_departments_name`, lookups by name). `documents.updated_at` was not added: the only query that filters on it (the report job) uses `updated_at <= job creation time`, which is not selective, and MySQL does not choose the index for it.
- Hourly purge of expired `cache` rows: `Cache::purgeExpired()` and the scheduled worker task `CachePurgeTask` (persisted in `worker_schedule` as `cache_purge`).
- `App\Modules\Analytics\MetricsBackfillService`: rebuilds `daily_department_metrics`. `MetricsBackfillTask` and `CachePurgeTask` are run, with the rate-limit purge, by `App\Modules\System\PeriodicTasks::runDue()`, which `console.php` calls every loop (testable with a fake clock).
- `Cache::forgetPrefix()` and `Cache::METRICS_PREFIX`: the dashboard payloads computed from `daily_department_metrics` (throughput, average step time, load versus time) are cached under the `metrics:` prefix.
- `SqlScriptRunner::runFile()` returns the notices a script raises (result rows with a `migration_notice` column, constant `SqlScriptRunner::NOTICE_COLUMN`). `RestoreBackupJob` writes them to `error_log`, to the audit record (`migration_notices`) and to the admin's "Backup restored" notification (warning), so the duplicate-department notice is visible when a backup is restored.
- `App\Modules\Users\DepartmentResolver`: the legacy import's find-or-create of a department. `QueueService::nextPending()` and `NotificationService::unreadSql()` hold the claim and poll queries the indexes serve.
- `public/images/DepEd Seal (print).png`: the seal at 375 x 211 px (300 dpi at the 1.25 in the slip prints it), for the tracking slip. The original `DepEd Seal.png` is unchanged.
- Tests: `composer test:index-usage`, `test:sql-script-runner`, `test:metrics-backfill`, `test:cache-purge`, `test:tracking-slip-pdf`; `MasterMigrationTest` builds the previous schema (`tests/Fixtures/database-before-s11.sql`), migrates it twice and compares it with a fresh `database.sql`; `SeedGuardTest` covers the new database handling.

### Changed
- `database.sql` no longer contains `CREATE DATABASE` / `USE`: whoever runs it selects the database. `setup-production-db.js` creates and selects `DB_DATABASE` (utf8mb4) through `seed-database.js`; the seeder guard checks `DB_DATABASE` only (`databaseNamedIn` is removed; the refusal logic is unchanged). Manual setup: `mysql -u <user> -p <database> < database.sql`.
- Metrics backfill: the worker rebuilds only yesterday and today (Asia/Manila calendar days) every 5 minutes instead of truncating and rebuilding everything every 30 minutes. `scripts/backfill-metrics.php --full` rebuilds everything and is what `seed.js` and `fast-seed.php` run. After a rebuild only the metrics cache entries (`metrics:` prefix) are dropped, and only when a row changed (fingerprint of the rebuilt rows before and after, inside the transaction); other cache entries keep their TTL (the old backfill cleared the whole cache). Rows are deleted and re-inserted in one transaction (no empty table for the dashboard, and a failed rebuild keeps the old rows). The estimate for days with completed documents but no measurable step duration is now derived from the department and the day instead of `RAND()`, so repeated rebuilds give identical rows (same 30 to 90 minute range).
- Job claim: `ORDER BY available_at, id` instead of `ORDER BY id`, so the claim reads one row from `idx_jobs_claim` without sorting (jobs are always queued with `available_at` = now, so the order is the same). The worker calls `QueueService::nextPending()`.
- Notification poll: one indexed branch per owner (user, department) joined by `UNION`, instead of `user_id = ? OR department_id = ?`, which MySQL answers with an index merge and a sort. Same rows, same order, same limit of 10.
- The tracking slip embeds the print copy of the seal: the PDF shrinks from about 568 KB to about 76 KB and generates in about 80 ms instead of about 530 ms (mean of 3 x 10 requests each on the test server).
- `SqlScriptRunner` reads and discards the rows of a statement that returns any (a migration notice) before running the next one.
- `import-legacy.php` merges a department name that differs from an existing one only in letter case into that department (the UNIQUE index would refuse the insert) and logs each merge to stderr (`DepartmentResolver`).

### Removed
- Unused Laravel tables `job_batches`, `password_reset_tokens`, `sessions` (PHP sessions are files in `storage/sessions`) and `prediction_keywords`: no SQL in `src/`, `scripts/`, `public/`, `console.php` or `tests/` reads or writes them. The master migration drops them (`DROP TABLE IF EXISTS`); `database.sql` no longer creates them. `cache_locks` is kept: it is unused by code too, but it was not on the approved list and `BackupService::EXCLUDED_TABLES` and the seeders still name it.

### Upgrade note
- Existing databases: back up; run `scripts/migrations/master-migration.sql` against your `DB_DATABASE` (it drops the four unused tables listed above and adds the indexes). If two departments have the same name the migration reports them and keeps a plain index; rename one and run it again. Restart the worker to pick up the 5-minute backfill. No new `.env` settings.

## 2026-11-18

**Version:** 2.7.12

### Added
- Chain seal. `document_logs.seal` (entry seal, see below) and `documents.chain_seal` (`HMAC-SHA256(key, canonical JSON of [document id, status, current_step, current_department_id, decline_reason, released_by_user_id, newest log id, newest block hash, log count])`), both `CHAR(64) NULL`, keyed with `APP_INTEGRITY_KEY`. They close the gap that the state hash does not cover status, step, holder, decline reason or released-by user, and they make a deleted newest entry or an entry written without the key detectable. The seals live in new columns and feed into no block hash, state hash or signature: log format v2 and every existing hash and signature are unchanged.
- `App\Common\Security\IntegrityKey`: the one place that decodes `APP_INTEGRITY_KEY` (strict base64 of exactly 32 bytes) and computes the HMAC; `SystemAuditService` uses it too. `IntegrityKeyMissingException` for a missing key.
- `App\Modules\Integrity\ChainSealService`: entry seal, chain seal (nulls and types normalized in `chainSealInput`), `refresh`, validity checks with `hash_equals`, and `sealExisting` (batched, transactional, idempotent).
- `scripts/seal-chains.php` (`composer run seal-chains`): seals existing data once, verifying first (see below); never overwrites an existing seal; reports seals that do not verify (exit code 2); refuses without a key and when `--database=<name>` differs from the configured database; `--overwrite-existing-seals` additionally requires `--database=<name>` and is recorded in the system audit log.
- Integrity check results: `seal_configured`, `invalid_entry_seals`, `invalid_entry_seal_ids`, `unsealed_entries`, `invalid_chain_seals`, `invalid_chain_seal_tracking_codes`, `unsealed_documents`, reported apart from the hash, signature, live-state, checkpoint and audit-log results. System Overview shows them ("seal not configured" without a key), lists failures as Invalid Entry Seal and Chain Seal Mismatch (Auto-resolve is offered for the latter), and Freeze All covers them.
- Tests: `composer test:integrity-key`, `test:chain-seal`, `test:seal-chains-script`, `test:missing-integrity-key`; new tamper matrix rows (`edit_current_department_id`, `edit_decline_reason`, `append_log_without_key_null_seal`, `append_log_without_key_wrong_seal`, `insider_with_key_edit_status_and_reseal`, `insider_with_key_delete_tail_log_and_reseal`) and a per-channel assertion test; a migration test; benchmark row `chain_seal_refresh`.
- README section "Chain Seal" (what is covered and why, upgrade steps, trust on first use, matrix rows, privileged-insider limitation); admin manual sections for seal results and for what to do when a seal fails.

### Changed
- `HashChainService::createLog` seals every entry and refreshes the document's chain seal in the same transaction (new optional last parameter `$refreshChainSeal`; only the automatic freeze passes `false`, so its mismatch stays flagged). It refuses, writing nothing, when no key is configured.
- `PreActionIntegrityService::passes` also requires a valid seal on the newest entry and a matching chain seal. A document with logs but no chain seal is refused as "not sealed yet" until `seal-chains.php` has run (see Unsealed documents below). A document without logs behaves as before. Without a key it throws `IntegrityKeyMissingException` (the action is refused with a message and an error-log line; nothing is frozen).
- Unfreeze and Auto-resolve restore only from the NEWEST regular (non-admin, non-auto-freeze) entry and never fall back to an older one (that would silently roll the workflow back). If that entry's seal, block hash, link, signature or snapshot/state hash fails, they refuse, change nothing, record `recovery_refused` (document and entry id) in the system audit log, and tell the admin the document can only be fixed by restoring a backup. Both restore status, current step, holder, decline reason and released-by user, write a log entry and re-seal. Unfreeze additionally refuses when the document's content (the fields the state hash covers) no longer matches the verified entry ("Use Auto-resolve to restore it from the last verified entry"); Auto-resolve copies the stored snapshot back after proving it matches its state hash, block hash, signature and seal (nothing is decoded).
- Entry seal: `HMAC-SHA256(key, canonical JSON of [block hash, SHA-256 of the stored document_snapshot text])` through one function (`ChainSealService::entrySeal`), so an edit to any byte of the snapshot invalidates it; every verifier (pre-action check, integrity check, recovery, sealing script) uses it.
- Unsealed documents: a document with log entries but no chain seal (after the migration before sealing, or after restoring an old backup) is no longer treated as tampered. The pre-action check throws `DocumentNotSealedException` ("This document has not been sealed yet; an administrator must run the sealing step."), logs it, and every caller (`DocumentPolicy`, admin freeze, stale-document cleanup) refuses without freezing. The integrity check reports such documents and entries as "unsealed", not as seal failures, so Freeze All ignores them. A document with no log entries passes only while its chain seal is NULL. The "Backup restored" notification and audit record say when the restored data is unsealed.
- `ChainVerificationService`: one implementation of block hash, link, signature, snapshot and live-state checks, used by the integrity check, recovery and the sealing script (the integrity check now also counts a stored `previous_hash` that is not the real parent as a broken link).
- Database sealed record: the first successful sealing (`seal-chains.php`, and the seeders) writes a `database_sealed` event with the database name to the system audit log (`ChainSealService::databaseIsSealed()` reads it through `SystemAuditService::lookup`, after verifying the log; a log that fails verification counts as sealed). Before it exists the default run seals every document whose chain verifies, whatever was submitted since the migration (this fixes the earlier rule "any document has a chain seal", under which one guest submission after the migration made the script list every legacy document for review, and under which NULLing every seal made a sealed database look new). After it exists, nothing that is missing a seal is sealed without `--seal-documents`, `--seal-missing-on-sealed-database` or `--overwrite-existing-seals` (each with `--database`, a warning and an audit record). A restore of a pre-seal backup on a database recorded as sealed needs `--seal-missing-on-sealed-database --database=<name>`; the restore notification and audit record say so. Limit: tamper evidence; someone who can also delete or replace the audit log file could pass a database off as never sealed.
- On a database recorded as sealed, a document with log entries and a NULL or empty chain seal is a chain-seal mismatch everywhere (the pre-action check fails and freezes it, the Integrity Check counts it in `invalid_chain_seals` with its tracking code and reports `database_sealed`, System Overview lists it, Freeze All includes it); "unsealed" (refused, not frozen, benign count) applies only while the database is not recorded as sealed. Recovery of a frozen, legitimately unsealed document says to run the sealing step and writes no `recovery_refused` record; the Unfreeze "content changed" refusal is recorded too.
- `DocumentPolicy::manage()` (intake, decline, release) calls the pre-action check unconditionally, so deleting all log rows of a sealed document no longer lets those actions re-seal it from a new genesis (`passes()` fails a document with no logs and a chain seal).
- `MysqlCli` passes `--default-character-set=utf8mb4` to `mysqldump` and `mysql`; a test takes a backup of a document with accents, an emoji and slashes in title and remarks, restores it and checks the Integrity Check reports 0 invalid entry seals and chain seals (the seals survived the round trip: the entry seal covers the snapshot text as the JSON column stores it, which is stable across dump and restore).
- `HashChainService::createLog` throws when not inside a transaction; `ChainVerificationService::verifyChain` exempts from the snapshot check only entries with `user_id` NULL and action exactly `System Auto-Freeze`.
- Tamper matrix rows added: `edit_newest_snapshot_field`, `null_newest_entry_seal_then_run_sealing_script`.
- Without a key, guests and staff see "The system cannot record this action right now. Please contact the administrator."; the operator text goes to the error log.
- `seal-chains.php` verifies every chain before sealing it (block hashes, links from genesis, signatures, snapshots against state hashes, live row against the newest state hash), refuses and lists (tracking code and reason) chains that fail, and exits 2. Whether the database counts as sealed is decided from the system audit log, not from the data (see "Database sealed record" below); once recorded, documents with a missing seal are listed as "seal missing on a sealed database: review" and not sealed, and a document that has a chain seal but an entry without a seal is always listed; reviewed exceptions: `--seal-documents=<codes>` and `--seal-missing-on-sealed-database`, both needing `--database=<name>`, with a warning and an audit record. `--overwrite-existing-seals` verifies as well. The seeders skip the verification pass (they wrote the data themselves).
- An administrator's freeze of a document that already fails the check does not re-seal the tampered state; the stale-document cleanup job freezes a failing pending document instead of declining and re-sealing it.
- The worker (`console.php`) and `composer run dev` / `prod` refuse to start without a valid `APP_INTEGRITY_KEY`.
- The seeders `fast-seed.php` and `import-legacy.php` seal what they write and refuse to start without the key; `resign-logs.php` re-seals the chains it re-dates. (`seed.js` writes through the application and is sealed by `createLog`.)
- Tamper matrix: `edit_status_only` and `edit_current_step` are now detected by both layers (they were documented as undetected); deleting the newest entry is detected even without a checkpoint; entries written without the key, and `rewrite_whole_chain_with_attacker_keys`, are detected.

### Not changed
- The privileged insider who has both database access and `APP_INTEGRITY_KEY` can recompute seals; only an off-machine checkpoint detects a deleted entry. Documented in the README.
- `DocumentModel::save()` (unused) still writes sealed fields without a log entry; nothing calls it.

### Upgrade note
- Existing databases, in order: back up; run `scripts/migrations/master-migration.sql`; run the full Integrity Check and confirm 100 %; run `php scripts/seal-chains.php` once (trust on first use: it seals what the database holds at that moment); restart the worker. Between the migration and the sealing script, actions on existing documents are refused with a message (they are not frozen). The sealing script verifies each chain first and lists any it refuses. Keep the backup copy of `.env`: without `APP_INTEGRITY_KEY` the seals cannot be verified, and rotating it means re-sealing.

## 2026-11-17

**Version:** 2.7.11

### Added
- `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin` on every PHP response, next to the policy, from the same single place (`App\Common\Http\SecurityHeaders::HEADERS`, sent once from `public/index.php`). `X-Powered-By` is removed with `header_remove()` (on PHP's built-in server `ini_set('expose_php', '0')` at runtime does not remove it; `header_remove()` does).
- The same four headers on everything NGINX answers itself (static files under `public/`, the gateway error page for 502/503/504, and NGINX's own error responses, with `always`), plus `server_tokens off;`. The `add_header` lines are generated from the PHP constants (`SecurityHeaders::nginxAddHeaderDirectives()`) and filled into `nginx/site.conf` by `scripts/server-lib.php` (new `renderNginxConfig()`), so the policy text exists once. PHP-FPM's own copy of these headers and `X-Powered-By` are dropped (`fastcgi_hide_header`, generated the same way), so a proxied response carries each header once. `installNginxConfig` refuses to install a config with an unfilled placeholder.
- `Strict-Transport-Security` is deliberately not sent (self-signed LAN certificate: browsers ignore it, and one that honoured it would remove the certificate-warning bypass); tests assert it is absent.
- Tests: `composer test:security-headers` (replaces `test:content-security-policy`: the exact headers, once each, on a page, JSON, redirect, 404, 419, PJAX 204, the PDF, a backup and a report download, and none of `X-Powered-By`, report-only policy or HSTS), `composer test:content-type` (every route of `public/index.php`, as four roles, plain and as a script request: the `Content-Type` matches the body; downloads have their type and a `Content-Disposition`) and `composer test:nginx-security-headers` (text checks of the rendered template, `nginx -t` and a temporary non-root NGINX instance on a free port that answers a static file, the gateway page and its own 403/404 with the headers; skipped when the `nginx` binary is missing). `test:nginx-error-page` also checks that the gateway page satisfies the policy.
- Browser check (`behavior-check.mjs`): the response headers as the browser receives them; an inline script, an inline event handler, a `javascript:` URL and code from a string (the `eval` path, via `setTimeout`) injected into a page do not run and are reported as enforced violations (only these deliberate violations are excluded from the failure count); a page of the app in an `iframe` of another origin is refused.
- Admin manual FAQ: what to check when a feature silently does nothing after an update (blocked script in the browser console).

### Changed
- The Content Security Policy is enforced: `Content-Security-Policy` replaces `Content-Security-Policy-Report-Only` with the same policy string. Any new inline script, inline event handler or `javascript:` URL is blocked; behaviour goes in `public/js/`.
- `NotificationController::getUnread()` and `markAsRead()` set `Content-Type: application/json` before every answer; their 401 and 500 answers were JSON sent as `text/html`, which `nosniff` makes a real mismatch.
- The database metrics CSV export passes the `fputcsv` escape argument explicitly (PHP 8.4+ deprecates leaving it out; with errors displayed the notice was written into the CSV). The output is unchanged.
- `App\Research\HttpSession` responses also carry `all_headers` (every value of a repeated header), used to assert that a header is sent exactly once.

### Fixed
- `/all-documents` answered 500 to a script (XHR) request: its branch required `src/Views/general/partials/document-list-table.php`, which does not exist (the file came from the Laravel port and no script calls the branch). The dead branch is removed; the route answers the normal page.
- `/statistics` answered 500 to a script request from the admin role (the table fragment needs the released-documents list, which only officers and staff have). The fragment is served only when that list exists; otherwise the normal page.
- `renderNginxConfig()` / `readNginxTemplate()`: a missing, unreadable or empty `nginx/site.conf` is an error before anything is installed (it would otherwise have been installed as an empty config); any leftover `__NAME__` token, digits included, is refused. `SecurityHeaders::nginxDirectiveFor()` also refuses a line break in a header value.
- `ContentTypeTest` extracts every route of `public/index.php` (both quote styles, compared with the number of registration calls) and asserts no route answers 5xx for any role, plain or as a script request.

### Not verified
- The display of the tracking-slip PDF in a real browser's built-in viewer under the enforced policy (`object-src 'none'`, `X-Frame-Options: DENY`) was not tested: headless Chromium has no PDF viewer. The policy is unchanged for the PDF response. Manual check: open a slip from a document page and from the guest success page in each office browser; report a blank or blocked page with the browser and version.

### Upgrade note
- A running server picks up the new `nginx/site.conf` on its next `composer run prod` / `composer run dev` start: both install the site file and run `sudo service nginx restart`. A site file installed some other way must be regenerated from the template.

## 2026-11-16

**Version:** 2.7.10

### Added
- Content Security Policy in report-only mode: `App\Common\Http\SecurityHeaders::send()` (called once in `public/index.php`, before routing) puts `Content-Security-Policy-Report-Only` on every PHP response: `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; font-src 'self' data:; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`. The policy string and the header name are constants, so enforcing it later only switches the name. Nothing is blocked in this version, no other security header is added and NGINX is unchanged (next slice).
- `App\Common\Utils\JsonDataBlock::render()` and `DtsData.read()` (`public/js/core/json-data.js`): the one way server data reaches a script besides `data-*` attributes, an inert `<script type="application/json" id="...">` block written with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`, so `</script>` or `<!--` in data cannot break out. Used for the signed-in user, the console message and the PIN cache token of the layouts, and the requirements of every purpose on the guest welcome page.
- `DtsPage.onLoad(selector, init)` (`public/js/core/page-registry.js`): the one registration mechanism for page scripts. The initializer runs on the first load and after every in-app navigation when the page's root element (`data-page="..."`) is present, never twice for the same element; the teardown it returns runs on `dts:before-swap`.
- `copy_button()` helper (`src/Common/Utils/helpers.php`): the copy button markup that was written six times; the text travels as an escaped `data-copy-text` attribute.
- Tests: `composer test:no-inline-script` (no executable inline script, event handler attribute or `javascript:` URL in any rendered page of any role, the guest, login and error pages; no script or stylesheet from another origin and every script file exists; the sources contain nothing that creates inline script at runtime; hostile text in a JSON block stays data), `composer test:content-security-policy` (the exact policy on a page, a JSON response, a redirect, a 404 page and a file download, and no enforcing header) and `composer test:json-data-block`.
- `scripts/manual/behavior-check.mjs` (run by the same `composer manual:page-screenshots` launcher): one line per page, loaded by hard load and reached by in-app navigation, with the policy violations (directive, blocked resource, file and line), console errors and uncaught exceptions; the same recorder fails the layout and accessibility lines; interaction checks prove the moved features still work after in-app navigation and that one click causes exactly one change or request.

### Changed
- Every inline `<script>` block (25 blocks in 17 view files, about 480 lines in `layouts/app.php`) and every inline event handler attribute (12) moved into files under `public/js/`: `core/` (page registry, JSON reader), `layout/` (theme, navigation menus, notifications and toasts, global confirm, PIN setup prompt, server hand-over), `components/` (signing PIN prompt, sign actions, copy buttons, staff QR scanner, guest QR scanner shared by the welcome and track pages instead of two copies) and `pages/` (backups, users, show-document, manage-documents, welcome, track, login, admin-dashboard, statistics, system-overview). `admin-dashboard.js`, `statistics.js` and `system-health.js` moved into `pages/` (the last one is now `pages/system-overview.js`). The layouts load every script file once, deferred; the theme script stays a blocking file in the head so there is no flash of the wrong theme.
- `pjax-router.js` no longer re-executes scripts after a swap (it cloned every inline script and re-fetched every script file with a cache-busting query); page setup is registered with `DtsPage.onLoad`. After in-app navigation it asks the overlays to close with the `dts:close-overlays` event instead of calling `window.closeMobileMenu()`; its link filter skips every link with a URL scheme. The globals `openRestoreModal`, `openDeclineModal`, `closeDeclineModal`, `closeMobileMenu` and `closeNotificationDropdown` are gone: buttons use `data-` attributes (`data-restore-file-name`, `data-modal`, `data-qr-modal`, `data-qr-camera-modal`, `data-message`, `data-copy-text`) and delegated listeners. `SigningModal.show` keeps its name and signature.
- The `.sign-action` PIN prompt was written four times (backups, system overview, document page, Users reset) and is now one delegated listener (`components/sign-actions.js`); task completion and release buttons (`.complete-btn`) are handled there too, and the decline form is a `.sign-action`. The flow itself (pause the submit, ask for the PIN, fill the hidden PIN field, submit, optionally clear the field) is ONE function, `SigningModal.submitWithPin()` (`components/signing-modal.js`), which `sign-actions.js`, the scan forms (`components/qr-scanner.js`) and the route finalize form (`pages/manage-documents.js`) all call.
- Shared helpers in `public/js/core/`: `DtsUtil.csrfToken()` and `DtsUtil.formatRemainingTime()` (`utils.js`), and `DtsPinToken` (`pin-token.js`), the only place that knows the `dts_pin_token` storage key.
- Every page script stops its timers, polls and Chart instances through the teardown it returns to `DtsPage.onLoad` (statistics, admin dashboard, system overview, tracking page, route builder); none listens to `dts:before-swap` or depends on the router's abort signal to stop a poll (the signal still cancels requests in flight).
- The tracking code finder form (`components/qr-scanner.php`) carries `data-tracking-finder`, `data-code-field` and an optional `data-pin-prompt` instead of an `onsubmit` attribute.
- Security PIN cache token and console messages from the session reach the browser as JSON blocks (`dts-pin-token`, `dts-console-error`, `dts-user-config`) instead of generated script text.
- The error page and the guest and login layouts load `layout/theme-init.js`, `layout/theme-toggle.js` instead of three copies of the theme code.

### Fixed
- Backup Restore, Download and Delete address the file the same way: PHP writes the restore address (`data-restore-url`, `urlencode`) like the other two, and the controller decodes the name with `urldecode` before `basename`. A backup name with a space or a "+" was unreachable by all three actions before (the encoded name was never decoded); a test covers it.
- Guest QR scanner, as a result of sharing one component: the camera failure message now carries the HTTPS hint on both pages (the track page's old text was shorter), and a failed `stop()` of the camera is logged as a warning only. When the QR library is missing the welcome page alerts as before and the track page stays silent as before (`data-qr-missing-library="ignore"`).
- `JsonDataBlock` writes `null` (and an `error_log` line) for a value that cannot be encoded instead of throwing in the middle of a layout.
- A route step added in the route builder inserted the unit name as HTML (a unit named with markup would have been parsed); it is now text.
- The Restore button of a backup put the file name into an `onclick` string, the copy buttons put the text into one (a stack trace with a line break did not copy at all). Both now carry the value in an escaped `data-` attribute.
- The past-reports list and the "Download Spreadsheet Again" link of the statistics page built HTML from job ids and counts of the server answer; they use DOM methods and `encodeURIComponent` now.
- `chart.min.js` was loaded a second time (and re-executed) on System Overview; the guest tracking page now URL-encodes the tracking code in its requests and finds a card by comparing its `data-tracking-code` instead of building a selector from the server answer.

### Removed
- `src/Views/admin/system-health.php`: an unused leftover view (no route renders it) whose button used an inline handler and sent a request without the CSRF token.

## 2026-11-16

**Version:** 2.7.9

### Added
- `public/js/modal-dialog.js` (`ModalDialog.open`, `close`, `closeAll`, plus `.open-modal-btn`, `.close-modal-btn`, `.close-modal-backdrop` and `data-modal-dismissible="false"`): the one shared implementation of the WAI-ARIA modal dialog pattern, loaded by both layouts. Escape closes the top dialog; the focus moves into a dialog on open and back to its opener on close; Tab and Shift+Tab stay inside (focus trap); everything outside the top dialog is `inert` (ancestor siblings are made inert, so it works for dialogs placed inside `#pjax-content` and for dialogs placed in `<body>`); clicks on the backdrop close it; stacked dialogs (the signing PIN dialog over Users reset, backups restore or a document action) close one at a time with the focus returning to the dialog below. Listeners live on `document`, and `pjax-router.js` calls `ModalDialog.closeAll()` before swapping the page, so a dialog open during in-app navigation is closed cleanly and nothing stays inert.
- `scripts/manual/accessibility-check.mjs` (run by the same `composer manual:page-screenshots` launcher, with `browser-common.mjs` shared with `page-screenshots.mjs`): keyboard pass over every dialog and a markup audit of every page at 1280 and 360 px (see the README).
- `tests/Http/AccessibilityMarkupTest.php` (`composer test:accessibility-markup`): one `h1` and no skipped heading level, dialog role/`aria-modal`/label, accessible names of buttons and links, labels of form controls, autocomplete hints, the non-dismissible Security PIN prompt, no duplicate ids, live-region roles, no outline removed without a focus style, no modal opened by hand.
- `field_error_id()` and `field_error_attributes()` helpers: a failed field gets `aria-invalid="true"` and `aria-describedby` pointing at its error message (guest form, login).

### Changed
- Every modal has `role="dialog"`, `aria-modal="true"` and `aria-labelledby` pointing at its visible title (unique ids). `components/modal.php` takes `$modalDismissible`; the mandatory Security PIN prompt sets it to `false`: Escape and clicks outside do nothing, it takes focus and traps it, Log Out stays reachable. Existing functions (`openRestoreModal`, `openDeclineModal`, `SigningModal.show/hide`) keep their names and call the shared module; the per-page open/close code, the `.close-modal-btn` handlers of `layouts/app.php`, `system-health.js` and `admin-dashboard.js`, and the outside-click handlers of the guest QR dialogs were removed. Clicking outside now closes every dialog except the mandatory prompt (the track, restore and reset dialogs did not close on an outside click before).
- Accessible names: icon-only controls (theme toggle, copy buttons, notification dismiss, QR close, pagination arrows, Users and report controls) have an `aria-label` or visually hidden text; decorative SVGs are `aria-hidden`; chart period selects and the backup search have labels. The notification bell has `aria-expanded`, `aria-controls` and its unread count in its accessible name; the user menu button has `aria-expanded` and `aria-controls`.
- Heading order: each app page has one `h1` (the header bar title, formerly `h2`); section headings below it moved one level up (`h3` to `h2`, `h4` to `h3`), keeping their classes, so nothing looks different. Guest pages keep the system name as the only `h1`; the success title is an `h2`. Dialog titles are `h2`.
- Announcements: flash messages and toasts are `role="alert"` for errors and warnings and `role="status"` for success and information (Users, Backup Manager, guest info message too); the tracking error message is an alert linked to its field. They stay live while a dialog is open (see Toasts below).
- Forms: `autocomplete`, `type` and `inputmode` on the guest form (`name`, `email`, `tel`), login (`username`, `current-password`), tracking forms (`off`), Security PIN setup (`new-password`) and the signing PIN field (`off`, so a password manager does not offer the sign-in password or save the PIN).
- Keyboard: the user menu and the notification list close on Escape and return the focus to their button. Focus rings were added to every interactive element that removed its outline without a replacement. The integrity-check button works again after its progress dialog is dismissed and re-opens the progress instead of starting a second check.
- Signing PIN dialog: the PIN field is cleared whenever the dialog closes.
- Dismissible dialogs: these can now be closed with Escape or a click outside, which they could not (or, for some, only on a hard-loaded page) before: report progress, integrity progress, the guest track dialogs, backups restore and Users reset. Closing the report or integrity progress hides it while the job keeps running; the Generate / Run button then re-opens the progress instead of starting a second job, there is exactly one polling interval, and `pjax-router.js` fires `dts:before-swap` so both pages stop polling (no download, no `window.location.reload()` on an unrelated page) when the user navigates away. The mandatory Security PIN prompt stays non-dismissible.
- Toasts: `#toast-container` is a live region the shared module never makes inert (`data-modal-live-region`; the module keeps its ancestors live and makes their other children inert), so a toast stays visible above an open dialog and is announced; its dismiss buttons work with the pointer, and Tab stays inside the dialog.
- Security PIN prompt: a refused setup (mismatch, too short, equals the password, lockout, already set) is shown inside the prompt in a `role="alert"` element that both PIN fields reference with `aria-describedby` and `aria-invalid`, in addition to the toast.
- Route builder: the `×` buttons are named `Remove step: <unit>`. The accessible-name checks (PHPUnit and browser) now reject names made only of symbols or punctuation.
- Fixed: `.confirm-action` forms (Clear cache, Clear ALL failed jobs, per-job Resolve, Users deactivate and reactivate) asked for no confirmation after an in-app navigation, because the layout bound them once at load. One delegated `submit` listener on `document` now handles them. The other page bindings (`.sign-action` forms, the reset, restore, decline, scan and complete buttons, report and integrity controls) are bound by scripts that re-run on every page render, so they were not affected.
- Escape: the user menu and notification list handlers ignore an Escape a dialog already handled. The bell's name is updated from one unread set (page list, polls, dismissals). Openers are passed explicitly (`SigningModal.show(message, callback, opener)`, `openRestoreModal(file, this)`, `openDeclineModal(this)`) instead of relying on `document.activeElement`. The guest QR dialogs stop a camera whose start was still pending when the dialog closed, and can start it again. `modal-dialog.js` drops detached dialogs in its keydown and focusin handlers.
- Browser check: Tab and Shift+Tab are pressed at least (controls + 2) times with explicit wrap assertions, lower dialogs are re-checked after the top one closes, lower-first closing, Verify Hash through its real opener, a camera stub that reports scanning, Generate twice, confirm after navigation, the refused PIN, and a visible toast above every dialog. The launcher stores one integrity result and one failed job in the test database for this.
- Known limitation: a password manager may still offer to save or fill a Security PIN (`autocomplete` is a hint that browsers decide on).
- `public/css/tailwind.css` rebuilt (new focus ring classes).

### Removed
- Unused code of the global confirm dialog that looked for an element that never existed (`.fixed.inset-0.bg-gray-900`).

## 2026-11-16

**Version:** 2.7.8

### Changed
- Responsive layout: the main pages are usable at 360 px without the page scrolling sideways, and look the same at desktop width (1280 px and up).
- Navigation: below the `lg` breakpoint the role's links are in a navigation menu opened by a menu button (`aria-controls`, `aria-expanded`, a visually hidden label). The links are defined once in `layouts/app.php` and rendered for both the desktop bar and the menu; the menu also holds the change-password link and Log Out. In-app navigation (`pjax-router.js`) swaps the menu links so the active link stays current and closes the menu. The theme toggle and the notification bell stay visible on phones.
- Dropdowns and toasts: the notification list spans the viewport width on phones and drops down from the bell from `sm` up; toasts span the width on phones.
- Page containers: the fixed side margin `mx-[20vh]` now applies only from the `xl` breakpoint (1280 px); smaller screens get normal padding. Applied to every page that had it (including account password, system health, backups and Users). **Deliberate change:** between 1024 and 1279 px, page content is now full width with normal padding; it used to keep the wide side margin there.
- The filter row of `components/table-filters.php` (Intake, Completed, Tasks, All Documents, Users and the data panels) wraps inside its card instead of forcing one line from `md` up; before, the Clear button stuck out past the card at 1280 px. Look unchanged when the controls fit.
- The mobile menu swaps all page-dependent entries (role links and Change password) with in-app navigation; it closes when the viewport grows past `lg` and when the notification list opens (and the list closes when the menu opens).
- Admin dashboard: three chart-header controls no longer stick out of their cards at 360 and 1280 px; the Users reset and backups restore modals keep a side margin on phones.
- Header and button rows (document view, manage route, hash chain, Users, data panels, department analytics, pagination, modal footer, admin dashboard chart headers) stack vertically on small screens. The guest layout leaves a row for the fixed button bar above the logo.
- `components/table.php` always wraps the table in a horizontally scrollable container.
- `public/css/tailwind.css` rebuilt.

### Added
- `composer manual:page-screenshots` (`scripts/manual/page-screenshots.php` and `.mjs`): screenshots every main page at 360 px and 1280 px against the test database and reports horizontal overflow (see the README, manual tests).
- Tests in `LayoutAssetsTest`: menu button and `aria-controls`, mobile menu equals desktop bar per role, active link in both, scrollable table wrapper, no unconditional `mx-[20vh]`, new classes exist in the built CSS.

## 2026-11-16

**Version:** 2.7.7

### Security
- Per-IP rate limiting of the public guest routes (`RateLimitMiddleware`, `RateLimitService`): fixed window of 60 seconds per client and route. `POST /submit-document` allows 10 requests, `GET /documents/{code}/print-tracking-form` 10, `GET /track` 60, `GET /api/track/module/{code}` 120 and `GET /api/track/status` 240. The limits are constants of `RateLimitMiddleware` (the only place they are written), the limiter is the first middleware of each route, and they apply to signed-in users on those routes too. A request over the limit gets HTTP 429 with `Retry-After` and the styled page ("Too many requests came from your connection…", with the seconds to wait), or JSON for `/api/` and XHR callers; it does no other work, so a refused submission creates no document.
- The client is `REMOTE_ADDR` only; `X-Forwarded-For` and similar headers are ignored because the caller chooses them. Behind a reverse proxy that does not pass the real address in `REMOTE_ADDR`, every visitor would share one counter (the documented NGINX + PHP-FPM setup passes it).
- Counters live in the new `rate_limits` table under SHA-256 of route and IP (no IP address is stored). Each hit is one atomic `INSERT … ON DUPLICATE KEY UPDATE` on the limiter's own database connection, so simultaneous requests cannot exceed the limit and a hit stays counted when the request's transaction rolls back. The worker deletes expired counters hourly (scheduled task `rate_limit_purge`, `RateLimitPurgeTask`).
- Fail open, like `AttemptThrottleService`: when the `rate_limits` table is missing (migration not run) or the limiter's query fails, the request is allowed and one line is written to PHP's error log.

### Added
- `RATE_LIMIT_ENABLED` in `.env` (default `true` when absent; a real environment variable of the same name takes precedence over `.env`; an unrecognised value counts as on). Keep it on a real server. Set it to `false` only while running `composer seed:dev` (`scripts/seeders/seed.js`), `composer manual:live-concurrency` or a benchmark against a server from one IP.
- `scripts/seeders/seed.js` stops at the first HTTP 429 with a message naming `RATE_LIMIT_ENABLED` instead of failing thousands of requests (`rateLimitMessage()` in `seed-guard.js`).
- The tracking page backs off on HTTP 429: it shows how long to wait when a card cannot be loaded and pauses its 60-second status polling until `Retry-After` has passed.
- `Database::openConnection()` opens an independent connection with the application's settings (used by the limiter).
- Tests `RateLimitServiceTest`, `RateLimitMiddlewareTest`, `RateLimitHttpTest` and `RateLimitPurgeTaskTest` (`composer run test:rate-limit-service`, `test:rate-limit-middleware`, `test:rate-limit-http`, `test:rate-limit-purge-task`); `MasterMigrationTest` covers the new table and `SeedGuardTest` the seeder message. `HttpClient::startWithoutRateLimit()` starts a test server with the limiter off; the SQL-injection suite, the guest-submission concurrency test and the guest loop of the benchmark use it.

### Upgrade note
- Run `working-php/scripts/migrations/master-migration.sql` (adds the `rate_limits` table; safe to run again). Until it exists the limits are off and a line is written to PHP's error log.
- Seeding the API seeder, the live concurrency run or a benchmark against a running server from one IP needs `RATE_LIMIT_ENABLED=false` for the run (restart PHP-FPM after changing `.env`), then back to `true`. `seed:prod` and `seed:fast` write to the database directly and are not affected.

## 2026-11-15 06:19

**Version:** 2.7.6-Release+202611150619

### Security
- Users change their own sign-in password at **Change password** (user menu, `/account/password`, any role). Five wrong current passwords within a minute time the user out for one minute, like login and PIN entry, and a correct password is refused while timed out. An account can also change its password (or hit the "must differ from your Security PIN" refusal) at most five times per minute, so the form cannot be used to guess the PIN. A user creates their Security PIN first; until then the change-password form is refused. A successful change signs the user out everywhere, the current session included: the browser lands on the login page with "Your password has been changed. Please sign in again."
- An admin reset of the sign-in password ends all of that user's signed-in sessions (an admin who resets their own password is signed out too). `users.session_version` is raised by a reset or change; the session stores the value at sign-in and `AuthMiddleware` ends a session whose value differs ("Your password was reset. Please sign in again."; a session without a stored value counts as 0). A Security PIN-only reset does not end sessions. The new password needs at least 10 characters (any mix of letters, numbers and symbols), must match its confirmation, must differ from the current password and from `password`, and must not be the user's Security PIN. The PIN check unlocks the user's signing key with the new password without signing anything and without counting toward the PIN lockout (`DigitalSignatureService::unlocksKey`).
- A new Security PIN needs at least 10 characters (any characters; before, 6) and must differ from the sign-in password. The minimum is one constant, `CredentialPolicy::MIN_LENGTH`, used for passwords and PINs. Existing shorter PINs keep working: nothing re-validates a PIN's length when it is used to sign. `POST /security-key` now refuses an account that already has a key, so a Security PIN can only be replaced through an admin reset; each PIN refused for equalling the sign-in password counts as a failed attempt (five in a minute time the form out), so the form is no password oracle.
- The admin no longer types or sees another person's password. A new account starts with the default password `password` (`CredentialPolicy::DEFAULT_PASSWORD`, the only password allowed to be shorter than 10 characters). The Users page no longer has password fields; editing an account never changes a password.
- The **Reset** button on the Users page opens a modal with three choices: Sign-in password (back to `password`), Security PIN (clears the key, as **Reset Signature** did) or Both. Confirming asks for the admin's own Security PIN (wrong PINs count toward the PIN lockout), and each reset is recorded in the system audit log as `user_credentials_reset` (`target_user_id`, `target`, `user_id`). `POST /users/{id}/reset-credentials` replaces `POST /users/{id}/reset-signature`, which no longer exists. Reset is offered for every active account, also one without a Security PIN.
- The check of the admin's PIN is one shared class, `PinConfirmationService`, used by the backups page and the reset.

### Added
- Password reminder (nothing is forced). `users.must_change_password` is set when an admin creates an account or resets its sign-in password, and when someone signs in with the literal password `password`; the seeded accounts of `setup-production-db.js` start with it set. On every successful sign-in while it is set, the user gets one notification, "You are using the default password." or "Your password was set by an administrator.", with a **Change password** link; earlier reminders are removed first. The reminder pops up as a toast on the first page after sign-in and then stays in the notification list (`NotificationService::toastOnNextPage()` marks any stored notification to be toasted once on the next page; `notifyUser()` now returns the new id). Changing the password clears the flag and the reminders.
- Notifications can carry an optional link (`notifications.link`, `notifications.link_label`), shown below the message in the notification list and in toasts. Only internal paths starting with `/` are kept (no `//`, whitespace, control characters or backslashes). A failure while storing the reminder is logged and never fails the sign-in.
- Tests `AccountPasswordTest` (`composer run test:account-password`) and `CredentialResetTest` (`composer run test:credential-reset`); `MasterMigrationTest` covers the new columns.

### Fixed
- Open redirect through the Referer header: every redirect target taken from the Referer (the exception redirect in `Router`, and the "back" redirects of the document, task, releasing and system-health controllers, plus the document page's remembered return URL) now goes through one function, `SafeRedirect::localPath()` / `refererOr()`: only a path on this site is used (as path and query), never a foreign host, `//host`, a backslash, whitespace or a control character; otherwise the fallback is used. `PjaxRedirect` announces only such local paths (an off-site or malformed target stays a normal redirect), adds `Vary: X-PJAX`, and `pjax-router.js` resolves the announced target against its own origin and navigates with `location.replace()` so Back does not return to an entry that redirects again. Notification links share the same relative-path check.
- An exception in a page request: a failing POST redirects back (it cannot loop) even to the page holding its form; a failing GET shows the 500 page when there is no usable same-site Referer or the Referer is the failing page itself, instead of redirecting to `/` (which could bounce straight back). `render_error_page()` discards output buffered before the failure, so a half-rendered page is not followed by the error page, and an error is never written to the response cache.
- The sign-in page now shows why a session ended (password reset or changed, idle expiry, deactivated account) also after in-app navigation. No flash message is lost on any redirect during in-app navigation any more: for a request from the navigation script (`X-PJAX: true`, `request_is_pjax()`), `PjaxRedirect` (registered in `public/index.php` with `header_register_callback()`) replaces the `Location` header, just before the headers are sent, by status 204 and an `X-PJAX-Location` header, and `pjax-router.js` loads that same-origin path itself. Before, `fetch()` followed the redirect, the target page was rendered inside it and consumed the message (for example why a session ended, or "User not found."), and the full load that followed showed none.
- Common HTTP errors have a styled page (`render_error_page()`, `ErrorPage`, `src/Views/errors/error.php`): 403, 404, 405, 419, 429 (sends `Retry-After` when given seconds), 500 and 503, with a generic page for other statuses. It shows the status, what happened and a button to the person's home page (or the start page for a guest), needs neither the database nor a session, and never shows exception text, paths or traces. Requests that expect JSON get the same status with `{"success": false, "message": …}`. Unknown routes, CSRF mismatches (419), role violations (403) and missing documents use it. When an exception in a page request would redirect back to the page that just failed, the 500 page is shown instead of looping. Test-only routes `/__test/error` and `/__test/throw` exist under `APP_ENV=testing`.
- Errors raised by NGINX itself are styled too: when PHP-FPM cannot be reached, NGINX answers 502, 503 or 504 with the static page `public/errors/gateway.html` ("The system is temporarily unavailable", wait and reload, contact the administrator; readable without the stylesheet and without JavaScript, dark mode by device setting). `nginx/site.conf` has `error_page 502 503 504 /errors/gateway.html;` and an `internal` location for it; the status code is kept. `composer run prod`/`dev` install the file from this template, so a restart picks it up.

### Changed
- Wrong attempts allowed per minute: 5 instead of 3 (`AttemptThrottleService::MAX_FAILURES`). It applies to every limited action together: sign-in, Security PIN entry, the current-password check of a password change, password changes, and PIN creation. The window and the lockout stay one minute.
- A failed sign-in keeps the username in the field and clears only the password, puts the focus in the password field, and shows one message for an unknown username, a wrong password and a deactivated account: "Wrong username or password. Please double-check and try again." The lockout message is unchanged and the username is kept then too. The password is never put back into the page or the session.
- The Security PIN setup prompt says what the PIN is, asks for at least 10 characters instead of "6-digit", and, like the change-password page, warns that using one passcode for sign-in and signing is a security risk.
- Test fixtures sign in with `TestDatabase::PASSWORD` (`Fixture-Pass-2026`), no longer `password`, so test logins raise no reminder.

### Upgrade note
- Run `working-php/scripts/migrations/master-migration.sql` (adds `users.must_change_password`, `users.session_version`, `notifications.link` and `notifications.link_label`; safe to run again). Without it, signing in with the default password and any page that stores a notification fail. Existing accounts are not flagged by the migration; an account is reminded from the next time it is reset or signs in with `password`.
- Seeded accounts still use `password` as the sign-in password. Change them (each owner signs in and uses **Change password**), and create a new Security PIN of at least 10 characters where a seeded PIN is shorter.

## 2026-11-14 21:46

**Version:** 2.7.5-Release+202611142146

### Security
- Downloading a backup requires the admin's Security PIN as well, and the download is recorded (`backup_downloaded`) in the system audit log. The download is now a POST form; the old link (GET) no longer serves the file, so a link alone cannot be used to fetch a backup.
- Restoring or deleting a backup requires the admin's Security PIN, proved by signing as for any signed action; wrong PINs count toward the PIN lockout. Before, either took one click.
- Every restore first saves the current database as a `<database>_pre-restore_…` backup, and does not run if that fails. Making that safety backup never expires old backups, so the backup being restored cannot be deleted under it. The admin who asked is notified when the restore finishes (document counts before and after, and the safety backup's name) and when it fails (the reason, and the safety backup's name); a notification that cannot be stored, for example because the restored backup predates the admin's account, does not turn a finished restore into a failed job.
- System audit log (`storage/logs/system-audit.log`, `SystemAuditService`): backup requests, restore requests, restores (with counts), failed restores and deletions are recorded outside the database. Each line carries an HMAC-SHA256 under `APP_INTEGRITY_KEY` that includes the previous line's, so an edited line, a removed middle line and reordered lines are detected. The integrity check verifies it, and System Overview shows "System audit log: intact" or the altered line numbers. Lines cut off the end are not detectable.
- Backup archives are encrypted with AES-256 under `BACKUP_PASSWORD`. Without a password backups are still written, unencrypted, and the backups page warns. Backups made before this version restore as before.
- A backup archive is accepted for restore only if it holds exactly one file with a plain name ending in `.sql`, so a crafted archive cannot write outside the backup folder.
- `composer run seed:prod` refuses to rebuild a database that already holds documents or users unless `-- --force` is passed (`scripts/seeders/seed-guard.js`). It checks the database in `.env` and the one `database.sql` itself names, and a refused run changes nothing: sessions, cached pages and keys are only touched after the check. It clears this app's `storage/sessions`, no longer the session folder all PHP apps share.
- Sessions are stored in the app's own folder, `storage/sessions`, instead of the folder every PHP app on the server shares, and the app removes expired ones itself (`SessionService`). A session may stay idle for `SESSION_LIFETIME` seconds (default 43200, 12 hours): `AuthMiddleware` ends a session on its first request after the limit, and background requests (the notification poll, chart data) do not count as activity, so an open but unattended tab expires too.
- `seed.js` clears caches and sessions through the file system API (`scripts/seeders/seed-files.js`), touching only this app's folders. Before, it ran `rm -rf … /tmp/sess_*` through a shell, which also deleted other apps' sessions.

### Changed
- Backup and restore write their intermediate SQL file into a working folder of its own under `storage/temp/` and remove it when they finish, so `storage/app/backups/` holds only finished `.zip` files. Each working folder is locked (`flock`) while its job runs, so a job never removes the folder of one that is still running. Working folders of a job that was killed are cleared by the next backup or restore once no running job holds them (`BackupService::clearAbandonedWorkingDirectories`). The job time limit is one constant, `BackupService::JOB_TIME_LIMIT_SECONDS`.

### Added
- `php scripts/generate-keys.php --integrity` creates `APP_INTEGRITY_KEY`; `seed:prod` runs it.
- `.env` keys: `APP_INTEGRITY_KEY`, `BACKUP_PASSWORD`, `SESSION_LIFETIME`.
- README section "Vendor-Recommended Security Baselines": every security setup step in one place (secrets, accounts and PINs, network, backups, evidence kept off the server, routine checks, and a check to run after an install or update). The security instructions that were spread over other sections now link to it.

### Upgrade note
- Run `php scripts/generate-keys.php --integrity`, set `BACKUP_PASSWORD` in `.env`, and keep copies of both (and of `SYSTEM_SIGNING_SECRET`) away from the server.
- Everyone signs in again once, because sessions move to `storage/sessions`. `storage/sessions` and `storage/logs/system-audit.log` are created by whichever process uses them first; the web server's user and the worker's user must both be able to write to `storage/` (run them as the same user, as `composer run dev` and the `dts-worker.service` template do).
- Test setup: `APP_ENV=testing php scripts/generate-keys.php --integrity`, and `BACKUP_PASSWORD=test-backup-password` in `.env.testing` (see `.env.testing.example`).

## 2026-11-14 19:22

**Version:** 2.7.4-Release+202611141922

### Added
- Job heartbeat. While a queue job runs, a helper process (`scripts/job-heartbeat.php`, started by `runner.php`) writes `jobs.heartbeat_at` every `JOB_HEARTBEAT_SECONDS` (default 10) on its own database connection, so it keeps reporting while the job is inside a long dump or query. It stops when the job ends or its runner process is gone. A reserved job with no heartbeat for `JOB_ABANDONED_SECONDS` (default 60) is recorded under Failed Jobs ("stopped sending its health ping") and removed from the queue; it is never retried automatically. The timeout is never shorter than three heartbeats, the helper keeps trying through database errors, and the worker waits one round after a start or a pause before it checks. Before, a job whose process died stayed reserved forever and nothing showed it.
- `Common/Database/MysqlCli`: mysqldump and mysql run as argument arrays through `proc_open`, with the password in the child's environment and the port passed. Before, backups built a shell command string, and mysqldump's error text was written into the `.sql` file.
- `Modules/System/BackupService` and `Modules/System/QueueService`.

### Fixed
- A job is claimed by exactly one worker (`QueueService::claim` uses the claiming UPDATE's row count). Before, the follow-up check also passed for a second worker, so two workers could run the same job.
- The worker re-opens its database connection when MySQL has dropped it (`Database::ensureConnected()`, on every poll). Before, a restart of MySQL or an idle timeout left the worker failing on every query.
- A failed dump or a failed archive (for example on a full disk) leaves no backup file and is reported as a failure; before, an incomplete zip was reported as a successful backup. A failed restore removes the extracted SQL file.
- A job is recorded under Failed Jobs once: `runner.php` finishes and fails jobs through `QueueService`, which records a failure only when it removed the job itself.

### Changed
- Backups leave out `jobs`, `cache`, `cache_locks` and `worker_schedule`, so restoring a backup made from this version on no longer replaces the running server's queue (including the restore job's own row). Backups made by earlier versions still contain those tables; after restoring one, the job that created that backup can appear once under Failed Jobs as abandoned and can be deleted.
- Backup files are named after the database they were taken from (`<database>_<Y_m_d_His>_<documents>.sql.zip`) instead of always `deped_dts_…`.
- Backups expire by age: each new backup deletes backups older than `BACKUP_KEEP_DAYS` (default 14), always keeping the newest. `0` keeps every backup. Before, backups were never deleted.
- Every file a test creates is under `working-php/.test/` (response cache, checkpoints, integrity result, backups, navigation log, temporary files via `Tests\Support\TestFiles`), removed when a run starts and ends. Before, tests used `cache/responses-test`, `storage/checkpoints-test`, the real `storage/app/backups/` and the system temp directory.

### Upgrade note
- Run `scripts/migrations/master-migration.sql` (adds `jobs.heartbeat_at`), then restart `composer run dev` or `dts-worker.service`. Add `JOB_HEARTBEAT_SECONDS`, `JOB_ABANDONED_SECONDS` and `BACKUP_KEEP_DAYS` to `.env` only if you want values other than the defaults.

## 2026-11-14 14:02

**Version:** 2.7.3-Release+202611141402

### Security
- Tracking slips are no longer printable by anyone who knows a tracking code. `GET /documents/{code}/print-tracking-form` serves the PDF, which carries the submitter's contact details, only to the browser session that submitted the document (the newest 20 codes per session, cleared when someone signs in on that browser) or to a signed-in user allowed to view it (`DocumentPolicy::view`: officers and admins, and staff whose department is on the route). Anyone else gets a 403, and staff outside the route are returned to their dashboard. A deactivated account's still-open session is refused on this route too (it has no `AuthMiddleware`, because guests use it).
- The response cache stores bare URLs only. Requests that differed only in their query string (`/?x=1`, `/?x=2`, …) each created a cache file, without signing in.
- Login runs one bcrypt check even when the username does not exist. Before, an unknown username was refused in about 3 ms and a wrong password in about 50 ms, which revealed which usernames exist. Accounts whose password was set through the UI use PHP's current default cost, so timing can still differ slightly between cost classes, but no longer between "exists" and "does not exist".
- Spreadsheet reports write every data cell as text (`ReleasedReportService::toRow`). A title, district or submitter name starting with `=` was written as a live formula (formula injection).
- Report requests store only the report's filters (`date`, `purpose`, `submitter`, `search`; `ReleasedReportService::sanitizeFilters`). Before, the whole form was stored in `report_jobs.filters` and in the queued job, including the CSRF token.
- A report job can be downloaded, inspected (`/statistics/report/status`) and cancelled only by the user who requested it. Before, any signed-in officer or staff member who knew or guessed a job id (ids are time-based) could download another user's report, read its filters, or cancel it.

## 2026-11-13 17:07

**Version:** 2.7.2-Release+202611131707

### Fixed
- Accounts created or edited by the admin get a department. Before, a new account was always saved without one and editing never changed it, so a staff account created in the UI could not act on any document. The create and edit forms have a department field; staff and Records Officers need a department, a Records Officer must belong to the Records Unit, an admin has none, and the role must be one of staff, officer or admin (`UserService::departmentFor`).
- Users page: "All Roles" lists every role (it filtered on a role named `all` and showed nothing); unknown role values are ignored.
- Officer intake and completed-task lists: the date filter works (it referenced a column that does not exist, `max_logs.handled_at`, and failed with a database error).
- Document list date filters ignore a value that is not a real `Y-m-d` date (a malformed `?date=` emptied the list).
- A role submitted as an array on the user forms is refused as an invalid role instead of causing a server error.
- A signed-in user's name, role and department are re-read from the database on every request (`AuthMiddleware`). Before, they were copied into the session at login only, so a demoted admin kept admin access, and a user moved to another department kept seeing the old department's task list, until they signed in again.
- Deleting one or all failed jobs returns to System Overview (it redirected to `/system-health`, which does not exist).
- Validation errors show as plain sentences. They were joined with `<br>`, which every page escapes, so the tag was printed literally. Login, guest submission and the user forms now share `validation_error_message()`.

### Verified, no change
- The admin hash debugger already inserts database values as text (`public/js/system-health.js`), so SPEC bug 14 needed no fix.

## 2026-11-12 20:36

**Version:** 2.7.1-Release+202611122036

### Added
- Thesis test commands: `composer run test:workflow` (document workflow from submission and intake to receive, complete and release, with the department-step rules; PHPUnit group `thesis-workflow`) and `composer run test:integrity` (tamper matrix, signature verification, signer protection; group `thesis-integrity`). `test:concurrency` is unchanged.
- One script per test class: `composer run test:<name>` (class name without `Test`, kebab-case, e.g. `test:lifecycle`, `test:tamper-injection`), each with a description in `composer list` and listed by category in the README. `ComposerScriptsTest` fails when a test class has no script, description or README entry.
- `composer run evidence` runs the thesis evidence set (all default suites incl. security, workflow, integrity ×`EVIDENCE_RUNS`, concurrency with `CONCURRENCY_RUNS=EVIDENCE_RUNS`; default 5) into one folder, `storage/test-results/<YYYYMMDD-HHMMSS>-evidence/`, with one subfolder per run, a `README.md` index (status, inherited settings such as `TEST_BASE_URL` and `CONCURRENCY_WORKERS`, machine, and per run the command, exit code, duration and test counts; rewritten after every run and marked in progress until complete) and `run.json`. `--list` prints the commands only. Before, every command wrote its own run folder and evidence sets were assembled by hand.

## 2026-11-12 19:01

**Version:** 2.7.0-Release+202611121901

### Changed
- Users are deactivated, never deleted. **Delete** on the users page (and `DELETE /users/{id}`, `POST /users/{id}/delete`) now sets `users.deactivated_at`; the account stays in the list with a "Deactivated" badge and a **Reactivate** button (`POST /users/{id}/reactivate`). Before, deleting a user set `document_logs.user_id` to NULL and deleted their key history, so every entry they had signed failed verification. `document_logs.user_id` and `user_public_key_histories.user_id` are now `ON DELETE RESTRICT`, so even a raw SQL `DELETE` of a signer is refused. Admins still cannot deactivate their own account.
- A deactivated user cannot sign in (the login answers like a wrong password, without revealing the account state) and is signed out on their next request: page requests go to the login page with "Your account is no longer active."; `/api/*`, XHR and JSON requests get HTTP 401 JSON, and the notification poller then opens the login page. Requests without a session to `/api/*` also get 401 JSON instead of a redirect (one shared check, `request_expects_json()`, now used by the router and `AuthMiddleware`). Reactivation restores sign-in with the existing signing key.
- Restoring a backup re-applies `scripts/migrations/master-migration.sql` afterwards (`SqlScriptRunner`), so a backup taken before a schema change no longer brings back an outdated schema. Without this, restoring a pre-2.7.0 backup removed `users.deactivated_at` and every sign-in failed.
- Admins follow the department-step rule for receive and complete in `DocumentPolicy::process`, like officers and staff. Over HTTP this was already enforced, since the receive and complete routes are open to staff and officers only; before, the policy itself let admins through, so any other caller of `DocumentWorkflowService` (a script, job or future route) could complete another unit's step as an admin. Freeze, unfreeze and auto-resolve stay admin-only through their own policies.

### Upgrade note
- Existing databases: run `scripts/migrations/master-migration.sql` (adds `users.deactivated_at`, converts the two foreign keys to `ON DELETE RESTRICT`; safe to run again). Log entries of users deleted before this version keep `user_id` NULL and remain unverifiable; the migration cannot restore them.

## 2026-10-30 16:54

**Version:** 2.6.2-Release+202610301654

### Fixed
- Worker restarts no longer postpone scheduled tasks. The last-run time of each task (checkpoint, metrics sampling, backfill, rollup, cache cleanup, stale-document cleanup) is stored in the new `worker_schedule` table (`WorkerScheduleService`) instead of process memory. Before, every restart (including the planned re-exec after 100 jobs) pushed each daily task back 24 hours, so a worker that restarted more than once a day never wrote a checkpoint. A task that has never run is due immediately; after downtime a task runs once.
- `composer run dev` keeps the worker running: a watchdog relaunches it within about 5 seconds if it exits, and Ctrl+C now stops the worker too. Before, the worker started with `&` ignored Ctrl+C and kept running, and a crashed worker stayed down. Workers are found by script path (`workerPids()`), so a worker after its planned re-exec (`/usr/bin/php8.x console.php`) is recognised and never duplicated.
- The worker log is opened in append mode (`>>`), so logrotate's `copytruncate` can empty it without leaving a sparse file.

### Added
- `deploy/dts-worker.service` (systemd unit: start at boot, restart on exit) and `deploy/dts.logrotate` (worker log rotation).
- README section "Running Continuously on Linux": what the app, the operating system and the administrator each keep bounded; installing the worker service; making sure logrotate and the PHP session cleaner actually run (systemd timers, or cron in containers, Distrobox and WSL); disk planning for what is kept forever. Admin manual section 4.5 states these deployment requirements.

### Changed
- Checkpoints are kept forever (documented): about 8.5 MB per day at 100,000 documents.

### Upgrade note
- Existing databases: run `scripts/migrations/master-migration.sql` (adds `worker_schedule`) before starting the new worker; without the table the worker exits at start-up.

## 2026-10-30 15:36

**Version:** 2.6.1-Release+202610301536

### Added
- ICT Unit department, with the `ict.unit` staff account (password `password`), in the production seeder (`setup-production-db.js`). The ICT Unit can now be added as a route step at intake. The system has 15 departments.

### Changed
- After a successful decline, the officer goes to their role dashboard (`/dashboard`, i.e. `/intake`) instead of back to the document's manage page, which showed "Management Unauthorized" for the now-declined document. The toast "Document … successfully declined." appears there and in the bell. A failed decline still returns to the page it came from.
- Every document toast names its tracking code: freeze, unfreeze and auto-resolve confirmations, the intake lookup notices, the access-denied message, and the errors raised by a document action (shown as "Document DEPED-…: <message>" through the new `document_message()` helper). The service's exception text and the hashed log remarks are unchanged.
- One migration file: `scripts/migrations/2026_10_27_add_attempt_throttles.sql` is now `scripts/migrations/master-migration.sql`. Every statement in it is idempotent, and new schema changes are appended to it.
- `HttpSession::post()` (test and evidence tooling) can send a `Referer`, as a browser does when it posts a form.

### Removed
- The `/profile` and `/profile/update` routes and `ProfileController`, left over from the removed profile-editing feature (users are managed by the admin). `/profile` returned a 500 because its template no longer existed.

### Upgrade note
- The ICT Unit is added through the seeder only, so an existing database gets it by re-seeding (`composer run seed:prod`, then `composer run seed:fast <docs>`), which replaces all data. After re-seeding, write a new chain-head checkpoint (`php scripts/create-checkpoint.php`) so the next integrity check does not compare against heads from the old data.

## 2026-10-30 14:29

**Version:** 2.6.0-Release+202610301429

### Changed
- `working-php/src/` follows layer naming conventions: feature-first folders under `src/Modules/<Feature>/`, shared infrastructure under `src/Common/`, PSR-4 PascalCase files, and the layer named by the class suffix. Rename and move only: behaviour, log format v2 (`signedMessage`, `chainHash`, `calculateStateHash`), URLs, the database schema, `.env` keys and composer scripts are unchanged, and existing chains still verify.
    - Common: `Core/{Router,Database,Cache,Config,Validator,EventDispatcher}` → `Common/{Http,Database,Cache,Config,Validation,Events}/`; `Middleware/{Auth,Cache}Middleware` → `Common/Middleware/`; `Middleware/RoleMiddleware` → `Common/Guards/RoleGuard`; `Utils/*Paginator` and `helpers.php` → `Common/Utils/`; `Config/config.php` → `Common/Config/app.config.php` (renamed so it cannot collide with `Config.php` on case-insensitive filesystems).
    - Documents: the Document, Guest, Intake, Task, Releasing and Dashboard controllers, `DocumentWorkflowService`, `DocumentQueryService`, `DocumentPolicy`, `Models/Document` → `DocumentModel`, `Core/TrackingCode` → `TrackingCodeUtil`, `CleanupStalePendingDocumentsJob` → `Modules/Documents/`.
    - Integrity: `IntegrityMonitorController`, `Jobs/IntegrityCheckJob`, `Jobs/ChainCheckpointJob`, `Events/IntegrityCheckFailedEvent` (was `IntegrityCheckFailed`) → `Modules/Integrity/`.
    - Users: User, Profile and SecurityKey controllers, `Models/User` → `UserModel` → `Modules/Users/`. Auth: `AuthController`, `Core/AttemptThrottle` → `AttemptThrottleService` → `Modules/Auth/`.
    - Analytics: AdminDashboard and Statistics controllers, the admin and department analytics services, `GenerateReportJob` → `Modules/Analytics/`. System: SystemHealth and BackupManager controllers, `DatabasePerformanceService`, `CreateBackupJob`, `RestoreBackupJob` → `Modules/System/`. Notifications: `NotificationController`, `NotificationService` → `Modules/Notifications/`.
- Classes the thesis cites by name:

    | Module | Old class | New class |
    | --- | --- | --- |
    | SHA-256 hash-chain micro-sharding | `App\Integrity\HashChainMicroShardingBuilder` | `App\Modules\Integrity\HashChainService` |
    | Non-repudiation (Ed25519 + Argon2id) | `App\Integrity\DigitalSignature` | `App\Modules\Integrity\DigitalSignatureService` |
    | Pre-action integrity check / automatic freezing | `App\Integrity\PreActionIntegrityCheck` | `App\Modules\Integrity\PreActionIntegrityService` |
    | Heuristic routing | `App\Routing\HeuristicRouter` | `App\Modules\Routing\HeuristicRoutingService` |
    | Security PIN cache | `App\Security\SecurityPinCache` | `App\Modules\Users\SecurityPinCacheService` |
    | Integrity scan job | `App\Jobs\IntegrityCheckJob` | `App\Modules\Integrity\Jobs\IntegrityCheckJob` |

- Tests renamed with their subject: `HeuristicRoutingServiceTest`, `AttemptThrottleServiceTest`, `TrackingCodeUtilTest`. `CoreModuleStructureTest` checks that every old class name is gone and every new one exists.

### Upgrade note
- Let the `jobs` queue empty and stop the worker before pulling this build: queued jobs store their class name, and a job queued under an old name fails with "Job class … not found".
- After pulling, run `composer dump-autoload` (or `composer install`) in `working-php/`. `vendor/` is not committed, and the old autoloader still requires `src/helpers.php`, so every page and script fails until it is regenerated.
- Then restart `composer run dev` so PHP-FPM's OPcache is flushed.

## 2026-10-29 09:36

**Version:** 2.5.2-Release+202610290936

### Changed
- The simultaneous task-completion concurrency test now honours `CONCURRENCY_RUNS` like the guest-submission test: each run uses a fresh `processing` document at Cash, 5 workers, exactly 1 success, and writes its own `concurrency.csv` row with the run number.

### Removed
- Unused e-mail (SMTP) support: `phpmailer/phpmailer` dependency and the `SMTP_*` keys in `.env.example`. E-mail notifications are not part of the prototype and are recommended as future work.

## 2026-10-29 07:49

**Version:** 2.5.1-Release+202610290749

### Fixed
- Run folders and the `started_at`/`finished_at` stamps in `run.json` now use `Asia/Manila` explicitly (with offset), so CLI scripts and PHPUnit name runs in the same timezone and `latest` follows the true order. Existing folders are not renamed.
- Benchmark operation `active_guard_check` is now labelled `pre_action_integrity_check` in `benchmark.csv` (measured code unchanged).

## 2026-10-29 07:08

**Version:** 2.5.0-Release+202610290708

### Added
- The route-suggestion replay reports `heuristic` alongside the baselines `none`, `frequent_so_far` (online, ties go to the most recent route) and `static_hindsight` (most common route over the whole data set; uses look-ahead by design), each scored on the same documents, overall, by year and by purpose.
- New outputs `route-replay-baselines.csv` (long format: scope, key, strategy, scored, exact/first-department counts and percentages) and `route-replay-purpose-profile.csv` (documents, distinct routes, top-route share, single-hop share, revisit share per purpose and for `all`). Existing replay CSVs are unchanged.
- `scripts/route-replay.php` prints one summary line per strategy.

## 2026-10-29 06:45

**Version:** 2.4.0-Release+202610290645

### Changed
- Core modules renamed so each file name says what it does and matches the module names in the paper. Code moved verbatim; log format v2 (`signedMessage`, `chainHash`, `calculateStateHash`) is byte-identical and existing chains still verify:
    - `Core/IntegrityManager` (constants, `calculateStateHash`, `logTimestamp`, `signedMessage`, `chainHashInput`, `chainHash`, `createLog`) → `Integrity/HashChainMicroShardingBuilder` (SHA-256 hash-chain micro-sharding builder)
    - `Core/IntegrityManager` (`signAsSystem`, `decryptPrivateKey`, `signAction`, `publicKeyAt`, `verifySignature`, `clearKeyCache`) → `Integrity/DigitalSignature` (non-repudiation, Ed25519 + Argon2id)
    - `Core/IntegrityManager::verifyCurrentState` → `Integrity/PreActionIntegrityCheck::passes` (pre-action integrity check)
    - `Core/IntegrityManager::autoFreeze` → `Integrity/PreActionIntegrityCheck::freezeTampered` (automatic freezing of tampered documents)
    - `Core/SecurityHelper` → `Security/SecurityPinCache` (same public API)
    - `Services/RouteSuggestionService` → `Routing/HeuristicRouter` (heuristic routing); `RouteSuggestionServiceTest` → `HeuristicRouterTest`
- New auto-freeze log entries read "Document automatically frozen by the pre-action integrity check due to an integrity mismatch detected during {reason}." instead of "...by the Trust Builder system...". Stored action strings (`System Auto-Freeze`, `ADMIN: …`, `Submitted`, …) are unchanged.

### Added
- `CoreModuleStructureTest`: golden vectors for log format v2, removal of the old classes, and the new freeze remark.

### Removed
- `Middleware/DocumentPolicyMiddleware.php` (unused). No compatibility shims for the old class names.

## 2026-10-29 05:41

**Version:** 2.3.0-Release+202610290541

### Added
- One results folder per run, `working-php/storage/test-results/<run_id>/`, plus a `latest` symlink that is replaced atomically. `ResultWriter::dir()` creates it once per process (`DTS_RESULTS_DIR` is exported to forked children and subprocesses; `DTS_RUN_ID` overrides the id).
- PHPUnit extension (`tests/Support/Results/`) that writes `test-outcomes.csv` (one row per test), `summary.csv` (one row per suite plus `all`) and `run.json` (commit, PHP, CPU, RAM, arguments, file list) for every run; only the parent process writes them.
- `ResultsExtensionTest` (runs PHPUnit on a three-test fixture suite) and `ResultWriterTest`.

### Changed
- `ResultWriter`, the benchmark (`benchmark.csv`), `composer replay` and `composer manual:live-concurrency` write into the run folder instead of the `storage/test-results/` root and `storage/benchmarks/`. An explicit replay output directory still wins. Existing CSVs are left in place.

## 2026-10-28 03:56

**Version:** 2.2.0-Release+202610280356

### Fixed
- F1: finalizing a route validates departments; an unknown department is rejected instead of storing `current_department_id` as NULL.
- F2: `DocumentController::show` now applies `DocumentPolicy::view`, so staff can no longer read documents outside their route by tracking code.
- F3: `CacheMiddleware` writes cache files atomically, so a cold-cache kiosk burst no longer serves pages without a CSRF token.
- I1 (stored XSS): `POST /submit-document` now requires `department` to exactly match a `departments.name` (prepared query; otherwise "Please choose a valid department." with the old input kept), and the 30 s notification poll toast in `layouts/app.php` renders title and message with `textContent` instead of interpolating them into `insertAdjacentHTML`.
- F3 hardening: `CacheMiddleware::writeAtomic` discards short writes (bytes written must equal the page length) instead of renaming them into place, and an unreadable or empty cache file falls through to a normal render instead of a blank page.
- The seeders (`fast-seed.php`) no longer wipe real PHP sessions and the real response cache when run under `APP_ENV=testing`.
- `IntegrityManager::clearKeyCache()` empties the in-process public-key history cache at the start of every integrity audit and right after a key is replaced (`SecurityKeyController::store`, `UserController::resetSignature`), so a long-running process can never verify new entries against a stale key list. Tests use it instead of resetting the cache through reflection.

### Added
- Fresh test database lifecycle (`TestLifecycle`): `deped_dts_test` and the `-test` cache, checkpoint and integrity-result artifacts are dropped and recreated before every run and removed after it; result CSVs are kept.
- Seeders retry a chunk on MySQL duplicate error 1062 (tracking code collision).
- Manual live concurrency script, `composer manual:live-concurrency`, which runs against the real web app, tags titles `CONC-LIVE-<run_id>-<i>`, auto-deletes only its own documents (rows titled `CONC-LIVE-<run_id>-…` created during the run; the run id has one-second resolution, so two runs started in the same second share it), warns about checkpoints written during the run and writes `storage/test-results/live-concurrency.csv`.

### Changed
- Officers are bound by the department-step rule like staff ("Action Denied"); they keep intake, the final Records receive and release.
- `Barrier` and `ResultWriter` moved to `src/Research/` (with a shared `HttpSession`).
- README Testing section updated; the stale 'not yet fixed' caveat for F1/F2 was removed. README now states the privileged-insider limitation.
- Thesis manuscript working files at the repository root (`Manuscript Revisions (M1-M6).txt`, `Manuscript Revisions (M7-M20).md`, `Copy of WORKING.md`) are gitignored and kept local only; `Manuscript Revisions (M1-M6).txt` is no longer tracked.

### Removed
- `TrackingCode::generateUnique` and the seeders' in-memory duplicate check.

## 2026-10-28 01:22

**Version:** 2.1.0-Release+202610280122

> **Migration:** existing databases must run `working-php/scripts/migrations/2026_10_27_add_attempt_throttles.sql` to enable login and PIN attempt limiting (3 failures within 1 minute trigger a 1-minute timeout). Until then limiting is off and a line is written to `error_log` (fail-open).

### Fixed
- Unfreezing a document and auto-resolving a freeze now restore the correct status (`statusForAction`).
- Auto-resolve only restores a snapshot whose tracking code matches the document, whose state hash matches, and whose log row's chain hash and Ed25519 signature verify; a forged or copied snapshot is refused and nothing is written.
- "Freeze all" now reports a PIN timeout instead of "Successfully frozen 0 documents".
- Every response-cache clearing path (user reset, security key, personal cache, report job, worker GC) uses `CacheMiddleware::cacheDir()`, so the test cache directory is honoured.
- Removed the debug write to `/tmp/router.log` from `public/index.php`.
- The Hash Integrity Debugger button/label now reads "Verify Hash" instead of "Debug".
- Tracking codes come from a CSPRNG (10 hex characters, regenerated on collision) instead of a predictable generator; `fast-seed.php` and `import-legacy.php` deduplicate codes in memory.
- `PIN_CACHE_DURATION=900` added to `.env.example`.

### Added
- Login and PIN attempts are limited: 3 failures within 1 minute trigger a 1-minute timeout (`AttemptThrottle`, `attempt_throttles` table, migration `2026_10_27_add_attempt_throttles.sql`).
- "Others" route suggestion (`RouteSuggestionService`) for documents routed to Others.
- Print button for officers on the document view and manage-documents pages.
- Test-only `GET /__test/env` probe, registered only under `APP_ENV=testing`; with `TEST_BASE_URL` set, the suite refuses servers that are not on the testing env and a `_test` database.
- PHPUnit suite in `working-php/tests/`: unit, workflow, http, security (tamper-injection tactics and HTTP attacks tagged by LAN threat actor), concurrency and benchmark suites, with `.env.testing.example`, `phpunit.xml` and a guard that refuses to run unless `APP_ENV=testing` and the database name ends in `_test`.
- Composer commands `test`, `test:security`, `test:concurrency`, `bench` and `replay`; `scripts/route-replay.php` replays the legacy routing export (`src/Research/`).
- README "Testing" section documenting setup, commands, result locations, the threat model, the migration notice and known findings F1 (unknown department accepted in a finalized route), F2 (staff can view documents outside their route) and F3 (`CacheMiddleware` non-atomic cache writes).

### Changed
- Under `APP_ENV=testing` the response cache (`CacheMiddleware`), checkpoints (`ChainCheckpointJob`) and integrity results (`IntegrityCheckJob`) use separate test locations so test runs never overwrite real data.
- `scripts/corrupt.php` is kept and is also run as an automated tactic in `TamperInjectionTest`.

### Removed
- Client-side libsodium (`public/js/vendor/libsodium.js`, `libsodium-wrappers.js`).
- `scripts/concurrency_test.php` (superseded by the concurrency suite) and `scripts/benchmark-crypto.php` (superseded by `composer bench`).

## 2026-10-16 14:33

**Version:** 2.0.0-Release+202610161433

> **Breaking:** cryptographic log format v2. Logs written by v1.x no longer verify; back up and
reseed (`composer run seed:prod` + a seeder) and run `php scripts/generate-keys.php --system` once.

### Fixed
- Fixed false "invalid signature" results in the integrity audit: overlapping
`user_public_key_histories` periods (seeded periods ending in 2038) made the a
key. `SecurityKeyController.php` and `UserController.php` now close every open period,
`fast-seed.php`/`import-legacy.php` end seeded periods at seed time, and
`IntegrityManager::publicKeyAt()` prefers the newest active key.
- `IntegrityManager::autoFreeze()` now increments `version`, so an in-flight t
longer undo a freeze or fork the chain.
- The verified percentage is floored instead of rounded, so a failure can neve
System Overview now shows exact counts (broken links, invalid signatures, live-state mismatches,
missing checkpoint heads).                                                    
- Mixed timezones: every database session now runs at `+08:00` (`Database.php`,
`setup-production-db.js`, `seed.js`), matching PHP's Asia/Manila timestamps.
- Guest tracking card (`document-card.php`) maps "Processing Complete" entries to route steps by
order instead of parsing remarks.                                             
- Hash Integrity Debugger renders values with `textContent` (prevents HTML injection) and now also
verifies the Ed25519 signature and shows which key was used.                  
- Slow-query metric: the sampler stores per-interval deltas instead of the cumulative server counter that the chart was summing.
- `seed.js` time-travel re-signs chains through the new `resign-logs.php` (v1 JS re-hashing would invalidate v2 signatures); `seed.js` and `import-legacy.php` reset users' keys together with key history.

### Added
- Log format v2: signatures cover document ID, action, Unix epoch, previous hash, state hash and remarks; chain hash includes remarks and signature (`IntegrityManager::signedMessage()`, `chainHash()`, `logTimestamp()`).
- Server Ed25519 key for system-initiated entries (`SYSTEM_SIGNING_SECRET` / `SYSTEM_SIGNING_PUBLIC`, created with `php scripts/generate-keys.php --system`).
- Signed chain-head checkpoints (`ChainCheckpointJob`, `scripts/create-checkpoint.php`, daily in `console.php`), verified by the integrity audit to detect deleted entries.
- Encrypted, session-bound PIN-cache token (`SecurityHelper`) with a lifetime of `PIN_CACHE_DURATION`.
- `scripts/benchmark-crypto.php`: times state/chain hashing, log reads, Active Guard, Argon2id, AES unwrap and Ed25519 sign/verify; writes a CSV to `storage/benchmarks/`.
- `APP_DEBUG` setting controlling PHP error output; `src/Core/Config.php` accessor.
- "Back to Guest Page" button on the login page.

### Changed
- Database telemetry reads mean statement time from `performance_schema.events_statements_summary_by_digest` (chart label: "Mean Statement Time (ms)").
- The browser no longer receives the encrypted private key (`window.UserConfig.encryptedPrivKey` and `$_SESSION['private_key']` removed; supersedes the 1.23.4 session-key fix).
- Documentation (README, user manuals, pitch, cryptography guides) updated for log format v2 and optimistic locking.

### Removed
- Legacy unsalted SHA-256 / zero-IV private-key format.
- Orphaned `rebuildChain` admin endpoint (Laravel-era leftover).
- Synthetic random metrics from `fast-seed.php` and `seed.js`.
- Unused `prediction_keywords` table and `DatabasePerformanceService` `rand()` placeholders.
- 13 unused ad-hoc test scripts in `scripts/`.

## 2026-07-28 00:17

**Version:** 1.24.0-Release+202607280017

### Fixed
- Consolidated scattered `.gitignore` files into a unified root configuration.

### Added
- Added screenshots to `README.md`.
- Updated documentation to point to real system export examples (PDF and XLSX).
- Added a custom non-commercial `LICENSE` file explicitly forbidding distribution and monetization.

## 2026-07-27 23:21

**Version:** 1.23.4-Release+202607272321

### Fixed
- Fixed an infinite loop bug in digital signature setup by clearing the user's personal HTML page cache in `SecurityKeyController.php` and `UserController.php`, preventing the `CacheMiddleware` from serving a stale page containing the setup modal.
- Fixed an issue where newly generated digital signatures couldn't be used immediately by updating `$_SESSION['private_key']` with the new Ed25519 private key right after generation.

### Added
- None.

## 2026-07-27 17:46

**Version:** 1.23.3-Alpha+202607271746

### Fixed
- Updated notification toast messages across document lifecycle actions to dynamically include the document tracking code (e.g. `Document DEPED-XXXXXXXX marked as completed and released.`).
- Fixed root cause in [`AuthMiddleware.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Middleware/AuthMiddleware.php) where premature `session_write_close()` calls during request middleware execution froze PHP session files and discarded controller `$_SESSION['success']` flash alerts.
- Extended [`ReleasingController.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Controllers/ReleasingController.php) and [`DocumentController.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Controllers/DocumentController.php) (`finalizeIntake`, `decline`, `release`) to query the document tracking code for toast notification consistency.
- Extended [`pjax-router.js`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/public/js/pjax-router.js) and [`app.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/layouts/app.php) to synchronize toast modals and notification dropdown lists across client-side page swaps with console debugging (`[DTS Notif System]` and `[DTS PJAX Router]`).

### Added
- Added `getUnread()` endpoint to [`NotificationController.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Controllers/NotificationController.php) and registered `GET /api/notifications/unread` route in [`index.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/public/index.php).

## 2026-07-27 17:16

**Version:** 1.23.2-Alpha+202607271716

### Fixed
- Re-generated `working-php/scripts/seeders/names_data.json` with 100% ASCII compliance by applying Unicode NFD normalization in `build-names-json.py`, transliterating Spanish accents and tildes (`ñ` -> `n`, `á` -> `a`, `í` -> `i`) to reflect real-world fast data entry conventions (*Garcia*, *Rodriguez*, *Fernandez*, *Lopez*, *Perez*, *Sanchez*, *Martinez*, *de Leon*, *Diaz*).
- Added a name combination blacklist (`isBlacklisted()`) and 10-attempt re-sampling loop to `fast-seed.php` and `seed.js` to filter out unusual or culturally sensitive generated name pairs (e.g. `"Mama Mary"`, `"Mary Mama"`, `"Papa Jesus"`).

### Added
- N/A

## 2026-07-27 16:59

**Version:** 1.23.1-Alpha+202607271659

### Fixed
- Fixed document back routing and browser history state corruption across [`pjax-router.js`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/public/js/pjax-router.js), [`show-document.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/general/show-document.php), [`document-hash-chain.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/general/document-hash-chain.php), and [`DocumentController.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Controllers/DocumentController.php).
- Resolved duplicate `history.pushState()` calls during `popstate` events in [`pjax-router.js`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/public/js/pjax-router.js) that broke `history.back()`.
- Implemented `sessionStorage` origin URL tracking (`dts_doc_origin`) to return users to their exact entry page (including active filter query parameters and table pagination state) when navigating back from document details.

### Added
- N/A

## 2026-07-27 16:46

**Version:** 1.23.0-Release+202607271646

### Fixed
- Fixed document sorting and pagination in `DocumentQueryService.php` by changing default document list ordering to `created_at DESC, id DESC` and introducing a compound cursor format (`created_at_id`) for keyset pagination with backward-compatibility for single ID cursors.
- Updated fast and Node database seeders (`fast-seed.php` and `seed.js`) to strictly preserve chronological monotonicity between generated document IDs and `created_at` timestamps across working days and peak hours.

### Added
- Integrated document state snapshotting (`document_snapshot`) into bulk log insertions inside `fast-seed.php`.
- Added user documentation guide `HASH_VERIFICATION_LAYMAN_GUIDE.md` detailing cryptographic hash chain verification, document state hashing, Ed25519 digital signatures, and genesis integrity.

## 2026-07-27 13:46

**Version:** 1.22.1-Alpha+202607271346

### Fixed
- Added missing **Document Title** (`$document['title']`) field to the Document Information metadata card in [`show-document.php`](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/general/show-document.php).

### Added
- N/A

## 2026-07-27 13:42

**Version:** 1.22.0-Release+202607271342

### Fixed
- N/A

### Added
- Created `CleanupStalePendingDocumentsJob.php` to automatically transition stale pending documents lingering past 3 days without Records Office intake to `declined` status with system-sealed cryptographic log entries.
- Integrated automated 24-hour pending document garbage collection into `console.php` worker scheduler loop.

## 2026-07-27 13:04

**Version:** 1.21.0-Alpha+202607271304

### Fixed
- Replaced increment/placeholder guest emails (`guestX@example.com`, `fastY@test.com`) and 4-digit phone numbers in `fast-seed.php` and `seed.js` with realistic guest profile data.

### Added
- Added `sanitizeForEmail()`, `getRandomDomain()`, and `getRandomPerson()` methods to `WeightedNameGenerator` in `fast-seed.php` and `seed.js`.
- Implemented email handle generation supporting multiple realistic patterns (`firstname_lastname`, `lastname_firstname`, `firstnameLastname`, `lastnameBirthdate`, `firstnamebirthdate`), capping multi-word first names to the first 2 names, realistic birthdate suffixes (e.g., `march1979`, `031979`, `1979`, `79`), common domains (`gmail.com`, `yahoo.com`, `deped.gov.ph`, `outlook.com`, `hotmail.com`), and 11-digit Philippine mobile phone numbers (`09xxxxxxxxx`).

## 2026-07-27 11:14

**Version:** 1.20.0-Alpha+202607271114

### Fixed
- Replaced generic placeholder document titles (`"Fast Seeded Doc X"`, `"Automated Test Document Y"`) in `fast-seed.php` and `seed.js` with realistic DepEd (Department of Education) document titles specific to each document's purpose.

### Added
- Added `working-php/scripts/seeders/titles_data.json` containing 5 domain-appropriate document titles for each of the 23 default database purposes (115 titles total).
- Updated `working-php/scripts/seeders/seed.js` and `working-php/scripts/seeders/fast-seed.php` to fetch purpose names from the database and sample realistic titles matching each document's purpose.

## 2026-07-27 10:43

**Version:** 1.19.0-Alpha+202607271043

### Fixed
- Replaced static placeholder guest names (`"Fast Guest 1"`, `"Seeded Guest 1"`) in `fast-seed.php` and `seed.js` with believable weighted demographic name generation.
- Fixed form input loss on validation failure in `login.php` and `welcome.php`. Valid fields now retain previously entered values across redirects while invalid fields that triggered constraint errors are cleared out and highlighted with high-visibility red borders (`border-red-500 ring-2 ring-red-500/20`) and inline error messages.

### Added
- Added `working-php/scripts/seeders/build-names-json.py` to extract 1,000 forenames and 994 lastnames with population weights from `pop_names.csv` (ISO-8859-1) into a shared UTF-8 dataset `working-php/scripts/seeders/names_data.json`.
- Integrated `WeightedNameGenerator` class into `working-php/scripts/seeders/fast-seed.php` and `working-php/scripts/seeders/seed.js` using roulette-wheel sampling and a multi-word forename distribution (80% single, 18% double, 2% triple first names) to produce believable Filipino names with accented characters intact (*García*, *Rodríguez*, *Fernández*, *López*, *Pérez*, *Sánchez*, *Martínez*, *de León*).
- Added global form flash helpers (`has_error`, `old`, `error_msg`, `field_error_class`, `clear_form_flash`) in `working-php/src/helpers.php` to handle session flash inputs (`$_SESSION['old']`) and field error maps (`$_SESSION['field_errors']`).

## 2026-07-26 15:06

**Version:** 1.18.0-Release+202607261506

### Fixed
- Fixed navigation flow in `working-php/src/Views/layouts/app.php` where clicking the header logo directed authenticated users back to the public guest portal (`/`). Updated the logo link to `/dashboard` so logged-in users return to their role-specific dashboard.
- Standardized top-right header button styling in `working-php/src/Views/layouts/guest.php` using the uniform `table-filters.php` design tokens (`bg-accent-1`, uppercase tracking, focus ring, `h-[38px]`).

### Added
- Added a dedicated "Staff Sign In" (or "Dashboard" when logged in) button to the public guest layout (`guest.php`) next to the theme toggle, providing administrative staff and officers with a direct login path from the guest landing page.
- Added multi-stakeholder pitch documentation (`working-php/documentation/PITCH_AND_VALUE_PROPOSITION.md`) featuring targeted technical value propositions for IT Administrators, Government Decision Makers, Cryptographers/Auditors, Office Workers, and General Citizens.

## 2026-07-26 12:06

**Version:** 1.17.7-Alpha+202607261206

### Fixed
- Fixed an OOM risk in `IntegrityCheckJob.php` where `$mismatchedIds` was an unbounded PHP array appended to on every corrupted log entry, with O(n) `in_array()` deduplication calls that caused O(n²) scan time on large datasets. Replaced with an associative-array hashset (`$mismatchedIdsSet`) for O(1) duplicate detection. Introduced `$mismatchedIdsList` (capped at `MAX_TRACKED_MISMATCHES = 1000`) for safe admin display, and `$mismatchedIdsCount` as a separate accurate total counter so the verified-percentage metric remains correct even when mismatches exceed the cap. Applied the same cap to `$mismatchedDocumentTrackingCodes`.
- Fixed an unbounded disk-growth issue where the `cache/responses/` directory accumulated stale HTML response-cache files indefinitely. Expired files were skipped on serve but never deleted. Added a 4th scheduled task to `console.php`'s internal worker scheduler that runs a garbage collector every hour, purging all `.html` files older than 1 hour (well past the 55s serve TTL).
- Fixed an unbounded disk-growth issue with `storage/logs/navigation.log`, which was appended to on every request with no rotation. The new hourly GC task now archives the log to a timestamped file (e.g., `navigation-2026-07-26-120000.log`) when it exceeds 50 MB.

### Added
- Added `$lastGcTime` timestamp variable and the 4th argument `int &$lastGcTime` to `runScheduledTasks()` in `console.php` to support the new cache GC and log rotation scheduled task.

## 2026-07-26 11:31

**Version:** 1.17.6-Alpha+202607261131

### Fixed
- Fixed an issue in `console.php` where background jobs (like `CreateBackupJob` and `GenerateReportJob`) were processed sequentially in a single-threaded loop, causing bottlenecks during long-running tasks. Refactored the queue worker into a master dispatcher that spawns parallel child processes via `runner.php` up to a configurable concurrency limit (`$maxWorkers = 2`), ensuring true asynchronous background processing.
- Re-ordered columns in the `idx_log_category` composite index in `database.sql` to `(user_id, action_category, document_id, created_at)`. This enables MySQL to perform a "Loose Index Scan" (Skip Scan) on the `GROUP BY document_id` queries inside `DocumentQueryService`, reducing execution time for high-volume users from 1.2s to under 0.4s.

### Added
- Integrated the queue worker directly into the local development server lifecycle. `scripts/dev.php` now seamlessly starts `console.php` in the background (piping output to `storage/logs/worker.log`) and auto-cleans orphaned worker instances upon restart.

## 2026-07-25 20:25

**Version:** 1.17.5-Alpha+202607252025

### Fixed
- Fixed a massive performance bottleneck on `/intake` and `/tasks/completed` pages that caused loading to consistently take ~600ms to over 2 seconds. The underlying SQL query utilized the `ROW_NUMBER() OVER()` window function to filter for the latest log entry per document, which forces MySQL to construct and sort large temporary tables. Refactored the queries in `IntakeController.php` and `DocumentQueryService.php` to use a much more efficient `MAX(created_at) ... GROUP BY document_id` approach. This optimization leverages the covering index and reduces the data query execution time from ~600ms down to 0.05ms, resulting in instantaneous page transitions.

## 2026-07-25 20:10

**Version:** 1.17.4-Alpha+202607252010

### Fixed
- Fixed a major race condition in `pjax-router.js` where page-specific scripts (like `statistics.js` and `system-health.js`) would fail to initialize on the very first PJAX visit to a page, but mysteriously work on the second visit. The router was dispatching the `dts:page-loaded` event synchronously, but the browser was fetching external `<script>` tags asynchronously. This caused the event to fire *before* the script had loaded and registered its listener. Removed all `dts:page-loaded` listeners across all 10 view JS files and replaced them with inline `document.readyState` checks, guaranteeing exactly-once, zero-latency execution on every navigation.

## 2026-07-25 19:41

**Version:** 1.17.3-Alpha+202607251941

### Fixed
- Fixed an issue where graphs on `statistics.php` and `system-overview.php` would randomly fail to render after PJAX navigation. Chart.js maintains an internal global registry (`Chart.instances`) of all created charts. When navigating back to these pages, new `<canvas>` elements were generated with identical IDs, but the old chart instances still existed in memory. This caused Chart.js to silently throw "Canvas is already in use" errors. Resolved by iterating through `Chart.instances` and forcefully destroying all charts in `pjax-router.js` immediately before executing the DOM swap.
- Patched a memory and network leak in `statistics.js` where the 60-second `setInterval` data poller was never cleared upon PJAX navigation, causing multiple concurrent polling intervals to stack and spam the server with redundant requests. It is now properly wired to abort alongside the global PJAX controller.

## 2026-07-25 19:23

**Version:** 1.17.2-Alpha+202607251923

### Fixed
- Fixed a visual bug in `pjax-router.js` where the active navigation indicator would sometimes appear grey or duplicate (e.g. both "Tasks" and "Completed" highlighting simultaneously). This happened because the client-side router used a flawed string-matching algorithm (`startsWith`) and failed to perfectly mirror the complex Tailwind class permutations defined in PHP. The client-side logic has been removed entirely; `app.php` now wraps the navigation links in `<div id="pjax-nav-links">`, which the router swaps dynamically on every navigation to guarantee exact replication of the PHP server-rendered active states.

## 2026-07-25 19:15

**Version:** 1.17.1-Alpha+202607251915

### Fixed
- `pjax-router.js` + `app.php`: page heading (`<header id="pjax-header">`) was not being swapped after navigation because it sat outside `#pjax-content`. Added `id="pjax-header"` to the layout element (with an empty hidden placeholder for pages without a heading) and updated the router to swap both `#pjax-header` and `#pjax-content` on every navigation.
- Converted all remaining inline `DOMContentLoaded` wrappers across officer, staff, admin, and shared partials to named functions that also listen to `dts:page-loaded`. Without this, navigating via PJAX to officer/staff pages left all action buttons (release, complete, sign, QR scan) completely unresponsive: `officer/releasing.php` → `initReleasingPage()`, `officer/manage-documents.php` → `initManageDocumentsPage()`, `admin/system-overview.php` → `initSystemOverviewPage()`, `staff/tasks.php` → `initStaffTasksPage()`, `partials/scan-qr-modal.php` → `initScanQrModal()`, `partials/signing-modal.php` → `initSigningModal()`, `general/show-document.php` → `initShowDocumentPage()`.

## 2026-07-25 18:56

**Version:** 1.17.0-Alpha+202607251856

### Fixed
- `AuthMiddleware.php`: added `session_write_close()` immediately after reading auth session data to release the PHP session file lock early, eliminating request head-of-line blocking where a slow `/admin-dashboard` chart API call would prevent a concurrent navigation request from starting.

### Added
- `public/js/pjax-router.js`: new PJAX client-side router implementing instant navigation. Intercepts `<a>` clicks, fetches the target page via `fetch()`, parses it with `DOMParser`, and swaps only `#pjax-content` without a full document reload. Manages a shared `AbortController` (`window.__pjaxController`) that cancels all in-flight chart and polling API calls when the user navigates away. Fires `dts:page-loaded` CustomEvent after every swap as a page lifecycle hook.
- `src/Views/layouts/app.php`: added `#pjax-progress-bar` (3px gradient top bar) for visual navigation feedback, `#pjax-content` wrapper div as the PJAX swap target, and loads `pjax-router.js` last in `<body>`.
- Refactored `admin-dashboard.js`, `statistics.js`, and `system-health.js`: wrapped all init logic in named exported functions (`initAdminDashboard`, `initStatistics`, `initSystemHealth`) listening to both `DOMContentLoaded` and `dts:page-loaded` so charts and event bindings re-initialize correctly after PJAX navigation. All `fetch()` calls now carry `window.__pjaxController.signal` for automatic cancellation on navigation; `AbortError` is silenced in catch handlers.

## 2026-07-25 18:34

**Version:** 1.16.14-Alpha+202607251834

### Fixed
- Updated UI styling and layout responsive alignment for database performance metrics in [system-overview.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/admin/system-overview.php).
- Refactored background job queue processors ([CreateBackupJob.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Jobs/CreateBackupJob.php), [GenerateReportJob.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Jobs/GenerateReportJob.php), [RestoreBackupJob.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Jobs/RestoreBackupJob.php)) and seeder digital key reset routines ([fast-seed.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/scripts/seeders/fast-seed.php), [seed.js](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/scripts/seeders/seed.js)).

### Added
- Integrated "Average Turnaround Time (TAT) by Department" detailed view modal in [dashboard.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/admin/dashboard.php) powered by [admin-dashboard.js](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/public/js/admin-dashboard.js).
- Added departmental load vs time and database performance metrics calculations in [AdminAnalyticsService.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Services/AdminAnalyticsService.php) and [DatabasePerformanceService.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Services/DatabasePerformanceService.php).

## 2026-07-23 16:38

**Version:** 1.16.13-Alpha+202607231638

### Fixed
- Standardized document navigation back URL resolution in `DocumentController` (`$_SESSION['doc_return_url']`) and added smart `history.back()` behavior to the "Back to Document" header link in [document-hash-chain.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/general/document-hash-chain.php).
- Capped duration calculations in `AdminAnalyticsService::getProcessingHotspotsData` to prevent overflow and negative time intervals.

### Added
- Added "Peak Intake Hours" bar chart telemetry on the Admin Dashboard (`/api/admin-dashboard/peak-intake-hours`) to visualize document submission distribution across 24-hour time slots.
- Integrated one-click copy buttons for cryptographic hashes in [document-hash-chain.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/general/document-hash-chain.php) and exception stack traces in [system-overview.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/src/Views/admin/system-overview.php).

## 2026-07-23 14:28

**Version:** 1.16.12-Alpha+202607231428

### Fixed
- Refactored [CRYPTOGRAPHIC_LOGS_EXPLAINED.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/CRYPTOGRAPHIC_LOGS_EXPLAINED.md) from dialogue format into a low-level → high-level → key-takeaways explanation; updated the root README documentation blurb to match.

### Added
- None

## 2026-07-23 14:23

**Version:** 1.16.11-Alpha+202607231423

### Fixed
- None

### Added
- Added [CRYPTOGRAPHIC_LOGS_EXPLAINED.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/CRYPTOGRAPHIC_LOGS_EXPLAINED.md): IT debate covering hash-chain provenance (birth-certificate analogy), why cryptographic custody is not overengineering, and cryptography vs encryption; linked from root README System Documentation.

## 2026-07-23 09:58

**Version:** 1.16.8-Alpha+202607230958

### Fixed
- Removed redundant subfolder README files (`working-php/README.md` and `backup-laravel/README.md`) to establish the root [README.md](file:///home/mirkolouis/Documents/DTS%20Prototype/README.md) as the single master documentation file for the repository.

### Added
- None

## 2026-07-23 09:45

**Version:** 1.16.7-Alpha+202607230945

### Fixed
- Expanded and clarified database seeder usage (`seed.js`, `scripts/fast-seed.php`, `scripts/setup-production-db.js`) in [README.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/README.md) with parameter definitions, composer command aliases (`seed:dev`, `seed:fast`, `seed:prod`), and performance characteristics.

### Added
- Added a comprehensive Script Directory Guide table in [README.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/README.md) detailing all administrative, telemetry, tuning, security tampering (`corrupt.php`), key generation, and testing utilities in `scripts/`.
- Included Nginx configuration reverse proxy reference notes matching `nginx.conf`.

## 2026-07-23 09:27

**Version:** 1.16.6-Alpha+202607230927

### Fixed
- Updated [README.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/README.md) to document the transition from host `cron` daemons to the unified container-compatible [console.php](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/console.php) background worker & scheduler.

### Added
- Added System Documentation & Manuals section in [README.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/README.md) referencing the role-based manuals ([admin_manual.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/user_manuals/admin_manual.md), [officer_manual.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/user_manuals/officer_manual.md), and [staff_manual.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/user_manuals/staff_manual.md)).

## 2026-07-23 09:23

**Version:** 1.16.5-Alpha+202607230923

### Fixed
- N/A

### Added
- Added comprehensive role-based Markdown user manuals for System Administrators ([admin_manual.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/user_manuals/admin_manual.md)), Records Officers ([officer_manual.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/user_manuals/officer_manual.md)), and Department Staff ([staff_manual.md](file:///home/mirkolouis/Documents/DTS%20Prototype/working-php/documentation/user_manuals/staff_manual.md)) detailing first-time login, security PIN key generation, RBAC permissions, document workflow execution, and JIT Active Guard tamper recovery.

## 2026-07-23 09:04

**Version:** 1.16.4-Alpha+202607230904

### Fixed
- Integrated an internal task scheduler loop into `console.php` (`runScheduledTasks`) to run telemetry sampling (`sample-db-metrics.php`), departmental TAT backfill (`backfill-metrics.php`), and metric rollups (`rollup-metrics.php`) automatically inside the console worker loop, eliminating reliance on host `cron` daemons in Distrobox/containerized environments.

### Added
- None

## 2026-07-23 08:54

**Version:** 1.16.3-Alpha+202607230854

### Fixed
- Updated production documentation in `README.md` to specify crontab schedules for metric sampling, departmental TAT backfilling, and metric rollups.

### Added
- Added production database telemetry sampler script `scripts/sample-db-metrics.php` to periodically log active MySQL connection threads (`Threads_connected`), query latency, and slow query counts into `database_metrics`.

## 2026-07-23 08:43

**Version:** 1.16.2-Alpha+202607230843

### Fixed
- Removed all `||`, `??`, and `?:` fallback operators from database connection setups across `seed.js`, `scripts/setup-production-db.js`, `scripts/tune-database.php`, and `src/Config/config.php` to strictly require environment variables supplied by `.env`.

### Added
- None

## 2026-07-23 08:39

**Version:** 1.16.1-Alpha+202607230839

### Fixed
- Fixed `.env` parsing across `seed.js` and `scripts/setup-production-db.js` by explicitly defining the target `.env` file path relative to script directory (`path.join(__dirname, '.env')` / `path.join(__dirname, '../.env')`), preventing `dotenv` from failing when commands are launched from different current working directories.
- Removed all hardcoded database password fallback strings from `seed.js`, `scripts/setup-production-db.js`, and `scripts/tune-database.php` to enforce secure environment variable resolution.
- Refactored `tune-database.php` environment parser to handle unquoted key-value pairs without breaking on special characters.

### Added
- None

## 2026-07-23 08:34

**Version:** 1.16.0-Alpha+202607230834

### Fixed
- Fixed empty Departmental Average TAT, Average TAT by Department, and Department Drill-Down analytics by embedding the `backfill-metrics.php` execution and cache clearing directly into `scripts/fast-seed.php`.
- Corrected non-working day calculation logic in `scripts/fast-seed.php` (`skipNonWorkingDays`) and `seed.js` (`skipWeekend`) to treat Friday as a valid working day instead of skipping it.
- Improved processing time computation in `scripts/backfill-metrics.php` to calculate exact turnaround time (TAT) per step per department directly from `document_logs` timestamp intervals.

### Added
- Added fallback database credentials in `seed.js` to match project configuration defaults.

## 2026-07-23 08:15

**Version:** 1.15.9-Alpha+202607230815

### Fixed
- Filtered out `ready_for_release` documents from the `/tasks` table query (`DocumentQueryService::getPaginatedStaffTasks`) so that finished documents ready for release are only shown in the `/releasing` view rather than appearing in active department task queues where completing them would trigger workflow errors.
- Updated `/tasks` view filter options in `src/Views/staff/tasks.php` to remove the obsolete `ready_for_release` status dropdown selection.

### Added
- Added a `Document Title` column to the "Documents Ready for Release" table in `src/Views/officer/releasing.php`.

## 2026-07-22 17:20

**Version:** 1.15.8-Alpha+202607221720

### Fixed
- Changed default user account email format in `scripts/setup-production-db.js` to clean department usernames (e.g. `admin`, `records.unit`, `cash.unit`).
- Removed strict `email` format validation rule from `AuthController::login` and `UserController::store`/`update` so non-email department usernames (e.g. `cash.unit`) pass backend validation.
- Updated `src/Views/auth/login.php`, `create.php`, and `edit.php` input controls from `type="email"` to `type="text"` and updated label to "Username / Email".
- Updated default credentials reference table in `README.md`.

### Added
- None

## 2026-07-22 16:44

**Version:** 1.15.7-Alpha+202607221644

### Fixed
- Removed unused `storage/database.sqlite` placeholder file.
- Replaced corrupted favicon generator output files with direct PNG favicon reference pointing to `/images/logoipsum-411.png` across layout templates (`login.php`, `app.php`, `guest.php`).

### Added
- None

## 2026-07-22 16:17

**Version:** 1.15.6-Alpha+202607221617

### Fixed
- Verified XLSX report generation in `GenerateReportJob.php` and removed unused `phpoffice/phpspreadsheet` dependency from `composer.json` in favor of high-performance streaming library `openspout/openspout`.

### Added
- None

## 2026-07-22 16:11

**Version:** 1.15.5-Alpha+202607221611

### Fixed
- Reorganized standalone scratch scripts (`test_cache.php`, `test_spout.php`, `test_spout2.php`, `test_spout.xlsx`, `seed_test.js`) by moving them into `working-php/scripts/` and updating autoload requirements.
- Pruned dead commented-out route block (`/tasks` index test alias) in `public/index.php`.

### Added
- Added comprehensive inline documentation across core security and architectural files (`SecurityHelper.php`, `AuthMiddleware.php`, `RoleMiddleware.php`, `DocumentPolicy.php`, `Router.php`) following context-scaled commenting principles.

## 2026-07-22 15:57

**Version:** 1.15.4-Alpha+202607221557

### Fixed
- Fixed broken `/dashboard` route by replacing missing `OfficerController` reference with a role-based redirect closure (`officer` → `/intake`, `staff` → `/tasks`, `admin` → `/admin-dashboard`).
- Resolved duplicate cache implementations by unifying `AdminDashboardController` onto `App\Core\Cache`, adding `clear()` method, and removing unused `src/Utils/Cache.php`.
- Added missing `AuthMiddleware` and `RoleMiddleware:admin` protection to `/api/admin-dashboard/current-load`.
- Extracted monolithic inline SQL from `AdminDashboardController`, `DashboardController`, and `StatisticsController` into dedicated service classes `AdminAnalyticsService` and `DepartmentAnalyticsService`.
- Fixed `StatisticsController::index` query duplication by delegating to `DocumentQueryService::getPaginatedStatistics`.
- Hardened PHP session settings (`cookie_httponly`, `cookie_secure`, `cookie_samesite=Strict`, `use_strict_mode`) in `public/index.php`.
- Resolved duplicate `/statistics` route definition in `public/index.php`.
- Converted `/integrity-monitor` into a 301 permanent redirect pointing to canonical `/all-documents`.
- Added `version` property to `Document` model and `email_verified_at`/`remember_token` properties to `User` model for 100% schema parity.
- Cleaned up obsolete TF-IDF prediction files (`RoutePredictionService.php`, `UpdateKeywordWeights.php`).

### Added
- Created global HTML escaping helper `e()` in `src/helpers.php` (autoloaded via `composer.json` and `public/index.php`) for XSS mitigation.
- Added `DocumentPolicyMiddleware.php` to allow declarative route-level policy middleware execution.
- Added centralized exception handling in `Router::dispatch()` to catch unhandled errors, log details, and display user-friendly notices or JSON responses.
- Added RESTful HTTP verb aliases (`PUT /users/{id}`, `DELETE /users/{id}`) in `public/index.php`.

## 2026-07-22 13:41

**Version:** 1.15.3-alpha+202607221341

### Fixed
- Fixed an `Invalid parameter number` PDO exception in `NotificationService.php` by uniquely naming duplicate PDO parameter bindings.
- Fixed a report generation crash in `GenerateReportJob.php` by updating `Row::fromValues` to `Row::fromValuesWithStyle` to align with the latest OpenSpout library requirements.
- Standardized the text color of the "Submitter Name" column in the Released Documents History table to match the "Title" column in the dark theme.
- Filtered out `in_transit` documents from the Staff Tasks table to ensure users only see documents that have been officially received.
- Removed the "All Departments" option from the department drill-down chart on the admin dashboard to enforce a strict department-specific view.

### Added
- None

## 2026-07-21 17:29

**Version:** 1.15.2-alpha+202607211729

### Fixed
- Fixed the subway tracking design in the guest portal (`/track`) by restructuring the UI into a 4-column responsive grid with a snaking layout, isolating elements from colliding.
- Added visual directional arrows (tails and heads) to the subway tracking map to clearly signify the start and end of document routes.
- Resolved an issue in both `scripts/fast-seed.php` and `seed.js` where declined documents were not assigned a `declined_at` timestamp, causing the Decline Rate Trends chart on the Admin Dashboard to inaccurately appear empty.
- Included the "Others" purpose into the default DB generation array inside `scripts/setup-production-db.js`, allowing seeders to properly distribute it across analytics hotspots.
- Cleaned up obsolete `SecurityHelper::cachePin()` and `clearCachedPin()` calls left over in `TaskController` and `ReleasingController`.

### Added
- None

## 2026-07-20 17:45

**Version:** 1.15.1-alpha+202607201745

### Fixed
- Completely removed the "return-requests" feature from the codebase (routes, controllers, views, layout notifications, JavaScript admin charts, service mutations, and database seeders) as it is highly unlikely to be used in a real-world workflow.

### Added
- None

## 2026-07-20 16:45

**Version:** 1.15.0-alpha+202607201645

### FIXED
- Optimized large document count queries in `IntakeController` and `DashboardController` by replacing O(N^2) correlated `NOT EXISTS` subqueries with linearly scalable `ROW_NUMBER()` CTEs.
- Fixed the Records Officer's "Documents Received" and "Average Processing Time" graphs by accurately attributing 'Intake' and 'Releasing' actions in `backfill-metrics.php`.
- Clarified the document path UI in `show-document.php` to accurately map a 6-step lifecycle that includes both 'Records Unit (Intake)' and 'Records Unit (Processing)'.
- Removed the default test credentials from the login page UI.

### ADDED
- Implemented automatic digital signature clearing at the end of both `seed.js` and `scripts/fast-seed.php`. Seeder-generated signatures remain valid, while forcing users to initialize their PIN on their first login.

## 2026-07-17 21:05

**Version:** 1.14.4-alpha+202607172105

### ADDED
- Completed an extensive codebase documentation pass. Added inline comments explaining the purpose and logic of critical, moderately complex code blocks across services, core components, controllers, middleware, policies, scripts, jobs, and models.

## 2026-07-17 20:40

**Version:** 1.14.3-alpha+202607172040

### ADDED
- Migrated database credentials out of `config.php` and into `.env` file for secure configuration.
- Formally adopted Optimistic Locking for database transactions by renaming `executeWithLock` to `executeInTransaction` and clarifying service documentation.

### FIXED
- Removed rate limiting logic from the Guest portal, ensuring reliable operations inside LAN-only environments.
- Removed deprecated memory-based PIN caching methods from `SecurityHelper` and cleaned up their lingering usages.
- Updated `seed.js` database connection keys to dynamically map to the new `.env` schema.

## 2026-07-15 22:43

**Version:** 1.14.2-alpha+202607152243

### ADDED
- Added a "Freeze All" button to the System Health Overview for administrators to batch-freeze all documents with flagged integrity issues.

### FIXED
- Fixed a bug where `DocumentWorkflowService::autoResolveDocument()` crashed with a MySQL 3140 Invalid JSON text error (`The document is empty`) by correctly mapping empty strings to `null` for the `guest_info` and `finalized_route` columns when restoring snapshots from the genesis block.
- Removed unused and obsolete file `working-php/src/Views/profile/edit.php`.
- Removed obsolete mass-migration scripts (`rewrite_dashboard.php`, `rewrite_intake.php`, `rewrite_integrity.php`, `rewrite_statistics.php`) from the `scripts/` directory as the offset-to-cursor pagination migration is complete.

## 2026-07-15 15:16

**Version:** 1.14.0-alpha+202607151516

### ADDED
- Implemented Cursor-Based Pagination and 5-minute table count caching to significantly improve loading times for massive document tables.
- Added Optimistic Locking with a `version` column to handle concurrent modifications properly with UI toast alerts instead of database row locks.

### FIXED
- Fixed a bug where `IntegrityManager` wrongly flagged valid private keys as corrupted due to AES PKCS7 padding length mismatches.
- Added `notifications` table drop statement to `database.sql` to prevent production seeding from failing.
- Fixed UI components that crashed because they were hardcoded to use offset-based pagination instead of supporting `CursorPaginator`.

## 2026-07-14 22:35

**Version:** 1.13.1-alpha+202607142235

### FIXED
- Fixed CSRF Misconfigurations by properly injecting `<meta name="csrf-token">` and patching `fetch` AJAX headers.
- Fixed weak Database Encryption architecture by upgrading Ed25519 private key storage to use Argon2id KDF and AES-256-CBC random IVs.
- Fixed insecure PIN caching vulnerability (Session Hijacking) by migrating the memory cache from the server into the browser's `sessionStorage`.
- Fixed Application-Level DoS via Custom Purposes by normalizing custom inputs to a single "Others" database record and appending specific text to document titles.
- Fixed Canonicalization / Hash Collision Injection attack in the tamper-evident chain by using strict `json_encode` instead of ambiguous pipe `|` delimiters.
- Fixed seeder scripts (`seed.js`, `generate-keys.php`) to natively understand the upgraded block hash algorithms and Argon2id KDF without breaking the rate-limiting rules.

## 2026-07-09 13:34

**Version:** 1.12.8-alpha+202607091334

### ADDED
- Ported the "Generate Report" functionality for released documents from Laravel to raw PHP, including UI integration with progress modal and dynamic SQL filtering.

### FIXED
- Fixed file download path bug where generated reports were attempting to be downloaded from the root directory instead of the `storage/app/` folder.
- Fixed an issue where the "Generate Report" button and progress bar were invisible in light mode due to using non-compiled Tailwind classes (`bg-blue-600`), replacing them with standard theme variables (`bg-accent-1`).

## 2026-07-08 22:52

**Version:** 1.12.7-Alpha+202607082252

### ADDED
- Implemented route adaptation allowing the system to update a purpose's generic route based on Records Officer actions, while carefully ignoring dynamically injected guest-specific departments.
- Added a visual tag/badge to the `/manage-documents` UI to clearly distinguish guest-selected units from the default suggested route steps.
- Ensured all relevant guest intake fields, specifically the Phone Number, are strictly required prior to submission.

### FIXED
- Fixed a major missing data issue where production seeders failed to insert document requirements and suggested routes into the `purposes` table.
- Fixed a conflict where saving a dynamically injected guest department into a route would accidentally override the purpose's permanent template.

## 2026-07-08 21:22

**Version:** 1.12.6-Alpha+202607082122

### ADDED
- Implemented `CacheMiddleware` to handle HTTP Response Caching for resource-heavy pages (`/admin-dashboard`, `/statistics`) and the guest welcome page (`/`), significantly reducing database load on high-traffic routes.
- Added localized cache clearing via `clearPersonalCache()` in `SystemHealthController`, allowing users to refresh their own view's cache without triggering a global cache drop.
- Added "Clear My Cache" buttons to the Admin Dashboard and Statistics pages.
- Added PDF Document Tracking Form generation utilizing `dompdf` and dynamic QR codes (`chillerlan/php-qrcode` v6.x).
- Linked the `/success` page to download the newly generated tracking form.

### FIXED
- Updated the "Print Document Tracking Form" button on the guest success page to correctly generate a downloadable PDF rather than attempting a raw HTML print.
- Ensured caching middleware safely bypasses caching when active flash messages (errors/successes) are present in the session to avoid caching temporary states.

## 2026-07-08 15:14

**Version:** 1.12.5-Alpha+202607081514

### ADDED
- None

### FIXED
- Fixed a bug in `IntegrityCheckJob.php` where Ed25519 (Libsodium) signatures were incorrectly being verified using OpenSSL RSA functions.
- Corrected the system signature validation prefix in `IntegrityCheckJob.php` from `MOCK_SIG:` to `SYSTEM_SIG:` to properly align with `IntegrityManager` defaults.

## 2026-07-08 14:54

**Version:** 1.12.4-Alpha+202607081454

### ADDED
- Introduced a reusable `modal.php` component for standardized dialogs across the application.
- Added comprehensive security architecture documentation (`dts_security_architecture.md`).
- Included initial `database.sql` and `scripts/setup-production-db.js` for production database setup.
- Added document freeze and unfreeze capabilities in the document details view for administrators.
- Added default test credentials helper in the login view for easier testing and demonstration.

### FIXED
- Updated various admin views and layout files to integrate with the new `modal.php` component and enhance the system health dashboard.
- Modified `SystemHealthController`, `IntegrityManager`, and `DocumentWorkflowService` to support document freezing and manual overrides.
- Updated `AuthMiddleware` and `seed.js` for enhanced security handling and database seeding.

## 2026-07-08 14:51

**Version:** 1.12.3-Alpha+202607081451

### ADDED
- Added a confirm password field to the security key setup modal and standalone view to ensure users type their PIN correctly.
- Added server-side validation in `SecurityKeyController` to verify that the confirm PIN matches the main PIN before generating the security key.

### FIXED
- None

## 2026-07-07 21:10

**Version:** 1.13.0-alpha+202607072110

### ADDED
- Implemented a centralized `DocumentWorkflowService` utilizing raw PDO transactions (`SELECT ... FOR UPDATE`) to manage complex, concurrent document lifecycle operations safely.
- Ported and integrated the document decline logic (`/documents/decline`) into the records officer intake phase, ensuring an unbroken audit trail for declined documents.
- Diversified `seed.js` generator to produce full-spectrum document lifecycle states (Pending, Processing, Declined, Released), district varieties, and purpose hotspots for rigorous analytics load testing.

### FIXED
- Removed 10 obsolete model and controller files to significantly reduce legacy framework-style bloat in favor of the new centralized database service.
- Fixed the Document Status Distribution chart on the Admin Dashboard to dynamically mount and display counts for all 7 lifecycle statuses, preventing zeroes from disappearing from the UI.
- Reverted the records officer intake page (`manage-documents.php`) back to using a raw HTML decline modal to prevent crashes following the deliberate teardown of the global reusable `modal.php` component.
- Repaired a missing closing bracket syntax parsing error inside `DocumentController.php` that was blocking the document timeline view.

## [1.12.0-Alpha+202607062231] - 2026-07-06

### ADDED
- **Pure PHP Port:** Completely ported the Laravel backend to pure Vanilla PHP, eliminating framework overhead while maintaining MVC architecture and database integrity.
- **Component UI Architecture:** Introduced highly reusable PHP view components (`table.php`, `pagination.php`, `data-panel.php`, `qr-scanner.php`) to mirror modern frontend framework paradigms.
- **Global Typography:** Integrated and enforced the "DM Sans" font family across the entire application interface.
- **Custom Branding:** Added a custom high-resolution logo image across all application headers and resolved missing browser favicons.

### CHANGED
- **Repository Structure:** Moved the `CHANGELOG.md` to the project root to serve as the unified timeline, and created a dedicated `README.md` for the `working-php` project.
- **UI Personalization:** Refactored dashboard page headers and inner panels to dynamically render the logged-in user's department name instead of generic placeholder text.
- **CSS Theming:** Extracted hardcoded Tailwind colors into centralized CSS variables to ensure seamless light/dark mode transitions across all tables, headers, and components.

## [1.11.1-Alpha+202607011311] - 2026-07-01

### ADDED
- **Repository Structure:** Created `backup-laravel` and `working-php` directories to prepare for the pure PHP rebuild of the DTS system.

### CHANGED
- **Project Relocation:** Moved all existing Laravel project files (excluding the `.git` repository) into the `backup-laravel` directory to serve as a functional reference application.

## [1.11.0-Alpha+202607011146] - 2026-07-01

### FIXED
- **Navigation Visual Bug:** Fixed an issue where the Staff role showed both Dashboard and Tasks as active simultaneously. 
- **Code Duplication:** Consolidated Officer and Staff task routes, controllers, and views into a unified codebase following the DRY principle.

### ADDED
- **Security Key Modal:** Added a "Confirm Secret Signing PIN" field to the Digital Signature Initialization modal to prevent user typos.

## [1.10.2-Alpha+202603232140] - 2026-03-23

### FIXED
- **Return Request Workflow:** Corrected the document status when a return request is processed, ensuring the document is set back to `in_transit` to the requesting department.
- **Task Completion Logic:** Updated `TaskController` to correctly handle the transition to `ready_for_release` or `in_transit` based on whether there are more steps, ensuring the document is never left in an ambiguous state after completion.
- **Model Lifecycle Hooks:** Refactored `DocumentLog` model to use the modern `booted()` method instead of `boot()`, aligning with Laravel 12 best practices.
- **Metric Update Robustness:** Enhanced the `MetricUpdateService` to use a more stable `updateOrInsert` followed by explicit `increment` calls, preventing potential race conditions and ensuring accurate analytics across different database drivers.

### ADDED
- **High-Concurrency Testing Suite:** Introduced `tests/Feature/ConcurrencyTest.php` to verify system behavior under simultaneous user actions.
- **Comprehensive Route Testing:** Added `tests/Feature/DocumentRoutesTest.php` for exhaustive verification of document lifecycle transitions and role-based routing.
- **Composer Test Shortcuts:** Added `full_test` and `specific_test` scripts to `composer.json` for streamlined execution of the new test suites.

### CHANGED
- **Test Suite Modernization:** Relocated and refactored core integrity tests into the standard `tests/Feature` directory, replacing the legacy `tests/Integrity/IntegrityCheckTest.php` for better alignment with standard Laravel testing patterns.

## [1.10.1-Alpha+202603221000] - 2026-03-22

### FIXED
- **Error Page Accessibility:** Completely overhauled the `403.blade.php` error page to resolve long-standing text visibility issues in both light and dark themes. Replaced redundant Bootstrap card structures with a clean, centered Tailwind design.
- **UI Component Standardization:** Integrated the project's own `x-secondary-button` and Tailwind theme-aware text classes into the 403 error page for visual consistency with the login and guest portals.

### ADDED
- **Administrative Self-Safeguards:** Implemented the **'Never Leave the Cockpit Empty'** rule. Administrators are now programmatically and physically prevented from deleting their own accounts or demoting their own roles via the UI and controller, ensuring the system always has an authorized pilot.
- **Governance Narratives:** Enriched `paper/PITCH_SCRIPT.md` with expert narratives on administrative fail-safes and the "Endless Extensibility" of the User=Department architecture.
- **Self-Editing Feedback:** Added clear UI notices and disabled states in the User Edit view to inform administrators when certain options are restricted during self-editing.

### CHANGED
- **Administrative UX:** Relocated the "Delete User" action behind a role-aware check in the Edit view, providing a safer and more centralized management workflow.

## [1.10.0-Alpha+202603202230] - 2026-03-20

### FIXED
- **Critical Integrity Synchronization:** Standardized system-initiated signatures (Freeze/Unfreeze/System Actions) to utilize the `MOCK_SIG` format within the `DocumentLog` boot logic. This ensures administrative logs are cryptographically verifiable while remaining distinct from real PIN-signed actions.
- **Hash Formula Delimiter Consistency:** Patched the `RebuildHashChain` command to include missing pipe (`|`) delimiters, aligning the "Self-Healing Ledger" logic with the production hashing formula to prevent chain corruption during repairs.
- **Audit Pagination Reliability:** Removed redundant `orderBy` clauses from the `VerifyIntegrityChain` command and `IntegrityCheckJob`. This ensures `chunkById` functions correctly across massive datasets, preventing records from being skipped during large-scale integrity audits.
- **Nomadic Navigation Logic:** Refactored the "Back" button safety check in `DocumentController` to utilize host-matching instead of literal `APP_URL` comparison. This resolves the redirection "trap" for users accessing the system via nomadic mDNS hostnames (e.g., `.local`) on mobile devices.
- **Contextual Redirection:** Integrated missing `back_to` query parameters into the System Health Monitor and Integrity Monitor views to ensure a seamless "View Details -> Back to List" user experience.

### ADDED
- **Full-Spectrum Organizational Simulation:** Expanded the `PurposeSeeder` with 6 new categories and 8+ new document purposes. This ensures that the high-fidelity simulation now generates data for all 14 departments, providing a complete picture of the Division's operations.
- **Comprehensive Analytics Transparency:** Updated the "Average TAT by Department" chart to include all departments—including those with zero activity—via a `LEFT JOIN` strategy. 
- **Technical Pitch Documentation:** Enriched the `paper/PITCH_SCRIPT.md` with technical deep-dives into the 7-variable hash formula, the "Self-Healing Ledger" mechanics, and the temporal realism of the simulation engine.

### CHANGED
- **Analytics Performance Sorting:** Reconfigured the Average TAT charts to strictly order departments from the **lowest (fastest)** to the **highest (slowest)** turnaround time, with an alphabetical secondary sort for organizational clarity.

## [1.9.5-Alpha+202603202150] - 2026-03-20

### CHANGED
- **Added hostname:** Added (`--hostname 0.0.0.0`) to composer proxy.
- **Added DRAFTS:** Added proposal paper drafts.
- **Updated Documentation:** Updated ARCHITECTURE.md and HARDWARE_SPECS.md.

## [1.9.4-Alpha+202603142150] - 2026-03-14

### ADDED
- **Asynchronous Integrity Auditing:** Implemented a robust background job system (`IntegrityCheckJob`) for performing full-scale cryptographic audits without blocking the UI.
- **Real-Time Audit Progress:** Integrated a dynamic progress modal with estimated time remaining and live status updates for system integrity verification.
- **Performance Analytics V2:** Re-engineered the dashboard and statistics controllers to utilize pre-aggregated `DailyDepartmentMetric` data, ensuring sub-second response times for 1M+ record datasets.
- **Metrics Backfilling Utility:** Added `dts:backfill-metrics` Artisan command to generate historical analytics data for existing or seeded datasets.
- **Consolidated Documentation Suite:** Deeply refactored the project's documentation into three high-depth technical guides (`ARCHITECTURE.md`, `HARDWARE_SPECS.md`, `USER_GUIDE.md`), eliminating redundancy and improving navigation.
- **Windows-Specific Performance Tuning:** Added instructions for managing MySQL RAM allocation and CPU Processor Affinity (`start /affinity`) on Windows environments.

### FIXED
- **Analytics "RAM Trap" Finalization:** Completely eliminated model hydration in dashboard queries by transitioning all chart data to indexed metric tables and SQL-level aggregations.
- **Quick-Start Redundancy:** Streamlined the `README.md` setup guide by consolidating multiple install steps into the automated `composer run setup` command.
- **Audit UI Stability:** Resolved several UI flickering and modal stacking issues in the System Health and Statistics dashboards.

### CHANGED
- **Removed Test Purpose:** Excised the "System Test: Full Route" purpose from seeders and UI dropdowns to ensure only valid official purposes are utilized.
- **Schema Optimization:** Enhanced the "Genesis" migration with composite indexes on `current_department_id` and status fields for optimized document movement tracking.
- **Documentation Categorization:** Organized the Project Commands Matrix into logical functional groups (Setup, Development, Production, etc.) for better developer onboarding.

## [1.9.3-Alpha+202603122031] - 2026-03-12

### ADDED
- **Comprehensive Documentation Overhaul:** Expanded the core technical documentation suite to provide more technical depth while maintaining accessibility for non-technical stakeholders.
    - **Dedicated Glossaries:** Integrated specialized glossaries into the Table of Contents of all primary `.md` files to define complex terms (e.g., Ed25519, HMR, Buffer Pool, PQC) within their local context.
    - **`ADMINISTRATION.md` Expansion:** Detailed the "RAM Trap" avoidance strategy using MySQL 8.0 Window Functions and expanded the "1 Million Document Strategy" for high-performance indexing.
    - **`ARCHITECTURE.md` Expansion:** Simplified the RBAC and "Trust Builder" models through intuitive analogies ("Traffic Cop," "Digital Seal") and clarified the "Active Guard" two-layer audit logic.
    - **`HARDWARE_SPECS.md` Expansion:** Introduced the "Highway" analogy for CPU thread allocation and the "Desk vs. Filing Cabinet" analogy for memory optimization (InnoDB Buffer Pool).
    - **`OPERATIONS.md` Expansion:** Detailed the "5-Pillar" multi-threaded development architecture and the "Nomadic HTTPS" setup for secure, cross-device mobile testing.
    - **`QUANTUM_SAFETY.md` Expansion:** Simplified the threats posed by Shor's and Grover's algorithms through "Lock Picker" and "Library Searcher" analogies and detailed the roadmap for Hybrid/Lattice-Based cryptography.

## [1.9.2-Alpha+202603092200] - 2026-03-09

### ADDED
- **High-Scale Performance Engine:** Re-architected the analytics layer to handle 1,000,000+ documents and 10,000,000+ logs without worker saturation.
- **Aggressive Analytics Caching:** Implemented a multi-tier caching strategy for the Admin Dashboard and System Health monitor, eliminating the "deadlock" behavior during heavy API fetching.
- **Hash Integrity Debugger:** Introduced a new administrative diagnostic tool that allows real-time inspection of cryptographic hash components and recalculated values directly from the UI.
- **Collision-Resistant Hashing:** Hardened the "Trust Builder" formula with delimited field concatenation (`|`), preventing mathematical collisions during chain verification.
- **Mock-Signature Awareness:** Enhanced the integrity checker to mathematically validate `MOCK_SIG` format signatures for seeded datasets while maintaining strict Ed25519 enforcement for production logs.

### FIXED
- **Worker Saturation Deadlock:** Resolved a critical system hang where concurrent dashboard API requests blocked navigation to other administrative pages.
- **The "RAM Trap" (SQL Refactoring):** Migrated heavy model-iteration logic to MySQL 8.0 Window Functions and SQL-level aggregations, reducing PHP memory usage by 95% at scale.
- **Integrity Validation False-Positives:** Corrected mismatches between seeder-generated logs and strict cryptographic verification logic.
- **Implicit Precision Warnings:** Resolved PHP log spam caused by float-to-int conversions in Blade templates during time-series calculations.
- **Missing Variable Bug:** Patched a 500 error in the district submission endpoint caused by a missing `$` prefix.

### CHANGED
- **Performance-Critical Indexing:** Consolidated composite indexes for document status and date tracking into the "Genesis" migration for optimized production delivery.
- **Seeder Reversion:** Reverted default document creation to 10,000 for standard development cycles while preserving high-scale architectural optimizations.

## [1.9.1-Alpha+202603082130] - 2026-03-08

### ADDED
- **Historical Signature Archiving:** Implemented a robust key versioning system that preserves historical digital signatures after a PIN reset. Old public keys are now archived in the `user_public_key_histories` table, allowing the system to mathematically verify ancient logs even if the user has since changed their keys.
- **Atomic Integrity Locking:** Upgraded the workflow controllers (`DocumentController`, `TaskController`, `ReleasingController`) to explicitly bind cryptographic signatures to the *finalized* document state. State hashes are now calculated post-update and passed directly to the ledger, ensuring 100% verification accuracy.

### FIXED
- **Timestamp Rounding Race Condition:** Resolved a critical integrity mismatch where microseconds in `Carbon::now()` caused discrepancies between the hashed timestamp and the database-stored value. Standardized on second-level precision (`startOfSecond()`) across all cryptographic operations.
- **Stale Tracking Cache:** Fixed a bug where newly submitted documents appeared missing due to 55-second route caching. Moved the tracking portal to a non-cached route for real-time guest feedback.
- **Guest Portal UI Alignment:** Standardized the theme switcher positioning and forced vertical scrollbar visibility across the guest submission and tracking pages, ensuring visual consistency with the authenticated dashboard.
- **Deterministic State Hashing:** Hardened the `calculateStateHash` formula with explicit type casting and null-safe JSON normalization to prevent false-positive tampering alerts.

### CHANGED
- **Schema Consolidation:** Refactored the database architecture by squashing incremental migrations for Ed25519 keys, prediction metadata, and key history into the initial schema definition for cleaner environment initialization.

## [1.9.0-Alpha+202603081100] - 2026-03-08

### ADDED
- **Nomadic HTTPS Infrastructure (mDNS):** Implemented a robust Local Area Network (LAN) development environment utilizing mDNS (`.local`) hostnames. This allows cross-device access (iPhone/Laptop) without needing to update IP addresses when switching between hotspots and Wi-Fi.
- **Secure Development Proxy:** Integrated `local-ssl-proxy` into the project's ecosystem via a new `composer proxy` command. This bridges the internal PHP server (HTTP) to a secure HTTPS port, unlocking mobile camera APIs for the QR scanner.
- **Protocol Symmetry Enforcement:** Added `URL::forceScheme('https')` logic to the `AppServiceProvider` for development environments, ensuring all generated links, forms, and redirects correctly utilize the secure proxy scheme.
- **Vite Environment Synchronization:** Refactored `vite.config.js` to explicitly load the `.env` file and inject `APP_URL` into the Node process, resolving the "Broken UI" and HMR asset loading issues on external devices.

### FIXED
- **Protocol Mismatch Errors:** Resolved `PR_END_OF_FILE_ERROR`, binary junk character responses during login, and HTTP redirects during logout by implementing `$middleware->trustProxies(at: '*')` in `bootstrap/app.php`. This ensures Laravel correctly detects the secure proxy layer.
- **Nomadic Setup Documentation:** Updated `GEMINI.md` with precise `mkcert` instructions for generating "Universal" certificates that cover localhost, multiple IPs, and mDNS hostnames.

## [1.8.11-Alpha+202603081000] - 2026-03-08

### ADDED
- **Interactive Theme Switcher:** Implemented a global, Alpine.js-powered theme switcher component (`<x-theme-switcher />`).
    - Integrated into the desktop and mobile navigation bars for all authenticated users.
    - Added to the Guest Portal (Welcome, Track, Success) and Auth pages (Login, Register) in a fixed top-right position.
    - Seamlessly toggles between Tailwind CSS `dark` mode and Bootstrap 5 `data-bs-theme="dark"`.
    - Persists user preference via `localStorage`, ensuring the selected theme remains active across sessions.
- **Cross-Browser Theme Consistency System:** Implemented a robust theme-detection script in the `<head>` of all layouts (App, Guest, and standalone portal pages). 
    - Automatically detects system/browser dark mode preferences via `prefers-color-scheme`.
    - Ensures the entire project, including the Guest Portal, correctly renders in dark mode when requested by the browser.
- **Bootstrap 5 Dark Mode Integration:** Updated the public-facing portal (Welcome, Track, Success pages) to utilize Bootstrap 5's `data-bs-theme="dark"` attribute, resolving the "white background" issue in dark-preferring browsers.
- **Enabled Guest-Portal Interaction:** Integrated Alpine.js into the public-facing JavaScript bundle (`bootstrap_public.js`), enabling the theme switcher and other interactive components to function correctly on non-authenticated pages.

### FIXED
- **User Management Accessibility:** Improved visibility of the "Edit User" link in the administrative table by adding `dark:text-indigo-400` classes, ensuring it is clearly legible against dark backgrounds.

## [1.8.10-Alpha+202603080830] - 2026-03-08

### FIXED
- **Trust Builder Hashing Precision:** Standardized cryptographic hashing to second-level precision (stripping microseconds) across the `DocumentLog` model, `VerifyIntegrityChain` command, and `RebuildHashChain` command. This eliminates false-positive integrity failures caused by database timestamp rounding.
- **Seeder Timestamp Corruption:** Resolved a critical object reference bug in `DocumentSeeder` where all logs for a single document shared the same final timestamp. This fix restores the accuracy of the historical ledger and fixes the "Zero TAT" issue in dashboard charts.
- **Massive Record Query Exception:** Resolved `QueryException: Prepared statement contains too many placeholders` in the System Health Monitor. Implemented manual pagination and chunked `whereIn` queries to handle integrity reports with 90,000+ records safely.
- **Tailwind 4 Modal Backdrops:** Standardized backdrop syntax and stacking contexts for all system modals (Report Progress, Signing, Decline, and Chart modals), resolving the "white background" overlay issue introduced during the CSS synchronization.

### ADDED
- **Intelligent Simulation Capping:** Updated `DocumentSeeder` to automatically cap data generation at the most recent completed work week (Friday at 5:00 PM).
- **Improved Weekend Data Handling:** Refined seeder logic to move weekend-generated dates back to the preceding Friday instead of forward to Monday, preventing the creation of "future-dated" records relative to the current day.

### CHANGED
- **User Management UX Optimization:** 
    - Moved the "Edit User" link directly under the Name column and removed the redundant "Actions" column to maximize horizontal space.
    - Relocated the "Delete User" functionality into the Edit view for a safer, more centralized workflow.
    - Enabled `break-all` wrapping for the email column and standardized vertical alignment for clipboard copy buttons.

## [1.8.9-Alpha+202603080708] - 2026-03-08

### ADDED
- **Digital Signature Reset Feature:** Implemented an administrative tool to reset a user's digital signature (Ed25519 keys and PIN association). This allows users who have forgotten their Security PIN to re-initialize their cryptographic identity.
    - Added `resetSignature` method to `UserManagementController`.
    - Integrated "Reset Digital Signature" buttons in both the User Edit page and the main User Management list.
    - Added a global signature status indicator (Active vs. Not Set) in the administrative user table.
- **Enhanced Mass Assignment Protection:** Updated the `User` model to include `security_key_set_at` in the `$fillable` array, ensuring consistent state management during signature resets and initializations.

### FIXED
- **DocumentSeeder Performance & Stability:** Completely refactored Stage 2 of the `DocumentSeeder` to utilize database chunking and batch insertions.
    - Resolved a critical `QueryException` where the `documents` table would become temporarily inaccessible or unresponsive during massive sequential updates.
    - Improved seeding speed and memory efficiency by grouping `DocumentLog` and `database_metrics` insertions into chunks of 200 documents.

## [1.8.8-Release+202603072130] - 2026-03-07

### ADDED
- **Production-Ready Seeder:** Scaled `DocumentSeeder` to support 10,000+ realistic multi-step document transactions.

## [0.3.0] - 2025-12-29 (Public Tracking)

### Added
- **Public Tracking Portal:** New `/track` route with interactive subway map status display.

## [0.2.0] - 2025-12-29 (Workflow & Responsiveness)

### Added
- **Core Document Routing & Task Management:** Task completion logic and responsive table layouts.

## [0.1.0] - 2025-12-26 (Initial Prototype)

### Added
- **Initial Project Setup:** Framework initialization, database schema, RBAC middleware, and initial hash-chain audit log implementation.
