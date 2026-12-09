<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Config;

final class Env
{
    private const REQUIRED = [
        'NOMBA_ACCOUNT_ID',
        'NOMBA_CLIENT_ID',
        'NOMBA_CLIENT_SECRET',
        'NOMBA_WEBHOOK_SECRET',
    ];

    private const ENVIRONMENTS = ['sandbox', 'production'];

    private function __construct(
        public readonly string $nombaAccountId,
        public readonly string $nombaClientId,
        public readonly string $nombaClientSecret,
        public readonly string $nombaEnvironment,
        public readonly string $nombaWebhookSecret,
        public readonly string $databasePath,
    ) {
    }

    /**
     * $dotEnvPath defaults to the project's own .env (resolved from this file's location, not
     * getcwd() -- under `php -S ... -t public`, the working directory is `public/`, so a
     * cwd-relative path would never find it). Override only in tests.
     */
    public static function load(?string $dotEnvPath = null): self
    {
        self::loadDotEnv($dotEnvPath ?? dirname(__DIR__, 2) . '/.env');

        return self::fromSource(static fn (string $key): ?string => self::get($key));
    }

    /** Same validation as load(), but reads from the given vars instead of the real environment. */
    public static function fromArray(array $vars): self
    {
        return self::fromSource(static fn (string $key): ?string => isset($vars[$key]) ? (string) $vars[$key] : null);
    }

    /** @param \Closure(string): ?string $get */
    private static function fromSource(\Closure $get): self
    {
        $invalid = [];
        foreach (self::REQUIRED as $key) {
            if (($get($key) ?? '') === '') {
                $invalid[] = $key;
            }
        }

        $environment = $get('NOMBA_ENVIRONMENT') ?? '';
        if ($environment === '') {
            $environment = 'sandbox';
        } elseif (!in_array($environment, self::ENVIRONMENTS, true)) {
            $invalid[] = 'NOMBA_ENVIRONMENT';
        }

        if ($invalid !== []) {
            throw new \RuntimeException('Missing or invalid environment variables: ' . implode(', ', $invalid));
        }

        return new self(
            nombaAccountId: $get('NOMBA_ACCOUNT_ID') ?? '',
            nombaClientId: $get('NOMBA_CLIENT_ID') ?? '',
            nombaClientSecret: $get('NOMBA_CLIENT_SECRET') ?? '',
            nombaEnvironment: $environment,
            nombaWebhookSecret: $get('NOMBA_WEBHOOK_SECRET') ?? '',
            databasePath: $get('DATABASE_PATH') ?: './bills_example.db',
        );
    }

    private static function get(string $key): ?string
    {
        $value = getenv($key);

        return $value === false ? null : $value;
    }

    /** Fills vars missing from the real environment; never overwrites one that is set. */
    private static function loadDotEnv(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ($key === '' || self::get($key) !== null) {
                continue;
            }

            putenv("$key=$value");
            $_ENV[$key] = $value;
        }
    }
}
