<?php
declare(strict_types=1);

/**
 * Automated Phase 3 Test Suite:
 * Payment Links, Partial-Deposit Invoices, Discounts Engine, CRM VIP/Regular Tiers,
 * Product Reviews Moderation, 20% Referrals, Boosts, Plan Upgrades & Team RBAC Limits.
 */

$tempDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tradeflow_v2_p3_' . bin2hex(random_bytes(4)) . '.sqlite';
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
CREATE TABLE manual_payment_proofs (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, order_id TEXT NOT NULL, file_key TEXT NOT NULL,
  file_url TEXT NOT NULL, sender_name TEXT, bank_name TEXT, note TEXT,
  status TEXT NOT NULL DEFAULT "pending", rejection_reason TEXT, reviewed_by TEXT,
  reviewed_at TEXT, created_at TEXT NOT NULL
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
CREATE TABLE payout_accounts (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, nuban TEXT NOT NULL, bank_code TEXT NOT NULL,
  bank_name TEXT NOT NULL, account_name TEXT NOT NULL, recipient_code TEXT,
  is_primary INTEGER NOT NULL DEFAULT 1, verified_at TEXT NOT NULL,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(store_id, nuban, bank_code)
);
CREATE TABLE payout_requests (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, payout_account_id TEXT NOT NULL,
  amount_minor INTEGER NOT NULL, status TEXT NOT NULL DEFAULT "requested",
  idempotency_key TEXT NOT NULL, provider_ref TEXT, failure_reason TEXT,
  settled_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
  UNIQUE(store_id, idempotency_key)
);
CREATE TABLE webhook_events (
  id TEXT PRIMARY KEY, provider TEXT NOT NULL, event_id TEXT NOT NULL,
  event_type TEXT NOT NULL, payload_json TEXT NOT NULL, status TEXT NOT NULL DEFAULT "processed",
  processed_at TEXT NOT NULL, created_at TEXT NOT NULL, UNIQUE(provider, event_id)
);
CREATE TABLE payment_links (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, slug TEXT UNIQUE NOT NULL, title TEXT NOT NULL,
  description TEXT, mode TEXT NOT NULL DEFAULT "generic", product_id TEXT,
  amount_type TEXT NOT NULL DEFAULT "fixed", amount_minor INTEGER NOT NULL DEFAULT 0,
  collect_shipping INTEGER NOT NULL DEFAULT 0, redirect_url TEXT, is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE invoices (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, customer_id TEXT NOT NULL,
  invoice_number TEXT NOT NULL, title TEXT, status TEXT NOT NULL DEFAULT "draft",
  allow_partial_payment INTEGER NOT NULL DEFAULT 0, items_json TEXT NOT NULL,
  subtotal_minor INTEGER NOT NULL DEFAULT 0, amount_due_minor INTEGER NOT NULL DEFAULT 0,
  amount_paid_minor INTEGER NOT NULL DEFAULT 0, due_date TEXT, sent_at TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(store_id, invoice_number)
);
CREATE TABLE invoice_payments (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, invoice_id TEXT NOT NULL,
  amount_minor INTEGER NOT NULL, buyer_fee_minor INTEGER NOT NULL DEFAULT 0,
  merchant_fee_minor INTEGER NOT NULL DEFAULT 0, total_paid_minor INTEGER NOT NULL DEFAULT 0,
  merchant_net_minor INTEGER NOT NULL DEFAULT 0, gateway_reference TEXT UNIQUE NOT NULL,
  payment_channel TEXT NOT NULL DEFAULT "paystack", status TEXT NOT NULL DEFAULT "pending",
  paid_at TEXT, created_at TEXT NOT NULL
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
CREATE TABLE reviews (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, product_id TEXT NOT NULL,
  customer_id TEXT, reviewer_name TEXT NOT NULL, rating INTEGER NOT NULL,
  comment TEXT, moderation_status TEXT NOT NULL DEFAULT "pending",
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE referrals (
  id TEXT PRIMARY KEY, referrer_store_id TEXT NOT NULL, referred_store_id TEXT UNIQUE NOT NULL,
  referral_code TEXT NOT NULL, commission_bps INTEGER NOT NULL DEFAULT 2000,
  expires_at TEXT NOT NULL, created_at TEXT NOT NULL
);
');

$port = 18925;
$docRoot = realpath(__DIR__ . '/..');
$router = $docRoot . DIRECTORY_SEPARATOR . 'index.php';
$webhookSecret = 'whsec_phase3_test_secret';
$migrateSecret = 'mig_phase3_secret';

$env = array_merge(getenv() ?: [], [
    'DB_DRIVER' => 'sqlite',
    'DB_SQLITE_PATH' => $tempDb,
    'TRADEFLOW_API_URL' => "http://127.0.0.1:$port",
    'PAYSTACK_WEBHOOK_SECRET' => $webhookSecret,
    'MIGRATE_SECRET' => $migrateSecret,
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

function req3(string $method, string $url, ?array $body = null, array $headers = [], ?string $rawBody = null): array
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

function ok3(bool $cond, string $label, mixed $ctx = null): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n" . ($ctx !== null ? print_r($ctx, true) : '') . "\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

$base = "http://127.0.0.1:$port";

// 1. Register Referrer Store A & Referred Store B via referral_code
[$code, $regA] = req3('POST', "$base/v1/auth/register", [
    'email' => 'alpha@tradeflow.ng',
    'password' => 'StrongPass123!',
    'full_name' => 'Alpha Owner',
    'store_name' => 'Alpha Hub',
]);
ok3($code === 201, 'Registered Alpha Store', $regA);
$tokenA = $regA['data']['token'];
$storeA = $regA['data']['store']['id'];

[$code, $refA] = req3('GET', "$base/v1/merchant/referrals", null, ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
ok3($code === 200 && !empty($refA['data']['referral_code']), 'Fetched Alpha referral code', $refA);
$refCode = $refA['data']['referral_code'];

[$code, $regB] = req3('POST', "$base/v1/auth/register", [
    'email' => 'beta@tradeflow.ng',
    'password' => 'StrongPass123!',
    'full_name' => 'Beta Owner',
    'store_name' => 'Beta Boutique',
    'store_slug' => 'beta-boutique',
    'referral_code' => $refCode,
]);
ok3($code === 201, 'Registered Beta Store with referral_code', $regB);
$tokenB = $regB['data']['token'];
$storeB = $regB['data']['store']['id'];
$hdrsB = ['Authorization' => "Bearer $tokenB", 'X-Store-Id' => $storeB];

// 2. Discounts Hub + Checkout Discount Redemption
[$code, $prod] = req3('POST', "$base/v1/merchant/products", [
    'name' => 'Ankara Blazer',
    'base_price_minor' => 2000000, // ₦20,000
    'stock_qty' => 10,
    'status' => 'active',
], $hdrsB);
ok3($code === 201, 'Created product for discount & review tests', $prod);
$prodId = $prod['data']['id'];
$varId = $prod['data']['variants'][0]['id'];

[$code, $discResp] = req3('POST', "$base/v1/merchant/discounts", [
    'mode' => 'voucher',
    'code' => 'LAGOS10',
    'title' => '10% Off Launch',
    'type' => 'percent',
    'value' => 10,
    'min_spend_minor' => 500000,
    'max_uses' => 50,
], $hdrsB);
ok3($code === 201, 'Voucher discount LAGOS10 created', $discResp);

// Checkout 6 units = 12,000,000 kobo (₦120,000) minus 10% = 1,200,000 discount -> taxable base = 10,800,000 -> VIP buyer!
[$code, $chkDisc] = req3('POST', "$base/v1/storefront/checkout?slug=beta-boutique", [
    'customer' => ['email' => 'vip@buyer.ng', 'name' => 'VIP Buyer'],
    'items' => [['variant_id' => $varId, 'quantity' => 6]],
    'discount_code' => 'LAGOS10',
    'payment_channel' => 'paystack',
], ['Idempotency-Key' => 'p3-chk-001']);
ok3(
    $code === 201 && ($chkDisc['data']['order']['discount_minor'] ?? 0) === 1200000,
    'Voucher discount LAGOS10 applied accurately at checkout',
    $chkDisc
);
$orderPayRef = $chkDisc['data']['payment']['reference'];
$whOrderPayload = json_encode(['event' => 'charge.success', 'data' => ['id' => 10101, 'reference' => $orderPayRef, 'amount' => $chkDisc['data']['order']['total_paid_minor']]], JSON_THROW_ON_ERROR);
[$code, $whOrder] = req3('POST', "$base/v1/webhooks/paystack", null, ['Content-Type' => 'application/json', 'X-Paystack-Signature' => hash_hmac('sha512', $whOrderPayload, $webhookSecret)], $whOrderPayload);
ok3($code === 200, 'VIP order paid via webhook', $whOrder);

// 3. Payment Links (/v1/pay/:slug)
[$code, $plCreate] = req3('POST', "$base/v1/merchant/payment-links", [
    'title' => 'Bespoke Tailoring Deposit',
    'slug' => 'tailoring-deposit',
    'mode' => 'generic',
    'amount_type' => 'customer_decides',
], $hdrsB);
ok3($code === 201, 'Payment link created', $plCreate);

[$code, $plResolve] = req3('GET', "$base/v1/pay/tailoring-deposit");
ok3($code === 200 && ($plResolve['data']['store']['slug'] ?? '') === 'beta-boutique', 'Public payment link resolved', $plResolve);

[$code, $plChk] = req3('POST', "$base/v1/pay/tailoring-deposit/checkout", [
    'customer' => ['email' => 'regular@buyer.ng', 'name' => 'Regular Buyer'],
    'amount_minor' => 500000, // ₦5,000
], ['Idempotency-Key' => 'pl-chk-001']);
ok3($code === 201 && ($plChk['data']['order']['subtotal_minor'] ?? 0) === 500000, 'Payment link checkout initialized', $plChk);
$plWhPayload = json_encode(['event' => 'charge.success', 'data' => ['id' => 20202, 'reference' => $plChk['data']['payment']['reference'], 'amount' => $plChk['data']['order']['total_paid_minor']]], JSON_THROW_ON_ERROR);
[$code, $plWh] = req3('POST', "$base/v1/webhooks/paystack", null, ['Content-Type' => 'application/json', 'X-Paystack-Signature' => hash_hmac('sha512', $plWhPayload, $webhookSecret)], $plWhPayload);
ok3($code === 200, 'Payment link payment verified via webhook', $plWh);

// 4. Invoices with Partial Deposits
[$code, $invCreate] = req3('POST', "$base/v1/merchant/invoices", [
    'customer' => ['email' => 'corp@client.ng', 'name' => 'Corp Client'],
    'title' => 'Uniform Supply Batch',
    'allow_partial_payment' => true,
    'items' => [['description' => 'Branded Polos', 'quantity' => 10, 'unit_price_minor' => 100000]], // 1,000,000 kobo
], $hdrsB);
ok3($code === 201 && ($invCreate['data']['amount_due_minor'] ?? 0) === 1000000, 'Partial-deposit invoice created', $invCreate);
$invId = $invCreate['data']['id'];

[$code, $invSend] = req3('POST', "$base/v1/merchant/invoices/$invId/send", [], $hdrsB);
ok3($code === 200 && ($invSend['data']['status'] ?? '') === 'sent', 'Invoice marked sent', $invSend);

[$code, $invView] = req3('GET', "$base/v1/invoices/$invId");
ok3($code === 200 && ($invView['data']['status'] ?? '') === 'viewed', 'Public invoice view transitioned sent -> viewed', $invView);

// Pay first partial deposit of 400,000
[$code, $invPay1] = req3('POST', "$base/v1/invoices/$invId/pay", ['amount_minor' => 400000], ['Idempotency-Key' => 'inv-pay-1']);
ok3($code === 201, 'First partial invoice deposit initialized', $invPay1);
$invWh1Payload = json_encode(['event' => 'charge.success', 'data' => ['id' => 30301, 'reference' => $invPay1['data']['payment']['reference'], 'amount' => $invPay1['data']['invoice_payment']['total_paid_minor']]], JSON_THROW_ON_ERROR);
[$code, $invWh1] = req3('POST', "$base/v1/webhooks/paystack", null, ['Content-Type' => 'application/json', 'X-Paystack-Signature' => hash_hmac('sha512', $invWh1Payload, $webhookSecret)], $invWh1Payload);
ok3($code === 200 && ($invWh1['data']['invoice_status'] ?? '') === 'partially_paid', 'First deposit moved invoice to partially_paid', $invWh1);

// Pay remaining 600,000
[$code, $invPay2] = req3('POST', "$base/v1/invoices/$invId/pay", ['amount_minor' => 600000], ['Idempotency-Key' => 'inv-pay-2']);
ok3($code === 201, 'Final invoice balance initialized', $invPay2);
$invWh2Payload = json_encode(['event' => 'charge.success', 'data' => ['id' => 30302, 'reference' => $invPay2['data']['payment']['reference'], 'amount' => $invPay2['data']['invoice_payment']['total_paid_minor']]], JSON_THROW_ON_ERROR);
[$code, $invWh2] = req3('POST', "$base/v1/webhooks/paystack", null, ['Content-Type' => 'application/json', 'X-Paystack-Signature' => hash_hmac('sha512', $invWh2Payload, $webhookSecret)], $invWh2Payload);
ok3($code === 200 && ($invWh2['data']['invoice_status'] ?? '') === 'paid', 'Final payment moved invoice to paid', $invWh2);

// Verify Alpha Store earned 20% referral commission across Beta's transactions
[$code, $refCheck] = req3('GET', "$base/v1/merchant/referrals", null, ['Authorization' => "Bearer $tokenA", 'X-Store-Id' => $storeA]);
ok3(
    $code === 200
    && count($refCheck['data']['referred_stores'] ?? []) === 1
    && ($refCheck['data']['total_commission_earned_minor'] ?? 0) > 0,
    'Alpha Store earned live 20% referral commission from Beta Store',
    $refCheck
);

// 5. CRM Customer Tiers (VIP vs Regular)
[$code, $vipCusts] = req3('GET', "$base/v1/merchant/customers?tier=vip", null, $hdrsB);
ok3($code === 200 && count($vipCusts['data'] ?? []) === 1 && ($vipCusts['data'][0]['spend_tier'] ?? '') === 'vip', 'CRM filters VIP (>= ₦100k) customer accurately', $vipCusts);

// 6. Product Reviews & Moderation
[$code, $revSub] = req3('POST', "$base/v1/storefront/products/$prodId/reviews?slug=beta-boutique", [
    'reviewer_name' => 'Amaka',
    'rating' => 5,
    'comment' => 'Great tailoring!',
]);
ok3($code === 201, 'Public review submitted as pending', $revSub);
$revId = $revSub['data']['id'];

[$code, $pubRevBefore] = req3('GET', "$base/v1/storefront/products/$prodId/reviews?slug=beta-boutique");
ok3($code === 200 && count($pubRevBefore['data'] ?? []) === 0, 'Pending review hidden publicly before moderation', $pubRevBefore);

[$code, $revMod] = req3('PATCH', "$base/v1/merchant/reviews/$revId", ['moderation_status' => 'approved'], $hdrsB);
ok3($code === 200 && ($revMod['data']['moderation_status'] ?? '') === 'approved', 'Merchant approved review', $revMod);

[$code, $pubRevAfter] = req3('GET', "$base/v1/storefront/products/$prodId/reviews?slug=beta-boutique");
ok3($code === 200 && count($pubRevAfter['data'] ?? []) === 1, 'Approved review visible publicly', $pubRevAfter);

// 7. Boosts, Plan Upgrade & Team RBAC Limits
[$code, $teamBlock] = req3('POST', "$base/v1/merchant/team/invite", [
    'email' => 'staff1@tradeflow.ng',
    'full_name' => 'Staff One',
    'role' => 'staff',
], $hdrsB);
ok3($code === 403 && ($teamBlock['error_code'] ?? '') === 'PLAN_LIMIT_REACHED', 'Free plan max_staff=1 blocks inviting 2nd member', $teamBlock);

[$code, $boostResp] = req3('POST', "$base/v1/merchant/boosts/abandoned_cart/activate", [], $hdrsB);
ok3($code === 200 && ($boostResp['data']['entitlements']['features']['abandoned_cart_recovery'] ?? false) === true, 'Boost abandoned_cart activated and resolved in entitlements', $boostResp);

[$code, $upgResp] = req3('POST', "$base/v1/merchant/plan/upgrade", ['plan_tier' => 'pro'], $hdrsB);
ok3($code === 200 && ($upgResp['data']['entitlements']['limits']['max_staff'] ?? 0) === 5, 'Plan upgraded to pro (max_staff=5)', $upgResp);

[$code, $teamOk] = req3('POST', "$base/v1/merchant/team/invite", [
    'email' => 'staff1@tradeflow.ng',
    'full_name' => 'Staff One',
    'role' => 'staff',
], $hdrsB);
ok3($code === 201 && ($teamOk['data']['role'] ?? '') === 'staff', 'Team invite succeeded on Pro plan', $teamOk);

// 8. Global Ledger Invariant check
[$code, $cronCheck] = req3('POST', "$base/v1/system/cron/sweep-stock", [], ['X-Migrate-Key' => $migrateSecret]);
ok3($code === 200 && ($cronCheck['data']['ledger_invariant']['balanced'] ?? false) === true, 'Global SUM(debits) == SUM(credits) invariant verified', $cronCheck);

echo "\nALL PHASE 3 TESTS PASSED!\n";
