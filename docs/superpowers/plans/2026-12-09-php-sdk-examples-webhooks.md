# PHP SDK examples/webhooks Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build `examples/webhooks`, the second of four planned PHP SDK example apps: bank transfers (lookup bank account → initiate → requery) via `nomba/nomba-php-sdk`'s `Transfers`/`Requery` resources, plus receiving, verifying, and handling the asynchronous webhooks Nomba sends back about them.

**Architecture:** Plain PHP, no framework — identical shape to the already-built, already-reviewed `examples/global` app: a hand-rolled `Common\Router` dispatching to controller→service module pairs, PDO SQLite persistence via an idempotent `schema.sql`, `Config\Env` for env loading/validation, and a single `public/index.php` front controller doing routing + exception-to-HTTP translation. `Common/`, `Config/Env.php`, `Database/Connection.php`, and `NombaClient.php` are copied from `examples/global` nearly verbatim (namespace and schema differ); only the domain modules (`Transfer`, `Webhooks`) are new design. This plan assumes `examples/global` is already built and merged — read its source directly wherever this plan says "copy from `examples/global`" rather than trusting this plan's prose to be byte-exact.

**Tech Stack:** PHP 8.1+, Composer, PDO SQLite, PHPUnit ^10.5, PHPStan ^2.1 (level 5, matching `examples/global`'s already-settled level).

**Spec:** `/Users/nombauser/Workspace/example-apps/docs/superpowers/specs/2026-12-09-php-sdk-examples-design.md` (the original design doc's "Follow-up" section explicitly scoped this app to copy `examples/global`'s shared plumbing verbatim and implement only its own domain modules). Reference apps: `~/Workspace/Tryouts/Node/example-apps/examples/webhooks` (authoritative — complete, working Express+TS app) and `~/Workspace/Tryouts/Python/example-apps/webhooks` (incomplete — only cache files exist, no actual source; do not use it as a reference for this app). The real `nomba/nomba-php-sdk` source at `/Users/nombauser/Workspace/Packages/nomba-php-sdk/src/` is the final authority whenever it conflicts with the Node app's behavior — see the "SDK reality" constraints below, which were confirmed by reading that source directly, not assumed from the Node app.

## Global Constraints

- Plain PHP, no framework — same as `examples/global`.
- PHP >=8.1 floor; `phpunit/phpunit: ^10.5` exactly (not `^10.5 || ^11.0` — `examples/global` learned the hard way that `^11.0` resolves to a version requiring PHP >=8.2).
- `composer.json` package name: `nomba/webhooks-example`. PSR-4 namespace: `Nomba\WebhooksExample\` (src), `Nomba\WebhooksExample\Tests\` (tests) — mirrors `examples/global`'s `Nomba\GlobalExample\`/`Nomba\GlobalExample\Tests\` pattern exactly, just the different app name.
- **SDK reality — no `onFailed` hook exists.** Unlike the Node SDK's `bankTransfer(params, {onSuccess, onPending, onFailed})`, the PHP SDK's `Nomba\Transfers\V2\Transfers::bankTransfer(array $params, array $options = [])` only accepts `onSuccess`/`onPending` in `$options` (confirmed by reading `Transfers.php` and `Outcome.php` directly: `Outcome::settle()` never has a third branch). A rejected (4xx) transfer always throws `\Nomba\NombaException` directly — there is no hook for it. Unlike Global Payout in `examples/global` (which has no pending outcome at all), **Transfers genuinely does support a pending outcome**: `Transfers::send()` passes `pendingCodes: ['201']`, so `onPending` genuinely runs instead of `\Nomba\UnconfirmedOutcomeException` being thrown, when given. `TransferService::initiateTransfer` must use this real three-outcome shape: `onSuccess` persists `'success'`, `onPending` persists `'pending'`, and a `catch (\Nomba\NombaException $e)` around the whole call persists `'failed'` and re-throws — do not port Node's `onFailed` hook pattern; there is nothing to call it from.
- **Lookup-by-ID reality.** The Node app's own README says `GET /v1/transfers/:transferId` looks up "by the `merchantTxRef` you gave it at creation", but its own code passes that path param straight into `nomba.requery.requeryBySession(sessionId)` — and the Node SDK's own doc comment on `fetchTransactionBySessionId` confirms this endpoint is genuinely keyed by **session ID**, not `merchantTxRef` (`/v1/transactions/requery/{sessionId}` — "Looks up a bank transfer by its session ID"). The Node app's README prose is simply imprecise about its own behavior; its code is correct. This app's route is `GET /v1/transfers/{transfer_id}` where `transfer_id` is the **session ID** returned in a transfer's `meta.sessionId` field, looked up via `$nomba->requery->requeryBySession($sessionId)` — document this accurately (session ID, not merchantTxRef) in this app's README, correcting Node's prose.
- Webhook route (`POST /v1/webhooks/nomba`) uses `\Nomba\Webhook::verify()` exactly as `examples/global` already does — malformed JSON and a bad signature are indistinguishable and both correctly yield 401 (already-settled project ruling from `examples/global`'s Task 9; do not re-litigate this with a 400).
- No `PORT` env var — `examples/global` had one, found it did nothing (nothing read it, `composer.json`'s `start` script hardcodes a port), and removed it in its final review. Do not reintroduce it here. `composer.json`'s `start` script hardcodes `php -S 0.0.0.0:43903` (the next port after `examples/global`'s `43905`... actually see below) — pick a port that doesn't collide with `examples/global`'s `43905`; use `43902`, matching the Node reference app's own default so a developer running both side by side sees familiar numbering (Node's `webhooks` example already uses `43902`; `examples/global` used `43905` only because the Python sibling's four apps are spaced `43902`–`43905` and `global` is listed last in that spacing — using `43902` for this app matches both siblings' convention for "webhooks is first").
- `GET /health` must be documented in this app's README (an already-identified gap in `examples/global`'s README — don't repeat it).

## Review Focus

- **A rejected bank transfer must persist as `'failed'` and still re-throw `NombaException`** — a reasonable person retrying `POST /v1/transfers` after seeing an error expects the local record to say `failed`, not silently stay `pending` forever. Pinned in Task 3's tests.
- **A pending (`201`) bank transfer must persist as `'pending'` via the real `onPending` hook, never let `\Nomba\UnconfirmedOutcomeException` escape to the front controller** — the whole point of wiring `onPending` is that the exception path is dead code here, same spirit as `examples/global`'s Payout module but for a genuinely different reason (real pending support, not absent pending support). Pinned in Task 3's tests.
- **Malformed JSON on `POST /v1/transfers`, `POST /v1/transfers/lookup-bank-account`, and `POST /v1/webhooks/repush`'s bodies must be a clean `400`, not a `500`** — the same field-validation style `examples/global`'s `CollectionsController::initiateInflow` already uses. Pinned in Task 3's and Task 4's tests.
- **A webhook event for a transfer this app has no local row for must still be recorded, not silently dropped** — mirrors Node's `upsertFromWebhook`'s insert-if-missing behavior (a `payout_success`/`payment_success` event can arrive before this app's own record of the originating call exists, e.g. after a local database reset). Pinned in Task 4's tests.
- **The webhook delivery audit trail (`webhook_deliveries`) must be written before signature verification, same as `examples/global`** — a rejected delivery must still leave a durable record of exactly what was sent. Pinned in Task 4's tests.

---

### Task 1: Scaffold

**Files:**
- Create: `examples/webhooks/composer.json`
- Create: `examples/webhooks/composer.lock` (generated by `composer install`)
- Create: `examples/webhooks/phpstan.neon`
- Create: `examples/webhooks/phpunit.xml`
- Create: `examples/webhooks/.env.example`
- Modify: `.github/workflows/ci.yml` (repo root)
- Modify: `README.md` (repo root — mark `webhooks` as available alongside `global`)

**Interfaces:**
- Produces: a working `composer install`/`composer start`/`composer test`/`composer lint` in `examples/webhooks`, nothing else yet (no `src/` or `public/` — those come in later tasks, so `composer test`/`lint` will report "no tests"/"no errors" trivially until Task 2 adds real files; that's expected for this task).

- [ ] **Step 1: Write `examples/webhooks/composer.json`**

```json
{
    "name": "nomba/webhooks-example",
    "description": "Bank transfers and webhook handling, using the Nomba PHP SDK",
    "type": "project",
    "license": "MIT",
    "require": {
        "php": ">=8.1",
        "ext-pdo_sqlite": "*",
        "nomba/nomba-php-sdk": "^1.0"
    },
    "require-dev": {
        "phpstan/phpstan": "^2.1",
        "phpunit/phpunit": "^10.5"
    },
    "autoload": {"psr-4": {"Nomba\\WebhooksExample\\": "src/"}},
    "autoload-dev": {"psr-4": {"Nomba\\WebhooksExample\\Tests\\": "tests/"}},
    "scripts": {
        "start": "php -S 0.0.0.0:43902 -t public public/index.php",
        "test": "phpunit",
        "lint": "phpstan analyse"
    },
    "config": {"sort-packages": true}
}
```

- [ ] **Step 2: Write `examples/webhooks/phpstan.neon`**

```neon
parameters:
    level: 5
    paths:
        - src
        - public
```

(`examples/global` tried levels 6-9 and found only noise; level 5 is the already-settled project-wide choice — don't re-litigate it here unless this app's actual code produces real level-5 errors, in which case fix them, not the config.)

- [ ] **Step 3: Write `examples/webhooks/phpunit.xml`**

Copy `examples/global/phpunit.xml` verbatim (a testsuite pointing at `tests/`) — read that file and reproduce its exact shape; don't invent a new one.

- [ ] **Step 4: Write `examples/webhooks/.env.example`**

```
DATABASE_PATH=./webhooks_example.db
NOMBA_ACCOUNT_ID=your-nomba-account-id
NOMBA_CLIENT_ID=your-nomba-client-id
NOMBA_CLIENT_SECRET=your-nomba-client-secret
NOMBA_ENVIRONMENT=sandbox
NOMBA_WEBHOOK_SECRET=your-nomba-webhook-secret
```

- [ ] **Step 5: Run `composer install` in `examples/webhooks`**

Run: `cd examples/webhooks && composer install`
Expected: succeeds, generates `composer.lock`. Confirm the locked `phpunit/phpunit` version requires only PHP >=8.1 (run `composer show phpunit/phpunit` and check its `requires` — if it resolved to something needing >=8.2, add an explicit `"phpunit/phpunit": "^10.5"` version constraint without the `||^11.0` alternative and re-lock, exactly as `examples/global`'s Task 2 fix round did).

- [ ] **Step 6: Update `.github/workflows/ci.yml` to cover both apps**

Read the current file first. Refactor the single hardcoded `global` job into a matrix over `app: [global, webhooks]` × `php-version: ['8.1', '8.2', '8.3']` (a `strategy.matrix` with two axes, or `include:` entries — your call on the exact YAML shape, as long as both apps run both lint and test on all three PHP versions, SHA-pinned actions are preserved exactly as already pinned, and the job name reflects which app+PHP version it is). Do not change the existing `global` job's behavior, only generalize it to also cover `webhooks`.

- [ ] **Step 7: Update root `README.md`'s examples table**

Mark `examples/webhooks` as available (it currently reads as "coming soon" or is otherwise not described as implemented — read the current wording first and adjust only what's inaccurate now that this app exists). Update the CI paragraph if it says "currently that's `examples/global`" — it now covers two apps.

- [ ] **Step 8: Commit**

```bash
git add examples/webhooks/composer.json examples/webhooks/composer.lock examples/webhooks/phpstan.neon examples/webhooks/phpunit.xml examples/webhooks/.env.example .github/workflows/ci.yml README.md
git commit -m "chore(webhooks): scaffold the webhooks example app"
```

---

### Task 2: Shared plumbing (copied from `examples/global`)

**Files:**
- Create: `examples/webhooks/src/Common/Logger.php`
- Create: `examples/webhooks/src/Common/Response.php`
- Create: `examples/webhooks/src/Common/Router.php`
- Create: `examples/webhooks/src/Common/HttpException.php`
- Create: `examples/webhooks/src/Common/RouteNotFoundException.php`
- Create: `examples/webhooks/src/Config/Env.php`
- Create: `examples/webhooks/src/Database/Connection.php`
- Create: `examples/webhooks/src/Database/schema.sql`
- Create: `examples/webhooks/src/NombaClient.php`
- Test: `examples/webhooks/tests/Common/LoggerTest.php`
- Test: `examples/webhooks/tests/Common/ResponseTest.php`
- Test: `examples/webhooks/tests/Common/RouterTest.php`
- Test: `examples/webhooks/tests/Config/EnvTest.php`
- Test: `examples/webhooks/tests/Database/ConnectionTest.php`
- Test: `examples/webhooks/tests/NombaClientTest.php`

**Interfaces:**
- Consumes: nothing (this is the base layer).
- Produces (exact, since every later task in this plan depends on these):
  - `Nomba\WebhooksExample\Common\Logger::__construct(string $context)`, `->log(string): void`, `->warn(string): void`, `->error(string): void` — all three route through `error_log()`, never `echo` or `STDERR` (copy the **already-fixed** version from `examples/global/src/Common/Logger.php`, post-final-review — read that file directly, not an earlier version; it has the `error_log()`-for-all-three-levels fix and the comment explaining why).
  - `Nomba\WebhooksExample\Common\Response::success(mixed $data, int $statusCode = 200): array{status:int, body:array}`, `::error(int $statusCode, string|array $message): array{status:int, body:array}` — copy `examples/global/src/Common/Response.php` verbatim (just the namespace changes).
  - `Nomba\WebhooksExample\Common\Router::get/post(string $path, \Closure $handler): void`, `->match(string $method, string $path): array{0: \Closure, 1: array<string,string>}` throwing `RouteNotFoundException` — copy `examples/global/src/Common/Router.php` verbatim.
  - `Nomba\WebhooksExample\Common\HttpException extends \RuntimeException` with `public readonly int $statusCode` — copy verbatim.
  - `Nomba\WebhooksExample\Common\RouteNotFoundException extends \RuntimeException` — copy verbatim.
  - `Nomba\WebhooksExample\Config\Env::load(): self` and `::fromArray(array $vars): self`, with public readonly props `$nombaAccountId`, `$nombaClientId`, `$nombaClientSecret`, `$nombaEnvironment` (default `'sandbox'`), `$nombaWebhookSecret`, `$databasePath` (default `'./webhooks_example.db'`, **not** `'./global_example.db'`) — copy `examples/global/src/Config/Env.php` verbatim except that one default string and the namespace. No `$port` property (see Global Constraints — don't reintroduce it).
  - `Nomba\WebhooksExample\Database\Connection::make(string $databasePath): \PDO` — copy `examples/global/src/Database/Connection.php` verbatim (it reads `schema.sql` from `__DIR__`, so only the sibling `schema.sql`'s contents differ, not this file).
  - `Nomba\WebhooksExample\Database\schema.sql` — two tables, written fresh for this app (ported from the Node app's `src/database/schema.ts`, translated to the `CREATE TABLE IF NOT EXISTS` style `examples/global/src/Database/schema.sql` uses — read that file for the exact style/comment conventions to match):
    ```sql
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
    ```
  - `Nomba\WebhooksExample\NombaClient::make(Env $env): \Nomba\Nomba` — copy `examples/global/src/NombaClient.php` verbatim.

- [ ] **Step 1: Copy each `Common/`, `Config/Env.php`, `Database/Connection.php`, `NombaClient.php` file from `examples/global`**, changing only the namespace (`Nomba\GlobalExample` → `Nomba\WebhooksExample`) and, in `Env.php`, the `databasePath` default string. Read each source file directly from `examples/global` rather than trusting this plan's prose to be byte-exact.

- [ ] **Step 2: Write `examples/webhooks/src/Database/schema.sql`** with the exact contents given above.

- [ ] **Step 3: Port each corresponding test file from `examples/global/tests/`**, changing namespace and any `global`-specific fixture values (e.g. `EnvTest`'s cleared-vars list has no `PORT` to clear, since this app never had one; `ConnectionTest`'s table-existence assertions check for `transfers`/`webhook_deliveries` instead of `inflows`/`payouts`/`webhook_deliveries`). Read `examples/global`'s current test files directly — they already reflect every fix from that app's final review (the `LoggerTest` rewrite to `error_log`-based assertions, the no-output-buffer-leak regression test, the `PORT`-free `EnvTest`).

- [ ] **Step 4: Run the full suite**

Run: `cd examples/webhooks && vendor/bin/phpunit && vendor/bin/phpstan analyse`
Expected: all green.

- [ ] **Step 5: Commit**

```bash
git add examples/webhooks/src examples/webhooks/tests
git commit -m "feat(webhooks): shared plumbing copied from examples/global"
```

---

### Task 3: Transfer module

**Files:**
- Create: `examples/webhooks/src/Modules/Transfer/TransferService.php`
- Create: `examples/webhooks/src/Modules/Transfer/TransferController.php`
- Test: `examples/webhooks/tests/Modules/Transfer/TransferServiceTest.php`
- Test: `examples/webhooks/tests/Modules/Transfer/TransferControllerTest.php`

**Interfaces:**
- Consumes: `Nomba\WebhooksExample\Common\HttpException` (Task 2); `\Nomba\Nomba` with `->transfers` (`Transfers\V2\Transfers`) and `->requery` (`Requery\V1\Requery`) resources, and `\Nomba\NombaException` (real SDK, already a dependency); `\PDO` (Task 2's `Connection::make()`); `Nomba\WebhooksExample\Common\Logger` (Task 2).
- Produces (consumed by Task 5's front controller):
  - `TransferService::__construct(\Nomba\Nomba $nomba, \PDO $db, Logger $logger)`
  - `TransferService::listAvailableBanks(): ?array` → `$this->nomba->transfers->listBanks()`
  - `TransferService::lookupBankAccount(string $accountNumber, string $bankCode): ?array` → `$this->nomba->transfers->lookupBankAccount(['accountNumber' => $accountNumber, 'bankCode' => $bankCode])`
  - `TransferService::initiateTransfer(array $params): mixed` — see Step 3 below for the real three-outcome body.
  - `TransferService::getTransferDetails(string $sessionId): ?array` → `$this->nomba->requery->requeryBySession($sessionId)`, then `UPDATE transfers SET status = ?, response_payload = ?, updated_at = CURRENT_TIMESTAMP WHERE session_id = ?` with whatever the requery result's own `status` field says (no insert-on-missing — matches Node's `getTransferDetails`, which only refreshes a row that already exists).
  - `TransferController::__construct(TransferService $service)`
  - `TransferController::listBanks(array $params): array`
  - `TransferController::lookupBankAccount(array $params): array` — reads JSON body itself (same `php://input` + `json_decode` pattern as `CollectionsController::initiateInflow` in `examples/global` — read that method for the exact style), validates `accountNumber` is exactly 10 characters and `bankCode` is 3–6 characters, throwing `HttpException(400, ...)` on violation.
  - `TransferController::initiateTransfer(array $params): array` — reads JSON body itself, validates `amount` (positive number), `accountNumber` (exactly 10 chars), `accountName` (non-empty), `bankCode` (3–6 chars), `merchantTxRef` (non-empty); `senderName`/`narration` pass through untouched if present, omitted otherwise.
  - `TransferController::getTransferDetails(array $params): array` — uses `$params['transfer_id']` as the session ID.

- [ ] **Step 1: Write `TransferServiceTest.php`'s scripted-transport tests**

Model the test harness on `examples/global/tests/Modules/Payout/PayoutServiceTest.php`'s scripted-transport helper (a fake `transport` closure passed to `Nomba`'s constructor, per `nomba-php-sdk`'s own `tests/TestCase.php` pattern) — read that file directly for the exact mechanism, since this plan doesn't repeat it. Write (at minimum) these cases:
  - `testInitiateTransferPersistsSuccessAndReturnsResult` — a `"00"` response resolves via `onSuccess`; assert the `transfers` row has `status = 'success'`, `transaction_id` set from the response, `session_id` set from `meta.sessionId` if present.
  - `testInitiateTransferPersistsPendingWithoutThrowing` — a `"201"` response resolves via `onPending`, **not** by throwing `\Nomba\UnconfirmedOutcomeException`; assert the row has `status = 'pending'` and no exception escaped.
  - `testInitiateTransferPersistsFailedAndRethrows` — a `4xx` response throws `\Nomba\NombaException`; assert the row has `status = 'failed'` **and** that the exception is still thrown out of `initiateTransfer` (use `$this->expectException(...)` — this is the Review Focus item about rejected transfers staying re-throwable).
  - `testGetTransferDetailsUpdatesExistingRowBySessionId` — seed a row, call `getTransferDetails`, assert the row's `status`/`response_payload` reflect the scripted requery response.

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit --filter TransferServiceTest -v`
Expected: FAIL with "class not found" (no `TransferService` yet).

- [ ] **Step 3: Implement `TransferService`**

```php
public function initiateTransfer(array $params): mixed
{
    $reference = $params['merchantTxRef'];

    try {
        return $this->nomba->transfers->bankTransfer($params, [
            'onSuccess' => function (array $result) use ($reference, $params) {
                $this->upsertTransfer($reference, $params, $result['id'] ?? null, $result['meta']['sessionId'] ?? null, 'success', json_encode($result));
                return $result;
            },
            'onPending' => function (array $data) use ($reference, $params) {
                $this->upsertTransfer($reference, $params, $data['id'] ?? null, $data['meta']['sessionId'] ?? null, 'pending', json_encode($data));
                return $data;
            },
        ]);
    } catch (\Nomba\NombaException $e) {
        $this->upsertTransfer($reference, $params, null, null, 'failed', json_encode(['code' => $e->nombaCode, 'message' => $e->description]));
        $this->logger->warn("Transfer {$reference} failed: [{$e->nombaCode}] {$e->description}");

        throw $e;
    }
}
```

`upsertTransfer` is a private helper: `INSERT ... ON CONFLICT(reference) DO UPDATE SET transaction_id = excluded.transaction_id, session_id = excluded.session_id, status = excluded.status, response_payload = excluded.response_payload, updated_at = CURRENT_TIMESTAMP` — same shape as `PayoutService::upsertPayout` in `examples/global` (read it for the exact binding style), adapted to the `transfers` table's columns (`reference`, `transaction_id`, `session_id`, `status`, `amount`, `request_payload`, `response_payload`).

`getTransferDetails` only updates an existing row (no `ON CONFLICT`/insert branch) — if no row matches `session_id`, nothing is written (this mirrors Node's `getTransferDetails`, which has no insert-on-missing path either; a session ID you never initiated a transfer for has nothing local to refresh).

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit --filter TransferServiceTest -v`
Expected: PASS.

- [ ] **Step 5: Write `TransferControllerTest.php`'s field-validation tests**

At minimum: each required field missing/invalid on `lookupBankAccount` and `initiateTransfer` throws `HttpException(400, ...)` with a message naming the field (same assertion style as `examples/global`'s `CollectionsControllerTest` — read it for the pattern); a fully valid body reaches the service (use a test double / mock service, same pattern as that file).

- [ ] **Step 6: Implement `TransferController`**, run tests, confirm pass.

- [ ] **Step 7: Commit**

```bash
git add examples/webhooks/src/Modules/Transfer examples/webhooks/tests/Modules/Transfer
git commit -m "feat(webhooks): transfer module"
```

---

### Task 4: Webhooks module

**Files:**
- Create: `examples/webhooks/src/Modules/Webhooks/WebhooksService.php`
- Create: `examples/webhooks/src/Modules/Webhooks/WebhooksController.php`
- Test: `examples/webhooks/tests/Modules/Webhooks/WebhooksServiceTest.php`
- Test: `examples/webhooks/tests/Modules/Webhooks/WebhooksControllerTest.php`

**Interfaces:**
- Consumes: `Nomba\WebhooksExample\Common\HttpException`, `Logger` (Task 2); `\Nomba\Webhook::verify()`, `\Nomba\Nomba` with `->webhooks` (`Webhooks\V1\Webhooks`) (real SDK); `\PDO`.
- Produces (consumed by Task 5):
  - `WebhooksService::__construct(\PDO $db, \Nomba\Nomba $nomba, Logger $logger)` — note: **no `CollectionsService`-equivalent dependency** here (unlike `examples/global`'s `WebhooksService`, which needed `CollectionsService` for its second, untrusted-callback route — this app has only one webhook route, so this constructor is simpler).
  - `WebhooksService::logDelivery(?array $event, string $rawBody, bool $signatureValid): int` — identical shape to `examples/global`'s, writing to this app's `webhook_deliveries` table (read that file directly for the exact SQL/binding style).
  - `WebhooksService::markDeliveryProcessed(int $id): void`, `::markDeliveryFailed(int $id, string $error): void` — identical to `examples/global`'s.
  - `WebhooksService::handleWebhookEvent(array $event): void` — switches on `event_type`: `payment_success`/`payout_success` → `upsertFromWebhook($event, 'success')`; `payment_failed`/`payout_refund` → `upsertFromWebhook($event, 'failed')`; default → log "Unhandled event_type: ...".
  - `WebhooksService::repush(string $hookRequestId): void` → `$this->nomba->webhooks->repush($hookRequestId)`.
  - `WebhooksController::__construct(WebhooksService $service, string $webhookSecret, Logger $logger, ?\Closure $readHeaders = null, ?\Closure $readRawBody = null)` — identical shape to `examples/global`'s, including the two injectable closures for testability (read that constructor directly).
  - `WebhooksController::handleNombaWebhook(): array` — zero-arg, identical control flow to `examples/global`'s version (log raw body before verification, `logDelivery` before the validity check, `HttpException(401, ...)` on invalid signature, try/catch around `handleWebhookEvent` marking the delivery processed/failed).
  - `WebhooksController::repush(array $params): array` — reads JSON body itself, validates `hookRequestId` is present and non-empty (`HttpException(400, ...)` otherwise), calls `$this->service->repush($params['hookRequestId'])`, returns `['repushed' => true]`.

- [ ] **Step 1: Write `WebhooksServiceTest.php`'s `upsertFromWebhook` tests (the Review Focus item)**

```php
public function testHandleWebhookEventInsertsNewRowWhenNoLocalTransferExists(): void
{
    // a payout_success event for a transfer this app never initiated locally
}

public function testHandleWebhookEventUpdatesExistingRowMatchedByReference(): void
{
    // a transfer row already exists with reference = event's merchantTxRef; the webhook
    // must UPDATE it, matched on reference first, falling back to transaction_id only
    // when the event carries no merchantTxRef (mirrors Node's upsertFromWebhook — read
    // src/modules/webhooks/webhook.service.ts in the Node reference app for the exact
    // match-order rationale, already explained in that file's comments)
}
```

Also port `examples/global`'s `logDelivery`-writes-before-verification and malformed-JSON-on-the-controller-route tests (`testHandleNombaWebhookRejectsMalformedJsonBody` — a Task 9 fix-round addition in `examples/global`, now part of this plan's Review Focus list; copy its intent, not its literal code, since this app's fixture data differs).

- [ ] **Step 2: Run tests to verify they fail, then implement `WebhooksService`**

`upsertFromWebhook(array $event, string $status): void` — match on `data.transaction.merchantTxRef` (if present) → `reference`, else `data.transaction.transactionId` → `transaction_id`; if a matching row exists, `UPDATE ... SET status = ?, transaction_id = COALESCE(?, transaction_id), response_payload = ?, updated_at = CURRENT_TIMESTAMP`; else, if `transactionId` is present, `INSERT` a new row with `reference = merchantTxRef ?? transactionId`. This is a direct port of Node's `upsertFromWebhook` (`src/modules/webhooks/webhook.service.ts`) — read it for the exact precedence rationale already documented in its comments, and keep an equivalent comment in the PHP version.

- [ ] **Step 3: Run tests to verify they pass.**

- [ ] **Step 4: Write `WebhooksControllerTest.php`**, covering: valid signature → processed + `{received: true}`; invalid signature → 401, delivery logged as rejected before the exception; handler throws → delivery marked failed, exception re-thrown; malformed JSON body → 401 (same already-settled SDK-reality ruling as `examples/global`, not a 400); `repush` with/without `hookRequestId`.

- [ ] **Step 5: Implement `WebhooksController`, run tests, confirm pass.**

- [ ] **Step 6: Commit**

```bash
git add examples/webhooks/src/Modules/Webhooks examples/webhooks/tests/Modules/Webhooks
git commit -m "feat(webhooks): webhooks module"
```

---

### Task 5: Front controller

**Files:**
- Create: `examples/webhooks/public/index.php`

**Interfaces:**
- Consumes: every interface produced by Tasks 2-4, by their exact names — read the actually-committed source of `TransferController`/`TransferService`/`WebhooksController`/`WebhooksService` rather than trusting this plan's prose, the same way `examples/global`'s Task 10 was dispatched.

- [ ] **Step 1: Write `public/index.php`**

Bootstrap order: `Env::load()` → `Connection::make($env->databasePath)` → `NombaClient::make($env)` → construct `TransferService`/`TransferController`, `WebhooksService`/`WebhooksController` → build `Router` → dispatch. Mirror `examples/global/public/index.php`'s structure exactly (read it directly): merge `$_GET` into path params uniformly at the single dispatch call site (not special-cased per route), the same exception cascade in the same order (`HttpException` → its code; `RouteNotFoundException` → 404; `\Nomba\UnconfirmedOutcomeException` → `Response::success($e->data)` — note this one is **not** dead code in this app, since `TransferService::initiateTransfer` deliberately wires `onPending` and should therefore never actually let this exception through, but the catch stays as the same defensive mirror `examples/global` keeps for its own dead case; `\Nomba\NombaException` → `Response::error($e->status, $e->description)`; generic `\Throwable` → logged via `Logger('ExceptionHandler')->error(...)` then `Response::error(500, 'Internal Server Error')` — **the already-fixed generic message, not the raw exception message** (this was `examples/global`'s final-review Critical-adjacent fix; don't regress it here by writing `$e->getMessage()` into the response body)), request logging after the response is computed but before it's emitted, `/health` route returning `['status' => 'ok']`.

Route table:

```php
$router->get('/v1/transfers/banks', fn (array $params): array => $transferController->listBanks($params));
$router->post('/v1/transfers/lookup-bank-account', fn (array $params): array => $transferController->lookupBankAccount($params));
$router->post('/v1/transfers', fn (array $params): array => $transferController->initiateTransfer($params));
$router->get('/v1/transfers/{transfer_id}', fn (array $params): array => $transferController->getTransferDetails($params));

$router->post('/v1/webhooks/nomba', fn (array $params): array => $webhooksController->handleNombaWebhook());
$router->post('/v1/webhooks/repush', fn (array $params): array => $webhooksController->repush($params));

$router->get('/health', fn (array $params): array => ['status' => 'ok']);
```

- [ ] **Step 2: Manual smoke test**

Run `composer start` in one terminal; in another, `curl http://localhost:43902/health` and confirm a clean JSON response (this directly guards against the exact Critical bug `examples/global`'s final review found — a Logger regression here would corrupt this response the same way). Also hit `curl http://localhost:43902/v1/nope` and confirm a clean 404 JSON body, not a raw PHP error.

- [ ] **Step 3: Run the full suite**

Run: `vendor/bin/phpunit && vendor/bin/phpstan analyse`
Expected: all green.

- [ ] **Step 4: Commit**

```bash
git add examples/webhooks/public
git commit -m "feat(webhooks): front controller and route table"
```

---

### Task 6: App README

**Files:**
- Create: `examples/webhooks/README.md`

- [ ] **Step 1: Write `examples/webhooks/README.md`**

Mirror `examples/global/README.md`'s structure exactly (banner, intro, "same structure as other examples" note, project tree, Requirements, Setup with env var table, Running, Scripts, Database, API reference with `curl` examples, Transfer outcomes, Webhooks, Project structure, Logging, Troubleshooting, License) — read that file directly for the section order and tone, then re-derive every factual claim from this app's own actual committed source (don't copy `examples/global`'s domain-specific claims). In particular, get right:
  - The real three-outcome `Transfer outcomes` table (success / pending / failed) — this app genuinely has a pending state, unlike `examples/global`'s Payout module; don't flatten it to two outcomes.
  - `GET /v1/transfers/{transfer_id}` is looked up by **session ID**, documented accurately (see this plan's Global Constraints on "Lookup-by-ID reality") — do not copy Node's imprecise "by merchantTxRef" wording.
  - `GET /health` gets its own line in the API reference (an omission `examples/global`'s README had — don't repeat it here).
  - No `PORT` row in the env var table.
  - `POST /v1/webhooks/repush` documented with its real field (`hookRequestId`) and what it's for (resend a previously-delivered event via `nomba.webhooks.repush()`, without waiting for Nomba's own retry window) — read the Node reference app's README section on this route for the explanation, re-derived for this app's actual field validation.

- [ ] **Step 2: Run the full suite one more time**

Run: `cd examples/webhooks && composer install && vendor/bin/phpunit && vendor/bin/phpstan analyse`
Expected: all green.

- [ ] **Step 3: Commit**

```bash
git add examples/webhooks/README.md
git commit -m "docs(webhooks): app readme"
```

---

## Follow-up (not in this plan)

Once `webhooks` is reviewed and merged, `bills` and `payments` each get their own short follow-up plan, following the same pattern: copy `Common/`, `Database/Connection.php` (new per-app `schema.sql`), `Config/Env.php`, and `NombaClient.php` verbatim from whichever already-built app is closest, and implement only their own domain modules.
