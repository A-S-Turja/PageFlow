-- PageFlow migration 20260717121000: additive one-time account recovery tokens.
--
-- The ordered migration runner owns BEGIN/COMMIT and the schema-migrations
-- ledger. Existing users.reset_code/reset_expiry columns and every existing
-- record are deliberately preserved for compatibility observation.

CREATE TABLE account_recovery_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL CHECK (account_id > 0),
    token_hash_sha256 TEXT NOT NULL UNIQUE
        CHECK (
            length(token_hash_sha256) = 64
            AND token_hash_sha256 NOT GLOB '*[^0-9a-f]*'
        ),
    issued_at_utc TEXT NOT NULL CHECK (length(issued_at_utc) = 20),
    expires_at_utc TEXT NOT NULL
        CHECK (length(expires_at_utc) = 20 AND expires_at_utc > issued_at_utc),
    activated_at_utc TEXT CHECK (
        activated_at_utc IS NULL
        OR (
            length(activated_at_utc) = 20
            AND activated_at_utc >= issued_at_utc
            AND activated_at_utc < expires_at_utc
        )
    ),
    used_at_utc TEXT CHECK (
        used_at_utc IS NULL
        OR (
            length(used_at_utc) = 20
            AND activated_at_utc IS NOT NULL
            AND used_at_utc >= activated_at_utc
            AND used_at_utc < expires_at_utc
        )
    ),
    invalidated_at_utc TEXT CHECK (
        invalidated_at_utc IS NULL
        OR (length(invalidated_at_utc) = 20 AND invalidated_at_utc >= issued_at_utc)
    ),
    CHECK (invalidated_at_utc IS NULL OR used_at_utc IS NULL),
    FOREIGN KEY (account_id) REFERENCES users(id)
);

CREATE INDEX account_recovery_tokens_account_state_idx
    ON account_recovery_tokens (
        account_id,
        used_at_utc,
        invalidated_at_utc,
        expires_at_utc DESC,
        id DESC
    );

CREATE INDEX account_recovery_tokens_expiry_idx
    ON account_recovery_tokens (expires_at_utc, id);
