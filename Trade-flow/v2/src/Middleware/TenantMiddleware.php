<?php
declare(strict_types=1);

namespace TradeFlow\Middleware;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

/**
 * Tenant Resolution Rules (Spec Section 02):
 * - Merchant APIs (/v1/merchant/*): Resolve store_id from verified JWT + X-Store-Id header,
 *   checking active membership in store_members.
 * - Storefront APIs (/v1/storefront/*): Resolve store_id from request Host header
 *   (custom domain or <slug>.tradeflow.app), with ?slug= query fallback for local dev/preview.
 */
final class TenantMiddleware
{
    public static function requireMerchantStore(Request $request, PDO $pdo, array $user): array
    {
        $storeId = $request->header('x-store-id');
        if (!$storeId || !Uuid::isValid($storeId)) {
            Response::error(400, 'MISSING_STORE_ID', 'Valid X-Store-Id UUID header is required for merchant routes.');
        }

        $stmt = $pdo->prepare(
            'SELECT s.*, sm.role AS member_role, sm.permissions AS member_permissions, sm.status AS member_status
             FROM stores s
             INNER JOIN store_members sm ON sm.store_id = s.id AND sm.user_id = ?
             WHERE s.id = ? AND sm.status = ?
             LIMIT 1'
        );
        $stmt->execute([$user['id'], $storeId, 'active']);
        $store = $stmt->fetch();

        if (!$store) {
            // Return 403/404 consistently without leaking whether another merchant store exists
            Response::error(403, 'FORBIDDEN_TENANT', 'You do not have access to the requested store.');
        }

        return $store;
    }

    public static function resolveStorefront(Request $request, PDO $pdo, array $config): array
    {
        $slugParam = trim((string) ($request->query('slug') ?? ''));
        $host = $request->host();
        $baseDomain = strtolower((string) ($config['base_domain'] ?? 'tradeflow.app'));

        $store = null;

        // 1. Custom domain lookup (store_domains) when host is not localhost/API host
        if ($host !== '' && $host !== 'localhost' && $host !== '127.0.0.1' && !str_ends_with($host, '.' . $baseDomain)) {
            $stmt = $pdo->prepare(
                'SELECT s.*
                 FROM stores s
                 INNER JOIN store_domains sd ON sd.store_id = s.id
                 WHERE sd.domain = ? AND sd.ssl_status IN (?, ?)
                 LIMIT 1'
            );
            $stmt->execute([$host, 'verified', 'active']);
            $store = $stmt->fetch() ?: null;
        }

        // 2. Subdomain lookup (<slug>.tradeflow.app)
        if (!$store && $host !== '' && str_ends_with($host, '.' . $baseDomain)) {
            $sub = substr($host, 0, -strlen('.' . $baseDomain));
            if ($sub !== '' && $sub !== 'app' && $sub !== 'api' && $sub !== 'pay' && $sub !== 'www') {
                $stmt = $pdo->prepare('SELECT * FROM stores WHERE slug = ? LIMIT 1');
                $stmt->execute([$sub]);
                $store = $stmt->fetch() ?: null;
            }
        }

        // 3. Explicit slug query fallback (?slug=my-shop) for local testing or SPA preview
        if (!$store && $slugParam !== '') {
            $stmt = $pdo->prepare('SELECT * FROM stores WHERE slug = ? LIMIT 1');
            $stmt->execute([$slugParam]);
            $store = $stmt->fetch() ?: null;
        }

        if (!$store) {
            Response::error(404, 'STOREFRONT_NOT_FOUND', 'Storefront could not be resolved from Host or slug.');
        }

        if ((int) $store['is_website_active'] !== 1) {
            Response::error(403, 'STOREFRONT_INACTIVE', 'This storefront is currently inactive.');
        }

        return $store;
    }
}
