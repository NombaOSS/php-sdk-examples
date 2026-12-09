# bills

A small, hand-rolled PHP server for exercising the
[`nomba/nomba-php-sdk`](https://packagist.org/packages/nomba/nomba-php-sdk)
Composer package's **bill payment** features — electricity, cable TV, betting,
airtime and data — plus a cross-biller customer subscription-history lookup,
and receiving, verifying, and handling the asynchronous webhooks Nomba sends
back about those payments (success, pending, failed, etc).

This is the same structure as the other example apps in this repo — a
`Common/Router` + a single front controller dispatching to
`Modules/<domain>/<Domain>Controller` → `<Domain>Service`, the same env
validation, the same logger, the same webhook-verification approach — applied
to bill payments:

```
src/
├── Common/            # Router, Response envelopes, Logger, exceptions
├── Config/            # Env — validated environment variables
├── Database/          # Connection (PDO/SQLite) + schema.sql
├── NombaClient.php    # the shared, configured SDK client
└── Modules/
    ├── Bills/         # /v1/bills/*
    └── Webhooks/      # /v1/webhooks/nomba
```

Each domain follows a **controller → service** split: controllers only know
about the HTTP request/response, services only know about the Nomba SDK and
the database.

## Requirements

- **PHP 8.1+** with the `pdo_sqlite` extension, and
  [Composer](https://getcomposer.org).
- A **Nomba sandbox account** with API credentials (account ID, client ID,
  client secret, and a webhook signature key), with bill payment access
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
   | `DATABASE_PATH` | no | `./bills_example.db` | Where the local SQLite database file is created — see [Database](#database) |

   Every required variable is validated at boot by `Config\Env::load()`: a
   missing or malformed value crashes the process immediately with a clear
   error instead of failing later, mid-request.

3. Start the server:

   ```bash
   composer start
   ```

   This runs `php -S 0.0.0.0:43903 -t public public/index.php` — PHP's own
   built-in development server, no framework involved. The port is fixed in
   `composer.json` (there is no `PORT` variable), and it's different from the
   webhooks example's `43902`, so both can run side by side. The server prints
   no route list on boot; see the [API reference](#api-reference) below.

## Scripts

| Command | What it does |
| --- | --- |
| `composer start` | Runs the server (`php -S 0.0.0.0:43903 -t public public/index.php`) |
| `composer test` | Runs the test suite (PHPUnit) |
| `composer lint` | Runs static analysis (PHPStan) |

## Database

Every bill payment gets a row in a local SQLite database (`DATABASE_PATH`,
default `./bills_example.db`), via PDO's `sqlite` driver — no ORM, no build
step. `src/Database/Connection.php` opens the connection and applies
`src/Database/schema.sql` (idempotent `CREATE TABLE IF NOT EXISTS`
statements) on every boot. Two tables:

- `bill_payments` — one row per bill payment attempt, shared by every biller
  and discriminated by `biller_type` (`electricity`/`cable`/`betting`/
  `airtime`/`data`, or `null` for a webhook that arrives before any local
  row exists — the biller type isn't on the webhook payload). Keyed on
  `reference` (the `merchantTxRef` you chose, the
  idempotency key). `transaction_id` is Nomba's own id, absent on a pending
  result. `status`, `amount` (absent only for `data` purchases, which are
  bought by `productId`), and
  `request_payload`/`response_payload` as JSON round out the row.
- `webhook_deliveries` — one row per webhook delivery, logged regardless of
  whether the signature was valid or it matched a known payment — see
  [Webhooks](#webhooks).

**When rows get written:**

- Each `payXBill` / `buyAirtime` / `buyData` call upserts a `bill_payments`
  row from the SDK's outcome callbacks (`executePayment` in
  `BillsService.php`), so a pending result is stored with its `transaction_id`
  and a later webhook can find it.
- `GET /v1/bills/electricity/{billId}` refreshes that row's
  `response_payload` with the requery result.
- A webhook updates the `bill_payments` row by `transaction_id` if one exists,
  or inserts one if not. Every delivery is logged regardless, but an event
  whose payload carries no `transaction_id` is silently skipped here — it
  cannot be matched or inserted, so it leaves no `bill_payments` row even
  though the delivery itself is still recorded.

**Every webhook delivery is also logged**, in `webhook_deliveries`, *before*
the signature check, so a rejected delivery (`signature_valid = 0`,
`status = 'rejected'`) still leaves a durable record of exactly what was sent.
An accepted delivery is marked `processed` after the event is handled, or
`failed` (with the error message) if handling throws.

This is deliberately decoupled from `bill_payments`: a future processor could
poll `webhook_deliveries` for `status = 'received'` rows and apply them
asynchronously. No code here does that yet.

## API reference

All routes are mounted under the `/v1` prefix and registered directly in
`public/index.php` (the front controller builds the router, wires each route to
its controller method, then dispatches and translates exceptions to HTTP status
codes in one place). Five billers are covered, plus one endpoint that looks
across all of them for a given customer.

Electricity, cable and betting share the same shape: **list providers → look up
the customer (validate before paying) → pay**. Airtime has no lookup step —
there's nothing to validate ahead of a phone-number top-up. Data looks up
*plans* (by network) rather than a customer, since a data purchase targets a
plan (`productId`), not a free-form amount.

Every successful response is wrapped the same way:

```json
{
  "message": "Request successful",
  "timestamp": "2026-12-09T12:00:00.000Z",
  "status": "success",
  "data": { "...": "..." }
}
```

and every error the same way, with a status code that matches the failure:

```json
{
  "statusCode": 400,
  "message": "amount must be a positive number",
  "error": "Bad Request"
}
```

Unknown routes return `404`, bad request bodies `400`, a bad webhook signature
`401`, an SDK rejection passes through its own status, and anything unexpected
`500`. See [Bill payment outcomes](#bill-payment-outcomes) for the `202` case.

### `GET /v1/bills/electricity/providers`

Lists the electricity distribution companies (discos) available for meter
lookup and payment.

```bash
curl http://localhost:43903/v1/bills/electricity/providers
```

### `POST /v1/bills/electricity/lookup-meter`

Resolves a meter number to the customer's name. Always call this before paying
to confirm the meter is valid.

```bash
curl -X POST http://localhost:43903/v1/bills/electricity/lookup-meter \
  -H "Content-Type: application/json" \
  -d '{"disco": "ikeja-electric", "customerId": "1234567890"}'
```

| Field | Rule |
| --- | --- |
| `disco` | required — from `GET /v1/bills/electricity/providers` |
| `customerId` | required — the meter number |

### `POST /v1/bills/electricity`

Pays an electricity bill.

```bash
curl -X POST http://localhost:43903/v1/bills/electricity \
  -H "Content-Type: application/json" \
  -d '{
    "disco": "ikeja-electric",
    "customerId": "1234567890",
    "amount": 5000,
    "payerName": "Jane Doe",
    "meterType": "PREPAID",
    "merchantTxRef": "bill-001"
  }'
```

| Field | Rule |
| --- | --- |
| `disco` | required — from the providers list |
| `customerId` | required — the meter number |
| `amount` | required — a positive number |
| `payerName` | required |
| `meterType` | required — usually `PREPAID` or `POSTPAID` |
| `merchantTxRef` | required — your idempotency key. Reuse the same value when retrying a *pending* payment; use a new one only after a payment has definitively failed. |

The response is whatever the SDK's outcome resolves to (see
[Bill payment outcomes](#bill-payment-outcomes)).

### `GET /v1/bills/electricity/{billId}`

Requeries a bill payment's current status. `{billId}` is the `merchantTxRef`
you gave it at creation — `BillsService::getBillDetails` calls the SDK's
`requery->fetchParentTransaction(['merchantTxRef' => ...])`. The route sits
under `/electricity`, but the lookup is by `merchantTxRef` and works for a
payment from any biller.

```bash
curl http://localhost:43903/v1/bills/electricity/bill-001
```

### `GET /v1/bills/cable/plans`

Lists a cable TV provider's subscription plans (bouquets) and prices.

```bash
curl "http://localhost:43903/v1/bills/cable/plans?cableTvType=dstv"
```

| Query param | Rule |
| --- | --- |
| `cableTvType` | required — e.g. `dstv`, `gotv`, `startimes`, `ShowMax` |

### `POST /v1/bills/cable/lookup-customer`

Resolves a smartcard number to the customer's account name.

```bash
curl -X POST http://localhost:43903/v1/bills/cable/lookup-customer \
  -H "Content-Type: application/json" \
  -d '{"cableTvType": "dstv", "customerId": "1234567890"}'
```

| Field | Rule |
| --- | --- |
| `cableTvType` | required |
| `customerId` | required — the smartcard number |

### `POST /v1/bills/cable`

Pays a cable TV subscription.

```bash
curl -X POST http://localhost:43903/v1/bills/cable \
  -H "Content-Type: application/json" \
  -d '{
    "cableTvType": "dstv",
    "customerId": "1234567890",
    "amount": 10500,
    "payerName": "Jane Doe",
    "merchantTxRef": "cable-001"
  }'
```

| Field | Rule |
| --- | --- |
| `cableTvType` | required |
| `customerId` | required — the smartcard number |
| `amount` | required — a positive number |
| `payerName` | required |
| `merchantTxRef` | required — idempotency key |

### `GET /v1/bills/betting/providers`

Lists the supported betting providers.

```bash
curl http://localhost:43903/v1/bills/betting/providers
```

### `POST /v1/bills/betting/lookup-customer`

Resolves a betting account/customer ID to the account name.

```bash
curl -X POST http://localhost:43903/v1/bills/betting/lookup-customer \
  -H "Content-Type: application/json" \
  -d '{"bettingProvider": "bet9ja", "customerId": "1234567"}'
```

| Field | Rule |
| --- | --- |
| `bettingProvider` | required — from the providers list |
| `customerId` | required — the betting account ID |

### `POST /v1/bills/betting`

Funds a betting wallet.

```bash
curl -X POST http://localhost:43903/v1/bills/betting \
  -H "Content-Type: application/json" \
  -d '{
    "bettingProvider": "bet9ja",
    "customerId": "1234567",
    "phoneNumber": "08012345678",
    "amount": 2000,
    "payerName": "Jane Doe",
    "merchantTxRef": "bet-001"
  }'
```

| Field | Rule |
| --- | --- |
| `bettingProvider` | required |
| `customerId` | required — the betting account ID |
| `phoneNumber` | required — 11–13 characters |
| `amount` | required — a positive number |
| `payerName` | required |
| `merchantTxRef` | required — idempotency key |

### `POST /v1/bills/airtime`

Tops up a phone number directly — no lookup step.

```bash
curl -X POST http://localhost:43903/v1/bills/airtime \
  -H "Content-Type: application/json" \
  -d '{
    "phoneNumber": "08012345678",
    "network": "MTN",
    "amount": 500,
    "merchantTxRef": "airtime-001"
  }'
```

| Field | Rule |
| --- | --- |
| `phoneNumber` | required — 11–13 characters |
| `network` | required — e.g. `MTN`, `GLO`, `AIRTEL`, `9MOBILE` |
| `amount` | required — a positive number |
| `merchantTxRef` | required — idempotency key |
| `senderName` | optional |

### `GET /v1/bills/data/plans/{network}`

Lists the data bundles available for a network.

```bash
curl http://localhost:43903/v1/bills/data/plans/mtn
```

### `POST /v1/bills/data`

Buys a data bundle. Unlike the other billers, this takes a `productId` from
the plans list rather than an `amount` — buying by amount directly is
deprecated on Nomba's side.

```bash
curl -X POST http://localhost:43903/v1/bills/data \
  -H "Content-Type: application/json" \
  -d '{
    "productId": "mtn1",
    "phoneNumber": "08012345678",
    "network": "MTN",
    "merchantTxRef": "data-001"
  }'
```

| Field | Rule |
| --- | --- |
| `productId` | required — from the plans list |
| `phoneNumber` | required — 11–13 characters |
| `network` | required |
| `merchantTxRef` | required — idempotency key |
| `senderName` | optional |

### `GET /v1/bills/customers/{customerId}/subscriptions`

Looks up a customer's previous bill payments — the meter number, smartcard
number, betting account or phone number a payment went to
(`customerBillerId` on the transaction) — across electricity, cable, betting,
airtime and data alike.

```bash
curl http://localhost:43903/v1/bills/customers/1234567890/subscriptions
```

**There's no dedicated "customer history" endpoint on the SDK for this.**
`BillsService::getCustomerSubscriptionHistory` walks the parent account's
transactions (`iterateParentTransactions()`) and matches on `customerBillerId`
client-side. That iterator returns *every* transaction on the parent account
— transfers, payouts, anything else the account did — not just bill payments,
so non-bill transactions are scanned (and count against the budget below)
right alongside bill payments. The method returns up to 5 matches, and stops
after scanning `SCAN_LIMIT` (500) transactions total, bill-related or not, so
one lookup can't page through an account's whole history. That cap is a real
ceiling: a customer whose most recent bill is older than the scan window, or
whose bills are a small fraction of a busy account's transaction volume,
won't be found. For anything beyond a demo, keep your own index of payments
by customer (the `bill_payments` table, written to from the pay calls and the
webhook handler) rather than scanning Nomba's transaction list on every
lookup.

### `POST /v1/webhooks/nomba`

Where Nomba delivers webhook events. Not meant to be called directly — see
[Webhooks](#webhooks) below.

### `GET /health`

A liveness check, mounted outside the `/v1` prefix. Returns `{"status": "ok"}`
with a `200` once routing is reached. Like every other route, it's only
registered after `Env::load()` and `Connection::make()` succeed at boot, so a
misconfigured `.env` or unreachable database still fails this check too — it
confirms the app booted and is routing requests, not that Nomba itself is
reachable.

```bash
curl http://localhost:43903/health
```

## Bill payment outcomes

Every money-moving call the SDK makes resolves to one of these outcomes.
`BillsService::executePayment` handles them for every biller, so there is one
code path rather than one per biller. There is no `onFailed` hook: a rejection
is an exception, not a callback.

| Outcome | What this app does |
| --- | --- |
| success (`onSuccess` fires) | Upserts the `bill_payments` row with `status = 'success'`, stores the transaction id and response, and returns the result |
| pending (`onPending` fires) | Upserts the row with `status = 'pending'`, storing the transaction id when Nomba returns one. **Wait for the webhook, and never retry under a new `merchantTxRef`.** A requery via `GET /v1/bills/electricity/{billId}` refreshes only the stored `response_payload`; it never changes `status`, so the row stays `pending` until a matching webhook arrives. A webhook can only match this row by `transaction_id`, so a pending result that came back without a transaction id won't be settled by a later webhook: the webhook inserts a separate row and this one stays `pending` |
| failed (`\Nomba\NombaException` is thrown) | Upserts the row as `status = 'failed'`, logs a warning, and re-throws. The front controller maps it to an error response using the SDK exception's own `status`/`description` |
| outcome unknown (`\Nomba\OutcomeUnknownException` is thrown) | A timeout, network error, 5xx, or 409 left the true outcome unknown — it may have gone through anyway. Upserts the row as `status = 'unknown'` (never `'failed'`, which would wrongly suggest a retry under a new reference is safe), logs a warning, and re-throws. `public/index.php` maps this to a `202`, telling the caller not to retry under a new reference. Note that neither of the usual settling paths is guaranteed here: a requery (`GET /v1/bills/electricity/{billId}`) never updates `status`, only `response_payload`, and a webhook can only match this row by `transaction_id` — which an unknown-outcome result may never have received. In that case the row simply stays `unknown` until you check with Nomba support or your own reconciliation |

Both callbacks are always supplied, so `\Nomba\UnconfirmedOutcomeException`
can't come out of these calls. `public/index.php` still catches it defensively
and surfaces it as a `200` with the pending data, in case that ever changes.

## Webhooks

`POST /v1/webhooks/nomba` logs the raw payload, then verifies the
`nomba-signature`/`nomba-timestamp` headers against `NOMBA_WEBHOOK_SECRET`
using the SDK's `\Nomba\Webhook::verify()`, **before** doing anything else. A
delivery is recorded in `webhook_deliveries` regardless of outcome. An invalid
signature gets a `401` and the event is never processed further. A valid
delivery is handed to `WebhooksService::handleWebhookEvent()`, which handles
two event types:

- `payment_success` — upserts the `bill_payments` row as `success`
- `payment_failed` — upserts the row as `failed`

Any other event type is logged as unhandled. Bill payment webhooks carry no
`merchantTxRef`, so matching is on `transaction_id` only. If no row matches, a
new one is inserted with `biller_type = null`. Every delivery is logged in
`webhook_deliveries` regardless, but an event missing a `transaction_id`
cannot be matched to a bill payment, so `upsertFromWebhook` skips it silently
— the delivery row survives, but no `bill_payments` row is created or
updated for it. Because the lookup is by transaction id, a repushed event
updates the same row rather than creating a duplicate.

To receive real webhooks locally:

1. Start a tunnel: `ngrok http 43903` (the port `composer start` listens on).
2. In the Nomba dashboard, under **Developer → Webhook Setup**, set the URL
   to `https://<your-tunnel-domain>/v1/webhooks/nomba`, and set the signature
   key to the same value as your `NOMBA_WEBHOOK_SECRET`. Subscribe to
   `payment_success` and `payment_failed`.

## Project structure

```
src/
├── Common/
│   ├── Router.php               # tiny path-template router
│   ├── Response.php             # success/error JSON envelopes
│   ├── Logger.php               # NestJS-style console logger
│   ├── HttpException.php        # thrown for a 4xx with a message
│   └── RouteNotFoundException.php
├── Config/
│   └── Env.php                  # validated environment variables
├── Database/
│   ├── Connection.php           # opens the PDO/SQLite connection, applies schema.sql
│   └── schema.sql               # bill_payments, webhook_deliveries
├── NombaClient.php              # the shared, configured SDK client
└── Modules/
    ├── Bills/
    │   ├── BillsController.php
    │   └── BillsService.php
    └── Webhooks/
        ├── WebhooksController.php
        └── WebhooksService.php
public/
└── index.php                    # front controller: route table + dispatch
tests/                           # PHPUnit tests, mirroring the src/ tree
├── Common/
│   ├── LoggerTest.php
│   ├── ResponseTest.php
│   └── RouterTest.php
├── Config/
│   └── EnvTest.php
├── Database/
│   └── ConnectionTest.php
├── Modules/
│   ├── Bills/
│   │   ├── BillsControllerTest.php
│   │   └── BillsServiceTest.php
│   └── Webhooks/
│       ├── WebhooksControllerTest.php
│       └── WebhooksServiceTest.php
└── NombaClientTest.php
phpunit.xml                      # PHPUnit configuration
phpstan.neon                     # PHPStan configuration
.env.example                     # template for .env
```

## Logging

Console output comes from the small, dependency-free `Logger` class in
`src/Common/Logger.php` (NestJS-style, with a `[Context]` tag). It writes via
`error_log()`, because echoing would corrupt the HTTP response body under
`php -S`.

`public/index.php` times each request and logs one line per request
(`METHOD path statusCode durationMs`) right before writing the response. The
raw webhook payload is logged by `WebhooksController` before signature
verification, so a rejected delivery still leaves a record of what was sent.

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| Crash on boot with "Missing or invalid environment variables" | A required env var is missing or empty, or `NOMBA_ENVIRONMENT` isn't `sandbox`/`production` — check `.env` against the table above |
| A Nomba API call throws | Wrong credentials, `NOMBA_ENVIRONMENT` doesn't match the credential pair (sandbox vs. production), or bill payment isn't enabled on the account |
| Webhook always gets `401` | The dashboard's signature key and `NOMBA_WEBHOOK_SECRET` don't match, or you changed `.env` and didn't restart the server |
| Webhook gets `500` with a valid signature | The body isn't valid JSON, or handling threw. The delivery is recorded with `status = 'failed'` and the error in `webhook_deliveries` |
| Webhook never arrives | The tunnel isn't running, or the dashboard URL points at an old tunnel domain (ngrok's free URLs change on restart) |
| A pending payment never updates | Expected until a matching webhook arrives. A requery via `GET /v1/bills/electricity/{billId}` (by `merchantTxRef`) only refreshes the stored response, not `status`. If the pending result had no transaction id, a later webhook can't match the row and won't settle it. Don't retry under a new reference |
| `GET /v1/bills/electricity/{billId}` finds nothing | Pass the `merchantTxRef` you chose at creation, not a Nomba transaction id |
| Customer history is missing an old payment | Expected past the scan window — see [`GET /v1/bills/customers/{customerId}/subscriptions`](#get-v1billscustomerscustomeridsubscriptions) |
| A route 404s | Remember the `/v1` prefix — routes aren't mounted at the bare path |

## License

MIT
