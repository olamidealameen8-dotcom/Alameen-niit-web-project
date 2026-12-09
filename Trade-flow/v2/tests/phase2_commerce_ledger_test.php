<?php
declare(strict_types=1);

/**
 * Automated Phase 2 Commerce, Fee-Split, Atomic Stock, Webhook, Double-Entry Ledger & Payout Test Suite.
 */

$tempDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tradeflow_v2_p2_' . bin2hex(random_bytes(4)) . '.sqlite';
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
CREATE TABLE invoices (
  id TEXT PRIMARY KEY, store_id TEXT NOT NULL, customer_id TEXT NOT NULL,
  invoice_number TEXT NOT NULL, title TEXT, status TEXT NOT NULL DEFAULT "draft",
  allow_partial_payment INTEGER NOT NULL DEFAULT 0, items_json TEXT NOT NULL,
  subtotal_minor INTEGER NOT NULL DEFAULT 0, amount_due_minor INTEGER NOT NULL DEFAULT 0,
  amount_paid_minor INTEGER NOT NULL DEFAULT 0, due_date TEXT, sent_at TEXT,
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
');

$port = 18924;
$docRoot = realpath(__DIR__ . '/..');
$router = $docRoot . DIRECTORY_SEPARATOR . 'index.php';
$webhookSecret = 'whsec_test_tradeflow_v2_secret_key';
$migrateSecret = 'mig_test_secret_2026';

$env = array_merge(getenv() ?: [], [
    'DB_DRIVER' => 'sqlite',
    'DB_SQLITE_PATH' => $tempDb,
    'TRADEFLOW_API_URL' => "http://127.0.0.1:$port",
    'PAYSTACK_WEBHOOK_SECRET' => $webhookSecret,
    'MIGRATE_SECRET' => $migrateSecret,
]);

$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $router], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $docRoot, $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "Failed to start test server.\n");
    exit(1);
}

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

function callApi(string $method, string $url, ?array $body = null, array $headers = [], ?string $rawBody = null): array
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

function check(bool $cond, string $label, mixed $ctx = null): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n" . ($ctx !== null ? print_r($ctx, true) : '') . "\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

$base = "http://127.0.0.1:$port";

// 1. Register Referrer Store & Merchant Store (with referral link)
[$code, $refReg] = callApi('POST', "$base/v1/auth/register", [
    'email' => 'referrer@tradeflow.ng',
    'password' => 'StrongPass123!',
    'full_name' => 'Referrer Merchant',
    'store_name' => 'Ref Hub',
    'store_slug' => 'ref-hub',
]);
check($code === 201, 'Registered Referrer Store', $refReg);
$refStoreId = $refReg['data']['store']['id'];
$refToken = $refReg['data']['token'];

[$code, $reg] = callApi('POST', "$base/v1/auth/register", [
    'email' => 'seller@lagosluxury.ng',
    'password' => 'StrongPass123!',
    'full_name' => 'Tunde Ade',
    'store_name' => 'Lagos Luxury',
    'store_slug' => 'lagos-luxury',
]);
check($code === 201, 'Registered Primary Merchant Store', $reg);
$token = $reg['data']['token'];
$storeId = $reg['data']['store']['id'];
$hdrs = ['Authorization' => "Bearer $token", 'X-Store-Id' => $storeId];

// Wire referral + upgrade store to pro so manual_bank_transfer is enabled for testing Rule #5 too
$pdo->prepare('UPDATE stores SET referred_by_store_id = ? WHERE id = ?')->execute([$refStoreId, $storeId]);

// 2. Test Rule #5: Free plan cannot enable manual_bank_transfer
[$code, $entErr] = callApi('PATCH', "$base/v1/merchant/settings/payments", [
    'payment_channels' => ['manual_bank_transfer' => true],
], $hdrs);
check($code === 403 && ($entErr['error_code'] ?? '') === 'ENTITLEMENT_REQUIRED', 'Free plan blocked from enabling manual_bank_transfer', $entErr);

// Upgrade to Pro in DB and enable split_50_50 + manual_bank_transfer
$pdo->prepare('UPDATE stores SET plan_tier = ? WHERE id = ?')->execute(['pro', $storeId]);
[$code, $paySettings] = callApi('PATCH', "$base/v1/merchant/settings/payments", [
    'fee_split_policy' => ['mode' => 'split_50_50'],
    'payment_channels' => [
        'paystack' => true,
        'manual_bank_transfer' => true,
        'bank_details' => ['bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_name' => 'Lagos Luxury Ltd'],
    ],
], $hdrs);
check($code === 200 && ($paySettings['data']['fee_split_policy']['mode'] ?? '') === 'split_50_50', 'Pro plan configured split_50_50 & manual_bank_transfer', $paySettings);

// 3. Create Shipping Zone (₦2,500 = 250000 kobo)
[$code, $zoneResp] = callApi('POST', "$base/v1/merchant/shipping-zones", [
    'name' => 'Lagos Island',
    'region_code' => 'NG-LA',
    'rate_minor' => 250000,
], $hdrs);
check($code === 201, 'Shipping zone created', $zoneResp);
$zoneId = $zoneResp['data']['id'];

// 4. Create Physical Product (stock=3, ₦10,000 = 1,000,000 kobo) + Digital Product (stock=5, ₦5,000 = 500,000 kobo)
[$code, $prod1] = callApi('POST', "$base/v1/merchant/products", [
    'name' => 'Silk Kaftan',
    'product_type' => 'physical',
    'base_price_minor' => 1000000,
    'stock_qty' => 3,
    'status' => 'active',
], $hdrs);
check($code === 201, 'Physical product created (stock=3)', $prod1);
$variantPhysId = $prod1['data']['variants'][0]['id'];

[$code, $prod2] = callApi('POST', "$base/v1/merchant/products", [
    'name' => 'Lookbook E-Guide',
    'product_type' => 'digital',
    'digital_file_key' => 'stores/test/lookbook.pdf',
    'base_price_minor' => 500000,
    'stock_qty' => 5,
    'status' => 'active',
], $hdrs);
check($code === 201, 'Digital product created', $prod2);
$variantDigId = $prod2['data']['variants'][0]['id'];

// 5. Checkout with Idempotency + Fee-Split + Atomic Stock Reservation
$checkoutBody = [
    'customer' => ['email' => 'buyer@example.ng', 'name' => 'Ada Obi', 'phone' => '08012345678'],
    'items' => [
        ['variant_id' => $variantPhysId, 'quantity' => 2],
        ['variant_id' => $variantDigId, 'quantity' => 1],
    ],
    'shipping_zone_id' => $zoneId,
    'payment_channel' => 'paystack',
];
// Subtotal = 2*1,000,000 + 500,000 = 2,500,000; Shipping = 250,000; B = 2,750,000; F (2%) = 55,000; split 50/50 => buyerFee=27,500, merchantFee=27,500
[$code, $chk1] = callApi('POST', "$base/v1/storefront/checkout?slug=lagos-luxury", $checkoutBody, [
    'Idempotency-Key' => 'chk-key-001',
]);
check(
    $code === 201
    && ($chk1['data']['order']['subtotal_minor'] ?? 0) === 2500000
    && ($chk1['data']['order']['buyer_fee_minor'] ?? 0) === 27500
    && ($chk1['data']['order']['total_paid_minor'] ?? 0) === 2777500,
    'Checkout reserved stock & computed split_50_50 fee accurately',
    $chk1
);
$order1Id = $chk1['data']['order']['id'];
$payRef1 = $chk1['data']['payment']['reference'];

// Idempotent replay returns exact same order
[$code, $chkReplay] = callApi('POST', "$base/v1/storefront/checkout?slug=lagos-luxury", $checkoutBody, [
    'Idempotency-Key' => 'chk-key-001',
]);
check($code === 201 && ($chkReplay['data']['order']['id'] ?? '') === $order1Id, 'Idempotent checkout replay returns identical order', $chkReplay);

// Overselling check: only 1 unit left of Silk Kaftan, requesting 2 must fail 409 INSUFFICIENT_STOCK
[$code, $oversell] = callApi('POST', "$base/v1/storefront/checkout?slug=lagos-luxury", [
    'customer' => ['email' => 'buyer2@example.ng', 'name' => 'Kola'],
    'items' => [['variant_id' => $variantPhysId, 'quantity' => 2]],
    'payment_channel' => 'paystack',
], ['Idempotency-Key' => 'chk-key-oversell']);
check($code === 409 && ($oversell['error_code'] ?? '') === 'INSUFFICIENT_STOCK', 'Atomic stock reservation blocked oversell with 409', $oversell);

// 6. Paystack Webhook HMAC Verification + Replay Deduplication + Double-Entry Ledger
$webhookPayload = json_encode([
    'event' => 'charge.success',
    'data' => [
        'id' => 99182736,
        'reference' => $payRef1,
        'amount' => 2777500,
    ],
], JSON_THROW_ON_ERROR);

// Invalid signature must return 401
[$code, $badSig] = callApi('POST', "$base/v1/webhooks/paystack", null, [
    'Content-Type' => 'application/json',
    'X-Paystack-Signature' => 'deadbeef',
], $webhookPayload);
check($code === 401 && ($badSig['error_code'] ?? '') === 'INVALID_WEBHOOK_SIGNATURE', 'Webhook rejects invalid HMAC-SHA512 signature', $badSig);

$validSig = hash_hmac('sha512', $webhookPayload, $webhookSecret);
[$code, $whOk] = callApi('POST', "$base/v1/webhooks/paystack", null, [
    'Content-Type' => 'application/json',
    'X-Paystack-Signature' => $validSig,
], $webhookPayload);
check($code === 200 && ($whOk['data']['order_status'] ?? '') === 'processing', 'Valid Paystack webhook moved order to processing', $whOk);

// Replay same webhook -> deduplicated
[$code, $whDup] = callApi('POST', "$base/v1/webhooks/paystack", null, [
    'Content-Type' => 'application/json',
    'X-Paystack-Signature' => $validSig,
], $webhookPayload);
check($code === 200 && ($whDup['data']['deduplicated'] ?? false) === true, 'Duplicate Paystack webhook deduplicated cleanly', $whDup);

// Verify public digital download link issued ONLY after paid
[$code, $pubOrder] = callApi('GET', "$base/v1/storefront/orders/$order1Id?slug=lagos-luxury");
check($code === 200 && count($pubOrder['data']['digital_downloads'] ?? []) === 1, 'Signed 15-min digital download URL issued after payment', $pubOrder);

// Verify Referrer received 20% of total platform fee (55,000 * 0.20 = 11,000) in available balance!
[$code, $refWallet] = callApi('GET', "$base/v1/merchant/finances/wallet", null, [
    'Authorization' => "Bearer $refToken",
    'X-Store-Id' => $refStoreId,
]);
check(($refWallet['data']['balances']['available_minor'] ?? 0) === 11000, 'Referrer earned 20% commission (11000 kobo) on platform fee', $refWallet);

// 7. Manual Bank Transfer Proof Workflow on remaining 1 unit
[$code, $chkManual] = callApi('POST', "$base/v1/storefront/checkout?slug=lagos-luxury", [
    'customer' => ['email' => 'manual@example.ng', 'name' => 'Bisi'],
    'items' => [['variant_id' => $variantPhysId, 'quantity' => 1]],
    'payment_channel' => 'manual_transfer',
], ['Idempotency-Key' => 'chk-manual-001']);
check($code === 201, 'Manual transfer order initialized', $chkManual);
$orderManualId = $chkManual['data']['order']['id'];

[$code, $proofResp] = callApi('POST', "$base/v1/storefront/orders/$orderManualId/proof?slug=lagos-luxury", [
    'file_key' => 'stores/proofs/receipt1.jpg',
    'file_url' => 'https://example.com/receipt1.jpg',
    'sender_name' => 'Bisi A.',
    'bank_name' => 'Access Bank',
]);
check($code === 201 && ($proofResp['data']['status'] ?? '') === 'proof_submitted', 'Manual payment proof submitted', $proofResp);

[$code, $reviewOk] = callApi('POST', "$base/v1/merchant/orders/$orderManualId/proof/review", [
    'action' => 'approve',
], $hdrs);
check($code === 200 && ($reviewOk['data']['payment_status'] ?? '') === 'paid', 'Merchant approved manual proof & committed stock', $reviewOk);

// 8. Order Lifecycle Transition -> delivered settles pending -> available!
// Order 1 merchant_net = 2,750,000 - 27,500 = 2,722,500
[$code, $shipResp] = callApi('PATCH', "$base/v1/merchant/orders/$order1Id/status", ['status' => 'shipped'], $hdrs);
check($code === 200 && ($shipResp['data']['status'] ?? '') === 'shipped', 'Order transitioned processing -> shipped', $shipResp);

[$code, $delResp] = callApi('PATCH', "$base/v1/merchant/orders/$order1Id/status", ['status' => 'delivered'], $hdrs);
check($code === 200 && ($delResp['data']['status'] ?? '') === 'delivered', 'Order transitioned shipped -> delivered', $delResp);

// 9. Verify Wallet Balances, NUBAN Verification & Idempotent Withdrawal
[$code, $wallet] = callApi('GET', "$base/v1/merchant/finances/wallet", null, $hdrs);
check(
    $code === 200
    && ($wallet['data']['balances']['available_minor'] ?? 0) === 2722500
    && ($wallet['data']['balances']['pending_minor'] ?? 0) === 1000000,
    'Double-entry wallet reflects available=2722500 & pending=1000000',
    $wallet
);

[$code, $nubanResp] = callApi('POST', "$base/v1/merchant/payouts/verify-nuban", [
    'nuban' => '0123456789',
    'bank_code' => '058',
    'bank_name' => 'GTBank',
], $hdrs);
check($code === 200 && !empty($nubanResp['data']['account_name']), 'NUBAN verified and saved', $nubanResp);

[$code, $wdResp] = callApi('POST', "$base/v1/merchant/payouts/withdraw", [
    'amount_minor' => 500000,
], array_merge($hdrs, ['Idempotency-Key' => 'wd-key-001']));
check(
    $code === 201
    && ($wdResp['data']['balances']['available_minor'] ?? 0) === 2222500
    && ($wdResp['data']['balances']['payout_hold_minor'] ?? 0) === 500000,
    'Withdrawal moved 500000 from available to payout_hold',
    $wdResp
);

// 10. Simulate Transfer Settled Webhook -> moves payout_hold -> clearing
$payoutRef = $wdResp['data']['payout_request']['provider_ref'];
$trfPayload = json_encode(['event' => 'transfer.success', 'data' => ['id' => 777111, 'reference' => $payoutRef]], JSON_THROW_ON_ERROR);
[$code, $trfOk] = callApi('POST', "$base/v1/webhooks/paystack", null, [
    'Content-Type' => 'application/json',
    'X-Paystack-Signature' => hash_hmac('sha512', $trfPayload, $webhookSecret),
], $trfPayload);
check($code === 200 && ($trfOk['data']['payout_status'] ?? '') === 'settled', 'Transfer success webhook settled payout hold', $trfOk);

// 11. Expired Order Sweeper + Global Ledger Invariant SUM(debits) == SUM(credits)
// Insert an expired awaiting_payment order on digital product
[$code, $expChk] = callApi('POST', "$base/v1/storefront/checkout?slug=lagos-luxury", [
    'customer' => ['email' => 'expired@example.ng', 'name' => 'Late Buyer'],
    'items' => [['variant_id' => $variantDigId, 'quantity' => 2]],
    'payment_channel' => 'paystack',
], ['Idempotency-Key' => 'chk-exp-001']);
check($code === 201, 'Created order to test sweeper', $expChk);
$expOrderId = $expChk['data']['order']['id'];
$pdo->prepare('UPDATE orders SET reserved_until = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 600), $expOrderId]);

[$code, $sweepResp] = callApi('POST', "$base/v1/system/cron/sweep-stock", [], ['X-Migrate-Key' => $migrateSecret]);
check(
    $code === 200
    && ($sweepResp['data']['expired_orders_cancelled'] ?? 0) === 1
    && ($sweepResp['data']['ledger_invariant']['balanced'] ?? false) === true,
    'Sweeper cancelled expired order & verified SUM(debits) == SUM(credits)',
    $sweepResp
);

echo "\nALL PHASE 2 TESTS PASSED!\n";
