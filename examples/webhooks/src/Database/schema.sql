-- `reference` is the merchantTxRef the caller chose; `transaction_id` is Nomba's own
-- transfer id (absent on a pending result); `session_id` is what GET /v1/transfers/{id}
-- actually looks up by (see this plan's Global Constraints on "Lookup-by-ID reality").
CREATE TABLE IF NOT EXISTS transfers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reference TEXT NOT NULL UNIQUE,
    transaction_id TEXT,
    session_id TEXT,
    status TEXT NOT NULL DEFAULT 'pending',
    amount REAL,
    request_payload TEXT,
    response_payload TEXT,
    created_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP),
    updated_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

-- One row per webhook delivery, logged regardless of whether the signature was valid or
-- it matched a known transfer -- same audit-trail pattern as examples/global.
CREATE TABLE IF NOT EXISTS webhook_deliveries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type TEXT,
    transaction_id TEXT,
    signature_valid INTEGER NOT NULL,
    payload TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'received',
    error TEXT,
    created_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);
