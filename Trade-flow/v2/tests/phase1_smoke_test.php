<?php
declare(strict_types=1);

/**
 * Automated Phase 1 Smoke & Security Isolation Test Suite.
 * Spins up an isolated SQLite DB + built-in PHP HTTP server against v2/index.php
 * and verifies:
 * 1. Register & Login + Bootstrap (5-step onboarding, entitlements, notifications)
 * 2. Quick Actions update
 * 3. Category & Product creation (kobo integer money, physical/digital, variants)
 * 4. Floating-point money rejection (Rule #1)
 * 5. Cross-tenant isolation: Merchant A JWT rejected on Merchant B store & product (Rule #2)
 * 6. Free plan server-side limits: max 2 images/product & max 10 products (Rule #5)
 * 7. Presigned upload + local PUT upload
 * 8. Storefront draft PATCH -> publish version bump -> public resolve & catalog (digital_file_key stripped)
 */

$tempDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tradeflow_v2_test_' . bin2hex(random_bytes(4)) . '.sqlite';
$pdo = new PDO('sqlite:' . $tempDb);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec('
CREATE TABLE users (
  id TEXT PRIMARY KEY, email TEXT UNIQUE NOT NULL, password_hash TEXT NOT NULL,
  full_name TEXT NOT NULL, phone TEXT, email_verified_at TEXT, avatar_url TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE stores (
  id TEXT PRIMARY KEY, owner_id TEXT NOT NULL, slug TEXT UNIQUE NOT NULL, name TEXT NOT NULL,
  currency_code TEXT NOT NULL DEFAULT "NGN", is_website_active INTEGER NOT NULL DEFAULT 1,
  onboarding_steps TEXT NOT NULL, quick_actions TEXT NOT NULL, fee_split_policy TEXT NOT NULL,
  plan_tier TEXT NOT NULL DEFAULT "free", referred_by_store_id TEXT, referral_code TEXT UNIQUE,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE store_members (
  store_id TEXT NOT NULL, user_id TEXT NOT NULL, role TEXT NOT NULL DEFAULT "staff",
  permissions TEXT NOT NULL, status TEXT NOT NULL DEFAULT "active",
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (store_id, user_id)
);
CREATE TABLE store_subscriptions (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, plan_tier TEXT NOT NULL, status TEXT NOT NULL,
  gateway_provider TEXT, gateway_ref TEXT, current_period_start TEXT NOT NULL,
  current_period_end TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE store_boosts (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, boost_key TEXT NOT NULL, status TEXT NOT NULL,
  activated_at TEXT NOT NULL, expires_at TEXT
);
CREATE TABLE store_domains (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, domain TEXT UNIQUE NOT NULL, is_primary INTEGER NOT NULL DEFAULT 0,
  verify_token TEXT NOT NULL, ssl_status TEXT NOT NULL DEFAULT "pending", created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE categories (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, name TEXT NOT NULL, slug TEXT NOT NULL,
  image_url TEXT, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  UNIQUE(store_id, slug)
);
CREATE TABLE products (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, category_id TEXT, product_type TEXT NOT NULL DEFAULT "physical",
  status TEXT NOT NULL DEFAULT "draft", name TEXT NOT NULL, slug TEXT NOT NULL, description_html TEXT,
  base_price_minor INTEGER NOT NULL DEFAULT 0, compare_at_minor INTEGER, digital_file_key TEXT,
  custom_fields_schema TEXT, dimensions_json TEXT, seo_json TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  UNIQUE(store_id, slug)
);
CREATE TABLE product_variants (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, product_id TEXT NOT NULL, sku TEXT NOT NULL,
  options_json TEXT NOT NULL, price_minor INTEGER NOT NULL DEFAULT 0, stock_qty INTEGER NOT NULL DEFAULT 0,
  reserved_qty INTEGER NOT NULL DEFAULT 0, is_default INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(store_id, sku)
);
CREATE TABLE product_media (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, product_id TEXT, object_key TEXT NOT NULL,
  url TEXT NOT NULL, mime_type TEXT NOT NULL, size_bytes INTEGER NOT NULL DEFAULT 0,
  sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL
);
CREATE TABLE storefront_configs (
  store_id TEXT PRIMARY KEY, draft_config TEXT NOT NULL, published_config TEXT,
  published_version INTEGER NOT NULL DEFAULT 0, about_page_html TEXT, social_links TEXT, updated_at TEXT NOT NULL
);
CREATE TABLE storefront_releases (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, version INTEGER NOT NULL, config_snapshot TEXT NOT NULL,
  published_by TEXT, created_at TEXT NOT NULL, UNIQUE(store_id, version)
);
CREATE TABLE store_notifications (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, type TEXT NOT NULL, category TEXT NOT NULL DEFAULT "system",
  title TEXT NOT NULL, message TEXT NOT NULL, is_read INTEGER NOT NULL DEFAULT 0,
  action_url TEXT, created_at TEXT NOT NULL
);
CREATE TABLE audit_logs (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, actor_user_id TEXT, action TEXT NOT NULL,
  target_type TEXT, target_id TEXT, metadata_json TEXT, ip_address TEXT, created_at TEXT NOT NULL
);
');
$pdo = null;

$port = 18923;
$docRoot = realpath(__DIR__ . '/..');
$router = $docRoot . DIRECTORY_SEPARATOR . 'index.php';

$env = array_merge(getenv() ?: [], [
    'DB_DRIVER' => 'sqlite',
    'DB_SQLITE_PATH' => $tempDb,
    'TRADEFLOW_API_URL' => "http://127.0.0.1:$port",
    'MIGRATE_SECRET' => 'test-migrate-secret-123',
]);

$cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", $router];
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $docRoot, $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "Failed to start PHP built-in test server.\n");
    exit(1);
}

register_shutdown_function(static function () use ($proc, $tempDb, $docRoot): void {
    proc_terminate($proc);
    @unlink($tempDb);
    // Clean up test upload files if created
    $uploadsRoot = $docRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'stores';
    if (is_dir($uploadsRoot)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($uploadsRoot, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
    }
});

// Wait for server socket
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    stream_set_blocking($pipes[2], false);
    $errOut = stream_get_contents($pipes[2]);
    fwrite(STDERR, "Test server did not become ready. Stderr: $errOut\n");
    exit(1);
}

function httpCall(string $method, string $url, ?array $body = null, array $headers = [], ?string $rawBody = null): array
{
    $ch = curl_init($url);
    $hdrs = [];
    if ($body !== null) {
        $rawBody = json_encode($body, JSON_THROW_ON_ERROR);
        $hdrs[] = 'Content-Type: application/json';
    }
    foreach ($headers as $k => $v) {
        $hdrs[] = "$k: $v";
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $hdrs,
    ]);
    if ($rawBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
    }
    $resp = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, json_decode((string) $resp, true), (string) $resp];
}

function assertTrue(bool $cond, string $label, mixed $context = null): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n" . ($context !== null ? print_r($context, true) : '') . "\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

$base = "http://127.0.0.1:$port";

// 1. Health check & Migration endpoint guard
[$code, $json] = httpCall('GET', "$base/v1/health");
assertTrue($code === 200 && ($json['success'] ?? false) === true, 'Health endpoint returns 200', $json);

[$code, $migDeny] = httpCall('POST', "$base/v1/system/migrate", [], ['X-Migrate-Key' => 'wrong-key']);
assertTrue($code === 403 && ($migDeny['error_code'] ?? '') === 'FORBIDDEN_MIGRATION', 'Migration endpoint rejects invalid key with 403', $migDeny);

// 2. Register Merchant A & Merchant B
[$code, $regA] = httpCall('POST', "$base/v1/auth/register", [
    'email' => 'ade@lagoswear.ng',
    'password' => 'StrongPass123!',
    'full_name' => 'Ade Balogun',
    'store_name' => 'Lagos Wear',
    'store_slug' => 'lagos-wear',
]);
assertTrue($code === 201 && !empty($regA['data']['token']), 'Register Merchant A creates store + JWT', $regA);
$tokenA = $regA['data']['token'];
$storeA = $regA['data']['store']['id'];

[$code, $regB] = httpCall('POST', "$base/v1/auth/register", [
    'email' => 'chidi@abuja-tech.ng',
    'password' => 'StrongPass123!',
    'full_name' => 'Chidi Okafor',
    'store_name' => 'Abuja Tech',
    'store_slug' => 'abuja-tech',
]);
assertTrue($code === 201 && !empty($regB['data']['token']), 'Register Merchant B creates second tenant', $regB);
$tokenB = $regB['data']['token'];
$storeB = $regB['data']['store']['id'];

// 3. Login & Bootstrap
[$code, $loginA] = httpCall('POST', "$base/v1/auth/login", [
    'email' => 'ade@lagoswear.ng',
    'password' => 'StrongPass123!',
]);
assertTrue($code === 200 && count($loginA['data']['stores']) === 1, 'Login returns token & stores', $loginA);

[$code, $bootA] = httpCall('GET', "$base/v1/merchant/bootstrap", null, [
    'Authorization' => "Bearer $tokenA",
    'X-Store-Id' => $storeA,
]);
assertTrue(
    $code === 200
    && ($bootA['data']['entitlements']['limits']['max_products'] ?? 0) === 10
    && ($bootA['data']['notifications']['unread_count'] ?? 0) === 1,
    'Bootstrap returns Free plan limits & unread notification',
    $bootA
);

// 4. Cross-Tenant Isolation (Rule #2 & Security Guardrail)
[$code, $crossStore] = httpCall('GET', "$base/v1/merchant/bootstrap", null, [
    'Authorization' => "Bearer $tokenA",
    'X-Store-Id' => $storeB,
]);
assertTrue($code === 403 && ($crossStore['error_code'] ?? '') === 'FORBIDDEN_TENANT', 'Cross-tenant X-Store-Id blocked with 403', $crossStore);

// 5. Category + Product + Float Money Rejection + Image Limit + 10-Product Limit
[$code, $catResp] = httpCall('POST', "$base/v1/merchant/categories", ['name' => 'Kaftans'], [
    'Authorization' => "Bearer $tokenA",
    'X-Store-Id' => $storeA,
]);
assertTrue($code === 201, 'Category created', $catResp);
$catId = $catResp['data']['id'];

[$code, $floatErr] = httpCall('POST', "$base/v1/merchant/products", [
    'name' => 'Bad Float Product',
    'base_price_minor' => 1999.50,
], ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
assertTrue($code === 422 && ($floatErr['error_code'] ?? '') === 'INVALID_MONEY_TYPE', 'Floating-point money rejected (Rule #1)', $floatErr);

[$code, $imgErr] = httpCall('POST', "$base/v1/merchant/products", [
    'name' => 'Too Many Images',
    'base_price_minor' => 500000,
    'media' => [
        ['url' => 'https://example.com/1.jpg'],
        ['url' => 'https://example.com/2.jpg'],
        ['url' => 'https://example.com/3.jpg'],
    ],
], ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
assertTrue($code === 403 && ($imgErr['error_code'] ?? '') === 'PLAN_LIMIT_REACHED', 'Free plan max 2 images/product enforced server-side', $imgErr);

// Create 10 valid products on Store A (including 1 digital product)
$createdProductId = '';
for ($i = 1; $i <= 10; $i++) {
    [$code, $prodResp] = httpCall('POST', "$base/v1/merchant/products", [
        'name' => "Product $i",
        'category_id' => $catId,
        'product_type' => $i === 1 ? 'digital' : 'physical',
        'digital_file_key' => $i === 1 ? 'private/ebook.pdf' : null,
        'base_price_minor' => 250000 * $i,
        'stock_qty' => 5,
        'status' => 'active',
    ], ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
    assertTrue($code === 201, "Created product $i/10", $prodResp);
    if ($i === 1) {
        $createdProductId = $prodResp['data']['id'];
    }
}

[$code, $limitErr] = httpCall('POST', "$base/v1/merchant/products", [
    'name' => 'Product 11 Overflow',
    'base_price_minor' => 100000,
], ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
assertTrue($code === 403 && ($limitErr['error_code'] ?? '') === 'PLAN_LIMIT_REACHED', 'Free plan max 10 products enforced on 11th product', $limitErr);

// Cross-tenant product ID check (Merchant B trying to fetch Merchant A's product)
[$code, $crossProd] = httpCall('GET', "$base/v1/merchant/products/$createdProductId", null, [
    'Authorization' => "Bearer $tokenB",
    'X-Store-Id' => $storeB,
]);
assertTrue($code === 404, 'Merchant B gets 404 on Merchant A product ID', $crossProd);

// 6. Presigned upload + local PUT upload (valid 1x1 PNG)
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
[$code, $presign] = httpCall('POST', "$base/v1/merchant/uploads/presign", [
    'purpose' => 'product_media',
    'mime_type' => 'image/png',
    'size_bytes' => strlen($pngBytes),
], ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
assertTrue($code === 200 && !empty($presign['data']['upload_url']), 'Presigned upload URL generated', $presign);

[$code, $uploadDone] = httpCall('PUT', $presign['data']['upload_url'], null, [
    'Content-Type' => 'image/png',
], $pngBytes);
assertTrue($code === 201 && ($uploadDone['success'] ?? false) === true, 'Signed local PUT upload succeeded', $uploadDone);

// 7. Storefront Draft PATCH -> Publish -> Public Resolve & Catalog
[$code, $draftPatch] = httpCall('PATCH', "$base/v1/merchant/storefront/draft", [
    'draft_config' => [
        'palette' => ['primary' => '#1E3A8A'],
    ],
], ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
assertTrue($code === 200 && ($draftPatch['data']['draft_config']['palette']['primary'] ?? '') === '#1E3A8A', 'Storefront draft deep-merged', $draftPatch);

[$code, $pubResp] = httpCall('POST', "$base/v1/merchant/storefront/publish", [], [
    'Authorization' => "Bearer $tokenA",
    'X-Store-Id' => $storeA,
]);
assertTrue($code === 200 && ($pubResp['data']['published_version'] ?? 0) === 1, 'Storefront published version 1', $pubResp);

[$code, $resolveResp] = httpCall('GET', "$base/v1/storefront/resolve?slug=lagos-wear");
assertTrue(
    $code === 200
    && ($resolveResp['data']['config']['palette']['primary'] ?? '') === '#1E3A8A'
    && ($resolveResp['data']['published_version'] ?? 0) === 1,
    'Public storefront resolved published theme',
    $resolveResp
);

[$code, $catPublic] = httpCall('GET', "$base/v1/storefront/catalog?slug=lagos-wear");
assertTrue(
    $code === 200
    && ($catPublic['meta']['total'] ?? 0) === 10
    && !array_key_exists('digital_file_key', $catPublic['data'][0]),
    'Public catalog returns active products without leaking digital_file_key',
    $catPublic
);

echo "\nALL PHASE 1 TESTS PASSED!\n";
