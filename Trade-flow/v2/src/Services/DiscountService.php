<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use PDO;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

/**
 * Voucher & Automatic Discount Rule Engine (Spec Section 03 & 05).
 */
final class DiscountService
{
    public static function evaluate(
        PDO $pdo,
        string $storeId,
        int $subtotalMinor,
        int $shippingMinor,
        ?string $voucherCode,
        array $resolvedItems
    ): array {
        $now = gmdate('Y-m-d H:i:s');
        $selectedDiscount = null;

        if ($voucherCode !== null && trim($voucherCode) !== '') {
            $code = strtoupper(trim($voucherCode));
            $stmt = $pdo->prepare('SELECT * FROM discounts WHERE store_id = ? AND mode = ? AND code = ? LIMIT 1');
            $stmt->execute([$storeId, 'voucher', $code]);
            $disc = $stmt->fetch();

            if (!$disc || (int) $disc['is_active'] !== 1) {
                Response::error(422, 'INVALID_DISCOUNT_CODE', 'Discount code is invalid or inactive.');
            }
            if (!self::isWithinSchedule($disc, $now)) {
                Response::error(422, 'DISCOUNT_EXPIRED', 'Discount code is not active for the current date.');
            }
            if ($disc['max_uses'] !== null && (int) $disc['uses_count'] >= (int) $disc['max_uses']) {
                Response::error(422, 'DISCOUNT_LIMIT_REACHED', 'Discount code usage limit has been reached.');
            }
            if ($subtotalMinor < (int) $disc['min_spend_minor']) {
                Response::error(
                    422,
                    'DISCOUNT_MIN_SPEND',
                    sprintf('Minimum spend of ₦%s required for this code.', number_format(((int) $disc['min_spend_minor']) / 100, 2))
                );
            }
            if (!self::matchesScope($disc, $resolvedItems)) {
                Response::error(422, 'DISCOUNT_SCOPE_MISMATCH', 'Discount code does not apply to items in your cart.');
            }
            $selectedDiscount = $disc;
        } else {
            // Check automatic discounts and pick the largest eligible saving
            $stmt = $pdo->prepare('SELECT * FROM discounts WHERE store_id = ? AND mode = ? AND is_active = 1');
            $stmt->execute([$storeId, 'automatic']);
            $bestSavings = 0;

            foreach ($stmt->fetchAll() as $disc) {
                if (!self::isWithinSchedule($disc, $now)) {
                    continue;
                }
                if ($disc['max_uses'] !== null && (int) $disc['uses_count'] >= (int) $disc['max_uses']) {
                    continue;
                }
                if ($subtotalMinor < (int) $disc['min_spend_minor']) {
                    continue;
                }
                if (!self::matchesScope($disc, $resolvedItems)) {
                    continue;
                }
                $saving = self::computeSaving($disc, $subtotalMinor, $shippingMinor);
                if ($saving > $bestSavings) {
                    $bestSavings = $saving;
                    $selectedDiscount = $disc;
                }
            }
        }

        if (!$selectedDiscount) {
            return [
                'discount_id' => null,
                'code' => null,
                'discount_minor' => 0,
                'shipping_waived_minor' => 0,
            ];
        }

        $saving = self::computeSaving($selectedDiscount, $subtotalMinor, $shippingMinor);
        $isFreeShipping = $selectedDiscount['type'] === 'free_shipping';

        return [
            'discount_id' => $selectedDiscount['id'],
            'code' => $selectedDiscount['code'],
            'type' => $selectedDiscount['type'],
            'discount_minor' => $isFreeShipping ? 0 : $saving,
            'shipping_waived_minor' => $isFreeShipping ? $saving : 0,
        ];
    }

    public static function recordRedemption(PDO $pdo, string $storeId, ?string $discountId, string $orderId, string $customerId, int $totalSavedMinor): void
    {
        if (!$discountId || $totalSavedMinor <= 0) {
            return;
        }

        $pdo->prepare('UPDATE discounts SET uses_count = uses_count + 1, updated_at = ? WHERE id = ? AND store_id = ?')
            ->execute([gmdate('Y-m-d H:i:s'), $discountId, $storeId]);

        $pdo->prepare(
            'INSERT INTO discount_redemptions (id, store_id, discount_id, order_id, customer_id, discount_minor, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([Uuid::v4(), $storeId, $discountId, $orderId, $customerId, $totalSavedMinor, gmdate('Y-m-d H:i:s')]);
    }

    private static function computeSaving(array $disc, int $subtotalMinor, int $shippingMinor): int
    {
        $val = (int) $disc['value'];
        switch ($disc['type']) {
            case 'percent':
                $pct = max(0, min(100, $val));
                return min($subtotalMinor, (int) floor(($subtotalMinor * $pct) / 100));
            case 'fixed':
                return min($subtotalMinor, max(0, $val));
            case 'free_shipping':
                return max(0, $shippingMinor);
            default:
                return 0;
        }
    }

    private static function isWithinSchedule(array $disc, string $now): bool
    {
        if (!empty($disc['starts_at']) && $disc['starts_at'] > $now) {
            return false;
        }
        if (!empty($disc['ends_at']) && $disc['ends_at'] < $now) {
            return false;
        }
        return true;
    }

    private static function matchesScope(array $disc, array $resolvedItems): bool
    {
        if (empty($disc['scope_json'])) {
            return true;
        }
        $scope = json_decode((string) $disc['scope_json'], true);
        if (!is_array($scope) || empty($scope['product_ids'])) {
            return true;
        }
        $allowedIds = array_map('strval', (array) $scope['product_ids']);
        foreach ($resolvedItems as $item) {
            if (in_array((string) $item['product_id'], $allowedIds, true)) {
                return true;
            }
        }
        return false;
    }
}
