![example-apps](assets/banner.svg)

# Nomba PHP SDK examples

Small, self-contained PHP servers demonstrating the
[`nomba/nomba-php-sdk`](https://packagist.org/packages/nomba/nomba-php-sdk)
Composer package. Each example under `examples/` is its own standalone app —
own `composer.json`, own dependencies, own `.env`, own local SQLite database —
built from the same structure (controller → service layers, validated env
config, a shared logger, `verifyWebhook`-based webhook handling, and PDO +
SQLite persistence) so that once you've read one, the others are immediately
familiar.

This repository holds **examples only**. The SDK itself lives at
[NombaOSS/nomba-php-sdk](https://github.com/NombaOSS/nomba-php-sdk);
report SDK bugs there.

## Examples

| Example | What it covers |
| --- | --- |
| [`examples/webhooks`](examples/webhooks) | Bank transfers (lookup → initiate → requery) and verifying/handling the webhooks Nomba sends back about them |
| [`examples/bills`](examples/bills) | Electricity, cable TV, betting, airtime and data billers (lookup → pay → requery), a cross-biller customer subscription-history lookup, and the same webhook handling applied to bill payments |
| [`examples/payments`](examples/payments) | Virtual accounts, hosted checkout, direct debit mandates, and saved-card payment methods, plus the same webhook handling applied to payments and checkout |
| [`examples/global`](examples/global) | Global Collections (DRC mobile-money inflows) and Global Payout (multi-currency wallets, FX rates, cross-border transfer/exchange), plus the same webhook handling applied to payout settlement |

Each example has its own README with full setup, API reference and
troubleshooting; `examples/webhooks` additionally has a
[`docs/walkthrough.md`](examples/webhooks/docs/walkthrough.md) with a
file-by-file explanation of the shared structure and a full request trace
through every layer — worth reading first regardless of which example you're
actually working from, since both follow it.

Each example folder has: a `composer.json` with a committed `composer.lock`,
a `README.md` explaining what it demonstrates and how to run it, and a
`.env.example` listing the variables it needs with no real values. CI installs
and tests each example as it's added; currently that's `examples/global` and
`examples/webhooks`, each on PHP 8.1, 8.2 and 8.3, running its `lint` (PHPStan)
and `test` (PHPUnit) scripts.

## Running an example

```bash
cd examples/global     # or examples/webhooks, examples/bills, examples/payments
composer install
cp .env.example .env   # fill in your Nomba sandbox credentials
composer start         # serves the app on http://localhost:8000
```

Requires **PHP 8.1+** with the `curl`, `json` and `pdo_sqlite` extensions.

## Adding another example

Copy an existing example's structure rather than starting from scratch: the
entry point → config/env loading → shared `common/` (logger, response
envelopes, request validation, outcome hooks) → `modules/<domain>/`
(controller + service) and `modules/webhooks/` if the new example also needs
webhook handling. The domain-agnostic files under `common/` and the SDK client
wrapper can be copied verbatim; only the domain module and the route table
actually change.

Only the database schema is domain-specific, since its tables mirror the new
example's own resources. Commit the schema alongside the example so a fresh
checkout runs without extra steps.

## Credentials

Examples read Nomba credentials from environment variables. Use **sandbox**
credentials from the Nomba dashboard, and never commit a `.env` file, real
keys or account IDs. CI never has access to Nomba credentials.

## Contributing

See the [NombaOSS contributing guide](https://github.com/NombaOSS/.github/blob/main/CONTRIBUTING.md)
and [security policy](https://github.com/NombaOSS/.github/blob/main/SECURITY.md).
Pull requests need a passing CI run and a review from
[@NombaOSS/maintainers](CODEOWNERS).

## License

[MIT](LICENSE)
