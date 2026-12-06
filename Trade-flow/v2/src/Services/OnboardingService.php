<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use PDO;

/**
 * Computes and persists the 5-step Merchant Onboarding checklist for GET /v1/merchant/bootstrap.
 */
final class OnboardingService
{
    public static function defaultSteps(): array
    {
        return [
            'account_created' => true,
            'first_category_added' => false,
            'first_product_added' => false,
            'storefront_customized' => false,
            'storefront_published' => false,
        ];
    }

    public static function defaultQuickActions(): array
    {
        return [
            'add_product',
            'customize_storefront',
            'create_payment_link',
            'share_store_url',
            'view_orders',
        ];
    }

    public static function computeSteps(PDO $pdo, array $store): array
    {
        $stored = json_decode((string) ($store['onboarding_steps'] ?? '{}'), true);
        if (!is_array($stored)) {
            $stored = [];
        }

        $catStmt = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE store_id = ?');
        $catStmt->execute([$store['id']]);
        $hasCategory = ((int) $catStmt->fetchColumn()) > 0;

        $prodStmt = $pdo->prepare('SELECT COUNT(*) FROM products WHERE store_id = ?');
        $prodStmt->execute([$store['id']]);
        $hasProduct = ((int) $prodStmt->fetchColumn()) > 0;

        $sfStmt = $pdo->prepare('SELECT published_version FROM storefront_configs WHERE store_id = ? LIMIT 1');
        $sfStmt->execute([$store['id']]);
        $publishedVersion = (int) ($sfStmt->fetchColumn() ?: 0);

        $steps = [
            'account_created' => true,
            'first_category_added' => $hasCategory || !empty($stored['first_category_added']),
            'first_product_added' => $hasProduct || !empty($stored['first_product_added']),
            'storefront_customized' => !empty($stored['storefront_customized']),
            'storefront_published' => $publishedVersion > 0 || !empty($stored['storefront_published']),
        ];

        $completedCount = count(array_filter($steps));
        $totalSteps = count($steps);

        return [
            'steps' => $steps,
            'completed_count' => $completedCount,
            'total_steps' => $totalSteps,
            'percent_complete' => (int) round(($completedCount / $totalSteps) * 100),
        ];
    }
}
