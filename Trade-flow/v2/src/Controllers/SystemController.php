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

        // Daily Finance Cron: mark overdue invoices
        $now = gmdate('Y-m-d H:i:s');
        $overdueStmt = $pdo->prepare(
            "UPDATE invoices SET status = 'overdue', updated_at = ?
             WHERE status IN ('sent', 'viewed', 'partially_paid') AND due_date IS NOT NULL AND due_date < ?"
        );
        $overdueStmt->execute([$now, $now]);
        $overdueCount = $overdueStmt->rowCount();

        Response::ok('Sweeper & ledger invariant check completed.', [
            'expired_orders_cancelled' => $cancelledCount,
            'overdue_invoices_marked' => $overdueCount,
            'ledger_invariant' => $ledgerInvariant,
        ]);
    }

    public static function runPhase4HourlyCron(Request $request, PDO $pdo, array $config): never
    {
        self::requireSystemKey($request, $config);

        $rollupsUpdated = AnalyticsController::rollupStoreEvents($pdo);
        $abandoned1h = CampaignController::runAbandonedCartWorker($pdo, $config, 3600);
        $abandoned24h = CampaignController::runAbandonedCartWorker($pdo, $config, 86400);

        Response::ok('Hourly analytics rollup & abandoned cart recovery completed.', [
            'daily_metrics_reconciled' => $rollupsUpdated,
            'abandoned_cart_1h_sent' => $abandoned1h,
            'abandoned_cart_24h_sent' => $abandoned24h,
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
