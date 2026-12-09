<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use PDO;
use RuntimeException;

/**
 * Atomic Stock Reservation & Expiry Sweeper (Spec Section 4.2 & 06).
 */
final class StockService
{
    public static function reserveVariant(PDO $pdo, string $storeId, string $variantId, int $qty): int
    {
        if ($qty <= 0) {
            throw new RuntimeException('Quantity must be greater than zero.');
        }

        $stmt = $pdo->prepare(
            'UPDATE product_variants
             SET reserved_qty = reserved_qty + ?, updated_at = ?
             WHERE id = ? AND store_id = ? AND (stock_qty - reserved_qty) >= ?'
        );
        $stmt->bindValue(1, $qty, PDO::PARAM_INT);
        $stmt->bindValue(2, gmdate('Y-m-d H:i:s'), PDO::PARAM_STR);
        $stmt->bindValue(3, $variantId, PDO::PARAM_STR);
        $stmt->bindValue(4, $storeId, PDO::PARAM_STR);
        $stmt->bindValue(5, $qty, PDO::PARAM_INT);
        $stmt->execute();

        if ($stmt->rowCount() !== 1) {
            return -1; // Signal insufficient stock -> HTTP 409 INSUFFICIENT_STOCK
        }

        $remStmt = $pdo->prepare('SELECT (stock_qty - reserved_qty) FROM product_variants WHERE id = ? AND store_id = ? LIMIT 1');
        $remStmt->execute([$variantId, $storeId]);
        return (int) ($remStmt->fetchColumn() ?: 0);
    }

    public static function commitOrderStock(PDO $pdo, string $storeId, string $orderId): void
    {
        $itemsStmt = $pdo->prepare('SELECT variant_id, quantity FROM order_items WHERE order_id = ? AND store_id = ?');
        $itemsStmt->execute([$orderId, $storeId]);
        $now = gmdate('Y-m-d H:i:s');

        $upd = $pdo->prepare(
            'UPDATE product_variants
             SET stock_qty = CASE WHEN stock_qty >= ? THEN stock_qty - ? ELSE 0 END,
                 reserved_qty = CASE WHEN reserved_qty >= ? THEN reserved_qty - ? ELSE 0 END,
                 updated_at = ?
             WHERE id = ? AND store_id = ?'
        );

        foreach ($itemsStmt->fetchAll() as $item) {
            $qty = (int) $item['quantity'];
            $upd->bindValue(1, $qty, PDO::PARAM_INT);
            $upd->bindValue(2, $qty, PDO::PARAM_INT);
            $upd->bindValue(3, $qty, PDO::PARAM_INT);
            $upd->bindValue(4, $qty, PDO::PARAM_INT);
            $upd->bindValue(5, $now, PDO::PARAM_STR);
            $upd->bindValue(6, $item['variant_id'], PDO::PARAM_STR);
            $upd->bindValue(7, $storeId, PDO::PARAM_STR);
            $upd->execute();
        }
    }

    public static function releaseOrderStock(PDO $pdo, string $storeId, string $orderId): void
    {
        $itemsStmt = $pdo->prepare('SELECT variant_id, quantity FROM order_items WHERE order_id = ? AND store_id = ?');
        $itemsStmt->execute([$orderId, $storeId]);
        $now = gmdate('Y-m-d H:i:s');

        $upd = $pdo->prepare(
            'UPDATE product_variants
             SET reserved_qty = CASE WHEN reserved_qty >= ? THEN reserved_qty - ? ELSE 0 END,
                 updated_at = ?
             WHERE id = ? AND store_id = ?'
        );

        foreach ($itemsStmt->fetchAll() as $item) {
            $qty = (int) $item['quantity'];
            $upd->bindValue(1, $qty, PDO::PARAM_INT);
            $upd->bindValue(2, $qty, PDO::PARAM_INT);
            $upd->bindValue(3, $now, PDO::PARAM_STR);
            $upd->bindValue(4, $item['variant_id'], PDO::PARAM_STR);
            $upd->bindValue(5, $storeId, PDO::PARAM_STR);
            $upd->execute();
        }
    }

    public static function sweepExpiredOrders(PDO $pdo): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'SELECT id, store_id FROM orders WHERE status = ? AND reserved_until IS NOT NULL AND reserved_until < ?'
        );
        $stmt->execute(['awaiting_payment', $now]);
        $expired = $stmt->fetchAll();

        $cancelled = 0;
        foreach ($expired as $order) {
            $pdo->beginTransaction();
            try {
                // Re-check inside transaction
                $lockStmt = $pdo->prepare('SELECT status FROM orders WHERE id = ? AND store_id = ? LIMIT 1');
                $lockStmt->execute([$order['id'], $order['store_id']]);
                if ($lockStmt->fetchColumn() !== 'awaiting_payment') {
                    $pdo->rollBack();
                    continue;
                }

                self::releaseOrderStock($pdo, $order['store_id'], $order['id']);
                $pdo->prepare('UPDATE orders SET status = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                    ->execute(['cancelled', $now, $order['id'], $order['store_id']]);

                $pdo->commit();
                $cancelled++;
            } catch (\Throwable $e) {
                $pdo->rollBack();
            }
        }

        return $cancelled;
    }
}
