# PageFlow Phase 0 Audit

**Audit date:** 2026-07-17
**Repository:** Novel NEST
**Proposed product name:** PageFlow
**Phase status:** Complete; awaiting approval for Phase 1

## Executive conclusion

Novel NEST contains a useful server-rendered PHP/SQLite library application, but it is **not safe to expose publicly in its current form**. The useful foundation is worth preserving: hashed passwords, prepared statements in most request paths, role-gated admin pages, catalogue/author/news views, per-branch inventory data, lending/sales/history concepts, and a compact technology stack that a student developer can understand.

Release is blocked by four critical issues:

1. The password-recovery endpoint permits an unauthenticated caller to replace an arbitrary account password.
2. Public registration can create an administrator by using a source-visible shared secret that the form itself discloses.
3. The documented deployment serves the repository root, making SQLite and SQL files directly downloadable.
4. Upload handlers accept arbitrary content under attacker-controlled filenames in web-accessible locations.

Systemic CSRF exposure, destructive GET actions, receipt IDOR, stored attribute injection, session fixation, missing transactions, conflicting lending/inventory models, absent migration/backup controls, and existing orphaned records are also release blockers.

The safest path is an evolutionary plain-PHP refactor. Do not rewrite the application or rebuild the database. First preserve and secure the existing system, then reconcile its data model, then migrate page families into a shared PageFlow layout.

## Scope and audit method

The audit covered:

- 34 root PHP routes, `includes/db_connect.php`, both SQL files, the README, all repository asset paths, and all four SQLite-named files.
- Public, authenticated-user, and administrator route/navigation mapping.
- Authentication, sessions, authorization, validation, upload, CSRF, output, SQL, transaction, and direct-object-access review.
- Read-only SQLite schema, integrity, relationship, index, query-plan, version, and aggregate row-count checks.
- Static link/asset analysis, duplicate/dead-file analysis, PHP syntax validation, and a controlled unauthenticated GET smoke test.
- Responsive design, semantic HTML, keyboard, focus, labels, image alternatives, contrast, motion, feedback, and maintainability review.

Safety controls used during the audit:

- SQLite inspection used `sqlite3 -readonly`; malformed schema validation used an in-memory database.
- No state-changing form, authenticated write workflow, migration, schema change, cleanup, seed, or backup/restore operation was executed.
- Smoke-test sessions were isolated under `/tmp`; the active database SHA-256 was compared before and after and remained unchanged.
- Findings report schema metadata and aggregate counts only. No password hash, personal record, message, transaction detail, or other database row content is reproduced here.

### Audit limitations

- Authenticated mutation workflows were assessed statically, not executed against the live database.
- Accessibility findings are source-based; browser, screen-reader, keyboard, zoom, and device testing is required as pages are migrated.
- No production web-server configuration exists in the repository, so deployment controls could not be validated.
- There is no automated test suite or version-control history available in this workspace. The `.git` directory present here is not a usable repository.

## Current system snapshot

| Area | Current state |
|---|---|
| Architecture | Top-level PHP files each combine request handling, SQL, authorization, HTML, CSS, and occasional JavaScript |
| Shared code | One database include; no shared layout, validation, CSRF, authorization policy, error handler, upload service, or transaction service |
| Database | Active SQLite file at `db/nn_library.sqlite`; connection opens read-write on every database-aware request |
| Styling | 33 embedded `<style>` blocks and 445 inline `style=` attributes; referenced shared stylesheet is absent |
| Forms | 55 forms; no CSRF implementation found |
| Tests | None found |
| Migrations/backups | None found; SQLite `user_version=0` |
| Runtime audited | PHP CLI 8.5.4; SQLite 3.46.1; PDO SQLite available; `mbstring` absent |

Current request flow:

```text
browser
  -> individual top-level .php page
       -> session/auth checks repeated per file
       -> SQL and business rules embedded in page
       -> includes/db_connect.php
            -> db/nn_library.sqlite
            -> hidden 1,000-book seed when books is empty
       -> page-specific HTML + embedded CSS/JS
```

This works for a classroom prototype, but cross-cutting fixes currently have to be repeated across dozens of files, which has already produced inconsistent sessions, duplicate pages, conflicting schemas, and visual forks.

## Functionality that must be preserved

Preserve data and user value, not every current implementation detail:

- Password-hashed user accounts, login/logout, sessions, user/admin roles, profile fields, library IDs, and current rating data.
- The complete catalogue, author records, categories/types, cover assets, PDF-availability metadata, search/filter concepts, and book details.
- Both legacy and newer lending, purchase, per-branch inventory, attendance, amount-ledger, receipt, statement, news, reaction, comment, and message data until reconciled by verified migrations.
- Admin views for users/admins, books, authors, attendance, lending, sales, news, messages, and current dashboard navigation.
- The public home, books, authors, news, contact/branch list, about, registration, and login experiences.
- Existing useful prepared-statement and output-escaping patterns.
- All four SQLite-named files until provenance is confirmed, even though only one is active.
- The 1,000 generated sample-book rows until they are explicitly classified; they must not be silently deleted as “test data.”

See [pageflow-feature-matrix.md](pageflow-feature-matrix.md) for the exhaustive route and capability classifications.

## Page and route map

Status terms can be combined: **working** means the observed read path functions; **partial** means incomplete or internally inconsistent; **broken** means a known runtime/logic failure; **duplicated/obsolete** means another route is active; **security risk** means it must not be considered production-ready; **unknown** means a write path was deliberately not run.

### Public and authenticated-user routes

| Route | Purpose | Audit status |
|---|---|---|
| `index.php` | Landing page and public counters | Partial; GET renders, but logs warnings and uses inaccessible clickable divs |
| `about.php` | Static project/team page | Working read path; responsive/accessibility and missing-style issues |
| `login.php` | Password login | Partial, security risk; good hash verification, weak session/abuse controls |
| `logout.php` | Session logout | Working, security risk; state change is a GET |
| `register.php` | User/admin registration | Partial, critical security risk |
| `forgot_password.php` | Account recovery | Broken, critical security risk |
| `books.php` | Catalogue, filters, PDF filter, details, branch stock | Partial; no pagination, conflicting stock fields, PDF URL schema gap |
| `book.php` | Older details/buy/lend/delete page | Broken, duplicated, obsolete, security risk |
| `authors.php` | Author search/list/details/book links | Working/partial; N+1 queries and accessibility defects |
| `news.php` | News search/list/details/reactions/comments | Broken in audited runtime; partial/security risk after extension issue is fixed |
| `contact.php` | Static branch contacts and user messages | Partial; messaging identity/reply flow is broken |
| `profile.php` | User dashboard and histories | Partial, security/data-integrity risk; writes rating on GET |
| `profile_update.php` | Active profile/password editor | Partial, security risk; unsafe media URL/upload and weak validation |
| `update_profile.php` | Older profile/dashboard/funds page | Duplicated, obsolete, security risk |
| `statement.php` | Authenticated printable account statement | Partial; newer lend rows do not resolve through legacy columns |
| `receipt.php` | Purchase receipt | Partial, critical IDOR/privacy risk |
| `languages.php` | Empty placeholder | Obsolete/dead |

### Administrator and internal routes

| Route | Purpose | Audit status |
|---|---|---|
| `admin.php` | Admin navigation dashboard | Working guard, partial markup/analytics |
| `users.php` | User list/search/pagination/actions | Partial; selected-delete flow is broken |
| `update_user.php` | Admin user editor | Partial/security risk |
| `delete_user.php` | Single/all user deletion | Partial/security and integrity risk |
| `admin_list.php` | Administrator list/search | Working/partial |
| `admin_books.php` | Book CRUD and branch inventory | Partial/security and integrity risk; search is ignored |
| `admin_authors.php` | Author CRUD/bulk actions | Partial/security and integrity risk |
| `edit_author.php` | Active author editor | Partial; duplicates an unused edit handler |
| `admin_branches.php` | Attendance CRUD despite its filename | Partial, misnamed, duplicated |
| `admin_attendence.php` | Older attendance CRUD | Duplicated/obsolete; spelling error retained in filename |
| `lend.php` | Admin lending add/edit/list | Partial; no checkout/return transaction or stock effect |
| `sales.php` | Admin sale add/list | Partial; incorrect multi-book totals and no stock effect |
| `admin_news.php` | News add/search/detail/delete | Partial/security risk |
| `admin_news_edit.php` | Owner-admin news edit | Partial/security risk |
| `admin_messages.php` | Message search/filter/reply | Partial; no user conversation/inbox |
| `admin_password.php` | Older staged admin registration | Obsolete/unreachable, critical design risk |
| `delete_news.php` | Empty placeholder | Obsolete/dead |
| `includes/db_connect.php` | Database bootstrap | Security/data-integrity risk due hidden writes and raw errors |

## Authentication and authorization map

1. `register.php` creates either a user or administrator. Administrator creation relies on a shared secret embedded in source and exposed by the interface. The user password confirmation value is read but never validated.
2. `login.php` selects by username or email, uses `password_verify()`, and stores `user_id`, `role`, `name`, and `unique_id` in the session.
3. `index.php` trusts the stored role and exposes user/admin navigation.
4. User-private routes (`profile.php`, `profile_update.php`, `statement.php`) require only a session `user_id`.
5. Admin routes compare the session role with `admin`; they do not reload current role/account status from the database, so demotion or account disabling would not revoke an existing session.
6. `logout.php` clears and destroys the session but does not expire the cookie and is invoked by GET.

Specific flow defects:

- No session ID regeneration occurs after successful authentication.
- Cookie flags, strict session mode, idle/absolute expiry, and re-authentication rules are not configured centrally.
- `book.php` and `register.php` read `$_SESSION` without starting a session.
- `contact.php` expects `user_name` and `admin_id`, but login sets neither key.
- Profile name changes do not update the session name.
- No account status field, permission model, login throttling, recovery throttling, or authentication audit log exists.

## Database audit

### Database inventory and authority

| File | Size | Role |
|---|---:|---|
| `db/nn_library.sqlite` | 233,472 bytes | **Authoritative active database**; only path referenced by application code |
| `db/your_db_file.sqlite` | 28,672 bytes | Inactive legacy subset: empty users/entries and 22 branches |
| `your_db_file.sqlite` | 12,288 bytes | Inactive incomplete legacy file: only an empty `branch_entries` table |
| `db.sqlite` | 0 bytes | Empty placeholder |
| `db/schema.sql` | 2,577 bytes | Malformed and stale schema definition |
| `db/books_sample.sql` | 9,758 bytes | Entirely commented-out, no-op sample file |

`includes/db_connect.php:3-5` is the only SQLite DSN and resolves unambiguously to `db/nn_library.sqlite`. No code references the other three database files.

The inactive files are not candidates for deletion during stabilization. Their provenance must first be documented and a verified archive retained.

### Active database health and contents at aggregate level

- `PRAGMA integrity_check` returns `ok`: SQLite page/B-tree integrity is sound.
- `PRAGMA foreign_keys` returns `0`: relationship enforcement is disabled.
- `PRAGMA user_version=0` and `application_id=0`: there is no migration/version ledger.
- Journal mode is `delete`; there are no triggers or views.
- There are 16 application tables and no explicit application-created indexes. Only uniqueness/primary-key autoindexes exist.
- There are no `CHECK` constraints or `STRICT` tables.

| Table | Rows | Table | Rows |
|---|---:|---|---:|
| `users` | 6 | `authors` | 60 |
| `books` | 1,001 | `book_branches` | 67 |
| `branches` | 22 | `branch_entries` | 4 |
| `lend` | 12 | `buy` | 0 |
| `amounts` | 134 | `attendance` | 0 |
| `messages` | 5 | `news` | 3 |
| `news_comments` | 30 | `news_reacts` | 15 |
| `cart` | 0 | `admins` | 0 |

The active database audit fingerprint remained unchanged before and after validation:

```text
SHA-256: 21c9752de031f2e1a581bd08e16e6bf8ed7a6c5b9339933eba825fb23a629a3d
Size:    233472 bytes
```

### Relational-integrity findings

`PRAGMA foreign_key_check` reports 132 declared violations, all in `amounts.user_id -> users.id`.

Manual checks of intended but undeclared relationships found:

- 20 comments reference absent news records.
- 20 comments reference absent users.
- 8 reactions reference absent news records.
- 8 reactions reference absent users.
- No tested orphan was found in the remaining book/author, active lend, branch inventory, branch entry, message, cart, or sale relationships.

The likely cause is parent-only deletion while foreign-key enforcement is disabled. This is an inference from the current schema and delete handlers, not a claim about historical intent. These records must be classified and preserved before any repair; do not silently cascade-delete them.

### Schema defects and drift

`db/schema.sql` cannot build a database. A `CREATE TABLE branch_entries` statement begins inside the `users` column list at line 8, and an `email` column is spliced after that nested statement at line 17. In-memory validation fails with a parse error near the first nested `CREATE`.

The file also omits live fields and tables used by PHP, including user reset/rating fields, author contact/ID fields, book PDF/amount fields, newer lend/buy fields, `branch_entries`, `book_branches`, `cart`, `messages`, `news_comments`, and `news_reacts`.

The README statement that the database auto-generates is inaccurate. A missing database file can be created by PDO, but the connection immediately queries a nonexistent `books` table; no code applies `schema.sql`.

### Hidden seeding and preservation risk

`includes/db_connect.php:11-31` counts books on every database-aware request. If the table is empty, it inserts a default author if needed and then 1,000 randomized books, without a transaction or concurrency guard.

The active database contains exactly 1,000 rows matching that generator's complete signature plus one other book. Consequences:

- Normal reads can perform hidden writes.
- “Delete all” or “reset” from `admin_books.php` empties the table; the next unrelated request silently reseeds it.
- Parallel requests can seed more than once; a partial failure can leave an incomplete permanent set.
- Generated types/authors/prices/stocks are non-deterministic.
- The no-op `books_sample.sql` does not perform the advertised reload.

Remove this behavior only after a verified backup and explicit fixture/migration plan. Do not delete its current output during Phase 1.

### Conflicting operational models

- Admin lending writes `lend.book_id`/`branch_id`; the legacy user flow and profile/statement read `lend.books`/`branch`. All 12 current lends use the newer IDs, so current user histories cannot resolve their book titles through the legacy join.
- `books.stock`, `books.amount`, and `book_branches.amount` compete as inventory sources. Most books have no branch rows, and the few mapped books do not reconcile `stock` with branch sums.
- Admin sales writes one row per selected book but repeats the entire order total and payment ID on every row. Receipts fetch only the first matching row.
- `attendance` is legacy/empty while `branch_entries` is active.
- `admins` and `cart` are empty and have no active application consumer.
- The branch contact page hard-codes the same 22 branches that are stored in SQLite.
- Monetary values use floating-point `REAL`, which is unsuitable for authoritative currency calculations.

### Missing indexes and durability controls

Common lookups on lends, sales, amounts, comments, reactions, attendance, receipt identifiers, foreign-key columns, and ordered timelines use full scans or temporary sort B-trees. Indexes should be added only through measured versioned migrations after orphan/data-model reconciliation.

No transaction API is used. Multi-write book/inventory, sale, attendance/rating, news/rating, profile amount, and seed operations can commit partially.

## Security findings

### Critical — block any public release

| ID | Finding | Evidence | Required direction |
|---|---|---|---|
| SEC-01 | Arbitrary unauthenticated password reset/account takeover | `forgot_password.php:30-52` trusts a posted user ID and new password without a bound reset proof | Disable or replace with random one-time token hashes, expiry, generic responses, throttling, and session invalidation |
| SEC-02 | Anonymous administrator creation | `register.php:7-35, 223-226`; `admin_password.php:6-43` contains a second obsolete shared-secret flow | Remove public role selection; bootstrap/invite admins through an authenticated, audited path |
| SEC-03 | Database and SQL files are web-downloadable under documented setup | `README.md:111-124`; DB is beneath served repository root; no deny rules/public boundary | Make `public/` the only document root; move DB/backups/private uploads outside it; add explicit deny tests |
| SEC-04 | Arbitrary unsafe uploads, conditionally leading to code execution | `register.php:50-53`, `profile_update.php:25-29`, `admin_books.php:19-24, 76-81` | Central upload service, byte/MIME/dimension checks, decode/re-encode images, random names, non-public storage, fixed response content type |

### High

| ID | Finding | Evidence/impact |
|---|---|---|
| SEC-05 | No CSRF defense across 55 forms | Every account/admin mutation is forgeable; multiple deletes and logout also mutate via GET |
| SEC-06 | Receipt IDOR and privacy disclosure | `receipt.php:3-12, 34-44` has no login, ownership, or role check |
| SEC-07 | Stored attribute injection/XSS | Arbitrary profile photo URL is stored in `profile_update.php:22-24` and emitted without attribute escaping in `profile.php:165` |
| SEC-08 | Session fixation/hardening and stale privilege | No ID rotation/cookie policy/timeouts; admin role is trusted indefinitely from session |
| SEC-09 | Weak/absent server validation | Registration does not compare confirmation or enforce password/email policy; profile changes accept trivial passwords |
| SEC-10 | No rate limiting/abuse protection | Login, recovery, registration, comments, reactions, and messages can be automated without backoff |
| SEC-11 | No transactions | Partial book/inventory, sale, attendance/rating, news/rating, and seed writes are possible |
| SEC-12 | Inventory/price trust and replay | Purchases/lends do not atomically validate/decrement stock; sales trusts client total and payment ID; no idempotency |
| SEC-13 | Connection side effects and error disclosure | Database include seeds data on reads and returns raw connection errors; registration can expose PDO errors |
| SEC-14 | Duplicate submissions | Most POST handlers render directly instead of POST/Redirect/GET; refresh can repeat money/inventory/rating actions |
| SEC-15 | Profile corruption on password POST | Generic POST handler in `profile.php:16-34` and `update_profile.php:16-33` can blank profile fields before password handling |

### Medium and positive foundations

- Prepared statements are used for nearly all request-controlled SQL. The few interpolations found are integer-cast or fixed-clause choices; repositories should still standardize parameter binding.
- `htmlspecialchars()` is widely used, but escaping is inconsistent by context and a few critical attributes are unescaped.
- Passwords are created with `password_hash()` and checked with `password_verify()`; aggregate inspection found recognized password-hash formats, not plaintext.
- No central CSP, frame protection, nosniff, referrer, or permissions policy exists. Extensive inline CSS/JS currently prevents a strong CSP.
- Reaction and lend-status values are not server allow-listed or constrained in SQLite.
- There is no account-status control, privileged audit log, or authorization policy layer.

## Functional and data-integrity defects

- The active catalogue route has no buy/lend actions; those actions exist only in unlinked `book.php`, which never starts a session and handles mutation after emitting HTML.
- `profile.php` recalculates and writes rating on every GET, conflicting with incremental rating writes elsewhere.
- Password changes can blank profile fields in two legacy handlers.
- Current lend records use newer columns, while user history/statement pages read legacy columns.
- Book/PDF records can be flagged as PDF-capable, but the live schema has no `pdf_url` field and admin has no PDF upload/link control. Four current books are marked PDF-capable, so details can access an undefined key.
- Admin book search constructs a filter but never applies it.
- The public book list fetches/renders all 1,001 books; the smoke response was about 949 KB before assets.
- User selected-delete UI posts a shape its handler does not implement.
- `admin_branches.php` is attendance management, not branch management; no branch CRUD exists.
- Attendance pages contain nested forms, which browsers repair unpredictably.
- Multi-book sales repeat the full order total per line and never update inventory.
- Lending has add/edit/status but no explicit checkout, return, renewal, due-date policy, or inventory transaction.
- Messages store a blank display name because session keys disagree; users cannot read admin replies.
- News list performs per-item reaction/comment count queries and currently crashes because `mbstring` is absent.
- Contact branches are duplicated in code and database.
- Admin dashboard is navigation only; it does not provide meaningful analytics/reporting.

## Duplicate, obsolete, and dead files

| Files/data | Finding and safe disposition |
|---|---|
| `books.php` / `book.php` | Competing details pages; only `books.php?id=...` is linked. Preserve old route until its intended checkout behavior is rebuilt and redirect compatibility is tested. |
| `profile.php` / `profile_update.php` / `update_profile.php` | Active view/editor plus an unlinked older dashboard. Consolidate behavior first; retire only after route/access-log verification. |
| `admin_branches.php` / `admin_attendence.php` | Near-duplicate attendance managers; dashboard links the former. Rename/consolidate after preserving URLs. |
| `admin_authors.php` edit handler / `edit_author.php` | Two edit implementations; current UI uses `edit_author.php`. |
| `admin_password.php` / registration admin branch | Two unsafe shared-secret admin flows; old flow has no producer for `pending_admin`. |
| `delete_news.php` / `languages.php` | Zero-byte unreferenced placeholders. Keep during Phase 1 quarantine; remove only with evidence and rollback. |
| `attendance` / `branch_entries` | Legacy versus active attendance stores; preserve and reconcile before retirement. |
| `admins` table / `users.role` | Legacy empty table versus active role model. |
| Alternate SQLite files | Unreferenced and divergent, but retain until provenance/archival approval. |

Naming is inconsistent: `attendence`, `attendance`, and `branch_entries`; `books` versus `book_id`; `branch` versus `branch_id`; `amount` versus `stock`; `photo` paths versus arbitrary URLs; `writer_id` versus author ID; route names describe edits as “branches” or “update” even when they display dashboards.

## Broken links and missing assets

No active literal link to a nonexistent `.php` target was found. The following active or conditional resources are missing:

| Missing path | Impact |
|---|---|
| `assets/style.css` | Referenced by 27+ pages; every request is a 404 |
| `assets/logo.png` | Referenced by home/auth/admin/statement pages; often hidden on load failure |
| `assets/default-profile.png` | Active fallback for home/profile/user/admin lists |
| `assets/default-book.png` | Fallback on legacy book page |
| `assets/Covers/default.jpg` | Conditional catalogue fallback |
| `assets/uploads/` | Upload target directory does not exist; current handlers fail silently |
| README-linked proposal/report PDF | Link target does not exist |

There are many inert `href="#"` social links with misleading emoji. A missing `assets/index/222.jpeg` reference is inside commented CSS and is not currently requested.

## Accessibility, responsive design, and visual-system audit

### High-priority failures

- Only 3 of 35 PHP files include a mobile viewport meta tag. Existing media queries therefore often render against a desktop layout viewport on phones.
- There are 171 form controls but only 30 labels; only two labels use `for`. Login, registration, sales, lending, news, and most admin forms rely on placeholders.
- Home counters and author rows are clickable `<div>` elements with no link semantics, tab stop, or keyboard activation. The legacy book page nests a button inside a link.
- Focus styling is nearly absent. Two pages explicitly remove outlines and provide only a subtle border change.
- Common palette pairs fail WCAG AA for normal text: white/pink, white/orange, pink/white, gray/white, and white/blue are approximately 1.78–3.56:1 rather than 4.5:1.
- No `prefers-reduced-motion` rule exists. Cards rotate/scale and author pages implement parallax scroll effects.
- Author, book, user, and admin images frequently have missing or generic alternatives.
- Tables generally lack captions, scoped headings, responsive wrappers, and narrow-screen handling.
- Many pages use fixed widths/heights and desktop padding. About cards, profile grids, admin tables, and headers can overflow at phone widths.
- Alerts/errors are not announced via `role="alert"`/`aria-live`, focused, or connected to invalid fields.

### Structural maintainability problems

- 33 style blocks and 445 inline style attributes duplicate headers, footers, buttons, cards, colors, spacing, gradients, and breakpoints.
- The purported shared stylesheet is absent.
- Semantic landmarks and heading hierarchy are inconsistent; most layouts use generic divs and omit a main landmark/skip link.
- Active pagination/filter state lacks `aria-current` or equivalent semantics.
- Several external links open new windows without consistent warning or `rel` protection.
- Admin markup opens duplicate `<html>` and `<head>` elements.

### PageFlow visual direction

Build one calm, contrast-tested light theme first. Use one neutral palette plus one accessible accent, a text-based PageFlow wordmark, a small typography scale, spacing/radius/shadow tokens, a strong focus ring, fluid containers, and reusable components. A dark theme should wait until the light theme and component contrast tests pass.

Per migrated page, acceptance must include 320–1440 px layout testing, no page-level horizontal overflow except a labelled table wrapper, complete keyboard operation, visible focus, named controls, one `h1`, landmarks/skip link, AA contrast, reduced-motion behavior, semantic status/error announcements, HTML validation, and automated accessibility scans without serious/critical issues.

## Runtime and validation results

### PHP and extensions

- Audited CLI: PHP 8.5.4 NTS with OPcache.
- Installed relevant modules include `PDO`, `pdo_sqlite`, `sqlite3`, `session`, `json`, `filter`, `hash`, `openssl`, `fileinfo`, `iconv`, and `sodium`.
- `mbstring` is not installed, but `news.php:359` calls `mb_strimwidth()`. This is the observed news runtime failure.
- Current code fundamentally requires PHP, sessions, PDO SQLite, date/hash/filter/JSON functionality, and `mbstring`. Secure uploads should explicitly require `fileinfo`; do not treat the HTML `accept` attribute as validation.
- README says PHP 7.4+, but no compatibility matrix or CI proves that range. PageFlow should declare and test one currently supported deployment range before Phase 1 is released.

### Checks performed

| Check | Result |
|---|---|
| `php -l` on all 35 PHP files | Pass; no syntax errors |
| `db/schema.sql` loaded into in-memory SQLite | Fail; parse error near nested `CREATE` |
| Active DB `integrity_check` | Pass (`ok`) |
| Active DB foreign-key check | Fail logically; 132 declared violations |
| Unauthenticated public GET smoke | Home/about/books/auth pages responded; news crashed; empty placeholders returned empty 200 |
| Protected-route smoke | Admin/user-management/profile routes redirected when unauthenticated |
| Database checksum before/after smoke | Identical |

Runtime defects observed despite successful PHP lint:

- `index.php:217` executes PHP inside an HTML comment and logs undefined `$book` warnings.
- `news.php:359` throws an uncaught error because `mb_strimwidth()` is unavailable; error display exposes filesystem paths and stack information while still producing HTTP 200.
- `statement.php` returns a “login required” body with HTTP 200 rather than an authentication redirect/status.
- `languages.php` and `delete_news.php` return empty HTTP 200 responses.

## Proposed incremental target architecture

No major framework is justified. Plain PHP with a small, explicit structure preserves the current mental model while centralizing the controls that must be correct everywhere.

```text
public/                         # only web document root
  index.php                     # optional small front controller
  assets/
    css/pageflow.css
    js/pageflow.js              # progressive enhancement only
    images/

app/
  Bootstrap/                    # config, PDO, sessions, errors, headers
  Http/
    Controllers/                # thin GET/POST request handlers
    Middleware/                 # auth, role/policy, CSRF
  Security/                     # Auth, Csrf, PasswordReset, RateLimiter
  Validation/                   # reusable input rules and error bags
  Domain/
    Accounts/
    Catalogue/
    Circulation/                # checkout, return, renewal, holds later
    Inventory/
    Sales/
    News/
    Messaging/
  Persistence/                  # focused repositories, prepared SQL
  Views/
    layouts/app.php
    partials/                   # header, nav, footer, flash
    components/                 # fields, tables, cards, badges, pagination

config/
database/
  migrations/                  # ordered versioned SQL/PHP migrations
  fixtures/                    # explicit development-only sample data
var/
  data/                         # active SQLite, outside public/
  backups/                      # verified, restricted, outside public/
  uploads/                      # private originals
  log/
tests/
  Unit/
  Integration/
  Http/
  Accessibility/
```

Incremental compatibility approach:

1. Introduce a single bootstrap while existing page URLs remain intact.
2. Convert one page family at a time into a thin controller + service + view.
3. Preserve old URLs with small compatibility wrappers/redirects only after behavior tests exist.
4. Move the document root and private data without changing logical records.
5. Reconcile legacy/new columns through additive, versioned migrations and dual-read verification before removing anything.
6. Use Composer autoloading only if approved as a small tooling dependency; it is not necessary to adopt a framework.

## Phase 0 disposition

### Must be preserved

- Authoritative database and every legacy database artifact pending provenance.
- Accounts, hashes, roles, profiles, catalogue/authors/covers/PDF flags, branches, lends, sales, ledgers, entries, news, comments/reactions, messages, receipts/statements, and admin-management concepts.
- Existing URLs until redirects and usage are tested.
- Useful prepared statements, escaping, and lightweight server-rendered delivery.

### Must be repaired before redesign

- Account recovery, admin creation, DB exposure, uploads, CSRF/GET mutations, sessions, receipt ownership, stored XSS, validation, error handling, and rate limits.
- Hidden seeding, backup/migration discipline, foreign-key/orphan strategy, transactions, idempotency, and inventory/money calculations.
- Runtime dependency declaration, news fatal error, home warnings, profile corruption, current lend/history mismatch, and broken admin searches/actions.

### Should be redesigned incrementally

- Shared PageFlow shell, navigation, components, form/table/error patterns, dashboards, responsive layouts, and accessible interactions.
- Catalogue pagination/search, profile/history organization, circulation workflow, branch/inventory screens, sales/receipt model, message conversations, and admin reports.

### Should be added after the foundation is safe

- Versioned migrations and verified backup/restore tooling.
- Central notification/flash system, audit log, account status, transactional checkout/return/renewal, overdue status, favorites, CSV exports, and measured dashboard reporting.
- Holds/reservations and configurable fine policy only after circulation and branch inventory are authoritative.

### Should not be added now

- React, Vue, Laravel, another major framework, microservices, websockets, or a single-page rewrite.
- AI recommendations; simple category/activity recommendations are sufficient later.
- Dark theme before the light component system is complete and tested.
- Granular permission complexity before the two-role system, account status, and audit trail are reliable.
- Automatic deletion of sample/orphan/legacy data, automatic merging of alternate databases, or an unverified schema rebuild.
- Complex fines, holds, notifications, or recommendation features before core checkout/return/inventory integrity exists.

## Safest implementation sequence

1. Create and independently verify an SQLite-aware backup outside the public root; record schema and row-count baselines.
2. Establish the private/public boundary and emergency security controls without changing business data.
3. Add centralized bootstrap, production error handling, sessions, current-user authorization, CSRF, validation, and POST/Redirect/GET.
4. Disable/replace unsafe recovery, admin creation, uploads, and receipt access; add focused security tests.
5. Add migration/version tooling; classify orphan/sample/legacy records and reconcile lending, sales, inventory, and attendance models additively.
6. Implement transactional checkout/return/renewal/sale/inventory services with idempotency and integration tests.
7. Introduce the PageFlow layout/design system and migrate public/auth pages, then user pages, then admin page families.
8. Add high-value enhancements only after their prerequisite model is authoritative.

Detailed phases, acceptance criteria, migration steps, tests, rollback instructions, and feature ranking are in [pageflow-roadmap.md](pageflow-roadmap.md).

## Approval gate

Phase 0 made no application or database change. Stop here. **Do not begin Phase 1 until the owner approves the roadmap and the proposed treatment of critical security exposure, database location, backup destination, and legacy/sample/orphan data.**
