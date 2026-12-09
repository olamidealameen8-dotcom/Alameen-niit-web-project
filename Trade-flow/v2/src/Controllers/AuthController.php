<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Jwt;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\OnboardingService;

final class AuthController
{
    public static function register(Request $request, PDO $pdo, array $config): never
    {
        $email = strtolower(trim((string) $request->input('email', '')));
        $password = (string) $request->input('password', '');
        $fullName = trim((string) $request->input('full_name', ''));
        $phone = trim((string) $request->input('phone', ''));
        $storeName = trim((string) $request->input('store_name', ''));
        $requestedSlug = trim((string) $request->input('store_slug', ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error(422, 'VALIDATION_ERROR', 'A valid email address is required.');
        }
        if (strlen($password) < 8) {
            Response::error(422, 'VALIDATION_ERROR', 'Password must be at least 8 characters.');
        }
        if ($fullName === '') {
            Response::error(422, 'VALIDATION_ERROR', 'full_name is required.');
        }
        if ($storeName === '') {
            $storeName = $fullName . "'s Store";
        }

        // Check existing email
        $checkEmail = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $checkEmail->execute([$email]);
        if ($checkEmail->fetch()) {
            Response::error(409, 'EMAIL_EXISTS', 'An account with this email already exists.');
        }

        // Resolve unique store slug
        $slug = Uuid::slugify($requestedSlug !== '' ? $requestedSlug : $storeName);
        $checkSlug = $pdo->prepare('SELECT id FROM stores WHERE slug = ? LIMIT 1');
        $checkSlug->execute([$slug]);
        if ($checkSlug->fetch()) {
            if ($requestedSlug !== '') {
                Response::error(409, 'SLUG_EXISTS', 'That store subdomain slug is already taken.');
            }
            $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        }

        $userId = Uuid::v4();
        $storeId = Uuid::v4();
        $subId = Uuid::v4();
        $notifId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $passwordHash = password_hash($password, PASSWORD_BCRYPT);

        $defaultOnboarding = json_encode(OnboardingService::defaultSteps(), JSON_THROW_ON_ERROR);
        $defaultQuickActions = json_encode(OnboardingService::defaultQuickActions(), JSON_THROW_ON_ERROR);
        $defaultFeeSplit = json_encode(['mode' => 'customer_100', 'custom_pct' => 0], JSON_THROW_ON_ERROR);
        $ownerPermissions = json_encode(['*'], JSON_THROW_ON_ERROR);
        $defaultTheme = json_encode(StorefrontController::defaultDraftConfig($storeName), JSON_THROW_ON_ERROR);

        $ownReferralCode = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $slug) ?: 'TF', 0, 6))
            . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));

        $incomingRefCode = strtoupper(trim((string) $request->input('referral_code', '')));
        $referredByStoreId = null;
        if ($incomingRefCode !== '') {
            $refStmt = $pdo->prepare('SELECT id FROM stores WHERE referral_code = ? LIMIT 1');
            $refStmt->execute([$incomingRefCode]);
            $foundRef = $refStmt->fetchColumn();
            if ($foundRef) {
                $referredByStoreId = (string) $foundRef;
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO users (id, email, password_hash, full_name, phone, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$userId, $email, $passwordHash, $fullName, $phone ?: null, $now, $now]);

            $pdo->prepare(
                'INSERT INTO stores (id, owner_id, slug, name, currency_code, is_website_active, onboarding_steps, quick_actions, fee_split_policy, plan_tier, referred_by_store_id, referral_code, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$storeId, $userId, $slug, $storeName, 'NGN', 1, $defaultOnboarding, $defaultQuickActions, $defaultFeeSplit, 'free', $referredByStoreId, $ownReferralCode, $now, $now]);

            if ($referredByStoreId !== null) {
                $pdo->prepare(
                    'INSERT INTO referrals (id, referrer_store_id, referred_store_id, referral_code, commission_bps, expires_at, created_at)
                     VALUES (?, ?, ?, ?, 2000, ?, ?)'
                )->execute([Uuid::v4(), $referredByStoreId, $storeId, $incomingRefCode, gmdate('Y-m-d H:i:s', strtotime('+12 months')), $now]);
            }

            $pdo->prepare(
                'INSERT INTO store_members (store_id, user_id, role, permissions, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$storeId, $userId, 'owner', $ownerPermissions, 'active', $now, $now]);

            $pdo->prepare(
                'INSERT INTO store_subscriptions (id, store_id, plan_tier, status, current_period_start, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$subId, $storeId, 'free', 'active', $now, $now, $now]);

            $pdo->prepare(
                'INSERT INTO storefront_configs (store_id, draft_config, published_config, published_version, social_links, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$storeId, $defaultTheme, null, 0, json_encode(new \stdClass()), $now]);

            $pdo->prepare(
                'INSERT INTO store_notifications (id, store_id, type, category, title, message, is_read, action_url, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $notifId,
                $storeId,
                'welcome',
                'system',
                'Welcome to TradeFlow v2!',
                "Your store {$storeName} ({$slug}." . ($config['base_domain'] ?? 'tradeflow.app') . ') is ready. Complete the 5-step checklist to launch.',
                0,
                '/dashboard/onboarding',
                $now,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(500, 'REGISTRATION_FAILED', 'Could not complete registration: ' . $e->getMessage());
        }

        $token = Jwt::encode(
            ['sub' => $userId, 'email' => $email],
            $config['jwt']['secret'],
            (int) $config['jwt']['ttl_seconds'],
            $config['jwt']['issuer']
        );

        $storePayload = [
            'id' => $storeId,
            'slug' => $slug,
            'name' => $storeName,
            'currency_code' => 'NGN',
            'plan_tier' => 'free',
            'role' => 'owner',
            'subdomain_url' => 'https://' . $slug . '.' . ($config['base_domain'] ?? 'tradeflow.app'),
        ];

        Response::created('Merchant account and default store created.', [
            'token' => $token,
            'user' => [
                'id' => $userId,
                'email' => $email,
                'full_name' => $fullName,
                'phone' => $phone ?: null,
            ],
            'store' => $storePayload,
            'stores' => [$storePayload],
        ]);
    }

    public static function login(Request $request, PDO $pdo, array $config): never
    {
        $email = strtolower(trim((string) $request->input('email', '')));
        $password = (string) $request->input('password', '');

        if ($email === '' || $password === '') {
            Response::error(422, 'VALIDATION_ERROR', 'Email and password are required.');
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, (string) $user['password_hash'])) {
            Response::error(401, 'INVALID_CREDENTIALS', 'Invalid email or password.');
        }

        $storesStmt = $pdo->prepare(
            'SELECT s.id, s.slug, s.name, s.currency_code, s.plan_tier, s.is_website_active, sm.role
             FROM stores s
             INNER JOIN store_members sm ON sm.store_id = s.id
             WHERE sm.user_id = ? AND sm.status = ?
             ORDER BY s.created_at ASC'
        );
        $storesStmt->execute([$user['id'], 'active']);
        $stores = $storesStmt->fetchAll();

        $baseDomain = $config['base_domain'] ?? 'tradeflow.app';
        foreach ($stores as &$s) {
            $s['is_website_active'] = (bool) $s['is_website_active'];
            $s['subdomain_url'] = 'https://' . $s['slug'] . '.' . $baseDomain;
        }
        unset($s);

        $token = Jwt::encode(
            ['sub' => $user['id'], 'email' => $user['email']],
            $config['jwt']['secret'],
            (int) $config['jwt']['ttl_seconds'],
            $config['jwt']['issuer']
        );

        Response::ok('Login successful.', [
            'token' => $token,
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'full_name' => $user['full_name'],
                'phone' => $user['phone'],
                'avatar_url' => $user['avatar_url'],
            ],
            'active_store' => $stores[0] ?? null,
            'stores' => $stores,
        ]);
    }
}
