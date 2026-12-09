-- One row per bill payment attempt, across every biller. `reference` is the merchantTxRef
-- the caller chose (the idempotency key); `transaction_id` is Nomba's own id (absent on a
-- pending result); data purchases carry no `amount` (they're bought by `productId` instead).
CREATE TABLE IF NOT EXISTS bill_payments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    biller_type TEXT,
    reference TEXT NOT NULL UNIQUE,
    transaction_id TEXT,
    status TEXT NOT NULL DEFAULT 'pending',
    amount REAL,
    request_payload TEXT,
    response_payload TEXT,
    created_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP),
    updated_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

-- One row per webhook delivery, logged regardless of whether the signature was valid or
-- it matched a known payment.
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
