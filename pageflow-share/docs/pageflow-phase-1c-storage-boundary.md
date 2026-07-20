# PageFlow Phase 1C Public/Private Storage Boundary

**Date:** 2026-07-17

**Status:** Acceptance tests passed

**Database schema/record changes:** None

## Outcome

`public/` is now the only supported web document root. All application source,
configuration, databases, SQL, documentation, tests, logs, backups, and future
private media storage remain outside it. Existing PHP route names are preserved by
thin public entry points, and the documented local command is:

```bash
php -S 127.0.0.1:8000 -t public
```

The application now uses the private database at
`/home/shezad/PageFlow-data/nn_library.sqlite`. The former repository database is
retained unchanged at its original path with mode `0444` for an observation
period. It was not deleted, replaced, migrated, or restored over.

## Directory boundary

The implemented layout is:

```text
public/                 only served directory
  *.php                 thin compatibility entry points
  assets/               existing public static images
app/                    private route/configuration helpers
config/                 committed example plus ignored machine-local settings
includes/               private PDO and production error handling
db/                     retained observation databases and SQL; never served
tests/                  CLI and localhost acceptance tests
docs/                   audit/recovery documentation; never served
*.php                   private legacy route implementations
```

`app/public_entry.php` allow-lists all 34 compatibility routes, changes the
filesystem working directory to `public/` for legacy asset behavior, and requires
the implementation from outside the document root. `public/index.php` permits
only `/` and `/index.php`; this prevents PHP's development-server fallback from
turning unknown private-looking paths into a `200` landing-page response.

No symlink, dotfile, PHP asset, database, SQL file, environment file, log, backup,
private directory, text document, or presentation exists under `public/`.

## Existing public assets

The existing runtime image directories were moved without content changes:

- `Author/`
- `Covers/`
- `about/`
- `profiles/`

There are 524 public runtime files totalling 198,433,168 bytes. Their aggregate
before/after content manifest is:

```text
3cfae5f874c78eff632c38ab013fd2e5fc7bcc61e92ef6d61adf8bbafd971e0a
```

Screenshots, presentation material, the video-link text file, and metadata remain
outside `public/`. No existing media reference or file was deleted. These
pre-existing missing references were not fabricated during the boundary change:

- `assets/style.css`
- `assets/logo.png`
- `assets/default-profile.png`
- `assets/default-book.png`
- `assets/index/222.jpeg`
- `assets/Covers/default.jpg`

New user-controlled originals remain disabled. The private future-media directory
is `/home/shezad/PageFlow-data/uploads`; Phase 3 supplies the safe media service.

## Private configuration and runtime paths

`config/pageflow.example.php` is committed and contains only placeholder paths.
The machine-local `config/pageflow.local.php` is ignored by Git, has mode `0600`,
and selects:

| Setting | Private path |
|---|---|
| SQLite database | `/home/shezad/PageFlow-data/nn_library.sqlite` |
| Production error log | `/home/shezad/PageFlow-data/logs/pageflow-error.log` |
| Future media root | `/home/shezad/PageFlow-data/uploads` |

The data root, log directory, and future-media directory each have mode `0700`.
The database and generated log have mode `0600`.

`app/config.php` and `includes/db_connect.php` require an absolute, canonical,
regular, non-symlink database outside the repository. Missing or invalid
configuration fails with the generic production error boundary. PDO is never
given a missing path and therefore cannot silently create an empty database.
`PAGEFLOW_DB_PATH`, `PAGEFLOW_LOG_PATH`, and `PAGEFLOW_CONFIG_PATH` remain explicit
process-local overrides for isolated testing and deployment.

Detailed application diagnostics are accepted only by a configured regular log
file in a canonical private directory outside the repository. If that sink cannot
be secured, diagnostic details are discarded and only a generic request-ID record
is sent to standard error.

## SQLite-aware cutover

Before the copy:

- `sqlite3`, `lsof`, and `realpath` were present;
- the source was a regular non-symlink file at its exact canonical path;
- no process had the source open;
- no WAL, SHM, or journal sidecar existed; and
- the source matched the approved Phase 1A SHA-256.

The destination was created with SQLite's `.backup` mechanism, never `cp`, under
a new mode-`0700` directory. No existing target was overwritten.

### Physical identifiers

| Role | Path | Mode | Size | File SHA-256 |
|---|---|---:|---:|---|
| Retained observation copy | `/home/shezad/Documents/novel-nest/db/nn_library.sqlite` | `0444` | 233,472 | `21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d` |
| Accepted Phase 1A backup | `/home/shezad/PageFlow-backups/nn_library-20260717T061303Z.sqlite` | `0600` | 233,472 | `5440b81b02947303abf341a3612f76094df06aa0e1557fd212091f7c8fc5ea8e` |
| Private active copy | `/home/shezad/PageFlow-data/nn_library.sqlite` | `0600` | 233,472 | `5440b81b02947303abf341a3612f76094df06aa0e1557fd212091f7c8fc5ea8e` |

Physical SHA equality was not used as the logical acceptance criterion. The
retained source kept its approved physical SHA after backup, cutover, server
startup, and verification. The private active copy also kept its post-backup SHA
during the exact-command smoke test.

### Logical manifest

The read-only verifier opens each database with `SQLITE3_OPEN_READONLY`, hashes
ordered schema metadata, records row counts, and hashes a type-preserving,
order-independent serialization of every row in every application table.

All three copies match on:

| Check | Result |
|---|---|
| SQLite library version | `3.46.1` |
| `PRAGMA integrity_check` | `ok` |
| `PRAGMA user_version` | `0` |
| Schema objects | 17 |
| Schema fingerprint SHA-256 | `e2b3addb86d223da1d093fc6e82b187af9d2c0c045f39c4c1dcbc274773e6276` |
| Application tables | 16 |
| Aggregate logical manifest SHA-256 | `7bc8e453e9f1b846536d31a240c3a22621667d11f7203a44f30278f2aac5ba3a` |
| Foreign-key violations | 132 pre-existing rows |
| Foreign-key manifest SHA-256 | `8d23f5833b8c8270de4a3187865d48ff828786c45138ff8d6f9e2d09f498fe3a` |

The foreign-key violations are the pre-existing `amounts.user_id -> users.id`
violations documented in Phase 1A. This phase neither enables global foreign-key
enforcement nor changes those rows. The Phase 1C foreign-key hash uses a different
canonical serialization from the Phase 1A CLI manifest; equality was established
by comparing all three copies with the same Phase 1C verifier.

### Per-table logical fingerprints

| Table | Rows | Logical content SHA-256 |
|---|---:|---|
| `admins` | 0 | `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` |
| `amounts` | 134 | `b9eed6eb154db857092f4e4936ae99078239aa45eb44ab58f416c6bc46a7b1d6` |
| `attendance` | 0 | `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` |
| `authors` | 60 | `b5bec5ac4a35b70dc4bd5d8c9e2882a9297e00b43b21fe0cd181fd88cafce9d6` |
| `book_branches` | 67 | `d65b5d54ef797acef03d21e78afb983999ab2b33aca5c64e4cc7e46d83862a52` |
| `books` | 1,001 | `523ed9bfbd1fa5f76740fefb0792aad930ad7b9ca4db2b90c99b51f64b3da123` |
| `branch_entries` | 4 | `bece331abe4a9cec0e05ba1424b9ceac2df911dbb563289ae9ed98a1275e8e84` |
| `branches` | 22 | `209ae61336cefbf4907cb7ba8b81872055c1266bd3dc919d6d44c19cf92c1d67` |
| `buy` | 0 | `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` |
| `cart` | 0 | `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` |
| `lend` | 12 | `2d8490de9030e2db98f013b61aae4769d69b989155c762b244b1cb4e4ee6b73b` |
| `messages` | 5 | `b426ddb7b5c81037f2d2ca88b38f71eaf165fbadf579263090ab69671179d5a7` |
| `news` | 3 | `2b31335997243ad74ca450bd56a4c814a93e6ae4611e8d42b4979c700209fa34` |
| `news_comments` | 30 | `5923761793c2a9de8aede901c3bc55d52afb26d878802a785fea5a606ceba103` |
| `news_reacts` | 15 | `5f210c6db3eafdaf223089ce1311b1801387aa2f50a4fc92bda93148db4a1e51` |
| `users` | 6 | `381c692b3bfdd11772a947091a46dd13170b09c9776d963095d3dc21a93bb75b` |

No sidecar remained beside the observation, recovery, or private active copy.
The inactive SQLite files remain at their original paths and were not modified or
deleted.

## Direct-file HTTP verification

The final localhost suite requested each of the following and received `404` with
no private file marker or bytes in the response:

- `/db/nn_library.sqlite`
- `/private-probe.sqlite3`
- `/db.sqlite`
- `/db/schema.sql`
- `/.env`
- `/.git/config`
- `/backups/nn_library.backup`
- `/logs/pageflow-error.log`
- `/config/pageflow.local.php`
- `/config/pageflow.example.php`
- `/uploads/private-original.jpg`
- `/storage/logs/pageflow-error.log`
- `/.DS_Store`
- `/assets/.DS_Store`
- `/app/public_entry.php`
- `/includes/db_connect.php`
- `/tests/phase1c_http.php`
- `/docs/pageflow-phase-1c-storage-boundary.md`

The denial check rejects responses containing the SQLite header, PHP opening tag,
SQL schema marker, configuration marker, request-handler source marker, repository
path, or configured test-database path.

## Compatibility route matrix

The final suite exercised every public wrapper exactly once under its intended
anonymous, ordinary-user, or administrator context.

| Context | Route | HTTP | Classification |
|---|---|---:|---|
| Anonymous | `about.php` | 200 | Served |
| Anonymous | `admin_password.php` | 410 | Intentionally quarantined |
| Anonymous | `authors.php` | 200 | Served |
| Anonymous | `book.php` | 302 | Redirected to `books.php` |
| Anonymous | `books.php` | 200 | Served |
| Anonymous | `contact.php` | 200 | Served |
| Anonymous | `delete_news.php` | 200 | Served empty legacy placeholder |
| Anonymous | `forgot_password.php` | 503 | Temporarily unavailable |
| Anonymous | `index.php` | 200 | Served |
| Anonymous | `languages.php` | 200 | Served empty legacy placeholder |
| Anonymous | `login.php` | 200 | Served |
| Anonymous | `news.php` | 200 | Served |
| Anonymous | `receipt.php` | 200 | Served missing-ID validation response |
| Anonymous | `register.php` | 200 | Served |
| User | `profile.php` | 200 | Served |
| User | `profile_update.php` | 200 | Served |
| User | `statement.php` | 200 | Served |
| User | `update_profile.php` | 200 | Served legacy route |
| User | `logout.php` | 302 | Redirected to `index.php` |
| Administrator | `admin.php` | 200 | Served |
| Administrator | `admin_attendence.php` | 200 | Served legacy route |
| Administrator | `admin_authors.php` | 200 | Served |
| Administrator | `admin_books.php` | 200 | Served |
| Administrator | `admin_branches.php` | 200 | Served |
| Administrator | `admin_list.php` | 200 | Served |
| Administrator | `admin_messages.php` | 200 | Served |
| Administrator | `admin_news.php` | 200 | Served |
| Administrator | `admin_news_edit.php` | 200 | Served missing-ID validation response |
| Administrator | `delete_user.php` | 302 | Redirected to `users.php?msg=invalid` |
| Administrator | `edit_author.php` | 200 | Served missing-ID validation response |
| Administrator | `lend.php` | 200 | Served |
| Administrator | `sales.php` | 200 | Served |
| Administrator | `update_user.php` | 200 | Served missing-ID validation response |
| Administrator | `users.php` | 200 | Served |

Every response was checked for warning, fatal, stack, repository-path, and
test-database-path disclosure.

## Acceptance evidence

### Static and database boundary suite

```bash
php tests/phase1c_static.php
```

Result: **94 assertions passed**. This covers wrapper parity, public-tree content,
configuration fail-closed behavior, private permissions, observation checksum,
three-way logical SQLite equivalence, no sidecars, no repository DB fallback, and
the documented local server command.

### Exact startup command

The application started successfully with exactly:

```bash
php -S 127.0.0.1:8000 -t public
```

`GET /` returned `200`; `GET /db/nn_library.sqlite` returned the controlled plain
`404`; the observation and private active database SHA-256 values remained
unchanged; and the private log was mode `0600` with zero bytes.

The first smoke attempt discovered PHP's unknown-path fallback returning the
landing page with `200`. The index guard was added, and the complete gate was
rerun successfully. No private bytes were exposed during the failed status check.

### HTTP and role compatibility suite

The retained acceptance fixture is:

```text
/home/shezad/PageFlow-backups/phase1c-acceptance-20260717T071524Z/
```

It has mode `0700`; its backup-derived `app.sqlite`, test sessions, and log have
mode `0600`. The fixture is not a recovery backup or active database and was not
deleted automatically.

```bash
PAGEFLOW_BASE_URL=http://127.0.0.1:8000 \
PAGEFLOW_TEST_DB=/home/shezad/PageFlow-backups/phase1c-acceptance-20260717T071524Z/app.sqlite \
PAGEFLOW_TEST_LOG=/home/shezad/PageFlow-backups/phase1c-acceptance-20260717T071524Z/pageflow-error.log \
PAGEFLOW_USER_SESSION_ID=pfonecuseralphaabcdefxyzuvwmnopqr \
PAGEFLOW_ADMIN_SESSION_ID=pfonecadminalphaabcdefxyzuvwmnopq \
php tests/phase1c_http.php
```

Final result: **154 assertions passed**. The test database had the same physical
SHA-256 before and after the route sweep and retained aggregate logical fingerprint
`7bc8e453e9f1b846536d31a240c3a22621667d11f7203a44f30278f2aac5ba3a`.

The first route sweep logged one PHP 8.5 null-escaping deprecation in
`admin_messages.php`. The value is now normalized to an empty string. The complete
suite was rerun; it added no private log entry. The original private test log is
retained as audit evidence rather than deleted.

## Rollback

No database restore is required or permitted for this phase.

If the boundary must be rolled back during the observation period:

1. Stop the local server and verify no process has either database open.
2. Keep the private active database, logs, media directory, Phase 1A backup, test
   fixture, and read-only repository observation copy. Do not delete or overwrite
   any of them.
3. Revert only the Phase 1C source commit to the accepted Phase 1B commit.
4. Keep the application unserved while in the Phase 1B layout; serving the
   repository root would expose private files.
5. Only if the Phase 1B PDO path must be reactivated, restore the observation
   file's former `0664` mode as a separate, explicit, reversible permission change.
6. Verify its approved SHA-256 and logical manifest before any approved restart.

For forward recovery, restore a verified backup into a new private candidate
filename through SQLite's backup mechanism, compare it with the intended recovery
manifest, and change only the ignored local configuration after approval. Never
restore over the private active or repository observation file.

## Deferred security work

The public/private boundary does not make the legacy application safe for public
exposure. Phase 2 must centralize sessions, reload current account state, add CSRF,
make logout and every mutation POST-only, remove destructive GET behavior, and fix
receipt ownership. Phase 3 must restore secure registration validation,
administrator provisioning, token recovery, abuse controls, and safe media.

Until those phases pass, continue binding development only to `127.0.0.1`.
