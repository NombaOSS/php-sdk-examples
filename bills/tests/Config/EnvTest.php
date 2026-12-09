<?php

declare(strict_types=1);

namespace Nomba\BillsExample\Tests\Config;

use Nomba\BillsExample\Config\Env;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    private const VARS = [
        'NOMBA_ACCOUNT_ID',
        'NOMBA_CLIENT_ID',
        'NOMBA_CLIENT_SECRET',
        'NOMBA_WEBHOOK_SECRET',
        'NOMBA_ENVIRONMENT',
        'DATABASE_PATH',
    ];

    private string $originalCwd;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->clearVars();
        $this->originalCwd = getcwd();
        $this->tempDir = sys_get_temp_dir() . '/env-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir);
        chdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        if (is_file($this->tempDir . '/.env')) {
            unlink($this->tempDir . '/.env');
        }
        rmdir($this->tempDir);
        $this->clearVars();
    }

    public function testLoadThrowsWithAllMissingVarsNamed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/NOMBA_ACCOUNT_ID.*NOMBA_CLIENT_ID.*NOMBA_CLIENT_SECRET.*NOMBA_WEBHOOK_SECRET/s');
        Env::load();
    }

    public function testLoadReturnsPopulatedEnvWithDefaults(): void
    {
        putenv('NOMBA_ACCOUNT_ID=acc');
        putenv('NOMBA_CLIENT_ID=cid');
        putenv('NOMBA_CLIENT_SECRET=secret');
        putenv('NOMBA_WEBHOOK_SECRET=whsec');
        $env = Env::load();
        $this->assertSame('sandbox', $env->nombaEnvironment);
        $this->assertSame('./bills_example.db', $env->databasePath);
    }

    public function testLoadRejectsInvalidNombaEnvironment(): void
    {
        putenv('NOMBA_ACCOUNT_ID=acc');
        putenv('NOMBA_CLIENT_ID=cid');
        putenv('NOMBA_CLIENT_SECRET=secret');
        putenv('NOMBA_WEBHOOK_SECRET=whsec');
        putenv('NOMBA_ENVIRONMENT=staging');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('NOMBA_ENVIRONMENT');
        Env::load();
    }

    public function testLoadFallsBackToDotEnvFileForMissingVars(): void
    {
        file_put_contents($this->tempDir . '/.env', implode("\n", [
            '# comment line',
            '',
            'NOMBA_ACCOUNT_ID=file-acc',
            'NOMBA_CLIENT_ID=file-cid',
            'NOMBA_CLIENT_SECRET=file-secret',
            'NOMBA_WEBHOOK_SECRET=file-whsec',
            'DATABASE_PATH=./file-db.sqlite',
        ]));
        putenv('NOMBA_CLIENT_ID=real-cid');

        $env = Env::load($this->tempDir . '/.env');

        $this->assertSame('file-acc', $env->nombaAccountId);
        $this->assertSame('real-cid', $env->nombaClientId, 'real environment must win over .env');
        $this->assertSame('./file-db.sqlite', $env->databasePath);
    }

    public function testFromArrayValidatesLikeLoadWithoutTouchingTheEnvironment(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/NOMBA_ACCOUNT_ID.*NOMBA_WEBHOOK_SECRET/s');
        Env::fromArray(['NOMBA_CLIENT_ID' => 'cid', 'NOMBA_CLIENT_SECRET' => 'secret']);
    }

    private function clearVars(): void
    {
        foreach (self::VARS as $var) {
            putenv($var);
            unset($_ENV[$var]);
        }
    }
}
