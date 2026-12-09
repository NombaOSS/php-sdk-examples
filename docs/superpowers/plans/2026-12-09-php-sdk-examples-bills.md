# examples/bills Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build `examples/bills`, a standalone PHP example app demonstrating `nomba/nomba-php-sdk`'s five bill-payment billers (electricity, cable TV, betting, airtime, data) and the asynchronous webhooks Nomba sends back about them.

**Architecture:** Same plain-PHP (no framework) structure as `examples/global` and `examples/webhooks`: a hand-rolled `Common\Router`, PDO/SQLite via an idempotent `schema.sql`, `Config\Env` for env loading/validation, a single `public/index.php` front controller, and a `Modules/<Domain>/<Domain>Controller` → `<Domain>Service` split. `Common/`, `Config/Env.php`, `Database/Connection.php` and `NombaClient.php` are copied verbatim from `examples/webhooks` (its exact already-reviewed versions — see Global Constraints). Two new modules: `Modules/Bills` (all five billers, one `bill_payments` table discriminated by a `biller_type` column) and `Modules/Webhooks` (adapted from `examples/webhooks`'s module for `payment_success`/`payment_failed` events).

**Tech Stack:** PHP 8.1+, `nomba/nomba-php-sdk` ^1.0, PDO SQLite, PHPUnit, PHPStan. No framework, no dependencies beyond the SDK and dev tooling.

**Spec:** The Node reference app at `~/Workspace/Tryouts/Node/example-apps/examples/bills` (its `README.md`, `src/modules/bills/bill.controller.ts`, `src/modules/bills/bill.service.ts`, `src/common/bill.hooks.ts`, `src/app.setup.ts`, `src/modules/webhooks/webhook.*.ts`, `src/database/schema.ts`, `src/config/env.config.ts`, `.env.example`), and the installed `nomba-php-sdk` source at `/Users/nombauser/Workspace/Packages/nomba-php-sdk/src/{Bills,AirtimeData,Transactions,Requery}`. `examples/webhooks` (this repo) is the structural template to copy from.

## Global Constraints

- PHP namespace root for this app: `Nomba\BillsExample\` (autoloaded from `src/`), test namespace `Nomba\BillsExample\Tests\` (from `tests/`) — same convention as `Nomba\WebhooksExample\`.
- Copy `src/Common/{Router.php,Response.php,Logger.php,HttpException.php,RouteNotFoundException.php}` from `examples/webhooks` **verbatim**, only changing the namespace line (`Nomba\WebhooksExample\Common` → `Nomba\BillsExample\Common`). `Logger.php` must keep routing all three log levels through `error_log()` (never `echo`/`STDERR` — this was a Critical bug fixed in `examples/global` and re-verified correct in `examples/webhooks`).
- `Config\Env.php`: same structure as `examples/webhooks`'s (REQUIRED = `NOMBA_ACCOUNT_ID`, `NOMBA_CLIENT_ID`, `NOMBA_CLIENT_SECRET`, `NOMBA_WEBHOOK_SECRET`; `NOMBA_ENVIRONMENT` defaults to `sandbox`, one of `sandbox`/`production`). `databasePath` defaults to `./bills_example.db`. **No `$port` property** (removed from `examples/global` because nothing read it — do not reintroduce it; `composer start` hardcodes the port the same way `examples/webhooks` does).
- `NombaClient.php` and `Database/Connection.php`: copied verbatim from `examples/webhooks`, namespace updated only.
- Every biller's V2 payment call (`Nomba\Bills\V2\{Electricity,Cable,Betting}`, `Nomba\AirtimeData\V2\{Airtime,Data}`) shares the identical shape: `pay($params, $options)` / `buy($params, $options)` where `$options` accepts only `onSuccess` and `onPending` (**no `onFailed` in this SDK**), `okCodes = ['00','200','201']`, `pendingCodes = ['201']`, `merchantTxRef` is the default idempotency key. A call throws `\Nomba\NombaException` on 4xx rejection (nothing happened), `\Nomba\OutcomeUnknownException` on timeout/network error/5xx (outcome genuinely unknown — never retry under a new `merchantTxRef`), and would throw `\Nomba\UnconfirmedOutcomeException` only if `onPending` were omitted (never the case here, since every call always supplies it).
- Bill-reference lookup uses `\Nomba\Requery\V1\Requery::fetchParentTransaction(['merchantTxRef' => $billId])` — bills have no session-id concept, unlike bank transfers in `examples/webhooks`.
- Customer subscription history has no dedicated SDK endpoint. It is a capped client-side scan over `\Nomba\Transactions\V1\Transactions::iterateParentTransactions()` (a real `\Generator` yielding one transaction at a time — confirmed via `Util::paginate`), matching on `customerBillerId`, capped at `SCAN_LIMIT = 500` scanned transactions and 5 matches by default — mirrors the Node reference exactly, `ponytail:`-style cap acknowledged, not a general index.
- `public/index.php`'s generic `\Throwable` catch must log the real exception message via `Logger` but return a fixed `Response::error(500, 'Internal Server Error')` string to the caller, never `$e->getMessage()` in the response body. It must also catch `\Nomba\NombaException` (→ `Response::error($e->status, $e->description)`), `\Nomba\OutcomeUnknownException` (→ a `202` with a message saying not to retry under a new `merchantTxRef`), and defensively `\Nomba\UnconfirmedOutcomeException` (→ `Response::success($e->data)`) — same mapping as `examples/webhooks`.
- `composer.json`: `name` = `"nomba/bills-example"`, `start` script = `"php -S 0.0.0.0:43903 -t public public/index.php"` (port **43903**, matching the Node reference app's own default and avoiding collision with `examples/webhooks`'s 43902 and `examples/global`'s 43905), `require` = `php >=8.1`, `ext-pdo_sqlite`, `nomba/nomba-php-sdk ^1.0`, `require-dev` = `phpstan/phpstan ^2.1`, `phpunit/phpunit ^10.5`, `test`/`lint` scripts identical to `examples/webhooks`.
- `.env.example`: `NOMBA_ACCOUNT_ID`, `NOMBA_CLIENT_ID`, `NOMBA_CLIENT_SECRET`, `NOMBA_WEBHOOK_SECRET` (no real values), `NOMBA_ENVIRONMENT=sandbox`, `DATABASE_PATH=./bills_example.db`. No `PORT` var (the port is hardcoded in `composer start`, matching `examples/webhooks`'s convention, not the Node app's `PORT` env var).
- Route table (exact paths and methods, mirroring the Node reference's `app.setup.ts`, all under `/v1` except `/health`):
  - `GET /v1/bills/electricity/providers`, `POST /v1/bills/electricity/lookup-meter`, `POST /v1/bills/electricity`, `GET /v1/bills/electricity/{billId}`
  - `GET /v1/bills/cable/plans`, `POST /v1/bills/cable/lookup-customer`, `POST /v1/bills/cable`
  - `GET /v1/bills/betting/providers`, `POST /v1/bills/betting/lookup-customer`, `POST /v1/bills/betting`
  - `POST /v1/bills/airtime`
  - `GET /v1/bills/data/plans/{network}`, `POST /v1/bills/data`
  - `GET /v1/bills/customers/{customerId}/subscriptions`
  - `POST /v1/webhooks/nomba`
  - `GET /health` → always `{"status": "ok"}`, no SDK call, no DB access.
  - (The Node reference mounts bill-details lookup only once, under `/bills/electricity/{billId}` — not duplicated per biller — because `getBillDetails` is biller-agnostic (`fetchParentTransaction` by `merchantTxRef`). Mirror this exactly: one route, not five.)
- `bill_payments` table (one row per payment attempt, across every biller): `id` (PK autoincrement), `biller_type` (TEXT, one of `electricity`/`cable`/`betting`/`airtime`/`data`), `reference` (TEXT NOT NULL UNIQUE — the `merchantTxRef`), `transaction_id` (TEXT, nullable), `status` (TEXT NOT NULL DEFAULT `'pending'`), `amount` (REAL, nullable — airtime/data purchases carry no `amount` field, only `productId`/network/phone), `request_payload` (TEXT), `response_payload` (TEXT), `created_at`/`updated_at` (TEXT, `CURRENT_TIMESTAMP`).
- `webhook_deliveries` table: identical shape to `examples/webhooks`'s (`id`, `event_type`, `transaction_id`, `signature_valid` INTEGER NOT NULL, `payload` TEXT NOT NULL, `status` TEXT NOT NULL DEFAULT `'received'`, `error`, `created_at`).
- Webhook events handled: `payment_success` → `status = 'success'`, `payment_failed` → `status = 'failed'` (bills only ever emit these two event types, unlike `payout_*` in `examples/webhooks`) — matched only on `transaction_id` (bills' webhook payload carries no `merchantTxRef`, unlike transfers'), since that's all the Node reference matches on.
- Test fixtures: reuse the exact `nombaWithQueuedResponse`/`nombaWithQueuedServerError`/`nombaWithQueuedErrorResponse` scripted-transport pattern from `examples/webhooks/tests/Modules/Transfer/TransferServiceTest.php` (token response first, then a queued data/error/server-error response), using `\Nomba\MemoryTokenStore` and `retryDelayMs: 0`.

## Review Focus

- A payment call whose `onPending` hook fires but whose result carries no `id` (electricity/cable/betting/airtime/data may all return `PENDING_BILLING` with a null id on some rejection-adjacent path) must still upsert a `bill_payments` row (with `transaction_id = NULL`) rather than silently dropping the attempt — exercised in Task 2's pending test.
- A webhook delivery whose `event_type` is unrecognized (not `payment_success`/`payment_failed`) must be logged and acknowledged (200), never thrown as an error — exercised in Task 7.
- `getCustomerSubscriptionHistory` must stop scanning once either `maxResults` matches are found or `SCAN_LIMIT` transactions have been scanned, even if more pages exist — exercised in Task 5 with a fake generator yielding more than `SCAN_LIMIT` items.
- A bill-details lookup (`GET /v1/bills/electricity/{billId}`) for a reference with no matching local row must still return the real requery result (not 404) — the local `UPDATE` is a best-effort refresh, not a precondition — exercised in Task 2.
- Every bill-payment POST route must reject a non-positive `amount` and a missing `merchantTxRef` with a `400` before any SDK call, same as `examples/webhooks`'s `TransferController` — exercised per-biller in Task 6.

---

### Task 1: Scaffold & shared plumbing

**Files:**
- Create: `examples/bills/composer.json`, `examples/bills/.env.example`, `examples/bills/phpstan.neon`, `examples/bills/phpunit.xml`
- Create: `examples/bills/src/Common/Router.php`, `Response.php`, `Logger.php`, `HttpException.php`, `RouteNotFoundException.php` (copied from `examples/webhooks`, namespace changed to `Nomba\BillsExample\Common`)
- Create: `examples/bills/src/Config/Env.php` (adapted from `examples/webhooks`'s, `databasePath` default `./bills_example.db`)
- Create: `examples/bills/src/NombaClient.php` (namespace changed to `Nomba\BillsExample`)
- Create: `examples/bills/src/Database/Connection.php` (namespace changed), `examples/bills/src/Database/schema.sql`
- Test: `examples/bills/tests/Common/LoggerTest.php`, `ResponseTest.php`, `RouterTest.php`, `examples/bills/tests/Config/EnvTest.php`, `examples/bills/tests/Database/ConnectionTest.php`, `examples/bills/tests/NombaClientTest.php` (all copied from `examples/webhooks`'s equivalents, namespace changed)

**Interfaces:**
- Produces: `Nomba\BillsExample\Common\{Router,Response,Logger,HttpException,RouteNotFoundException}`, `Nomba\BillsExample\Config\Env` (with `::load()`, `::fromArray(array $vars)`, public readonly `nombaAccountId`, `nombaClientId`, `nombaClientSecret`, `nombaEnvironment`, `nombaWebhookSecret`, `databasePath`), `Nomba\BillsExample\NombaClient::make(Env $env): \Nomba\Nomba`, `Nomba\BillsExample\Database\Connection::make(string $databasePath): \PDO` — every later task's module and test consumes these as-is.

- [ ] **Step 1: Copy `examples/webhooks/src/Common/{Router,Response,Logger,HttpException,RouteNotFoundException}.php` into `examples/bills/src/Common/`, and their tests into `examples/bills/tests/Common/`, changing only the `namespace Nomba\WebhooksExample\Common` (and matching `Tests` namespace) line in each file to `Nomba\BillsExample\Common`.**

- [ ] **Step 2: Create `examples/bills/src/Config/Env.php`** by copying `examples/webhooks/src/Config/Env.php`, changing the namespace to `Nomba\BillsExample\Config`, and changing the `databasePath` default from `'./webhooks_example.db'` to `'./bills_example.db'`. Copy `tests/Config/EnvTest.php` the same way, namespace changed.

- [ ] **Step 3: Create `examples/bills/src/NombaClient.php` and `examples/bills/src/Database/Connection.php`** by copying `examples/webhooks`'s versions verbatim except the namespace line. Copy `tests/NombaClientTest.php` and `tests/Database/ConnectionTest.php` the same way.

- [ ] **Step 4: Write `examples/bills/src/Database/schema.sql`** with the `bill_payments` and `webhook_deliveries` tables exactly as specified in Global Constraints (both `CREATE TABLE IF NOT EXISTS`, same idempotent-on-every-boot pattern as `examples/webhooks`'s `schema.sql`).

- [ ] **Step 5: Write `examples/bills/composer.json`** per Global Constraints: `name` `"nomba/bills-example"`, `description` "Electricity, cable TV, betting, airtime and data billers, plus webhook handling, using the Nomba PHP SDK", `require` (`php >=8.1`, `ext-pdo_sqlite`, `nomba/nomba-php-sdk ^1.0`), `require-dev` (`phpstan/phpstan ^2.1`, `phpunit/phpunit ^10.5`), `autoload` PSR-4 `Nomba\\BillsExample\\` → `src/`, `autoload-dev` PSR-4 `Nomba\\BillsExample\\Tests\\` → `tests/`, `scripts.start` = `"php -S 0.0.0.0:43903 -t public public/index.php"`, `scripts.test` = `"phpunit"`, `scripts.lint` = `"phpstan analyse"`.

- [ ] **Step 6: Write `examples/bills/.env.example`** and `examples/bills/phpstan.neon`/`phpunit.xml` by copying `examples/webhooks`'s (no `PORT` var; `DATABASE_PATH=./bills_example.db`; `phpstan.neon`/`phpunit.xml` need no app-specific changes beyond matching paths, which are already relative).

- [ ] **Step 7: Run `composer install`, then `composer test` and `composer lint`.**

Run: `cd examples/bills && composer install && composer test && composer lint`
Expected: All copied tests pass; PHPStan reports no errors.

- [ ] **Step 8: Commit.**

```bash
git add examples/bills
git commit -m "feat(bills): scaffold shared plumbing (Common, Config, Database, NombaClient)"
```

---

### Task 2: BillsService — Electricity, and the shared payment/requery helpers

**Files:**
- Create: `examples/bills/src/Modules/Bills/BillsService.php`
- Test: `examples/bills/tests/Modules/Bills/BillsServiceTest.php`

**Interfaces:**
- Consumes: `Nomba\BillsExample\Config\Env`, `Nomba\BillsExample\Common\Logger` (Task 1).
- Produces (this task): `BillsService::__construct(\Nomba\Nomba $nomba, \PDO $db, Logger $logger)`, `listElectricityProviders(): ?array`, `lookupMeter(string $disco, string $customerId): ?string`, `payElectricityBill(array $params): mixed`, `getBillDetails(string $billId): ?array`, plus the private helpers `executePayment(string $billerType, \Closure $sdkCall, array $params): mixed` and `upsertBillPayment(string $billerType, string $reference, array $params, ?string $transactionId, string $status, ?array $responsePayload): void` that every later BillsService task (3, 4, 5) calls/extends.

- [ ] **Step 1: Write the failing tests** in `BillsServiceTest.php`:

```php
public function testPayElectricityBillPersistsSuccessAndReturnsResult(): void
// nombaWithQueuedResponse(['id' => 'txn-1', 'status' => 'SUCCESS'], responseCode: '00')
// payElectricityBill(['disco' => 'ikedc', 'customerId' => 'cust-1', 'amount' => 500, 'payerName' => 'Jane Doe', 'meterType' => 'prepaid', 'merchantTxRef' => 'ref-1'])
// assert result id 'txn-1'; row in bill_payments WHERE reference = 'ref-1': biller_type='electricity', status='success', transaction_id='txn-1'

public function testPayElectricityBillPersistsPendingWithoutThrowing(): void
// nombaWithQueuedResponse(['id' => 'txn-2', 'status' => 'PENDING_BILLING'], responseCode: '201')
// same params, ref 'ref-2' -> row status='pending', transaction_id='txn-2'

public function testPayElectricityBillPersistsFailedAndRethrows(): void
// nombaWithQueuedErrorResponse(400, '01', 'Invalid meter number') -> expectException(\Nomba\NombaException::class)
// row status='failed', transaction_id NULL

public function testPayElectricityBillPersistsUnknownAndRethrowsOnOutcomeUnknown(): void
// nombaWithQueuedServerError() -> expectException(\Nomba\OutcomeUnknownException::class)
// row status='unknown'

public function testGetBillDetailsRefreshesExistingRowAndReturnsResult(): void
// insert a bill_payments row with reference='bill-001', status='pending'
// nombaWithQueuedResponse(['status' => 'SUCCESS', 'id' => 'txn-1']) -> getBillDetails('bill-001')
// assert returned result; row's response_payload contains 'txn-1' (status column is NOT overwritten by this call -- see Node's getBillDetails, which only touches response_payload/updated_at)

public function testGetBillDetailsReturnsResultWhenNoLocalRowMatches(): void
// no row inserted; getBillDetails('unknown-ref') still returns the requery result, 0 rows in bill_payments
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: FAIL with "class BillsService not found"

- [ ] **Step 3: Implement `BillsService`** in `examples/bills/src/Modules/Bills/BillsService.php`, namespace `Nomba\BillsExample\Modules\Bills`:

```php
final class BillsService
{
    public function __construct(
        private readonly \Nomba\Nomba $nomba,
        private readonly \PDO $db,
        private readonly \Nomba\BillsExample\Common\Logger $logger,
    ) {
    }

    public function listElectricityProviders(): ?array
    {
        return $this->nomba->billElectricity->getElectricityProviders();
    }

    public function lookupMeter(string $disco, string $customerId): ?string
    {
        return $this->nomba->electricity->lookupMeter(['disco' => $disco, 'customerId' => $customerId]);
    }

    public function payElectricityBill(array $params): mixed
    {
        return $this->executePayment('electricity', fn (array $options) => $this->nomba->electricity->payElectricity($params, $options), $params);
    }

    public function getBillDetails(string $billId): ?array
    {
        $result = $this->nomba->requery->fetchParentTransaction(['merchantTxRef' => $billId]);

        $stmt = $this->db->prepare(
            'UPDATE bill_payments SET response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE reference = ?'
        );
        $stmt->execute([json_encode($result), $billId]);

        return $result;
    }

    // onSuccess/onPending are always supplied, so \Nomba\UnconfirmedOutcomeException can never
    // come out of this call -- only \Nomba\NombaException (rejected, 4xx) or
    // \Nomba\OutcomeUnknownException (outcome genuinely unknown) can, and both are caught here to
    // persist a row before re-throwing. Same shape as TransferService::initiateTransfer in
    // examples/webhooks, generalized over $billerType since every biller's pay/buy call has this
    // identical onSuccess/onPending/exception shape (see this plan's Global Constraints).
    private function executePayment(string $billerType, \Closure $sdkCall, array $params): mixed
    {
        $reference = $params['merchantTxRef'];

        try {
            return $sdkCall([
                'onSuccess' => function (array $result) use ($billerType, $reference, $params) {
                    $this->upsertBillPayment($billerType, $reference, $params, $result['id'] ?? null, 'success', $result);
                    return $result;
                },
                'onPending' => function (array $data) use ($billerType, $reference, $params) {
                    $this->upsertBillPayment($billerType, $reference, $params, $data['id'] ?? null, 'pending', $data);
                    return $data;
                },
            ]);
        } catch (\Nomba\NombaException $e) {
            $this->upsertBillPayment($billerType, $reference, $params, null, 'failed', ['code' => $e->nombaCode, 'message' => $e->description]);
            $this->logger->warn("{$billerType} bill {$reference} failed: [{$e->nombaCode}] {$e->description}");

            throw $e;
        } catch (\Nomba\OutcomeUnknownException $e) {
            $this->upsertBillPayment($billerType, $reference, $params, null, 'unknown', ['message' => $e->getMessage()]);
            $this->logger->warn("{$billerType} bill {$reference} outcome unknown (idempotencyKey \"{$e->idempotencyKey}\"): {$e->getMessage()}");

            throw $e;
        }
    }

    private function upsertBillPayment(string $billerType, string $reference, array $params, ?string $transactionId, string $status, ?array $responsePayload): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO bill_payments (biller_type, reference, transaction_id, status, amount, request_payload, response_payload)
             VALUES (:biller_type, :reference, :transaction_id, :status, :amount, :request_payload, :response_payload)
             ON CONFLICT(reference) DO UPDATE SET
                transaction_id = excluded.transaction_id,
                status = excluded.status,
                response_payload = excluded.response_payload,
                updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            'biller_type' => $billerType,
            'reference' => $reference,
            'transaction_id' => $transactionId,
            'status' => $status,
            'amount' => $params['amount'] ?? null,
            'request_payload' => json_encode($params),
            'response_payload' => $responsePayload !== null ? json_encode($responsePayload) : null,
        ]);
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: PASS

- [ ] **Step 5: Commit.**

```bash
git add examples/bills/src/Modules/Bills/BillsService.php examples/bills/tests/Modules/Bills/BillsServiceTest.php
git commit -m "feat(bills): electricity biller, shared payment/requery helpers"
```

---

### Task 3: BillsService — Cable and Betting

**Files:**
- Modify: `examples/bills/src/Modules/Bills/BillsService.php`
- Modify: `examples/bills/tests/Modules/Bills/BillsServiceTest.php`

**Interfaces:**
- Consumes: `executePayment`/`upsertBillPayment` from Task 2.
- Produces: `listCablePlans(string $cableTvType): ?array`, `lookupCableCustomer(string $cableTvType, string $customerId): ?string`, `payCableBill(array $params): mixed`, `listBettingProviders(): ?array`, `lookupBettingCustomer(string $bettingProvider, string $customerId): ?string`, `payBettingBill(array $params): mixed`.

- [ ] **Step 1: Write the failing tests**, same four-outcome shape as Task 2's electricity tests, one set each for cable (`payCableBill`, params `cableTvType`, `customerId`, `amount`, `payerName`, `merchantTxRef`) and betting (`payBettingBill`, params `bettingProvider`, `customerId`, `phoneNumber`, `amount`, `payerName`, `merchantTxRef`): `testPayCableBillPersistsSuccessAndReturnsResult`, `testPayCableBillPersistsPendingWithoutThrowing`, `testPayCableBillPersistsFailedAndRethrows`, `testPayBettingBillPersistsSuccessAndReturnsResult`, `testPayBettingBillPersistsPendingWithoutThrowing`, `testPayBettingBillPersistsFailedAndRethrows` — each asserting the `bill_payments` row's `biller_type` is `'cable'`/`'betting'` respectively.

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: FAIL with "Call to undefined method BillsService::payCableBill/payBettingBill"

- [ ] **Step 3: Add to `BillsService`:**

```php
public function listCablePlans(string $cableTvType): ?array
{
    return $this->nomba->billCable->getCablePlans($cableTvType);
}

public function lookupCableCustomer(string $cableTvType, string $customerId): ?string
{
    return $this->nomba->billCable->lookupCustomer(['cableTvType' => $cableTvType, 'customerId' => $customerId]);
}

public function payCableBill(array $params): mixed
{
    return $this->executePayment('cable', fn (array $options) => $this->nomba->cable->subscribeCableTv($params, $options), $params);
}

public function listBettingProviders(): ?array
{
    return $this->nomba->billBetting->getBettingProviders();
}

public function lookupBettingCustomer(string $bettingProvider, string $customerId): ?string
{
    return $this->nomba->billBetting->lookupCustomer(['providerId' => $bettingProvider, 'customerId' => $customerId]);
}

public function payBettingBill(array $params): mixed
{
    return $this->executePayment('betting', fn (array $options) => $this->nomba->betting->payBetting($params, $options), $params);
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: PASS

- [ ] **Step 5: Commit.**

```bash
git add examples/bills/src/Modules/Bills/BillsService.php examples/bills/tests/Modules/Bills/BillsServiceTest.php
git commit -m "feat(bills): cable and betting billers"
```

---

### Task 4: BillsService — Airtime and Data

**Files:**
- Modify: `examples/bills/src/Modules/Bills/BillsService.php`
- Modify: `examples/bills/tests/Modules/Bills/BillsServiceTest.php`

**Interfaces:**
- Consumes: `executePayment`/`upsertBillPayment` from Task 2.
- Produces: `buyAirtime(array $params): mixed`, `listDataPlans(string $network): ?array`, `buyData(array $params): mixed`.

- [ ] **Step 1: Write the failing tests**, same success/pending/failed shape: `testBuyAirtimePersistsSuccessAndReturnsResult` (params `phoneNumber`, `network`, `amount`, `merchantTxRef`), `testBuyAirtimePersistsPendingWithoutThrowing`, `testBuyAirtimePersistsFailedAndRethrows`, `testBuyDataPersistsSuccessAndReturnsResult` (params `productId`, `phoneNumber`, `network`, `merchantTxRef`; **no `amount`** — assert the row's `amount` column is `NULL`), `testBuyDataPersistsPendingWithoutThrowing`, `testBuyDataPersistsFailedAndRethrows` — `biller_type` `'airtime'`/`'data'` respectively.

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: FAIL with "Call to undefined method BillsService::buyAirtime/buyData"

- [ ] **Step 3: Add to `BillsService`:**

```php
public function buyAirtime(array $params): mixed
{
    return $this->executePayment('airtime', fn (array $options) => $this->nomba->airtime->buyAirtime($params, $options), $params);
}

public function listDataPlans(string $network): ?array
{
    return $this->nomba->billData->getDataPlans($network);
}

public function buyData(array $params): mixed
{
    return $this->executePayment('data', fn (array $options) => $this->nomba->data->buyData($params, $options), $params);
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: PASS

- [ ] **Step 5: Commit.**

```bash
git add examples/bills/src/Modules/Bills/BillsService.php examples/bills/tests/Modules/Bills/BillsServiceTest.php
git commit -m "feat(bills): airtime and data billers"
```

---

### Task 5: BillsService — customer subscription history

**Files:**
- Modify: `examples/bills/src/Modules/Bills/BillsService.php`
- Modify: `examples/bills/tests/Modules/Bills/BillsServiceTest.php`

**Interfaces:**
- Consumes: `\Nomba\Nomba::$transactions->iterateParentTransactions(): \Generator` (from `nomba-php-sdk`, confirmed real per Global Constraints).
- Produces: `getCustomerSubscriptionHistory(string $customerId, int $maxResults = 5): array`.

- [ ] **Step 1: Write the failing tests:**

```php
public function testGetCustomerSubscriptionHistoryReturnsMatchingTransactions(): void
// nomba whose transport, after the token call, answers one page of 3 results where 2 have
// customerBillerId === 'meter-123' and 1 doesn't -> getCustomerSubscriptionHistory('meter-123')
// returns exactly those 2

public function testGetCustomerSubscriptionHistoryStopsAtMaxResults(): void
// a page of 10 results, all matching customerBillerId -> getCustomerSubscriptionHistory('x', maxResults: 2)
// returns exactly 2

public function testGetCustomerSubscriptionHistoryStopsAtScanLimit(): void
// build a \Nomba\Nomba whose transport returns enough pages that iterateParentTransactions would
// yield more than 500 items if not capped, none matching customerBillerId -> assert the method
// returns (doesn't hang) and the transport was called a bounded number of times consistent with
// SCAN_LIMIT, not every available page
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: FAIL with "Call to undefined method BillsService::getCustomerSubscriptionHistory"

- [ ] **Step 3: Add to `BillsService`:**

```php
private const SCAN_LIMIT = 500;

// There's no server-side "list this customer's past bills" endpoint, so this scans recent
// parent-account transactions client-side and matches on customerBillerId (the meter, smartcard,
// betting account or phone number the payment went to) -- mirrors the Node reference exactly.
// ponytail: capped scan, not indexed by customer; swap for your own DB of past payments
// (e.g. bill_payments, keyed by customerId) if this needs to be fast or complete.
public function getCustomerSubscriptionHistory(string $customerId, int $maxResults = 5): array
{
    $matches = [];
    $scanned = 0;

    foreach ($this->nomba->transactions->iterateParentTransactions() as $txn) {
        $scanned++;
        if (($txn['customerBillerId'] ?? null) === $customerId) {
            $matches[] = $txn;
            if (count($matches) >= $maxResults) {
                break;
            }
        }
        if ($scanned >= self::SCAN_LIMIT) {
            break;
        }
    }

    return $matches;
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsServiceTest.php`
Expected: PASS

- [ ] **Step 5: Commit.**

```bash
git add examples/bills/src/Modules/Bills/BillsService.php examples/bills/tests/Modules/Bills/BillsServiceTest.php
git commit -m "feat(bills): customer subscription history scan"
```

---

### Task 6: BillsController and front controller

**Files:**
- Create: `examples/bills/src/Modules/Bills/BillsController.php`
- Create: `examples/bills/public/index.php`
- Test: `examples/bills/tests/Modules/Bills/BillsControllerTest.php`

**Interfaces:**
- Consumes: every `BillsService` method from Tasks 2-5; `Common\{Router,Response,HttpException,RouteNotFoundException,Logger}`, `Config\Env`, `Database\Connection`, `NombaClient` from Task 1.
- Produces: `BillsController::__construct(BillsService $service, ?\Closure $readRawBody = null)` and one public method per route (below), each `(array $params): array`. `public/index.php` wires the full route table; no later task edits this file (Task 7 adds its own routes into the same file as its one remaining edit — see Task 7).

- [ ] **Step 1: Write the failing tests** in `BillsControllerTest.php`, following `examples/webhooks/tests/Modules/Transfer/TransferControllerTest.php`'s pattern (`controllerWithBody`/`serviceWithQueuedResponse` helpers, a real `BillsService` backed by a scripted `\Nomba\Nomba` transport, since `BillsService` is `final`):

```php
// electricity
testPayElectricityRejectsNonPositiveAmount
testPayElectricityRejectsMissingMerchantTxRef
testPayElectricityReachesServiceWhenValid

// cable
testPayCableRejectsMissingCustomerId
testPayCableReachesServiceWhenValid
testListCablePlansReadsCableTvTypeFromQueryParam
// cableTvType arrives via $params['cableTvType'] (query string, since GET /v1/bills/cable/plans
// has no path segment for it -- see Global Constraints route table), not the JSON body.

// betting
testPayBettingRejectsMissingPhoneNumber
testPayBettingReachesServiceWhenValid

// airtime
testBuyAirtimeRejectsPhoneNumberShorterThan11Chars
testBuyAirtimeRejectsPhoneNumberLongerThan13Chars
testBuyAirtimeReachesServiceWhenValid

// data
testBuyDataRejectsMissingProductId
testListDataPlansReadsNetworkFromPathParam
// network arrives via $params['network'] (path param from GET /v1/bills/data/plans/{network})
testBuyDataReachesServiceWhenValid

// shared
testGetBillDetailsPassesBillIdFromPathParam
testGetCustomerSubscriptionHistoryPassesCustomerIdFromPathParam
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsControllerTest.php`
Expected: FAIL with "class BillsController not found"

- [ ] **Step 3: Implement `BillsController`** in `examples/bills/src/Modules/Bills/BillsController.php`, namespace `Nomba\BillsExample\Modules\Bills`. Validation per route, all returning `400 HttpException` before any `BillsService` call when violated:

  | Route | Required body/query/path fields and rules |
  | --- | --- |
  | `GET .../electricity/providers` | none |
  | `POST .../electricity/lookup-meter` | `disco`, `customerId` non-empty |
  | `POST .../electricity` | `disco`, `customerId`, `payerName`, `meterType`, `merchantTxRef` non-empty; `amount` positive number |
  | `GET .../electricity/{billId}` | `billId` from path params |
  | `GET .../cable/plans` | `cableTvType` non-empty, from **query string** (`$params['cableTvType']`) |
  | `POST .../cable/lookup-customer` | `cableTvType`, `customerId` non-empty |
  | `POST .../cable` | `cableTvType`, `customerId`, `payerName`, `merchantTxRef` non-empty; `amount` positive number |
  | `GET .../betting/providers` | none |
  | `POST .../betting/lookup-customer` | `bettingProvider`, `customerId` non-empty |
  | `POST .../betting` | `bettingProvider`, `customerId`, `phoneNumber`, `payerName`, `merchantTxRef` non-empty; `amount` positive number |
  | `POST .../airtime` | `phoneNumber` 11-13 characters, `network` non-empty, `merchantTxRef` non-empty; `amount` positive number; `senderName` optional, passed through if present |
  | `GET .../data/plans/{network}` | `network` from path params |
  | `POST .../data` | `productId`, `phoneNumber` 11-13 characters, `network`, `merchantTxRef` non-empty; `senderName` optional, passed through if present |
  | `GET .../customers/{customerId}/subscriptions` | `customerId` from path params |

  Use the same `readJsonBody()`/injectable `$readRawBody` pattern as `TransferController`. Each method's body mirrors `TransferController::initiateTransfer`'s validate-then-build-params-then-call-service shape.

- [ ] **Step 4: Run tests to verify they pass**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Bills/BillsControllerTest.php`
Expected: PASS

- [ ] **Step 5: Write `examples/bills/public/index.php`**, copying `examples/webhooks/public/index.php`'s structure (env load → `Connection::make` → `NombaClient::make` → construct service/controller → build `Router` → register routes → dispatch → translate exceptions → log → respond), with:
  - `$billsService = new BillsService($nomba, $db, new Logger('BillsService'));`
  - `$billsController = new BillsController($billsService);`
  - The full bill route table from Global Constraints, each wired to its `BillsController` method (query/path params merged into `$params` exactly as `examples/webhooks`'s `array_merge($_GET, $pathParams)` does).
  - `GET /health` → `['status' => 'ok']`.
  - The same `catch` chain as `examples/webhooks`'s (`HttpException`, `RouteNotFoundException`, `\Nomba\UnconfirmedOutcomeException`, `\Nomba\NombaException`, `\Nomba\OutcomeUnknownException`, generic `\Throwable` → `Response::error(500, 'Internal Server Error')`, logging the real message via `Logger`), with the `OutcomeUnknownException` message text adapted to "bill payment" instead of "Transfer".
  - **Do not** wire webhook routes yet — Task 7 adds those two lines.

- [ ] **Step 6: Manually smoke-test the server.**

Run: `cd examples/bills && composer start &` then `curl http://localhost:43903/health` and `curl -X POST http://localhost:43903/v1/bills/electricity -H "Content-Type: application/json" -d '{}'`
Expected: `{"status":"ok"}`; the second call returns a `400` with a message naming the first missing required field.

- [ ] **Step 7: Commit.**

```bash
git add examples/bills/src/Modules/Bills/BillsController.php examples/bills/tests/Modules/Bills/BillsControllerTest.php examples/bills/public/index.php
git commit -m "feat(bills): BillsController and front controller"
```

---

### Task 7: Webhooks module

**Files:**
- Create: `examples/bills/src/Modules/Webhooks/WebhooksService.php`, `WebhooksController.php`
- Modify: `examples/bills/public/index.php`
- Test: `examples/bills/tests/Modules/Webhooks/WebhooksServiceTest.php`, `WebhooksControllerTest.php`

**Interfaces:**
- Consumes: `\PDO` (bill_payments/webhook_deliveries tables), `\Nomba\Webhook::verify()`, `Common\Logger`, `Common\HttpException` from Task 1.
- Produces: `WebhooksService::__construct(\PDO $db, Logger $logger)`, `logDelivery(?array $event, string $rawBody, bool $signatureValid): int`, `markDeliveryProcessed(int $id): void`, `markDeliveryFailed(int $id, string $error): void`, `handleWebhookEvent(array $event): void`; `WebhooksController::__construct(WebhooksService $service, string $webhookSecret, Logger $logger, ?\Closure $readHeaders = null, ?\Closure $readRawBody = null)`, `handleNombaWebhook(): array`.

- [ ] **Step 1: Write the failing tests**, adapted from `examples/webhooks`'s `WebhooksServiceTest`/`WebhooksControllerTest`:

```php
// WebhooksServiceTest
testLogDeliveryInsertsRowAndReturnsId
testHandleWebhookEventUpsertsSuccessByTransactionId
// event_type 'payment_success', data.transaction.transactionId = 'txn-1' matching an existing
// bill_payments row with transaction_id = 'txn-1' -> row status becomes 'success'
testHandleWebhookEventUpsertsFailedByTransactionId
// event_type 'payment_failed' -> status 'failed'
testHandleWebhookEventInsertsRowWhenNoneMatches
// transactionId with no existing row -> a new bill_payments row is inserted (reference = transactionId)
testHandleWebhookEventIgnoresUnrecognizedEventType
// event_type 'something_else' -> no row inserted or updated, no exception

// WebhooksControllerTest
testHandleNombaWebhookRejectsInvalidSignature
// expectException(HttpException::class) with 401
testHandleNombaWebhookProcessesValidSignature
// valid signature (built with \Nomba\Webhook's own signing, same helper examples/webhooks's
// WebhooksControllerTest uses) -> returns ['received' => true], webhook_deliveries row status 'processed'
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Webhooks`
Expected: FAIL with "class WebhooksService/WebhooksController not found"

- [ ] **Step 3: Implement `WebhooksService`**, copying `examples/webhooks`'s `WebhooksService.php` structure, with `handleWebhookEvent`'s switch reduced to only `payment_success`/`payment_failed` (no `payout_*` cases — bills never emit those), and `upsertFromWebhook` matching **only on `transaction_id`** (never `merchantTxRef` — the bills webhook payload carries no `merchantTxRef`, unlike transfers', per Global Constraints), inserting a new row (`reference = transactionId`) when none matches, same as the Node reference's `webhook.service.ts`. Drop the `repush`/`\Nomba\Nomba` dependency entirely — the Node reference app has no repush route for bills, so `WebhooksService` here needs no `\Nomba\Nomba` constructor argument, only `\PDO` and `Logger`.

- [ ] **Step 4: Implement `WebhooksController`**, copying `examples/webhooks`'s `WebhooksController.php` verbatim except: namespace, and drop the `repush` method entirely (no `/v1/webhooks/repush` route in this app — the Node reference has none for bills).

- [ ] **Step 5: Run tests to verify they pass**

Run: `cd examples/bills && vendor/bin/phpunit tests/Modules/Webhooks`
Expected: PASS

- [ ] **Step 6: Wire the webhook route into `public/index.php`:**

```php
$webhooksService = new WebhooksService($db, new Logger('WebhooksService'));
$webhooksController = new WebhooksController($webhooksService, $env->nombaWebhookSecret, new Logger('WebhooksService'));
// ...
$router->post('/v1/webhooks/nomba', fn (array $params): array => $webhooksController->handleNombaWebhook());
```

- [ ] **Step 7: Manually smoke-test.**

Run: `cd examples/bills && composer start &` then post a crafted (invalid-signature) payload to `/v1/webhooks/nomba`
Expected: `401` with message `Invalid webhook signature`.

- [ ] **Step 8: Commit.**

```bash
git add examples/bills/src/Modules/Webhooks examples/bills/tests/Modules/Webhooks examples/bills/public/index.php
git commit -m "feat(bills): webhook handling for payment_success/payment_failed"
```

---

### Task 8: README, root README, and CI

**Files:**
- Create: `examples/bills/README.md`
- Modify: `README.md` (root)
- Modify: `.github/workflows/ci.yml`

**Interfaces:**
- Consumes: nothing new — documents and wires in everything from Tasks 1-7.

- [ ] **Step 1: Write `examples/bills/README.md`**, following `examples/webhooks/README.md`'s structure and tone (overview, project-structure tree, Requirements, Setup with the env var table, Scripts, Database section describing `bill_payments`/`webhook_deliveries`, full API reference per route with `curl` examples and field-rule tables, a "Bill payment outcomes" section mirroring webhooks' "Transfer outcomes" section — three real outcomes, no `onFailed` hook, reference `$nomba->requery->fetchParentTransaction` for pre-webhook lookups — a "Webhooks" section, a "Customer subscription history" section explaining the capped scan and its `ponytail:`-acknowledged limitation, Logging, Troubleshooting, License). Base the content directly on the Node reference's `README.md` at `~/Workspace/Tryouts/Node/example-apps/examples/bills/README.md`, adapted to this app's actual PHP file paths, route behavior and port (43903).

- [ ] **Step 2: Update the root `README.md`'s examples table** — `examples/bills`'s row already exists and reads correctly (confirmed in this plan's recon); verify it still matches what was actually built and adjust only if something changed (e.g. if Task 6/7 diverged from the one-sentence summary already there).

- [ ] **Step 3: Update `.github/workflows/ci.yml`'s matrix** to add `bills` to the `app` list (alongside `global`, `webhooks`), same `php-version: ['8.1', '8.2', '8.3']` matrix, same install/test/lint steps per app — mirror the exact pattern already used when `webhooks` was added to the matrix.

- [ ] **Step 4: Run the full suite one more time.**

Run: `cd examples/bills && composer install && composer test && composer lint`
Expected: All tests pass, PHPStan clean.

- [ ] **Step 5: Commit.**

```bash
git add examples/bills/README.md README.md .github/workflows/ci.yml
git commit -m "docs(bills): README, root README, CI matrix"
```
