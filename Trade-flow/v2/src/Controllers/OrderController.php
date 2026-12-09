<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\LedgerService;
use TradeFlow\Services\StockService;

final class OrderController
{
    private const ALLOWED_TRANSITIONS = [
        'awaiting_payment' => ['cancelled'],
        'proof_submitted' => ['cancelled'],
        'processing' => ['shipped', 'delivered', 'cancelled'],
        'shipped' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
        'refunded' => [],
    ];

    public static function index(Request $request, PDO $pdo, array $activeStore): never
    {
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(50, max(1, (int) $request->query('limit', 20)));
        $offset = ($page - 1) * $limit;
        $status = trim((string) $request->query('status', ''));
        $payment = trim((string) $request->query('payment', ''));
        $search = trim((string) $request->query('search', ''));

        $where = ['o.store_id = ?'];
        $params = [$activeStore['id']];

        if ($status !== '') {
            $where[] = 'o.status = ?';
            $params[] = $status;
        }
        if ($payment !== '') {
            $where[] = 'o.payment_status = ?';
            $params[] = $payment;
        }
        if ($search !== '') {
            $where[] = '(o.order_number LIKE ? OR c.name LIKE ? OR c.email LIKE ?)';
            $params[] = "%$search%";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM orders o INNER JOIN customers c ON c.id = o.customer_id AND c.store_id = o.store_id WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $stmt = $pdo->prepare(
            "SELECT o.*, c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone
             FROM orders o
             INNER JOIN customers c ON c.id = o.customer_id AND c.store_id = o.store_id
             WHERE $whereSql
             ORDER BY o.created_at DESC
             LIMIT $limit OFFSET $offset"
        );
        $stmt->execute($params);
        $orders = $stmt->fetchAll();

        foreach ($orders as &$o) {
            $o['subtotal_minor'] = (int) $o['subtotal_minor'];
            $o['shipping_minor'] = (int) $o['shipping_minor'];
            $o['buyer_fee_minor'] = (int) $o['buyer_fee_minor'];
            $o['merchant_fee_minor'] = (int) $o['merchant_fee_minor'];
            $o['total_paid_minor'] = (int) $o['total_paid_minor'];
            $o['merchant_net_minor'] = (int) $o['merchant_net_minor'];
        }
        unset($o);

        Response::ok('Orders fetched.', $orders, [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ]);
    }

    public static function exportCsv(PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare(
            'SELECT o.order_number, o.status, o.payment_status, o.payment_channel, o.total_paid_minor, o.merchant_net_minor, o.created_at, c.name AS customer_name, c.email AS customer_email
             FROM orders o
             INNER JOIN customers c ON c.id = o.customer_id AND c.store_id = o.store_id
             WHERE o.store_id = ?
             ORDER BY o.created_at DESC'
        );
        $stmt->execute([$activeStore['id']]);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="tradeflow-orders-' . $activeStore['slug'] . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Order Number', 'Status', 'Payment Status', 'Channel', 'Total Paid (NGN)', 'Merchant Net (NGN)', 'Customer Name', 'Customer Email', 'Created At']);
        while ($row = $stmt->fetch()) {
            fputcsv($out, [
                $row['order_number'],
                $row['status'],
                $row['payment_status'],
                $row['payment_channel'],
                number_format(((int) $row['total_paid_minor']) / 100, 2, '.', ''),
                number_format(((int) $row['merchant_net_minor']) / 100, 2, '.', ''),
                $row['customer_name'],
                $row['customer_email'],
                $row['created_at'],
            ]);
        }
        fclose($out);
        exit;
    }

    public static function show(PDO $pdo, array $activeStore, string $orderId): never
    {
        $stmt = $pdo->prepare(
            'SELECT o.*, c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone
             FROM orders o
             INNER JOIN customers c ON c.id = o.customer_id AND c.store_id = o.store_id
             WHERE o.id = ? AND o.store_id = ?
             LIMIT 1'
        );
        $stmt->execute([$orderId, $activeStore['id']]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error(404, 'ORDER_NOT_FOUND', 'Order not found in this store.');
        }

        $itemsStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? AND store_id = ?');
        $itemsStmt->execute([$orderId, $activeStore['id']]);

        $proofsStmt = $pdo->prepare('SELECT * FROM manual_payment_proofs WHERE order_id = ? AND store_id = ? ORDER BY created_at DESC');
        $proofsStmt->execute([$orderId, $activeStore['id']]);

        $order['items'] = $itemsStmt->fetchAll();
        $order['proofs'] = $proofsStmt->fetchAll();

        Response::ok('Order fetched.', $order);
    }

    public static function updateStatus(Request $request, PDO $pdo, array $user, array $activeStore, string $orderId): never
    {
        $newStatus = strtolower(trim((string) $request->input('status', '')));

        $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$orderId, $activeStore['id']]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error(404, 'ORDER_NOT_FOUND', 'Order not found in this store.');
        }

        $currentStatus = (string) $order['status'];
        $allowed = self::ALLOWED_TRANSITIONS[$currentStatus] ?? [];
        if (!in_array($newStatus, $allowed, true)) {
            Response::error(409, 'INVALID_STATE_TRANSITION', "Cannot transition order from '$currentStatus' to '$newStatus'.");
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE orders SET status = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                ->execute([$newStatus, $now, $orderId, $activeStore['id']]);

            if ($newStatus === 'cancelled' && in_array($currentStatus, ['awaiting_payment', 'proof_submitted'], true)) {
                StockService::releaseOrderStock($pdo, $activeStore['id'], $orderId);
            }

            // Release pending -> available funds upon delivery when order was paid
            if ($newStatus === 'delivered' && $order['payment_status'] === 'paid') {
                $settledCheck = $pdo->prepare('SELECT id FROM ledger_entries WHERE store_id = ? AND ref_type = ? AND ref_id = ? LIMIT 1');
                $settledCheck->execute([$activeStore['id'], 'order_settlement', $orderId]);
                if (!$settledCheck->fetch()) {
                    LedgerService::releasePendingToAvailable(
                        $pdo,
                        $activeStore['id'],
                        $orderId,
                        (int) $order['merchant_net_minor'],
                        (string) $order['order_number']
                    );
                }
            }

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                Uuid::v4(),
                $activeStore['id'],
                $user['id'],
                'order.status_updated',
                'order',
                $orderId,
                json_encode(['from' => $currentStatus, 'to' => $newStatus]),
                $request->ip(),
                $now,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(500, 'ORDER_UPDATE_FAILED', 'Failed to update order status: ' . $e->getMessage());
        }

        Response::ok('Order status updated.', [
            'order_id' => $orderId,
            'previous_status' => $currentStatus,
            'status' => $newStatus,
        ]);
    }

    public static function reviewProof(Request $request, PDO $pdo, array $user, array $activeStore, string $orderId): never
    {
        $action = strtolower(trim((string) $request->input('action', '')));
        $reason = trim((string) $request->input('reason', ''));

        if (!in_array($action, ['approve', 'reject'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'action must be "approve" or "reject".');
        }

        $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$orderId, $activeStore['id']]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error(404, 'ORDER_NOT_FOUND', 'Order not found in this store.');
        }

        if ($order['status'] !== 'proof_submitted') {
            Response::error(409, 'INVALID_ORDER_STATE', 'Order is not waiting for proof review.');
        }

        $proofStmt = $pdo->prepare(
            'SELECT * FROM manual_payment_proofs WHERE order_id = ? AND store_id = ? AND status = ? ORDER BY created_at DESC LIMIT 1'
        );
        $proofStmt->execute([$orderId, $activeStore['id'], 'pending']);
        $proof = $proofStmt->fetch();
        if (!$proof) {
            Response::error(404, 'PROOF_NOT_FOUND', 'No pending manual payment proof found.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            if ($action === 'approve') {
                $pdo->prepare(
                    'UPDATE manual_payment_proofs SET status = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? AND store_id = ?'
                )->execute(['approved', $user['id'], $now, $proof['id'], $activeStore['id']]);

                $pdo->prepare(
                    'UPDATE orders SET status = ?, payment_status = ?, paid_at = ?, updated_at = ? WHERE id = ? AND store_id = ?'
                )->execute(['processing', 'paid', $now, $now, $orderId, $activeStore['id']]);

                StockService::commitOrderStock($pdo, $activeStore['id'], $orderId);
                LedgerService::recordVerifiedOrderPayment($pdo, $activeStore, $order);

                $pdo->prepare(
                    'UPDATE customers SET total_spent_minor = total_spent_minor + ?, orders_count = orders_count + 1, last_order_at = ?, updated_at = ?
                     WHERE id = ? AND store_id = ?'
                )->execute([(int) $order['total_paid_minor'], $now, $now, $order['customer_id'], $activeStore['id']]);

                $newOrderStatus = 'processing';
                $newPaymentStatus = 'paid';
            } else {
                $pdo->prepare(
                    'UPDATE manual_payment_proofs SET status = ?, rejection_reason = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ? AND store_id = ?'
                )->execute(['rejected', $reason ?: 'Proof rejected by merchant', $user['id'], $now, $proof['id'], $activeStore['id']]);

                $pdo->prepare(
                    'UPDATE orders SET status = ?, payment_status = ?, updated_at = ? WHERE id = ? AND store_id = ?'
                )->execute(['awaiting_payment', 'failed', $now, $orderId, $activeStore['id']]);

                $newOrderStatus = 'awaiting_payment';
                $newPaymentStatus = 'failed';
            }

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                Uuid::v4(),
                $activeStore['id'],
                $user['id'],
                'manual_proof.' . $action,
                'order',
                $orderId,
                json_encode(['proof_id' => $proof['id'], 'reason' => $reason]),
                $request->ip(),
                $now,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(500, 'PROOF_REVIEW_FAILED', 'Failed to review proof: ' . $e->getMessage());
        }

        Response::ok("Manual proof {$action}d.", [
            'order_id' => $orderId,
            'proof_id' => $proof['id'],
            'status' => $newOrderStatus,
            'payment_status' => $newPaymentStatus,
        ]);
    }
}
