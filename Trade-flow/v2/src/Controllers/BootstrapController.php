<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Services\EntitlementService;
use TradeFlow\Services\OnboardingService;

final class BootstrapController
{
    public static function bootstrap(Request $request, PDO $pdo, array $config, array $user, array $activeStore): never
    {
        $baseDomain = $config['base_domain'] ?? 'tradeflow.app';

        $storesStmt = $pdo->prepare(
            'SELECT s.id, s.slug, s.name, s.currency_code, s.plan_tier, s.is_website_active, sm.role
             FROM stores s
             INNER JOIN store_members sm ON sm.store_id = s.id
             WHERE sm.user_id = ? AND sm.status = ?
             ORDER BY s.created_at ASC'
        );
        $storesStmt->execute([$user['id'], 'active']);
        $stores = $storesStmt->fetchAll();
        foreach ($stores as &$s) {
            $s['is_website_active'] = (bool) $s['is_website_active'];
            $s['subdomain_url'] = 'https://' . $s['slug'] . '.' . $baseDomain;
        }
        unset($s);

        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        $onboarding = OnboardingService::computeSteps($pdo, $activeStore);

        $unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM store_notifications WHERE store_id = ? AND is_read = 0');
        $unreadStmt->execute([$activeStore['id']]);
        $unreadCount = (int) ($unreadStmt->fetchColumn() ?: 0);

        $notifStmt = $pdo->prepare(
            'SELECT id, type, category, title, message, is_read, action_url, created_at
             FROM store_notifications
             WHERE store_id = ?
             ORDER BY created_at DESC
             LIMIT 10'
        );
        $notifStmt->execute([$activeStore['id']]);
        $recentNotifications = $notifStmt->fetchAll();
        foreach ($recentNotifications as &$n) {
            $n['is_read'] = (bool) $n['is_read'];
        }
        unset($n);

        $quickActions = json_decode((string) ($activeStore['quick_actions'] ?? '[]'), true);
        if (!is_array($quickActions) || empty($quickActions)) {
            $quickActions = OnboardingService::defaultQuickActions();
        }

        $feeSplit = json_decode((string) ($activeStore['fee_split_policy'] ?? '{}'), true);
        if (!is_array($feeSplit) || empty($feeSplit)) {
            $feeSplit = ['mode' => 'customer_100', 'custom_pct' => 0];
        }

        Response::ok('Merchant bootstrap loaded.', [
            'user' => $user,
            'active_store' => [
                'id' => $activeStore['id'],
                'slug' => $activeStore['slug'],
                'name' => $activeStore['name'],
                'currency_code' => $activeStore['currency_code'],
                'is_website_active' => (bool) $activeStore['is_website_active'],
                'plan_tier' => $activeStore['plan_tier'],
                'role' => $activeStore['member_role'],
                'fee_split_policy' => $feeSplit,
                'subdomain_url' => 'https://' . $activeStore['slug'] . '.' . $baseDomain,
            ],
            'stores' => $stores,
            'onboarding' => $onboarding,
            'entitlements' => $entitlements,
            'quick_actions' => $quickActions,
            'notifications' => [
                'unread_count' => $unreadCount,
                'recent' => $recentNotifications,
            ],
        ]);
    }

    public static function updateQuickActions(Request $request, PDO $pdo, array $activeStore): never
    {
        $actions = $request->input('quick_actions');
        if (!is_array($actions) || empty($actions)) {
            Response::error(422, 'VALIDATION_ERROR', 'quick_actions must be a non-empty array of action keys.');
        }

        $clean = array_values(array_unique(array_map(
            static fn($item): string => trim((string) $item),
            $actions
        )));
        $clean = array_values(array_filter($clean, static fn(string $v): bool => $v !== ''));

        if (empty($clean)) {
            Response::error(422, 'VALIDATION_ERROR', 'quick_actions must contain valid string keys.');
        }

        $pdo->prepare('UPDATE stores SET quick_actions = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($clean, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'), $activeStore['id']]);

        Response::ok('Quick actions order updated.', [
            'quick_actions' => $clean,
        ]);
    }
}
