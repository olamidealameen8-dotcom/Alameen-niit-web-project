<?php
declare(strict_types=1);

/**
 * Automated Phase 4 Test Suite:
 * Custom Domains (DNS + Host resolution), Event Ingestion, Overview KPIs,
 * Pro Funnel Analytics, Email Campaigns, Abandoned Cart Recovery, and 3 Embedded AI endpoints.
 */

$tempDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tradeflow_v2_p4_' . bin2hex(random_bytes(4)) . '.sqlite';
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
  payment_channels TEXT, plan_tier TEXT NOT NULL DEFAULT "free", referred_by_store_id TEXT,
  referral_code TEXT UNIQUE, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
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
CREATE TABLE idempotency_keys (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, idempotency_key TEXT NOT NULL,
  route TEXT NOT NULL, request_hash TEXT NOT NULL, response_status INTEGER NOT NULL,
  response_body TEXT NOT NULL, created_at TEXT NOT NULL, UNIQUE(store_id, idempotency_key)
);
CREATE TABLE customers (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, email TEXT NOT NULL, phone TEXT,
  name TEXT NOT NULL, total_spent_minor INTEGER NOT NULL DEFAULT 0, orders_count INTEGER NOT NULL DEFAULT 0,
  last_order_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(store_id, email)
);
CREATE TABLE shipping_zones (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, name TEXT NOT NULL, region_code TEXT NOT NULL,
  rate_minor INTEGER NOT NULL DEFAULT 0, is_pickup INTEGER NOT NULL DEFAULT 0,
  pickup_instructions TEXT, is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE orders (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, customer_id TEXT NOT NULL, order_number TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT "awaiting_payment", payment_status TEXT NOT NULL DEFAULT "unpaid",
  payment_channel TEXT NOT NULL DEFAULT "paystack", subtotal_minor INTEGER NOT NULL DEFAULT 0,
  shipping_minor INTEGER NOT NULL DEFAULT 0, discount_minor INTEGER NOT NULL DEFAULT 0,
  buyer_fee_minor INTEGER NOT NULL DEFAULT 0, merchant_fee_minor INTEGER NOT NULL DEFAULT 0,
  total_paid_minor INTEGER NOT NULL DEFAULT 0, merchant_net_minor INTEGER NOT NULL DEFAULT 0,
  shipping_zone_id TEXT, shipping_address TEXT, custom_inputs TEXT,
  gateway_reference TEXT UNIQUE, reserved_until TEXT, paid_at TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(store_id, order_number)
);
CREATE TABLE order_items (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, order_id TEXT NOT NULL, product_id TEXT NOT NULL,
  variant_id TEXT NOT NULL, product_name TEXT NOT NULL, sku TEXT NOT NULL,
  product_type TEXT NOT NULL DEFAULT "physical", quantity INTEGER NOT NULL,
  unit_price_minor INTEGER NOT NULL, line_total_minor INTEGER NOT NULL,
  custom_inputs TEXT, created_at TEXT NOT NULL
);
CREATE TABLE ledger_accounts (
  id TEXT PRIMARY KEY, store_id TEXT, account_code TEXT UNIQUE NOT NULL,
  account_type TEXT NOT NULL, currency_code TEXT NOT NULL DEFAULT "NGN", created_at TEXT NOT NULL
);
CREATE TABLE ledger_entries (
  id TEXT PRIMARY KEY, store_id TEXT, journal_id TEXT NOT NULL, account_id TEXT NOT NULL,
  direction TEXT NOT NULL, amount_minor INTEGER NOT NULL, ref_type TEXT NOT NULL,
  ref_id TEXT NOT NULL, description TEXT, created_at TEXT NOT NULL
);
CREATE TABLE webhook_events (
  id TEXT PRIMARY KEY, provider TEXT NOT NULL, event_id TEXT NOT NULL,
  event_type TEXT NOT NULL, payload_json TEXT NOT NULL, status TEXT NOT NULL DEFAULT "processed",
  processed_at TEXT NOT NULL, created_at TEXT NOT NULL, UNIQUE(provider, event_id)
);
CREATE TABLE discounts (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, mode TEXT NOT NULL DEFAULT "voucher",
  code TEXT, title TEXT NOT NULL, type TEXT NOT NULL DEFAULT "percent", value INTEGER NOT NULL DEFAULT 0,
  min_spend_minor INTEGER NOT NULL DEFAULT 0, max_uses INTEGER, uses_count INTEGER NOT NULL DEFAULT 0,
  scope_json TEXT, starts_at TEXT, ends_at TEXT, is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(store_id, code)
);
CREATE TABLE discount_redemptions (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, discount_id TEXT NOT NULL,
  order_id TEXT NOT NULL, customer_id TEXT, discount_minor INTEGER NOT NULL, created_at TEXT NOT NULL
);
CREATE TABLE store_events (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, session_id TEXT NOT NULL,
  customer_email TEXT, event_type TEXT NOT NULL, path TEXT, referrer TEXT,
  search_query TEXT, cart_payload TEXT, metadata_json TEXT, created_at TEXT NOT NULL
);
CREATE TABLE daily_store_metrics (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, metric_date TEXT NOT NULL,
  page_views INTEGER NOT NULL DEFAULT 0, add_to_cart INTEGER NOT NULL DEFAULT 0,
  checkout_started INTEGER NOT NULL DEFAULT 0, orders_paid INTEGER NOT NULL DEFAULT 0,
  revenue_minor INTEGER NOT NULL DEFAULT 0, top_searches_json TEXT, updated_at TEXT NOT NULL,
  UNIQUE(store_id, metric_date)
);
CREATE TABLE store_credit_wallets (
  store_id TEXT PRIMARY KEY, email_credits INTEGER NOT NULL DEFAULT 50,
  ai_calls_today INTEGER NOT NULL DEFAULT 0, ai_last_reset_date TEXT, updated_at TEXT NOT NULL
);
CREATE TABLE email_campaigns (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, title TEXT NOT NULL, subject TEXT NOT NULL,
  body_html TEXT NOT NULL, segment_rules_json TEXT, recipient_count INTEGER NOT NULL DEFAULT 0,
  credits_cost INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT "draft",
  sent_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE abandoned_cart_notifications (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, session_id TEXT NOT NULL,
  customer_email TEXT NOT NULL, stage TEXT NOT NULL DEFAULT "1h",
  restore_token TEXT NOT NULL, sent_at TEXT NOT NULL, UNIQUE(store_id, session_id, stage)
);
CREATE TABLE ai_insights_cache (
  store_id TEXT PRIMARY KEY, insights_json TEXT NOT NULL, generated_at TEXT NOT NULL, expires_at TEXT NOT NULL
);
');

$port = 18926;
$docRoot = realpath(__DIR__ . '/..');
$router = $docRoot . DIRECTORY_SEPARATOR . 'index.php';
$webhookSecret = 'whsec_phase4_test_secret';
$migrateSecret = 'mig_phase4_secret';

$env = array_merge(getenv() ?: [], [
    'DB_DRIVER' => 'sqlite',
    'DB_SQLITE_PATH' => $tempDb,
    'TRADEFLOW_API_URL' => "http://127.0.0.1:$port",
    'PAYSTACK_WEBHOOK_SECRET' => $webhookSecret,
    'MIGRATE_SECRET' => $migrateSecret,
    'ALLOW_DNS_MOCK' => '1',
]);

$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $router], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $docRoot, $env);
register_shutdown_function(static function () use ($proc, $tempDb): void {
    proc_terminate($proc);
    @unlink($tempDb);
});

for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port);
    if ($fp) {
        fclose($fp);
        break;
    }
    usleep(100000);
}

function req4(string $method, string $url, ?array $body = null, array $headers = [], ?string $rawBody = null): array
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

function ok4(bool $cond, string $label, mixed $ctx = null): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n" . ($ctx !== null ? print_r($ctx, true) : '') . "\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

$base = "http://127.0.0.1:$port";

// 1. Register Store on Free plan
[$code, $reg] = req4('POST', "$base/v1/auth/register", [
    'email' => 'founder@naijashop.ng',
    'password' => 'StrongPass123!',
    'full_name' => 'Kemi Ade',
    'store_name' => 'Naija Shop',
    'store_slug' => 'naija-shop',
]);
ok4($code === 201, 'Registered store', $reg);
$token = $reg['data']['token'];
$storeId = $reg['data']['store']['id'];
$hdrs = ['Authorization' => "Bearer $token", 'X-Store-Id' => $storeId];

// 2. Verify Free plan blocks Custom Domain, Pro Funnel, and AI Insights
[$code, $domBlock] = req4('POST', "$base/v1/merchant/domains", ['domain' => 'shop.naijashop.ng'], $hdrs);
ok4($code === 403 && ($domBlock['error_code'] ?? '') === 'ENTITLEMENT_REQUIRED', 'Free plan blocked custom domain', $domBlock);

[$code, $funnelBlock] = req4('GET', "$base/v1/merchant/analytics/funnel", null, $hdrs);
ok4($code === 403 && ($funnelBlock['error_code'] ?? '') === 'ENTITLEMENT_REQUIRED', 'Free plan blocked Pro funnel analytics', $funnelBlock);

[$code, $aiInsBlock] = req4('POST', "$base/v1/merchant/ai/insights/refresh", [], $hdrs);
ok4($code === 403 && ($aiInsBlock['error_code'] ?? '') === 'ENTITLEMENT_REQUIRED', 'Free plan blocked AI Store Manager insights', $aiInsBlock);

// 3. AI Magic Theme & AI Write Product (available on Free!)
[$code, $pubBefore] = req4('POST', "$base/v1/merchant/storefront/publish", [], $hdrs);
ok4($code === 200, 'Published initial storefront theme', $pubBefore);

[$code, $magicResp] = req4('POST', "$base/v1/merchant/ai/magic-theme", [
    'brand_name' => 'Naija Shop',
    'industry' => 'Fashion',
    'vibe' => 'luxury',
], $hdrs);
ok4($code === 200 && ($magicResp['data']['written_to'] ?? '') === 'draft_config', 'AI Magic Theme wrote to draft_config only', $magicResp);

[$code, $draftCheck] = req4('GET', "$base/v1/merchant/storefront/draft", null, $hdrs);
ok4(
    ($draftCheck['data']['draft_config']['preset'] ?? '') === 'abuja-atelier'
    && ($draftCheck['data']['published_config']['preset'] ?? '') === 'modern-lagos',
    'AI Magic Theme preserved live published_config untouched',
    $draftCheck
);

[$code, $writeProd] = req4('POST', "$base/v1/merchant/ai/write-product", [
    'name' => 'Adire Tote Bag',
    'category' => 'Accessories',
    'product_type' => 'physical',
    'key_features' => ['Hand-dyed indigo', 'Cotton lining'],
], $hdrs);
ok4($code === 200 && !empty($writeProd['data']['description_html']) && !empty($writeProd['data']['seo_json']['title']), 'AI Write Product returned structured copy & SEO', $writeProd);

// 4. Upgrade to Elite (unlocks Custom Domain, Pro Funnel, Abandoned Cart & AI Insights)
[$code, $upg] = req4('POST', "$base/v1/merchant/plan/upgrade", ['plan_tier' => 'elite'], $hdrs);
ok4($code === 200, 'Upgraded to Elite plan', $upg);

// 5. Custom Domain Add + Verify + Public Host Resolution
[$code, $domAdd] = req4('POST', "$base/v1/merchant/domains", ['domain' => 'shop.naijashop.ng', 'is_primary' => true], $hdrs);
ok4($code === 201 && ($domAdd['data']['ssl_status'] ?? '') === 'pending', 'Custom domain added as pending', $domAdd);
$domId = $domAdd['data']['id'];

[$code, $domVer] = req4('POST', "$base/v1/merchant/domains/$domId/verify", [], $hdrs);
ok4($code === 200 && ($domVer['data']['ssl_status'] ?? '') === 'active', 'Custom domain verified and SSL active', $domVer);

[$code, $hostResolve] = req4('GET', "$base/v1/storefront/resolve", null, ['Host' => 'shop.naijashop.ng']);
ok4($code === 200 && ($hostResolve['data']['store']['slug'] ?? '') === 'naija-shop', 'Public storefront resolved via custom Host header', $hostResolve);

// 6. Product + Paid Order + Funnel Events + Overview KPIs + Pro Funnel
[$code, $prod] = req4('POST', "$base/v1/merchant/products", [
    'name' => 'Adire Tote Bag',
    'base_price_minor' => 1500000,
    'stock_qty' => 4, // Also triggers low stock alert (<= 5)!
    'status' => 'active',
], $hdrs);
ok4($code === 201, 'Created low-stock product', $prod);
$varId = $prod['data']['variants'][0]['id'];

[$code, $ev1] = req4('POST', "$base/v1/events?slug=naija-shop", ['session_id' => 's1', 'event_type' => 'page_view', 'referrer' => 'instagram.com']);
[$code, $ev2] = req4('POST', "$base/v1/events?slug=naija-shop", ['session_id' => 's1', 'event_type' => 'add_to_cart']);
[$code, $ev3] = req4('POST', "$base/v1/events?slug=naija-shop", ['session_id' => 's1', 'event_type' => 'search', 'search_query' => 'adire']);
[$code, $ev4] = req4('POST', "$base/v1/events?slug=naija-shop", ['session_id' => 's_abandoned', 'customer_email' => 'abandoned@buyer.ng', 'event_type' => 'checkout_started']);
ok4($code === 201, 'Ingested funnel events', $ev4);

// Backdate abandoned cart event by 2 hours so 1h recovery picks it up
$pdo->prepare("UPDATE store_events SET created_at = ? WHERE session_id = 's_abandoned'")
    ->execute([gmdate('Y-m-d H:i:s', time() - 7200)]);

[$code, $chk] = req4('POST', "$base/v1/storefront/checkout?slug=naija-shop", [
    'customer' => ['email' => 'vip@naijashop.ng', 'name' => 'Ada VIP'],
    'items' => [['variant_id' => $varId, 'quantity' => 2]],
    'payment_channel' => 'paystack',
], ['Idempotency-Key' => 'p4-chk-1']);
ok4($code === 201, 'Created order for KPIs', $chk);
$whBody = json_encode(['event' => 'charge.success', 'data' => ['id' => 55501, 'reference' => $chk['data']['payment']['reference'], 'amount' => $chk['data']['order']['total_paid_minor']]], JSON_THROW_ON_ERROR);
[$code, $whOk] = req4('POST', "$base/v1/webhooks/paystack", null, ['Content-Type' => 'application/json', 'X-Paystack-Signature' => hash_hmac('sha512', $whBody, $webhookSecret)], $whBody);
ok4($code === 200, 'Paid order via webhook', $whOk);

[$code, $ovResp] = req4('GET', "$base/v1/merchant/overview?range=30d", null, $hdrs);
ok4(
    $code === 200
    && ($ovResp['data']['kpis']['orders_count'] ?? 0) === 1
    && count($ovResp['data']['best_sellers'] ?? []) === 1
    && count($ovResp['data']['low_stock_alerts'] ?? []) === 1,
    'Overview KPIs, best sellers & low-stock alerts computed',
    $ovResp
);

[$code, $funnelOk] = req4('GET', "$base/v1/merchant/analytics/funnel?range=30d", null, $hdrs);
ok4(
    $code === 200
    && ($funnelOk['data']['funnel']['page_views'] ?? 0) === 1
    && count($funnelOk['data']['top_searches'] ?? []) === 1,
    'Pro Funnel Analytics returned funnel & search breakdown',
    $funnelOk
);

// 7. Email Campaigns + Credits Deduction
[$code, $est] = req4('POST', "$base/v1/merchant/campaigns/audience-estimate", ['segment_rules' => ['tier' => 'all']], $hdrs);
ok4($code === 200 && ($est['data']['recipient_count'] ?? 0) === 1 && ($est['data']['available_credits'] ?? 0) === 50, 'Campaign audience estimated (1 recipient, 50 credits)', $est);

[$code, $camp] = req4('POST', "$base/v1/merchant/campaigns", [
    'title' => 'New Year Drop',
    'subject' => 'Shop New Adire Bags',
    'body_html' => '<p>20% off today!</p>',
    'segment_rules' => ['tier' => 'all'],
], $hdrs);
ok4($code === 201 && ($camp['data']['remaining_credits'] ?? 0) === 49, 'Campaign sent & deducted 1 email credit', $camp);

// 8. Hourly Cron (Rollup + Abandoned Cart Recovery)
[$code, $cronResp] = req4('POST', "$base/v1/system/cron/hourly-rollup", [], ['X-Migrate-Key' => $migrateSecret]);
ok4(
    $code === 200
    && ($cronResp['data']['daily_metrics_reconciled'] ?? 0) >= 1
    && ($cronResp['data']['abandoned_cart_1h_sent'] ?? 0) === 1,
    'Hourly cron reconciled metrics & dispatched 1h abandoned cart recovery',
    $cronResp
);

// 9. AI Insights Cache (24h TTL) & Force Refresh
[$code, $ins1] = req4('POST', "$base/v1/merchant/ai/insights/refresh", [], $hdrs);
ok4($code === 200 && ($ins1['data']['cached'] ?? true) === false && count($ins1['data']['insights'] ?? []) >= 3, 'AI Insights generated live cards', $ins1);

[$code, $ins2] = req4('POST', "$base/v1/merchant/ai/insights/refresh", [], $hdrs);
ok4($code === 200 && ($ins2['data']['cached'] ?? false) === true, 'AI Insights served from 24h cache on second call', $ins2);

[$code, $ins3] = req4('POST', "$base/v1/merchant/ai/insights/refresh?force=1", [], $hdrs);
ok4($code === 200 && ($ins3['data']['cached'] ?? true) === false, 'AI Insights force=1 regenerated fresh cards', $ins3);

echo "\nALL PHASE 4 TESTS PASSED!\n";
