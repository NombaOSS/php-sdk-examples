# PHP SDK example apps — design

## Intent and why

`nomba-node-sdk` and `nomba-php-sdk` already have example-app repos,
checked out locally at `~/Workspace/Tryouts/Node/example-apps`
(`origin` = `NombaOSS/node-sdk-examples`, branch `main`, all four apps
merged and live) and `~/Workspace/Tryouts/Python/example-apps`
(`origin` = `NombaOSS/python-sdk-examples`, one unmerged branch per app:
`examples/webhooks`, `examples/bills`, `examples/payments`,
`examples/global`, plus `main` with just the repo scaffold — mid-flight).
Node is the authoritative convention source where the two disagree, since
it's the only one fully merged; Python's per-app branches confirm the same
conventions but shouldn't override Node's if a conflict ever comes up. The
PHP SDK has no example-app repo yet. This repo (currently local-only at
`~/Workspace/example-apps`, meant to become `NombaOSS/php-sdk-examples`)
fills that gap, so PHP integrators get the same runnable, copy-from
reference apps Node and Python users already have. A builder planning from
this doc should read those two checkouts directly rather than reconstruct
conventions from the SDK's method signatures alone.

## Goals

- Four standalone example apps — `webhooks`, `bills`, `payments`, `global`
  — matching the Node/Python repos' scope and domain split exactly, so a
  developer who knows one language's examples can find their way around
  another's immediately.
- Each app clones, `composer install`s, and runs with zero setup beyond
  copying `.env.example` to `.env` and filling in sandbox credentials.
- Same shared conventions across all four apps: router → service layering,
  env validation, a small logger, SQLite persistence via PDO, and one
  `handleWebhook` pattern (using the SDK's `Nomba\Webhook::verify`) reused
  wherever an app needs it.
- CI (GitHub Actions) installs each app and runs lint/static-analysis/tests
  on every push, matching the Node/Python repos' CI shape.

## Non-goals

- Not a framework showcase. No Slim, Laravel, Symfony — see Approaches.
- Not a production template (no auth, no rate limiting, no queueing). It
  demonstrates the SDK, not how to run a PHP service in production.
- Not porting Node's `drizzle-orm` migration tooling — plain SQL schema
  files applied by a tiny migration runner is enough.

## Anti-goals

- A PHP reviewer should never look at this and think "this needed a
  framework" — that would mean the hand-rolled router leaked complexity
  instead of hiding it.
- No app should diverge from the shared conventions for no domain reason
  (mirrors the Node README's explicit promise: "once you've read one, the
  others are immediately familiar").

## Constraints

- PHP 8.1+ (matches `nomba-php-sdk`'s own `composer.json` floor).
- `ext-curl`, `ext-json`, `ext-pdo_sqlite` — no other runtime extensions.
- Composer-only, no global installs beyond PHP itself and Composer.
- Sandbox credentials only in `.env`; `.env` never committed; CI has no
  real credentials (matches both sibling repos verbatim).

## Approaches considered

1. **Slim Framework** (PSR-7 micro-framework). Closest spirit-match to
   Express. Adds a real dependency and PSR-7/PSR-15 ceremony (request/response
   objects, middleware pipeline) that the Node example doesn't actually need
   either — Express's own routing is comparably thin.
2. **Plain PHP, no framework** — built-in `php -S` dev server with a
   front-controller script and a tiny hand-rolled router (method + path →
   handler). PDO SQLite directly, no query builder. Zero dependencies
   beyond what the SDK already requires.
3. **Laravel** — rejected outright: far too much ceremony and magic for a
   handful of routes per app; would make the examples about Laravel
   instead of about the SDK.

**Decided: plain PHP (2)**, per the user's explicit choice. Matches the
SDK's own "no runtime dependencies beyond ext-curl and ext-json" ethos, and
keeps "clone and run" friction at zero — nothing to `composer require`
except the SDK itself and dev-time tooling (PHPUnit, PHPStan).

## Decided shape

**Repo layout** (mirrors `node-sdk-examples`):

```
php-sdk-examples/
├── README.md, LICENSE, CODEOWNERS, assets/banner.svg
├── .github/workflows/ci.yml
└── examples/
    ├── webhooks/
    ├── bills/
    ├── payments/
    └── global/
```

**Per-app layout** (e.g. `examples/payments/`):

```
payments/
├── composer.json, composer.lock
├── .env.example
├── README.md
├── public/index.php        # front controller, php -S entrypoint
├── src/
│   ├── Config/Env.php       # reads/validates env vars, typed getters
│   ├── Common/
│   │   ├── Logger.php               # timestamped, leveled, prefixed-by-module
│   │   ├── Router.php               # method+path → handler, path params
│   │   ├── Response.php             # JSON success/error envelope helpers
│   │   └── RequestLogger.php        # access log middleware-equivalent
│   ├── Database/
│   │   ├── Connection.php           # opens PDO sqlite, runs pending migrations
│   │   └── migrations/*.sql
│   ├── Nomba.php             # builds the shared Nomba client from Env
│   └── Modules/
│       ├── VirtualAccounts/{Controller,Service}.php
│       ├── Checkout/{Controller,Service}.php
│       ├── DirectDebits/{Controller,Service}.php
│       ├── PaymentMethods/{Controller,Service}.php
│       └── Webhooks/{Controller,Service}.php
└── tests/
```

- **Routing**: `Router.php` is a ~40-line dispatcher (method+path pattern →
  closure/handler), registered in `public/index.php`; no attributes, no
  reflection magic — same spirit as `app.setup.ts`'s explicit route table.
- **Webhooks**: controller reads `nomba-signature`/`nomba-timestamp`
  headers and the raw body, calls `Nomba\Webhook::verify(...)`, logs the
  delivery row (valid or not) to a `webhook_deliveries` table first, then
  dispatches to the service's event-type switch — same order of operations
  as Node's `webhook.controller.ts`/`webhook.service.ts`.
- **Persistence**: PDO SQLite, schema as plain `.sql` files under
  `Database/migrations/`, applied in filename order by `Connection.php` on
  boot (no Doctrine/migration framework — matches "plain PHP").
- **Env validation**: `Config/Env.php` reads `$_ENV`/`getenv()`, throws a
  clear `RuntimeException` listing every missing/invalid var at once
  (Node/Python both fail fast with a full list, not one-at-a-time).
- **Domain split**: identical to Node/Python —
  - `webhooks`: bank transfers (lookup → initiate → requery) + webhook handling
  - `bills`: electricity/cable/betting/airtime/data billers (lookup → pay →
    requery), cross-biller subscription-history lookup, webhook handling
  - `payments`: virtual accounts, checkout, direct debit mandates, saved
    cards, webhook handling
  - `global`: Global Collections + Global Payout, webhook handling applied
    to payout settlement
- **CI**: one `ci.yml`, matrix on PHP 8.1–8.3 (mirrors Node's 22/24,
  Python's 3.12/3.13/3.14 multi-version matrix), per app: `composer
  install`, `composer run lint` (PHPStan) and `composer run test`
  (PHPUnit) if the app defines them.
- **Docs**: top-level README table of the four apps (verbatim pattern from
  Node's README), each app's own README with setup/API
  reference/troubleshooting; `examples/webhooks/docs/walkthrough.md`
  ported from Node's, adapted to the PHP file layout.

## What's left to the builder

- Exact PHPStan level and PHPUnit version pin (use the same ones
  `nomba-php-sdk` itself already uses: PHPStan ^2.1, PHPUnit ^10.5||^11.0).
- Exact `.sql` migration contents per app (table shapes mirror Node's
  `schema.ts` per app — e.g. `checkout_orders`, `webhook_deliveries` — but
  as plain SQL `CREATE TABLE`).
- Whether to `git init` this directory now and create the GitHub repo
  (`NombaOSS/php-sdk-examples` doesn't exist yet — confirmed via API), or
  defer that to a separate step after scaffolding. Default: init git
  locally now, defer the GitHub repo creation/push to an explicit
  human-approved step.
- Build order: `global` first (smallest, two modules, no SQLite writes
  beyond the shared `webhook_deliveries` pattern) to validate the shared
  plumbing, then `webhooks`, `bills`, `payments` in roughly ascending
  complexity — or all four in parallel once the shared `Common/`+`Database/`
  code is settled in one app and copied.
