<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Services\MigrationService;

final class SystemController
{
    public static function migrate(Request $request, PDO $pdo, array $config): never
    {
        $expectedKey = (string) ($config['migration_key'] ?? '');
        $providedKey = (string) ($request->header('x-migrate-key') ?? '');

        if ($expectedKey === '' || $providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
            Response::error(403, 'FORBIDDEN_MIGRATION', 'Valid X-Migrate-Key header is required.');
        }

        try {
            $result = MigrationService::runAll($pdo, __DIR__ . '/../../migrations');
            Response::ok('Migrations executed.', $result);
        } catch (Throwable $e) {
            Response::error(500, 'MIGRATION_FAILED', 'Migration error: ' . $e->getMessage());
        }
    }
}
