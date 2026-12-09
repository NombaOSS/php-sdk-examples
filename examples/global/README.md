![global](../../assets/banner.svg)

# global

A small, hand-rolled PHP server for exercising the
[`nomba/nomba-php-sdk`](https://packagist.org/packages/nomba/nomba-php-sdk)
Composer package's **Global Collections** (DRC mobile-money inflows) and
**Global Payout** (multi-currency wallets, FX rates, cross-border transfer
and exchange) products — plus receiving, verifying, and handling the
asynchronous webhooks Nomba sends back about payout settlement.

This is the same structure every example app in this repo follows — a
`Common/Router` + a single front controller dispatching to
`Modules/<domain>/<Domain>Controller` → `<Domain>Service`, the same env
validation, the same logger, the same webhook-verification approach —
applied to the global/cross-border side of the SDK:

```
src/
├── Common/            # Router, Response envelopes, Logger, exceptions
├── Config/             # Env — validated environment variables
├── Database/            # Connection (PDO/SQLite) + schema.sql
├── NombaClient.php        # the shared, configured SDK client
└── Modules/
    ├── Collections/         # /v1/global-collections
    ├── Payout/                # /v1/global-payout
    └── Webhooks/               # /v1/webhooks/nomba + /v1/webhooks/global-collections
```

Each domain follows a **controller → service** split: controllers only know
about the HTTP request/response, services only know about the Nomba SDK and
the database.

## Requirements

- **PHP 8.1+** with the `curl`, `json`, and `pdo_sqlite` extensions, and
  [Composer](https://getcomposer.org).
- A **Nomba sandbox account** with API credentials (account ID, client ID,
  client secret, and a webhook signature key), with Global Collections/Global
  Payout access enabled.
- A **public URL** if you want Nomba to actually deliver webhooks or
  collection callbacks to this server (e.g. [ngrok](https://ngrok.com) or
  [cloudflared](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/))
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
   | `PORT` | no | `43905` | Port `composer start` serves on |
   | `NOMBA_ACCOUNT_ID` | yes | — | Your Nomba parent account ID |
   | `NOMBA_CLIENT_ID` | yes | — | API client ID |
   | `NOMBA_CLIENT_SECRET` | yes | — | API client secret |
   | `NOMBA_ENVIRONMENT` | no | `sandbox` | `sandbox` or `production` — must match your credentials |
   | `NOMBA_WEBHOOK_SECRET` | yes | — | The signature key configured on your webhook subscription; used to verify incoming `/v1/webhooks/nomba` deliveries |
   | `DATABASE_PATH` | no | `./global_example.db` | Where the local SQLite database file is created — see [Database](#database) |

   Every required variable is validated at boot by `Config\Env::load()`: a
   missing or malformed value crashes the process immediately with a clear
   error instead of failing later, mid-request.

3. Start the server:

   ```bash
   composer start
   ```

   This runs `php -S 0.0.0.0:43905 -t public public/index.php` — PHP's own
   built-in development server, no framework involved. It prints its own
   startup banner (`PHP ... Development Server ... started`); this app does
   not print a route list on boot. See [API reference](#api-reference) below
   for the full route table instead.

## Scripts

| Command | What it does |
| --- | --- |
| `composer start` | Runs the server (`php -S 0.0.0.0:43905 -t public public/index.php`) |
| `composer test` | Runs the test suite (PHPUnit) |
| `composer lint` | Runs static analysis (PHPStan) |

## Database

Every inflow and payout gets a row in a local SQLite database
(`DATABASE_PATH`, default `./global_example.db`), via PDO's `sqlite` driver —
no ORM, no build step. `src/Database/Connection.php` opens the connection and
applies `src/Database/schema.sql` (idempotent `CREATE TABLE IF NOT EXISTS`
statements) on every boot. Three tables:

- `inflows` — one row per `initiateInflow` call, keyed on `reference`
  (Nomba's own `transactionReference`, since the SDK dedupes on an
  `idempotencyKey` that isn't echoed back in the response).
- `payouts` — shared by transfers and exchanges, discriminated by a `type`
  column. `reference` is the `idempotencyKey` chosen by the caller;
  `transaction_id` is Nomba's own `wtTransactionId`, filled in once known.
  `status` holds whatever the SDK response's `status` was on success, or
  `FAILED` on a thrown `NombaException` — see
  [Payout outcomes](#payout-outcomes).
- `webhook_deliveries` — every webhook/callback delivery, logged
  independent of whether it matched a known payout/inflow — see
  [Webhooks](#webhooks).

## API reference

All routes are mounted under the `/v1` prefix, registered directly in
`public/index.php` (there's no separate route-table file — the front
controller builds the router, wires each route to its controller method,
then dispatches and translates exceptions to HTTP status codes in one
place).

### Global Collections

DRC mobile-money inflows: a customer approves a charge on their phone.

#### `GET /v1/global-collections/providers`

Lists the mobile money providers available for DRC inflows.

#### `POST /v1/global-collections/inflows`

Prompts the customer to approve the charge on their phone.

```bash
curl -X POST http://localhost:43905/v1/global-collections/inflows \
  -H "Content-Type: application/json" \
  -d '{
    "phoneNumber": "+243810000000",
    "callbackUrl": "https://merchant.example.com/v1/webhooks/global-collections",
    "amount": 5000,
    "currency": "CDF",
    "topupVendor": "VODACOM",
    "idempotencyKey": "inflow-001"
  }'
```

| Field | Rule |
| --- | --- |
| `phoneNumber` | required — the customer's mobile money number |
| `callbackUrl` | required — where Nomba POSTs when the status changes; see [Webhooks](#webhooks) |
| `amount` | required, non-empty |
| `currency` | required, ISO 4217, e.g. `CDF` |
| `topupVendor` | required — a `code` from the providers list |
| `idempotencyKey` | required — the SDK never generates one for you, to prevent double collection |

Missing any of these fields returns a `400` before the SDK is even called.

#### `GET /v1/global-collections/transactions/{transaction_id}`

Looks up an inflow by the `transactionReference` from `initiateInflow`'s
response, and refreshes the stored row with the latest status.

### Global Payout

Multi-currency wallets, FX rates, and cross-border transfer/exchange.

#### `GET /v1/global-payout/accounts`

Every currency wallet, with its balance.

#### `GET /v1/global-payout/accounts/{account_id}`

A wallet's details and balance.

#### `GET /v1/global-payout/sandbox/accounts` / `GET /v1/global-payout/sandbox/accounts/{account_id}`

Canned test wallet data.

#### `GET /v1/global-payout/exchange-rates`

```bash
curl "http://localhost:43905/v1/global-payout/exchange-rates?from=USD&to=CDF"
```

#### `POST /v1/global-payout/convert`

A calculation only — no money moves.

```bash
curl -X POST http://localhost:43905/v1/global-payout/convert \
  -H "Content-Type: application/json" \
  -d '{"amount": 100, "currency": "USD", "destinationCurrency": "CDF", "transactionType": "EXCHANGE"}'
```

#### `GET /v1/global-payout/institution-providers`

The receiving institutions available for payout.

#### `GET /v1/global-payout/payment-methods`

The payment methods available for payout.

#### `POST /v1/global-payout/transfer`

Sends money cross-border.

```bash
curl -X POST http://localhost:43905/v1/global-payout/transfer \
  -H "Content-Type: application/json" \
  -d '{
    "idempotencyKey": "payout-001",
    "amount": 100,
    "sourceCurrency": "USD",
    "destinationCurrency": "CDF",
    "receiverName": "Jane Doe",
    "sourceCountryIsoCode": "US",
    "destinationCountryIsoCode": "CD",
    "paymentMethod": "MobileMoney",
    "accountType": "INDIVIDUAL",
    "accountNumber": "+243810000000"
  }'
```

| Field | Rule |
| --- | --- |
| `amount` / `sourceCurrency` / `destinationCurrency` / `idempotencyKey` | required (checked on every transfer/exchange) |
| `receiverName` | required (transfer only) |
| `sourceCountryIsoCode` / `destinationCountryIsoCode` | required (transfer only) |
| `paymentMethod` | required (transfer only) — e.g. `BANK`, `MobileMoney` |
| `accountType` | required (transfer only) — `INDIVIDUAL` or `CORPORATE` |
| everything else | optional; which fields are actually required depends on the payment method and corridor — see `payment-methods` |

The response is whatever the SDK call resolves to — see
[Payout outcomes](#payout-outcomes) below.

#### `POST /v1/global-payout/exchange`

Moves money between your own wallets in different currencies.

```bash
curl -X POST http://localhost:43905/v1/global-payout/exchange \
  -H "Content-Type: application/json" \
  -d '{
    "idempotencyKey": "exchange-001",
    "amount": 100,
    "sourceCurrency": "USD",
    "destinationCurrency": "CDF",
    "senderName": "Acme Inc",
    "receiverName": "Acme Inc"
  }'
```

`senderName`/`receiverName` are required in addition to the common fields
above; `sourceCountryIsoCode`/`destinationCountryIsoCode`/`paymentMethod`/
`accountType` are not required for an exchange.

#### `GET /v1/global-payout/transactions/{transaction_id}`

Looks up a payout by its `wtTransactionId`, and refreshes the stored row
with the latest status.

### `POST /v1/webhooks/nomba`

Where Nomba delivers payout webhook events. Not meant to be called directly
— see [Webhooks](#webhooks) below.

### `POST /v1/webhooks/global-collections`

Where `initiateInflow`'s per-call `callbackUrl` is pointed. Not meant to be
called directly — see [Webhooks](#webhooks) below.

Every successful response is wrapped the same way
(`{"message", "timestamp", "status", "data"}`), and every error the same way
(`{"statusCode", "message", "error"}`), with a status code that matches the
failure — `400` for a bad request body, `401` for a bad webhook signature,
`404` for an unknown route, `500` for anything unexpected (see
`src/Common/Response.php`).

## Payout outcomes

`authorizeTransfer`/`authorizeExchange` resolve to exactly one of **two**
outcomes — this SDK's `GlobalPayout` never enables `pendingCodes` on these
calls, so there's no "pending" exception path to handle, unlike some other
SDK calls. `src/Modules/Payout/PayoutService.php::authorize()` handles both
with one try/catch:

| Outcome | What this app does |
| --- | --- |
| success (the call returns normally) | Upserts the `payouts` row with whatever `status` the response carries (e.g. `PROCESSING`, `COMPLETED`) and returns the result |
| failed (`\Nomba\NombaException` is thrown) | Upserts the `payouts` row as `FAILED`, logs a warning, and re-throws — the front controller then maps it to an error response via the SDK exception's own `status`/`description` |

`initiateInflow` (Global Collections) doesn't go through this at all — it's
a single, non-authorizing SDK call that always comes back pending; poll
`GET .../transactions/{id}` or wait for the callback to learn the outcome.

## Webhooks

`POST /v1/webhooks/nomba` logs the raw payload, then verifies the
`nomba-signature`/`nomba-timestamp` headers against `NOMBA_WEBHOOK_SECRET`
using the SDK's `\Nomba\Webhook::verify()`, **before** doing anything else.
A delivery is always recorded in `webhook_deliveries` regardless of outcome.
An invalid signature — and, indistinguishably, a payload that fails to
decode as JSON even with a valid signature — both result in a `401` and the
event is never processed further. This is deliberate: there's no useful
distinction to surface to the caller between "you don't have the right
secret" and "you sent us garbage", and collapsing both into one generic
`401` avoids leaking which case occurred. A valid, well-formed delivery is
handed to `src/Modules/Webhooks/WebhooksService.php::handleWebhookEvent()`,
which updates the matching `payouts` row by `transaction_id` for
`payout_success`/`payout_refund` events.

`POST /v1/webhooks/global-collections` is different: it's `initiateInflow`'s
own per-call `callbackUrl`, not the shared, signature-verified webhook
subscription. The SDK documents no signature scheme for it, so **this body
is untrusted** — anyone who can reach this route and knows/guesses a
`transactionReference` could otherwise flip that inflow's status with one
POST. The handler therefore only pulls a reference out of the body as a
*trigger*; the status/payload actually stored comes from requerying Nomba
directly (`CollectionsService::getInflowTransaction`, an authenticated call),
never from the callback body itself.

To receive real webhooks/callbacks locally:

1. Start a tunnel: `ngrok http 43905` (or your configured `PORT`).
2. In the Nomba dashboard, under **Developer → Webhook Setup**, set the URL
   to `https://<your-tunnel-domain>/v1/webhooks/nomba`, and set the
   signature key to the same value as your `NOMBA_WEBHOOK_SECRET`. Subscribe
   to `payout_success`/`payout_refund`.
3. For collections, pass `https://<your-tunnel-domain>/v1/webhooks/global-collections`
   as the `callbackUrl` on each `initiateInflow` call.

## Logging

Console output is formatted to look like NestJS's default logger (pid,
timestamp, level, `[Context]` tag) via the small, dependency-free `Logger`
class in `src/Common/Logger.php` — no logging framework dependency.

There's no separate request-logging middleware: `public/index.php` itself
times the whole request/dispatch cycle and logs one line per request
(`METHOD path statusCode durationMs`) right before writing the response.
The raw webhook/callback payload is also logged by `WebhooksController`
before signature verification or any processing, so a rejected or malformed
delivery still leaves a record of what was sent.

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| Crash on boot with "Missing or invalid environment variables" | A required env var is missing or empty — check `.env` against the table above |
| A Nomba API call throws | Wrong credentials, or `NOMBA_ENVIRONMENT` doesn't match the credential pair (sandbox vs. production), or Global Collections/Global Payout isn't enabled on the account |
| Webhook always gets `401` | The dashboard's signature key and `NOMBA_WEBHOOK_SECRET` don't match, or you restarted the server after changing `.env` without it picking up the new value |
| A route 404s | Remember the `/v1` prefix — routes aren't mounted at the bare path |

## License

MIT
