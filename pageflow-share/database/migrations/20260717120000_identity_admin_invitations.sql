-- PageFlow migration 20260717120000: identity and local administrator provisioning.
--
-- The ordered migration runner owns the transaction and ledger row. Existing
-- user values and password hashes are not rewritten. Normalized identity
-- uniqueness is prospective: legacy rows remain authoritative and untouched,
-- while newly provisioned accounts reserve normalized values in the separate
-- account_identity_claims table.

ALTER TABLE users
    ADD COLUMN auth_version INTEGER NOT NULL DEFAULT 1
    CHECK (auth_version BETWEEN 1 AND 2147483647);

CREATE TABLE account_identity_claims (
    identity_type TEXT NOT NULL
        CHECK (identity_type IN ('username', 'email')),
    normalized_value TEXT NOT NULL
        CHECK (
            length(normalized_value) BETWEEN 3 AND 254
            AND normalized_value = lower(trim(normalized_value))
            AND instr(normalized_value, char(0)) = 0
        ),
    user_id INTEGER NOT NULL,
    claimed_at_utc TEXT NOT NULL,
    PRIMARY KEY (identity_type, normalized_value),
    UNIQUE (user_id, identity_type),
    FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE TABLE admin_invitations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    token_hash_sha256 TEXT NOT NULL UNIQUE
        CHECK (
            length(token_hash_sha256) = 64
            AND token_hash_sha256 NOT GLOB '*[^0-9a-f]*'
        ),
    issued_by_user_id INTEGER NOT NULL,
    issued_at_utc TEXT NOT NULL
        CHECK (length(issued_at_utc) = 20),
    expires_at_utc TEXT NOT NULL
        CHECK (
            length(expires_at_utc) = 20
            AND expires_at_utc > issued_at_utc
        ),
    consumed_at_utc TEXT,
    consumed_by_user_id INTEGER,
    CHECK (
        (consumed_at_utc IS NULL AND consumed_by_user_id IS NULL)
        OR
        (consumed_at_utc IS NOT NULL AND consumed_by_user_id IS NOT NULL)
    ),
    FOREIGN KEY (issued_by_user_id) REFERENCES users(id),
    FOREIGN KEY (consumed_by_user_id) REFERENCES users(id)
);

CREATE INDEX admin_invitations_pending_expiry_idx
    ON admin_invitations (consumed_at_utc, expires_at_utc, id);

CREATE INDEX admin_invitations_issuer_idx
    ON admin_invitations (issued_by_user_id, issued_at_utc, id);
