<?php
declare(strict_types=1);

namespace TradeFlow\Config;

use PDO;
use PDOException;

/**
 * Database factory & Tenant-Scoped Query Guard.
 *
 * Because MySQL/MariaDB (cPanel) does not support PostgreSQL Row-Level Security (RLS),
 * TenantDb enforces Non-Negotiable Rule #2 (Strict Tenant Isolation) in application middleware:
 * every tenant-scoped operation requires a verified $storeId and scopes SQL explicitly.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function connect(array $config): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $db = $config['db'];
        $driver = $db['driver'] ?? 'mysql';

        if ($driver === 'sqlite') {
            $dsn = 'sqlite:' . ($db['sqlite_path'] ?? ':memory:');
            $pdo = new PDO($dsn);
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $db['host'],
                $db['port'],
                $db['database'],
                $db['charset'] ?? 'utf8mb4'
            );
            $pdo = new PDO($dsn, $db['username'], $db['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        self::$pdo = $pdo;
        return self::$pdo;
    }

    public static function setConnectionForTest(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }
}
