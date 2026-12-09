<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Config;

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
        public readonly int $port,
        public readonly string $nombaAccountId,
        public readonly string $nombaClientId,
        public readonly string $nombaClientSecret,
        public readonly string $nombaEnvironment,
        public readonly string $nombaWebhookSecret,
        public readonly string $databasePath,
    ) {
    }

    public static function load(): self
    {
        self::loadDotEnv(getcwd() . '/.env');

        $invalid = [];
        foreach (self::REQUIRED as $key) {
            if ((self::get($key) ?? '') === '') {
                $invalid[] = $key;
            }
        }

        $environment = self::get('NOMBA_ENVIRONMENT') ?? '';
        if ($environment === '') {
            $environment = 'sandbox';
        } elseif (!in_array($environment, self::ENVIRONMENTS, true)) {
            $invalid[] = 'NOMBA_ENVIRONMENT';
        }

        if ($invalid !== []) {
            throw new \RuntimeException('Missing or invalid environment variables: ' . implode(', ', $invalid));
        }

        return new self(
            port: (int) (self::get('PORT') ?: '43905'),
            nombaAccountId: self::get('NOMBA_ACCOUNT_ID') ?? '',
            nombaClientId: self::get('NOMBA_CLIENT_ID') ?? '',
            nombaClientSecret: self::get('NOMBA_CLIENT_SECRET') ?? '',
            nombaEnvironment: $environment,
            nombaWebhookSecret: self::get('NOMBA_WEBHOOK_SECRET') ?? '',
            databasePath: self::get('DATABASE_PATH') ?: './global_example.db',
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
