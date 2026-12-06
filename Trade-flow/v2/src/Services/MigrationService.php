<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use PDO;
use Throwable;

/**
 * Idempotent SQL Migration Runner for cPanel/XAMPP MySQL.
 * Tracks applied migration filenames inside `schema_migrations` so each
 * migration runs exactly once.
 */
final class MigrationService
{
    public static function runAll(PDO $pdo, string $migrationsDir): array
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (filename TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
        } else {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS `schema_migrations` (
                    `filename` VARCHAR(191) NOT NULL,
                    `applied_at` DATETIME(3) NOT NULL,
                    PRIMARY KEY (`filename`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        }

        $appliedRows = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $alreadyApplied = array_flip(array_map('strval', $appliedRows ?: []));

        $files = glob(rtrim($migrationsDir, '/\\') . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files, SORT_STRING);

        $applied = [];
        $skipped = [];

        foreach ($files as $filePath) {
            $filename = basename($filePath);
            if (isset($alreadyApplied[$filename])) {
                $skipped[] = $filename;
                continue;
            }

            $sql = (string) file_get_contents($filePath);
            $statements = self::splitStatements($sql);

            foreach ($statements as $stmt) {
                $pdo->exec($stmt);
            }

            $insert = $pdo->prepare('INSERT INTO schema_migrations (filename, applied_at) VALUES (?, ?)');
            $insert->execute([$filename, gmdate('Y-m-d H:i:s')]);
            $applied[] = $filename;
        }

        return [
            'applied' => $applied,
            'skipped' => $skipped,
        ];
    }

    /**
     * Splits SQL script on semicolons outside single/double quotes and line/block comments.
     */
    private static function splitStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            // Line comments (-- or #)
            if (!$inSingle && !$inDouble && (($ch === '-' && $next === '-') || $ch === '#')) {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            // Block comments /* ... */
            if (!$inSingle && !$inDouble && $ch === '/' && $next === '*') {
                $i += 2;
                while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i++;
                continue;
            }

            // Quotes & escapes
            if ($ch === "'" && !$inDouble) {
                $escaped = $i > 0 && $sql[$i - 1] === '\\';
                if (!$escaped) {
                    $inSingle = !$inSingle;
                }
            } elseif ($ch === '"' && !$inSingle) {
                $escaped = $i > 0 && $sql[$i - 1] === '\\';
                if (!$escaped) {
                    $inDouble = !$inDouble;
                }
            }

            if ($ch === ';' && !$inSingle && !$inDouble) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }

            $current .= $ch;
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}
