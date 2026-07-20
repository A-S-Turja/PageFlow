# PageFlow Phase 3 Accounts and Media

**Date:** 2026-07-17

**Phase 3A implementation status:** Completed and committed in source; active rollout remains operator-controlled

**Phase 3A staging migration status:** Applied and verified on the retained private staging copy

**Phase 3A active migration status:** **Pending — not applied to the active database**

**Phase 3A HTTP acceptance status:** Previously prepared; rerun locally against a disposable migrated fixture before active rollout

## Scope of this record

This document records only the Phase 3A account-identity, public-registration,
authentication-version, and local administrator-provisioning work. It does not
claim that the active database has been migrated, that the Phase 3A HTTP suite
has passed, or that later Phase 3 account-recovery and abuse/media work has
completed its own rollout gates.

The implementation remains plain server-rendered PHP with SQLite. The change is
additive: it preserves every legacy user row and password hash, adds prospective
normalized identity claims, and provides a local CLI path for administrator
creation. There is no public administrator gate, public role selector, framework,
hosted identity provider, remote, or destructive database rebuild.

## Identity and registration design

The account boundary is split into small components:

| Component | Responsibility |
|---|---|
| `app/Account/IdentityNormalizer.php` | canonical usernames/emails, bounded profile fields, and password/confirmation policy |
| `app/Account/AccountProvisioningService.php` | atomic ordinary-user creation, identity reservation, administrator bootstrap, and invitation issue/consume workflows |
| `app/Account/AccountProvisioningRejected.php` | expected fail-closed provisioning rejection |
| `register.php` | CSRF-protected public form and PRG adapter; forwards only approved ordinary-account fields |
| `app/Security/Auth.php` | normalized login lookup, ambiguity rejection, current-policy password rehash, and `auth_version` session checks |
| `app/User/ProfileUpdateService.php` | atomic self-service credential change and `auth_version` increment |
| `app/Admin/AccountAdminService.php` | administrator status changes that increment `auth_version` on both disable and enable |
| `bin/pageflow-admin.php` | local-only administrator bootstrap and invitation commands with stdin-only secrets |

### Canonical identities

New usernames and email addresses are trimmed and lowercased before storage.
Usernames must contain 3–64 ASCII letters, digits, dots, dashes, or underscores;
email addresses are validated after normalization and are limited to 254 bytes.
Text inputs reject invalid UTF-8 and null bytes and retain the established field
limits.

New passwords must be 12–72 bytes, contain no null byte, and exactly match the
confirmation. The 72-byte ceiling prevents silent bcrypt truncation. Passwords
are stored only through `password_hash(..., PASSWORD_DEFAULT)`.

Prospective uniqueness uses two checks inside one `BEGIN IMMEDIATE` transaction:

1. normalized comparison against legacy `users.username` and `users.email`; and
2. unique reservation in `account_identity_claims`.

The migration deliberately does not backfill identity claims and does not add a
unique expression index over legacy users. Existing normalized duplicates are
therefore preserved instead of making the migration fail or rewriting historical
data. Authentication selects at most two normalized matches and succeeds only
when exactly one account matches, so an ambiguous legacy identity fails closed.

### Public registration

`register.php` accepts only the approved name, username, email, phone, address,
password, and confirmation fields. Role, status, identifier, invitation, and
administrator-gate values supplied by a client are never passed to the
provisioning service.

`registerPublicUser()` hard-codes:

- role `user`;
- status `active`;
- `auth_version` `1`; and
- an `NNU` sequential public identifier.

The user insert and its username/email claims commit together. A legacy conflict,
claim conflict, failed insert, or failed claim rolls back the entire operation,
so registration cannot leave a user without both claims or leave orphaned claims.
The route retains CSRF validation, single-use token rotation, safe form-state
handling, and POST/Redirect/GET behavior.

### Authentication and permanent session revocation

Login normalizes the supplied username/email and rejects unknown, ambiguous,
inactive, or unsupported-role accounts with the existing generic credential
message. When a valid stored password hash needs the current default policy,
login replaces it with a compare-and-swap update bound to both the user ID and
the observed hash. A concurrent credential change therefore cannot be
overwritten.

Authenticated session identity includes the database `auth_version`. Every
protected request reloads the account and rejects a session whose stored version
does not equal SQLite. The following mutations increment the version:

- administrator disable;
- administrator enable; and
- authenticated self-service password change.

Incrementing on enable is intentional: disabling and then re-enabling an account
does not resurrect a session created before the disable. After a successful
self-service password change, only the initiating session is regenerated and
refreshed to the new version; other sessions remain stale and are rejected on
their next protected request. These integrated route behaviors are covered by
the prepared HTTP suite, but their HTTP runtime gate remains pending as recorded
below.

## Local administrator provisioning

Administrator creation is not exposed through an HTTP route. The only entry
point is `bin/pageflow-admin.php`, which:

- refuses non-CLI execution;
- accepts only an existing canonical SQLite file outside the repository;
- requires the database file and parent directory to have private permissions;
- verifies the SQLite header, integrity, required Phase 3A schema, and foreign-key enforcement;
- rejects password or invitation-token process arguments;
- requires newline-delimited secrets on non-interactive standard input; and
- emits generic failures without reflecting secret material.

The three bounded workflows are:

1. `bootstrap`: available only when no administrator row exists; creates one
   normalized administrator and one `admin.bootstrap.created` audit event in the
   same transaction.
2. `invite`: verifies the current password of an active administrator, creates a
   256-bit random token with a 300–86,400 second lifetime, stores only its SHA-256,
   and creates one `admin.invitation.issued` audit event. The raw token appears
   once in local CLI output.
3. `consume`: accepts the token and new-account password through stdin, rechecks
   that the issuer is still an active administrator, enforces expiry and one-time
   use, creates the normalized administrator and two identity claims, marks the
   invitation consumed, and records `admin.invitation.consumed` atomically.

Audit metadata contains neither passwords, raw invitation tokens, nor token
hashes. Bootstrap is permanently unavailable once any administrator exists;
additional administrators require an authenticated invitation.

## Additive migration 20260717120000

The ordered migration is:

```text
database/migrations/20260717120000_identity_admin_invitations.sql
SHA-256: 71ff3f5ed87fe2d13a8e8aea7dc537b907bbea306d5780603283f1db0d385b2e
```

It makes four bounded schema additions:

1. `users.auth_version INTEGER NOT NULL DEFAULT 1`, constrained to
   `1..2147483647`;
2. `account_identity_claims`, keyed by identity type and normalized value, with
   one claim of each type per user and a foreign key to `users`;
3. `admin_invitations`, containing only a unique SHA-256 token hash, issuer,
   issuance/expiry time, optional consumption pair, and user foreign keys; and
4. two non-unique invitation lookup indexes.

The SQL contains no `DROP`, `DELETE`, `UPDATE`, `INSERT`, `REPLACE`, legacy-table
rebuild, identity backfill, or password rewrite. SQLite resolves the new constant
`auth_version` default as `1` for all six existing accounts without an update.
The migration SQL and its immutable checksum are registered in
`bin/pageflow-migrate.php`; the migration and its ledger row share one
transaction.

## Backup and staging evidence

The retained evidence directory is:

```text
/home/shezad/PageFlow-backups/phase3a-migration-staging-20260717T120000Z/
```

It is mode `0700`. The pre-migration SQLite-aware recovery copy and staging
database are outside the repository and mode `0600`:

| Role | Path | Size | File SHA-256 |
|---|---|---:|---|
| Active database observed before staging | `/home/shezad/PageFlow-data/nn_library.sqlite` | 241,664 | `7f8f412abe307e2e5dc9c1fe90cc0dd1567890b83f43a87fb5d0deec272edf5d` |
| Verified pre-Phase-3A recovery backup | `/home/shezad/PageFlow-backups/nn_library-pre-phase3a-20260717T120000Z.sqlite` | 241,664 | `e1ae4bb61c9c06feaf4e8e3d3c76048e96a0c12a2442ecc624cc5e94dbd262b3` |
| Staging copy after Phase 3A migration | `/home/shezad/PageFlow-backups/phase3a-migration-staging-20260717T120000Z/app.sqlite` | 274,432 | `5de2bc0bbb2c5bbfa037db0d04cfe1a436fd8e0c301e912011cf11103aecc529` |

The active file and SQLite-aware backup have different physical checksums, which
is permitted. Their pre-migration schema fingerprint is identical
(`10150ab262c1de09ac45797a67ee8d17f7272343d85ff1d3ea594710a222c9dc`),
and their aggregate logical manifest is identical
(`bdff91abbbf28f6f2352b4b041f19e9b7e234243838f97ea099454984dd592dd`).

The staging runner applied only migration `20260717120000`, then its independent
`verify` command passed. The retained pre/post manifests and runner output report:

| Check | Staging result |
|---|---|
| SQLite version | `3.46.1` |
| `PRAGMA integrity_check` | `ok` |
| `PRAGMA user_version` | `0`, unchanged |
| Existing foreign-key violation count | `132`, unchanged baseline |
| Foreign-key manifest SHA-256 | `8d23f5833b8c8270de4a3187865d48ff828786c45138ff8d6f9e2d09f498fe3a`, unchanged |
| Existing account rows | `6`, preserved |
| Existing roles | `2` administrator, `4` ordinary user, preserved |
| Existing account IDs | Preserved |
| Existing password hashes | Preserved byte-for-byte |
| New `auth_version` on existing accounts | `1` for all six |
| Initial identity-claim rows | `0` |
| Initial administrator-invitation rows | `0` |
| Ordered migration ledger rows | `3` after staging apply |

The physical checksum and whole-schema/aggregate fingerprints change after the
approved schema and ledger additions; that is expected and is not treated as a
logical-content mismatch. Every legacy table row count and content manifest is
preserved except for the expected additive `users.auth_version` view and the new
migration-ledger row.

The repository observation database remains read-only and retains its Phase 1A
SHA-256:

```text
21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d
```

### Active database remains unmigrated

As of this record, a read-only inspection of
`/home/shezad/PageFlow-data/nn_library.sqlite` still reports:

- file SHA-256 `7f8f412abe307e2e5dc9c1fe90cc0dd1567890b83f43a87fb5d0deec272edf5d`;
- only the Phase 2A and Phase 2C ledger rows (`20260717075420` and
  `20260717110500`);
- no `users.auth_version` column;
- no `account_identity_claims` table;
- no `admin_invitations` table;
- `PRAGMA integrity_check = ok`; and
- `PRAGMA user_version = 0`.

Therefore **the Phase 3A active migration is still pending**. The Phase 3A
application code must not be treated as deployed against the active database
until the active migration and its post-migration acceptance gates have passed.

## Test evidence

The completed non-HTTP gates are:

```bash
php tests/phase3a_identity_static.php
php tests/phase3a_identity_unit.php
php tests/phase3a_auth_unit.php
```

Results:

- identity/static contract: **14 assertions passed**;
- identity/provisioning/CLI unit suite: **32 assertions passed**; and
- focused authentication/session unit suite: **22 assertions passed**;
- total completed Phase 3A non-HTTP checks: **68 assertions passed**; and
- targeted PHP syntax lint: **15 Phase 3A and integrated PHP files passed**.

The static suite verifies the additive SQL, absence of legacy rewrites,
prospective uniqueness, user-only public provisioning, CLI-only administrator
paths, hash-only invitation persistence, stdin-only secrets, and absence of
secret audit metadata. The unit suite verifies legacy duplicate preservation,
normalization, atomic claims, conflicts without partial rows, password bounds,
bootstrap, issue/consume/replay/expiry/issuer-state behavior, exact audit
sequences, private CLI validation, SQLite integrity, and foreign-key integrity.
The focused authentication suite additionally verifies normalized-identity
ambiguity failure, compare-and-swap rehash success and race failure,
`auth_version` mismatch invalidation, and the exact `N + 1` initiating-session
refresh boundary.

`tests/phase3a_http.php` is prepared and passes PHP syntax lint and diff checking.
Its **34 planned assertions** cover:

- public role/gate manipulation remaining ordinary-user-only;
- exact 12-byte registration and failed length/confirmation behavior;
- normalized duplicate rejection without partial rows;
- normalized login and compare-and-swap password rehash;
- `auth_version` session invalidation;
- disable then enable permanently revoking earlier sessions; and
- self-service password change preserving only the initiating session.

The HTTP suite has **not** been reported as passed. Its required disposable
migrated fixture/server gate could not run because the managed execution
environment did not grant the local listener/request socket permission needed
for the `127.0.0.1` test server. This is an environmental gate, not evidence of
application success or failure. Runtime HTTP acceptance remains mandatory.

## Acceptance criteria and current disposition

| Criterion | Disposition |
|---|---|
| Migration is additive and contains no legacy data rewrite | Passed by static inspection and staging apply |
| Existing IDs, roles, rows, and password hashes survive staging | Passed |
| Recovery backup is private and logically matches the pre-migration active database | Passed |
| Staging integrity, foreign-key baseline, ledger, and migration verification | Passed |
| Public registration is normalized, atomic, and structurally user-only | Passed at static/unit level; HTTP pending |
| Administrator bootstrap/invitation workflow is local, authenticated, one-use, and audited | Passed at static/unit/CLI level |
| Login rehash and `auth_version` revocation work through public routes | Source prepared; HTTP pending |
| Active database receives migration `20260717120000` and independent verification | **Pending** |
| Full Phase 3A localhost HTTP suite passes on an explicitly opted-in disposable fixture | **Pending** |

Phase 3A is ready for the remaining controlled gates, but it is not an active
database rollout. Before active use:

1. run the pending HTTP suite in an environment permitted to bind and request
   `127.0.0.1`, using only an explicitly opted-in private disposable fixture;
2. stop application writers and confirm the active database is not open and has
   no journal, WAL, or SHM sidecar;
3. confirm the active checksum still matches the captured pre-migration active
   identifier above; if it has changed, create and independently verify a new
   SQLite-aware backup first;
4. run the migration runner's `plan` through `20260717120000` against the active
   private database;
5. apply with the exact active SHA-256, active-environment confirmation, and the
   verified-backup/writers-quiesced attestation;
6. run the migration runner's read-only verification and independent pre/post
   logical-manifest comparison; and
7. rerun integrity, foreign-key, static, unit, lint, and HTTP acceptance before
   reopening application writes.

## Additive rollback and recovery

There is no destructive down migration.

- If staging fails, retain the failed staging copy and evidence for diagnosis;
  create a new private staging copy from the verified backup rather than trying
  to reverse individual schema statements.
- If active apply fails before commit, SQLite's migration transaction must roll
  back. Keep writers stopped and independently verify checksum, integrity,
  foreign-key baseline, ledger, schema, and logical manifests before proceeding.
- If active apply commits but acceptance fails before writers reopen, do not
  restore over the active filename. Restore the verified backup to a different
  private filename, independently verify that copy, and change the private
  database path only during an explicitly approved recovery operation.
- If application writes have resumed, retain the additive column/tables and use
  a reviewed forward repair. Do not drop columns or tables, rebuild `users`, or
  overwrite the active database.
- Older Phase 2 code tolerates the additive schema, but Phase 3A code requires
  `auth_version` and the two new tables. Code and schema rollout must therefore
  remain ordered; do not point the new code at the currently unmigrated active
  database.

All recovery, staging, active, and observation SQLite files are to be preserved
unless a later explicitly approved operation names an exact disposable target.

## Phase 3B — One-time account recovery foundation

**Phase 3B source status:** Completed and independently tested

**Phase 3B staging migration status:** Applied and verified on the disposable
runner fixture

**Phase 3B public recovery status:** Disabled; no production delivery adapter is
connected

**Phase 3B active migration status:** **Pending — no real active database was included in the source handoff**

### Scope and containment

Phase 3B replaces the unsafe direct-password-reset concept with a bounded service
foundation for short-lived, account-bound, one-time tokens. It does not enable an
end-user recovery workflow. `forgot_password.php` continues to return the
contained `503 Service Unavailable` response and contains no recovery-service or
SQL mutation path. No email, SMS, or other production token-delivery adapter is
configured.

The recovery components are:

| Component | Responsibility |
|---|---|
| `app/Account/PasswordRecoveryService.php` | generic request handling, inactive issue/delivery/activation sequencing, atomic consume, credential replacement, and bounded pruning |
| `app/Account/RecoveryRequestOutcome.php` | one field-free public outcome with a fixed generic message |
| `app/Account/RecoveryThrottle.php` | narrow hashed-subject throttling boundary |
| `app/Account/RecoveryTokenDelivery.php` | sensitive raw-token delivery boundary |
| `app/Account/RecoveryPasswordRejected.php` | bounded password-policy errors after a valid token reaches credential validation |
| `app/Account/DevelopmentRecoveryToken.php` | sensitive one-time value used only by the explicit local development issuer |
| `bin/pageflow-development-recovery-token.php` | hardened development-only disposable-fixture token issuer |

### Generic, hash-only request behavior

Every request generates a 256-bit random value and immediately derives its
SHA-256. A raw token is 43-character base64url and has a fixed 900-second
lifetime. SQLite stores only the unique lowercase 64-hex digest; no schema or
service API can retrieve a raw token later.

The public request result is identical for:

- a missing, malformed, disabled, locked, or normalized-ambiguous identity;
- an identity or client throttle denial;
- an absent production delivery adapter;
- a delivery failure; and
- an eligible account whose token is successfully delivered and activated.

The outcome object exposes no account identifier, email, eligibility flag,
token, or token hash. Identity and client throttle subjects are SHA-256 values;
the throttle boundary never receives the submitted email, client key, or raw
token. Malformed reset tokens still consume both token and client throttle paths,
using one constant synthetic token subject so malformed values cannot create an
unbounded subject set or bypass abuse accounting.

Identity lookup uses `LOWER(TRIM(email))`, requires exactly one active match, and
validates a trimmed delivery destination without rewriting the stored legacy
email. This preserves padded historical data while failing closed for normalized
duplicates.

### Delivery and concurrency ordering

A request first inserts an inactive, account-bound token row in a
`BEGIN IMMEDIATE` transaction. The raw value crosses only the injected
`RecoveryTokenDelivery` boundary. Failed or throwing delivery leaves the row
inactive and best-effort invalidated, so an undelivered token cannot be consumed.

After successful delivery, activation is bound to the exact account ID, token
row ID, digest, expiry, and active account. It also requires that no newer token
row exists for the same account. This row-sequence rule gives overlapping
requests a deterministic order: an older delayed delivery cannot become active
after a newer request, including when the newer delivery fails. Successful
activation invalidates earlier outstanding rows for that account.

Password reset requires an activated, unused, uninvalidated, unexpired token for
an active account. In one immediate transaction it:

1. compare-and-swap marks the exact token row used;
2. replaces the password with a `PASSWORD_DEFAULT` hash;
3. increments `users.auth_version` with an observed-version predicate; and
4. invalidates every other outstanding token for that account.

The replacement password must be 12–72 bytes and exactly match its confirmation.
Any concurrent token/account change or credential-write failure rolls back both
token consumption and the account mutation. A successful reset therefore
invalidates existing authenticated sessions and cannot be replayed.

### Bounded token pruning

`pruneExpiredOrConsumedTokens()` deletes only a caller-bounded batch of 1–1,000
rows. Consumed rows are selected first, followed by expired rows in deterministic
ID order. Unconsumed unexpired rows remain, including invalidated rows that have
not yet expired. Batch values outside the approved range fail before mutation.
The pruning query never reads or changes legacy `users.reset_code` or
`users.reset_expiry` values.

### Development CLI hardening

`bin/pageflow-development-recovery-token.php` is a test/development aid, not a
delivery mechanism. It:

- refuses HTTP and every environment except explicit `development`;
- supports only `issue` and has no stored-token retrieval operation;
- requires the exact `ISSUE-DEVELOPMENT-RECOVERY-TOKEN` confirmation;
- requires a canonical regular SQLite file outside the repository, mode `0600`,
  in a canonical same-owner directory mode `0700`;
- refuses the configured active database whether selected through the ordinary
  runtime path or an explicit configuration path;
- verifies the SQLite header, integrity, foreign keys, exact Phase 3B migration
  ledger/checksum, recovery schema/indexes, and a one-row disposable-development
  fixture marker;
- refuses journal, WAL, and SHM sidecars; and
- prints a newly issued token once while persisting only its SHA-256.

The process-level tests confirm that production, active-database, unsafe-path,
permission, corrupt-header, corrupt-database, sidecar, missing-marker,
missing-schema, missing-ledger, and drifted-ledger refusals leave the target
unchanged. Development issuance does not alter the account credential.

### Additive migration 20260717121000

The ordered recovery migration is:

```text
database/migrations/20260717121000_account_recovery.sql
SHA-256: e675027dc26af20e35a3f292c7798a8121212b9add1fc82fc339ac72973c6728
```

It adds exactly one table, `account_recovery_tokens`, and two non-unique lookup
indexes. Each row contains an account foreign key, unique SHA-256 digest,
issuance/expiry timestamps, and nullable activation/use/invalidation timestamps.
Checks enforce timestamp ordering, require activation before use, and prohibit a
row from being both used and invalidated.

The SQL contains no `ALTER`, `DROP`, `DELETE`, `UPDATE`, `INSERT`, `REPLACE`,
legacy backfill, or table rebuild. Existing users, passwords, account states,
`auth_version` values, and legacy reset fields are untouched. The ordered runner
pins the filename/checksum, verifies the exact schema and indexes, requires the
new ledger to be empty immediately after apply, and compares every pre-existing
user value in the migration transaction.

### Runner staging evidence

The Phase 3B runner was exercised through migration `20260717121000` on this
disposable private staging fixture:

```text
/tmp/pageflow-phase3b-migration.7Iiv3O/app.sqlite
```

The directory is mode `0700`; the SQLite file is mode `0600`, 290,816 bytes, and
has this post-migration physical identifier:

```text
ff7e9db548bb307d8aa6e5936256d0d486568e64fc6d8b89c2dc1d4732197bfe
```

The runner apply and read-only verification passed. Independent read-only checks
of the resulting fixture report:

| Check | Result |
|---|---|
| `PRAGMA integrity_check` | `ok` |
| `PRAGMA user_version` | `0`, unchanged |
| Existing foreign-key violation baseline | `132`, unchanged |
| Account rows | `6` |
| Role counts | `2` administrator, `4` ordinary user |
| Phase 3B token rows | `0` |
| Ordered ledger rows | `4` through `20260717121000` |
| Phase 3B ledger checksum | Exact migration SHA-256 above |
| SQLite sidecars | None present |

The staging file is disposable test evidence under `/tmp`; it is not an active
database or recovery source and must not be used as one.

### Independent test evidence

The Phase 3B source-only gate is:

```bash
php tests/phase3b_recovery_static.php
php tests/phase3b_recovery_unit.php
php tests/phase3b_recovery_cli.php
```

Results:

- migration/service/static contract: **27 assertions passed**;
- service and SQLite unit/concurrency/prune behavior: **39 assertions passed**;
- hardened process-level development CLI: **21 assertions passed**; and
- independent Phase 3B total: **87 assertions passed**.

The separate `tests/phase3b_rate_limiter_unit.php` result is deliberately not
included in this total. Its 16 adapter assertions load the Phase 3C shared
`RateLimiter` and abuse/media schema, so they are cross-phase integration
evidence rather than part of the independent Phase 3B gate.

### Public and active rollout remain pending

No public request or consume route is connected, and no production delivery
adapter exists. The compatibility recovery page remains disabled with `503`.
Consequently, Phase 3B does not claim an end-user recovery HTTP pass or a usable
email/SMS reset workflow.

The active SQLite file was not migrated. Writing the active database is an
external-workspace operation requiring managed approval; the available
external-write approval quota did not permit that operation in this stage. This
is an execution-authorization blocker, not evidence that the active migration
ran or passed. Because Phase 3A is also still pending on active, both migrations
must remain ordered when active rollout is eventually authorized.

Before enabling recovery or applying Phase 3B active:

1. keep the public route and production delivery disabled;
2. stop application writers and confirm the exact active path, checksum,
   permissions, owner, open handles, and absence of SQLite sidecars;
3. confirm an independently verified SQLite-aware backup still corresponds to
   the unchanged active logical state, or create a new verified backup if the
   active database changed;
4. apply pending migrations in registry order, never Phase 3B ahead of Phase 3A;
5. run runner verification plus independent integrity, foreign-key, ledger,
   schema, row-count, account, and logical-content comparisons;
6. test request/consume concurrency and throttling on a private disposable
   fixture; and
7. add and review a real delivery adapter before changing the compatibility
   route from its contained `503` response.

### Phase 3B rollback and recovery

There is no destructive down migration.

- A failed staging apply is retained for diagnosis and replaced with a fresh
  private copy; individual schema statements are not reversed.
- A runner failure before commit must leave its transaction rolled back. Verify
  the pre-migration checksum and logical manifests before trying again.
- If a future active apply commits but acceptance fails before writers reopen,
  restore the verified backup to a different private filename, verify that
  restored copy independently, and repoint configuration only through an
  explicitly approved recovery operation. Never restore over the active file.
- If writes resume after migration, retain the additive token ledger and repair
  forward. Do not drop the table/indexes, rebuild `users`, clear legacy reset
  fields, or overwrite active data.
- Application rollback is compatible with retaining the empty additive ledger;
  the public route remains disabled until a reviewed delivery/throttle/runtime
  integration is complete.


---

## Phase 3C — abuse-control and private-media foundation

**Source status:** Completed in source and host-level tests
**Active migration status:** Pending operator application to the real private database
**Route rollout status:** Foundation available; route-by-route adoption remains explicit

### Scope

Phase 3C adds a shared SQLite-backed rate limiter, deployment-private HMAC-key
loading, canonical client-address handling, and a private image
validation/re-encoding service. It does not silently enable uploads or expose a
new public media route. Existing media references remain untouched.

| Component | Responsibility |
|---|---|
| `app/Security/RateLimiter.php` | atomic fixed-window limits for login, registration, recovery, comments, reactions, and messages |
| `app/Security/RateLimiterFactory.php` | reads a raw mode-`0600` key from a same-owner mode-`0700` directory outside the repository |
| `app/Http/ClientIdentity.php` | canonicalizes only the direct web-server peer address and deliberately ignores forwarded headers |
| `app/Media/ImageUploadService.php` | validates PHP upload state, filename, byte size, MIME, dimensions, container structure, active payload signatures, and copy integrity |
| `app/Media/FfmpegImageProcessor.php` | argument-array, shell-bypassed decoding and PNG re-encoding with bounded time, frames, dimensions, bytes, metadata, and protocols |
| `app/Media/StoredImage.php` | opaque private storage identifiers and fixed safe serving headers |
| `database/migrations/20260717122000_abuse_media.sql` | additive rate-limit and media ledgers |

### Additive migration 20260717122000

The migration checksum is:

```text
6e890f6c3816f135c1ed81c5940d66277841eaaecdd686b440be3b274ec2a35f
```

It creates only:

- `rate_limit_buckets`, which stores HMAC-derived opaque bucket keys and bounded
  timing/count state; and
- `media_assets`, which stores opaque identifiers and metadata for private
  originals and safe PNG derivatives.

The SQL contains no `ALTER`, `DROP`, `DELETE`, `UPDATE`, `INSERT`, `REPLACE`,
legacy backfill, or existing-table rebuild. The ordered runner verifies the
complete table, constraint, foreign-key, and index definitions and requires both
new tables to be empty immediately after migration.

### Configuration

`config/pageflow.example.php` now includes `rate_limit_secret_path`. The key must
be raw 32–4096 byte material in a canonical regular mode-`0600` file whose
immediate canonical directory is mode `0700`, same-owner, and outside the
repository. Trailing newlines and low-diversity material fail closed.

`pageflow_rate_limiter()` is lazy: ordinary requests do not read the key unless a
route explicitly consumes a rate-limit policy. This permits staged route rollout
without weakening the key boundary.

### Media controls

The media service accepts JPEG, PNG, or WebP only when the client extension,
Fileinfo MIME, image header, bounded dimensions, and exact container all agree.
It rejects traversal names, multiple extensions, PHP upload errors, oversized
files, excessive pixel counts, corrupt images, active/polyglot signatures, and
source mutation between validation and private storage.

Accepted files receive random 128-bit opaque identifiers. The original is stored
as a private `.bin`; FFmpeg decodes and re-encodes exactly one frame to a bounded
PNG derivative with metadata and chapters removed. Originals and derivatives are
mode `0600` beneath mode-`0700` private directories. No original client filename
or extension becomes a storage key.

### Source and host verification

The completed source-only commands are:

```bash
php tests/phase3c_static.php
php tests/phase3c_unit.php
php tests/phase3c_config_unit.php
php tests/phase3c_media_corpus.php
```

In the archive-completion environment:

- Phase 3C static contract: **46 assertions passed**;
- malicious media corpus and host capability: **21 assertions passed**;
- FFmpeg supported JPEG/PNG/WebP decoding and PNG encoding;
- all PHP files passed syntax lint; and
- a Python SQLite smoke database applied every ordered SQL migration through
  `20260717122000`, returned `PRAGMA integrity_check = ok`, had no foreign-key
  findings, preserved the seeded account row, and contained five exact ledger
  rows.

The PHP runtime available during archive completion did not include PDO SQLite,
so the PDO-backed Phase 3A/3B/3C unit and runner suites could not be rerun there.
They remain checked in and must be rerun on the target Linux machine, where the
uploaded development log reports their earlier successful execution.

### Rollout boundary

No real database was included in the handoff archive, so no active migration was
or could be applied during archive completion. Before running this source against
the real private database:

1. stop writers and create/verify a new SQLite-aware backup;
2. run `plan` through `20260717122000`;
3. apply the exact registered boundary with the runner's active confirmation;
4. run `verify`, `integrity_check`, the existing foreign-key baseline comparison,
   and the PHP Phase 3 tests; and
5. add route integrations one bounded workflow at a time, using the shared
   limiter/media services rather than route-local copies.

Production password-recovery delivery remains intentionally disabled until a
reviewed delivery adapter exists. Development token issuance remains CLI-only
and refuses the configured active database.
