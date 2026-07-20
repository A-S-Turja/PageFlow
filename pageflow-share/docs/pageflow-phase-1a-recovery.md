# PageFlow Phase 1A Recovery Baseline

**Baseline date:** 2026-07-17
**Status:** Backup and restore drill accepted
**Scope:** Recovery point, database manifest, and local Git initialization only

## Recovery guarantees

- The active SQLite database was not restored over, migrated, edited, or replaced.
- The backup was created with SQLite's backup API while no process had the active database open.
- The backup was restored through the same API to a separate private filename.
- The active, backup, and restored copies have matching logical schema, row counts, foreign-key results, `user_version`, and content fingerprints.
- All inactive SQLite files remain in their original repository locations and were neither modified nor deleted.
- Database files, backups, environment files, logs, sessions, caches, uploads, and credentials are excluded from Git.

## Git baseline

The pre-existing `.git` path was inspected before initialization. It was an empty directory owned by `shezad:shezad` with mode `0555`. It contained no `HEAD`, configuration, index, refs, object database, packed refs, or other recoverable Git metadata. Git 2.53.0 reported that the workspace was not a repository.

The approved preservation command later reported that the source `.git` directory was already absent when `mv` ran. The approved destination directory exists, but it does not contain the former `.git` directory. This is recorded exactly as observed: **the original directory was not physically preserved**. Because the inspected directory was empty and contained no recoverable Git metadata, no recoverable repository history is known to have been lost.

A new local repository was initialized on branch `main`. No remote was configured. Before the security-containment baseline, no file was staged or committed.

## Active database manifest

| Property | Value |
|---|---|
| Application reference | `includes/db_connect.php` |
| Canonical path | `/home/shezad/Documents/novel-nest/db/nn_library.sqlite` |
| File type | Regular file; not a symbolic link |
| Owner | `shezad:shezad` |
| Mode | `0664` |
| Size | 233,472 bytes |
| SQLite version | 3.46.1 |
| SHA-256 | `21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d` |
| Schema fingerprint SHA-256 | `6b96b156e72eb8b4b36768a64fb35ff02e19694d98400db710df2a725515fd65` |
| Logical database SHA3-256 | `a0c6edfca25e709669f478731043373a04081633348357942d33ca4c573d8bb1` |
| `PRAGMA integrity_check` | `ok` |
| `PRAGMA user_version` | `0` |
| `PRAGMA foreign_keys` | `0` |
| `PRAGMA foreign_key_check` | 132 violations; all `amounts.user_id -> users.id`, FK ID 0 |
| Foreign-key manifest SHA-256 | `fd0c8e3c7e0f4cffe6adcf77317cbb071d010dbfb980af3d83e15d96b54b4562` |

The schema fingerprint hashes non-internal `sqlite_schema` rows ordered by type, name, and table name, encoded with hexadecimal identifiers and SQL. The logical fingerprint is SQLite CLI `.sha3sum --sha3-256 --schema`; per-table fingerprints were also compared.

### Aggregate row-count manifest

| Table | Rows | Table | Rows |
|---|---:|---|---:|
| `admins` | 0 | `amounts` | 134 |
| `attendance` | 0 | `authors` | 60 |
| `book_branches` | 67 | `books` | 1,001 |
| `branch_entries` | 4 | `branches` | 22 |
| `buy` | 0 | `cart` | 0 |
| `lend` | 12 | `messages` | 5 |
| `news` | 3 | `news_comments` | 30 |
| `news_reacts` | 15 | `users` | 6 |

## Verified backup and restore drill

The directory `/home/shezad/PageFlow-backups` and the restore-drill directory both have mode `0700` and are owned by `shezad:shezad`.

| Copy | Path | Mode | Size | File SHA-256 |
|---|---|---:|---:|---|
| Verified backup | `/home/shezad/PageFlow-backups/nn_library-20260717T061303Z.sqlite` | `0600` | 233,472 bytes | `5440b81b02947303abf341a3612f76094df06aa0e1557fd212091f7c8fc5ea8e` |
| Restore drill | `/home/shezad/PageFlow-backups/restore-drill-20260717T061303Z/nn_library-restored.sqlite` | `0600` | 233,472 bytes | `5440b81b02947303abf341a3612f76094df06aa0e1557fd212091f7c8fc5ea8e` |

Different physical SHA-256 values between an active SQLite file and an API-created backup are acceptable. Recovery acceptance depends on logical equivalence. Both generated copies matched the active database on:

- `PRAGMA integrity_check=ok`;
- all 16 aggregate row counts;
- all 16 per-table logical SHA3-256 fingerprints;
- schema fingerprint;
- whole logical database fingerprint;
- the 132-row foreign-key manifest; and
- `user_version=0`.

The active file retained its original SHA-256 after the drill, and no SQLite sidecar remained.

## Inactive SQLite files

These files are intentionally untracked and remain untouched pending provenance decisions:

- `db/your_db_file.sqlite`
- `your_db_file.sqlite`
- `db.sqlite`

They are not recovery substitutes for the authoritative database.

## Recovery procedure

Recovery is an operator-controlled operation. Never restore over the active database without explicit approval.

1. Stop every application process and verify that `lsof` reports no holder of the database.
2. Confirm the selected backup is a regular, non-symlink file with mode `0600` in a private `0700` directory.
3. Record its file SHA-256 as an identifier; do not use physical SHA equality as the logical acceptance criterion.
4. Use SQLite's backup API to restore into a **new candidate filename**, never the active filename.
5. On the candidate, run `integrity_check`, `foreign_key_check`, `user_version`, schema fingerprint, row counts, and per-table/whole-database logical fingerprints.
6. Compare those results with this manifest and the intended recovery point.
7. Preserve the current active database separately before any approved cutover.
8. Change application configuration only after the candidate passes and an owner approves the cutover.
9. Keep both the former active file and the verified backup throughout an observation period.

If verification fails, do not retry against the active filename. Keep the failed candidate isolated for diagnosis and select another verified recovery point.

## Rollback

Phase 1A made no application or database change to roll back. Git initialization can be set aside without deleting it, but the former empty `.git` directory cannot be restored physically because it was not found at move time. Database rollback is unnecessary: the active database was never replaced.
