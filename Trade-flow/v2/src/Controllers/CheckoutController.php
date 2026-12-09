<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\DiscountService;
use TradeFlow\Services\EntitlementService;
use TradeFlow\Services\FeeCalculator;
use TradeFlow\Services\IdempotencyService;
use TradeFlow\Services\PaystackService;
use TradeFlow\Services\StockService;

final class CheckoutController
{
    public static function checkout(Request $request, PDO $pdo, array $config, array $store): never
    {
        $idempotencyKey = IdempotencyService::requireKey($request);
        $input = $request->allInput();
        $requestHash = IdempotencyService::checkReplay($pdo, $store['id'], $idempotencyKey, '/v1/storefront/checkout', $input);

        $customerIn = $request->input('customer');
        $itemsIn = $request->input('items');
        $paymentChannel = strtolower(trim((string) $request->input('payment_channel', 'paystack')));
        $shippingZoneId = $request->input('shipping_zone_id');
        $shippingAddress = $request->input('shipping_address');
        $customInputs = $request->input('custom_inputs');
        $callbackUrl = $request->input('callback_url');

        if (!is_array($customerIn) || !filter_var((string) ($customerIn['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            Response::error(422, 'VALIDATION_ERROR', 'Valid customer.email is required.');
        }
        $custEmail = strtolower(trim((string) $customerIn['email']));
        $custName = trim((string) ($customerIn['name'] ?? 'Customer'));
        $custPhone = trim((string) ($customerIn['phone'] ?? ''));

        if (!is_array($itemsIn) || empty($itemsIn)) {
            Response::error(422, 'VALIDATION_ERROR', 'items must be a non-empty array.');
        }

        if (!in_array($paymentChannel, ['paystack', 'manual_transfer', 'cod'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'payment_channel must be paystack, manual_transfer, or cod.');
        }

        if ($paymentChannel === 'manual_transfer') {
            $entitlements = EntitlementService::resolve($pdo, $store);
            EntitlementService::requireFeature($entitlements, 'manual_bank_transfer');
        }

        $shippingMinor = 0;
        if ($shippingZoneId !== null && $shippingZoneId !== '') {
            $szStmt = $pdo->prepare('SELECT id, rate_minor FROM shipping_zones WHERE id = ? AND store_id = ? AND is_active = 1 LIMIT 1');
            $szStmt->execute([(string) $shippingZoneId, $store['id']]);
            $zone = $szStmt->fetch();
            if (!$zone) {
                Response::error(422, 'INVALID_SHIPPING_ZONE', 'Shipping zone not found or inactive for this store.');
            }
            $shippingMinor = (int) $zone['rate_minor'];
        } else {
            $shippingZoneId = null;
        }

        $now = gmdate('Y-m-d H:i:s');
        $reservedUntil = gmdate('Y-m-d H:i:s', time() + 1800); // 30-min stock reservation TTL
        $orderId = Uuid::v4();
        $orderNumber = 'TF-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $gatewayRef = 'TF_PAY_' . strtoupper(bin2hex(random_bytes(6)));

        $pdo->beginTransaction();
        try {
            $subtotalMinor = 0;
            $resolvedItems = [];

            $varStmt = $pdo->prepare(
                'SELECT pv.id AS variant_id, pv.sku, pv.price_minor, p.id AS product_id, p.name AS product_name, p.product_type, p.status AS product_status
                 FROM product_variants pv
                 INNER JOIN products p ON p.id = pv.product_id AND p.store_id = pv.store_id
                 WHERE pv.id = ? AND pv.store_id = ?
                 LIMIT 1'
            );

            foreach ($itemsIn as $idx => $item) {
                $variantId = (string) ($item['variant_id'] ?? '');
                $qty = (int) ($item['quantity'] ?? 0);
                if ($variantId === '' || $qty <= 0) {
                    $pdo->rollBack();
                    Response::error(422, 'VALIDATION_ERROR', "items[$idx] requires valid variant_id and positive quantity.");
                }

                $varStmt->execute([$variantId, $store['id']]);
                $variant = $varStmt->fetch();
                if (!$variant || $variant['product_status'] !== 'active') {
                    $pdo->rollBack();
                    Response::error(404, 'VARIANT_NOT_FOUND', "Variant $variantId is unavailable in this store.");
                }

                // Atomic Stock Reservation (Spec Section 4.2)
                $remaining = StockService::reserveVariant($pdo, $store['id'], $variantId, $qty);
                if ($remaining < 0) {
                    $pdo->rollBack();
                    Response::error(409, 'INSUFFICIENT_STOCK', "Insufficient stock for {$variant['product_name']} ({$variant['sku']}).");
                }

                $unitPrice = (int) $variant['price_minor'];
                $lineTotal = $unitPrice * $qty;
                $subtotalMinor += $lineTotal;

                $resolvedItems[] = [
                    'product_id' => $variant['product_id'],
                    'variant_id' => $variantId,
                    'product_name' => $variant['product_name'],
                    'sku' => $variant['sku'],
                    'product_type' => $variant['product_type'],
                    'quantity' => $qty,
                    'unit_price_minor' => $unitPrice,
                    'line_total_minor' => $lineTotal,
                    'custom_inputs' => $item['custom_inputs'] ?? null,
                ];
            }

            $discountCode = $request->input('discount_code');
            $discEval = DiscountService::evaluate(
                $pdo,
                $store['id'],
                $subtotalMinor,
                $shippingMinor,
                $discountCode !== null ? (string) $discountCode : null,
                $resolvedItems
            );
            $discountMinor = (int) $discEval['discount_minor'];
            $effectiveShippingMinor = max(0, $shippingMinor - (int) $discEval['shipping_waived_minor']);

            $feeSplitPolicy = json_decode((string) ($store['fee_split_policy'] ?? '{}'), true) ?: ['mode' => 'customer_100'];
            $feeRate = $paymentChannel === 'paystack' ? FeeCalculator::DEFAULT_FEE_RATE : 0.0;
            $fees = FeeCalculator::calculate($subtotalMinor, $effectiveShippingMinor, $discountMinor, $feeSplitPolicy, $feeRate);

            // Upsert store customer
            $custStmt = $pdo->prepare('SELECT id FROM customers WHERE store_id = ? AND email = ? LIMIT 1');
            $custStmt->execute([$store['id'], $custEmail]);
            $customerId = $custStmt->fetchColumn();
            if ($customerId) {
                $customerId = (string) $customerId;
                $pdo->prepare('UPDATE customers SET name = ?, phone = COALESCE(?, phone), updated_at = ? WHERE id = ? AND store_id = ?')
                    ->execute([$custName, $custPhone ?: null, $now, $customerId, $store['id']]);
            } else {
                $customerId = Uuid::v4();
                $pdo->prepare(
                    'INSERT INTO customers (id, store_id, email, phone, name, total_spent_minor, orders_count, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?)'
                )->execute([$customerId, $store['id'], $custEmail, $custPhone ?: null, $custName, $now, $now]);
            }

            $pdo->prepare(
                'INSERT INTO orders (id, store_id, customer_id, order_number, status, payment_status, payment_channel, subtotal_minor, shipping_minor, discount_minor, buyer_fee_minor, merchant_fee_minor, total_paid_minor, merchant_net_minor, shipping_zone_id, shipping_address, custom_inputs, gateway_reference, reserved_until, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $orderId,
                $store['id'],
                $customerId,
                $orderNumber,
                'awaiting_payment',
                'unpaid',
                $paymentChannel,
                $subtotalMinor,
                $effectiveShippingMinor,
                $discountMinor,
                $fees['buyer_fee_minor'],
                $fees['merchant_fee_minor'],
                $fees['buyer_total_minor'],
                $fees['merchant_net_minor'],
                $shippingZoneId,
                $shippingAddress !== null ? json_encode($shippingAddress, JSON_THROW_ON_ERROR) : null,
                $customInputs !== null ? json_encode($customInputs, JSON_THROW_ON_ERROR) : null,
                $gatewayRef,
                $reservedUntil,
                $now,
                $now,
            ]);

            DiscountService::recordRedemption(
                $pdo,
                $store['id'],
                $discEval['discount_id'],
                $orderId,
                $customerId,
                $discountMinor + (int) $discEval['shipping_waived_minor']
            );

            $itemInsert = $pdo->prepare(
                'INSERT INTO order_items (id, store_id, order_id, product_id, variant_id, product_name, sku, product_type, quantity, unit_price_minor, line_total_minor, custom_inputs, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($resolvedItems as $ri) {
                $itemInsert->execute([
                    Uuid::v4(),
                    $store['id'],
                    $orderId,
                    $ri['product_id'],
                    $ri['variant_id'],
                    $ri['product_name'],
                    $ri['sku'],
                    $ri['product_type'],
                    $ri['quantity'],
                    $ri['unit_price_minor'],
                    $ri['line_total_minor'],
                    $ri['custom_inputs'] !== null ? json_encode($ri['custom_inputs'], JSON_THROW_ON_ERROR) : null,
                    $now,
                ]);
            }

            $paymentData = [
                'channel' => $paymentChannel,
                'reference' => $gatewayRef,
            ];

            if ($paymentChannel === 'paystack') {
                $init = PaystackService::initializeTransaction(
                    $custEmail,
                    $fees['buyer_total_minor'],
                    $gatewayRef,
                    ['store_id' => $store['id'], 'order_id' => $orderId, 'order_number' => $orderNumber],
                    $config,
                    $callbackUrl ? (string) $callbackUrl : null
                );
                $paymentData['authorization_url'] = $init['authorization_url'];
                $paymentData['access_code'] = $init['access_code'];
                $paymentData['mode'] = $init['mode'];
            } elseif ($paymentChannel === 'manual_transfer') {
                $channels = json_decode((string) ($store['payment_channels'] ?? '{}'), true) ?: [];
                $paymentData['bank_details'] = $channels['bank_details'] ?? null;
            }

            $responseData = [
                'order' => [
                    'id' => $orderId,
                    'order_number' => $orderNumber,
                    'status' => 'awaiting_payment',
                    'payment_status' => 'unpaid',
                    'payment_channel' => $paymentChannel,
                    'subtotal_minor' => $subtotalMinor,
                    'shipping_minor' => $effectiveShippingMinor,
                    'discount_minor' => $discountMinor,
                    'buyer_fee_minor' => $fees['buyer_fee_minor'],
                    'merchant_fee_minor' => $fees['merchant_fee_minor'],
                    'total_paid_minor' => $fees['buyer_total_minor'],
                    'reserved_until' => $reservedUntil,
                ],
                'payment' => $paymentData,
            ];

            $envelope = [
                'success' => true,
                'message' => 'Checkout initialized and stock reserved.',
                'data' => $responseData,
            ];

            IdempotencyService::storeResponse($pdo, $store['id'], $idempotencyKey, '/v1/storefront/checkout', $requestHash, 201, $envelope);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'CHECKOUT_FAILED', 'Checkout failed: ' . $e->getMessage());
        }

        Response::created('Checkout initialized and stock reserved.', $responseData);
    }

    public static function submitProof(Request $request, PDO $pdo, array $store, string $orderId): never
    {
        $entitlements = EntitlementService::resolve($pdo, $store);
        EntitlementService::requireFeature($entitlements, 'manual_bank_transfer');

        $stmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$orderId, $store['id']]);
        $order = $stmt->fetch();

        if (!$order) {
            Response::error(404, 'ORDER_NOT_FOUND', 'Order not found for this store.');
        }

        if (!in_array($order['status'], ['awaiting_payment', 'proof_submitted'], true)) {
            Response::error(409, 'INVALID_ORDER_STATE', 'Manual payment proof can only be submitted for awaiting_payment orders.');
        }

        $fileKey = trim((string) $request->input('file_key', ''));
        $fileUrl = trim((string) $request->input('file_url', ''));
        if ($fileKey === '' && $fileUrl === '') {
            Response::error(422, 'VALIDATION_ERROR', 'file_key or file_url is required.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $proofId = Uuid::v4();

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO manual_payment_proofs (id, store_id, order_id, file_key, file_url, sender_name, bank_name, note, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $proofId,
                $store['id'],
                $orderId,
                $fileKey !== '' ? $fileKey : $fileUrl,
                $fileUrl !== '' ? $fileUrl : $fileKey,
                $request->input('sender_name') ?: null,
                $request->input('bank_name') ?: null,
                $request->input('note') ?: null,
                'pending',
                $now,
            ]);

            $pdo->prepare('UPDATE orders SET status = ?, payment_status = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                ->execute(['proof_submitted', 'pending_review', $now, $orderId, $store['id']]);

            $pdo->prepare(
                'INSERT INTO store_notifications (id, store_id, type, category, title, message, is_read, action_url, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)'
            )->execute([
                Uuid::v4(),
                $store['id'],
                'payment_proof',
                'orders',
                'Manual Transfer Proof Submitted',
                "Buyer uploaded a payment receipt for order {$order['order_number']}.",
                "/dashboard/orders/{$orderId}",
                $now,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(500, 'PROOF_SUBMIT_FAILED', 'Failed to submit payment proof: ' . $e->getMessage());
        }

        Response::created('Manual payment proof submitted for merchant review.', [
            'proof_id' => $proofId,
            'order_id' => $orderId,
            'status' => 'proof_submitted',
            'payment_status' => 'pending_review',
        ]);
    }

    public static function getPublicOrder(Request $request, PDO $pdo, array $config, array $store, string $orderId): never
    {
        $stmt = $pdo->prepare(
            'SELECT o.*, c.email AS customer_email, c.name AS customer_name
             FROM orders o
             INNER JOIN customers c ON c.id = o.customer_id AND c.store_id = o.store_id
             WHERE o.id = ? AND o.store_id = ?
             LIMIT 1'
        );
        $stmt->execute([$orderId, $store['id']]);
        $order = $stmt->fetch();

        if (!$order) {
            Response::error(404, 'ORDER_NOT_FOUND', 'Order not found.');
        }

        $itemsStmt = $pdo->prepare(
            'SELECT oi.*, p.digital_file_key
             FROM order_items oi
             LEFT JOIN products p ON p.id = oi.product_id AND p.store_id = oi.store_id
             WHERE oi.order_id = ? AND oi.store_id = ?'
        );
        $itemsStmt->execute([$orderId, $store['id']]);
        $items = $itemsStmt->fetchAll();

        $downloads = [];
        $apiBase = rtrim((string) ($config['api_base_url'] ?? ''), '/');
        $isPaid = $order['payment_status'] === 'paid';

        foreach ($items as &$item) {
            if ($isPaid && $item['product_type'] === 'digital' && !empty($item['digital_file_key'])) {
                $payload = json_encode([
                    'store_id' => $store['id'],
                    'order_id' => $orderId,
                    'file_key' => $item['digital_file_key'],
                    'exp' => time() + 900, // 15-minute signed URL guardrail
                ], JSON_THROW_ON_ERROR);
                $token = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
                $sig = hash_hmac('sha256', $token, (string) $config['jwt']['secret']);
                $signedUrl = $apiBase . '/v1/storefront/downloads?token=' . urlencode($token) . '&sig=' . urlencode($sig);
                $downloads[] = [
                    'product_id' => $item['product_id'],
                    'product_name' => $item['product_name'],
                    'download_url' => $signedUrl,
                    'expires_in' => 900,
                ];
            }
            unset($item['digital_file_key']);
        }
        unset($item);

        Response::ok('Order status fetched.', [
            'id' => $order['id'],
            'order_number' => $order['order_number'],
            'status' => $order['status'],
            'payment_status' => $order['payment_status'],
            'payment_channel' => $order['payment_channel'],
            'subtotal_minor' => (int) $order['subtotal_minor'],
            'shipping_minor' => (int) $order['shipping_minor'],
            'buyer_fee_minor' => (int) $order['buyer_fee_minor'],
            'total_paid_minor' => (int) $order['total_paid_minor'],
            'paid_at' => $order['paid_at'],
            'items' => $items,
            'digital_downloads' => $downloads,
        ]);
    }

    public static function downloadDigital(Request $request, PDO $pdo, array $config): never
    {
        $token = (string) $request->query('token', '');
        $sig = (string) $request->query('sig', '');
        $expected = hash_hmac('sha256', $token, (string) $config['jwt']['secret']);
        if ($token === '' || !hash_equals($expected, $sig)) {
            Response::error(403, 'INVALID_DOWNLOAD_LINK', 'Digital download link is invalid.');
        }

        $remainder = strlen($token) % 4;
        $padded = $remainder > 0 ? $token . str_repeat('=', 4 - $remainder) : $token;
        $claims = json_decode((string) base64_decode(strtr($padded, '-_', '+/'), true), true);
        if (!is_array($claims) || (int) ($claims['exp'] ?? 0) < time()) {
            Response::error(403, 'EXPIRED_DOWNLOAD_LINK', 'Digital download link has expired.');
        }

        $stmt = $pdo->prepare('SELECT payment_status FROM orders WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$claims['order_id'], $claims['store_id']]);
        if ($stmt->fetchColumn() !== 'paid') {
            Response::error(403, 'ORDER_NOT_PAID', 'Order payment has not been verified.');
        }

        $fileKey = (string) $claims['file_key'];
        $localPath = rtrim((string) $config['storage']['local_dir'], '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($fileKey, '/'));

        if (is_file($localPath)) {
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($localPath) . '"');
            header('Content-Length: ' . filesize($localPath));
            readfile($localPath);
            exit;
        }

        Response::ok('Digital file entitlement verified.', [
            'file_key' => $fileKey,
            'order_id' => $claims['order_id'],
        ]);
    }
}
