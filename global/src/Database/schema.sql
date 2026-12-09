-- `reference` is Nomba's own `transactionReference` from initiate_inflow's result -- there's
-- no caller-chosen idempotency key to key this on instead, since the SDK dedupes on an
-- idempotency_key that isn't echoed back in InflowResult.
CREATE TABLE IF NOT EXISTS inflows (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reference TEXT NOT NULL UNIQUE,
    status TEXT NOT NULL DEFAULT 'pending',
    amount REAL,
    currency TEXT,
    phone_number TEXT,
    topup_vendor TEXT,
    request_payload TEXT,
    response_payload TEXT,
    created_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP),
    updated_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

-- `reference` is the idempotency_key chosen by the caller for authorize_transfer/
-- authorize_exchange; `transaction_id` is Nomba's own wt_transaction_id, filled in once known
-- (absent on a pending result). `type` distinguishes a transfer row from an exchange row in
-- this one shared table. `status` is always one of the SDK's own PayoutStatus values
-- (PROCESSING/COMPLETED/FAILED/PENDING), plus REFUNDED for a payout_refund webhook -- every
-- write path (hooks, get_payout_transaction, the webhook) uses this one vocabulary.
CREATE TABLE IF NOT EXISTS payouts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reference TEXT NOT NULL UNIQUE,
    transaction_id TEXT,
    type TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING',
    amount REAL,
    source_currency TEXT,
    destination_currency TEXT,
    request_payload TEXT,
    response_payload TEXT,
    created_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP),
    updated_at TEXT NOT NULL DEFAULT (CURRENT_TIMESTAMP)
);

-- One row per webhook delivery, logged regardless of whether the signature was valid or it
-- matched a known payout/inflow -- an audit trail independent of the payouts/inflows tables,
-- and a hook point for a future processor to read unprocessed (status = 'received') deliveries from.
--
-- status: received (logged, not yet handled) -> processed (handled without error) or
-- failed (handler raised); rejected (signature was invalid, never handled).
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
