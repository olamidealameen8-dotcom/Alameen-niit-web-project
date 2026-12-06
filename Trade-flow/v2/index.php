<?php
declare(strict_types=1);

use TradeFlow\Config\Database;
use TradeFlow\Controllers\AuthController;
use TradeFlow\Controllers\BootstrapController;
use TradeFlow\Controllers\CategoryController;
use TradeFlow\Controllers\ProductController;
use TradeFlow\Controllers\StorefrontController;
use TradeFlow\Controllers\SystemController;
use TradeFlow\Controllers\UploadController;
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
// Health Check & Token-Protected Schema Migrations
// ----------------------------------------------------------------------------
if ($method === 'GET' && ($path === '/' || $path === '/v1/health')) {
    Response::ok('TradeFlow v2 API is online.', [
        'version' => '2.0.0-phase1',
        'runtime' => 'PHP ' . PHP_VERSION,
        'phase' => 1,
    ]);
}

if ($method === 'POST' && $path === '/v1/system/migrate') {
    SystemController::migrate($request, $pdo, $config);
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
}

Response::error(404, 'ROUTE_NOT_FOUND', "Endpoint $method $path was not found.");
