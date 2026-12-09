<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Services\LedgerService;
use TradeFlow\Services\MigrationService;
use TradeFlow\Services\StockService;

final class SystemController
{
    public static function migrate(Request $request, PDO $pdo, array $config): never
    {
        self::requireSystemKey($request, $config);

        try {
            $result = MigrationService::runAll($pdo, __DIR__ . '/../../migrations');
            Response::ok('Migrations executed.', $result);
        } catch (Throwable $e) {
            Response::error(500, 'MIGRATION_FAILED', 'Migration error: ' . $e->getMessage());
        }
    }

    public static function runDailyAndSweeperCron(Request $request, PDO $pdo, array $config): never
    {
        self::requireSystemKey($request, $config);

        $cancelledCount = StockService::sweepExpiredOrders($pdo);
        $ledgerInvariant = LedgerService::verifyGlobalInvariant($pdo);

        Response::ok('Sweeper & ledger invariant check completed.', [
            'expired_orders_cancelled' => $cancelledCount,
            'ledger_invariant' => $ledgerInvariant,
        ]);
    }

    private static function requireSystemKey(Request $request, array $config): void
    {
        $expectedKey = (string) ($config['migration_key'] ?? '');
        $providedKey = (string) ($request->header('x-migrate-key') ?? '');

        if ($expectedKey === '' || $providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
            Response::error(403, 'FORBIDDEN_MIGRATION', 'Valid X-Migrate-Key header is required.');
        }
    }
}
