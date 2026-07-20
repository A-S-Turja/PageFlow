# PageFlow Phase 0 Feature Matrix

**Status:** Phase 0 classification; write workflows were not executed
**Companion documents:** [Audit](pageflow-audit.md) · [Roadmap](pageflow-roadmap.md)

## How to read this matrix

Classifications are intentionally combinable:

| Classification | Meaning |
|---|---|
| **Working** | The inspected/read-only path is coherent and, where noted, passed a smoke check |
| **Partially working** | Useful behavior exists but is incomplete, inconsistent, or has a significant defect |
| **Broken** | A known runtime, control-flow, or data-model defect prevents intended behavior |
| **Duplicated** | Another active file/path implements substantially the same concern |
| **Obsolete** | Unreferenced/replaced legacy implementation; preserve until retirement is proven |
| **Security risk** | The feature cannot be considered production-ready even if its happy path works |
| **Unknown / test required** | The state-changing path was deliberately not run against live data in Phase 0 |

“Working” never overrides “security risk.” A route can render correctly and still be unsafe.

## Public and authenticated-user route matrix

| Route | Actor / entry | Current behavior | Classification | Evidence and known gaps | Preserve / target decision |
|---|---|---|---|---|---|
| `index.php` | Public default; authenticated header | Counts users, books, sales, news, authors, PDF books; routes to major sections | **Partially working; broken runtime warning; accessibility risk** | Read smoke returned 200. `index.php:15-23` counts; PHP inside HTML comment at `:217` logs undefined `$book`; counter navigation is click-only divs at `:163-200`; missing shared assets | Preserve landing/counters and role-aware navigation; rebuild as PageFlow links/cards from measured queries |
| `about.php` | Public footer/header | Static team/about content and links | **Working read path; partially responsive/accessibility** | GET returned 200. Fixed 800×420 cards at `about.php:19-53`; missing viewport/shared CSS; external-new-window handling inconsistent | Preserve useful about/contact attribution; migrate to shared layout and fluid cards |
| `login.php` | Public; home/register/recovery | Username/email lookup, `password_verify`, session identity/role | **Partially working; security risk; end-to-end test required** | Good hash verification at `login.php:19-27`; no session rotation, throttling, current-role reload, cookie policy, or CSRF/PRG need for failed submission | Preserve credential login and hashes; central Auth/session service and security tests |
| `logout.php` | Logged-in navigation | Clears and destroys session, redirects home | **Working; security risk** | `logout.php:3-7`; invoked through GET, cookie is not explicitly expired | Preserve logout; POST + CSRF, expire cookie, revoke session |
| `register.php` | Public from login | Creates user; can also create admin; assigns ID/photo; hashes password | **Partially working; critical security risk; test required** | Public admin role via source-visible shared secret at `register.php:7-35, 223-226`; confirmation read but never compared; unsafe upload; no `session_start` despite session UI | Preserve user registration/library IDs/photos; public path must create user only; validated fields/password and safe media |
| `forgot_password.php` | Public from login | Email/phone lookup, account selection, direct password replacement | **Broken; critical security risk** | `forgot_password.php:30-52` trusts posted user ID; reset POST is not bound to prior proof/token | Disable until token-hash/expiry/one-use/rate-limited recovery exists |
| `books.php` list | Public via home | Catalogue, type/PDF/keyword/price filters, grouping, covers | **Partially working** | GET returned 200 but fetched/rendered all 1,001 books (~949 KB response); prepared filters at `books.php:16-52`; random cover fallback changes each request; no pagination | Preserve catalogue/search/categories/covers; server pagination/sort, deterministic media, shared cards |
| `books.php?id=…` | Public from catalogue/authors | Book/author/details, PDF state, branch stock table | **Partially working; data-model gap** | GET returned 200. Branch query at `books.php:66-87`; live schema has no `pdf_url` although `:143-150` reads it; four books are PDF-marked; global/branch stock conflict; no checkout action | Make this canonical detail URL; authoritative availability/PDF media and circulation actions after services exist |
| `book.php?id=…` | No incoming app link | Older details with buy/lend/admin-delete | **Broken; duplicated; obsolete; security risk** | Catalogue links `books.php?id` (`books.php:279`). No `session_start`; mutation after emitted HTML; GET delete; no inventory transaction (`book.php:11-16, 60-106`) | Preserve intended buy/lend value, not handler; later compatibility redirect after new circulation tests |
| `authors.php` list | Public via home | Search by name/writer ID, list with book counts | **Working read path; partially working performance/accessibility** | GET returned 200. Prepared search `authors.php:4-15`; per-author count query `:198-200`; click-only rows `:202`; missing alt/viewport | Preserve search/list/count; paginated query with aggregated counts and real links |
| `authors.php?author=…` | Public from book/list | Author bio/contact/photo and books | **Working/partially working** | Prepared detail/books queries `authors.php:18-27`; missing image alt and reduced-motion parallax at `:95, 111-119` | Preserve details/book links; accessible media and no unrequested parallax |
| `news.php` list | Public via home/footer | Search, pagination, summaries and activity counts | **Broken in audited runtime; partially working design; security risk** | GET terminates at `news.php:359` because `mb_strimwidth()`/`mbstring` unavailable; uncaught error leaks paths with HTTP 200; N+1 count queries `:323-334` | Preserve news/search/pagination/activity counts; declare dependency or core alternative, aggregate query, safe error response |
| `news.php?id=…` | Public detail; logged-in actions | Article detail, reactions, comments, threaded replies | **Partially working; security risk; write test required** | Prepared SQL/escaping common; zero CSRF; `react_type` not allow-listed (`news.php:32-74`); relationship orphans exist; runtime list failure blocks normal navigation | Preserve article/community features; enforce ownership/domain constraints, CSRF/PRG, orphan policy, pagination/moderation |
| `contact.php` | Public footer; user form | Hard-coded branch contacts; logged-in message submission | **Partially working; broken conversation flow; security risk; test required** | `contact.php:39-43` duplicates DB branches; login stores `name` but route reads `user_name`, so display name is blank (`:10`); loads all messages without rendering; no user inbox/CSRF | Preserve branch contacts and messages; database-backed branches, user-ID identity, scoped conversations/replies |
| `profile.php` | Logged-in header | Profile/rating; lend, buy, entry, ledger, receipt, statement histories | **Partially working; security/data-integrity risk; test required** | Auth guard good. Writes rating on every GET (`profile.php:62-112`); generic POST can blank profile fields; active loan rows use columns different from history join (`:212`); many fixed/inline styles | Preserve dashboard/histories/rating data; GET read-only, one canonical view/editor, authoritative repositories |
| `profile_update.php` | Linked from profile | Update name/phone/address/photo and password | **Partially working; security risk; test required** | Handler actions are separated, but arbitrary photo URL and unsafe upload (`profile_update.php:15-39`); no password minimum/rate/CSRF/PRG | Make canonical account editor behind shared validation/media/CSRF services |
| `update_profile.php` | No incoming links | Older combined dashboard/editor, legacy attendance, self-credit amount | **Duplicated; obsolete; broken/security risk** | Zero incoming references; generic POST corruption; self-add amount at `update_profile.php:160-179`; reads legacy `attendance` | Quarantine; migrate any unique history behavior, then redirect/retire with approval |
| `statement.php` | Profile button | Current-user printable buy/lend/entry/amount statement | **Partially working** | Anonymous returns body with HTTP 200. New loan rows cannot resolve through legacy `lend.books` join (`statement.php:183`); print-only rather than actual download | Preserve statement/print; authoritative histories, correct auth status, accessible print layout |
| `receipt.php` | Profile receipt links | Fetches first sale by payment ID and prints PII/payment details | **Partially working; critical security risk** | No session/ownership check (`receipt.php:3-12`); predictable/caller-provided references; multi-item payment returns first row | Preserve receipts; order/items model, owner/admin policy, minimal PII, non-enumerable reference |
| `languages.php` | No incoming links | Empty response | **Obsolete/dead** | Zero-byte file, no references | Retain during quarantine; remove only after usage/rollback approval |

## Administrator and internal route matrix

All active admin routes have a coarse session role check. Their mutation behavior remains **unknown/test required** because Phase 0 did not write live data. The checks trust a stale session role and therefore do not constitute complete authorization.

| Route | Entry / purpose | Classification | Evidence and known gaps | Preserve / target decision |
|---|---|---|---|---|
| `admin.php` | Home; admin navigation | **Working guard; partially working dashboard/markup** | Unauthenticated GET redirected. Duplicate `<html>` and `<head>` (`admin.php:10-76`); cards only, no meaningful analytics | Preserve admin navigation; shared shell, real scoped metrics, accessible cards |
| `users.php` | Admin dashboard; list/search/page/actions | **Partially working; broken bulk action; security risk** | Prepared pagination at `users.php:10-37`; selected UI posts `user_ids[]`, handler ignores it; totals/role filtering inconsistent; wide table | Preserve user management; account status, typed bulk command, policy/audit, responsive pagination |
| `update_user.php` | User row edit | **Partially working; security risk; test required** | Admin guard and prepared update; integer-cast query; arbitrary photo URL; no CSRF/validation/account status | Preserve admin edit, validate fields/media and audit changes |
| `delete_user.php` | User row/all deletion | **Partially working; security/integrity risk; test required** | Single delete via GET; delete-all via POST; no selected handler; no dependent strategy (`delete_user.php:10-29`) | Replace with status disable by default; explicit audited retention-aware deletion only if policy permits |
| `admin_list.php` | Admin dashboard; admin list/search | **Working read path; partially working** | Prepared list/search `admin_list.php:8-18`; no pagination/status/actions; missing assets/alt | Preserve staff visibility; scope/status/pagination, never expose hashes/tokens |
| `admin_books.php` | Admin dashboard; catalogue/inventory CRUD | **Partially working; broken search; security/integrity risk; test required** | Search built but ignored (`admin_books.php:104-125`); unsafe upload; delete/reset; branch multi-write without transaction; N+1 listing; hidden reseed follows empty table | Preserve CRUD/inventory; transaction service, pagination, safe media, authoritative stock, no request seed |
| `admin_authors.php` | Admin dashboard; author CRUD/bulk delete | **Partially working; duplicated edit; security/integrity risk; test required** | POST CRUD plus destructive GET (`admin_authors.php:10-55`); UI uses separate editor; FK off can orphan books | Preserve author management; one controller/service, deletion policy, CSRF/audit |
| `edit_author.php` | Author row edit | **Partially working; duplicated; test required** | Active UI editor with prepared update; duplicates dormant handler; no CSRF/URL validation | Make canonical edit action during migration, then fold into PageFlow module |
| `admin_branches.php` | Dashboard card labelled attendance | **Partially working; misnamed; duplicated; security risk; test required** | Actually CRUDs `branch_entries`; not branches (`admin_branches.php:10-95`); nested forms `:202-246`; GET delete | Preserve attendance data/filters; split real branch management and entry management; compatibility route |
| `admin_attendence.php` | No incoming dashboard link | **Duplicated; obsolete; partially broken** | Near-copy of `admin_branches.php`; spelling error; older ineffective edit UI | Quarantine and redirect only after active replacement tests |
| `lend.php` | Admin dashboard; loan add/edit/list | **Partially working; broken cross-view/inventory semantics; test required** | Uses new `book_id`/`branch_id` (`lend.php:14-47`), while user histories use legacy fields; no explicit return transaction/delete/renewal/stock effect | Preserve all rows/status intent; replace through circulation service and compatibility map |
| `sales.php` | Admin dashboard; sale add/list | **Partially working; broken money/inventory semantics; security risk; test required** | Repeats full order total on every selected book row (`sales.php:13-24`); trusts client fields; no inventory/transaction/idempotency | Preserve sales/receipt intent; orders/items, cents, server totals, atomic inventory |
| `admin_news.php` | Admin dashboard; add/search/detail/delete | **Partially working; security risk; test required** | Prepared CRUD, but GET delete and no CSRF; every POST first enters add handler; no transaction with rating | Preserve management/search; explicit commands/policy/audit/PRG |
| `admin_news_edit.php` | News row/detail edit | **Partially working; security risk; test required** | Owner-admin check at `admin_news_edit.php:25-29`; prepared update; no CSRF/PRG; policy inconsistent with delete | Preserve edit; define owner/moderator policy centrally |
| `admin_messages.php` | Admin dashboard; filter/search/reply | **Partially working; conversation flow broken; security risk; test required** | Admin guard and prepared update; usernames blank from upstream; user cannot view reply; no CSRF/ownership/read update | Preserve search/reply; conversation service, scopes, user inbox, audit/read state |
| `admin_password.php` | No incoming route | **Obsolete/unreachable; critical design risk** | Requires `pending_admin`, which no route sets; contains a second source-visible admin shared secret | Remove unsafe mechanism after quarantine; replace with CLI/invitation provisioning |
| `delete_news.php` | No incoming route | **Obsolete/dead** | Zero-byte; real deletion lives in `admin_news.php` | Retain during quarantine, later remove with approval |
| `includes/db_connect.php` | Included by 30 routes | **Security/data-integrity risk; partially working bootstrap** | Opens authoritative DB; raw error; checks every request and inserts 1,000 random books if empty (`:3-31`) | Replace with passive strict PDO bootstrap; explicit migrations/fixtures only |

## Core capability matrix

| Capability requested for preservation | Present implementation | Classification | Important evidence/gap | PageFlow acceptance direction |
|---|---|---|---|---|
| User registration | `register.php` | **Partially working; security risk** | Hashes password but lacks confirmation/server validation; unsafe upload | User-only registration, validation, safe media, uniqueness/race tests |
| Login | `login.php` | **Partially working; security risk** | Prepared lookup and password verify; session fixation/no rate limit | Rotate ID, strict cookies/timeouts, current account reload, throttling |
| Logout | `logout.php` | **Working; security risk** | Session destroyed through GET | POST+CSRF, expire cookie |
| Password handling | Auth/profile/recovery files | **Partially working; recovery broken** | Good hashing/verification; arbitrary reset and weak new-password rules | Central password policy, token recovery, rehash, session invalidation |
| Sessions | Repeated `session_start()` | **Partially working; security risk** | Missing in two session-using routes; no central policy | One bootstrap, strict settings, lifecycle/revocation tests |
| User/admin roles | `users.role`, session guards | **Partially working; critical admin-creation risk** | Session-only trust; public admin shared secret; no status | User-only public registration; audited admin provisioning; current DB role/status |
| User profile | Three profile files | **Partially working; duplicated; corruption risk** | Active view/editor plus obsolete dashboard; generic POST issue | One canonical view/editor; explicit actions and read-only GET |
| Book browsing/details | `books.php`, `book.php` | **Partially working; duplicated** | Public read works; older action page dead; 1,001 unpaginated rows | Canonical paginated catalogue/detail; compatibility redirect |
| Categories/types | `books.type`, filter/group | **Working/partially working** | Search/grouping present; free-text inconsistent taxonomy | Preserve values; normalize/validate without deleting unknown types |
| Authors | `authors.php`, admin routes | **Working read; partially working admin** | Good prepared reads; duplicate edit/N+1/delete integrity | Aggregated/paginated reads; safe CRUD and delete policy |
| Covers/profile media | Asset folders + path columns | **Partially working; security risk** | Existing media useful; missing shared fallbacks; unsafe upload/remote URL | Inventory existing references; managed media IDs/opaque files/safe fallbacks |
| PDFs | `pdf_type` filter/display | **Broken/partial** | Four marked books; live schema lacks URL/file field; admin only toggles flag | Define copyright/storage policy, managed PDF metadata/access, no arbitrary URL |
| Search/filtering | Books, authors, news, users/admin modules | **Mixed: working/partial/broken** | Prepared public filters; admin book filter ignored; several no pagination/N+1 | Reusable server filter/sort/pagination and measured indexes |
| Lending | `lend.php`, dead `book.php` | **Partially working; cross-model broken** | New admin columns vs legacy user columns; no stock/return/renewal transaction | Authoritative loan service/status transitions/inventory/idempotency |
| Lending history | Profile/statement | **Broken for current records; partial** | All 12 active rows use new IDs, history joins legacy field | Backfill/compatibility mapping; same repository for user/admin |
| Purchasing | Dead `book.php`, `sales.php` | **Broken/partial; security/data risk** | User action unreachable; admin totals/client trust/no inventory | Transactional order/items and server totals in integer cents |
| Sales history | `sales.php` | **Partially working; test required** | List query coherent, but row semantics wrong; current table has zero rows | Preserve future records; correct order/item reporting/pagination |
| Statements | `statement.php` | **Partially working** | Owner session, but legacy joins and HTTP/status/accessibility issues | Authoritative histories, accessible/printable output |
| Receipts | `receipt.php` | **Partially working; critical security risk** | Unauthenticated IDOR; first line only | Owner/admin policy, all items, minimal PII, unique safe reference |
| Branch catalogue/contact | `branches` + hard-coded array/table | **Partially working; duplicated source** | 22 DB branches duplicated in code | Database authoritative; public contact projection |
| Branch management | None; `admin_branches.php` misnamed | **Broken/missing** | No branch create/edit/status route | Add explicit branch CRUD with reference-safe deactivation |
| Attendance/branch entry | `branch_entries`; two admin pages | **Partially working; duplicated** | Active records/filters; nested forms, GET delete, rating side effect | One entry service/UI, transaction/audit, preserve timestamps |
| Legacy attendance | `attendance` + obsolete profile | **Obsolete/data to preserve** | Empty now, separate schema | Keep through reconciliation, then archive/retire by migration |
| News publishing | Admin news routes | **Partially working; security risk** | Add/edit/delete/search; owner policy inconsistent; no CSRF | Central policy, PRG, audit, transaction |
| News list/detail | `news.php` | **Broken runtime; otherwise partial** | Missing `mbstring`, N+1 queries, path leak | Stable dependency, aggregate queries, proper errors/status |
| News reactions | `news_reacts` | **Partially working; integrity/security risk** | No type constraint/CSRF; 8 absent-news + 8 absent-user references | Classify orphans; FK/unique/check; one reaction/user/news |
| News comments/replies | `news_comments` | **Partially working; integrity/security risk** | Escaped text/threading; 20 absent-news + 20 absent-user refs; no moderation/CSRF | Classify orphans, policies, pagination/moderation, FKs |
| User-to-admin messages | `contact.php`, `admin_messages.php` | **Partially working; broken reply UX** | Blank name key; no user inbox; duplicate branch source | Conversation identity by user/branch IDs, scoped inbox/replies |
| Public dashboard counters | `index.php` | **Working read; partial UX/privacy/performance** | Counts available; clickable divs; public user/sale totals need product decision | Accessible links; approve public metric set; cache/measure if needed |
| Admin dashboard/analytics | `admin.php` | **Partially working/missing analytics** | Navigation cards only | Scoped authoritative metrics, empty/error states, report tests |
| User management | `users.php` + actions | **Partially working; broken bulk delete/security risk** | Pagination/search useful; unsafe deletes/no status | Account status first, explicit audited bulk commands |
| Book management | `admin_books.php` | **Partially working; security/integrity risk** | Useful CRUD/branch inputs; search/upload/reset/transaction defects | Transactional service, safe media, authoritative inventory |
| Author management | Admin author routes | **Partially working; duplicated/security risk** | Useful CRUD; GET/bulk deletes and duplicate editor | One module, policy/CSRF/audit/relationship checks |
| Branch-entry management | Two attendance routes | **Partially working; duplicated/security risk** | Add/edit/delete/filter; nested forms and no transaction | Consolidate, rename, test/import compatibility |
| News management | Admin news routes | **Partially working; security risk** | Useful CRUD/search/detail; delete/CSRF/policy issues | One module with policy/PRG/audit |
| Sales management | `sales.php` | **Partially working; broken semantics** | Useful entry/list UI concept | Order/items, server totals, stock transaction, receipt linkage |
| Amount ledger | `amounts`, profile/statement | **Partially working; integrity risk** | 134 rows, 132 declared orphans; obsolete route lets user self-credit | Define product meaning; classify/relink/archive; cents if financial |
| Rating | `users.rating`, profile/admin writes | **Partially working; inconsistent** | Profile recalculates on GET while attendance/news increment | Define one deterministic/event-based rule or retain display-only |
| Cart | `cart` table | **Obsolete/unknown feature** | Empty and no PHP consumer | Do not build around it; preserve until schema provenance decision |
| Account recovery | `forgot_password.php` | **Broken; critical** | Direct arbitrary reset | Secure token flow before re-enabling |
| Account status | None | **Missing** | Cannot disable/revoke cleanly | P1/P2 additive field/service with current-user reload |
| Audit log | None | **Missing** | Privileged changes untraceable | Append-oriented minimal audit events before admin expansion |
| CSV export | None | **Missing/evaluated addition** | Useful for admin data, privacy/formula risks | Add later with scope, permissions, escaping, audit |

## Database table-to-feature matrix

| Table | Current consumers | Aggregate state | Classification / decision |
|---|---|---:|---|
| `users` | Auth, profiles, admin lists, relationships | 6 rows | **Authoritative/preserve.** Hash formats recognized; add status/policies, never rebuild from stale SQL |
| `books` | Catalogue/admin/home/history | 1,001 | **Authoritative/preserve.** Exactly 1,000 generator-signature rows require classification; conflicting stock fields |
| `authors` | Public/admin/catalogue | 60 | **Active/preserve.** No current tested author orphan from books |
| `branches` | Inventory/lend/sales/entries | 22 | **Active/preserve.** Duplicate hard-coded source must be removed later |
| `book_branches` | Detail/admin inventory | 67 | **Active but partial.** Most books unmapped; quantity source conflict; no declared FKs |
| `lend` | Admin loans and legacy histories | 12 | **Active/conflicted.** All rows use new IDs; preserve both field sets until reconciled |
| `buy` | Sales/profile/receipts | 0 | **Active schema/future feature.** Empty now, but current row model is flawed |
| `amounts` | Profile/statement | 134 | **Active but integrity-failed.** 132 user FK violations; classify, do not delete |
| `branch_entries` | Two admin routes/profile/statement | 4 | **Active/preserve.** Intended attendance source |
| `attendance` | Obsolete profile only | 0 | **Legacy/obsolete.** Preserve through migration, then approved retirement |
| `news` | Public/admin/profile rating | 3 | **Active/preserve.** Deletions currently strand activity |
| `news_comments` | Public news | 30 | **Active/preserve with orphan classification.** 20 absent-news and 20 absent-user references |
| `news_reacts` | Public news | 15 | **Active/preserve with orphan classification.** 8 absent-news and 8 absent-user references |
| `messages` | Contact/admin messages | 5 | **Active/preserve.** Identity/conversation model incomplete |
| `admins` | No PHP consumer | 0 | **Obsolete/unknown.** Active role model is `users.role`; retain pending provenance |
| `cart` | No PHP consumer | 0 | **Obsolete/unknown.** Do not remove until schema-retention decision |

## Duplicate and dead implementation matrix

| Concern | Active path | Duplicate/legacy path | Classification and migration guard |
|---|---|---|---|
| Book details | `books.php?id=…` | `book.php?id=…` | Old path **obsolete/broken** but contains intended buy/lend; rebuild value before redirect |
| Profile view/edit | `profile.php` → `profile_update.php` | `update_profile.php` | Old path **obsolete/security risk**; unique amount/legacy-attendance behavior needs explicit disposition |
| Attendance admin | `admin_branches.php` | `admin_attendence.php` | Near-duplicate; active filename is misleading; preserve URLs during split/rename |
| Author edit | `edit_author.php` | Handler inside `admin_authors.php` | Two implementations; UI uses separate editor |
| Admin creation | Direct branch in `register.php` | `admin_password.php` | Both unsafe; old path unreachable; replace, do not choose either |
| News delete | `admin_news.php` | `delete_news.php` | Empty legacy placeholder |
| Languages | None | `languages.php` | Empty legacy placeholder |
| Attendance data | `branch_entries` | `attendance` | Active versus empty legacy table; migration classification required |
| Roles | `users.role` | `admins` | Active field versus empty legacy table |

## Static links and asset matrix

| Item | Classification | Evidence / disposition |
|---|---|---|
| Literal `.php` navigation targets | **Working statically** | No active literal link to a nonexistent PHP file found |
| `assets/style.css` | **Broken/missing** | Referenced by 27+ routes; create PageFlow stylesheet rather than reconstructing unknown legacy file |
| `assets/logo.png` | **Broken/missing** | Text remains; use accessible PageFlow wordmark and deliberate logo asset later |
| `assets/default-profile.png` | **Broken/missing** | Active fallback; add safe intentional fallback in media phase |
| `assets/default-book.png` | **Broken/missing/legacy** | Used by obsolete book route |
| `assets/Covers/default.jpg` | **Broken conditional fallback** | Used if cover directory becomes empty |
| `assets/uploads/` | **Missing and unsafe design** | Do not merely create it; replace upload storage/service first |
| README report PDF | **Broken link** | Referenced file absent; correct/remove only after document provenance check |
| Social `href="#"` links | **Nonfunctional placeholders** | Replace with real labelled links or remove from navigation |
| Existing DB-referenced user/author media | **Working at audit time** | Referenced files were present; preserve and inventory before migration |

## Read-only validation matrix

| Validation | Coverage | Result | Interpretation |
|---|---|---|---|
| PHP syntax | All 35 PHP files | Pass | Does not prove runtime/data/auth behavior |
| Public GET smoke | Home, about, books list/detail, authors, contact, auth pages, old book, missing receipt | Mostly HTTP 200 | Confirms basic rendering only; state-changing workflows untouched |
| News GET smoke | List and attempted detail path | Runtime fatal at `news.php:359` | **Broken** with current module set; error handling also broken |
| Protected GET smoke | Admin dashboard/users/books/profile | HTTP 302 unauthenticated | Coarse guards active |
| Statement anonymous | `statement.php` | HTTP 200 “login required” body | Auth content exists but response semantics need repair |
| Empty files | `languages.php`, `delete_news.php` | Empty HTTP 200 | Dead/obsolete behavior |
| Active SQLite B-tree integrity | `integrity_check` | `ok` | Physical file healthy |
| Active SQLite relationships | Declared + inferred checks | 132 declared and 56 inferred orphan relationships | Logical integrity failed; preserve/classify |
| Malformed schema | In-memory `.read db/schema.sql` | Parse failure | Cannot reproduce live database |
| Database checksum around smoke | Active file | Unchanged | Smoke did not mutate active DB |

## Required test matrix before a feature can be called production-ready

| Feature family | Minimum required tests still missing |
|---|---|
| Registration/login/logout/recovery | Validation, duplicate/race, session rotation/fixation, cookie/timeout, rate limits, enumeration, reset expiry/reuse/binding, admin-creation denial |
| Profile/media/password | CSRF, action isolation, ownership, password policy, file corpus, remote URL rejection, stored XSS, PRG/duplicate submission |
| Catalogue/search/PDF | Pagination/sort/filter boundaries, query budget, deterministic media, missing PDF/media, 320–1440 px and keyboard |
| Loans/inventory | Checkout/return/renewal transitions, concurrent last-copy, forced rollback, idempotency, overdue/timezone, old/new record compatibility |
| Sales/receipts/statements | Integer-money totals, multi-item orders, stock rollback, duplicate payment, IDOR, minimal PII, print accessibility |
| Authors/books/branches/users admin | Role/resource policies, CSRF, validation, referential delete/deactivate, bulk actions, transaction failure, audit event |
| Attendance | Valid user/branch/date/time, nested-form replacement, edit/delete policy, duplicate submission, rating policy |
| News/community | Runtime dependency, pagination/query budget, reaction enum/unique, comment ownership/moderation, orphan compatibility, CSRF/abuse |
| Messaging | User identity, conversation ownership, branch scope, reply/read state, CSRF/rate limits, user inbox/privacy |
| Dashboard/reports/CSV | Metric reconciliation, permission/scope, pagination, formula injection, sensitive-column exclusion, audit trail |
| Accessibility/shared UI | HTML validation, axe-style scan, keyboard/focus, labels/errors, contrast, reduced motion, zoom/reflow, screen reader, print |

## Phase 0 decision summary

- **Preserve now:** all active/inactive database files, all current records, useful media, hashes, routes, and feature intent.
- **Contain immediately after approval:** recovery, admin self-registration, database exposure, uploads, raw errors, request-time seeding.
- **Repair before visual migration:** CSRF/sessions/authz/validation, profile corruption, lending/inventory/sales models, transactions/idempotency, migrations/backups, runtime dependencies.
- **Redesign incrementally:** shared shell/components, catalogue/profile/admin workflows, branch versus attendance naming, conversations, reports.
- **Defer:** holds/fines/notifications/recommendations/granular permissions/dark theme until prerequisite core data is authoritative.

No Phase 1 work should begin without owner approval of [pageflow-roadmap.md](pageflow-roadmap.md).
