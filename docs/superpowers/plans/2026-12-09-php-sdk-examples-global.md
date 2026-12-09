# PHP SDK Examples — Repo Scaffold + `global` App Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Stand up the `php-sdk-examples` repo (currently the local, un-versioned `~/Workspace/example-apps` directory) and ship its first complete, runnable example app, `examples/global`, which exercises `nomba-php-sdk`'s Global Collections and Global Payout resources plus webhook handling — establishing the shared plumbing (router, env config, logger, SQLite persistence, response envelope) that the follow-up `webhooks`, `bills`, and `payments` apps will copy.

**Architecture:** Plain PHP, no framework (per the approved design). A ~40-line hand-rolled `Router` dispatches `method + path` to a controller closure; controllers call services; services call the SDK's `Nomba` client and persist a local copy to SQLite via PDO. One `public/index.php` front controller wires routes, runs the app, and turns exceptions into a JSON error envelope. Runs via PHP's built-in server (`php -S`).

**Tech Stack:** PHP 8.1+, `nomba/nomba-php-sdk`, `ext-pdo_sqlite`, `ext-curl`, `ext-json`. Dev-only: PHPStan ^2.1, PHPUnit ^10.5||^11.0 (same versions `nomba-php-sdk` itself pins).

**Spec:** `docs/superpowers/specs/2026-12-09-php-sdk-examples-design.md`

Reference implementations (read these, don't guess): the already-shipped
`~/Workspace/Tryouts/Node/example-apps/examples/global` (Express/TS, merged)
and `~/Workspace/Tryouts/Python/example-apps/global` (FastAPI, branch
`examples/global`). This plan's table shapes, route list, and webhook
event-handling logic are taken directly from the Python app (schema.sql,
app.py, collections/*, payout/*, webhooks/*), since it matches the
"plain app, no DB framework" style this plan also uses.

## Global Constraints

- PHP 8.1+, Composer-only, no runtime dependency beyond what
  `nomba-php-sdk` itself requires (`ext-curl`, `ext-json`) plus
  `ext-pdo_sqlite` for this app's own persistence.
- No framework (Slim, Laravel, Symfony) — hand-rolled router, PDO directly,
  no query builder, no `.env`-loading library (a few lines in `Env.php`
  read the file itself).
- Sandbox credentials only; `.env` never committed; CI never has real
  credentials.
- `.env.example` lists every variable, with no real values.
- Follows the Node/Python repos' domain split and conventions exactly, so
  a developer who has read one app finds the others immediately familiar.

## Review Focus

- A missing or malformed env var (e.g. no `NOMBA_WEBHOOK_SECRET`) must
  fail loudly at boot with every missing var named at once, not crash
  confusingly mid-request on the first webhook delivery.
- A webhook POST with a missing or wrong `nomba-signature` header must
  get a clean 401 with a logged, rejected delivery row — never an
  uncaught exception or a 200.
- `authorizeTransfer`/`authorizeExchange` throwing `UnconfirmedOutcomeException`
  (a pending outcome, not success and not failure) must still return a
  well-formed 200 response with the pending status persisted — not bubble
  up as an unhandled 500.
- An unmatched route (typo'd path, wrong method) must return a clean 404
  JSON envelope, not a raw PHP warning/notice or a blank response.
- A webhook/callback body that isn't valid JSON must be handled as a
  clean 400 (webhook route) or logged-and-ignored (collection-callback
  route, per the Python precedent), never an uncaught `JsonException`.

---

## Task 1: Repo scaffold

**Files:**
- Create: `README.md`, `LICENSE`, `CODEOWNERS`, `.gitignore`, `.gitattributes`
- Create: `assets/banner.svg` (copy structure/placement from the Node repo's banner; content is a placeholder SVG with "Nomba PHP SDK examples" text)
- Create: `.github/workflows/ci.yml`
- Create: `examples/` (empty dir placeholder, populated by Task 2+)

- [ ] **Step 1: `git init` this directory and set the default branch to `main`**

Run: `git init -b main` (in `~/Workspace/example-apps`)

- [ ] **Step 2: Write `README.md`**

Mirror `~/Workspace/Tryouts/Node/example-apps/README.md`'s structure
exactly, adapted to PHP: banner, title "Nomba PHP SDK examples", intro
paragraph naming `nomba/nomba-php-sdk` on Packagist, "this repo holds
examples only" paragraph linking `NombaOSS/nomba-php-sdk`, an examples
table (`webhooks`, `bills`, `payments`, `global` — same "what it covers"
column text as the Node README, since the domain split is identical),
"Running an example" section using `composer install` / `cp .env.example
.env` / `php -S 0.0.0.0:$PORT -t public public/index.php` (or a `composer
start` script — see Task 2), "Credentials" and "Contributing" and
"License" sections copied near-verbatim from the Node README with the
repo name swapped.

- [ ] **Step 3: Write `LICENSE` (MIT, Nomba copyright), `CODEOWNERS` (`* @NombaOSS/maintainers`), `.gitignore` (`vendor/`, `.env`, `.env.*` except `!.env.example`, `*.db`, `.DS_Store`, `.phpunit.result.cache`, `.idea/`), `.gitattributes` (`* text=auto eol=lf`)**

- [ ] **Step 4: Add `assets/banner.svg`**

Copy `~/Workspace/Tryouts/Node/example-apps/assets/banner.svg` as a
starting point and change its text to "Nomba PHP SDK examples".

- [ ] **Step 5: Write `.github/workflows/ci.yml`**

A matrix job per `examples/*` directory (`webhooks`, `bills`, `payments`,
`global` — list them even though only `global` exists yet; a job for a
not-yet-created directory is skipped by an `if: hashFiles(...)` guard, or
simply list only `global` for now and extend the matrix in each follow-up
app's own plan — **decide**: list only `global` now, since the others
don't exist and a CI job for a missing directory would fail, not skip).
PHP versions `8.1`, `8.2`, `8.3`. Steps: checkout, `shivammathur/setup-php`
action pinned to the matrix PHP version with `extensions: curl, json,
pdo_sqlite`, `composer install --working-dir=examples/global`,
`composer run lint --working-dir=examples/global` (PHPStan),
`composer run test --working-dir=examples/global` (PHPUnit).

- [ ] **Step 6: Commit**

```bash
git add README.md LICENSE CODEOWNERS .gitignore .gitattributes assets .github
git commit -m "chore: set up the PHP SDK examples repository"
```

---

## Task 2: App skeleton — `composer.json`, `.env.example`, `Env.php`

**Files:**
- Create: `examples/global/composer.json`
- Create: `examples/global/.env.example`
- Create: `examples/global/src/Config/Env.php`
- Test: `examples/global/tests/Config/EnvTest.php`

**Interfaces:**
- Produces: `Nomba\GlobalExample\Config\Env` — a final class with:
  - `public static function load(): self` — reads `.env` (if present,
    simple `KEY=VALUE` per line, `#`-prefixed and blank lines skipped,
    no multiline/quoting support needed) into `$_ENV`/`putenv()` without
    overwriting a var already set in the real environment, then validates
    and returns an `Env` instance. Throws `\RuntimeException` listing
    *every* missing/invalid required variable at once (joined with `, `)
    if any of `NOMBA_ACCOUNT_ID`, `NOMBA_CLIENT_ID`, `NOMBA_CLIENT_SECRET`,
    `NOMBA_WEBHOOK_SECRET` are missing/empty, or `NOMBA_ENVIRONMENT` (when
    set) is not `sandbox`/`production`.
  - Public readonly properties: `int $port` (default `43905`), `string
    $nombaAccountId`, `string $nombaClientId`, `string $nombaClientSecret`,
    `string $nombaEnvironment` (default `'sandbox'`), `string
    $nombaWebhookSecret`, `string $databasePath` (default
    `'./global_example.db'`).

- [ ] **Step 1: Write the failing test**

```php
public function testLoadThrowsWithAllMissingVarsNamed(): void
{
    // Arrange: clear every NOMBA_* env var, point Env::load at a temp dir with no .env file
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/NOMBA_ACCOUNT_ID.*NOMBA_CLIENT_ID.*NOMBA_CLIENT_SECRET.*NOMBA_WEBHOOK_SECRET/s');
    Env::load();
}

public function testLoadReturnsPopulatedEnvWithDefaults(): void
{
    putenv('NOMBA_ACCOUNT_ID=acc'); putenv('NOMBA_CLIENT_ID=cid');
    putenv('NOMBA_CLIENT_SECRET=secret'); putenv('NOMBA_WEBHOOK_SECRET=whsec');
    $env = Env::load();
    $this->assertSame(43905, $env->port);
    $this->assertSame('sandbox', $env->nombaEnvironment);
    $this->assertSame('./global_example.db', $env->databasePath);
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit --filter EnvTest` (after Step 3 of this task
creates `composer.json` so `vendor/` can exist — run `composer install`
once `composer.json` exists, then this command)
Expected: FAIL (class `Env` not found)

- [ ] **Step 3: Write `composer.json`**

```json
{
    "name": "nomba/global-example",
    "description": "Global Collections and Global Payout, using the Nomba PHP SDK",
    "type": "project",
    "license": "MIT",
    "require": {
        "php": ">=8.1",
        "ext-pdo_sqlite": "*",
        "nomba/nomba-php-sdk": "^1.0"
    },
    "require-dev": {
        "phpstan/phpstan": "^2.1",
        "phpunit/phpunit": "^10.5 || ^11.0"
    },
    "autoload": {"psr-4": {"Nomba\\GlobalExample\\": "src/"}},
    "autoload-dev": {"psr-4": {"Nomba\\GlobalExample\\Tests\\": "tests/"}},
    "scripts": {
        "start": "php -S 0.0.0.0:43905 -t public public/index.php",
        "test": "phpunit",
        "lint": "phpstan analyse"
    },
    "config": {"sort-packages": true}
}
```

Then run `composer install`.

- [ ] **Step 4: Write `.env.example`**

```
PORT=43905
DATABASE_PATH=./global_example.db
NOMBA_ACCOUNT_ID=your-nomba-account-id
NOMBA_CLIENT_ID=your-nomba-client-id
NOMBA_CLIENT_SECRET=your-nomba-client-secret
NOMBA_ENVIRONMENT=sandbox
NOMBA_WEBHOOK_SECRET=your-nomba-webhook-secret
```

- [ ] **Step 5: Implement `Env` in `src/Config/Env.php`**

`load()` reads env vars via `getenv()`/`$_ENV`, applies the `.env`-file
fallback (only for keys not already set), collects missing/invalid
required keys into one array, and throws one `\RuntimeException` with
all of them joined if the array is non-empty.

- [ ] **Step 6: Run tests to verify they pass**

Run: `vendor/bin/phpunit --filter EnvTest`
Expected: PASS

- [ ] **Step 7: Commit**

```bash
git add examples/global/composer.json examples/global/composer.lock examples/global/.env.example examples/global/src/Config examples/global/tests/Config
git commit -m "feat(global): app skeleton with env config"
```

---

## Task 3: `Common/Logger.php` and `Common/Response.php`

**Files:**
- Create: `examples/global/src/Common/Logger.php`
- Create: `examples/global/src/Common/Response.php`
- Test: `examples/global/tests/Common/LoggerTest.php`
- Test: `examples/global/tests/Common/ResponseTest.php`

**Interfaces:**
- Produces: `Nomba\GlobalExample\Common\Logger` — final class, constructor
  `__construct(private readonly string $context)`; methods `log(string
  $message): void`, `warn(string $message): void`, `error(string
  $message): void`, each writing one line to STDOUT/STDERR formatted
  `[ExampleServer] <pid>  - <M/d/Y, h:i:s A>     <LEVEL padded to 7>
  [<context>] <message>` (same visual shape as the Node/Python loggers —
  color codes optional, ANSI escape per level is a nice-to-have, not
  required for the test).
- Produces: `Nomba\GlobalExample\Common\Response` — final class, two
  static methods: `success(mixed $data, int $statusCode = 200):
  array{status:int, body:array}` returning
  `['status'=>$statusCode,'body'=>['message'=>'Request successful','timestamp'=>/* ISO-8601 UTC */,'status'=>'success','data'=>$data]]`;
  `error(int $statusCode, string|array $message): array{status:int,
  body:array}` returning
  `['status'=>$statusCode,'body'=>['statusCode'=>$statusCode,'message'=>$message,'error'=>/* standard HTTP reason phrase for $statusCode */]]`.

- [ ] **Step 1: Write the failing tests**

```php
// LoggerTest
public function testLogWritesContextAndMessage(): void
{
    $logger = new Logger('Test');
    // capture STDOUT (e.g. via a small injectable writer, or assert via output buffering)
    $this->expectOutputRegex('/\[Test\] .*hello/');
    $logger->log('hello');
}

// ResponseTest
public function testSuccessWrapsDataWithEnvelope(): void
{
    $result = Response::success(['x' => 1]);
    $this->assertSame(200, $result['status']);
    $this->assertSame('success', $result['body']['status']);
    $this->assertSame(['x' => 1], $result['body']['data']);
}

public function testErrorIncludesReasonPhrase(): void
{
    $result = Response::error(404, 'not found');
    $this->assertSame('Not Found', $result['body']['error']);
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit --filter 'LoggerTest|ResponseTest'`
Expected: FAIL (classes not found)

- [ ] **Step 3: Implement `Logger` in `src/Common/Logger.php` and `Response` in `src/Common/Response.php`**

For the HTTP reason phrase, a small `const REASON_PHRASES = [200 =>
'OK', 400 => 'Bad Request', 401 => 'Unauthorized', 404 => 'Not Found', 500
=> 'Internal Server Error']` map covering the status codes this app
actually uses is enough — no need for the full IANA list.

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit --filter 'LoggerTest|ResponseTest'`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add examples/global/src/Common/Logger.php examples/global/src/Common/Response.php examples/global/tests/Common
git commit -m "feat(global): logger and response envelope"
```

---

## Task 4: `Common/Router.php` + `Common/HttpException.php`

**Files:**
- Create: `examples/global/src/Common/Router.php`
- Create: `examples/global/src/Common/RouteNotFoundException.php`
- Create: `examples/global/src/Common/HttpException.php`
- Test: `examples/global/tests/Common/RouterTest.php`

**Interfaces:**
- Produces: `Nomba\GlobalExample\Common\HttpException` — `class
  HttpException extends \RuntimeException { public function
  __construct(public readonly int $statusCode, string $message) {
  parent::__construct($message); } }`. Used by every controller (Tasks
  7–9) to signal a client error (400/401/404) the front controller (Task
  10) turns into a JSON error response.
- Produces: `Nomba\GlobalExample\Common\Router` — final class:
  - `public function get(string $path, \Closure $handler): void`
  - `public function post(string $path, \Closure $handler): void`
  - `public function match(string $method, string $path): array{0:
    \Closure, 1: array<string,string>}` — returns the matched handler and
    a map of path-param name to captured value. Throws
    `RouteNotFoundException` (extends `\RuntimeException`) if nothing
    matches.
  - A route path may contain `{name}` segments (e.g.
    `/accounts/{account_id}`); `match()` converts each to a named capture
    group (`[^/]+`) when registered, so lookup is a straightforward
    `preg_match` per registered route of the right method.
- Produces: `Nomba\GlobalExample\Common\RouteNotFoundException` — plain
  marker subclass of `\RuntimeException`.

- [ ] **Step 1: Write the failing test**

```php
public function testMatchesStaticRoute(): void
{
    $router = new Router();
    $router->get('/health', fn () => ['ok' => true]);
    [$handler, $params] = $router->match('GET', '/health');
    $this->assertSame(['ok' => true], $handler());
    $this->assertSame([], $params);
}

public function testMatchesRouteWithPathParam(): void
{
    $router = new Router();
    $router->get('/accounts/{account_id}', fn () => null);
    [, $params] = $router->match('GET', '/accounts/abc-123');
    $this->assertSame(['account_id' => 'abc-123'], $params);
}

public function testThrowsRouteNotFoundForUnknownPath(): void
{
    $router = new Router();
    $router->get('/health', fn () => null);
    $this->expectException(RouteNotFoundException::class);
    $router->match('GET', '/nope');
}

public function testMethodIsPartOfTheMatch(): void
{
    $router = new Router();
    $router->get('/health', fn () => null);
    $this->expectException(RouteNotFoundException::class);
    $router->match('POST', '/health');
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit --filter RouterTest`
Expected: FAIL (class not found)

- [ ] **Step 3: Implement `Router` and `RouteNotFoundException`**

Store routes as `array<string, list<array{pattern: string, names:
list<string>, handler: \Closure}>>` keyed by method. `get`/`post` both
call a private `add(string $method, string $path, \Closure $handler)`
that builds the regex (escape the path, replace each `{name}` with a
named group `(?P<name>[^/]+)`, anchor with `#^...$#`) and appends.
`match()` iterates the method's list in registration order and returns
the first `preg_match` hit, extracting only the string-keyed captures
into `$params`.

- [ ] **Step 4: Implement `HttpException`**

- [ ] **Step 5: Run tests to verify they pass**

Run: `vendor/bin/phpunit --filter RouterTest`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add examples/global/src/Common/Router.php examples/global/src/Common/RouteNotFoundException.php examples/global/src/Common/HttpException.php examples/global/tests/Common/RouterTest.php
git commit -m "feat(global): hand-rolled router and http exception"
```

---

## Task 5: `Database/Connection.php` + schema

**Files:**
- Create: `examples/global/src/Database/Connection.php`
- Create: `examples/global/src/Database/schema.sql`
- Test: `examples/global/tests/Database/ConnectionTest.php`

**Interfaces:**
- Produces: `Nomba\GlobalExample\Database\Connection` — final class, one
  static method `public static function make(string $databasePath): \PDO`
  — opens `new \PDO('sqlite:' . $databasePath)`, sets
  `\PDO::ATTR_ERRMODE` to `\PDO::ERRMODE_EXCEPTION`, runs `PRAGMA
  foreign_keys = ON`, then executes `schema.sql` (read from
  `__DIR__ . '/schema.sql'`) via `->exec()`, and returns the `\PDO`. Safe
  to call on every boot — every statement is `CREATE TABLE IF NOT
  EXISTS`.

- [ ] **Step 1: Write the failing test**

```php
public function testMakeCreatesAllThreeTables(): void
{
    $pdo = Connection::make(':memory:');
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")
        ->fetchAll(\PDO::FETCH_COLUMN);
    $this->assertEqualsCanonicalizing(['inflows', 'payouts', 'webhook_deliveries'], $tables);
}

public function testMakeIsIdempotent(): void
{
    $path = tempnam(sys_get_temp_dir(), 'global-example-test-');
    Connection::make($path);
    Connection::make($path); // must not throw on the second call
    $this->addToAssertionCount(1);
    unlink($path);
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit --filter ConnectionTest`
Expected: FAIL (class not found)

- [ ] **Step 3: Write `schema.sql`**

Port the three `CREATE TABLE IF NOT EXISTS` statements verbatim (field
names, types, defaults, comments) from
`~/Workspace/Tryouts/Python/example-apps/global/src/global_example/database.py`'s
`schema.sql` sibling file: `inflows`, `payouts`, `webhook_deliveries`, as
quoted in this plan's header reference section above.

- [ ] **Step 4: Implement `Connection::make()`**

- [ ] **Step 5: Run tests to verify they pass**

Run: `vendor/bin/phpunit --filter ConnectionTest`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add examples/global/src/Database examples/global/tests/Database
git commit -m "feat(global): sqlite schema and connection"
```

---

## Task 6: `Nomba.php` client factory

**Files:**
- Create: `examples/global/src/NombaClient.php`
- Test: `examples/global/tests/NombaClientTest.php`

**Interfaces:**
- Produces: `Nomba\GlobalExample\NombaClient` — final class, one static
  method `public static function make(Env $env): \Nomba\Nomba` —
  constructs `new \Nomba\Nomba(clientId: $env->nombaClientId,
  clientSecret: $env->nombaClientSecret, accountId:
  $env->nombaAccountId, environment: $env->nombaEnvironment)`.

- [ ] **Step 1: Write the failing test**

```php
public function testMakeBuildsAClientForTheConfiguredEnvironment(): void
{
    $env = Env::fromArray(['NOMBA_ACCOUNT_ID' => 'acc', 'NOMBA_CLIENT_ID' => 'cid', 'NOMBA_CLIENT_SECRET' => 'secret', 'NOMBA_WEBHOOK_SECRET' => 'whsec', 'NOMBA_ENVIRONMENT' => 'sandbox']);
    $client = NombaClient::make($env);
    $this->assertSame('sandbox', $client->environment);
}
```

Note: this test needs `Env::fromArray(array $vars): self` as a
test-friendly constructor alongside `Env::load()` — add it in this task
if Task 2 didn't already need it (it likely will have, for Task 2's own
tests; if so, reuse it here and skip re-adding).

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit --filter NombaClientTest`
Expected: FAIL (class not found)

- [ ] **Step 3: Implement `NombaClient::make()`**

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit --filter NombaClientTest`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add examples/global/src/NombaClient.php examples/global/tests/NombaClientTest.php
git commit -m "feat(global): nomba client factory"
```

---

## Task 7: `Modules/Collections` (controller + service)

**Files:**
- Create: `examples/global/src/Modules/Collections/CollectionsService.php`
- Create: `examples/global/src/Modules/Collections/CollectionsController.php`
- Test: `examples/global/tests/Modules/Collections/CollectionsServiceTest.php`

**Interfaces:**
- Consumes: `\Nomba\Nomba` (via constructor), `\PDO` (via constructor),
  `Nomba\GlobalExample\Common\Logger`,
  `Nomba\GlobalExample\Common\HttpException` (Task 4).
- Produces: `CollectionsService` — final class, constructor
  `__construct(private readonly \Nomba\Nomba $nomba, private readonly
  \PDO $db)`; methods:
  - `listProviders(): ?array` → `$this->nomba->globalCollections->inflowProviders()`
  - `initiateInflow(array $params): ?array` — calls
    `$this->nomba->globalCollections->initiateInflow($params)`
    (`$params` must already include `idempotencyKey`, validated by the
    controller before this is called), then inserts one row into
    `inflows` (`reference` = result's `transactionReference`, `status`,
    `amount`, `currency`, `phone_number`, `topup_vendor`,
    `request_payload` = `json_encode($params)`, `response_payload` =
    `json_encode($result)`), returns `$result`.
  - `getInflowTransaction(string $transactionId): ?array` — calls
    `$this->nomba->globalCollections->getTransaction($transactionId)`,
    then `UPDATE inflows SET status = ?, response_payload = ?, updated_at
    = CURRENT_TIMESTAMP WHERE reference = ?` with the fresh status/body,
    returns the result.
- Produces: `CollectionsController` — final class, constructor
  `__construct(private readonly CollectionsService $service)`; methods
  matching the route table (`listProviders(array $params): array`,
  `initiateInflow(array $params): array` — reads/validates the JSON body
  from `php://input`, throwing `Nomba\GlobalExample\Common\HttpException`
  (see Task 9) with 400 and a field-named message for a missing required
  field (`phoneNumber`, `callbackUrl`, `amount`, `currency`,
  `topupVendor`, `idempotencyKey`), `getInflowTransaction(array $params):
  array` — reads `$params['transaction_id']`).

- [ ] **Step 1: Write the failing test**

```php
public function testInitiateInflowPersistsAndReturnsResult(): void
{
    $pdo = Connection::make(':memory:');
    $nomba = $this->nombaWithQueuedResponse(['transactionReference' => 'ref-1', 'status' => 'PENDING_APPROVAL']);
    $service = new CollectionsService($nomba, $pdo);

    $result = $service->initiateInflow([
        'phoneNumber' => '0800000000', 'callbackUrl' => 'https://example.com/cb',
        'amount' => 100, 'currency' => 'CDF', 'topupVendor' => 'vendor-1', 'idempotencyKey' => 'key-1',
    ]);

    $this->assertSame('ref-1', $result['transactionReference']);
    $row = $pdo->query("SELECT * FROM inflows WHERE reference = 'ref-1'")->fetch(\PDO::FETCH_ASSOC);
    $this->assertSame('PENDING_APPROVAL', $row['status']);
}
```

`nombaWithQueuedResponse` is a small test helper (add it to the test
class, or a shared trait if Task 8's tests need the identical pattern —
decide when writing Task 8): builds a `new \Nomba\Nomba(...)` with
`transport` set to a closure that first answers a token issue (status
200, `{"businessId":"b","access_token":"t","refresh_token":"r","expiresAt":"<future ISO date>"}`),
then answers `{"code":"00","description":"ok","data": <given array>}`
for every subsequent call — copy the shape of `nomba-php-sdk`'s own
`tests/TestCase.php` (`self::ok()`/`self::token()` helpers), since this
app's tests need the exact same scripted-transport pattern.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit --filter CollectionsServiceTest`
Expected: FAIL (classes not found)

- [ ] **Step 3: Implement `CollectionsService`**

- [ ] **Step 4: Implement `CollectionsController`**

- [ ] **Step 5: Run test to verify it passes**

Run: `vendor/bin/phpunit --filter CollectionsServiceTest`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add examples/global/src/Modules/Collections examples/global/tests/Modules/Collections
git commit -m "feat(global): global collections module"
```

---

## Task 8: `Modules/Payout` (controller + service)

**Files:**
- Create: `examples/global/src/Modules/Payout/PayoutService.php`
- Create: `examples/global/src/Modules/Payout/PayoutController.php`
- Test: `examples/global/tests/Modules/Payout/PayoutServiceTest.php`

**Interfaces:**
- Consumes: `Nomba\GlobalExample\Common\HttpException` (Task 4).
- Produces: `PayoutService` — final class, constructor
  `__construct(private readonly \Nomba\Nomba $nomba, private readonly
  \PDO $db, private readonly Logger $logger)`; methods mapping 1:1 onto
  `\Nomba\GlobalPayout\V1\GlobalPayout`'s public methods:
  `listAccounts()`, `getAccount(string $accountId)`,
  `listSandboxAccounts()`, `getSandboxAccount(string $accountId)`,
  `exchangeRates(array $params)`, `convert(array $params)`,
  `institutionProviders(array $params)`, `paymentMethods(array $params)`,
  all thin pass-throughs to the matching `$this->nomba->globalPayout->*`
  call (no persistence — matches the Python precedent, which doesn't
  persist these either). Two methods carry the pending/failed handling:
  - `authorizeTransfer(array $params, string $idempotencyKey): array` —
    calls `$this->nomba->globalPayout->authorizeTransfer($params,
    $idempotencyKey)` inside a try/catch:
    - success → upsert `payouts` row (`reference` = `$idempotencyKey`,
      `type` = `'transfer'`, `transaction_id` = `$result['wtTransactionId']
      ?? null`, `status` = `$result['status'] ?? 'COMPLETED'`,
      `response_payload` = `json_encode($result)`, amount/currencies from
      `$params`) via `INSERT ... ON CONFLICT(reference) DO UPDATE SET
      ...` (SQLite upsert syntax), return `$result`.
    - catch `\Nomba\UnconfirmedOutcomeException $e` → upsert the same row
      with `status = 'PENDING'`, `transaction_id` = `$e->data['wtTransactionId']
      ?? null`, `response_payload` = `json_encode($e->data)`, log via
      `$this->logger->log(...)`, return `$e->data` (not re-thrown — a
      pending outcome is still a 200 to the caller, carrying the pending
      status in the body, matching Python's `on_pending_hook` returning
      data rather than raising).
    - catch `\Nomba\NombaException $e` → upsert with `status = 'FAILED'`,
      `response_payload` = `json_encode(['code' => $e->nombaCode,
      'message' => $e->description])`, log via
      `$this->logger->warn(...)`, then re-throw (a definite rejection is
      a real error — becomes a 4xx via the front controller's exception
      handling in Task 10).
  - `authorizeExchange(array $params, string $idempotencyKey): array` —
    identical shape, `type = 'exchange'`.
  - `getPayoutTransaction(string $transactionId): ?array` — calls
    `getTransaction`, then updates the matching `payouts` row by
    `transaction_id` (fallback: by `reference` when the SDK result
    carries an `idempotencyKey` and no existing row matches
    `transaction_id` yet — mirrors the Python service's two-path
    `UPDATE`).
- Produces: `PayoutController` — final class wrapping each service call;
  `authorizeTransfer`/`authorizeExchange` read+validate the JSON body
  (required: `amount`, `sourceCurrency`, `destinationCurrency`,
  `idempotencyKey`, plus the transfer-only `receiverName`,
  `sourceCountryIsoCode`, `destinationCountryIsoCode`, `paymentMethod`,
  `accountType`; the exchange-only `senderName`, `receiverName`), raising
  `HttpException(400, "$field is required")` for the first missing one.

- [ ] **Step 1: Write the failing tests**

```php
public function testAuthorizeTransferPersistsCompletedOnSuccess(): void
{
    $pdo = Connection::make(':memory:');
    $nomba = $this->nombaWithQueuedResponse(['wtTransactionId' => 'wt-1', 'status' => 'COMPLETED']);
    $service = new PayoutService($nomba, $pdo, new Logger('Test'));

    $result = $service->authorizeTransfer(['amount' => 10, 'sourceCurrency' => 'USD', 'destinationCurrency' => 'NGN', /* ...other required fields... */], 'idem-1');

    $this->assertSame('COMPLETED', $result['status']);
    $row = $pdo->query("SELECT * FROM payouts WHERE reference = 'idem-1'")->fetch(\PDO::FETCH_ASSOC);
    $this->assertSame('wt-1', $row['transaction_id']);
}

public function testAuthorizeTransferPersistsPendingWithoutThrowing(): void
{
    $pdo = Connection::make(':memory:');
    $nomba = $this->nombaWithQueuedPendingResponse(['status' => 'PROCESSING'], pendingCode: '201');
    $service = new PayoutService($nomba, $pdo, new Logger('Test'));

    $result = $service->authorizeTransfer([/* ... */], 'idem-2');

    $this->assertSame('PROCESSING', $result['status']);
    $row = $pdo->query("SELECT * FROM payouts WHERE reference = 'idem-2'")->fetch(\PDO::FETCH_ASSOC);
    $this->assertSame('PENDING', $row['status']);
}

public function testAuthorizeTransferPersistsFailedAndRethrows(): void
{
    $pdo = Connection::make(':memory:');
    $nomba = $this->nombaWithQueuedErrorResponse(status: 400, code: '01', description: 'Insufficient balance');
    $service = new PayoutService($nomba, $pdo, new Logger('Test'));

    $this->expectException(\Nomba\NombaException::class);
    try {
        $service->authorizeTransfer([/* ... */], 'idem-3');
    } finally {
        $row = $pdo->query("SELECT * FROM payouts WHERE reference = 'idem-3'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('FAILED', $row['status']);
    }
}
```

Note: whether `\Nomba\GlobalPayout\V1\GlobalPayout::authorizeTransfer`
needs its `$params` fully populated with every required field for the
*transport stub* to answer (as opposed to the real API validating them)
depends on whether the SDK validates params client-side before sending —
check `GlobalPayout.php`/`Util.php` once more while implementing; if the
SDK does no client-side validation (it appears not to, based on the
method bodies read during design), a minimal params array is enough for
these tests.

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit --filter PayoutServiceTest`
Expected: FAIL (classes not found)

- [ ] **Step 3: Implement `PayoutService`**

- [ ] **Step 4: Implement `PayoutController`**

- [ ] **Step 5: Run tests to verify they pass**

Run: `vendor/bin/phpunit --filter PayoutServiceTest`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add examples/global/src/Modules/Payout examples/global/tests/Modules/Payout
git commit -m "feat(global): global payout module with pending/failed persistence"
```

---

## Task 9: `Modules/Webhooks` (controller + service)

**Files:**
- Create: `examples/global/src/Modules/Webhooks/WebhooksService.php`
- Create: `examples/global/src/Modules/Webhooks/WebhooksController.php`
- Test: `examples/global/tests/Modules/Webhooks/WebhooksServiceTest.php`
- Test: `examples/global/tests/Modules/Webhooks/WebhooksControllerTest.php`

**Interfaces:**
- Consumes: `CollectionsService::getInflowTransaction()` (Task 7),
  `\Nomba\Webhook::verify()` (SDK).
- Produces: `WebhooksService` — final class, constructor
  `__construct(private readonly \PDO $db, private readonly
  CollectionsService $collectionsService, private readonly Logger
  $logger)`; methods:
  - `logDelivery(?array $event, string $rawBody, bool $signatureValid):
    int` — inserts one `webhook_deliveries` row (`event_type` =
    `$event['event_type'] ?? null`, `transaction_id` =
    `$event['data']['transaction']['transactionId'] ?? null`,
    `signature_valid`, `payload` = `$rawBody`, `status` = `$signatureValid
    ? 'received' : 'rejected'`), returns the new row's id
    (`$this->db->lastInsertId()` cast to int).
  - `markDeliveryProcessed(int $id): void`, `markDeliveryFailed(int $id,
    string $error): void` — matching `UPDATE` statements.
  - `handleWebhookEvent(array $event): void` — switches on
    `$event['event_type']`: `'payout_success'` → log + `UPDATE payouts
    SET status = 'COMPLETED', response_payload = ?, updated_at =
    CURRENT_TIMESTAMP WHERE transaction_id = ?`; `'payout_refund'` →
    same with `status = 'REFUNDED'`; default → log "unhandled
    event_type".
  - `handleCollectionCallback(string $rawBody): void` — `json_decode`s
    the body (catches a decode failure, logs a warning, returns — never
    throws, matching the Python precedent); reads `transactionReference`
    or `transactionId`; if present, calls
    `$this->collectionsService->getInflowTransaction($reference)`
    (ignores the result — the point is the side-effecting status
    refresh); if absent, logs and returns.
- Produces: `WebhooksController` — final class, constructor
  `__construct(private readonly WebhooksService $service, private
  readonly string $webhookSecret, private readonly Logger $logger)`;
  methods:
  - `handleNombaWebhook(): array` — reads `nomba-signature`/`nomba-timestamp`
    headers (`getallheaders()`, case-insensitively — PHP's own
    `getallheaders()` normalizes case, confirm during implementation) and
    the raw body (`file_get_contents('php://input')`); logs the raw
    payload; calls `\Nomba\Webhook::verify($rawBody, $signature,
    $timestamp, $this->webhookSecret)`; `json_decode`s the body only if
    valid; calls `logDelivery`; if invalid, throws `HttpException(401,
    'Invalid webhook signature')`; otherwise calls `handleWebhookEvent`
    inside try/catch, marking the delivery processed or failed
    accordingly (re-throwing on failure); returns `['received' => true]`.
  - `handleCollectionCallback(): array` — same raw-body read, no
    signature check (per the Python precedent/comment — the SDK defines
    no signature scheme for this callback), `logDelivery(null, $rawBody,
    false)`, then `handleCollectionCallback` inside the same
    try/catch/mark-processed-or-failed shape; returns `['received' =>
    true]`.

- [ ] **Step 1: Write the failing tests**

```php
// WebhooksServiceTest
public function testHandleWebhookEventUpdatesMatchingPayoutToCompleted(): void
{
    $pdo = Connection::make(':memory:');
    $pdo->exec("INSERT INTO payouts (reference, transaction_id, type, status) VALUES ('ref-1', 'wt-1', 'transfer', 'PENDING')");
    $service = new WebhooksService($pdo, $this->collectionsServiceStub(), new Logger('Test'));

    $service->handleWebhookEvent(['event_type' => 'payout_success', 'data' => ['transaction' => ['transactionId' => 'wt-1']]]);

    $row = $pdo->query("SELECT status FROM payouts WHERE transaction_id = 'wt-1'")->fetch(\PDO::FETCH_ASSOC);
    $this->assertSame('COMPLETED', $row['status']);
}

// WebhooksControllerTest — exercises the Review Focus item directly
public function testHandleNombaWebhookRejectsInvalidSignature(): void
{
    $controller = $this->controllerWithHeaders(['nomba-signature' => 'wrong', 'nomba-timestamp' => '123'], rawBody: '{}');
    $this->expectException(HttpException::class);
    try {
        $controller->handleNombaWebhook();
    } catch (HttpException $e) {
        $this->assertSame(401, $e->statusCode);
        throw $e;
    }
}
```

(`controllerWithHeaders`/reading `php://input` in a controller makes
direct unit testing of header/body reads awkward — **decide**: extract
header/body reading into two tiny injectable callables on the
controller's constructor, e.g. `private \Closure $readHeaders = null`
defaulting to `getallheaders(...)` and `private \Closure $readRawBody =
null` defaulting to `fn() => file_get_contents('php://input')`, so tests
can inject fakes. Apply the same pattern to any other controller that
reads super-globals, for consistency.)

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit --filter 'WebhooksServiceTest|WebhooksControllerTest'`
Expected: FAIL (classes not found)

- [ ] **Step 3: Implement `WebhooksService`**

- [ ] **Step 4: Implement `WebhooksController`**

- [ ] **Step 5: Run tests to verify they pass**

Run: `vendor/bin/phpunit --filter 'WebhooksServiceTest|WebhooksControllerTest'`
Expected: PASS

- [ ] **Step 6: Commit**

```bash
git add examples/global/src/Modules/Webhooks examples/global/tests/Modules/Webhooks
git commit -m "feat(global): webhook handling for payout settlement and collection callbacks"
```

---

## Task 10: `public/index.php` front controller

**Files:**
- Create: `examples/global/public/index.php`

**Interfaces:**
- Consumes: every class from Tasks 2–9 (`Env`, `NombaClient`, `Connection`,
  `Router`, `Response`, `RouteNotFoundException`, `HttpException`, and the
  three modules' controllers).
- Produces: a runnable entry point; no other task depends on this one.

- [ ] **Step 1: Write the route table and bootstrap in `public/index.php`**

Require `../vendor/autoload.php`; `Env::load()`; `Connection::make($env->databasePath)`;
`NombaClient::make($env)`; construct the three services and controllers;
build a `Router`, registering (mirroring the Python `_ROUTES` list
verbatim, with a `/v1` prefix and a `GET /health` outside it):

```
GET  /v1/global-collections/providers
POST /v1/global-collections/inflows
GET  /v1/global-collections/transactions/{transaction_id}
GET  /v1/global-payout/accounts
GET  /v1/global-payout/accounts/{account_id}
GET  /v1/global-payout/sandbox/accounts
GET  /v1/global-payout/sandbox/accounts/{account_id}
GET  /v1/global-payout/exchange-rates
POST /v1/global-payout/convert
GET  /v1/global-payout/institution-providers
GET  /v1/global-payout/payment-methods
POST /v1/global-payout/transfer
POST /v1/global-payout/exchange
GET  /v1/global-payout/transactions/{transaction_id}
POST /v1/webhooks/nomba
POST /v1/webhooks/global-collections
GET  /health
```

Then: match the incoming `$_SERVER['REQUEST_METHOD']`/path (strip query
string), call the handler inside one try/catch cascade —
`HttpException` → `Response::error($e->statusCode, $e->getMessage())`;
`RouteNotFoundException` → `Response::error(404, 'Not Found')`;
`\Nomba\UnconfirmedOutcomeException` → this should not reach here (Task
8 catches and returns data instead), but if it ever does, treat as a 200
with the pending data, not an error; `\Nomba\NombaException` →
`Response::error($e->status, $e->description)`; any other `\Throwable` →
log via a top-level `Logger('ExceptionHandler')` and
`Response::error(500, $e->getMessage())`. Log every request (method,
path, status, duration) via a `Logger('HTTP')` after the response is
computed, mirroring the Node/Python request logger middleware. Finish
with `http_response_code($status)` + `header('Content-Type:
application/json')` + `echo json_encode($body)`.

- [ ] **Step 2: Manual smoke test**

Run: `cp .env.example .env` (fill in real sandbox credentials), `composer
start` (or `php -S 0.0.0.0:43905 -t public public/index.php` from
`examples/global`), then `curl http://localhost:43905/health` → expect
`{"status":"ok"}` or equivalent; `curl
http://localhost:43905/v1/global-collections/providers` with
`NOMBA_*` sandbox credentials configured → expect a 200 with the
provider list; `curl -X POST .../v1/webhooks/nomba -d '{}'` with no
signature header → expect a 401 JSON error body.

- [ ] **Step 3: Commit**

```bash
git add examples/global/public
git commit -m "feat(global): front controller wiring all routes"
```

---

## Task 11: App README + CI wiring

**Files:**
- Create: `examples/global/README.md`
- Create: `examples/global/.gitignore` (if different from the repo-root one — likely just `vendor/`, `.env`, `*.db`, `.phpunit.result.cache`)
- Modify: `README.md:<examples table>` (repo root — mark `global` as available, leave `webhooks`/`bills`/`payments` as "coming soon" or remove those rows until their own plans land — **decide**: list all four with a short note that only `global` is implemented yet, so the repo's intended shape is visible from the start)
- Modify: `.github/workflows/ci.yml` (already scoped to `global` from Task 1 — confirm it passes)

- [ ] **Step 1: Write `examples/global/README.md`**

Mirror `~/Workspace/Tryouts/Python/example-apps/global/README.md`'s
structure: banner, intro paragraph, "same app structure as ../webhooks,
../bills, ../payments" note (adjusted: those don't exist in this repo
yet, so phrase it as "the same structure every app in this repo
follows"), module tree diagram, Requirements, Setup (env var table),
Running, API reference (route table with example `curl`), Database
section (table list), Troubleshooting.

- [ ] **Step 2: Update root `README.md`'s examples table**

- [ ] **Step 3: Run the full test suite and lint one more time**

Run: `cd examples/global && composer install && vendor/bin/phpunit && vendor/bin/phpstan analyse`
Expected: all green

- [ ] **Step 4: Push and open CI**

```bash
git add examples/global/README.md examples/global/.gitignore README.md
git commit -m "docs(global): app readme and root readme update"
```

Confirm `.github/workflows/ci.yml`'s matrix job passes once pushed (this
step requires the GitHub repo to exist — see the design doc's deferred
"create `NombaOSS/php-sdk-examples`" decision; if it doesn't exist yet,
this step is a local dry run of the same commands CI would run, and the
actual CI confirmation happens once the repo is created and pushed).

---

## Follow-up (not in this plan)

Once `global` is reviewed and merged, `webhooks`, `bills`, and `payments`
each get their own short follow-up plan that copies `Common/`,
`Database/Connection.php` (new per-app `schema.sql`), `Config/Env.php`,
and `NombaClient.php` verbatim from this app, and implements only their
own domain modules — per the design doc's decided build order.
