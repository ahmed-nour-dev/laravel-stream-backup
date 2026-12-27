# Changelog

All notable changes to this project are documented in this file.

## v1.10.0 (2026-12-27)

This release fixes several ways a backup could be reported as good when it wasn't, or a restore could change or delete data without an error. MySQL backups can now include routines and events. There are no new migrations and no changed config defaults, but some behaviour changes, so read the upgrade notes.

### Security fixes

- **Local backups are no longer readable by other accounts on the server.** `LocalDiskUploader` never set permissions, so with a typical umask backup files were `0644` in `0755` directories, and any local account could read an unencrypted dump. Files are now `0600` and new directories `0700`, the defaults SFTP already uses. `destination.file_mode`, `directory_mode` and the `visibility` settings now apply to the local driver too. ([#70](https://github.com/ahmed-nour-dev/laravel-stream-backup/pull/70))

### New features

- **MySQL routines and events can be backed up.** Set `dump.drivers.mysql.include_routines` (`STREAM_BACKUP_MYSQL_ROUTINES`) for stored procedures and functions, and `include_events` (`STREAM_BACKUP_MYSQL_EVENTS`) for scheduled events. Both are off by default because the backup user needs extra privileges. A full restore replays them after the tables. ([#64](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/64))

### Fixes

**Backups**

- **A half-written local or SFTP backup is no longer marked `Completed`.** Uploads now go to `<path>.part` and are renamed once every byte is written, so a worker killed mid-upload leaves nothing at the backup's path for `BackupReconciler` to accept. ([#59](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/59))
- **Retention no longer deletes the backups of databases that share an empty `tenant_id`.** `tenant_id` is optional, but the limits were applied per tenant, so without it all databases shared one limit. With 10 databases and `daily => 7`, each cleanup deleted the only recent backup of three of them. The limits now apply to each database (tenant, connection and database name).
- **Two databases with the same name no longer overwrite each other's backup** when they are backed up in the same second. The second file gets the backup id in its name.
- **A failing `BackupSuccessful` listener no longer marks a good backup as failed.** The backup was also run again. The exception is now reported instead.
- **Expired backups are deleted from where they were written.** Files were left behind while their rows were removed for a local backup of a tenant with its own `disk`, an S3 disk with a `root` or `prefix`, and an S3 backup of a SQLite database with an absolute path.
- **Backups of a tenant with its own S3 `disk` can be restored** when that disk uses another bucket. The restore, and the full checksum verification, looked in the default bucket.
- **S3 multipart uploads left by a crashed attempt are aborted after a retry.** The retry replaced the recorded upload id, so the old upload stayed in the bucket and was billed.
- **The time in backup file names is really UTC.** It ends in `Z` but was in the app's time zone.
- **`mariadb` connections are detected** by `dump.driver => auto` and use `mysqldump`.
- **SFTP retries no longer append to the previous attempt's partial file.** ([#68](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/68))
- **SFTP backups are deleted from the SFTP server.** Retention cleanup and `backup:reconcile --clean` deleted through `default_disk`, so the SFTP file could stay forever while its row was removed. ([#68](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/68))
- **A backup that failed its checksum is no longer reconciled to `Completed`.** ([#66](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/66))
- **`backup:reconcile --clean` only deletes objects that are confirmed corrupt.** Network, authentication and configuration errors now give `inspection_failed`, and unencrypted backups stay valid after encryption is turned on. ([#67](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/67))
- **Live S3 uploads are no longer aborted as stale.** `AbortStaleMultipartUploads` now counts from the last uploaded part, not from the first attempt's start, and logs an abort that fails. ([#67](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/67))
- **Re-queued backups stay on their own connection and queue** when all slots are busy, instead of moving to the app's default queue. ([#65](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/65))
- **One backup can no longer run in two workers at once.** A job delivered a second time goes back to the queue until the first worker's lock expires. ([#65](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/65))
- **MySQL credentials with special characters work.** Passwords containing `#` or a backslash, or with leading or trailing spaces, could fail with "Access denied". ([#69](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/69))
- **A queue worker stops on `SIGTERM` again after it has run a backup or a restore.** The jobs left their own signal handler in place, so the worker ignored `SIGTERM` after a backup, and quit in the middle of the next job after a restore.
- **A backup no longer hangs when the dump tool prints a lot of warnings before any data.** More than 64 KB on stderr blocked the dump until `timeouts.idle_timeout` ended the backup as stalled. The same applied to the compressor. Timeout errors now also include the end of what both processes wrote to stderr, and very long stderr output no longer uses up the worker's memory. ([#79](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/79))

**MySQL restore**

- **Row data that contains the text `DEFINER=` is restored unchanged.** With `strip_definers` on (the default), that text and the word after it were deleted from rows if the same `INSERT` also contained words such as "create" and "view".
- **Triggers that use a variable such as `@old_status` are no longer dropped without an error.**
- **Tables with named `CHECK` constraints can be restored** on MySQL 8.0.16 and later with `atomic_restore` on. They failed with "Duplicate check constraint name".
- **Stopping the worker during a restore no longer leaves `_sbr_*` tables behind.** On `SIGTERM`, the restore finishes the running statement, puts the original tables back, and is recorded as `Aborted`. Before, the worker quit at once, and the live tables could be missing or half loaded until they were renamed back by hand.
- **With `atomic_restore` off, a failed restore no longer drops tables.** It deleted every table restored so far, and could delete a live table the dump had not replaced.
- **Definers with a space in the name are stripped correctly.**
- **Timestamps and rows with id `0` are restored unchanged.** The restore now uses the time zone recorded in the dump and `NO_AUTO_VALUE_ON_ZERO`. ([#58](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/58))
- **Restoring selected tables no longer overwrites live views, routines or events.** ([#60](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/60))
- **A full restore creates views after all tables**, so it also works on an empty server. ([#63](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/63))
- **`atomic_restore` works on tables with triggers.** The live triggers are set aside during the restore and recreated if it rolls back. ([#62](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/62))

**PostgreSQL restore**

- **A restore no longer deletes or detaches partitions without warning.** It now refuses to start when only one side of a parent and partition pair is being restored. The same applies to `INHERITS` tables. ([#61](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/61))
- **Indexes and primary keys on partitioned tables are valid after a restore.** The statements that attach each partition's index to its parent were dropped, so `ON CONFLICT` on the parent failed, and a foreign key that references the parent made the whole restore fail and roll back. Indexes with a space in their name were dropped too. Existing backups restore correctly without being taken again. ([#76](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/76))

**All restores**

- **A restore no longer runs twice.** When a restore took longer than the queue connection's `retry_after` (90 seconds by default), a second worker picked up the same job, waited, and ran the whole restore again, overwriting everything written since the first one finished. A restore that has started now runs only once per dispatch.
- **Stopping a worker with SIGTERM no longer blocks restores for 24 hours.** The restore lock was never released, and once it expired the aborted restore started again.
- **A failing `RestoreSuccessful` listener no longer reports a finished restore as failed.** The exception is now reported instead.
- **An empty `--tables=` is now an error.** It used to start a full restore, for example when a shell variable was unset.
- **A tenant's backup is never restored into the default database by mistake.** This affected backups with no recorded connection when the tenant's id in the config is an integer, or is missing.

**Documentation**

- **Restore disk usage is described correctly.** A restore needs roughly the uncompressed size of all the tables being restored, not of one table at a time. ([#52](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/52))

### Upgrade notes

- Backups written before this release keep their old permissions. See "Local Backup Permissions" in the README for a one-line fix.
- If another user on the server reads your local backups (a sync script, for example), set `destination.file_mode` and `destination.directory_mode`, such as `'0640'` and `'0750'`.
- Set `retry_after` on the backup queue connection (`config/queue.php`, 90 seconds by default) above `timeouts.max_runtime` and every per-tenant `timeout`, for example `21900` for the default 6 hours. After a worker is killed, its backup is retried only once its lock expires (`max_runtime` + 5 minutes, or `queue.slot_ttl` if longer).
- Local and SFTP backups marked `Completed` by an earlier version may be incomplete if a worker was killed during the upload. Check unencrypted ones with `gzip -t`.
- Retention now keeps backups per database. If you rename a database or a connection, the old name's last backups stay until you delete them. Backups with no recorded connection (from early versions) count as a separate database.
- If your app's time zone is not UTC, new backup files are named with a different hour, and sometimes a different day folder, than before. Existing backups keep their path.
- SFTP users: earlier versions may have removed the rows of expired backups but left the files on the server. This version can't find those files, so check for old ones and delete them by hand.
- A worker killed during a local or SFTP upload can leave a `.part` file. A retry reuses it. If no retry follows, delete it by hand.
- MySQL restores no longer run in strict SQL mode, the same as loading a dump with the `mysql` client. An invalid value in a hand-edited dump is now a warning, not an error.
- A full PostgreSQL restore now fails if the target has a partition that isn't in the backup. Before, it deleted that partition. The error explains how to proceed.
- To use the new MySQL options with an already published config file, add the two keys to it. See "Stored procedures, functions and events" in the README for the privileges. Without the routines privilege, `mysqldump` skips routines and still succeeds, so check your first backup.
- A MySQL restore needs time to roll back when its worker is stopped. If you use Supervisor, raise `stopwaitsecs` (10 seconds by default) for the workers that run restores. A restore stopped this way now also fires `RestoreFailed` and fails its queue job.
- A restore whose worker was killed is not started again by the queue. Run `backup:restore` again after checking the database.
- Custom encryption drivers: `verifyMagicBytes()` should now throw `BackupVerificationException` for a corrupt object. Other exceptions still fail the backup, but `--clean` won't delete the object.
- Code that builds or calls these classes without the container needs the new arguments: `BackupReconciler::__construct()` and `BackupCleanupJob::handle()` take a `RemoteObjectDeleter`, and `RunBackupJob::handle()` takes a cache repository (`Illuminate\Contracts\Cache\Repository`).

## v1.9.0 (2026-11-02)

This release makes retention cleanup report its failures instead of skipping them silently. There are no new migrations and no changed config defaults. S3 users without `league/flysystem-aws-s3-v3` must install it (see the upgrade notes).

### Fixes

- **Retention cleanup no longer fails silently.** `BackupCleanupJob` swallowed every delete error, so on S3 without `league/flysystem-aws-s3-v3` no expired backup was ever deleted and nothing was logged. Each failed delete is now logged, the row is kept, and the job fires `BackupCleanupFailed` and throws `CleanupFailedException` once all tiers are processed. ([#55](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/55))
- **A delete that returns `false` is no longer treated as success.** With a `'throw' => false` disk, `BackupCleanupJob` deleted the row and left the remote object untracked. `BackupReconciler::cleanupOrphan()` now also returns `false` and logs in this case. ([#55](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/55))
- **The pre-flight check catches a missing S3 adapter.** When `destination.driver` is `s3`, `PreflightChecker` now checks that `default_disk` can be built, so the first backup fails with a `composer require league/flysystem-aws-s3-v3` hint. ([#55](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/55))

### Upgrade notes for v1.9.0

- S3 users: run `composer require league/flysystem-aws-s3-v3 "^3.0"` if it isn't installed. Without it, backups now fail at pre-flight instead of cleanup failing silently. The package lists it under `suggest`.

## v1.8.0 (2026-10-18)

This is a security release for encrypted backups. OpenSSL backups now use a new wire format, so read the upgrade notes before you deploy. There are no new migrations and no changed config defaults.

**Upgrading from v1.7.2:** upgrade every server that restores backups before you take new backups. Versions v1.7.2 and earlier cannot restore OpenSSL backups written by this version. After v2 backups exist, do not roll the package back past v1.8.0.

### Security fixes

- **OpenSSL backups now authenticate the end of the stream (wire format v2).** In v1, `openssl-aes-256-gcm` backups ended with a bare `0x00000000` marker that was not authenticated. A backup cut at a chunk boundary, with the marker appended, decrypted as a shorter but valid backup. New backups use version byte `0x02` and end with an authenticated empty final frame. Every frame also has the header in its AAD, so changing the version byte back to `0x01` makes every chunk fail. Existing v1 backups still restore. ([#49](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/49), [#50](https://github.com/ahmed-nour-dev/laravel-stream-backup/pull/50))
- **Sodium backups can only be ended by the `TAG_FINAL` chunk.** `SodiumDecryptionStream` accepted a zero-length frame as the end of the stream, which allowed the same truncation. The decryptor now rejects frames shorter than the 17-byte secretstream overhead. The Sodium format is unchanged, and existing Sodium backups still restore. ([#50](https://github.com/ahmed-nour-dev/laravel-stream-backup/pull/50))
- **Both decryptors reject bytes after the end of the stream.**

### Fixes

- **A short read in the middle of a frame no longer breaks a valid restore.** If the inner stream returned `''` after the frame length was read (for example `S3DownloadStream` during a network stall), the decryptor lost the length and failed with "ended unexpectedly mid-frame". The frame length is now kept between reads. ([#50](https://github.com/ahmed-nour-dev/laravel-stream-backup/pull/50))

### Upgrade notes for v1.8.0

- This is a one-way format change for OpenSSL. Plan for rolling deploys (some servers still on the old version), package rollbacks, and restoring new backups on older installs. All three fail with `Expected OpenSSL encryption version byte 0x01`.
- v1 OpenSSL backups written before this version can still be truncated at a chunk boundary without detection. Fixing that would break v1 support.
- OpenSSL and Sodium backups now both start with `0x02`, so the post-upload magic byte check can't tell them apart. Restore reads the driver from the backup record, so decryption still uses the right driver.

### Contributors

Thanks to [@albertoarena](https://github.com/albertoarena) (Alberto Arena) for reporting the issue and contributing the fix.

## v1.7.2 (2026-10-13)

This is a bug-fix release for atomic restore on MySQL and MariaDB. There are no new migrations and no changed defaults.

### Fixes

- **Atomic restore no longer fails on foreign keys with numeric names.** MariaDB auto-names unnamed foreign keys `1`, `2` and so on. PHP turned those names into integer array keys, so `detachOutboundForeignKeys()` passed an `int` to `temporaryForeignKeyName()` and threw a `TypeError` under strict types, rolling back every shadow table. The name is now cast back to a string. ([#47](https://github.com/ahmed-nour-dev/laravel-stream-backup/issues/47))

## v1.7.1 (2026-10-11)

This is a bug-fix release for PostgreSQL restore. There are no new migrations and no changed defaults.

### Fixes

- **PostgreSQL restore no longer drops identity columns.** `pg_dump` 16 writes `GENERATED ... AS IDENTITY` as a separate `Type: SEQUENCE` block (`ALTER TABLE ... ADD GENERATED ... AS IDENTITY`), not inside `CREATE TABLE`. The parser kept that block as an unowned sequence, so the identity clause and its `setval` were silently skipped and the column came back as plain `NOT NULL`. The block is now attached to its table and replayed after `CREATE TABLE` and before the data load, for full and `--tables` restores. The inline form is still handled.
- A sequence in the dump that no restored table owns now logs a warning instead of being skipped silently.

## v1.7.0 (2026-10-11)

This release adds restore support for PostgreSQL and SQLite. `backup:restore` now handles every database that backup supports, restoring into a connection of the same engine. Restore is also driver-aware, so a backup that can't be restored fails before anything is downloaded.

**Upgrading from v1.6.0:** there are no new migrations and no changed defaults. MySQL restore behaves as before. Read the [upgrade notes](#upgrade-notes-for-v170) if you restore backups made before v1.6.0 or register custom dump drivers.

### New features

- **PostgreSQL restore.** `backup:restore` restores plain-format `pg_dump` backups (`-F p`) into a PostgreSQL connection, in full or with `--tables`.
  - The whole restore runs in one transaction. PostgreSQL DDL is transactional, so a failure rolls back the drops, new tables and loaded data and leaves the database as it was. There are no shadow tables.
  - `COPY` data is streamed through PDO's `copyFromArray()` (`pgsqlCopyFromArray()` before PHP 8.4) in batches of up to 1,000 rows or 4 MB, so memory stays bounded. Piping to `psql` was rejected because it uses a second connection that can't join the transaction.
  - The restore runs in three stages across all tables: tables and data, then primary and unique keys, indexes and triggers, then foreign keys. No dependency ordering is needed and cyclic foreign keys work.
  - Sequences (including identity columns, with `setval`), defaults, table and column comments, and tables in non-`public` schemas are restored. Name a non-`public` table `schema.table` in `--tables`.
  - Functions, types, views, extensions, ownership and privileges (`OWNER TO`, `GRANT`, `REVOKE`) are not restored, and neither are sequences that no table owns. Tables are dropped without `CASCADE`, so a view that depends on a restored table aborts the restore.
- **SQLite restore.** `backup:restore` restores `sqlite3 .dump` backups into a SQLite connection, in full or with `--tables`.
  - Both modes drop and recreate the dumped tables inside one transaction, so a failure leaves the database file as it was. Tables that aren't in the dump, including this package's own tables when they share the file, are left alone.
  - Indexes, triggers, views and `AUTOINCREMENT` sequence values are restored. Virtual tables are not.
  - Foreign-key enforcement is switched off for the restore and put back afterwards. If it was on, the restored data is checked with `PRAGMA foreign_key_check` before commit, and a restore that would break a foreign key rolls back.
  - The original proposal was to build a new database file and swap it in for full restores. The in-place transaction was chosen instead because a swap loses writes made during the restore, leaves open connections on the old file, and discards tables that aren't in the dump. The trade-off is that SQLite's write lock is held for the whole restore.
- **Restore drivers.** A new `RestoreDriver` contract pairs a dump parser with a restorer. `RestoreDriverFactory` resolves it from the backup's recorded `dump_driver` and has an `extend()` hook like `DumperFactory`, so other packages can register restore support for further engines.
- **Foreign-key boundary guard for every engine.** A restore that has a foreign key crossing the restore set (a restored table referenced by, or referencing, a table that isn't restored) is refused before anything is changed. PostgreSQL and SQLite apply this to full restores too, since dropping a table that another table still references would otherwise fail or break that table.

### Changes

- **Unsupported or mismatched restores fail before the download.** `RestorePipeline::run()` raises `RestoreFailedException` up front when the backup's `dump_driver` has no restore driver, or doesn't match the target connection's driver. Previously the check ran after the backup had been downloaded, decrypted, decompressed and parsed. Cross-engine restore (for example a MySQL backup into PostgreSQL) is rejected this way.
- `restore.skip_on_error`, `restore.atomic_restore` and `restore.strip_definers` apply to MySQL only. PostgreSQL and SQLite restores always fail fast and roll back, because a failed statement aborts the transaction.

### Fixes

- A MySQL backup is no longer rejected by the new driver check. `backups.dump_driver` holds the dump tool's name (`mysqldump`, `pg_dump`, `sqlite3`), and the check keys on exactly that. This was caught before release.

### Documentation

- The README support matrix, the Restore section (with PostgreSQL and SQLite restore notes), the `backup:restore` description and the config comments now describe restore for all three engines. The Roadmap lists what is not planned: cross-engine restore and `pg_dump` custom or directory formats (`-F c`, `-F d`).

### Testing and CI

- PostgreSQL restore runs against the existing `postgres:16` service in the Integration job: full restore, replacing tables, rollback on failure, the foreign-key guard, selective restore and a real `pg_dump` round trip.
- SQLite restore runs through the full `RestorePipeline` against a real file-backed database in the default test suite, including gzip and AES-256-GCM encryption, and round-trips the real `sqlite3 .dump` in the Integration job.
- A new performance test restores 20,000 and 400,000 rows under the same 24 MB memory ceiling.

### Upgrade notes for v1.7.0

- **Backups made before v1.6.0** have no recorded `dump_driver`. They are treated as `mysqldump`, which is correct because only MySQL backups could be restored then. Restoring one into a PostgreSQL or SQLite connection fails before the download.
- **Custom dump drivers** keep working for backup. To restore their output, register a `RestoreDriver` with `RestoreDriverFactory::extend()` under the name your dumper records in `backups.dump_driver`. Without one, restoring those backups fails early with a clear error instead of after the download.
- **PostgreSQL restores** need `ext-pdo_pgsql`. SQLite restores need `ext-pdo_sqlite`.

## v1.6.0 (2026-10-11)

This release makes backups and restores more reliable and safer to operate. It adds timeout safeguards, retry-aware backup tracking, crash recovery, and optional end-to-end checksum verification. It also fixes several restore correctness bugs and tightens a few defaults.

**Upgrading from v1.5.0:** this release has 3 new migrations and 3 changed defaults. Read [Upgrade notes](#upgrade-notes) first.

### Breaking changes / changed defaults

- **Restore now fails fast on SQL errors.** `restore.skip_on_error` defaults to `false` (was `true`). A failing statement now fails the restore instead of logging a warning and carrying on. To keep the old best-effort behavior, set `STREAM_BACKUP_RESTORE_SKIP_ON_ERROR=true`. Best-effort restores finish as the new `CompletedWithWarnings` status, and the number of skipped statements is saved on the restore record.
- **SFTP permissions are least-privilege by default.** The old `visibility: public` mapped to file mode `0700`, which didn't match its name. `visibility` and `directory_visibility` now default to `private` and follow standard semantics:

  | Setting | Files | Directories |
  |---|---|---|
  | `private` (new default) | `0600` | `0700` |
  | `public` | `0644` | `0755` |

  Explicit `file_mode` / `directory_mode` options (e.g. `0640` / `0750`) override both. If you set `visibility => 'public'` explicitly, your files go from `0700` to `0644`, so they become group- and world-readable. Check this before upgrading.
- **Backups now have default time limits.** `timeouts.max_runtime` defaults to 6 hours and `timeouts.idle_timeout` to 15 minutes. A backup that runs longer, or whose pipeline stalls, now fails with status `TimedOut`. Raise `STREAM_BACKUP_MAX_RUNTIME`, or set a per-connection `timeout`, if you have legitimately longer dumps.
- **`backup_attempts` is excluded from restores.** It's added to the default `restore.exclude_tables` next to `backups` and `restores`.

### New features

- **Timeout safeguards.** `timeouts.max_runtime` is a hard ceiling on total backup time. `timeouts.idle_timeout` catches a stalled pipeline even while the worker is alive. Each connection can override the ceiling with `timeout`. A timeout runs the normal cleanup: it aborts the multipart upload and terminates the dump and compressor processes.
- **Attempts are tracked separately from backups.** A backup retried by the queue no longer creates a new `backups` row per attempt. Each logical backup has one row, and every execution is recorded in the new `backup_attempts` table (attempt number, status, timing, failure reason, multipart cleanup state).
- **Crash recovery and reconciliation.** If a worker dies after a successful upload but before the database row is marked `Completed`, the new `BackupReconciler` can finalize the backup safely. It flags suspected orphans but never deletes anything automatically. It runs as a scheduled job (configurable under `schedule.reconcile`) and as a command: `backup:reconcile [--grace] [--clean] [--queue]`.
- **Optional full remote checksum verification.** Set `full_checksum_verification` to compare the remote object against the SHA-256 recorded during upload. For S3 this uses the server-side full-object checksum when the provider returns one. For SFTP, local disk, or S3 without one, it streams the object back and hashes it in bounded memory. A mismatch fails the backup. It's off by default.
- **Delimiter-aware MySQL restore.** Stored procedures, functions, triggers, and events (`DELIMITER $$ … DELIMITER ;` blocks) are now restored correctly instead of being split into invalid fragments. Semicolons inside quoted strings and comments no longer end a statement early.

### Fixes

**Backup**
- SIGTERM is honored promptly (about 200 ms) instead of after the backup finishes naturally. It aborts the multipart upload and terminates child processes.
- A retry reuses the original remote object key, so a crashed attempt no longer leaves an orphaned object. A duplicate or late delivery of an already-completed backup does nothing and can't overwrite a valid object.
- MySQL credential files are deleted as soon as each dump process exits, not at worker shutdown. Long-lived queue workers no longer accumulate stale credential files.

**Restore**
- Decompressed SQL is streamed straight into the parser. The full decompressed dump is no longer buffered to local disk or memory first.
- A table that is new in the backup and has a foreign key to an existing table is now restored in the right order. Foreign key edges are read from the dump's own `CREATE TABLE` statements.
- Selective restores fail early, before any destructive work, if a requested table has a foreign key relationship that crosses the restore boundary. Full restores are unaffected.
- MySQL error 1826 (duplicate foreign key constraint name) no longer occurs when restoring tables with named foreign keys. Constraint names on shadow tables are temporarily renamed and restored on rollback.

**Encryption**
- An encrypted stream cut off after its last full frame (missing only the terminator) is now rejected with `InvalidBackupException`. Before, it decrypted as a successful, complete restore. This covers both the OpenSSL and Sodium drivers.

### Documentation

- Restore is **MySQL only** today. The README now splits the supported-databases table into Backup and Restore columns, and adds a Roadmap section for PostgreSQL and SQLite restore.
- Corrected the "zero local disk usage" claims. Part and table buffers spill to disk past 2 MB. The real guarantee is that no database-sized temporary file is created. A new "Temporary Disk Usage" section lists the thresholds, including that SFTP restores spool the whole remote file.
- New README sections: SFTP file and directory permissions, and idempotent completion and reconciliation.

### Testing and CI

- New integration suite and CI job against real PostgreSQL, MinIO (S3-compatible), and SFTP services.
- MySQL-gated tests now run in CI against a real `mysql:8.0` service. They used to skip silently, which hid the 1826 bug above.
- New large-stream memory and throughput regression suite, plus large-scale restore tests (compressed, encrypted, many-table, selective, corrupted, wrong key, truncated).

### Upgrade notes

1. Update and run the new migrations. There are 3: `backups.attempt_group_id`, the `backup_attempts` table, and `restores.skipped_statements`.
   ```bash
   composer update ahmednour/laravel-stream-backup
   php artisan migrate
   ```
   Migrations load automatically from the package.
2. If you publish the config, merge the new keys: `timeouts`, `schedule.reconcile`, `full_checksum_verification`, and SFTP `file_mode` / `directory_mode`.
3. Review the three changed defaults above: `skip_on_error`, SFTP permissions, and timeouts.
4. Make sure a queue worker and the Laravel scheduler are running so the reconcile job can run.

**Full changelog:** https://github.com/ahmed-nour-dev/laravel-stream-backup/compare/v1.5.0...v1.6.0
