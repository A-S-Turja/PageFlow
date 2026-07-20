# PageFlow Incremental Roadmap

**Status:** Proposed after Phase 0; no implementation is authorized yet
**Companion documents:** [Audit](pageflow-audit.md) · [Feature matrix](pageflow-feature-matrix.md)

## Roadmap outcome

Evolve Novel NEST into PageFlow without a destructive rewrite. Keep server-rendered PHP and SQLite, preserve every potentially useful record, make security/data integrity measurable, then migrate page families to a shared accessible interface.

The roadmap deliberately puts the following ahead of visual work:

1. Verified recovery point and private data boundary.
2. Critical account/upload/authorization containment.
3. Central request, session, CSRF, validation, and error controls.
4. Versioned data reconciliation.
5. Transactional circulation, inventory, and sales.
6. PageFlow design system and page-family migration.

## Non-negotiable delivery rules

- `db/nn_library.sqlite` remains authoritative until an approved, verified cutover says otherwise.
- Never delete, replace, rebuild, vacuum, “clean,” reseed, or restore over the active database without a quiesced application, verified backup, logical manifest, and explicit approval.
- Preserve the current database and all inactive SQLite files until provenance and retention are approved.
- Use additive migrations and compatibility reads first. Remove legacy columns/tables/routes only after reconciliation, observation, and rollback evidence.
- One bounded behavior change per pull request/change set where practical.
- Every state change requires authentication/authorization as applicable, CSRF, server validation, POST, transaction where multi-row, and POST/Redirect/GET.
- Do not expose exception details, local paths, SQL, secrets, hashes, or database contents to clients or logs accessible from the web.
- Keep business rules in small named services and SQL in focused repositories; do not introduce a major framework.
- Progressive enhancement only: links and forms must work without JavaScript; JavaScript may enhance dialogs, filtering, and convenience.
- No phase advances while its acceptance gate is red.

## Standard database backup and migration protocol

This protocol applies before **every** database-changing phase.

### Backup preflight

1. Announce a maintenance/write-free window and stop application writers.
2. Resolve the active database to one explicit canonical path; reject symlinks or an unexpected file.
3. Record file size, owner/mode, SHA-256, SQLite version, `user_version`, schema fingerprint, table row-count manifest, `integrity_check`, and the known foreign-key-violation baseline.
4. Create a timestamped backup with SQLite's online backup mechanism into a private directory outside the served document root. Until `public/` is the sole document root, that means outside the repository.
5. Set the private directory/file permissions to the minimum needed by the application/backup operator (normally directory `0700`, file `0600`).

Illustrative operator commands; exact paths must be configured and reviewed rather than copied blindly:

```bash
sqlite3 /absolute/private/path/nn_library.sqlite \
  ".backup '/absolute/private/backups/nn_library-YYYYmmdd-HHMMSS.sqlite'"

sqlite3 -readonly /absolute/private/backups/nn_library-YYYYmmdd-HHMMSS.sqlite \
  'PRAGMA integrity_check; PRAGMA foreign_key_check;'

sha256sum /absolute/private/backups/nn_library-YYYYmmdd-HHMMSS.sqlite
```

6. Verify the backup independently: nonzero expected size, `integrity_check=ok`, same schema fingerprint and aggregate row counts, and the same classified FK-violation baseline. Record the backup's own SHA-256; a SQLite-aware backup need not be byte-identical to the live file.
7. Perform a restore drill to a new temporary filename and run application read/integration tests against that copy. Never use the production filename for the drill.
8. Only after all verification passes may a migration begin.

### Migration execution

1. Apply the migration to a fresh backup-derived staging copy first.
2. Use an ordered migration ID and record it in `schema_migrations` only when its transaction commits.
3. For SQLite table rebuilds, create the new table, copy with explicit columns and validation, compare counts/constraints, then rename inside a controlled transaction. Never use `CREATE TABLE AS` for an authoritative schema.
4. Use `BEGIN IMMEDIATE` for inventory/money operations where concurrent writers must serialize; otherwise use the narrowest safe transaction.
5. Run integrity, relationship, row-count, invariant, query-plan, and application integration checks before reopening writes.
6. Retain the pre-migration backup and pre-cutover file according to an approved retention policy.

### Rollback

- Prefer forward fixes for a released additive migration when data has continued to change.
- During the maintenance window, if acceptance fails before writes reopen, close connections, preserve the failed migrated file under a diagnostic name, restore the independently verified backup to a new filename, verify it again, then atomically switch the configured path.
- Never copy a backup over an open SQLite file and never delete the failed file until the incident is resolved.
- A migration marked “irreversible” cannot rely on a down migration; its rollback is the verified whole-file restore plus code rollback.

## Test strategy introduced incrementally

| Layer | Purpose |
|---|---|
| Static | `php -l`, coding checks, forbidden raw mutation/GET patterns, missing asset/link checks |
| Unit | Validation, authorization policies, money/date rules, ID generation, status transitions |
| Repository integration | Temporary SQLite database built only from migrations; prepared queries, constraints, indexes |
| Service integration | Transactions, forced-failure rollback, stock contention, idempotency, orphan compatibility |
| HTTP | Anonymous/user/admin route status, CSRF, ownership, validation, PRG, duplicate submission |
| Security regression | Recovery takeover, admin creation, IDOR, upload corpus, session rotation/revocation, direct DB URL |
| Accessibility | HTML validation, automated axe-style scan, keyboard/focus/manual screen-reader checks |
| Visual/responsive | 320, 375, 768, 1024, and 1440 px; print views; reduced motion |
| Data migration | Pre/post schema fingerprint, counts, relationship/invariant manifest, compatibility comparison |

A small conventional test runner such as PHPUnit may be evaluated as a development dependency; adopting it is not adopting a major application framework. The first tests can also be plain PHP scripts if that keeps initial setup clearer.

## Phase plan

### Phase 0 — Audit and plan (complete)

**Delivered**

- Repository/page/auth/database/feature/security/accessibility map.
- Read-only database health and schema-drift report.
- PHP lint and controlled GET smoke test.
- This roadmap, the audit, and the feature matrix.

**Acceptance**

- Three requested documents exist and cross-reference evidence.
- Active SQLite SHA-256 is unchanged.
- No application/database implementation occurred.

**Rollback**

- Documentation-only; remove the three new docs if rejected. No database rollback is applicable.

---

### Phase 1 — Safety net and critical containment

**Goal:** Make it possible to work safely and prevent the four immediately exploitable release blockers from being reachable.

**Scope**

1. Quiesce writes; create, verify, manifest, and restore-test the first SQLite-aware backup outside the web root.
2. Add environment-specific configuration for private data/log/upload paths; secrets never enter source.
3. Establish `public/` as the only document root. Initially keep compatibility entry points or rewrites so existing URLs do not disappear unexpectedly.
4. Move/copy the authoritative database to private storage only after backup and logical equivalence checks; switch configuration, retain the original read-only during the observation window.
5. Add defense-in-depth web-server denies for SQLite, SQL, backup, log, environment, dot, and private-upload paths.
6. Remove hidden seeding from normal connection bootstrap. Preserve current rows; move sample generation to an explicit development-only fixture command that refuses production.
7. Temporarily disable unsafe password reset and public administrator creation until their replacements pass Phase 3.
8. Temporarily disable uploads or restrict them to a minimal safe image service; do not rely on filename/`accept` alone.
9. Install a production error boundary: generic response + private structured log/request ID; no raw PDO/path/stack output.
10. Add a minimal smoke/security harness and dependency/runtime preflight, including `mbstring` or a deliberate core-only replacement for `mb_strimwidth()`.

**Database migration**

- No logical schema change is required in this phase.
- If the database path changes, copy using SQLite backup semantics, verify logical equivalence, cut over through configuration, and keep the original intact.

**Acceptance criteria**

- Backup manifest and successful restore drill are documented.
- Direct HTTP requests for every `.sqlite`, `.db`, `.sql`, backup, log, and private-upload path return 404/403 and never stream bytes.
- Anonymous callers cannot invoke password replacement or create an admin.
- Upload attempts for PHP, double-extension, mismatched MIME, polyglot, oversized, corrupt, and collision cases are rejected or the feature is unavailable.
- A GET-only route sweep leaves the active database checksum/logical manifest unchanged, even when `books` is empty on a temporary test database.
- Production-mode failures reveal no local path, SQL, stack, or credential.
- News and home smoke tests complete without fatal/warning output.
- Existing useful public/authenticated/admin URLs have an explicit compatibility result (served, redirected, or intentionally unavailable with explanation).

**Tests**

- Direct-file URL corpus; path traversal cases.
- Empty-database bootstrap test proves no automatic seed/write.
- Error disclosure snapshot tests.
- Upload rejection corpus if uploads remain enabled.
- Backup restore/integrity/logical-manifest test on a copy.

**Rollback**

- Revert code/web configuration and switch the configured DB path back to the untouched original after verifying it.
- Do not restore over either database file; preserve the cutover copy for comparison.
- The unsafe endpoints remain disabled during rollback unless an explicitly approved emergency decision says otherwise.

---

### Phase 2 — Central request, session, authorization, CSRF, and validation foundation

**Goal:** Make every request pass through the same small set of understandable controls.

**Scope**

1. Add a single bootstrap for configuration, PDO, timezone, production error handling, security headers, and session initialization.
2. Configure strict sessions and cookie `HttpOnly`, `SameSite=Lax`, `Secure` when HTTPS, explicit lifetime/idle timeout, and cookie expiry on logout.
3. Regenerate session ID after login/privilege change; reload the current account/role/status from SQLite for protected requests.
4. Add `Auth`, `Csrf`, `AuthorizationPolicy`, validation/error-bag, `e()` escaping, URL/protocol validation, flash-message, and redirect helpers.
5. Convert state changes to POST-only action handlers with CSRF and POST/Redirect/GET. Remove destructive GET behavior, including logout.
6. Add resource-level policies for users, receipts, news, messages, books, authors, attendance, lends, and sales.
7. Add baseline security headers. Defer a strict CSP until inline handlers/styles are extracted, but start in report-only mode if practical.
8. Convert page families in bounded batches: authentication/account first, then user-owned actions, then administrator actions.

**Database migration**

- Add only an additive `account_status` field/table if approved (`active`, `disabled`, `locked`) and the initial `schema_migrations` ledger.
- Backfill all existing accounts to `active` inside a transaction; do not change roles or password hashes.
- Do not enable full FK enforcement yet; existing orphans must be classified in Phase 4.

**Acceptance criteria**

- Every mutation rejects GET and missing/invalid CSRF.
- Login rotates the session ID; logout invalidates server state and expires the cookie.
- A disabled/deleted/demoted user loses access on the next protected request.
- Every admin action has both route-level and resource-level authorization tests.
- Profile password update cannot blank profile fields.
- Invalid input returns field-linked errors and preserves non-secret input; passwords are never trimmed or echoed.
- All mutations use PRG; refreshing a result page does not repeat an action.
- Production responses include the approved baseline security headers.

**Tests**

- Anonymous/user/admin route matrix.
- Session fixation, stale-role, timeout, cookie, and logout tests.
- CSRF corpus for every action.
- IDOR cases across all resource IDs.
- Validation boundaries and contextual escaping/URL tests.

**Rollback**

- Revert code and additive account-status reads; leave the additive field/table in place if already released because it is harmless.
- If cutover fails before writes reopen, use the standard verified backup restore procedure.

---

### Phase 3 — Secure accounts, recovery, media, and abuse controls

**Goal:** Restore safe versions of features contained in Phase 1.

**Scope**

1. User registration only creates the `user` role. Admin creation becomes an authenticated, authorized invitation/bootstrap CLI workflow with an audit event.
2. Enforce server-side required fields, normalized/validated email and phone, password confirmation, passphrase-length policy, uniqueness feedback, and `password_needs_rehash()` on login.
3. Replace recovery with generic request responses, `random_bytes()` token, only a token hash in SQLite, short expiry, one-time consumption, account binding, and session invalidation. Delivery mechanism must be explicitly selected/configured; do not pretend to send email.
4. Add modest per-account and per-IP buckets/backoff for login, recovery, registration, comments/reactions, and messages.
5. Implement one upload/media service: upload error/size/MIME/dimensions, decode/re-encode allowlisted images, opaque generated name, collision-safe write, private original, safe derivative response with fixed content type and `nosniff`.
6. Migrate existing media paths by reference, not destructive file moves; quarantine unresolved/external references and retain fallbacks.

**Database migration**

- Add password-reset token hash/expiry/used-at fields or a separate reset-token table with indexes and one-use semantics.
- Add rate-limit storage only if an in-process/file alternative is not reliable for deployment.
- Add admin invitations and security audit events if approved.
- Preserve existing `reset_code`/`reset_expiry` until compatibility observation proves they are unused; do not reuse weak fields without migration.

**Acceptance criteria**

- Direct arbitrary-user reset attempts fail; tokens are random, hashed, scoped, expiring, and single use.
- Public registration cannot set or influence role.
- Existing valid password hashes continue to authenticate; weak new passwords are rejected by policy.
- Abuse tests trigger throttling without disclosing whether an account exists.
- Upload corpus rejects executable, polyglot, wrong MIME, corrupt, oversized, over-dimension, duplicate-name, and path-manipulation files.
- Uploaded media cannot execute and is served with the expected content type.

**Tests**

- End-to-end recovery happy/expired/reused/wrong-account/concurrent-token tests.
- Registration validation/uniqueness/race tests.
- Upload corpus and image-bomb/dimension tests.
- Rate-limit bucket and reset behavior tests.

**Rollback**

- Disable recovery/uploads/admin invitations while retaining additive tables and existing media references.
- Revert code; never remove tokens/media rows that may be needed for audit until retention approval.

---

### Phase 4 — Database governance and compatibility reconciliation

**Goal:** Establish a reproducible schema and classify every conflicting/invalid record before operational workflows change.

**Scope**

1. Generate a canonical baseline migration from the **active** schema, not `db/schema.sql`; archive the malformed file as historical evidence after approval.
2. Add a migration runner with ordered IDs, transaction discipline, dry-run/staging-copy support, and manifest output.
3. Decide and document authoritative models:
   - users and roles/account status;
   - `branch_entries` rather than legacy `attendance`;
   - one loan book/branch representation;
   - one branch inventory quantity source;
   - sale/order header and line items;
   - money stored as integer minor units;
   - comments/reactions/messages relationship and retention rules.
4. Classify 1,000 generated books, 132 declared amount orphans, and 56 inferred comment/reaction orphan relationships. Classifications may be retain/relink/archive, but never silent delete.
5. Create compatibility views/repositories or backfill maps so old and new records render consistently.
6. Add constraints and indexes only after violations are reconciled and query plans measured.
7. Enable `PRAGMA foreign_keys=ON` on every connection only after a staging copy passes all relationship checks.

**Proposed additive model direction**

- Keep legacy tables during transition; add normalized tables rather than risky in-place semantic reuse where necessary.
- `loans`: user, book, branch, checkout/due/returned timestamps, status, renewal count, version/idempotency key.
- `inventory`: `(book_id, branch_id)` key and authoritative available/total counts with nonnegative checks.
- `orders` + `order_items`: order-level payment/reference/total and item-level book/quantity/unit-price-in-cents.
- `audit_events`: actor, action, resource type/id, timestamp, request ID, minimal non-secret metadata.
- Use explicit foreign keys, indexes, `CHECK` constraints, and unique operation identifiers.

**Acceptance criteria**

- A fresh temporary database can be built deterministically from migrations with no request-time schema/seed writes.
- A production backup copy migrates with unchanged counts except explicitly approved backfills/classifications.
- Every pre-existing loan, entry, message, news item, comment/reaction, amount, inventory association, and future sale can be accounted for in a reconciliation report.
- No record is deleted by migration.
- Foreign-key check and domain invariants are either clean or each retained exception is deliberately represented outside authoritative tables.
- Critical query plans use intended indexes without speculative index proliferation.
- Application compatibility reads return equivalent results before cutover.

**Tests**

- Migrate fresh, current-copy, and interrupted-migration cases.
- Row-by-row ID mapping/count/hash manifests without logging sensitive values.
- Constraint, foreign-key, uniqueness, money conversion, and query-plan tests.
- Old/new compatibility comparison for lends, attendance, inventory, news activity, and messages.

**Rollback**

- Additive tables remain unused if code is reverted.
- Before write cutover, restore the verified pre-migration backup if any manifest/invariant fails.
- After dual-writing begins, use a planned forward repair; never drop either side during the observation window.

---

### Phase 5 — Transactional circulation and branch inventory

**Goal:** Deliver the strongest missing library workflow: correct checkout, return, renewal, due date, availability, and overdue status.

**Scope**

1. Server-side checkout validates active account, book, branch, availability, loan policy, and duplicate request.
2. In one `BEGIN IMMEDIATE` transaction: reserve/decrement availability, create loan, append audit/activity event, commit; any failure rolls back all effects.
3. Return validates ownership/admin permission and transition; records returned timestamp and restores inventory exactly once.
4. Renewal extends due date only when policy allows and no blocking hold exists later; enforce maximum renewal count.
5. Compute overdue from due/return timestamps and configurable policy; avoid cron dependence for basic display.
6. Replace both current lending implementations through compatibility adapters; preserve old URLs until verified redirects.
7. Make branch inventory authoritative and derive catalogue totals; eliminate independent editable stock fields only after observation.

**Database migration**

- Backfill reconciled current lends into the authoritative loan model while retaining legacy rows and mapping IDs.
- Backfill inventory using the approved source/reconciliation rule; unresolved stock becomes an explicit review state, not guessed data.
- Add operation/idempotency keys and transition/quantity constraints.

**Acceptance criteria**

- Checkout, return, and renewal have explicit allowed/forbidden transition tests.
- Two concurrent checkouts for the last copy produce one success and one clean failure; inventory never becomes negative.
- Replayed checkout/return creates one logical operation and one inventory effect.
- Forced exceptions at every multi-write step leave loan/inventory/audit state unchanged.
- Current 12 loan records remain visible with correct book/branch after migration.
- User profile/statement and admin lending show the same authoritative status/dates.

**Tests**

- Transaction fault injection, concurrency, idempotency, date/timezone, overdue, renewal-limit, authorization, and inventory invariant tests.

**Rollback**

- During dual-read/dual-write observation, switch reads back to compatibility repositories; retain normalized rows/maps.
- Before writes reopen after migration, use full verified backup restore on invariant failure.

---

### Phase 6 — Sales, receipts, profiles, messages, and news consistency

**Goal:** Repair adjacent core workflows on top of governed data/services.

**Scope**

1. Sales: server-calculated integer-cent totals, order header/items, transactional inventory decrement, unique payment/operation reference, PRG/idempotency.
2. Receipts: authenticated ownership or explicit admin policy, non-enumerable public reference if needed, correct multi-item rendering, minimal PII.
3. Statements/profile: one active dashboard/editor, no GET writes, consistent loan/order/entry/activity histories, accessible print views.
4. Messaging: use user ID as identity; branch from database; user conversation/inbox; admin reply/read state; authorization per conversation.
5. News: remove runtime dependency ambiguity, eliminate N+1 counts, constrain reactions, preserve comments/replies, define owner/admin edit/delete policy and orphan retention.
6. Retire obsolete profile/book/admin-password/attendance routes only after compatibility telemetry/tests and explicit approval.

**Database migration**

- Backfill any future legacy sales into orders/items; current `buy` is empty, which reduces present migration risk but does not remove the need for compatibility.
- Add unique reaction `(news_id,user_id)`, message/conversation relationships, indexes, and approved foreign-key behavior after orphan classification.
- Preserve legacy amount/rating data; do not treat the amount ledger as real payment without product/legal definition.

**Acceptance criteria**

- Multi-book totals equal the sum of item quantity × unit price exactly; receipt shows all items once.
- Another user's receipt returns 403/404; admin access is permission-tested and audited.
- Profile GET is read-only and password/profile actions cannot interfere.
- Users can see only their conversations and replies; admins see only authorized scope.
- News renders without fatal errors, reaction type is constrained, and one user has at most one reaction per item.
- Every legacy route has a tested compatibility outcome before retirement.

**Tests**

- Money rounding, order/idempotency/stock rollback, receipt IDOR, profile action isolation, conversation ownership, news pagination/N+1 query-budget, and print tests.

**Rollback**

- Keep compatibility reads and legacy tables during observation; revert routes/services without dropping new data.
- Restore the pre-migration backup only before post-cutover writes reopen; otherwise forward-reconcile.

---

### Phase 7 — PageFlow design system and public/auth/user page migration

**Goal:** Create the PageFlow identity and shared accessible shell after security and core data behavior are stable.

**Scope**

1. One layout with skip link, header, semantic nav, main, footer, flash/error summary, current-page state, and text-based PageFlow wordmark.
2. One versioned CSS file with contrast-tested tokens for color, typography, spacing, sizing, radii, shadows, focus, breakpoints, and print.
3. Reusable components: link/button, field, fieldset, alert, badge, card, table wrapper, pagination, empty state, confirmation dialog.
4. Minimal progressive JavaScript for enhanced confirmation/disclosure only; no JS-only navigation or submission.
5. Migrate in small page families:
   - shell + home/about/contact;
   - login/register/recovery;
   - catalogue/details/authors/news;
   - profile/history/statement/receipt/messages.
6. Remove copied inline CSS/handlers only as each page passes parity/accessibility tests.

**Database migration**

- None expected. Media-reference normalization from Phase 3 may continue additively.

**Acceptance criteria for every migrated page**

- 320–1440 px without page-level horizontal overflow, except an explicitly labelled/keyboard-usable table scroller.
- Full keyboard path and visible high-contrast `:focus-visible` ring.
- One `h1`, semantic landmarks, skip link, logical heading/order.
- Every control has a programmatic label; groups have fieldset/legend; errors and help are associated.
- WCAG AA contrast at all token/gradient endpoints; status never relies on color alone.
- Meaningful or intentionally empty image alternatives.
- Reduced-motion disables parallax, 3D rotation, and nonessential animation.
- Alerts/errors are announced and focus is managed.
- HTML validator and automated accessibility scan report no serious/critical issue.
- Core tasks work with JavaScript disabled.

**Tests**

- Component/unit snapshots, HTML validation, automated accessibility, manual keyboard/screen-reader, responsive/zoom, reduced-motion, and print regression.

**Rollback**

- Migrate one route family at a time behind a small configuration switch or reversible template selection. Revert that family to the old view; do not revert secured controllers/services.

---

### Phase 8 — Administrator PageFlow, audit trail, reports, and exports

**Goal:** Give staff a consistent, efficient, accountable interface.

**Scope**

1. Migrate users, accounts, books, authors, branches, attendance, inventory, loans, sales, news, and messages to shared PageFlow admin components.
2. Build real branch CRUD separate from branch-entry management.
3. Add privileged audit events for authentication, role/status, destructive actions, inventory, circulation, sales, news moderation, and backup/migration operations.
4. Add paginated/filterable dashboards using server-side aggregate queries with measured indexes.
5. Add CSV export for scoped non-secret administrative datasets; stream with correct escaping/content type and log the export.
6. Replace bulk actions with explicit selection count, CSRF, typed command, confirmation, authorization, transaction, and result summary.

**Database migration**

- Add/index audit events and any approved branch metadata; no destructive cleanup.

**Acceptance criteria**

- Every admin module has pagination, filters, accessible responsive table/action controls, empty/error states, and policy tests.
- Dashboard figures reconcile with authoritative source queries.
- CSV resists spreadsheet-formula injection, respects permission/scope, and does not export hashes/tokens/private fields.
- Audit events are append-oriented, minimal, searchable by authorized admins, and cannot be modified through the UI.
- Branch management and branch-entry management are separate and clearly named.

**Rollback**

- Revert admin views/controllers while retaining append-only audit records and additive metadata.

---

### Phase 9 — Evaluated enhancements only

Add one feature at a time after its prerequisite data model and tests are green.

Recommended order:

1. Favorites/reading list.
2. In-app notification center for due/overdue/hold/message events.
3. Holds/reservations/waiting list.
4. Configurable fine policy only after a real policy owner, currency, waiver, payment, and dispute rules exist.
5. Simple category/activity recommendations.
6. Granular permissions only when actual staff roles require them.
7. Dark theme last, from the same tested tokens/components.

Each feature gets its own migration, authorization model, privacy review, acceptance tests, and rollback path. No AI service is required.

## Proposed feature ranking

Legend: effort, database impact, and security risk are relative (`Low`, `Medium`, `High`). “Maintenance impact” describes the long-term effect if the feature is implemented cleanly; it is not an excuse to skip a safety control.

| Proposal | User value | Effort | DB impact | Security risk | Maintenance impact | Priority | Recommendation/dependency |
|---|---|---:|---:|---:|---|---|---|
| Verified backup/restore + migration ledger | Very high | Medium | High | Medium | Strongly improves | P0 | First prerequisite; test only on copies before cutover |
| Private document root/data paths | Very high | Medium | Low | Low | Improves | P0 | Immediate release containment |
| Secure recovery/admin provisioning/uploads | Very high | Medium–High | Medium | High | Improves when centralized | P0 | Replace unsafe paths before re-enabling |
| CSRF/session/authz/validation foundation | Very high | Medium | Low | Medium | Strongly improves | P0 | Required for every later write feature |
| Proper checkout/return/due-date workflow | Very high | High | High | High | Medium burden | P1 | After loan/inventory reconciliation |
| Per-branch authoritative inventory | Very high | High | High | High | Improves by removing three sources | P1 | Required for checkout, holds, sales, availability |
| Better search/sort/filter/pagination | High | Medium | Low–Medium | Low | Low burden with shared query objects | P1 | Early visible win after bootstrap; add measured indexes |
| Account status controls | High | Low–Medium | Medium | Medium | Low burden | P1 | Supports revocation/abuse response |
| Administrative audit log | High | Medium | Medium | Medium | Medium retention burden | P1 | Before broad admin changes/exports |
| Transactional sales + correct receipts | High | High | High | High | Medium burden | P1 | Integer cents, order/items, ownership, idempotency |
| Overdue status | High | Medium | Medium | Medium | Low burden if derived | P1 | Derive from authoritative loans/due dates |
| Improved message conversations | High | Medium | Medium | Medium | Medium moderation/retention burden | P2 | Requires identity/branch ownership model |
| Dashboard reports | High | Medium | Low–Medium | Low–Medium | Medium query/test burden | P2 | Only from reconciled authoritative sources |
| CSV export | Medium–High | Low–Medium | Low | Medium | Low burden | P2 | Permission/privacy/formula-injection review |
| Favorites/reading lists | Medium | Low | Medium | Low | Low burden | P2 | Safe small enhancement after account/catalogue foundation |
| Activity history | Medium | Medium | Medium–High | Medium | Medium retention/privacy burden | P2 | Build from audit/domain events; define retention/privacy |
| Notification center | Medium–High | Medium–High | High | Medium | Medium–high event/retention burden | P2 | Start in-app; depends on domain events |
| Holds/reservations/waiting lists | High | High | High | High | High policy/concurrency burden | P2 | Depends on authoritative inventory/circulation and policy |
| Configurable fines | Context-dependent | High | High | High | High policy/support burden | P3/defer | Needs approved policy, money, waiver/dispute rules |
| Simple recommendations | Medium | Low–Medium | Low–Medium | Low–Medium | Low burden | P3 | Category/activity rules; opt out; no AI needed |
| Granular admin permissions | Context-dependent | High | High | High | High ongoing policy burden | P3/defer | Add only for demonstrated staff-role needs |
| Dark theme | Low–Medium | Medium | None | Low | Medium visual-test burden | P3 | After accessible light theme/components |
| Major framework/SPA/microservices | Low now | Very high | High | High | High migration/operations burden | Do not add | No concrete benefit justifies migration risk |

## Architecture decisions requiring owner approval before affected phases

1. Private production data/backup directory and deployment document root.
2. Account recovery delivery mechanism and administrator bootstrap/invitation owner.
3. Which catalogue rows are generated samples versus useful records; retention/classification only, not deletion yet.
4. Treatment of the 132 declared and 56 inferred orphan relationships.
5. Authoritative inventory reconciliation rule for `stock`, `amount`, and `book_branches.amount`.
6. Loan compatibility/backfill rule for legacy and newer columns.
7. Whether “amounts” is a real financial ledger or a prototype score/balance.
8. Currency and integer-minor-unit policy for sales/fines.
9. Retention/privacy rules for messages, activity, audit events, and inactive databases.
10. Whether Composer/PHPUnit and a small front controller are acceptable tooling/structure choices.

## Phase 1 approval checklist

Approval to begin Phase 1 should explicitly cover only:

- creating and verifying a private backup;
- adding a private/public deployment boundary;
- containing unsafe reset/admin/upload endpoints;
- removing request-time seeding without changing existing rows;
- adding production-safe errors and a minimal test/runtime preflight.

It does **not** authorize data cleanup, schema normalization, feature redesign, route deletion, visual redesign, or Phase 2+ work.
