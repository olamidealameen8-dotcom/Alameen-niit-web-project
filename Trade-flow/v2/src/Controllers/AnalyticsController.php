<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\EntitlementService;

final class AnalyticsController
{
    public static function ingestEvent(Request $request, PDO $pdo, array $store): never
    {
        $eventType = strtolower(trim((string) $request->input('event_type', '')));
        $allowed = ['page_view', 'add_to_cart', 'checkout_started', 'order_paid', 'search'];
        if (!in_array($eventType, $allowed, true)) {
            Response::error(422, 'VALIDATION_ERROR', 'event_type must be page_view, add_to_cart, checkout_started, order_paid, or search.');
        }

        $sessionId = trim((string) $request->input('session_id', ''));
        if ($sessionId === '') {
            $sessionId = 'sess_' . bin2hex(random_bytes(8));
        }

        $customerEmail = $request->input('customer_email');
        if ($customerEmail !== null && trim((string) $customerEmail) !== '') {
            $customerEmail = strtolower(trim((string) $customerEmail));
        } else {
            $customerEmail = null;
        }

        $path = $request->input('path') ?: null;
        $referrer = $request->input('referrer') ?: null;
        $searchQuery = $request->input('search_query') ? trim((string) $request->input('search_query')) : null;
        $cartPayload = $request->input('cart_payload');
        $metadata = $request->input('metadata');
        $revenueMinor = max(0, (int) $request->input('revenue_minor', 0));
        $now = gmdate('Y-m-d H:i:s');
        $today = gmdate('Y-m-d');
        $eventId = Uuid::v4();

        $pdo->prepare(
            'INSERT INTO store_events (id, store_id, session_id, customer_email, event_type, path, referrer, search_query, cart_payload, metadata_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $eventId,
            $store['id'],
            $sessionId,
            $customerEmail,
            $eventType,
            $path,
            $referrer,
            $searchQuery,
            $cartPayload !== null ? json_encode($cartPayload, JSON_THROW_ON_ERROR) : null,
            $metadata !== null ? json_encode($metadata, JSON_THROW_ON_ERROR) : null,
            $now,
        ]);

        // Incremental daily rollup
        self::incrementDailyMetric($pdo, $store['id'], $today, $eventType, $revenueMinor, $searchQuery);

        Response::created('Event recorded.', [
            'event_id' => $eventId,
            'session_id' => $sessionId,
            'event_type' => $eventType,
        ]);
    }

    public static function overview(Request $request, PDO $pdo, array $activeStore): never
    {
        $days = self::parseRangeDays((string) $request->query('range', '30d'));
        $since = gmdate('Y-m-d H:i:s', strtotime("-{$days} days"));
        $storeId = $activeStore['id'];

        $kpiStmt = $pdo->prepare(
            "SELECT COUNT(*) AS orders_count,
                    COALESCE(SUM(total_paid_minor), 0) AS total_revenue_minor,
                    COALESCE(AVG(total_paid_minor), 0) AS avg_order_minor
             FROM orders
             WHERE store_id = ? AND payment_status = 'paid' AND created_at >= ?"
        );
        $kpiStmt->execute([$storeId, $since]);
        $kpiRow = $kpiStmt->fetch() ?: [];

        $custStmt = $pdo->prepare('SELECT COUNT(*) FROM customers WHERE store_id = ?');
        $custStmt->execute([$storeId]);
        $customersCount = (int) ($custStmt->fetchColumn() ?: 0);

        $pendingStmt = $pdo->prepare(
            "SELECT status, COUNT(*) AS cnt FROM orders WHERE store_id = ? AND status IN ('awaiting_payment', 'proof_submitted', 'processing') GROUP BY status"
        );
        $pendingStmt->execute([$storeId]);
        $pendingMap = ['awaiting_payment' => 0, 'proof_submitted' => 0, 'processing' => 0];
        foreach ($pendingStmt->fetchAll() as $p) {
            $pendingMap[$p['status']] = (int) $p['cnt'];
        }

        $bestStmt = $pdo->prepare(
            "SELECT oi.product_id, oi.product_name, SUM(oi.quantity) AS units_sold, SUM(oi.line_total_minor) AS revenue_minor
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id AND o.store_id = oi.store_id
             WHERE oi.store_id = ? AND o.payment_status = 'paid' AND o.created_at >= ?
             GROUP BY oi.product_id, oi.product_name
             ORDER BY units_sold DESC
             LIMIT 5"
        );
        $bestStmt->execute([$storeId, $since]);
        $bestSellers = $bestStmt->fetchAll();
        foreach ($bestSellers as &$b) {
            $b['units_sold'] = (int) $b['units_sold'];
            $b['revenue_minor'] = (int) $b['revenue_minor'];
        }
        unset($b);

        $lowStmt = $pdo->prepare(
            'SELECT pv.id AS variant_id, pv.sku, pv.stock_qty, pv.reserved_qty, (pv.stock_qty - pv.reserved_qty) AS available_qty, p.id AS product_id, p.name AS product_name
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id AND p.store_id = pv.store_id
             WHERE pv.store_id = ? AND p.status != ? AND (pv.stock_qty - pv.reserved_qty) <= 5
             ORDER BY available_qty ASC
             LIMIT 10'
        );
        $lowStmt->execute([$storeId, 'archived']);
        $lowStock = $lowStmt->fetchAll();
        foreach ($lowStock as &$l) {
            $l['stock_qty'] = (int) $l['stock_qty'];
            $l['reserved_qty'] = (int) $l['reserved_qty'];
            $l['available_qty'] = (int) $l['available_qty'];
        }
        unset($l);

        Response::ok('Merchant overview loaded.', [
            'range' => "{$days}d",
            'kpis' => [
                'total_revenue_minor' => (int) ($kpiRow['total_revenue_minor'] ?? 0),
                'orders_count' => (int) ($kpiRow['orders_count'] ?? 0),
                'customers_count' => $customersCount,
                'average_order_value_minor' => (int) round((float) ($kpiRow['avg_order_minor'] ?? 0)),
            ],
            'pending_orders' => $pendingMap,
            'best_sellers' => $bestSellers,
            'low_stock_alerts' => $lowStock,
        ]);
    }

    public static function analyticsOverview(Request $request, PDO $pdo, array $activeStore): never
    {
        $days = self::parseRangeDays((string) $request->query('range', '30d'));
        $sinceDate = gmdate('Y-m-d', strtotime("-{$days} days"));
        $sinceDt = gmdate('Y-m-d H:i:s', strtotime("-{$days} days"));

        $dailyStmt = $pdo->prepare(
            'SELECT metric_date, page_views, add_to_cart, checkout_started, orders_paid, revenue_minor
             FROM daily_store_metrics
             WHERE store_id = ? AND metric_date >= ?
             ORDER BY metric_date ASC'
        );
        $dailyStmt->execute([$activeStore['id'], $sinceDate]);
        $series = $dailyStmt->fetchAll();
        foreach ($series as &$s) {
            $s['page_views'] = (int) $s['page_views'];
            $s['add_to_cart'] = (int) $s['add_to_cart'];
            $s['checkout_started'] = (int) $s['checkout_started'];
            $s['orders_paid'] = (int) $s['orders_paid'];
            $s['revenue_minor'] = (int) $s['revenue_minor'];
        }
        unset($s);

        $chStmt = $pdo->prepare(
            "SELECT payment_channel, COUNT(*) AS orders_count, COALESCE(SUM(total_paid_minor), 0) AS revenue_minor
             FROM orders WHERE store_id = ? AND payment_status = 'paid' AND created_at >= ?
             GROUP BY payment_channel"
        );
        $chStmt->execute([$activeStore['id'], $sinceDt]);
        $channels = $chStmt->fetchAll();

        Response::ok('Analytics overview fetched.', [
            'range' => "{$days}d",
            'daily_series' => $series,
            'payment_channels' => $channels,
        ]);
    }

    public static function funnel(Request $request, PDO $pdo, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        EntitlementService::requireFeature($entitlements, 'advanced_analytics');

        $days = self::parseRangeDays((string) $request->query('range', '30d'));
        $sinceDate = gmdate('Y-m-d', strtotime("-{$days} days"));
        $sinceDt = gmdate('Y-m-d H:i:s', strtotime("-{$days} days"));

        $sumStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(page_views), 0) AS page_views,
                    COALESCE(SUM(add_to_cart), 0) AS add_to_cart,
                    COALESCE(SUM(checkout_started), 0) AS checkout_started,
                    COALESCE(SUM(orders_paid), 0) AS orders_paid,
                    COALESCE(SUM(revenue_minor), 0) AS revenue_minor
             FROM daily_store_metrics
             WHERE store_id = ? AND metric_date >= ?'
        );
        $sumStmt->execute([$activeStore['id'], $sinceDate]);
        $f = $sumStmt->fetch() ?: [];

        $pv = (int) ($f['page_views'] ?? 0);
        $atc = (int) ($f['add_to_cart'] ?? 0);
        $chk = (int) ($f['checkout_started'] ?? 0);
        $paid = (int) ($f['orders_paid'] ?? 0);

        $searchStmt = $pdo->prepare(
            "SELECT search_query, COUNT(*) AS hits FROM store_events
             WHERE store_id = ? AND event_type = 'search' AND search_query IS NOT NULL AND created_at >= ?
             GROUP BY search_query ORDER BY hits DESC LIMIT 10"
        );
        $searchStmt->execute([$activeStore['id'], $sinceDt]);

        $refStmt = $pdo->prepare(
            "SELECT COALESCE(referrer, 'direct') AS referrer, COUNT(*) AS visits FROM store_events
             WHERE store_id = ? AND event_type = 'page_view' AND created_at >= ?
             GROUP BY referrer ORDER BY visits DESC LIMIT 10"
        );
        $refStmt->execute([$activeStore['id'], $sinceDt]);

        Response::ok('Pro funnel analytics fetched.', [
            'range' => "{$days}d",
            'funnel' => [
                'page_views' => $pv,
                'add_to_cart' => $atc,
                'checkout_started' => $chk,
                'orders_paid' => $paid,
                'revenue_minor' => (int) ($f['revenue_minor'] ?? 0),
                'add_to_cart_rate_pct' => $pv > 0 ? round(($atc / $pv) * 100, 2) : 0.0,
                'checkout_rate_pct' => $atc > 0 ? round(($chk / $atc) * 100, 2) : 0.0,
                'overall_conversion_pct' => $pv > 0 ? round(($paid / $pv) * 100, 2) : 0.0,
            ],
            'top_searches' => $searchStmt->fetchAll(),
            'traffic_sources' => $refStmt->fetchAll(),
        ]);
    }

    public static function rollupStoreEvents(PDO $pdo): int
    {
        // Reconciles today's and yesterday's order revenue into daily_store_metrics
        $since = gmdate('Y-m-d H:i:s', strtotime('-2 days'));
        $ordersStmt = $pdo->prepare(
            "SELECT store_id, SUBSTR(created_at, 1, 10) AS dt, COUNT(*) AS paid_cnt, COALESCE(SUM(total_paid_minor), 0) AS rev
             FROM orders WHERE payment_status = 'paid' AND created_at >= ?
             GROUP BY store_id, SUBSTR(created_at, 1, 10)"
        );
        $ordersStmt->execute([$since]);
        $updated = 0;

        foreach ($ordersStmt->fetchAll() as $row) {
            $chk = $pdo->prepare('SELECT id FROM daily_store_metrics WHERE store_id = ? AND metric_date = ? LIMIT 1');
            $chk->execute([$row['store_id'], $row['dt']]);
            $id = $chk->fetchColumn();
            $now = gmdate('Y-m-d H:i:s');
            if ($id) {
                $pdo->prepare('UPDATE daily_store_metrics SET orders_paid = ?, revenue_minor = ?, updated_at = ? WHERE id = ?')
                    ->execute([(int) $row['paid_cnt'], (int) $row['rev'], $now, $id]);
            } else {
                $pdo->prepare(
                    'INSERT INTO daily_store_metrics (id, store_id, metric_date, page_views, add_to_cart, checkout_started, orders_paid, revenue_minor, updated_at)
                     VALUES (?, ?, ?, 0, 0, 0, ?, ?, ?)'
                )->execute([Uuid::v4(), $row['store_id'], $row['dt'], (int) $row['paid_cnt'], (int) $row['rev'], $now]);
            }
            $updated++;
        }

        return $updated;
    }

    private static function incrementDailyMetric(PDO $pdo, string $storeId, string $date, string $eventType, int $revenueMinor, ?string $searchQuery): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare('SELECT * FROM daily_store_metrics WHERE store_id = ? AND metric_date = ? LIMIT 1');
        $stmt->execute([$storeId, $date]);
        $row = $stmt->fetch();

        if (!$row) {
            $pdo->prepare(
                'INSERT INTO daily_store_metrics (id, store_id, metric_date, page_views, add_to_cart, checkout_started, orders_paid, revenue_minor, top_searches_json, updated_at)
                 VALUES (?, ?, ?, 0, 0, 0, 0, 0, ?, ?)'
            )->execute([Uuid::v4(), $storeId, $date, json_encode(new \stdClass()), $now]);
        }

        $colMap = [
            'page_view' => 'page_views',
            'add_to_cart' => 'add_to_cart',
            'checkout_started' => 'checkout_started',
            'order_paid' => 'orders_paid',
        ];

        if (isset($colMap[$eventType])) {
            $col = $colMap[$eventType];
            if ($eventType === 'order_paid' && $revenueMinor > 0) {
                $pdo->prepare("UPDATE daily_store_metrics SET $col = $col + 1, revenue_minor = revenue_minor + ?, updated_at = ? WHERE store_id = ? AND metric_date = ?")
                    ->execute([$revenueMinor, $now, $storeId, $date]);
            } else {
                $pdo->prepare("UPDATE daily_store_metrics SET $col = $col + 1, updated_at = ? WHERE store_id = ? AND metric_date = ?")
                    ->execute([$now, $storeId, $date]);
            }
        }
    }

    private static function parseRangeDays(string $range): int
    {
        return match (strtolower(trim($range))) {
            '7d' => 7,
            '90d' => 90,
            default => 30,
        };
    }
}
