# PageFlow

PageFlow is a library management application built with server-rendered PHP, SQLite, CSS, and JavaScript. Readers can explore the catalogue, borrow books, and place orders. Library staff manage branch inventory, fulfil orders, and process loans and returns. The project grew out of the Novel NEST database management system.

This guide describes the ready-to-run version of PageFlow. The source currently on GitHub predates that version. Use the ready-to-run source and its matching database snapshot to try the features below.

## What you can do

- **Browse the library.** Search the catalogue, explore author profiles, and read community news. The demo catalogue includes 413 verified titles with local cover images and prices in Bangladeshi taka (BDT).
- **Use the reader portal.** Register, manage a cart, choose branch pickup or address delivery, request loans, track due dates, and view orders, receipts, and account activity. New readers receive ৳2,000 in demo credit.
- **Manage library operations.** Use the administrator dashboard to manage books, authors, accounts, and branches. Staff can adjust stock, prices, and discounts, fulfil orders, approve loan requests, and record returns.

Checkout supports cash and simulated bKash, Nagad, and Rocket payments. The simulated options deduct PageFlow credit and generate a PDF payment slip.

## Run locally

Use PHP 8.1 or later with the `pdo_sqlite` and `fileinfo` extensions. Install the `sqlite3` command-line tool for database backup and restore, and FFmpeg for profile image processing.

### Ready-to-run copy

If your copy already has a working `config/pageflow.local.php` and its private database, start the development server from the repository root:

```bash
cd pageflow-share
PAGEFLOW_ENV=development PAGEFLOW_TIMEZONE=Asia/Dhaka \
  php -S 127.0.0.1:8000 -t public
```

Open [PageFlow](http://127.0.0.1:8000), [browse the catalogue](http://127.0.0.1:8000/books.php), or [register as a reader](http://127.0.0.1:8000/register.php). Use the [administrator sign-in](http://127.0.0.1:8000/login.php?portal=admin) with the demo administrator account supplied with your installation. The web server’s document root is `pageflow-share/public/`.

### Fresh checkout or moved installation

Git tracks the source, migration scripts, and example configuration. For a runnable installation, obtain a compatible PageFlow SQLite snapshot from the project maintainer or use the one supplied with your ready-to-run archive.

1. Create a private directory outside the repository, such as `~/PageFlow-data`, with permissions `0700`. Restore the snapshot there as `nn_library.sqlite` and set the database file permissions to `0600`. Add `logs/`, `uploads/`, `sessions/`, and `secrets/` directories with permissions `0700`.
2. From `pageflow-share/`, copy `config/pageflow.example.php` to `config/pageflow.local.php`. Replace the example paths with the absolute paths to your database, log file, uploads directory, sessions directory, and rate-limit key. Give the local configuration permissions `0600`.
3. Create the rate-limit key once at the path you configured. For the example runtime directory, use:

   ```bash
   (umask 077 && php -r '
   $file = fopen($argv[1], "xb");
   if (!$file) {
       exit(1);
   }
   fwrite($file, random_bytes(64));
   fclose($file);
   ' "$HOME/PageFlow-data/secrets/rate-limit.key")
   ```

4. Verify the database schema before starting the server:

   ```bash
   php bin/pageflow-migrate.php verify \
     --database="$HOME/PageFlow-data/nn_library.sqlite" \
     --through=20260724030000
   ```

   For an older snapshot, use `plan` with the same arguments to inspect pending migrations. Create a verified SQLite backup before applying any migration, and use `php bin/pageflow-migrate.php --help` for the migration command. Once verification passes, use the server command above from `pageflow-share/`.

## Project layout

| Path under `pageflow-share/` | Contents |
| --- | --- |
| `public/` | Web entry points, stylesheets, scripts, and public images |
| `app/` | Account, catalogue, lending, fulfilment, media, and authorization services |
| `config/` | Runtime configuration example |
| `database/migrations/` | Ordered SQLite schema changes |
| `db/` | Catalogue and author data manifests |
| `bin/` | Migration, catalogue, and maintenance commands |
| `tests/` | Static, unit, migration, and HTTP checks |

## Tests and documentation

Run these checks from `pageflow-share/`:

```bash
php tests/pageflow_ui_static.php
php tests/pageflow_catalogue_pricing.php
php tests/pageflow_fulfilment_unit.php
php tests/pageflow_reader_credit_roles.php
```

The [application guide](pageflow-share/README.md) covers the source in this repository. The ready-to-run copy also includes `docs/pageflow-catalogue-restoration.md` for catalogue provenance and `docs/pageflow-fulfilment-workflows.md` for order, loan, and inventory workflows.
