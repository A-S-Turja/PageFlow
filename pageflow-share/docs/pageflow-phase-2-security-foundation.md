# PageFlow Phase 2 Central Security Foundation

**Date:** 2026-07-17

**Phase 2A status:** Completed; acceptance tests and the bounded Git gate passed

**Phase 2B status:** Completed; acceptance tests and independent review passed

**Phase 2C status:** Completed; acceptance tests and additive migration verification passed

## Scope and outcome

Phase 2 is deliberately split into three independently reviewable commits. This
document records Phase 2A: the shared bootstrap, strict sessions,
authenticated-account reload, role/account-status route policies, CSRF and form
primitives, login, registration, and POST-only logout. It also records the bounded
Phase 2B protection of the selected user-owned profile, receipt, contact, and news
surfaces and the containment of obsolete mutation routes. It also records Phase
2C containment of administrator mutations, exact transactional audit coverage,
and the additive audit-event migration.

The application remains plain server-rendered PHP with SQLite. No framework,
hosted service, remote, public listener, destructive schema rebuild, or global
foreign-key enforcement was introduced. The server remains suitable only for
local testing on `127.0.0.1` until all security phases pass.

## Phase 2A application boundary

Every one of the 34 public compatibility entry points now reaches
`app/bootstrap.php` through the allow-listed dispatcher in
`app/public_entry.php`. The bootstrap performs these steps before a legacy route
is evaluated:

1. load and validate private configuration;
2. install the existing production error boundary;
3. send baseline security headers;
4. initialize the strict private session;
5. open the configured existing SQLite database; and
6. reload the authenticated account, role, and status from SQLite.

The route map classifies each endpoint as `public`, `guest`, `authenticated`, or
`admin`. An unauthenticated protected request is redirected to `login.php`; an
ordinary account receives `403` for an administrator route; and an already
authenticated account is redirected away from login and registration. POST
redirects use `303` so a browser cannot repeat a mutation during navigation.

The following small components were added:

| Component | Responsibility |
|---|---|
| `app/Http/SessionManager.php` | strict cookie-only sessions, private storage, idle/absolute expiry, ID rotation, and cookie destruction |
| `app/Security/Auth.php` | constant-work login lookup, account reload, stale-role detection, authentication establishment, and logout |
| `app/Security/AuthorizationPolicy.php` | active-account, role, and owner-or-administrator policy primitives |
| `app/Security/Csrf.php` | session-bound, intent-specific CSRF tokens and validation |
| `app/Http/LocalUrl.php` | local-only redirect target validation, including encoded-input checks |
| `app/Http/Redirect.php` | validated local redirects and POST/Redirect/GET |
| `app/Validation/ErrorBag.php` | bounded server-side validation errors |
| `app/Support/Flash.php` | one-request messages and non-sensitive form state |
| `app/Support/Escape.php` | HTML, attribute, and HTML-safe JSON encoding |
| `app/Http/SecurityHeaders.php` | shared browser-security response headers |

The content-security policy is report-only in Phase 2A because the retained
legacy pages still contain inline style and script. Enforcing a stricter policy
before those dependencies are removed would break preserved application behavior.

## Session and authentication behavior

The session cookie is named `PAGEFLOWSESSID` and is configured with:

- cookie-only transport and PHP strict mode;
- `HttpOnly`;
- `SameSite=Lax`;
- `Secure` whenever the request is HTTPS;
- path `/`;
- a default 1,800-second idle timeout; and
- a default 43,200-second absolute/cookie lifetime.

The durations can be narrowed through `PAGEFLOW_SESSION_IDLE_SECONDS` and
`PAGEFLOW_SESSION_ABSOLUTE_SECONDS`; invalid or unsafe values fail closed. The
machine-local session path is `/home/shezad/PageFlow-data/sessions`, a canonical
non-symbolic-link directory outside the repository with mode `0700`. The
committed example configuration contains only a placeholder path.

Successful login regenerates the session ID and rotates the CSRF secret. A role
change detected during the per-request database reload also regenerates the ID
and CSRF secret. A deleted, disabled, locked, invalid-role, or otherwise inactive
account loses authentication immediately. Compatibility session fields are
rewritten only from the freshly loaded database row and are not authorization
inputs.

Login returns a generic failure for every unknown identity, invalid password,
inactive account, or unsupported role. Registration remains ordinary-user-only,
validates on the server, uses PRG, ignores client role manipulation, and preserves
the Phase 1B upload containment. The absent-account verification hash uses the
same bcrypt cost as the six existing hashes, legacy display mirrors cannot create
an authenticated identity, and login identities persisted through PRG are bounded.
Registration rejects null-containing passwords and passwords over bcrypt's 72-byte
input boundary instead of silently accepting truncated credentials. Permanent
passphrase policy, uniqueness-race normalization, and password rehashing remain
Phase 3 work.

`logout.php` accepts only POST, requires the intent-specific CSRF token, destroys
the server-side session, expires the cookie using the active cookie attributes,
and redirects with `303`. GET returns `405 Method Not Allowed` with `Allow: POST`.
All six legacy logout links were replaced with small POST/CSRF forms.

## Additive account-status migration

Phase 2A required an explicit account state so protected requests can reject a
disabled or locked account. The ordered migration is:

```text
database/migrations/20260717075420_account_status.sql
SHA-256: 10fb0639851ea79178bcf3c778b2e60ca92dbc5a946e7d66dbf7087a5e82e844
```

Its complete SQL is:

```sql
CREATE TABLE IF NOT EXISTS schema_migrations (
    migration_id TEXT PRIMARY KEY
        CHECK (
            length(migration_id) = 14
            AND migration_id NOT GLOB '*[^0-9]*'
        ),
    filename TEXT NOT NULL UNIQUE,
    checksum_sha256 TEXT NOT NULL
        CHECK (
            length(checksum_sha256) = 64
            AND checksum_sha256 NOT GLOB '*[^0-9a-f]*'
        ),
    applied_at_utc TEXT NOT NULL
);

ALTER TABLE users
    ADD COLUMN account_status TEXT NOT NULL DEFAULT 'active'
    CHECK (account_status IN ('active', 'disabled', 'locked'));
```

There is deliberately no `UPDATE`: SQLite exposes the constant default for each
existing row. No existing account, identifier, role, password hash, or other
legacy column value was rewritten. All six existing accounts resolve to `active`.

`bin/pageflow-migrate.php` is CLI-only and has no default database path. It
requires a canonical existing private SQLite file, private file/directory modes,
no SQLite sidecar, the exact expected file SHA-256, environment-specific explicit
confirmation, and an attestation that the independently verified backup exists
and writers are quiesced. It opens `plan` and `verify` read-only, acquires
`BEGIN IMMEDIATE` before applying, verifies ordered filenames and immutable
checksums, and writes the migration ledger in the same transaction as the SQL.

### Recovery copies and physical identifiers

Application writers were stopped before the backup and migration. The backup was
created with SQLite backup semantics outside the repository and was verified
before the staging migration.

| Role | Path | Mode | Size | File SHA-256 |
|---|---|---:|---:|---|
| Pre-Phase-2A recovery backup | `/home/shezad/PageFlow-backups/nn_library-pre-phase2a-20260717T075420Z.sqlite` | `0600` | 233,472 | `5440b81b02947303abf341a3612f76094df06aa0e1557fd212091f7c8fc5ea8e` |
| Migrated staging copy | `/home/shezad/PageFlow-backups/phase2a-migration-staging-20260717T075420Z/app.sqlite` | `0600` | 233,472 | `5a33673059bd6aa041c81bfeb694d31350446c6fd6cdc90727e8cc019c689ea4` |
| Migrated private active database | `/home/shezad/PageFlow-data/nn_library.sqlite` | `0600` | 233,472 | `0f5a640fab7aca8e7cf48a5e041930e284b6e5a80baefb75c26a64fbd3b3385e` |
| Read-only repository observation copy | `/home/shezad/Documents/novel-nest/db/nn_library.sqlite` | `0444` | 233,472 | `21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d` |

The staging parent and private data root are mode `0700`. Physical file checksums
identify the copies but are not used to infer logical equality after an
SQLite-aware backup or schema change.

### Migration verification

The migration was applied first to the restored staging copy and then, only after
independent verification, to the private active database. For both migrated
copies, the independent verifier reported:

| Check | Result |
|---|---|
| `PRAGMA integrity_check` | `ok` |
| `PRAGMA user_version` | `0`, unchanged |
| Pre-existing foreign-key violations | `132`, identical manifest |
| Legacy tables compared | `16` |
| Legacy schema outside approved additions | Match |
| Every legacy table row count | Match |
| Every legacy table logical-content fingerprint | Match |
| Existing account IDs | Preserved |
| Existing role assignments | Preserved (`2` admin, `4` user) |
| Existing password hashes | Preserved |
| Existing accounts resolving to `active` | `6` of `6` |
| Ordered migration ledger | Verified |

The repository observation copy retained its approved Phase 1A SHA-256. It was
not migrated or modified. No journal, WAL, or SHM sidecar remains beside the
backup, staging, active, or observation file.

The first staging invocation exposed a numeric-key comparison bug in the new
migration runner while reconciling the empty ledger. The SQLite transaction
rolled back automatically. Independent checks confirmed the staging file's
original SHA-256, schema, row counts, and logical contents before the runner was
corrected and the staging procedure was restarted. No active-database write had
been attempted at that point.

## Acceptance evidence

### Component, static, and compatibility gates

```bash
php tests/phase2a_unit.php
php tests/phase2a_static.php
php tests/phase1c_static.php
```

Results:

- Phase 2A component tests: **76 assertions passed**;
- Phase 2A static/authentication boundary tests: **135 assertions passed**; and
- updated Phase 1C storage/route compatibility tests: **116 assertions passed**.

The unit suite covers CSRF intent separation and rotation, local URL validation
(including deeply nested encoding), contextual escaping, sensitive flash
filtering, validation bags, authorization
decisions, session fixation/expiry, cookie configuration, and logout cookie
destruction. It also verifies the dummy bcrypt work factor. The static suite
covers the central bootstrap and route matrix, raw session removal,
login/registration/logout contracts, account-status migration,
private configuration, and, at the Phase 2A gate, the absence of premature
Phase 2B/2C mutation claims.

### Localhost HTTP gate

The final server was bound only to `127.0.0.1` with the public document root and
an explicitly selected disposable database, log, media, and session directory.
The final retained fixture is:

```text
/home/shezad/PageFlow-backups/phase2a-acceptance-20260717T085917Z/
```

Its directory is mode `0700`; its database and log are mode `0600`. The fixture
is backup-derived test material, not a recovery source. The HTTP suite result was
**180 assertions passed**. It verifies:

- the anonymous/user/administrator route matrix;
- session fixation resistance and cookie flags;
- successful and failed login behavior;
- stale role, disabled account, and deleted-account invalidation;
- rejection and session rotation for legacy display mirrors without the private
  authentication marker;
- login and registration CSRF rejection;
- public-registration role manipulation resistance;
- bcrypt's 72-byte boundary, null-containing password rejection, and bounded
  login flash state;
- POST-only CSRF-protected logout and cookie expiry;
- guest-only redirects and local PRG behavior;
- security headers and generic production responses; and
- that the configured active database is never selected by the fixture server.

Two earlier retained fixture directories document test-harness lock diagnostics,
and the earlier accepted fixture is also retained:

```text
/home/shezad/PageFlow-backups/phase2a-acceptance-20260717T082219Z/
/home/shezad/PageFlow-backups/phase2a-acceptance-20260717T083102Z/
/home/shezad/PageFlow-backups/phase2a-acceptance-20260717T083531Z/
```

The harness had kept prepared read cursors open while its separate server process
attempted intentional fixture writes. Explicit cursor closure fixed the harness;
the application and active database were not involved. No fixture, log, session,
backup, inactive database, or generated test account was deleted automatically.

The earlier `083531Z` fixture contains eight deliberately created test accounts
from two complete harness runs. A subsequent Phase 1C compatibility attempt
selected a legacy fixture row whose cached rating was inconsistent and whose nullable values
triggered PHP 8.5 deprecations; that legacy GET route recalculated the fixture-only
rating. The compatibility selector was narrowed to a stable no-history account,
and the rerun passed **153 assertions** without further logical or log changes.
This exposes real Phase 2B work: make profile GET read-only and normalize nullable
output before contextual escaping. The new final fixture contains ten accounts:
the six preserved legacy accounts plus three direct test identities and one
ordinary account created through public registration. It has `integrity_check=ok`
and a zero-byte private error log. Its final Phase 1C sweep passed **153
assertions** and preserved the complete logical database manifest, although the
legacy profile GET still performed a same-value rating write and therefore changed
the disposable file's physical SHA-256. Every retained HTTP fixture is audit
evidence, not a clean migration or recovery source.

### Active database after application tests

The localhost suites used only their explicitly configured disposable database.
After the suites, the active database still had SHA-256
`0f5a640fab7aca8e7cf48a5e041930e284b6e5a80baefb75c26a64fbd3b3385e`,
`integrity_check=ok`, `user_version=0`, the same 132 foreign-key violations, the
same six accounts/roles/password hashes, and a verified migration ledger.

## Phase 2B user-owned mutations and resources

Phase 2B is a source-only security change. It introduces no migration, table,
column, index, trigger, ledger entry, or active-database write. The private active
database and read-only repository observation database retained the physical
fingerprints recorded above. All mutation acceptance checks ran against fresh,
explicitly selected private fixtures outside the repository.

The bounded change replaces direct route SQL with small, namespaced services and
registers `app/Support/Autoloader.php` from the central bootstrap. The autoloader
accepts only conventional `PageFlow\\` namespace segments, refuses linked class
files, and fails closed for foreign, traversal-shaped, or missing class names.

### Components and route contracts

| Component or route | Phase 2B behavior |
|---|---|
| `app/User/PrivateAccountViewRepository.php` | supplies normalized, read-only private profile, statement, and owner-bound receipt data |
| `app/Validation/ProfileUpdateValidator.php` | validates and bounds profile text and exact password bytes; attempted image or remote-image changes remain unavailable |
| `app/User/ProfileUpdateService.php` | updates only `name`, `phone`, and `address`, or performs a separate current-password-verified, compare-and-swap password update |
| `profile.php` and `statement.php` | GET-only, private/no-store, contextually escaped, and free of SQL writes; profile GET no longer recalculates or persists rating |
| `profile_update.php` | explicit `profile` and `password` POST actions with distinct CSRF intents, bounded validation, safe flash state, and `303` PRG |
| `update_profile.php` | inert compatibility route: GET redirects to `profile_update.php`; every mutation method returns `405` with `Allow: GET` |
| `receipt.php` | GET-only lookup binds `payment_id` to the freshly authenticated user; missing, malformed, and foreign references share the same `404` response |
| `app/Community/ContactService.php` and `contact.php` | database-backed branch validation, freshly reloaded message owner/name, owner-scoped inbox, escaped output, and no public reply mutation |
| `app/Community/NewsService.php` and `news.php` | article-bound comments and reactions, one-level resource-bound replies, owner-scoped reaction replacement/removal, escaped output, and bounded search/pagination |
| `book.php` | inert compatibility route: every GET redirects to `books.php`; legacy buy, lend, delete, and all other non-GET probes return non-writing `405` responses |

`profile.php`, `statement.php`, `receipt.php`, and `book.php` advertise GET as
their only accepted method. `profile_update.php`, `contact.php`, and `news.php`
accept only GET and POST and advertise that pair on an unsupported method. An
unknown action is rejected rather than falling through to a write. Anonymous
profile and receipt requests retain the central authentication redirect;
anonymous contact and news mutations receive a controlled `403` without a write.

Every accepted user mutation has an explicit action and an intent-specific CSRF
token. News token intents also include the selected article ID. A missing,
mismatched, cross-action, cross-resource, or replayed token is rejected. A valid
token is rotated before validation or persistence, so neither a successful nor a
validation-failed submission can be replayed. Validation errors retain only
bounded non-secret fields through POST/Redirect/GET; current, new, and confirmation
passwords and token-shaped or secret-shaped values never enter flash state.

Ownership comes from the database-reloaded account, never from submitted
`user_id`, name, role, or status fields. Receipts require both the payment
reference and authenticated owner. Contact inbox rows are selected by owner ID.
News reply validation requires a top-level parent on the same article, and
reaction replacement deletes only the current user's tuple for that article.
Stored and reflected legacy nullable values are normalized before contextual
escaping.

Contact and news writes acquire `BEGIN IMMEDIATE`, recheck the active account and
resource inside the transaction, and commit only the validated owner-scoped
change; exceptions roll back. Profile details use one exact-field account update
and fail closed if the authenticated row no longer exists. Password changes
verify the current hash and use the observed hash in the update predicate, so a
concurrent account change produces no replacement; successful password changes
regenerate the authenticated session.

### Phase 2B acceptance evidence

The component and route gates reported:

- Phase 2B static checks: **78 assertions passed**;
- Phase 2B unit checks: **41 assertions passed**; and
- Phase 2B localhost HTTP checks: **112 assertions passed**.

The complete source gate also passed the Phase 1B static suite (35), Phase 1C
static suite (116), Phase 2A static suite (135), and Phase 2A unit suite (76),
for **481 static/component assertions** across Phases 1B–2B. All **106 PHP
files** passed lint and `git diff --check` passed. Fresh-fixture HTTP regressions
then passed Phase 1B (**36/36**), Phase 1C (**154/154**), and the corrected Phase
2A compatibility matrix (**180/180**).

The static suite covers the namespace boundary, explicit methods, route-to-service
separation, read-only private views, exact profile/password mutations, receipt
ownership, community action contracts, transactions, and inert compatibility
routes. The unit suite covers validator limits and exact password bytes,
database-backed contact ownership, cross-article and nested-reply rejection,
owner-local reaction replacement, authorization, action/resource CSRF separation,
replay rejection, and secret-free PRG state.

The HTTP suite used the public document root on `127.0.0.1` and exercised only an
opted-in disposable database. It proved method boundaries, central authentication,
read-only GETs, exact profile and password field isolation, password token replay
rejection, receipt non-enumeration, contact inbox ownership, comment/reply resource
binding, reaction ownership, contextual escaping, disabled-account enforcement,
unchanged pre-existing rows, unchanged migration ledger and foreign-key manifest,
`integrity_check=ok`, and no new production error-log entry.

The passing retained fixture is:

```text
/home/shezad/PageFlow-backups/phase2b-acceptance-20260717T105000Z/
```

Its directory, media directory, and session directory are mode `0700`; its
database, session files, and log are mode `0600`. The final log is zero bytes.
The database intentionally retains the documented test accounts and owner-scoped
test rows and is evidence only, not a migration or recovery source.

The successful compatibility fixtures are retained separately at:

```text
/home/shezad/PageFlow-backups/phase2b-regression-phase1b-20260717T110000Z/
/home/shezad/PageFlow-backups/phase2b-regression-phase1c-20260717T105500Z/
/home/shezad/PageFlow-backups/phase2b-regression-phase2a-20260717T110000Z/
```

Each used its own database and localhost port. Every server was stopped; each
database retained `integrity_check=ok` and the known 132-row legacy foreign-key
manifest, and every production error log remained empty.

The earlier failed harness fixture is also retained exactly as evidence:

```text
/home/shezad/PageFlow-backups/phase2b-acceptance-20260717T104835Z/
```

That run left a test-harness read cursor open on its disposable control
connection, causing fixture-only profile writes to reach SQLite's `database is
locked` result. The production error boundary captured the controlled failures in
that fixture's retained log. Closing the cursor before starting HTTP mutation
checks corrected the harness; the fresh `105000Z` run then passed all 112 HTTP
assertions with an empty log. The active database, repository observation copy,
and recovery backups were not selected or changed by either run.

An independent read-only review returned **PASS** with no blocking security,
ownership, route-boundary, regression, or evidence finding. It confirmed that no
database, fixture, log, session, environment file, or secret was included in the
source change.

## Phase 2C administrator mutations and audit boundary

Phase 2C replaces the remaining administrator write paths with explicit,
allow-listed POST actions. Each action requires an intent- and resource-bound
CSRF token, rotates an accepted token before persistence, reloads the active
administrator after acquiring `BEGIN IMMEDIATE`, validates server-owned resource
relationships, and returns through `303` POST/Redirect/GET. Unsupported methods
advertise their allow-list, unknown actions fail closed, and the former branch,
delete-news, bulk-delete, and query-string mutation paths are inert compatibility
responses.

The bounded services are:

| Component | Responsibility |
|---|---|
| `app/Admin/AccountAdminService.php` | allow-listed ordinary-account edits, reversible account enable/disable, and administrator-authored message replies |
| `app/Admin/ContentAdminService.php` | author and publisher-owned news create/update/delete with relationship checks |
| `app/Admin/OperationsAdminService.php` | catalogue, lending, sale, and attendance validation and persistence without client-selected actors or totals |
| `app/Admin/AdminMutationExecutor.php` | active-administrator reload, one immediate transaction, and exactly one logger-observed audit event from the same actor |
| `app/Audit/AuditLogger.php` | bounded, parameterized UTC audit inserts with scalar, secret-name-rejecting metadata |

Account removal is deliberately replaced by reversible status changes; user rows
and their relationships are retained. Author and book deletion is individual and
fails when history or relationships make removal unsafe. News edits and deletion
require the authenticated publishing administrator. Sale totals and actor IDs are
derived from current database state. Media changes remain unavailable.

The default catalogue and transaction selectors no longer truncate the existing
1,001-book collection. All administrator text accepted by the service boundary
must be valid bounded UTF-8. Collection pagination and the normalized inventory,
return, renewal, and sale model remain later additive work.

### Additive audit migration

The ordered migration is:

```text
database/migrations/20260717110500_audit_events.sql
SHA-256: e20f584724829a6003bf632edc7f139d75aeaaca65f46cd716513e065afd62ae
```

It adds only `audit_events` and three non-unique indexes. The migration runner now
uses a closed filename/checksum registry, refuses an unknown or changed SQL
artifact, and verifies exact column and index layouts including descending index
terms. The audit table was empty immediately after migration. `PRAGMA
user_version` remained `0`; the pre-existing 132-row foreign-key violation
manifest remained byte-for-byte equivalent.

Application writers were quiesced before the SQLite-aware backup and active
migration. Physical identifiers are recorded for recovery, not used as proof of
logical equality:

| Role | Path | Mode | Size | File SHA-256 |
|---|---|---:|---:|---|
| Pre-Phase-2C recovery backup | `/home/shezad/PageFlow-backups/nn_library-pre-phase2c-20260717T112335Z.sqlite` | `0600` | 233,472 | `ef965fea1285248f80ae0e93012f9d56084124ad83ee92a15664a224093dc6eb` |
| Migrated staging copy | `/home/shezad/PageFlow-backups/phase2c-migration-staging-20260717T112335Z/app.sqlite` | `0600` | 241,664 | `98c8727c2d6be8901db669691f1bc8666fb8888418ec341353f30dcbfa47b91f` |
| Migrated private active database | `/home/shezad/PageFlow-data/nn_library.sqlite` | `0600` | 241,664 | `7f8f412abe307e2e5dc9c1fe90cc0dd1567890b83f43a87fb5d0deec272edf5d` |
| Read-only repository observation copy | `/home/shezad/Documents/novel-nest/db/nn_library.sqlite` | `0444` | 233,472 | `21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d` |

Independent pre/post verification compared 16 legacy tables and found matching
legacy schema and logical contents, `integrity_check=ok`, `user_version=0`, the
unchanged 132-row foreign-key manifest, zero audit events, and the exact two-row
migration ledger. The runner independently verified the active file again. No
WAL, SHM, or journal sidecar remains.

### Phase 2C acceptance evidence

The final fresh localhost fixture is:

```text
/home/shezad/PageFlow-backups/phase2c-acceptance-20260717T114500Z/
```

It is private test evidence, not a recovery source. The run exercised route and
method policy, CSRF failure and replay, exact audit atomicity, account status,
message replies, author/news/book lifecycles, publisher ownership, lending,
sales, attendance, rollback paths, unchanged pre-existing rows, and a zero-byte
production log. It retained exactly 23 expected audit events and passed 283 HTTP
assertions, including the independent-review form, catalogue, and audit-contract
regressions. The component and source gates passed 203 Phase 2C static assertions
and 33 Phase 2C unit assertions;
all 120 PHP files passed lint.

Two earlier fixtures are retained as diagnostic evidence. `112700Z` exposed open
test-control cursors that held SQLite read locks. After those cursors were closed,
`113300Z` completed every application behavior but exposed one overly strict
harness expectation for a correct resource-local news redirect. Neither fixture
selected or modified the active database. The corrected `113500Z` run passed its
243 assertions; the further expanded fresh `114500Z` review-regression run passed
all 283 with an empty log.

## Rollback and forward repair

The migration is additive and intentionally has no destructive down migration.
Dropping `account_status`, rebuilding `users`, deleting the ledger, or restoring
over the active database is not an approved rollback.

- Before a migration commits, any exception causes the runner to issue SQLite
  `ROLLBACK`; rerun the independent pre/post verifier before another attempt.
- Before application writes reopen, a rejected migrated candidate may be left in
  place for investigation and the verified pre-migration backup may be restored
  through SQLite backup semantics to a **new** private candidate filename, only
  after explicit approval. The ignored local configuration can then select that
  independently verified candidate.
- After application writes resume, retain the additive column and ledger and use
  a reviewed forward repair. Do not rebuild `users` merely to remove the field.
- Code rollback must keep the Phase 1B containment and Phase 1C public/private
  boundary. Revert only the bounded Phase 2A source commit, then verify which
  schema version that code expects before restarting locally.

Phase 2B has no schema rollback and does not require restoring a database. To
reject its source change, stop the local server, revert only the bounded Phase 2B
commit while retaining the Phase 1B, Phase 1C, and Phase 2A boundaries, rerun the
Phase 2A compatibility gates, and restart only against an explicitly selected
private database. Do not replace an active database to undo source code, and do
not delete legitimate user-created profile, message, comment, reaction, or
transaction data. Retain both Phase 2B fixtures as test evidence unless later
explicit deletion approval is given.

Phase 2C's audit migration is also additive and has no destructive down
migration. Before application writes reopen, a rejected migrated candidate may
be replaced only by selecting a separately restored and independently verified
candidate made from the pre-Phase-2C backup; never restore over the active file.
After writes reopen, keep the audit table, indexes, and ledger row and use a
reviewed forward repair. Do not delete legitimate audit events or rebuild legacy
tables to reverse source code. A source rollback must retain the Phase 2A/2B
authorization and ownership boundaries and must select code compatible with the
two applied migrations.

Every recovery copy listed above must be retained unless a later explicit
deletion approval is given.

## Work deferred to the next bounded commits

Phase 3 will add controlled administrator bootstrap/provisioning, normalized
identity constraints, password rehash and recovery primitives, rate limits, and
safe optional media processing through further additive migrations. Until those
gates pass, permanent password recovery and media upload remain unavailable and
the application must not be exposed publicly.
