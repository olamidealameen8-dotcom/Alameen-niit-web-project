<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\LedgerService;
use TradeFlow\Services\PaystackService;
use TradeFlow\Services\StockService;

final class WebhookController
{
    public static function handle(Request $request, PDO $pdo, array $config, string $provider): never
    {
        $provider = strtolower(trim($provider));
        if ($provider !== 'paystack') {
            Response::error(404, 'UNSUPPORTED_PROVIDER', "Webhook provider '$provider' is not supported.");
        }

        // Security Guardrail: Strict HMAC-SHA512 validation on raw body BEFORE parsing JSON
        $rawBody = $request->rawBody();
        $signature = (string) ($request->header('x-paystack-signature') ?? '');
        if (!PaystackService::verifyWebhookSignature($rawBody, $signature, $config)) {
            Response::error(401, 'INVALID_WEBHOOK_SIGNATURE', 'Webhook HMAC signature verification failed.');
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            Response::error(400, 'INVALID_JSON', 'Malformed webhook JSON payload.');
        }

        $eventType = (string) ($payload['event'] ?? 'unknown');
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $reference = (string) ($data['reference'] ?? '');
        $eventId = (string) ($data['id'] ?? ($eventType . ':' . $reference));

        if ($eventId === ':' || $eventId === '') {
            Response::error(422, 'MISSING_EVENT_ID', 'Webhook event identifier missing.');
        }

        // Deduplicate via UNIQUE(provider, event_id)
        $dupCheck = $pdo->prepare('SELECT id FROM webhook_events WHERE provider = ? AND event_id = ? LIMIT 1');
        $dupCheck->execute([$provider, $eventId]);
        if ($dupCheck->fetch()) {
            Response::ok('Webhook event already processed (idempotent replay).', [
                'event_id' => $eventId,
                'deduplicated' => true,
            ]);
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO webhook_events (id, provider, event_id, event_type, payload_json, status, processed_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([Uuid::v4(), $provider, $eventId, $eventType, $rawBody, 'processed', $now, $now]);

            $result = ['event' => $eventType, 'event_id' => $eventId];

            if ($eventType === 'charge.success' && str_starts_with($reference, 'INV_PAY_')) {
                $ipStmt = $pdo->prepare('SELECT * FROM invoice_payments WHERE gateway_reference = ? LIMIT 1');
                $ipStmt->execute([$reference]);
                $invPayment = $ipStmt->fetch();

                if ($invPayment && $invPayment['status'] !== 'paid') {
                    $paidAmount = (int) ($data['amount'] ?? 0);
                    if ($paidAmount !== (int) $invPayment['total_paid_minor']) {
                        $pdo->rollBack();
                        Response::error(422, 'AMOUNT_MISMATCH', 'Paid webhook amount does not match invoice payment total.');
                    }

                    $invStmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? AND store_id = ? LIMIT 1');
                    $invStmt->execute([$invPayment['invoice_id'], $invPayment['store_id']]);
                    $invoice = $invStmt->fetch();

                    $storeStmt = $pdo->prepare('SELECT * FROM stores WHERE id = ? LIMIT 1');
                    $storeStmt->execute([$invPayment['store_id']]);
                    $store = $storeStmt->fetch();

                    $pdo->prepare('UPDATE invoice_payments SET status = ?, paid_at = ? WHERE id = ? AND store_id = ?')
                        ->execute(['paid', $now, $invPayment['id'], $invPayment['store_id']]);

                    $newPaid = (int) $invoice['amount_paid_minor'] + (int) $invPayment['amount_minor'];
                    $newInvStatus = $newPaid >= (int) $invoice['amount_due_minor'] ? 'paid' : 'partially_paid';

                    $pdo->prepare('UPDATE invoices SET amount_paid_minor = ?, status = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                        ->execute([$newPaid, $newInvStatus, $now, $invoice['id'], $invoice['store_id']]);

                    LedgerService::recordVerifiedInvoicePayment($pdo, $store, $invoice, $invPayment);

                    $pdo->prepare(
                        'UPDATE customers SET total_spent_minor = total_spent_minor + ?, last_order_at = ?, updated_at = ? WHERE id = ? AND store_id = ?'
                    )->execute([$paidAmount, $now, $now, $invoice['customer_id'], $invoice['store_id']]);

                    $result['invoice_id'] = $invoice['id'];
                    $result['invoice_status'] = $newInvStatus;
                }
            } elseif ($eventType === 'charge.success' && $reference !== '') {
                $orderStmt = $pdo->prepare('SELECT * FROM orders WHERE gateway_reference = ? LIMIT 1');
                $orderStmt->execute([$reference]);
                $order = $orderStmt->fetch();

                if ($order && $order['payment_status'] !== 'paid') {
                    $paidAmount = (int) ($data['amount'] ?? 0);
                    if ($paidAmount !== (int) $order['total_paid_minor']) {
                        $pdo->rollBack();
                        Response::error(422, 'AMOUNT_MISMATCH', 'Paid webhook amount does not match order total.');
                    }

                    $storeStmt = $pdo->prepare('SELECT * FROM stores WHERE id = ? LIMIT 1');
                    $storeStmt->execute([$order['store_id']]);
                    $store = $storeStmt->fetch();

                    $pdo->prepare(
                        'UPDATE orders SET status = ?, payment_status = ?, paid_at = ?, updated_at = ? WHERE id = ? AND store_id = ?'
                    )->execute(['processing', 'paid', $now, $now, $order['id'], $order['store_id']]);

                    StockService::commitOrderStock($pdo, $order['store_id'], $order['id']);
                    LedgerService::recordVerifiedOrderPayment($pdo, $store, $order);

                    $pdo->prepare(
                        'UPDATE customers SET total_spent_minor = total_spent_minor + ?, orders_count = orders_count + 1, last_order_at = ?, updated_at = ?
                         WHERE id = ? AND store_id = ?'
                    )->execute([(int) $order['total_paid_minor'], $now, $now, $order['customer_id'], $order['store_id']]);

                    $pdo->prepare(
                        'INSERT INTO store_notifications (id, store_id, type, category, title, message, is_read, action_url, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)'
                    )->execute([
                        Uuid::v4(),
                        $order['store_id'],
                        'order_paid',
                        'orders',
                        'New Paid Order ' . $order['order_number'],
                        sprintf('Payment of ₦%s confirmed via Paystack.', number_format(((int) $order['total_paid_minor']) / 100, 2)),
                        "/dashboard/orders/{$order['id']}",
                        $now,
                    ]);

                    $result['order_id'] = $order['id'];
                    $result['order_status'] = 'processing';
                }
            } elseif (($eventType === 'transfer.success' || $eventType === 'transfer.failed') && $reference !== '') {
                $payoutStmt = $pdo->prepare('SELECT * FROM payout_requests WHERE provider_ref = ? LIMIT 1');
                $payoutStmt->execute([$reference]);
                $payout = $payoutStmt->fetch();

                if ($payout && $payout['status'] === 'processing') {
                    if ($eventType === 'transfer.success') {
                        LedgerService::settlePayout($pdo, $payout['store_id'], $payout['id'], (int) $payout['amount_minor']);
                        $pdo->prepare('UPDATE payout_requests SET status = ?, settled_at = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                            ->execute(['settled', $now, $now, $payout['id'], $payout['store_id']]);
                        $result['payout_status'] = 'settled';
                    } else {
                        LedgerService::rollbackPayoutHold($pdo, $payout['store_id'], $payout['id'], (int) $payout['amount_minor']);
                        $pdo->prepare('UPDATE payout_requests SET status = ?, failure_reason = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                            ->execute(['failed', (string) ($data['reason'] ?? 'Gateway transfer failed'), $now, $payout['id'], $payout['store_id']]);
                        $result['payout_status'] = 'failed';
                    }
                    $result['payout_id'] = $payout['id'];
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'WEBHOOK_PROCESSING_FAILED', 'Webhook processing failed: ' . $e->getMessage());
        }

        Response::ok('Webhook processed.', $result);
    }
}
