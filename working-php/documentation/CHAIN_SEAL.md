<a id="top"></a>

# Chain Seal

What the entry and chain seals cover, and how to seal or upgrade an existing database.

The hash chain and the state hash do not cover everything a document row holds. The state hash covers the tracking code, title, submitter, district, department, purpose and finalized route; it does **not** cover `status`, `current_step`, `current_department_id`, `decline_reason` or `released_by_user_id`. Before version 2.7.12 someone with database access could reopen a completed document or move it to another step and neither the pre-action check nor the integrity check noticed. Two keyed seals (HMAC-SHA256 under `APP_INTEGRITY_KEY`, hex) close that gap without changing the log format: they live in new columns and are never part of any block hash, state hash or signature.

| Seal | Stored in | Covers |
| :--- | :--- | :--- |
| **Entry seal** | `document_logs.seal` | `HMAC(key, JSON[block hash, SHA-256 of the stored document_snapshot text])`. A log entry written straight into the database, without the key, has no valid seal even if its block hash, state hash and signature are correct, and an edit to any byte of the snapshot (which recovery restores from) invalidates it. The snapshot text is the text as the JSON column stores it. |
| **Chain seal** | `documents.chain_seal` | `HMAC(key, JSON["chain-seal-v2", document id, status, current_step, current_department_id, decline_reason, released_by_user_id, released_at, newest log id, newest block hash, log count])` (v2, version 2.7.15: the release date is covered, which feeds the turnaround times; v1, 2.7.12 to 2.7.14, had no marker and no `released_at`). Integers stay integers, text stays text, `NULL` stays `null` (so `NULL` and an empty text differ). Binding the newest entry and the count also detects a deleted or appended entry. |

`HashChainService::createLog` writes the entry seal and refreshes the chain seal in the same transaction as the log insert, so every workflow action keeps both valid. The pre-action check additionally requires a matching chain seal and verifies every entry of the document (block hash, link, signature, snapshot and seal), and a document with no log entries passes only while it has no chain seal and the database is not recorded as sealed (every submission writes an entry, so on a sealed database such a document was emptied, or written, with SQL; the Integrity Check counts it under chain seal mismatches). A document that has log entries but **no chain seal yet**, while the database is **not yet recorded as sealed** (after the migration and before the sealing step, or after restoring an old backup), is not tampered: the action is **refused** with "This document has not been sealed yet; an administrator must run the sealing step." and logged, and the document is **not frozen**. Once the database is recorded as sealed, the same missing chain seal is tampering: the check fails, the document is frozen like any mismatch, the Integrity Check counts it under chain seal mismatches and System Overview lists it. The pre-action check also runs for every intake, decline and release, so deleting all log rows of a document does not let those through. The automatic freeze (for real mismatches) writes a sealed entry but deliberately leaves the chain seal alone, so the mismatch stays flagged until an administrator acts. **Unfreeze** works only while the document's content (the fields the state hash covers) still matches the newest verified entry; otherwise it refuses and says to use Auto-resolve. **Auto-resolve** copies the stored snapshot back after proving it matches its state hash, block hash, signature and seal (nothing is decoded or interpreted). Both use only the NEWEST regular entry: if it, or any other entry of the document, fails a check, they refuse, change nothing, record the refusal in the system audit log and say the document can only be fixed by restoring a backup. They never fall back to an older entry (that would silently roll the workflow back). Both re-seal after a successful recovery. Without a configured key the worker and `composer run dev`/`prod` refuse to start, the integrity check reports "seal not configured" and is never green, and the pre-action check refuses the action with a message (and logs it) without freezing the document.

## Upgrading an existing database

Do these in order, outside office hours if you can. Nothing in this list is run by the update itself. **Between the migration (step 2) and the sealing step (step 4), every existing document is "not sealed yet": actions on it (receive, complete, release, decline, intake) are refused with a message, and nothing is frozen.** Plan the window accordingly; nothing is damaged by it, and new documents submitted meanwhile are sealed from the start.

1. **Back up** the database (Backups page, or `mysqldump`) and keep a copy of `.env`.
2. **Run the master migration** (`working-php/scripts/migrations/master-migration.sql`): it adds `document_logs.seal` and `documents.chain_seal`, both `NULL`, and is safe to run twice.
3. **Run the full Integrity Check** on System Overview and confirm **100 %** with 0 live-state mismatches and 0 checkpoint heads missing. Entry and chain seal counts show "unsealed" until step 4; that is expected.
4. **Seal the existing data once:** `cd working-php && php scripts/seal-chains.php --database=<your database name>` (or `composer run seal-chains`). It verifies every chain first and seals only those that verify completely; its first successful run also records "database sealed" in the system audit log (see below); anything it refuses is listed with the reason and the exit code is 2. Fix or investigate those documents (restore from a backup if needed), then run it again.
5. **Seal the accounts once** (version 2.7.26): check on the Users page that every account and role is right, then run `php scripts/seal-accounts.php`. See [Accounts and signing keys](#accounts-and-signing-keys-version-2726).
6. **Restart the worker** (`composer run prod`/`dev`, or `systemctl restart dts-worker.service`), then run the Integrity Check again: 100 % and 0 invalid entry seals and chain seals.

**Trust on first use.** Sealing existing data trusts whatever the database holds at that moment: a document tampered with before step 4 is sealed as it is. That is why step 3 must report 100 % first, and why the script is for the first run only. To limit that, `seal-chains.php` verifies each document's whole chain before sealing it (every block hash, the link from genesis, every signature against the signer's key valid at that time, each entry's snapshot against its state hash, and the live row against the newest state hash) and refuses the ones that fail. Since 2.7.26 it also refuses a document whose status does not follow from its signed entries, or whose step, holder, decline reason or release differ from the newest entry's snapshot. An edit made to both the row and the unsealed snapshot (the step, for example) still cannot be seen: that is what trust on first use means. It seals only entries and documents that have no seal and never changes an existing seal. **"This database has been sealed" is recorded outside the database.** The first successful run of `seal-chains.php` (and the seeders, when they seal) writes a `database_sealed` event with the database name into the system audit log, the HMAC-chained file under `storage/logs/` (`SystemAuditService`). The answer is never derived from the data an attacker could edit, and a log that fails verification counts as "sealed" (fail closed). Before that record exists, the default run seals every document that has no chain seal and whose chain verifies, whatever was submitted since the migration (new submissions are sealed from the start and are left alone). After it exists, the default run seals **nothing that is missing a seal**: such documents are listed as "seal missing on a sealed database: review" (exit code 2), and a document with a chain seal but an entry without a seal is always listed for review. The reviewed-exception flags are then the only way through. A backup taken before this version, restored on a database recorded as sealed, is sealed from the Integrity Check results (next section) or with `php scripts/seal-chains.php --seal-missing-on-sealed-database --database=<name>` (the restore notification points to the first; the audit record keeps the command). On a database not recorded as sealed, a restored old backup is sealed by the plain command.

**Limit of that record:** it is tamper evidence, not tamper proof. Someone who can also delete or replace the system audit log file (or who holds the integrity key and can forge a log) could pass a database off as never sealed. Copy the log off the server with the checkpoints (Vendor-Recommended Security Baselines, section 5). Reviewed exceptions need `--database=<name>`, print a warning and are recorded in the system audit log: `--seal-documents=<code>[,<code>]` seals only the named documents, `--seal-missing-on-sealed-database` seals every document with a missing seal. The script also refuses to run without a valid key or when `--database=<name>` differs from the database configured in `.env`. `--overwrite-existing-seals` recomputes the seals of documents whose chain verifies (for a key rotation); it needs `--database=<name>` too and is recorded in the system audit log.

## Sealing from the Integrity Check (version 2.7.19)

The Integrity Check sorts every document that has entries and a missing seal (entry or chain) into one of four groups, using the system audit log and the checkpoint, which are outside the database, as well as the rows themselves (`UnsealedDocumentClassifier`). The first rule that applies decides:

| Order | Condition | Group |
| :--- | :--- | :--- |
| 1 | The chain does not verify (`ChainVerificationService::verifyChain`, seals present included) | **Refused**, with the reason; no button |
| 2 | The system audit log does not verify (its records cannot be trusted) | **Review** |
| 3 | Partly sealed: some entry seal or the chain seal is present | **Review** (a seal may have been removed) |
| 4 | An entry is dated at or after the **cutoff**: the earliest `database_sealed` record of this database. The app seals every entry it writes, so an unsealed entry written after sealing was not written by the app. Entry times are inside the signed block hash. | **Review** |
| 5 | The newest checkpoint holds a head for the document that is no longer in its chain, and no `backup_restored` record is newer than that checkpoint | **Review** (rolled back without a restore) |
| 6 | The newest head equals the head in the newest checkpoint (whose root and signature verify) | **Expected, matches the checkpoint** |
| 7 | Anything else: wholly unsealed, verifies, from before the cutoff (or the database was never recorded as sealed) | **Expected** |

System Overview shows the four counts under the seal results. **Seal N documents** (Security PIN) queues `SealUnsealedJob` for the newest check only (a stale check is refused). The job sorts every listed document again before sealing, on rows locked until that document is sealed (`ChainSealService::sealIf`), so a document changed since the check is skipped and nobody can strip a seal between the sorting and the sealing; each chain is verified again. If the job fails, the admin is notified and it appears under Failed Jobs; a check with nothing to seal queues no job. From 2.7.21 the request marks the list queued (`SealableList`, in one locked step), so the button becomes a "Sealing N documents in the background" notice and a second request is refused; when the job ends, sealed documents leave the list and skipped ones stay, and a failed job leaves it as it was. From 2.7.22 the issues table and Freeze All recheck the stored seal failures against the database (`SealRecheck`): rows sealed since the check are not listed (a note counts them) and those documents are not frozen. Both state files are read and changed through `LockedJsonFile` (shared lock to read, one exclusive lock per read-modify-write). An audit-log record of sealing or restore without a readable time sends every document to review. **Review N documents** opens the review modal (from 2.7.20): every review document of the newest check (the check keeps the full list in `integrity-review.json`, not capped), 25 per page, with its reason and a link to the document. Select rows, a whole page (header checkbox), or all of them ("Select all N" after a full page is ticked), then **Seal selected** (Security PIN; the selection is sent as one comma-separated field, so it is not cut by PHP's `max_input_vars`). That queues the same job in review mode: only ids on that check's review list are kept (resolved on the server, also for "all"), and each is sealed on locked rows only while its chain still verifies. Queued documents leave the list and the "Needs review" count at once (`ReviewList` marks them pending), so they cannot be queued twice; when the job ends, sealed documents (and any already sealed) stay off the list and skipped ones come back, as do all of them if the job fails. Both are recorded as `chain_seals_written` in the system audit log with `source` `system_overview` (check id, counts, skipped) or `system_overview_review` (check id, document ids, counts, skipped). The command line (`seal-chains.php` and its reviewed-exception flags) still works.

## Upgrading chain seals from v1 to v2 (version 2.7.15)

A database sealed by 2.7.12 to 2.7.14 carries v1 chain seals, which do not cover `released_at`. Run `php scripts/seal-chains.php --upgrade-chain-seals --database=<name>` once after updating to 2.7.15, **before** users work with the system (stop the app and worker, back up, run it, run the Integrity Check, restart). It re-seals every document whose current chain seal verifies under v1, so only documents that were untampered under the old rules get a v2 seal; a document that verifies under neither version is listed and left untouched (exit code 2), a document already on v2 is skipped, and entry seals are never touched. Run it in batches of 500 documents, one transaction per batch; a second run changes nothing. It needs `--database=<name>` to equal `.env` and a valid key.

- **Until it has run**, a document whose chain seal verifies only under v1 is not tampered and not frozen: the action is refused with "Seals need upgrading: an administrator must run php scripts/seal-chains.php --upgrade-chain-seals" (the same path as "not sealed yet"), and the Integrity Check counts it under "chain seals on the old version" (System Overview), not under mismatches.
- **After it has run**, v1 seals are never accepted again (not even by this command; only the restore of a backup upgrades restored data), because otherwise someone could edit `released_at` and leave a valid v1 seal. "Upgraded" is recorded outside the database, like "sealed": the command writes `chain_seals_upgraded` (with counts) into the system audit log, the first full sealing by 2.7.15 or later writes it too (only when it found no v1 seal), and the check reads it back. A log that fails verification counts as upgraded (fail closed). Same limit as the sealed record: someone who can delete or replace the audit log file can reopen the v1 window.
- **The upgrade runs once.** After `chain_seals_upgraded` is recorded the command upgrades nothing: a document whose seal verifies only under v1 is listed as "v1 seal after the upgrade was recorded: investigate" (exit code 2), because a replayed old v1 seal must not be blessed. It also refuses (exit code 1, nothing changed) when the system audit log does not verify, and its `UPDATE` is a compare-and-set, so a seal changed meanwhile is reported ("changed concurrently, run again") instead of overwritten. While the audit log does not verify, an action on a document with a v1 seal is refused with "The system audit log does not verify; seals cannot be upgraded until it is restored" (not frozen, not blessed).
- **A backup restore upgrades the restored data itself**, right after the import and the master migration, with the same code (the restore already means trusting the backup's content, so this adds no trust). Only v1 seals that verify become v2; the `backup_restored` audit record and the notification give the counts upgraded and left untouched. It does not reopen anything: on every other document v1 seals stay rejected.
- **Limit:** v1 never covered `released_at`, so a release date edited before the FIRST upgrade is not visible to it and is sealed as it is. The Integrity Check before the upgrade is the only gate. After the first upgrade this limit no longer applies.

## Formats are versioned, never re-hashed (version 2.7.23)

**The rule.** The hashed and signed formats (state hash, block hash, signed message, entry seal, chain seal) are never changed in place. A change gets a new version, each entry is verified by its own version's formula, and old data is never re-hashed or re-signed. Re-hashing would break every later `previous_hash` link, would need every signer's PIN-locked key to sign again, and is the insider attack this design exists to detect: history rewritten so that it verifies. The current versions are log format 2 (`HashChainService::LOG_FORMAT_VERSION`) and chain seal format 2 (`ChainSealService::CHAIN_SEAL_VERSION`).

**Future format changes.** The next change to a hashed or signed log format adds `document_logs.format_version` (default 2, inside the signed input, so it cannot be switched to pick another formula) and one input function per version, as `chainSealInputV1` and `chainSealInput` already do for the chain seal. Until that change there is one log format and no such column.

**The backup manifest.** Every backup made by 2.7.23 or later holds `manifest.json` beside the dump, encrypted with `BACKUP_PASSWORD` like the dump (AES-256 zip entries are authenticated, so the manifest cannot be edited without the password). The app version comes from `working-php/VERSION`, the single source that the README badge must equal (`AppVersionTest`).

```json
{
    "app_version": "2.7.23",
    "log_format": 2,
    "chain_seal_format": 2,
    "created_at": "2026-12-14T09:30:00+08:00",
    "database": "deped_dts"
}
```

A restore reads the manifest before it saves or replaces anything:

| Manifest | Outcome |
| :--- | :--- |
| `app_version` newer than this server's `VERSION` (compared part by part as numbers: 2.10.0 is newer than 2.9.9) | **Refused.** No safety backup is made and nothing is replaced. The system audit log records `backup_restore_refused` (file, user, both versions, reason) and the admin gets "Backup restore refused" naming both versions. Update the server to that version or later, then restore. Newer code may have written data this version cannot verify. |
| Not valid JSON, not a JSON object, over 64 KiB, or no `MAJOR.MINOR.PATCH` version | **Refused** the same way, as an unreadable manifest (version unknown). |
| Cannot be decrypted with `BACKUP_PASSWORD` | **Fails** (`backup_restore_failed`, naming `BACKUP_PASSWORD`) before the safety backup. |
| Same or older version | Restored as before: master migration, v1 chain seal upgrade, unsealed count. `backup_restored` records `backup_app_version`. |
| No manifest (a backup from 2.7.22 or earlier) | Version unknown, treated as older and restored as before; `backup_app_version` is `null`. |

Versions before 2.7.23 accept exactly one file in a backup zip, so they refuse a backup with a manifest as "unexpected contents": older code cannot restore a newer backup either.

**What a restore rolls back.** A restore replaces every table except `jobs`, `cache`, `cache_locks` and `worker_schedule`. Users, password hashes, Security PINs and the users' signing keys go back to the backup's state: an account created later is gone, a password or PIN changed since the backup works again with its old value, and a key reset since the backup is undone. The system audit log and the checkpoints are files outside the database and are not rolled back; the safety backup (`…_pre-restore_…`) holds the state before the restore.

**Why "Checkpoint heads missing" rises after restoring an older backup.** The newest checkpoint lists every document's chain head as it was when it was signed. Documents and entries added after the backup was taken are in that checkpoint but not in the restored data, so the Integrity Check counts their heads as missing. That is the rollback the restore did, and the `backup_restored` record later than the checkpoint explains it (the Integrity Check's sorting of unsealed documents uses the same record, see above). The next daily checkpoint is taken from the restored data, and the count goes back to 0. Without such a record the heads stay missing (see [Missing chain heads](#missing-chain-heads-version-2726)).

## Queued jobs are signed (version 2.7.26)

The worker takes its jobs from the `jobs` table, and one of them seals documents. Before 2.7.26 it ran any row it found there, so someone who could only write to the database could edit a document, remove its seals and queue the sealing job themselves.

`QueueService::dispatch()` now signs every job: an HMAC under `APP_INTEGRITY_KEY` over the class, its arguments, the time it was queued and a random number. Before a job runs, `QueueService::openJob()` checks that signature, that the class is one of the five known jobs, that the job was queued less than a day ago, and that its number has not been used before. Used numbers are empty files in `storage/logs/used-jobs/`, outside the database, so a copied row cannot run a job (a restore, for example) twice. A refused job is listed under Failed Jobs with the reason. When a job is refused for its age, the requester is notified and the report or the documents it was holding are released.

## Missing chain heads (version 2.7.26)

A checkpoint records the newest hash ("head") of every chain once a day. Two gaps are closed:

- **Between checkpoints.** Every committed log entry is also appended to `storage/logs/chain-heads.log` (`ChainHeadJournal`). The Integrity Check compares those entries as well, so putting back an old document row with its old valid seal and deleting the newer entries is found even if no checkpoint saw them. Each checkpoint empties the journal, except for documents with missing entries: their lines stay until the entries are back, explained or accepted. An entry is journaled right after its commit, so one whose process is killed in that moment is only covered by the next checkpoint.
- **After a checkpoint.** A new checkpoint is compared with the last one first. A head that has disappeared keeps its place in the new checkpoint, and `checkpoint_heads_missing` is recorded in the system audit log, so the deletion stays reported. When the newest checkpoint file was altered, the one before it is used and `checkpoint_altered` is recorded.

A head recorded before a restore (`backup_restored`) or a reseed (`documents_seeded`) is not carried over. For anything else, find out why the entries are gone, then restore a backup, or accept the loss with `php scripts/create-checkpoint.php --accept-missing`, which is recorded as `checkpoint_heads_accepted`.

## Accounts and signing keys (version 2.7.26)

Roles, passwords and public keys are read from the same database the log entries are checked against. `AccountSealService` seals them:

| Column | HMAC under `APP_INTEGRITY_KEY` over |
| :--- | :--- |
| `users.account_seal` | id, name, username, role, department, deactivation time, password hash, public key, encrypted private key, time the PIN was set |
| `user_public_key_histories.seal` | id, user, public key, start and end of its period |

- **An audit log that does not verify counts as sealed**, like for documents, because the damaged line may be the one that recorded it. If the accounts were never sealed, everyone is then signed out until `php scripts/seal-accounts.php --all --database=<name>` is run.
- **Nothing changes until the accounts are sealed.** `php scripts/seal-accounts.php` seals them as they are and records `accounts_sealed` in the system audit log; `seed:prod` and the other seeders do this themselves. Check the Users page before you run it: it trusts what is there.
- **Afterwards** an account that does not match its seal is signed out with "This account was changed outside the system", and a key period that does not match is ignored when signatures are verified. The Integrity Check lists both under "Changed accounts".
- **Documents signed with a changed key are refused, not frozen.** Their seals prove that the application wrote the entries, so only the key is at fault. Actions, Unfreeze and Auto-resolve work again once the key period is put back. Replacing the server's signing key has the same effect on every document it signed, until the old key is back.
- **A new signature is verified before its entry is written.** If the clock or a PIN reset made the key invalid at that moment, the action is refused.
- **A restore seals accounts without a seal only when the backup was made before the first sealing.** In a later backup a missing seal was removed on purpose: the account stays refused, and the restore names it.
- **Changes in the application** (create, edit, deactivate, reset, new PIN, new password) check the old seal and write the new one in the same transaction, so they cannot seal an edit made with SQL.
- **To repair an account**, correct it, then run `php scripts/seal-accounts.php --reseal=<username> --database=<name>`. After a key rotation run it with `--all --database=<name>`.

**Limits.** Putting back an account's old row together with its old seal is not noticed, so a former administrator's earlier role could be restored that way. Purpose and department names are not covered. An account change is recorded just before it is committed, so a server failure in that moment can leave a record of a change that did not happen. An administrator can still reset someone's PIN and sign as them; the reset is recorded.

## Submission and decline dates (version 2.7.26)

`documents.created_at` and `documents.declined_at` are not in the state hash or the chain seal, so the Integrity Check compares them with the signed times of the "Submitted" and "Document Declined" entries. A difference of more than a minute counts as a live-state mismatch, and Unfreeze and Auto-resolve put the signed time back.

## Tamper matrix rows added by the chain seal

All run in `TamperInjectionTest` against a completed document; "guard" is the pre-action check (the document is frozen on the next action), "audit" the integrity check.

| Tactic | Guard | Audit | Detected by |
| :--- | :--- | :--- | :--- |
| `edit_status_only` | yes (was no) | yes (was no) | chain seal |
| `edit_current_step` | yes (was no) | yes (was no) | chain seal |
| `edit_current_department_id` | yes | yes | chain seal |
| `edit_decline_reason` | yes | yes | chain seal |
| `edit_released_at` | yes (was no) | yes (was no) | chain seal v2 (2.7.15) |
| `delete_tail_log_after_checkpoint` / `delete_tail_log_without_checkpoint` | yes | yes | chain seal, and the missing chain head (without a checkpoint, from the journal) |
| `delete_middle_log` | yes | yes | chain seal and the hash chain |
| `edit_newest_snapshot_field` | yes | yes | entry seal (the seal covers the snapshot; recovery then refuses) |
| `null_newest_entry_seal_then_run_sealing_script` | yes | yes | entry seal; the sealing script lists the document for review and does not re-seal it |
| Every chain seal and entry seal set to `NULL` on a database recorded as sealed, then the sealing script (`SealChainsScriptTest`) | yes (frozen as a mismatch) | yes (chain seal mismatches) | the audit-log record: the default run seals nothing and lists every document for review |
| All log rows of a sealed document deleted, then an intake, decline or release (`ChainSealTest`) | yes (document frozen) | yes | the pre-action check, which now runs for those actions unconditionally |
| `append_log_signed_with_injected_attacker_key`, `append_log_without_key_null_seal`, `append_log_without_key_wrong_seal` | yes | yes | entry seal and chain seal (valid hash, state hash and signature, no key) |
| `append_forged_log_recomputed_hash_bad_signature`, `rewrite_whole_chain_with_attacker_keys` | yes | yes | entry seal and chain seal, as well as the signature or hash |
| `insider_with_key_edit_status_and_reseal` | no | no | nothing (the insider recomputes the seal) |
| `insider_with_key_delete_tail_log_and_reseal` | no | yes | only the off-machine checkpoint (missing chain head) |

**Limitation, unchanged: the privileged insider.** The seals are tamper evidence, not tamper proof. A person with database access **and** `APP_INTEGRITY_KEY` can recompute seals for edited data, exactly as the last two rows show; only a checkpoint copied off the machine (Vendor-Recommended Security Baselines, section 5) reveals a deleted entry, and an edit that leaves the chain head unchanged is not detectable at all.
