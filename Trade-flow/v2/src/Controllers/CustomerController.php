<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

final class CustomerController
{
    public const VIP_THRESHOLD_MINOR = 10000000; // ₦100,000.00 in kobo

    public static function index(Request $request, PDO $pdo, array $activeStore): never
    {
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(50, max(1, (int) $request->query('limit', 20)));
        $offset = ($page - 1) * $limit;
        $tier = strtolower(trim((string) $request->query('tier', '')));     // vip | regular | low
        $freq = strtolower(trim((string) $request->query('freq', '')));     // repeat | one_time
        $search = trim((string) $request->query('search', ''));

        $where = ['store_id = ?'];
        $params = [$activeStore['id']];

        if ($tier === 'vip') {
            $where[] = 'total_spent_minor >= ' . self::VIP_THRESHOLD_MINOR;
        } elseif ($tier === 'regular') {
            $where[] = 'total_spent_minor > 0 AND total_spent_minor < ' . self::VIP_THRESHOLD_MINOR;
        } elseif ($tier === 'low') {
            $where[] = 'total_spent_minor = 0';
        }

        if ($freq === 'repeat') {
            $where[] = 'orders_count >= 2';
        } elseif ($freq === 'one_time') {
            $where[] = 'orders_count = 1';
        }

        if ($search !== '') {
            $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ?)';
            $params[] = "%$search%";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE $whereSql");
        $countStmt->execute($params);
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $stmt = $pdo->prepare(
            "SELECT id, store_id, email, phone, name, total_spent_minor, orders_count, last_order_at, created_at
             FROM customers
             WHERE $whereSql
             ORDER BY total_spent_minor DESC, created_at DESC
             LIMIT $limit OFFSET $offset"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $spent = (int) $r['total_spent_minor'];
            $cnt = (int) $r['orders_count'];
            $r['total_spent_minor'] = $spent;
            $r['orders_count'] = $cnt;
            $r['spend_tier'] = $spent >= self::VIP_THRESHOLD_MINOR ? 'vip' : ($spent > 0 ? 'regular' : 'low');
            $r['frequency_segment'] = $cnt >= 2 ? 'repeat' : ($cnt === 1 ? 'one_time' : 'lead');
        }
        unset($r);

        // Store-wide CRM summary
        $summaryStmt = $pdo->prepare(
            'SELECT COUNT(*) AS total_customers,
                    COALESCE(SUM(CASE WHEN total_spent_minor >= ' . self::VIP_THRESHOLD_MINOR . ' THEN 1 ELSE 0 END), 0) AS vip_count,
                    COALESCE(SUM(CASE WHEN orders_count >= 2 THEN 1 ELSE 0 END), 0) AS repeat_count,
                    COALESCE(AVG(total_spent_minor), 0) AS avg_ltv_minor
             FROM customers WHERE store_id = ?'
        );
        $summaryStmt->execute([$activeStore['id']]);
        $sum = $summaryStmt->fetch() ?: [];
        $totalCustomers = (int) ($sum['total_customers'] ?? 0);
        $repeatCount = (int) ($sum['repeat_count'] ?? 0);

        Response::ok('Customers fetched.', $rows, [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'crm_summary' => [
                'total_customers' => $totalCustomers,
                'vip_count' => (int) ($sum['vip_count'] ?? 0),
                'repeat_count' => $repeatCount,
                'repeat_rate_pct' => $totalCustomers > 0 ? round(($repeatCount / $totalCustomers) * 100, 1) : 0.0,
                'average_ltv_minor' => (int) round((float) ($sum['avg_ltv_minor'] ?? 0)),
            ],
        ]);
    }

    public static function exportCsv(PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare(
            'SELECT name, email, phone, total_spent_minor, orders_count, last_order_at, created_at
             FROM customers WHERE store_id = ? ORDER BY total_spent_minor DESC'
        );
        $stmt->execute([$activeStore['id']]);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="tradeflow-customers-' . $activeStore['slug'] . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Name', 'Email', 'Phone', 'Spend Tier', 'Orders Count', 'Total Spent (NGN)', 'Last Order At']);
        while ($row = $stmt->fetch()) {
            $spent = (int) $row['total_spent_minor'];
            $tier = $spent >= self::VIP_THRESHOLD_MINOR ? 'VIP' : ($spent > 0 ? 'Regular' : 'Low');
            fputcsv($out, [
                $row['name'],
                $row['email'],
                $row['phone'] ?? '',
                $tier,
                (int) $row['orders_count'],
                number_format($spent / 100, 2, '.', ''),
                $row['last_order_at'] ?? '',
            ]);
        }
        fclose($out);
        exit;
    }

    public static function reviewsIndex(Request $request, PDO $pdo, array $activeStore): never
    {
        $status = trim((string) $request->query('status', ''));
        $where = ['r.store_id = ?'];
        $params = [$activeStore['id']];

        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $where[] = 'r.moderation_status = ?';
            $params[] = $status;
        }

        $whereSql = implode(' AND ', $where);
        $stmt = $pdo->prepare(
            "SELECT r.*, p.name AS product_name, p.slug AS product_slug
             FROM reviews r
             INNER JOIN products p ON p.id = r.product_id AND p.store_id = r.store_id
             WHERE $whereSql
             ORDER BY r.created_at DESC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['rating'] = (int) $r['rating'];
        }
        unset($r);

        Response::ok('Reviews fetched.', $rows);
    }

    public static function moderateReview(Request $request, PDO $pdo, array $user, array $activeStore, string $reviewId): never
    {
        $status = strtolower(trim((string) $request->input('moderation_status', '')));
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'moderation_status must be pending, approved, or rejected.');
        }

        $stmt = $pdo->prepare('SELECT id FROM reviews WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$reviewId, $activeStore['id']]);
        if (!$stmt->fetch()) {
            Response::error(404, 'REVIEW_NOT_FOUND', 'Review not found.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('UPDATE reviews SET moderation_status = ?, updated_at = ? WHERE id = ? AND store_id = ?')
            ->execute([$status, $now, $reviewId, $activeStore['id']]);

        $pdo->prepare(
            'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'review.moderated', 'review', $reviewId, json_encode(['status' => $status]), $request->ip(), $now]);

        Response::ok('Review moderation updated.', [
            'id' => $reviewId,
            'moderation_status' => $status,
        ]);
    }

    public static function publicProductReviews(PDO $pdo, array $store, string $productId): never
    {
        $stmt = $pdo->prepare(
            'SELECT id, reviewer_name, rating, comment, created_at
             FROM reviews
             WHERE store_id = ? AND product_id = ? AND moderation_status = ?
             ORDER BY created_at DESC'
        );
        $stmt->execute([$store['id'], $productId, 'approved']);
        $rows = $stmt->fetchAll();

        $sum = 0;
        foreach ($rows as &$r) {
            $r['rating'] = (int) $r['rating'];
            $sum += $r['rating'];
        }
        unset($r);

        $count = count($rows);
        Response::ok('Product reviews fetched.', $rows, [
            'total' => $count,
            'average_rating' => $count > 0 ? round($sum / $count, 1) : 0.0,
        ]);
    }

    public static function submitPublicReview(Request $request, PDO $pdo, array $store, string $productId): never
    {
        $pChk = $pdo->prepare('SELECT id FROM products WHERE id = ? AND store_id = ? AND status = ? LIMIT 1');
        $pChk->execute([$productId, $store['id'], 'active']);
        if (!$pChk->fetch()) {
            Response::error(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
        }

        $rating = (int) $request->input('rating', 0);
        $reviewerName = trim((string) $request->input('reviewer_name', ''));
        $comment = trim((string) $request->input('comment', ''));

        if ($rating < 1 || $rating > 5) {
            Response::error(422, 'VALIDATION_ERROR', 'rating must be an integer between 1 and 5.');
        }
        if ($reviewerName === '') {
            Response::error(422, 'VALIDATION_ERROR', 'reviewer_name is required.');
        }

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare(
            'INSERT INTO reviews (id, store_id, product_id, reviewer_name, rating, comment, moderation_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $store['id'], $productId, $reviewerName, $rating, $comment ?: null, 'pending', $now, $now]);

        Response::created('Review submitted for moderation.', [
            'id' => $id,
            'rating' => $rating,
            'moderation_status' => 'pending',
        ]);
    }
}
