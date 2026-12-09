<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\FeeCalculator;
use TradeFlow\Services\IdempotencyService;
use TradeFlow\Services\PaystackService;

final class PaymentLinkController
{
    public static function index(PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare('SELECT * FROM payment_links WHERE store_id = ? ORDER BY created_at DESC');
        $stmt->execute([$activeStore['id']]);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['amount_minor'] = (int) $r['amount_minor'];
            $r['collect_shipping'] = (bool) $r['collect_shipping'];
            $r['is_active'] = (bool) $r['is_active'];
            $r['pay_url'] = 'https://pay.tradeflow.app/pay/' . $r['slug'];
        }
        unset($r);

        Response::ok('Payment links fetched.', $rows);
    }

    public static function create(Request $request, PDO $pdo, array $activeStore): never
    {
        $title = trim((string) $request->input('title', ''));
        if ($title === '') {
            Response::error(422, 'VALIDATION_ERROR', 'Payment link title is required.');
        }

        $mode = strtolower(trim((string) $request->input('mode', 'generic')));
        if (!in_array($mode, ['generic', 'product'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'mode must be "generic" or "product".');
        }

        $amountType = strtolower(trim((string) $request->input('amount_type', 'fixed')));
        if (!in_array($amountType, ['fixed', 'customer_decides'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'amount_type must be "fixed" or "customer_decides".');
        }

        $amountRaw = $request->input('amount_minor', 0);
        if (is_float($amountRaw) || (is_string($amountRaw) && str_contains($amountRaw, '.')) || !is_numeric($amountRaw)) {
            Response::error(422, 'INVALID_MONEY_TYPE', 'amount_minor must be an integer in kobo.');
        }
        $amountMinor = max(0, (int) $amountRaw);
        if ($amountType === 'fixed' && $amountMinor < 10000) {
            Response::error(422, 'VALIDATION_ERROR', 'Fixed payment links require amount_minor >= 10000 kobo (₦100.00).');
        }

        $productId = $request->input('product_id');
        if ($mode === 'product') {
            if (!$productId) {
                Response::error(422, 'VALIDATION_ERROR', 'product_id is required when mode is "product".');
            }
            $pChk = $pdo->prepare('SELECT id FROM products WHERE id = ? AND store_id = ? LIMIT 1');
            $pChk->execute([(string) $productId, $activeStore['id']]);
            if (!$pChk->fetch()) {
                Response::error(404, 'PRODUCT_NOT_FOUND', 'Product not found in this store.');
            }
        } else {
            $productId = null;
        }

        $requestedSlug = trim((string) $request->input('slug', ''));
        $slug = Uuid::slugify($requestedSlug !== '' ? $requestedSlug : $title);
        $slugChk = $pdo->prepare('SELECT id FROM payment_links WHERE slug = ? LIMIT 1');
        $slugChk->execute([$slug]);
        if ($slugChk->fetch()) {
            if ($requestedSlug !== '') {
                Response::error(409, 'SLUG_EXISTS', 'That payment link slug is already in use.');
            }
            $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        }

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $collectShipping = !empty($request->input('collect_shipping')) ? 1 : 0;
        $redirectUrl = $request->input('redirect_url') ?: null;
        $description = $request->input('description') ?: null;

        $pdo->prepare(
            'INSERT INTO payment_links (id, store_id, slug, title, description, mode, product_id, amount_type, amount_minor, collect_shipping, redirect_url, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
        )->execute([
            $id,
            $activeStore['id'],
            $slug,
            $title,
            $description,
            $mode,
            $productId,
            $amountType,
            $amountMinor,
            $collectShipping,
            $redirectUrl,
            $now,
            $now,
        ]);

        Response::created('Payment link created.', [
            'id' => $id,
            'store_id' => $activeStore['id'],
            'slug' => $slug,
            'pay_url' => 'https://pay.tradeflow.app/pay/' . $slug,
            'title' => $title,
            'description' => $description,
            'mode' => $mode,
            'product_id' => $productId,
            'amount_type' => $amountType,
            'amount_minor' => $amountMinor,
            'collect_shipping' => (bool) $collectShipping,
            'redirect_url' => $redirectUrl,
            'is_active' => true,
        ]);
    }

    public static function update(Request $request, PDO $pdo, array $activeStore, string $linkId): never
    {
        $stmt = $pdo->prepare('SELECT * FROM payment_links WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$linkId, $activeStore['id']]);
        $link = $stmt->fetch();
        if (!$link) {
            Response::error(404, 'PAYMENT_LINK_NOT_FOUND', 'Payment link not found.');
        }

        $title = trim((string) $request->input('title', $link['title']));
        $isActive = $request->input('is_active') !== null ? ($request->input('is_active') ? 1 : 0) : (int) $link['is_active'];
        $redirectUrl = $request->input('redirect_url', $link['redirect_url']);

        $pdo->prepare('UPDATE payment_links SET title = ?, is_active = ?, redirect_url = ?, updated_at = ? WHERE id = ? AND store_id = ?')
            ->execute([$title, $isActive, $redirectUrl, gmdate('Y-m-d H:i:s'), $linkId, $activeStore['id']]);

        Response::ok('Payment link updated.', [
            'id' => $linkId,
            'title' => $title,
            'is_active' => (bool) $isActive,
            'redirect_url' => $redirectUrl,
        ]);
    }

    public static function resolvePublic(PDO $pdo, string $slug): never
    {
        $stmt = $pdo->prepare(
            'SELECT pl.*, s.name AS store_name, s.slug AS store_slug, s.currency_code
             FROM payment_links pl
             INNER JOIN stores s ON s.id = pl.store_id
             WHERE pl.slug = ? AND pl.is_active = 1
             LIMIT 1'
        );
        $stmt->execute([$slug]);
        $link = $stmt->fetch();
        if (!$link) {
            Response::error(404, 'PAYMENT_LINK_NOT_FOUND', 'Payment link not found or inactive.');
        }

        $product = null;
        if (!empty($link['product_id'])) {
            $pStmt = $pdo->prepare('SELECT id, name, slug, base_price_minor FROM products WHERE id = ? AND store_id = ? LIMIT 1');
            $pStmt->execute([$link['product_id'], $link['store_id']]);
            $product = $pStmt->fetch() ?: null;
            if ($product) {
                $product['base_price_minor'] = (int) $product['base_price_minor'];
            }
        }

        Response::ok('Payment link resolved.', [
            'id' => $link['id'],
            'slug' => $link['slug'],
            'title' => $link['title'],
            'description' => $link['description'],
            'mode' => $link['mode'],
            'amount_type' => $link['amount_type'],
            'amount_minor' => (int) $link['amount_minor'],
            'collect_shipping' => (bool) $link['collect_shipping'],
            'redirect_url' => $link['redirect_url'],
            'store' => [
                'id' => $link['store_id'],
                'name' => $link['store_name'],
                'slug' => $link['store_slug'],
                'currency_code' => $link['currency_code'],
            ],
            'product' => $product,
        ]);
    }

    public static function checkoutPublic(Request $request, PDO $pdo, array $config, string $slug): never
    {
        $stmt = $pdo->prepare(
            'SELECT pl.*, s.fee_split_policy, s.slug AS store_slug
             FROM payment_links pl
             INNER JOIN stores s ON s.id = pl.store_id
             WHERE pl.slug = ? AND pl.is_active = 1
             LIMIT 1'
        );
        $stmt->execute([$slug]);
        $link = $stmt->fetch();
        if (!$link) {
            Response::error(404, 'PAYMENT_LINK_NOT_FOUND', 'Payment link not found or inactive.');
        }

        $storeId = (string) $link['store_id'];
        $idempotencyKey = IdempotencyService::requireKey($request);
        $input = $request->allInput();
        $requestHash = IdempotencyService::checkReplay($pdo, $storeId, $idempotencyKey, "/v1/pay/$slug/checkout", $input);

        $customerIn = $request->input('customer');
        if (!is_array($customerIn) || !filter_var((string) ($customerIn['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            Response::error(422, 'VALIDATION_ERROR', 'Valid customer.email is required.');
        }
        $custEmail = strtolower(trim((string) $customerIn['email']));
        $custName = trim((string) ($customerIn['name'] ?? 'Customer'));
        $custPhone = trim((string) ($customerIn['phone'] ?? ''));

        if ($link['amount_type'] === 'fixed') {
            $amountMinor = (int) $link['amount_minor'];
        } else {
            $rawAmt = $request->input('amount_minor', 0);
            if (is_float($rawAmt) || !is_numeric($rawAmt) || (int) $rawAmt < 10000) {
                Response::error(422, 'VALIDATION_ERROR', 'amount_minor must be an integer >= 10000 kobo (₦100.00).');
            }
            $amountMinor = (int) $rawAmt;
        }

        $feeSplitPolicy = json_decode((string) ($link['fee_split_policy'] ?? '{}'), true) ?: ['mode' => 'customer_100'];
        $fees = FeeCalculator::calculate($amountMinor, 0, 0, $feeSplitPolicy, FeeCalculator::DEFAULT_FEE_RATE);

        $now = gmdate('Y-m-d H:i:s');
        $orderId = Uuid::v4();
        $orderNumber = 'PL-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $gatewayRef = 'TF_PAY_' . strtoupper(bin2hex(random_bytes(6)));

        $pdo->beginTransaction();
        try {
            $custStmt = $pdo->prepare('SELECT id FROM customers WHERE store_id = ? AND email = ? LIMIT 1');
            $custStmt->execute([$storeId, $custEmail]);
            $customerId = $custStmt->fetchColumn();
            if ($customerId) {
                $customerId = (string) $customerId;
            } else {
                $customerId = Uuid::v4();
                $pdo->prepare(
                    'INSERT INTO customers (id, store_id, email, phone, name, total_spent_minor, orders_count, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?)'
                )->execute([$customerId, $storeId, $custEmail, $custPhone ?: null, $custName, $now, $now]);
            }

            $shippingAddr = $request->input('shipping_address');
            $pdo->prepare(
                'INSERT INTO orders (id, store_id, customer_id, order_number, status, payment_status, payment_channel, subtotal_minor, shipping_minor, discount_minor, buyer_fee_minor, merchant_fee_minor, total_paid_minor, merchant_net_minor, shipping_address, custom_inputs, gateway_reference, reserved_until, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $orderId,
                $storeId,
                $customerId,
                $orderNumber,
                'awaiting_payment',
                'unpaid',
                'paystack',
                $amountMinor,
                $fees['buyer_fee_minor'],
                $fees['merchant_fee_minor'],
                $fees['buyer_total_minor'],
                $fees['merchant_net_minor'],
                $shippingAddr !== null ? json_encode($shippingAddr, JSON_THROW_ON_ERROR) : null,
                json_encode(['payment_link_id' => $link['id'], 'payment_link_slug' => $slug]),
                $gatewayRef,
                gmdate('Y-m-d H:i:s', time() + 1800),
                $now,
                $now,
            ]);

            $init = PaystackService::initializeTransaction(
                $custEmail,
                $fees['buyer_total_minor'],
                $gatewayRef,
                ['store_id' => $storeId, 'order_id' => $orderId, 'payment_link_id' => $link['id']],
                $config,
                $link['redirect_url'] ? (string) $link['redirect_url'] : null
            );

            $responseData = [
                'order' => [
                    'id' => $orderId,
                    'order_number' => $orderNumber,
                    'status' => 'awaiting_payment',
                    'subtotal_minor' => $amountMinor,
                    'buyer_fee_minor' => $fees['buyer_fee_minor'],
                    'total_paid_minor' => $fees['buyer_total_minor'],
                ],
                'payment' => [
                    'reference' => $gatewayRef,
                    'authorization_url' => $init['authorization_url'],
                    'access_code' => $init['access_code'],
                    'mode' => $init['mode'],
                ],
            ];

            IdempotencyService::storeResponse($pdo, $storeId, $idempotencyKey, "/v1/pay/$slug/checkout", $requestHash, 201, [
                'success' => true,
                'message' => 'Payment link checkout initialized.',
                'data' => $responseData,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'PAYMENT_LINK_CHECKOUT_FAILED', 'Checkout failed: ' . $e->getMessage());
        }

        Response::created('Payment link checkout initialized.', $responseData);
    }
}
