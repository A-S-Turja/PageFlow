-- PageFlow migration 20260717075420: additive account-status boundary.
--
-- The CLI migration runner owns BEGIN/COMMIT and records this file in
-- schema_migrations in the same transaction. Do not execute this file directly.
-- SQLite does not support ADD COLUMN IF NOT EXISTS on the supported baseline;
-- replay safety therefore comes from the ordered ledger and checksum validation.
-- If the column exists without its ledger row, stop and reconcile it as an
-- interrupted/manual change instead of attempting a destructive rollback.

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

-- SQLite exposes the constant default for every existing row without an UPDATE.
-- The runner verifies that every existing account resolves to active and that
-- every pre-existing users-column value remains byte-for-byte equivalent.
