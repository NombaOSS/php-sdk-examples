# Nomba PHP SDK examples

Example server-side PHP apps that show how to integrate with [Nomba](https://nomba.com) using the official [Nomba PHP SDK](https://github.com/NombaOSS/nomba-php-sdk) (`nomba/nomba-php-sdk` on Packagist).

This repository holds **examples only**. The SDK itself lives at [NombaOSS/nomba-php-sdk](https://github.com/NombaOSS/nomba-php-sdk); report SDK bugs there.

## Layout

Each example is a self-contained app in its own top-level folder, with:

- a `composer.json` and a committed `composer.lock` ([Composer](https://getcomposer.org));
- a `README.md` explaining what it demonstrates and how to run it;
- a `.env.example` listing the variables it needs, with no real values.

CI installs each example with `composer install --no-scripts` on PHP 8.3, 8.4 and 8.5, runs `composer audit`, then runs its `lint`, `analyse` and `test` Composer scripts if it defines them.

## Examples

- [`global`](global) — Global Collections (DRC mobile-money inflows) and Global Payout (multi-currency wallets, FX rates, cross-border transfer/exchange), plus webhook handling applied to payout settlement.

## Credentials

Examples read Nomba credentials from environment variables. Use **sandbox** credentials from the Nomba dashboard, and never commit a `.env` file, real keys or account IDs. CI never has access to Nomba credentials.

## Contributing

See the [NombaOSS contributing guide](https://github.com/NombaOSS/.github/blob/main/CONTRIBUTING.md) and [security policy](https://github.com/NombaOSS/.github/blob/main/SECURITY.md). Pull requests need a passing CI run and a review from [@NombaOSS/maintainers](CODEOWNERS).

## License

[MIT](LICENSE)
