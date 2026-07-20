CREATE TABLE audit_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    occurred_at_utc TEXT NOT NULL,
    actor_user_id INTEGER NOT NULL,
    action TEXT NOT NULL
        CHECK (length(action) BETWEEN 1 AND 100),
    resource_type TEXT NOT NULL
        CHECK (length(resource_type) BETWEEN 1 AND 80),
    resource_id TEXT,
    metadata_json TEXT NOT NULL DEFAULT '{}',
    FOREIGN KEY (actor_user_id) REFERENCES users(id)
);

CREATE INDEX audit_events_actor_time_idx
    ON audit_events (actor_user_id, occurred_at_utc DESC, id DESC);

CREATE INDEX audit_events_resource_idx
    ON audit_events (resource_type, resource_id, occurred_at_utc DESC, id DESC);

CREATE INDEX audit_events_action_time_idx
    ON audit_events (action, occurred_at_utc DESC, id DESC);
