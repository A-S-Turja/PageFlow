# PageFlow

PageFlow is a server-rendered PHP and SQLite library platform evolved from the original Novel NEST DBMS project. It preserves the existing catalogue, authors, users, lending, sales, branch activity, news, comments, reactions, messages, statements, receipts, and administrator tools while adding a private runtime boundary, centralized security controls, ordered migrations, and a cohesive responsive interface.

## What changed

### PageFlow interface

- A shared PageFlow header, responsive navigation, account controls, and footer across every public compatibility route.
- A restrained indigo/teal visual identity with a text-based PageFlow mark.
- Rebuilt home, sign-in, registration, recovery, about, catalogue, book-detail, author-directory, author-profile, and administrator-dashboard experiences.
- A shared component system for buttons, fields, cards, notices, tables, pagination, filters, empty states, dashboards, statements, and receipts.
- Catalogue and author pagination to avoid rendering the entire database in one response.
- Responsive layouts from small phones through large desktops.
- Visible keyboard focus, semantic landmarks, labelled navigation, labelled auth/community forms, skip navigation, reduced-motion support, and print styles.
- Minimal progressive JavaScript for the mobile menu, table scrolling, and safe external links. Core forms and navigation work without JavaScript.

### Application foundation

- `public/` is the only web document root.
- The database, configuration, logs, sessions, backups, and private media live outside the served repository.
- Central session, CSRF, authorization, validation, redirects, escaping, security headers, and production error handling.
- Public registration creates ordinary reader accounts only.
- Administrator provisioning is local and controlled rather than public.
- Token-based recovery, rate-limiting services, private media validation/re-encoding, and administrator audit events.
- User-owned and administrator mutations use explicit authorization and protected POST actions.

## Requirements

- PHP 8.1 or newer
- PDO SQLite and Fileinfo PHP extensions
- SQLite CLI for backup and migration verification
- FFmpeg for secure image re-encoding tests and media processing
- Git

Check the PHP extensions:

```bash
php -m | grep -Ei 'pdo_sqlite|sqlite3|fileinfo'
```

## Installation

### 1. Clone or restore the repository

```bash
git clone -b main /path/to/pageflow-finished-main.bundle pageflow
cd pageflow
```

### 2. Create private runtime directories

```bash
install -d -m 0700 \
  "$HOME/PageFlow-data/logs" \
  "$HOME/PageFlow-data/uploads" \
  "$HOME/PageFlow-data/sessions" \
  "$HOME/PageFlow-data/secrets"
```

Create a private rate-limit key once:

```bash
php -r '
$path = $argv[1];
file_put_contents($path, random_bytes(64), LOCK_EX);
chmod($path, 0600);
' "$HOME/PageFlow-data/secrets/rate-limit.key"
```

### 3. Configure PageFlow

Copy the example:

```bash
cp config/pageflow.example.php config/pageflow.local.php
chmod 0600 config/pageflow.local.php
```

Set these values to absolute private paths outside the repository:

```php
return [
    'database_path' => '/home/USER/PageFlow-data/nn_library.sqlite',
    'error_log_path' => '/home/USER/PageFlow-data/logs/pageflow-error.log',
    'media_root' => '/home/USER/PageFlow-data/uploads',
    'session_path' => '/home/USER/PageFlow-data/sessions',
    'rate_limit_secret_path' => '/home/USER/PageFlow-data/secrets/rate-limit.key',
];
```

The configured SQLite database must already exist. PageFlow intentionally refuses to create a silent empty production database.

### 4. Plan and apply migrations

Always create and verify an SQLite-aware backup before an active migration.

```bash
DB="$HOME/PageFlow-data/nn_library.sqlite"

php bin/pageflow-migrate.php plan \
  --database="$DB" \
  --through=20260717122000
```

Review the exact active-database syntax:

```bash
php bin/pageflow-migrate.php --help
```

After applying, verify the boundary:

```bash
php bin/pageflow-migrate.php verify \
  --database="$DB" \
  --through=20260717122000
```

### 5. Run PageFlow

```bash
PAGEFLOW_ENV=development php -S 127.0.0.1:8000 -t public
```

Open `http://127.0.0.1:8000`.

Do not serve the repository root. Only `public/` is intended to be web-accessible.

## Administrator provisioning

Public registration can never create an administrator. Review the local CLI commands:

```bash
php bin/pageflow-admin.php --help
```

Provide passwords or invitation material through private mode-`0600` files or standard input as documented by the CLI. Do not place secrets in shell history or Git.

## Tests

Run the UI and source checks:

```bash
php tests/pageflow_ui_static.php
php tests/phase1b_static.php
php tests/phase2a_static.php
php tests/phase2b_static.php
php tests/phase2c_static.php
php tests/phase3a_identity_static.php
php tests/phase3b_recovery_static.php
php tests/phase3c_static.php
```

Run syntax validation:

```bash
find . -type f -name '*.php' -not -path './vendor/*' -print0 \
  | xargs -0 -n1 php -l
```

The PDO-backed unit, migration, and HTTP suites require PDO SQLite. HTTP suites use explicitly configured disposable databases and localhost servers; invoke a suite without its environment variables to see its usage instructions.

## Project structure

```text
public/                  Only served directory and route wrappers
public/assets/           PageFlow CSS, JavaScript, covers, authors, and public images
app/UI/PageChrome.php    Shared PageFlow navigation, shell, branding, and footer
app/                     Security, HTTP, validation, account, media, and admin services
config/                  Committed example and ignored machine-local configuration
database/migrations/     Ordered additive SQLite migrations
includes/                Private database and error bootstrap
tests/                   Static, unit, migration, HTTP, security, media, and UI checks
docs/                    Audit, roadmap, phase records, and final report
*.php                    Private route implementations reached through public wrappers
```

## Important current limitations

- Production password recovery stays unavailable until a real private delivery adapter, such as reviewed email delivery, is configured.
- Existing legacy lending, inventory, and sales records are preserved; deeper normalized circulation, reservations, order items, and notification workflows remain future database-governance work.
- Secure media services exist, but some legacy forms still intentionally keep uploads unavailable until each workflow is connected to the central service.
- The known legacy relationship violations documented in the audit are preserved rather than silently deleted.

See [`docs/pageflow-final-report.md`](docs/pageflow-final-report.md) for the redesign scope and verification record.
