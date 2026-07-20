-- PageFlow migration 20260717122000: additive abuse controls and private media ledger.

CREATE TABLE rate_limit_buckets (
    bucket_key_sha256 TEXT PRIMARY KEY
        CHECK (
            length(bucket_key_sha256) = 64
            AND bucket_key_sha256 NOT GLOB '*[^0-9a-f]*'
        ),
    scope TEXT NOT NULL
        CHECK (scope IN ('login', 'registration', 'recovery', 'comments', 'reactions', 'messages')),
    window_started_at INTEGER NOT NULL CHECK (window_started_at >= 0),
    window_expires_at INTEGER NOT NULL CHECK (window_expires_at > window_started_at),
    hit_count INTEGER NOT NULL CHECK (hit_count >= 0),
    blocked_until INTEGER NOT NULL DEFAULT 0 CHECK (blocked_until >= 0),
    expires_at INTEGER NOT NULL CHECK (expires_at >= window_expires_at),
    updated_at INTEGER NOT NULL CHECK (updated_at >= window_started_at)
);

CREATE INDEX rate_limit_buckets_expiry_idx
    ON rate_limit_buckets (expires_at ASC, bucket_key_sha256 ASC);

CREATE INDEX rate_limit_buckets_scope_window_idx
    ON rate_limit_buckets (scope ASC, window_expires_at ASC, bucket_key_sha256 ASC);

CREATE TABLE media_assets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    public_id TEXT NOT NULL UNIQUE
        CHECK (
            length(public_id) = 32
            AND public_id NOT GLOB '*[^0-9a-f]*'
        ),
    owner_user_id INTEGER,
    purpose TEXT NOT NULL
        CHECK (purpose IN ('profile', 'author', 'book_cover', 'news')),
    original_storage_key TEXT NOT NULL UNIQUE
        CHECK (
            length(original_storage_key) = 46
            AND original_storage_key GLOB 'originals/[0-9a-f]*.bin'
            AND substr(original_storage_key, 11, 32) NOT GLOB '*[^0-9a-f]*'
        ),
    served_storage_key TEXT NOT NULL UNIQUE
        CHECK (
            length(served_storage_key) = 43
            AND served_storage_key GLOB 'served/[0-9a-f]*.png'
            AND substr(served_storage_key, 8, 32) NOT GLOB '*[^0-9a-f]*'
        ),
    original_sha256 TEXT NOT NULL
        CHECK (length(original_sha256) = 64 AND original_sha256 NOT GLOB '*[^0-9a-f]*'),
    served_sha256 TEXT NOT NULL
        CHECK (length(served_sha256) = 64 AND served_sha256 NOT GLOB '*[^0-9a-f]*'),
    original_mime TEXT NOT NULL
        CHECK (original_mime IN ('image/jpeg', 'image/png', 'image/webp')),
    served_mime TEXT NOT NULL DEFAULT 'image/png'
        CHECK (served_mime = 'image/png'),
    original_bytes INTEGER NOT NULL CHECK (original_bytes BETWEEN 1 AND 10485760),
    served_bytes INTEGER NOT NULL CHECK (served_bytes BETWEEN 1 AND 15728640),
    width INTEGER NOT NULL CHECK (width BETWEEN 1 AND 4096),
    height INTEGER NOT NULL CHECK (height BETWEEN 1 AND 4096),
    created_at_utc TEXT NOT NULL,
    FOREIGN KEY (owner_user_id) REFERENCES users(id)
);

CREATE INDEX media_assets_owner_time_idx
    ON media_assets (owner_user_id ASC, created_at_utc DESC, id DESC);

CREATE INDEX media_assets_purpose_time_idx
    ON media_assets (purpose ASC, created_at_utc DESC, id DESC);
