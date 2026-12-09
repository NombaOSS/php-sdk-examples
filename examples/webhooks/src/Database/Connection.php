<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Database;

final class Connection
{
    public static function make(string $databasePath): \PDO
    {
        $pdo = new \PDO('sqlite:' . $databasePath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        // Every statement is CREATE TABLE IF NOT EXISTS, so this is safe on every boot.
        $pdo->exec((string) file_get_contents(__DIR__ . '/schema.sql'));

        return $pdo;
    }
}
