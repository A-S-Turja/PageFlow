# PageFlow Phase 1B Emergency Security Containment

**Date:** 2026-07-17
**Status:** Acceptance tests passed
**Database changes:** None

## Outcome

Phase 1B removes or disables the immediately exploitable legacy paths without changing the SQLite schema or any active record. Public administrator creation and password replacement are no longer possible, new user-controlled media is refused, normal requests no longer seed records, production errors are generic and privately correlated, and the news/index runtime failures are repaired.

The permanent administrator invitation, token recovery, and safe media services are intentionally deferred to Phase 3.

## Private historical source snapshot

Before changing the source-visible administrator gates, a private historical source archive was created outside Git:

| Property | Value |
|---|---|
| Path | `/home/shezad/PageFlow-backups/source-pre-containment-20260717.tar.gz` |
| Owner | `shezad:shezad` |
| Mode | `0600` |
| Size | 223,316,143 bytes |
| SHA-256 | `23b549bfc7b9f4ac20f08cc57302224b5ef096ac9d458d63e1e543a8d8ad1f78` |
| Archive entries | 616 |

GNU tar returned `.: file changed as we read it`, so the result was treated as unverified until independent checks completed. `gzip -t` passed, the archive could be fully listed, all required historical PHP files were present, and the forbidden-entry count was zero. The archive excludes `.git`, SQLite/database files and sidecars, environment files, logs, sessions, caches, backups, and upload directories.

The archive intentionally contains the original unsafe source. It must remain private and must never be published, staged, or committed.

## Changes made

### Public registration and administrator provisioning

- `register.php` fixes every public registration to the ordinary `user` role, ignoring client role-manipulation fields.
- Administrator controls and the source-visible shared gate were removed from the route and interface.
- `admin_password.php` remains as a compatibility endpoint but has no session or database access and always returns `410 Gone` with a generic unavailable message.
- No permanent invitation/bootstrap workflow was added; that is a Phase 3 responsibility.

### Password recovery

- `forgot_password.php` has no database connection, lookup, identifier reflection, password hashing, or update path.
- GET and every legacy POST action return the same generic `503 Service Unavailable` page.
- No response reveals whether an email, phone number, ID, or account exists.

### Media containment

- File controls and multipart form encoding were removed from registration, profile, and book forms.
- All `move_uploaded_file()` paths were removed.
- Crafted multipart attempts are detected before route writes; malformed file structures and every upload error other than `UPLOAD_ERR_NO_FILE` count as an attempt.
- Client-supplied profile, user, author, and book media URLs/paths are rejected.
- Existing database media references and every existing file remain untouched.
- Text-only profile/user/author edits remain available and preserve the existing media value.
- New users and authors continue to receive existing local generated defaults. Coverless book creation remains available.

Affected compatibility routes include `profile.php`, `profile_update.php`, `update_profile.php`, `update_user.php`, `admin_books.php`, `admin_authors.php`, and `edit_author.php`.

### Passive database connection

- `includes/db_connect.php` now only validates and opens an existing regular SQLite file.
- The default remains `db/nn_library.sqlite` during Phase 1B.
- `PAGEFLOW_DB_PATH` may explicitly select a non-symlink existing database for isolated local tests.
- A missing path fails safely; PDO is never allowed to create a silent empty database.
- All request-time author and 1,000-book fixture generation was removed.
- No fixture CLI was retained or executed.

### Production error handling

`includes/error_handler.php` now provides:

- a random per-request identifier and `X-Request-ID` response header;
- generic production `500` text with no local path, SQL, exception, or stack output;
- structured private logs in ignored `storage/logs/` with directory mode `0700` and log mode `0600`;
- buffered fatal/exception responses to avoid leaking a partially rendered page; and
- detailed local output only when `PAGEFLOW_ENV=development` and `PAGEFLOW_DEBUG=1` are both explicitly set on CLI/localhost.

The repository `storage/` location is outside the future `public/` document root. Phase 1C moves runtime data to the approved external private boundary.

### Runtime compatibility

- `news.php` checks for `mb_strimwidth()` and uses a core PCRE UTF-8 fallback when `mbstring` is unavailable.
- Escaping substitutes invalid UTF-8 instead of failing.
- `index.php` no longer executes PHP that was visually hidden inside an HTML comment.
- The database include performs no write when the catalogue is empty.

## Temporarily unavailable functionality

| Function | Current compatibility behavior | Permanent destination |
|---|---|---|
| Public administrator creation | Removed from registration | Phase 3 invitation or local CLI bootstrap |
| Legacy administrator gate route | `410 Gone`, static response | Phase 3 provisioning |
| Password recovery | `503 Service Unavailable`, generic response | Phase 3 token recovery |
| Registration/profile image upload | Input removed; crafted input rejected | Phase 3 safe media service |
| Book-cover upload | Input removed; crafted input rejected | Phase 3 safe media service |
| User/profile/author remote media URL | Input removed; crafted value rejected | Phase 3 media reconciliation |

Existing media continues to render from its current reference. No image was moved, rewritten, quarantined, or deleted.

## Acceptance tests

### Static and error-boundary suite

Command:

```bash
php tests/phase1b_static.php
```

Result: **32 assertions passed**. The suite verifies:

- no file-moving upload call, multipart form, or file input remains;
- public registration is fixed to `user` and has no administrator gate field/insert;
- administrator and recovery compatibility routes have no database write path;
- the connection include has no write SQL or fixture;
- configured database paths fail closed;
- production error output contains a request ID but no injected exception text, SQL marker, or private path;
- no route directly renders an exception message;
- value-free structural checks prove public registration has no administrator
  provisioning path, public gate input/comparison, or role-influence path; and
- index/news compatibility fallbacks are present.

### HTTP and disposable-database suite

`tests/phase1b_http.php` was run against a private backup-derived test database at:

```text
/home/shezad/PageFlow-backups/phase1b-acceptance-20260717T064313Z/app.sqlite
```

The test fixture is mode `0600` under a mode `0700` directory. It is not a recovery backup and is intentionally mutated by the tests; it is retained because no database is deleted automatically.

Result: **35 assertions passed**. The suite proved:

- public GET routes returned their expected status;
- `index.php` and `news.php` contained no warning/fatal/path output;
- the initial GET sweep changed neither the disposable database SHA-256 nor any table row count and added no error-log entry;
- malicious role fields produced only a `user`, with the administrator count unchanged;
- the legacy reset POST left the selected password hash unchanged;
- recovery GET/POST responses were identical and reflected no identifier;
- administrator compatibility GET/POST both returned `410` with identical content;
- crafted executable multipart and remote-media registration inputs created no account;
- after explicitly emptying `books` and `book_branches` in the disposable test database, a request seeded neither books nor authors.

The empty-catalog deletion occurred only in the explicitly labelled disposable fixture, never in an active, backup, restored, or inactive repository database.

### Syntax and active-database checks

- All 38 current PHP files, including tests, pass `php -l`.
- Active `PRAGMA integrity_check` remains `ok`.
- Active database SHA-256 remains `21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d`.
- Active and verified-backup row-count manifests have the same SHA-256: `44cc03493f76e2d5ee6e2bf2f3c4a4628f3bfdc28d28feae193f57e8b521bc7f`.

## Rollback

There is no database rollback because Phase 1B changes no schema or active record.

Code rollback must not re-enable the vulnerable registration, recovery, or upload paths. If a compatibility regression is found:

1. keep `admin_password.php` quarantined and recovery unavailable;
2. keep all user-controlled media input rejected;
3. revert only the affected non-security presentation or read behavior;
4. run both Phase 1B suites again; and
5. confirm the active database fingerprint before deployment.

The private historical archive is evidence/recovery material, not deployable source. Restoring it as the active application would deliberately restore known critical vulnerabilities.

## Remaining Phase 1C work

Phase 1C must:

- make `public/` the only document root;
- move the active runtime database to `/home/shezad/PageFlow-data` through SQLite backup semantics;
- keep the repository database unchanged and read-only during observation;
- introduce committed non-secret configuration with private machine-specific overrides;
- move production logs and future user media outside the repository/public tree;
- preserve useful route URLs through thin compatibility entry points;
- prove direct requests for databases, SQL, environment files, backups, logs, configuration, uploads, and dotfiles cannot stream bytes; and
- run/document the complete public, user, and administrator GET compatibility matrix.
