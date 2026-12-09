<?php
declare(strict_types=1);

use TradeFlow\Config\Database;
use TradeFlow\Controllers\AiController;
use TradeFlow\Controllers\AnalyticsController;
use TradeFlow\Controllers\AuthController;
use TradeFlow\Controllers\BootstrapController;
use TradeFlow\Controllers\CampaignController;
use TradeFlow\Controllers\CategoryController;
use TradeFlow\Controllers\CheckoutController;
use TradeFlow\Controllers\CustomerController;
use TradeFlow\Controllers\DiscountController;
use TradeFlow\Controllers\DomainController;
use TradeFlow\Controllers\FinanceController;
use TradeFlow\Controllers\GrowthController;
use TradeFlow\Controllers\InvoiceController;
use TradeFlow\Controllers\OrderController;
use TradeFlow\Controllers\PaymentLinkController;
use TradeFlow\Controllers\ProductController;
use TradeFlow\Controllers\SettingsController;
use TradeFlow\Controllers\ShippingZoneController;
use TradeFlow\Controllers\StorefrontController;
use TradeFlow\Controllers\SystemController;
use TradeFlow\Controllers\UploadController;
use TradeFlow\Controllers\WebhookController;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Middleware\AuthMiddleware;
use TradeFlow\Middleware\TenantMiddleware;

// CORS headers for React 19 SPA + Storefront Renderer
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Origin, X-Requested-With, X-Store-Id, Idempotency-Key, X-Migrate-Key');
header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Lightweight PSR-4 autoloader for TradeFlow\*
spl_autoload_register(static function (string $class): void {
    $prefix = 'TradeFlow\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $parts = explode('\\', $relative);
    if ($parts[0] === 'Config') {
        $file = __DIR__ . '/config/' . strtolower(implode('/', array_slice($parts, 1))) . '.php';
    } else {
        $file = __DIR__ . '/src/' . implode('/', $parts) . '.php';
    }
    if (is_file($file)) {
        require_once $file;
    }
});

$config = require __DIR__ . '/config/env.php';

try {
    $pdo = Database::connect($config);
} catch (Throwable $e) {
    Response::error(500, 'DB_CONNECTION_ERROR', 'Database connection failed: ' . $e->getMessage());
}

$request = Request::capture();
$method = $request->method();
$path = $request->path();

// ----------------------------------------------------------------------------
// Health Check & Token-Protected Schema Migrations / Cron
// ----------------------------------------------------------------------------
if ($method === 'GET' && ($path === '/' || $path === '/v1/health')) {
    Response::ok('TradeFlow v2 API is online.', [
        'version' => '2.0.0',
        'runtime' => 'PHP ' . PHP_VERSION,
        'phase' => 4,
    ]);
}

if ($method === 'POST' && $path === '/v1/system/migrate') {
    SystemController::migrate($request, $pdo, $config);
}

if ($method === 'POST' && $path === '/v1/system/cron/sweep-stock') {
    SystemController::runDailyAndSweeperCron($request, $pdo, $config);
}

if ($method === 'POST' && $path === '/v1/system/cron/hourly-rollup') {
    SystemController::runPhase4HourlyCron($request, $pdo, $config);
}

// ----------------------------------------------------------------------------
// Auth Routes
// ----------------------------------------------------------------------------
if ($method === 'POST' && $path === '/v1/auth/register') {
    AuthController::register($request, $pdo, $config);
}

if ($method === 'POST' && $path === '/v1/auth/login') {
    AuthController::login($request, $pdo, $config);
}

// ----------------------------------------------------------------------------
// Signed Local Direct Upload Route
// ----------------------------------------------------------------------------
if (($method === 'PUT' || $method === 'POST') && $path === '/v1/uploads/direct') {
    UploadController::directLocalUpload($request, $config);
}

// ----------------------------------------------------------------------------
// Public Storefront Routes (Tenant resolved from Host header or ?slug=)
// ----------------------------------------------------------------------------
if ($method === 'GET' && $path === '/v1/storefront/resolve') {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    StorefrontController::resolvePublic($pdo, $store, $config);
}

if ($method === 'GET' && $path === '/v1/storefront/catalog') {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    StorefrontController::publicCatalog($request, $pdo, $store);
}

if ($method === 'GET' && $path === '/v1/storefront/shipping-zones') {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    ShippingZoneController::index($pdo, $store, true);
}

if ($method === 'POST' && $path === '/v1/storefront/checkout') {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    CheckoutController::checkout($request, $pdo, $config, $store);
}

if ($method === 'GET' && $path === '/v1/storefront/downloads') {
    CheckoutController::downloadDigital($request, $pdo, $config);
}

if ($method === 'POST' && $path === '/v1/events') {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    AnalyticsController::ingestEvent($request, $pdo, $store);
}

if ($method === 'POST' && preg_match('#^/v1/storefront/orders/([0-9a-fA-F-]{36})/proof$#', $path, $m)) {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    CheckoutController::submitProof($request, $pdo, $store, $m[1]);
}

if ($method === 'GET' && preg_match('#^/v1/storefront/orders/([0-9a-fA-F-]{36})$#', $path, $m)) {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    CheckoutController::getPublicOrder($request, $pdo, $config, $store, $m[1]);
}

if (preg_match('#^/v1/storefront/products/([0-9a-fA-F-]{36})/reviews$#', $path, $m)) {
    $store = TenantMiddleware::resolveStorefront($request, $pdo, $config);
    if ($method === 'GET') {
        CustomerController::publicProductReviews($pdo, $store, $m[1]);
    }
    if ($method === 'POST') {
        CustomerController::submitPublicReview($request, $pdo, $store, $m[1]);
    }
}

// ----------------------------------------------------------------------------
// Hosted Payment Links (/v1/pay/:slug) & Public Invoices (/v1/invoices/:id)
// ----------------------------------------------------------------------------
if ($method === 'GET' && preg_match('#^/v1/pay/([a-zA-Z0-9-]+)$#', $path, $m)) {
    PaymentLinkController::resolvePublic($pdo, $m[1]);
}
if ($method === 'POST' && preg_match('#^/v1/pay/([a-zA-Z0-9-]+)/checkout$#', $path, $m)) {
    PaymentLinkController::checkoutPublic($request, $pdo, $config, $m[1]);
}
if ($method === 'GET' && preg_match('#^/v1/invoices/([0-9a-fA-F-]{36})$#', $path, $m)) {
    InvoiceController::getPublic($pdo, $m[1]);
}
if ($method === 'POST' && preg_match('#^/v1/invoices/([0-9a-fA-F-]{36})/pay$#', $path, $m)) {
    InvoiceController::payPublic($request, $pdo, $config, $m[1]);
}

// ----------------------------------------------------------------------------
// Payment Gateway Webhooks (HMAC-SHA512 Verified)
// ----------------------------------------------------------------------------
if ($method === 'POST' && preg_match('#^/v1/webhooks/([a-zA-Z0-9_-]+)$#', $path, $m)) {
    WebhookController::handle($request, $pdo, $config, $m[1]);
}

// ----------------------------------------------------------------------------
// Protected Merchant Routes (/v1/merchant/*) — Require Bearer JWT + X-Store-Id
// ----------------------------------------------------------------------------
if (str_starts_with($path, '/v1/merchant/')) {
    $user = AuthMiddleware::requireUser($request, $pdo, $config);
    $activeStore = TenantMiddleware::requireMerchantStore($request, $pdo, $user);

    // Bootstrap & Quick Actions
    if ($method === 'GET' && $path === '/v1/merchant/bootstrap') {
        BootstrapController::bootstrap($request, $pdo, $config, $user, $activeStore);
    }
    if ($method === 'PATCH' && $path === '/v1/merchant/quick-actions') {
        BootstrapController::updateQuickActions($request, $pdo, $activeStore);
    }

    // Categories
    if ($method === 'GET' && $path === '/v1/merchant/categories') {
        CategoryController::index($pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/categories') {
        CategoryController::create($request, $pdo, $activeStore);
    }

    // Products
    if ($method === 'GET' && $path === '/v1/merchant/products') {
        ProductController::index($request, $pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/products') {
        ProductController::create($request, $pdo, $activeStore);
    }
    if (preg_match('#^/v1/merchant/products/([0-9a-fA-F-]{36})$#', $path, $matches)) {
        $productId = $matches[1];
        if ($method === 'GET') {
            ProductController::show($pdo, $activeStore, $productId);
        }
        if ($method === 'PATCH') {
            ProductController::update($request, $pdo, $activeStore, $productId);
        }
        if ($method === 'DELETE') {
            ProductController::delete($pdo, $activeStore, $productId);
        }
    }

    // Presigned Media Uploads
    if ($method === 'POST' && $path === '/v1/merchant/uploads/presign') {
        UploadController::presign($request, $pdo, $config, $activeStore);
    }

    // Storefront Draft & Publish
    if ($method === 'GET' && $path === '/v1/merchant/storefront/draft') {
        StorefrontController::getDraft($pdo, $activeStore);
    }
    if ($method === 'PATCH' && $path === '/v1/merchant/storefront/draft') {
        StorefrontController::updateDraft($request, $pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/storefront/publish') {
        StorefrontController::publish($request, $pdo, $user, $activeStore);
    }

    // Shipping Zones
    if ($method === 'GET' && $path === '/v1/merchant/shipping-zones') {
        ShippingZoneController::index($pdo, $activeStore, false);
    }
    if ($method === 'POST' && $path === '/v1/merchant/shipping-zones') {
        ShippingZoneController::create($request, $pdo, $activeStore);
    }
    if (preg_match('#^/v1/merchant/shipping-zones/([0-9a-fA-F-]{36})$#', $path, $m)) {
        if ($method === 'PATCH') {
            ShippingZoneController::update($request, $pdo, $activeStore, $m[1]);
        }
        if ($method === 'DELETE') {
            ShippingZoneController::delete($pdo, $activeStore, $m[1]);
        }
    }

    // Orders & Manual Proof Review
    if ($method === 'GET' && $path === '/v1/merchant/orders') {
        OrderController::index($request, $pdo, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/orders/export') {
        OrderController::exportCsv($pdo, $activeStore);
    }
    if ($method === 'GET' && preg_match('#^/v1/merchant/orders/([0-9a-fA-F-]{36})$#', $path, $m)) {
        OrderController::show($pdo, $activeStore, $m[1]);
    }
    if ($method === 'PATCH' && preg_match('#^/v1/merchant/orders/([0-9a-fA-F-]{36})/status$#', $path, $m)) {
        OrderController::updateStatus($request, $pdo, $user, $activeStore, $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/v1/merchant/orders/([0-9a-fA-F-]{36})/proof/review$#', $path, $m)) {
        OrderController::reviewProof($request, $pdo, $user, $activeStore, $m[1]);
    }

    // Payment Settings & Fee-Split
    if ($method === 'PATCH' && $path === '/v1/merchant/settings/payments') {
        SettingsController::updatePayments($request, $pdo, $activeStore);
    }

    // Finances, Double-Entry Ledger & NUBAN Payouts
    if ($method === 'GET' && $path === '/v1/merchant/finances/wallet') {
        FinanceController::wallet($pdo, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/finances/transactions') {
        FinanceController::transactions($request, $pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/payouts/verify-nuban') {
        FinanceController::verifyNuban($request, $pdo, $config, $user, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/payouts/withdraw') {
        FinanceController::withdraw($request, $pdo, $config, $user, $activeStore);
    }

    // Payment Links
    if ($method === 'GET' && $path === '/v1/merchant/payment-links') {
        PaymentLinkController::index($pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/payment-links') {
        PaymentLinkController::create($request, $pdo, $activeStore);
    }
    if ($method === 'PATCH' && preg_match('#^/v1/merchant/payment-links/([0-9a-fA-F-]{36})$#', $path, $m)) {
        PaymentLinkController::update($request, $pdo, $activeStore, $m[1]);
    }

    // Invoices (Partial Deposits)
    if ($method === 'GET' && $path === '/v1/merchant/invoices') {
        InvoiceController::index($request, $pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/invoices') {
        InvoiceController::create($request, $pdo, $activeStore);
    }
    if ($method === 'GET' && preg_match('#^/v1/merchant/invoices/([0-9a-fA-F-]{36})$#', $path, $m)) {
        InvoiceController::showMerchant($pdo, $activeStore, $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/v1/merchant/invoices/([0-9a-fA-F-]{36})/send$#', $path, $m)) {
        InvoiceController::send($pdo, $activeStore, $m[1]);
    }

    // Discounts (Vouchers & Automatic)
    if ($method === 'GET' && $path === '/v1/merchant/discounts') {
        DiscountController::index($pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/discounts') {
        DiscountController::create($request, $pdo, $activeStore);
    }
    if (preg_match('#^/v1/merchant/discounts/([0-9a-fA-F-]{36})$#', $path, $m)) {
        if ($method === 'PATCH') {
            DiscountController::update($request, $pdo, $activeStore, $m[1]);
        }
        if ($method === 'DELETE') {
            DiscountController::delete($pdo, $activeStore, $m[1]);
        }
    }

    // Customers CRM Tiers & Product Reviews Moderation
    if ($method === 'GET' && $path === '/v1/merchant/customers') {
        CustomerController::index($request, $pdo, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/customers/export') {
        CustomerController::exportCsv($pdo, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/reviews') {
        CustomerController::reviewsIndex($request, $pdo, $activeStore);
    }
    if ($method === 'PATCH' && preg_match('#^/v1/merchant/reviews/([0-9a-fA-F-]{36})$#', $path, $m)) {
        CustomerController::moderateReview($request, $pdo, $user, $activeStore, $m[1]);
    }

    // Referrals, Boosts Marketplace, Plan Upgrades & Team RBAC
    if ($method === 'GET' && $path === '/v1/merchant/referrals') {
        GrowthController::referrals($pdo, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/boosts') {
        GrowthController::listBoosts($pdo, $activeStore);
    }
    if ($method === 'POST' && preg_match('#^/v1/merchant/boosts/([a-z0-9_]+)/activate$#', $path, $m)) {
        GrowthController::activateBoost($request, $pdo, $user, $activeStore, $m[1]);
    }
    if ($method === 'POST' && $path === '/v1/merchant/plan/upgrade') {
        GrowthController::upgradePlan($request, $pdo, $user, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/team') {
        GrowthController::listTeam($pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/team/invite') {
        GrowthController::inviteTeamMember($request, $pdo, $user, $activeStore);
    }
    if ($method === 'PATCH' && preg_match('#^/v1/merchant/team/([0-9a-fA-F-]{36})$#', $path, $m)) {
        GrowthController::updateTeamMember($request, $pdo, $user, $activeStore, $m[1]);
    }

    // Custom Domains (Pro / Boost)
    if ($method === 'GET' && $path === '/v1/merchant/domains') {
        DomainController::index($pdo, $activeStore, $config);
    }
    if ($method === 'POST' && $path === '/v1/merchant/domains') {
        DomainController::create($request, $pdo, $config, $user, $activeStore);
    }
    if ($method === 'POST' && preg_match('#^/v1/merchant/domains/([0-9a-fA-F-]{36})/verify$#', $path, $m)) {
        DomainController::verify($request, $pdo, $config, $user, $activeStore, $m[1]);
    }
    if ($method === 'DELETE' && preg_match('#^/v1/merchant/domains/([0-9a-fA-F-]{36})$#', $path, $m)) {
        DomainController::delete($pdo, $activeStore, $m[1]);
    }

    // Overview KPIs & Pro Funnel Analytics
    if ($method === 'GET' && $path === '/v1/merchant/overview') {
        AnalyticsController::overview($request, $pdo, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/analytics/overview') {
        AnalyticsController::analyticsOverview($request, $pdo, $activeStore);
    }
    if ($method === 'GET' && $path === '/v1/merchant/analytics/funnel') {
        AnalyticsController::funnel($request, $pdo, $activeStore);
    }

    // Email Campaigns
    if ($method === 'GET' && $path === '/v1/merchant/campaigns') {
        CampaignController::index($pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/campaigns/audience-estimate') {
        CampaignController::estimateAudience($request, $pdo, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/campaigns') {
        CampaignController::create($request, $pdo, $config, $user, $activeStore);
    }

    // Embedded AI Endpoints
    if ($method === 'POST' && $path === '/v1/merchant/ai/magic-theme') {
        AiController::magicTheme($request, $pdo, $config, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/ai/write-product') {
        AiController::writeProduct($request, $pdo, $config, $activeStore);
    }
    if ($method === 'POST' && $path === '/v1/merchant/ai/insights/refresh') {
        AiController::refreshInsights($request, $pdo, $config, $activeStore);
    }
}

Response::error(404, 'ROUTE_NOT_FOUND', "Endpoint $method $path was not found.");
