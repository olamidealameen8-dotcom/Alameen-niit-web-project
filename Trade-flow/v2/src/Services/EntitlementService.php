<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use PDO;
use TradeFlow\Core\Response;

/**
 * Entitlement Policy Resolver (Spec Section 4.3 & Rule #5).
 * Resolves plan_tier + active store_boosts into limits and feature flags,
 * and enforces limits server-side before resource creation.
 */
final class EntitlementService
{
    private const PLAN_MATRIX = [
        'free' => [
            'limits' => [
                'max_products' => 10,
                'max_images_per_product' => 2,
                'max_staff' => 1,
            ],
            'features' => [
                'custom_domain' => false,
                'manual_bank_transfer' => false,
                'advanced_analytics' => false,
                'shoppable_gallery' => false,
                'shipbubble_logistics' => false,
                'abandoned_cart_recovery' => false,
                'ai_magic_setup' => true,
                'ai_store_manager' => false,
            ],
        ],
        'pro' => [
            'limits' => [
                'max_products' => 250,
                'max_images_per_product' => 6,
                'max_staff' => 5,
            ],
            'features' => [
                'custom_domain' => true,
                'manual_bank_transfer' => true,
                'advanced_analytics' => true,
                'shoppable_gallery' => true,
                'shipbubble_logistics' => false,
                'abandoned_cart_recovery' => false,
                'ai_magic_setup' => true,
                'ai_store_manager' => true,
            ],
        ],
        'elite' => [
            'limits' => [
                'max_products' => 10000,
                'max_images_per_product' => 12,
                'max_staff' => 25,
            ],
            'features' => [
                'custom_domain' => true,
                'manual_bank_transfer' => true,
                'advanced_analytics' => true,
                'shoppable_gallery' => true,
                'shipbubble_logistics' => true,
                'abandoned_cart_recovery' => true,
                'ai_magic_setup' => true,
                'ai_store_manager' => true,
            ],
        ],
    ];

    public static function resolve(PDO $pdo, array $store): array
    {
        $tier = strtolower((string) ($store['plan_tier'] ?? 'free'));
        $base = self::PLAN_MATRIX[$tier] ?? self::PLAN_MATRIX['free'];

        $stmt = $pdo->prepare(
            'SELECT boost_key, expires_at FROM store_boosts WHERE store_id = ? AND status = ?'
        );
        $stmt->execute([$store['id'], 'active']);
        $rows = $stmt->fetchAll();

        $now = gmdate('Y-m-d H:i:s');
        $activeBoosts = [];
        $features = $base['features'];

        foreach ($rows as $row) {
            if (!empty($row['expires_at']) && $row['expires_at'] < $now) {
                continue;
            }
            $key = (string) $row['boost_key'];
            $activeBoosts[] = $key;
            if (array_key_exists($key, $features)) {
                $features[$key] = true;
            }
            if ($key === 'abandoned_cart') {
                $features['abandoned_cart_recovery'] = true;
            }
            if ($key === 'shipbubble') {
                $features['shipbubble_logistics'] = true;
            }
        }

        return [
            'plan_tier' => $tier,
            'active_boosts' => array_values(array_unique($activeBoosts)),
            'limits' => $base['limits'],
            'features' => $features,
        ];
    }

    public static function requireFeature(array $entitlements, string $featureKey): void
    {
        if (empty($entitlements['features'][$featureKey])) {
            Response::error(
                403,
                'ENTITLEMENT_REQUIRED',
                sprintf('Feature "%s" requires a plan upgrade or active Boost.', $featureKey),
                ['required_feature' => $featureKey, 'plan_tier' => $entitlements['plan_tier']]
            );
        }
    }

    public static function requireProductQuota(PDO $pdo, string $storeId, array $entitlements): void
    {
        $max = (int) ($entitlements['limits']['max_products'] ?? 10);
        $stmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM products WHERE store_id = ? AND status != ?');
        $stmt->execute([$storeId, 'archived']);
        $count = (int) ($stmt->fetchColumn() ?: 0);

        if ($count >= $max) {
            Response::error(
                403,
                'PLAN_LIMIT_REACHED',
                sprintf('Product limit reached (%d/%d on %s plan). Upgrade plan to add more products.', $count, $max, $entitlements['plan_tier']),
                ['limit' => 'max_products', 'current' => $count, 'max' => $max]
            );
        }
    }

    public static function requireProductImagesQuota(int $imageCount, array $entitlements): void
    {
        $max = (int) ($entitlements['limits']['max_images_per_product'] ?? 2);
        if ($imageCount > $max) {
            Response::error(
                403,
                'PLAN_LIMIT_REACHED',
                sprintf('Too many product images (%d). Your %s plan allows up to %d images per product.', $imageCount, $entitlements['plan_tier'], $max),
                ['limit' => 'max_images_per_product', 'requested' => $imageCount, 'max' => $max]
            );
        }
    }
}
