<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Tests\Database;

use Nomba\GlobalExample\Database\Connection;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    public function testMakeCreatesAllThreeTables(): void
    {
        $pdo = Connection::make(':memory:');
        // Exclude sqlite_sequence, the internal table SQLite creates for AUTOINCREMENT.
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")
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
}
