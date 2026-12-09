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

final class InvoiceController
{
    public static function index(Request $request, PDO $pdo, array $activeStore): never
    {
        $tab = strtolower(trim((string) $request->query('tab', 'all'))); // all | unpaid | paid
        $status = trim((string) $request->query('status', ''));

        $where = ['i.store_id = ?'];
        $params = [$activeStore['id']];

        if ($status !== '') {
            $where[] = 'i.status = ?';
            $params[] = $status;
        } elseif ($tab === 'unpaid') {
            $where[] = "i.status IN ('draft', 'sent', 'viewed', 'partially_paid', 'overdue')";
        } elseif ($tab === 'paid') {
            $where[] = "i.status = 'paid'";
        }

        $whereSql = implode(' AND ', $where);
        $stmt = $pdo->prepare(
            "SELECT i.*, c.name AS customer_name, c.email AS customer_email
             FROM invoices i
             INNER JOIN customers c ON c.id = i.customer_id AND c.store_id = i.store_id
             WHERE $whereSql
             ORDER BY i.created_at DESC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['allow_partial_payment'] = (bool) $r['allow_partial_payment'];
            $r['subtotal_minor'] = (int) $r['subtotal_minor'];
            $r['amount_due_minor'] = (int) $r['amount_due_minor'];
            $r['amount_paid_minor'] = (int) $r['amount_paid_minor'];
            $r['remaining_due_minor'] = max(0, $r['amount_due_minor'] - $r['amount_paid_minor']);
            $r['items_json'] = json_decode((string) $r['items_json'], true) ?: [];
        }
        unset($r);

        Response::ok('Invoices fetched.', $rows);
    }

    public static function create(Request $request, PDO $pdo, array $activeStore): never
    {
        $items = $request->input('items');
        if (!is_array($items) || empty($items)) {
            Response::error(422, 'VALIDATION_ERROR', 'items must be a non-empty array.');
        }

        $customerIn = $request->input('customer');
        $customerId = $request->input('customer_id');
        if (!$customerId && (!is_array($customerIn) || !filter_var((string) ($customerIn['email'] ?? ''), FILTER_VALIDATE_EMAIL))) {
            Response::error(422, 'VALIDATION_ERROR', 'customer_id or valid customer.email is required.');
        }

        $subtotalMinor = 0;
        $cleanItems = [];
        foreach ($items as $idx => $item) {
            $desc = trim((string) ($item['description'] ?? ''));
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unitRaw = $item['unit_price_minor'] ?? 0;
            if ($desc === '' || is_float($unitRaw) || !is_numeric($unitRaw) || (int) $unitRaw < 0) {
                Response::error(422, 'VALIDATION_ERROR', "items[$idx] needs description and integer unit_price_minor in kobo.");
            }
            $unitMinor = (int) $unitRaw;
            $lineTotal = $qty * $unitMinor;
            $subtotalMinor += $lineTotal;
            $cleanItems[] = [
                'description' => $desc,
                'quantity' => $qty,
                'unit_price_minor' => $unitMinor,
                'line_total_minor' => $lineTotal,
            ];
        }

        if ($subtotalMinor < 10000) {
            Response::error(422, 'VALIDATION_ERROR', 'Invoice total must be at least 10000 kobo (₦100.00).');
        }

        $now = gmdate('Y-m-d H:i:s');
        $invoiceId = Uuid::v4();
        $invoiceNumber = 'INV-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $allowPartial = !empty($request->input('allow_partial_payment')) ? 1 : 0;
        $title = trim((string) $request->input('title', "Invoice $invoiceNumber"));
        $dueDate = $request->input('due_date') ?: gmdate('Y-m-d H:i:s', time() + 7 * 86400);

        $pdo->beginTransaction();
        try {
            if ($customerId) {
                $cChk = $pdo->prepare('SELECT id FROM customers WHERE id = ? AND store_id = ? LIMIT 1');
                $cChk->execute([(string) $customerId, $activeStore['id']]);
                if (!$cChk->fetch()) {
                    $pdo->rollBack();
                    Response::error(404, 'CUSTOMER_NOT_FOUND', 'Customer not found in this store.');
                }
            } else {
                $email = strtolower(trim((string) $customerIn['email']));
                $cStmt = $pdo->prepare('SELECT id FROM customers WHERE store_id = ? AND email = ? LIMIT 1');
                $cStmt->execute([$activeStore['id'], $email]);
                $customerId = $cStmt->fetchColumn();
                if ($customerId) {
                    $customerId = (string) $customerId;
                } else {
                    $customerId = Uuid::v4();
                    $pdo->prepare(
                        'INSERT INTO customers (id, store_id, email, phone, name, total_spent_minor, orders_count, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?)'
                    )->execute([
                        $customerId,
                        $activeStore['id'],
                        $email,
                        $customerIn['phone'] ?? null,
                        trim((string) ($customerIn['name'] ?? 'Customer')),
                        $now,
                        $now,
                    ]);
                }
            }

            $pdo->prepare(
                'INSERT INTO invoices (id, store_id, customer_id, invoice_number, title, status, allow_partial_payment, items_json, subtotal_minor, amount_due_minor, amount_paid_minor, due_date, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
            )->execute([
                $invoiceId,
                $activeStore['id'],
                $customerId,
                $invoiceNumber,
                $title,
                'draft',
                $allowPartial,
                json_encode($cleanItems, JSON_THROW_ON_ERROR),
                $subtotalMinor,
                $subtotalMinor,
                $dueDate,
                $now,
                $now,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'INVOICE_CREATE_FAILED', 'Failed to create invoice: ' . $e->getMessage());
        }

        Response::created('Invoice created.', [
            'id' => $invoiceId,
            'invoice_number' => $invoiceNumber,
            'title' => $title,
            'status' => 'draft',
            'allow_partial_payment' => (bool) $allowPartial,
            'subtotal_minor' => $subtotalMinor,
            'amount_due_minor' => $subtotalMinor,
            'amount_paid_minor' => 0,
            'remaining_due_minor' => $subtotalMinor,
            'due_date' => $dueDate,
            'items' => $cleanItems,
        ]);
    }

    public static function showMerchant(PDO $pdo, array $activeStore, string $invoiceId): never
    {
        $stmt = $pdo->prepare(
            'SELECT i.*, c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone
             FROM invoices i
             INNER JOIN customers c ON c.id = i.customer_id AND c.store_id = i.store_id
             WHERE i.id = ? AND i.store_id = ? LIMIT 1'
        );
        $stmt->execute([$invoiceId, $activeStore['id']]);
        $inv = $stmt->fetch();
        if (!$inv) {
            Response::error(404, 'INVOICE_NOT_FOUND', 'Invoice not found.');
        }

        $payStmt = $pdo->prepare('SELECT * FROM invoice_payments WHERE invoice_id = ? AND store_id = ? ORDER BY created_at DESC');
        $payStmt->execute([$invoiceId, $activeStore['id']]);
        $payments = $payStmt->fetchAll();

        $inv['allow_partial_payment'] = (bool) $inv['allow_partial_payment'];
        $inv['amount_due_minor'] = (int) $inv['amount_due_minor'];
        $inv['amount_paid_minor'] = (int) $inv['amount_paid_minor'];
        $inv['remaining_due_minor'] = max(0, $inv['amount_due_minor'] - $inv['amount_paid_minor']);
        $inv['items'] = json_decode((string) $inv['items_json'], true) ?: [];
        $inv['payments'] = $payments;

        Response::ok('Invoice fetched.', $inv);
    }

    public static function send(PDO $pdo, array $activeStore, string $invoiceId): never
    {
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$invoiceId, $activeStore['id']]);
        $inv = $stmt->fetch();
        if (!$inv) {
            Response::error(404, 'INVOICE_NOT_FOUND', 'Invoice not found.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $newStatus = $inv['status'] === 'draft' ? 'sent' : $inv['status'];
        $pdo->prepare('UPDATE invoices SET status = ?, sent_at = COALESCE(sent_at, ?), updated_at = ? WHERE id = ? AND store_id = ?')
            ->execute([$newStatus, $now, $now, $invoiceId, $activeStore['id']]);

        Response::ok('Invoice marked as sent.', [
            'id' => $invoiceId,
            'status' => $newStatus,
            'public_url' => 'https://pay.tradeflow.app/invoices/' . $invoiceId,
        ]);
    }

    public static function getPublic(PDO $pdo, string $invoiceId): never
    {
        $stmt = $pdo->prepare(
            'SELECT i.*, c.name AS customer_name, c.email AS customer_email, s.name AS store_name, s.slug AS store_slug, s.currency_code
             FROM invoices i
             INNER JOIN customers c ON c.id = i.customer_id AND c.store_id = i.store_id
             INNER JOIN stores s ON s.id = i.store_id
             WHERE i.id = ? LIMIT 1'
        );
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if (!$inv) {
            Response::error(404, 'INVOICE_NOT_FOUND', 'Invoice not found.');
        }

        if ($inv['status'] === 'sent') {
            $pdo->prepare('UPDATE invoices SET status = ?, updated_at = ? WHERE id = ?')
                ->execute(['viewed', gmdate('Y-m-d H:i:s'), $invoiceId]);
            $inv['status'] = 'viewed';
        }

        $payStmt = $pdo->prepare('SELECT id, amount_minor, status, paid_at, created_at FROM invoice_payments WHERE invoice_id = ? ORDER BY created_at DESC');
        $payStmt->execute([$invoiceId]);

        Response::ok('Invoice fetched.', [
            'id' => $inv['id'],
            'invoice_number' => $inv['invoice_number'],
            'title' => $inv['title'],
            'status' => $inv['status'],
            'allow_partial_payment' => (bool) $inv['allow_partial_payment'],
            'amount_due_minor' => (int) $inv['amount_due_minor'],
            'amount_paid_minor' => (int) $inv['amount_paid_minor'],
            'remaining_due_minor' => max(0, (int) $inv['amount_due_minor'] - (int) $inv['amount_paid_minor']),
            'due_date' => $inv['due_date'],
            'items' => json_decode((string) $inv['items_json'], true) ?: [],
            'payments' => $payStmt->fetchAll(),
            'store' => [
                'id' => $inv['store_id'],
                'name' => $inv['store_name'],
                'slug' => $inv['store_slug'],
                'currency_code' => $inv['currency_code'],
            ],
        ]);
    }

    public static function payPublic(Request $request, PDO $pdo, array $config, string $invoiceId): never
    {
        $stmt = $pdo->prepare(
            'SELECT i.*, c.email AS customer_email, s.fee_split_policy
             FROM invoices i
             INNER JOIN customers c ON c.id = i.customer_id AND c.store_id = i.store_id
             INNER JOIN stores s ON s.id = i.store_id
             WHERE i.id = ? LIMIT 1'
        );
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if (!$inv) {
            Response::error(404, 'INVOICE_NOT_FOUND', 'Invoice not found.');
        }

        if ($inv['status'] === 'paid') {
            Response::error(409, 'INVOICE_ALREADY_PAID', 'This invoice has already been paid in full.');
        }

        $storeId = (string) $inv['store_id'];
        $idempotencyKey = IdempotencyService::requireKey($request);
        $input = $request->allInput();
        $requestHash = IdempotencyService::checkReplay($pdo, $storeId, $idempotencyKey, "/v1/invoices/$invoiceId/pay", $input);

        $remainingDue = max(0, (int) $inv['amount_due_minor'] - (int) $inv['amount_paid_minor']);
        $reqAmountRaw = $request->input('amount_minor', $remainingDue);
        if (is_float($reqAmountRaw) || !is_numeric($reqAmountRaw)) {
            Response::error(422, 'INVALID_MONEY_TYPE', 'amount_minor must be an integer in kobo.');
        }
        $payAmount = (int) $reqAmountRaw;

        if (!(bool) $inv['allow_partial_payment'] && $payAmount !== $remainingDue) {
            Response::error(422, 'PARTIAL_PAYMENT_DISABLED', 'Partial payment is disabled; full remaining balance is required.');
        }
        if ($payAmount < 10000 || $payAmount > $remainingDue) {
            Response::error(422, 'INVALID_PAYMENT_AMOUNT', "Payment amount must be between 10000 and $remainingDue kobo.");
        }

        $feeSplitPolicy = json_decode((string) ($inv['fee_split_policy'] ?? '{}'), true) ?: ['mode' => 'customer_100'];
        $fees = FeeCalculator::calculate($payAmount, 0, 0, $feeSplitPolicy, FeeCalculator::DEFAULT_FEE_RATE);

        $paymentId = Uuid::v4();
        $gatewayRef = 'INV_PAY_' . strtoupper(bin2hex(random_bytes(6)));
        $now = gmdate('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO invoice_payments (id, store_id, invoice_id, amount_minor, buyer_fee_minor, merchant_fee_minor, total_paid_minor, merchant_net_minor, gateway_reference, payment_channel, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $paymentId,
                $storeId,
                $invoiceId,
                $payAmount,
                $fees['buyer_fee_minor'],
                $fees['merchant_fee_minor'],
                $fees['buyer_total_minor'],
                $fees['merchant_net_minor'],
                $gatewayRef,
                'paystack',
                'pending',
                $now,
            ]);

            $init = PaystackService::initializeTransaction(
                (string) $inv['customer_email'],
                $fees['buyer_total_minor'],
                $gatewayRef,
                ['store_id' => $storeId, 'invoice_id' => $invoiceId, 'invoice_payment_id' => $paymentId],
                $config
            );

            $responseData = [
                'invoice_payment' => [
                    'id' => $paymentId,
                    'invoice_id' => $invoiceId,
                    'amount_minor' => $payAmount,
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

            IdempotencyService::storeResponse($pdo, $storeId, $idempotencyKey, "/v1/invoices/$invoiceId/pay", $requestHash, 201, [
                'success' => true,
                'message' => 'Invoice payment initialized.',
                'data' => $responseData,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'INVOICE_PAY_FAILED', 'Failed to initialize invoice payment: ' . $e->getMessage());
        }

        Response::created('Invoice payment initialized.', $responseData);
    }
}
