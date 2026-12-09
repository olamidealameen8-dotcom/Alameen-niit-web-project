<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\EntitlementService;

final class GrowthController
{
    private const BOOST_CATALOG = [
        'abandoned_cart' => ['name' => 'Abandoned Cart Recovery', 'price_minor' => 300000, 'description' => 'Automated +1h/+24h email & WhatsApp recovery reminders'],
        'shipbubble' => ['name' => 'Shipbubble Logistics', 'price_minor' => 500000, 'description' => 'Automated courier dispatch & live shipping rates'],
        'blog' => ['name' => 'Storefront Blog & Lookbook', 'price_minor' => 250000, 'description' => 'Publish SEO articles and shoppable editorial stories'],
        'meta_pixel' => ['name' => 'Meta Pixel & Conversions API', 'price_minor' => 200000, 'description' => 'Track add_to_cart & purchases for Instagram/Facebook ads'],
        'manual_bank_transfer' => ['name' => 'Manual Bank Transfer Receipts', 'price_minor' => 200000, 'description' => 'Accept direct transfer proofs with approval workflow'],
        'shoppable_gallery' => ['name' => 'Shoppable Lookbook Gallery', 'price_minor' => 350000, 'description' => 'Tag products directly inside lifestyle photos'],
        'custom_domain' => ['name' => 'Custom Domain + SSL', 'price_minor' => 400000, 'description' => 'Connect yourbrand.com with automatic TLS'],
        'advanced_analytics' => ['name' => 'Pro Funnel Analytics', 'price_minor' => 350000, 'description' => 'Full conversion funnel, search terms & traffic breakdown'],
    ];

    public static function referrals(PDO $pdo, array $activeStore): never
    {
        $code = (string) ($activeStore['referral_code'] ?? '');
        if ($code === '') {
            $code = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', (string) $activeStore['slug']) ?: 'TF', 0, 6))
                . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            $pdo->prepare('UPDATE stores SET referral_code = ?, updated_at = ? WHERE id = ?')
                ->execute([$code, gmdate('Y-m-d H:i:s'), $activeStore['id']]);
        }

        $refStmt = $pdo->prepare(
            'SELECT r.id, r.referred_store_id, r.commission_bps, r.expires_at, r.created_at, s.name AS store_name, s.slug AS store_slug, s.plan_tier
             FROM referrals r
             INNER JOIN stores s ON s.id = r.referred_store_id
             WHERE r.referrer_store_id = ?
             ORDER BY r.created_at DESC'
        );
        $refStmt->execute([$activeStore['id']]);
        $referred = $refStmt->fetchAll();

        $commStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(le.amount_minor), 0)
             FROM ledger_entries le
             INNER JOIN ledger_accounts la ON la.id = le.account_id
             WHERE le.store_id = ? AND la.account_type = 'merchant_available' AND le.direction = 'credit'
               AND le.ref_type IN ('order_payment', 'invoice_payment')"
        );
        $commStmt->execute([$activeStore['id']]);
        $commissionEarnedMinor = (int) ($commStmt->fetchColumn() ?: 0);

        Response::ok('Referrals fetched.', [
            'referral_code' => $code,
            'share_url' => 'https://app.tradeflow.app/register?ref=' . urlencode($code),
            'commission_rate_pct' => 20,
            'total_commission_earned_minor' => $commissionEarnedMinor,
            'referred_stores' => $referred,
        ]);
    }

    public static function listBoosts(PDO $pdo, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);

        $stmt = $pdo->prepare('SELECT boost_key, status, activated_at, expires_at FROM store_boosts WHERE store_id = ?');
        $stmt->execute([$activeStore['id']]);
        $existing = [];
        foreach ($stmt->fetchAll() as $row) {
            $existing[$row['boost_key']] = $row;
        }

        $catalog = [];
        foreach (self::BOOST_CATALOG as $key => $meta) {
            $row = $existing[$key] ?? null;
            $catalog[] = [
                'key' => $key,
                'name' => $meta['name'],
                'description' => $meta['description'],
                'price_minor' => $meta['price_minor'],
                'is_active' => $row !== null && $row['status'] === 'active',
                'activated_at' => $row['activated_at'] ?? null,
                'expires_at' => $row['expires_at'] ?? null,
            ];
        }

        Response::ok('Boosts marketplace fetched.', [
            'plan_tier' => $entitlements['plan_tier'],
            'entitlements' => $entitlements,
            'boosts' => $catalog,
        ]);
    }

    public static function activateBoost(Request $request, PDO $pdo, array $user, array $activeStore, string $boostKey): never
    {
        if (!isset(self::BOOST_CATALOG[$boostKey])) {
            Response::error(404, 'BOOST_NOT_FOUND', "Unknown boost key '$boostKey'.");
        }

        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:s', strtotime('+30 days'));

        $chk = $pdo->prepare('SELECT id FROM store_boosts WHERE store_id = ? AND boost_key = ? LIMIT 1');
        $chk->execute([$activeStore['id'], $boostKey]);
        $existingId = $chk->fetchColumn();

        if ($existingId) {
            $pdo->prepare('UPDATE store_boosts SET status = ?, activated_at = ?, expires_at = ? WHERE id = ? AND store_id = ?')
                ->execute(['active', $now, $expiresAt, $existingId, $activeStore['id']]);
        } else {
            $pdo->prepare('INSERT INTO store_boosts (id, store_id, boost_key, status, activated_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([Uuid::v4(), $activeStore['id'], $boostKey, 'active', $now, $expiresAt]);
        }

        $pdo->prepare(
            'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'boost.activated', 'store_boost', $boostKey, json_encode(['expires_at' => $expiresAt]), $request->ip(), $now]);

        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        Response::ok("Boost '$boostKey' activated.", [
            'boost_key' => $boostKey,
            'expires_at' => $expiresAt,
            'entitlements' => $entitlements,
        ]);
    }

    public static function upgradePlan(Request $request, PDO $pdo, array $user, array $activeStore): never
    {
        $tier = strtolower(trim((string) $request->input('plan_tier', '')));
        if (!in_array($tier, ['free', 'pro', 'elite'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'plan_tier must be free, pro, or elite.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $periodEnd = $tier === 'free' ? null : gmdate('Y-m-d H:i:s', strtotime('+30 days'));

        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE stores SET plan_tier = ?, updated_at = ? WHERE id = ?')
                ->execute([$tier, $now, $activeStore['id']]);

            $pdo->prepare('UPDATE store_subscriptions SET status = ?, updated_at = ? WHERE store_id = ? AND status = ?')
                ->execute(['expired', $now, $activeStore['id'], 'active']);

            $pdo->prepare(
                'INSERT INTO store_subscriptions (id, store_id, plan_tier, status, gateway_provider, current_period_start, current_period_end, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([Uuid::v4(), $activeStore['id'], $tier, 'active', 'paystack', $now, $periodEnd, $now, $now]);

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'plan.changed', 'store', $activeStore['id'], json_encode(['plan_tier' => $tier]), $request->ip(), $now]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(500, 'PLAN_UPDATE_FAILED', 'Failed to update plan: ' . $e->getMessage());
        }

        $activeStore['plan_tier'] = $tier;
        $entitlements = EntitlementService::resolve($pdo, $activeStore);

        Response::ok("Store plan updated to '$tier'.", [
            'plan_tier' => $tier,
            'entitlements' => $entitlements,
        ]);
    }

    public static function listTeam(PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare(
            'SELECT sm.user_id, sm.role, sm.permissions, sm.status, sm.created_at, u.email, u.full_name, u.avatar_url
             FROM store_members sm
             INNER JOIN users u ON u.id = sm.user_id
             WHERE sm.store_id = ?
             ORDER BY sm.created_at ASC'
        );
        $stmt->execute([$activeStore['id']]);
        $members = $stmt->fetchAll();

        foreach ($members as &$m) {
            $m['permissions'] = json_decode((string) $m['permissions'], true) ?: [];
        }
        unset($m);

        Response::ok('Team members fetched.', $members);
    }

    public static function inviteTeamMember(Request $request, PDO $pdo, array $user, array $activeStore): never
    {
        if (!in_array($activeStore['member_role'], ['owner', 'admin'], true)) {
            Response::error(403, 'RBAC_FORBIDDEN', 'Only store owners or admins can invite team members.');
        }

        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        $maxStaff = (int) ($entitlements['limits']['max_staff'] ?? 1);

        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM store_members WHERE store_id = ? AND status IN ('active', 'invited')");
        $cntStmt->execute([$activeStore['id']]);
        $currentCount = (int) ($cntStmt->fetchColumn() ?: 0);

        if ($currentCount >= $maxStaff) {
            Response::error(
                403,
                'PLAN_LIMIT_REACHED',
                sprintf('Team member limit reached (%d/%d on %s plan). Upgrade plan to invite more staff.', $currentCount, $maxStaff, $entitlements['plan_tier'])
            );
        }

        $email = strtolower(trim((string) $request->input('email', '')));
        $fullName = trim((string) $request->input('full_name', 'Team Member'));
        $role = strtolower(trim((string) $request->input('role', 'staff')));
        $permissions = $request->input('permissions', ['orders.read', 'products.read']);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error(422, 'VALIDATION_ERROR', 'Valid email is required.');
        }
        if (!in_array($role, ['admin', 'staff'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'role must be "admin" or "staff".');
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $uStmt = $pdo->prepare('SELECT id, full_name FROM users WHERE email = ? LIMIT 1');
            $uStmt->execute([$email]);
            $existingUser = $uStmt->fetch();

            if ($existingUser) {
                $targetUserId = (string) $existingUser['id'];
            } else {
                $targetUserId = Uuid::v4();
                $tempHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
                $pdo->prepare(
                    'INSERT INTO users (id, email, password_hash, full_name, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$targetUserId, $email, $tempHash, $fullName, $now, $now]);
            }

            $mChk = $pdo->prepare('SELECT user_id FROM store_members WHERE store_id = ? AND user_id = ? LIMIT 1');
            $mChk->execute([$activeStore['id'], $targetUserId]);
            if ($mChk->fetch()) {
                $pdo->rollBack();
                Response::error(409, 'MEMBER_ALREADY_EXISTS', 'User is already a member of this store.');
            }

            $permJson = json_encode(is_array($permissions) ? $permissions : [], JSON_THROW_ON_ERROR);
            $pdo->prepare(
                'INSERT INTO store_members (store_id, user_id, role, permissions, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$activeStore['id'], $targetUserId, $role, $permJson, 'active', $now, $now]);

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'team.invited', 'user', $targetUserId, json_encode(['email' => $email, 'role' => $role]), $request->ip(), $now]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'TEAM_INVITE_FAILED', 'Failed to invite team member: ' . $e->getMessage());
        }

        Response::created('Team member added.', [
            'user_id' => $targetUserId,
            'email' => $email,
            'full_name' => $existingUser['full_name'] ?? $fullName,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    public static function updateTeamMember(Request $request, PDO $pdo, array $user, array $activeStore, string $targetUserId): never
    {
        if (!in_array($activeStore['member_role'], ['owner', 'admin'], true)) {
            Response::error(403, 'RBAC_FORBIDDEN', 'Only owners or admins can update team roles.');
        }

        $stmt = $pdo->prepare('SELECT * FROM store_members WHERE store_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$activeStore['id'], $targetUserId]);
        $member = $stmt->fetch();
        if (!$member) {
            Response::error(404, 'MEMBER_NOT_FOUND', 'Team member not found.');
        }
        if ($member['role'] === 'owner') {
            Response::error(403, 'CANNOT_MODIFY_OWNER', 'Store owner role cannot be modified.');
        }

        $role = strtolower(trim((string) $request->input('role', $member['role'])));
        $status = strtolower(trim((string) $request->input('status', $member['status'])));
        if (!in_array($role, ['admin', 'staff'], true) || !in_array($status, ['active', 'suspended'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'Invalid role or status.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('UPDATE store_members SET role = ?, status = ?, updated_at = ? WHERE store_id = ? AND user_id = ?')
            ->execute([$role, $status, $now, $activeStore['id'], $targetUserId]);

        $pdo->prepare(
            'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'team.role_updated', 'user', $targetUserId, json_encode(['role' => $role, 'status' => $status]), $request->ip(), $now]);

        Response::ok('Team member updated.', [
            'user_id' => $targetUserId,
            'role' => $role,
            'status' => $status,
        ]);
    }
}
