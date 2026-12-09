![webhooks](../../assets/banner.svg)

# webhooks

A small, hand-rolled PHP server for exercising the
[`nomba/nomba-php-sdk`](https://packagist.org/packages/nomba/nomba-php-sdk)
Composer package's **bank transfer** features — plus receiving, verifying,
and handling the asynchronous webhooks Nomba sends back about them (success,
pending, failed, etc).

This is the same structure every example app in this repo follows — a
`Common/Router` + a single front controller dispatching to
`Modules/<domain>/<Domain>Controller` → `<Domain>Service`, the same env
validation, the same logger, the same webhook-verification approach —
applied to bank transfers:

```
src/
├── Common/            # Router, Response envelopes, Logger, exceptions
├── Config/             # Env — validated environment variables
├── Database/            # Connection (PDO/SQLite) + schema.sql
├── NombaClient.php        # the shared, configured SDK client
└── Modules/
    ├── Transfer/             # /v1/transfers
    └── Webhooks/               # /v1/webhooks/nomba + /v1/webhooks/repush
```

Each domain follows a **controller → service** split: controllers only know
about the HTTP request/response, services only know about the Nomba SDK and
the database.

## Requirements

- **PHP 8.1+** with the `curl`, `json`, and `pdo_sqlite` extensions, and
  [Composer](https://getcomposer.org).
- A **Nomba sandbox account** with API credentials (account ID, client ID,
  client secret, and a webhook signature key), with bank transfer access
  enabled.
- A **public URL** if you want Nomba to actually deliver webhooks to this
  server (e.g. [ngrok](https://ngrok.com) or [cloudflared](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/))
  — Nomba can't reach `localhost`.

## Setup

1. Install dependencies:

   ```bash
   composer install
   ```

2. Copy the env template and fill in your sandbox credentials:

   ```bash
   cp .env.example .env
   ```

   | Variable | Required | Default | Description |
   | --- | --- | --- | --- |
   | `NOMBA_ACCOUNT_ID` | yes | — | Your Nomba parent account ID |
   | `NOMBA_CLIENT_ID` | yes | — | API client ID |
   | `NOMBA_CLIENT_SECRET` | yes | — | API client secret |
   | `NOMBA_ENVIRONMENT` | no | `sandbox` | `sandbox` or `production` — must match your credentials |
   | `NOMBA_WEBHOOK_SECRET` | yes | — | The signature key configured on your webhook subscription; used to verify incoming `/v1/webhooks/nomba` deliveries |
   | `DATABASE_PATH` | no | `./webhooks_example.db` | Where the local SQLite database file is created — see [Database](#database) |

   Every required variable is validated at boot by `Config\Env::load()`: a
   missing or malformed value crashes the process immediately with a clear
   error instead of failing later, mid-request.

3. Start the server:

   ```bash
   composer start
   ```

   This runs `php -S 0.0.0.0:43902 -t public public/index.php` — PHP's own
   built-in development server, no framework involved. It prints its own
   startup banner (`PHP ... Development Server ... started`); this app does
   not print a route list on boot. See [API reference](#api-reference) below
   for the full route table instead.

## Scripts

| Command | What it does |
| --- | --- |
| `composer start` | Runs the server (`php -S 0.0.0.0:43902 -t public public/index.php`) |
| `composer test` | Runs the test suite (PHPUnit) |
| `composer lint` | Runs static analysis (PHPStan) |

## Database

Every transfer gets a row in a local SQLite database (`DATABASE_PATH`,
default `./webhooks_example.db`), via PDO's `sqlite` driver — no ORM, no
build step. `src/Database/Connection.php` opens the connection and applies
`src/Database/schema.sql` (idempotent `CREATE TABLE IF NOT EXISTS`
statements) on every boot. Two tables:

- `transfers` — one row per `initiateTransfer` call, keyed on `reference`
  (the `merchantTxRef` the caller chose). `transaction_id` is Nomba's own
  transfer id (absent on a pending result); `session_id` is what
  `GET /v1/transfers/{transfer_id}` actually looks up by, but a pending row
  very often has no `session_id` either — see
  [Transfer outcomes](#transfer-outcomes) and the
  [API reference](#api-reference) below.
- `webhook_deliveries` — every webhook delivery, logged independent of
  whether the signature was valid or it matched a known transfer — see
  [Webhooks](#webhooks).

## API reference

All routes are mounted under the `/v1` prefix (except `/health`), registered
directly in `public/index.php` (there's no separate route-table file — the
front controller builds the router, wires each route to its controller
method, then dispatches and translates exceptions to HTTP status codes in
one place).

#### `GET /health`

```bash
curl http://localhost:43902/health
```

Always returns `{"status": "ok"}` — no SDK call, no database access.

#### `GET /v1/transfers/banks`

Lists the banks usable as a transfer destination.

```bash
curl http://localhost:43902/v1/transfers/banks
```

#### `POST /v1/transfers/lookup-bank-account`

Resolves an account number to its account name. Always call this before
`initiateTransfer` to confirm the destination account is valid.

```bash
curl -X POST http://localhost:43902/v1/transfers/lookup-bank-account \
  -H "Content-Type: application/json" \
  -d '{"accountNumber": "1234567890", "bankCode": "044"}'
```

| Field | Rule |
| --- | --- |
| `accountNumber` | required — exactly 10 characters |
| `bankCode` | required — 3-6 characters |

#### `POST /v1/transfers`

Initiates a bank transfer.

```bash
curl -X POST http://localhost:43902/v1/transfers \
  -H "Content-Type: application/json" \
  -d '{
    "amount": 1000,
    "accountNumber": "1234567890",
    "accountName": "Jane Doe",
    "bankCode": "044",
    "merchantTxRef": "txn-001"
  }'
```

| Field | Rule |
| --- | --- |
| `amount` | required, a positive number |
| `accountNumber` | required — exactly 10 characters |
| `accountName` | required |
| `bankCode` | required — 3-6 characters |
| `merchantTxRef` | required — your idempotency key |
| `senderName` | optional |
| `narration` | optional |

Missing any of the required fields returns a `400` before the SDK is even
called. The response is whatever the SDK call resolves to — see
[Transfer outcomes](#transfer-outcomes) below.

#### `GET /v1/transfers/{transfer_id}`

Looks up a transfer's current status, and refreshes the stored row with the
latest status. **`{transfer_id}` is the session ID** returned when the
transfer was created (under the response's `meta.sessionId` field), not the
`merchantTxRef` you chose — `TransferService::getTransferDetails` calls the
SDK's `requeryBySession($sessionId)`. This only works once a session id is
known; a pending transfer frequently has none yet (see
[Transfer outcomes](#transfer-outcomes)), so for a pending row the webhook —
matched on `merchantTxRef`, which you always have — is what actually settles
it, not this route.

```bash
curl http://localhost:43902/v1/transfers/<sessionId from the create response>
```

#### `POST /v1/webhooks/nomba`

Where Nomba delivers transfer webhook events. Not meant to be called
directly — see [Webhooks](#webhooks) below.

#### `POST /v1/webhooks/repush`

Asks Nomba to resend a previously-delivered webhook event — useful after
fixing a bug in your handler, without waiting for Nomba's own retry window.
Backed by `$nomba->webhooks->repush($hookRequestId)`.

```bash
curl -X POST http://localhost:43902/v1/webhooks/repush \
  -H "Content-Type: application/json" \
  -d '{"hookRequestId": "<id of a previously-delivered event>"}'
```

| Field | Rule |
| --- | --- |
| `hookRequestId` | required, non-empty |

Missing or empty `hookRequestId` returns a `400` before the SDK is called.

Every successful response is wrapped the same way
(`{"message", "timestamp", "status", "data"}`), and every error the same way
(`{"statusCode", "message", "error"}`), with a status code that matches the
failure — `400` for a bad request body, `401` for a bad webhook signature,
`404` for an unknown route, `500` for anything unexpected (see
`src/Common/Response.php`).

## Transfer outcomes

`TransferService::initiateTransfer` genuinely resolves to one of **three**
outcomes — unlike `examples/global`'s Payout module, Transfers V2 does
support a real `pendingCodes`/`onPending` path:

| Outcome | What this app does |
| --- | --- |
| success (`onSuccess` hook fires) | Upserts the `transfers` row with `status = 'success'`, storing the transfer id and session id, and returns the result |
| pending (`onPending` hook fires) | Upserts the `transfers` row with `status = 'pending'`. Per `Transfers::bankTransfer()`'s own docblock, `status` is the *only* field guaranteed on a `"201"` (processing) response — a session id (or transaction id) is often simply not there yet, so the row is frequently stored with `session_id = NULL`. **Do not requery by session id in that case — there's no session id to requery with.** The transfer's `merchantTxRef` is always known (the caller chose it), so wait for the webhook, which matches on `merchantTxRef` and will settle the row later. If you need to look the transaction up before the webhook arrives, use `$nomba->requery->fetchParentTransaction(['merchantTxRef' => ...])` instead (not wired up as a route here). Never retry `initiateTransfer` under a new `merchantTxRef` for a pending result. |
| failed (`\Nomba\NombaException` is thrown) | Upserts the `transfers` row as `status = 'failed'`, logs a warning, and re-throws — the front controller then maps it to an error response via the SDK exception's own `status`/`description` |
| outcome unknown (`\Nomba\OutcomeUnknownException` is thrown) | A timeout, network error, 5xx, or 409 left the true outcome unknown — it may have gone through anyway. Upserts the `transfers` row as `status = 'unknown'` (never `'failed'` — that would wrongly suggest a retry under a new reference is safe), logs a warning with the `merchantTxRef`, and re-throws. `public/index.php` maps this to a `202` (not a `500`), with a message saying not to retry under a new reference until the webhook or a requery confirms what happened. |

Both hooks are always supplied to `bankTransfer()`, so `\Nomba\UnconfirmedOutcomeException`
(thrown only when a `201` comes back with no `onPending` handler) can never
actually come out of this call. `public/index.php` still catches it
defensively and surfaces it as a `200` with the pending data, in case that
ever changes.

## Webhooks

`POST /v1/webhooks/nomba` logs the raw payload, then verifies the
`nomba-signature`/`nomba-timestamp` headers against `NOMBA_WEBHOOK_SECRET`
using the SDK's `\Nomba\Webhook::verify()`, **before** doing anything else.
A delivery is always recorded in `webhook_deliveries` regardless of outcome.
An invalid signature — and, indistinguishably, a payload that fails to
decode as JSON even with a valid signature — both result in a `401` and the
event is never processed further. A valid, well-formed delivery is handed to
`src/Modules/Webhooks/WebhooksService.php::handleWebhookEvent()`, which
upserts the matching `transfers` row for `payment_success`/`payout_success`
(as `success`) and `payment_failed`/`payout_refund` (as `failed`) events,
matching on `merchantTxRef` first (since a pending transfer has no
`transaction_id` yet) and falling back to `transaction_id` for events that
don't carry a `merchantTxRef`.

`POST /v1/webhooks/repush` (see [API reference](#post-v1webhooksrepush)
above) asks Nomba to resend one previously-delivered event instead of
waiting for Nomba's own retry window — handy after you've just fixed a bug
in `handleWebhookEvent` and want to replay the event that exposed it, rather
than triggering a brand new transfer. The `hookRequestId` to repush comes
from `$nomba->webhooks->eventLogs()`, which isn't exposed as a route here
but is available wherever `NombaClient::make()`'s client is used.

To receive real webhooks locally:

1. Start a tunnel: `ngrok http 43902` (the port `composer start` listens on).
2. In the Nomba dashboard, under **Developer → Webhook Setup**, set the URL
   to `https://<your-tunnel-domain>/v1/webhooks/nomba`, and set the
   signature key to the same value as your `NOMBA_WEBHOOK_SECRET`. Subscribe
   to the transfer events you care about (e.g. `payment_success`,
   `payment_failed`, `payout_success`, `payout_refund`).

## Project structure

```
src/
├── Common/
│   ├── Router.php              # tiny path-template router
│   ├── Response.php            # success/error JSON envelopes
│   ├── Logger.php              # NestJS-style console logger
│   ├── HttpException.php       # thrown for a 4xx with a message
│   └── RouteNotFoundException.php
├── Config/
│   └── Env.php                 # validated environment variables
├── Database/
│   ├── Connection.php          # opens the PDO/SQLite connection, applies schema.sql
│   └── schema.sql               # transfers, webhook_deliveries
├── NombaClient.php              # the shared, configured SDK client
└── Modules/
    ├── Transfer/
    │   ├── TransferController.php
    │   └── TransferService.php
    └── Webhooks/
        ├── WebhooksController.php
        └── WebhooksService.php
public/
└── index.php                    # front controller: route table + dispatch
```

## Logging

Console output is formatted to look like NestJS's default logger (pid,
timestamp, level, `[Context]` tag) via the small, dependency-free `Logger`
class in `src/Common/Logger.php` — no logging framework dependency.

There's no separate request-logging middleware: `public/index.php` itself
times the whole request/dispatch cycle and logs one line per request
(`METHOD path statusCode durationMs`) right before writing the response.
The raw webhook payload is also logged by `WebhooksController` before
signature verification or any processing, so a rejected or malformed
delivery still leaves a record of what was sent.

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| Crash on boot with "Missing or invalid environment variables" | A required env var is missing or empty — check `.env` against the table above |
| A Nomba API call throws | Wrong credentials, or `NOMBA_ENVIRONMENT` doesn't match the credential pair (sandbox vs. production), or bank transfer isn't enabled on the account |
| Webhook always gets `401` | The dashboard's signature key and `NOMBA_WEBHOOK_SECRET` don't match, or you restarted the server after changing `.env` without it picking up the new value |
| `GET /v1/transfers/{transfer_id}` 404s or errors with a `merchantTxRef` | That route looks up by **session ID**, not `merchantTxRef` — use the `meta.sessionId` from the create response instead |
| A pending transfer never updates and has no `session_id` | Expected — a `"201"` response only guarantees `status`, not a session id. Wait for the webhook (matched on `merchantTxRef`); don't requery by session id, there's none to requery with |
| A route 404s | Remember the `/v1` prefix (except `/health`) — routes aren't mounted at the bare path |

## License

MIT
