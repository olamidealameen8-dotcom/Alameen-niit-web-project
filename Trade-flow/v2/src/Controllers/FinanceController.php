<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use RuntimeException;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\IdempotencyService;
use TradeFlow\Services\LedgerService;
use TradeFlow\Services\PaystackService;

final class FinanceController
{
    public static function wallet(PDO $pdo, array $activeStore): never
    {
        $summary = LedgerService::getWalletSummary($pdo, $activeStore['id']);

        $accStmt = $pdo->prepare(
            'SELECT id, nuban, bank_code, bank_name, account_name, is_primary, verified_at
             FROM payout_accounts
             WHERE store_id = ?
             ORDER BY is_primary DESC, created_at DESC'
        );
        $accStmt->execute([$activeStore['id']]);
        $accounts = $accStmt->fetchAll();
        foreach ($accounts as &$a) {
            $a['is_primary'] = (bool) $a['is_primary'];
        }
        unset($a);

        $payoutStmt = $pdo->prepare(
            'SELECT pr.id, pr.amount_minor, pr.status, pr.provider_ref, pr.failure_reason, pr.settled_at, pr.created_at,
                    pa.nuban, pa.bank_name, pa.account_name
             FROM payout_requests pr
             INNER JOIN payout_accounts pa ON pa.id = pr.payout_account_id AND pa.store_id = pr.store_id
             WHERE pr.store_id = ?
             ORDER BY pr.created_at DESC
             LIMIT 10'
        );
        $payoutStmt->execute([$activeStore['id']]);
        $recentPayouts = $payoutStmt->fetchAll();
        foreach ($recentPayouts as &$p) {
            $p['amount_minor'] = (int) $p['amount_minor'];
        }
        unset($p);

        Response::ok('Wallet summary fetched.', [
            'currency_code' => $activeStore['currency_code'],
            'balances' => $summary,
            'payout_accounts' => $accounts,
            'recent_payouts' => $recentPayouts,
        ]);
    }

    public static function transactions(Request $request, PDO $pdo, array $activeStore): never
    {
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(50, max(1, (int) $request->query('limit', 20)));
        $offset = ($page - 1) * $limit;

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM ledger_entries WHERE store_id = ?');
        $countStmt->execute([$activeStore['id']]);
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $stmt = $pdo->prepare(
            'SELECT le.id, le.journal_id, la.account_type, le.direction, le.amount_minor, le.ref_type, le.ref_id, le.description, le.created_at
             FROM ledger_entries le
             INNER JOIN ledger_accounts la ON la.id = le.account_id
             WHERE le.store_id = ?
             ORDER BY le.created_at DESC
             LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute([$activeStore['id']]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['amount_minor'] = (int) $r['amount_minor'];
        }
        unset($r);

        Response::ok('Ledger transactions fetched.', $rows, [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ]);
    }

    public static function verifyNuban(Request $request, PDO $pdo, array $config, array $user, array $activeStore): never
    {
        $nuban = trim((string) $request->input('nuban', ''));
        $bankCode = trim((string) $request->input('bank_code', ''));
        $bankName = trim((string) $request->input('bank_name', 'Nigerian Bank'));
        $isPrimary = $request->input('is_primary', true) ? 1 : 0;

        if (!preg_match('/^\d{10}$/', $nuban) || $bankCode === '') {
            Response::error(422, 'VALIDATION_ERROR', 'Valid 10-digit nuban and bank_code are required.');
        }

        try {
            $resolved = PaystackService::resolveNuban($nuban, $bankCode, $config);
        } catch (RuntimeException $e) {
            Response::error(422, 'NUBAN_VERIFICATION_FAILED', $e->getMessage());
        }

        $now = gmdate('Y-m-d H:i:s');
        $existingStmt = $pdo->prepare('SELECT id FROM payout_accounts WHERE store_id = ? AND nuban = ? AND bank_code = ? LIMIT 1');
        $existingStmt->execute([$activeStore['id'], $nuban, $bankCode]);
        $existingId = $existingStmt->fetchColumn();

        $pdo->beginTransaction();
        try {
            if ($isPrimary) {
                $pdo->prepare('UPDATE payout_accounts SET is_primary = 0 WHERE store_id = ?')
                    ->execute([$activeStore['id']]);
            }

            if ($existingId) {
                $accountId = (string) $existingId;
                $pdo->prepare(
                    'UPDATE payout_accounts SET bank_name = ?, account_name = ?, recipient_code = ?, is_primary = ?, verified_at = ?, updated_at = ?
                     WHERE id = ? AND store_id = ?'
                )->execute([$bankName, $resolved['account_name'], $resolved['recipient_code'], $isPrimary, $now, $now, $accountId, $activeStore['id']]);
            } else {
                $accountId = Uuid::v4();
                $pdo->prepare(
                    'INSERT INTO payout_accounts (id, store_id, nuban, bank_code, bank_name, account_name, recipient_code, is_primary, verified_at, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$accountId, $activeStore['id'], $nuban, $bankCode, $bankName, $resolved['account_name'], $resolved['recipient_code'], $isPrimary, $now, $now, $now]);
            }

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                Uuid::v4(),
                $activeStore['id'],
                $user['id'],
                'payout_account.verified',
                'payout_account',
                $accountId,
                json_encode(['nuban' => $nuban, 'bank_code' => $bankCode, 'mode' => $resolved['mode']]),
                $request->ip(),
                $now,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(500, 'PAYOUT_ACCOUNT_SAVE_FAILED', 'Failed to save payout account: ' . $e->getMessage());
        }

        Response::ok('NUBAN bank account verified and saved.', [
            'id' => $accountId,
            'nuban' => $nuban,
            'bank_code' => $bankCode,
            'bank_name' => $bankName,
            'account_name' => $resolved['account_name'],
            'is_primary' => (bool) $isPrimary,
            'mode' => $resolved['mode'],
        ]);
    }

    public static function withdraw(Request $request, PDO $pdo, array $config, array $user, array $activeStore): never
    {
        $idempotencyKey = IdempotencyService::requireKey($request);
        $input = $request->allInput();
        $requestHash = IdempotencyService::checkReplay($pdo, $activeStore['id'], $idempotencyKey, '/v1/merchant/payouts/withdraw', $input);

        $amountRaw = $request->input('amount_minor', 0);
        if (is_float($amountRaw) || (is_string($amountRaw) && str_contains($amountRaw, '.')) || !is_numeric($amountRaw)) {
            Response::error(422, 'INVALID_MONEY_TYPE', 'amount_minor must be an integer in kobo.');
        }
        $amountMinor = (int) $amountRaw;
        if ($amountMinor < 10000) { // Minimum ₦100.00 withdrawal
            Response::error(422, 'VALIDATION_ERROR', 'Minimum withdrawal amount is 10000 kobo (₦100.00).');
        }

        $accountId = trim((string) $request->input('payout_account_id', ''));
        if ($accountId !== '') {
            $accStmt = $pdo->prepare('SELECT * FROM payout_accounts WHERE id = ? AND store_id = ? LIMIT 1');
            $accStmt->execute([$accountId, $activeStore['id']]);
        } else {
            $accStmt = $pdo->prepare('SELECT * FROM payout_accounts WHERE store_id = ? ORDER BY is_primary DESC, created_at DESC LIMIT 1');
            $accStmt->execute([$activeStore['id']]);
        }
        $account = $accStmt->fetch();
        if (!$account) {
            Response::error(422, 'NO_VERIFIED_NUBAN', 'Verify a NUBAN bank account before requesting a payout.');
        }

        $payoutId = Uuid::v4();
        $providerRef = 'TRF_' . strtoupper(bin2hex(random_bytes(6)));
        $now = gmdate('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            $wallet = LedgerService::getWalletSummary($pdo, $activeStore['id']);
            if ($wallet['available_minor'] < $amountMinor) {
                $pdo->rollBack();
                Response::error(
                    409,
                    'INSUFFICIENT_AVAILABLE_BALANCE',
                    'Requested amount exceeds available wallet balance.',
                    ['available_minor' => $wallet['available_minor'], 'requested_minor' => $amountMinor]
                );
            }

            $pdo->prepare(
                'INSERT INTO payout_requests (id, store_id, payout_account_id, amount_minor, status, idempotency_key, provider_ref, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$payoutId, $activeStore['id'], $account['id'], $amountMinor, 'processing', $idempotencyKey, $providerRef, $now, $now]);

            // Double-Entry Hold: available -> payout_hold
            LedgerService::holdForPayout($pdo, $activeStore['id'], $payoutId, $amountMinor);

            try {
                $transfer = PaystackService::initiateTransfer(
                    $amountMinor,
                    (string) ($account['recipient_code'] ?: ''),
                    $providerRef,
                    'TradeFlow Payout - ' . $activeStore['slug'],
                    $config
                );
                $finalStatus = $transfer['status'];
                $settledAt = null;
                if ($finalStatus === 'settled') {
                    LedgerService::settlePayout($pdo, $activeStore['id'], $payoutId, $amountMinor);
                    $settledAt = $now;
                }
                $pdo->prepare('UPDATE payout_requests SET status = ?, settled_at = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                    ->execute([$finalStatus, $settledAt, $now, $payoutId, $activeStore['id']]);
            } catch (RuntimeException $transferErr) {
                LedgerService::rollbackPayoutHold($pdo, $activeStore['id'], $payoutId, $amountMinor);
                $pdo->prepare('UPDATE payout_requests SET status = ?, failure_reason = ?, updated_at = ? WHERE id = ? AND store_id = ?')
                    ->execute(['failed', $transferErr->getMessage(), $now, $payoutId, $activeStore['id']]);
                $pdo->commit();
                Response::error(502, 'PAYOUT_TRANSFER_FAILED', 'Transfer failed and wallet hold was rolled back: ' . $transferErr->getMessage());
            }

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                Uuid::v4(),
                $activeStore['id'],
                $user['id'],
                'payout.requested',
                'payout_request',
                $payoutId,
                json_encode(['amount_minor' => $amountMinor, 'nuban' => $account['nuban'], 'status' => $finalStatus]),
                $request->ip(),
                $now,
            ]);

            $responseData = [
                'payout_request' => [
                    'id' => $payoutId,
                    'amount_minor' => $amountMinor,
                    'status' => $finalStatus,
                    'provider_ref' => $providerRef,
                    'account_name' => $account['account_name'],
                    'nuban' => $account['nuban'],
                    'bank_name' => $account['bank_name'],
                ],
                'balances' => LedgerService::getWalletSummary($pdo, $activeStore['id']),
            ];

            IdempotencyService::storeResponse($pdo, $activeStore['id'], $idempotencyKey, '/v1/merchant/payouts/withdraw', $requestHash, 201, [
                'success' => true,
                'message' => 'Payout request initiated.',
                'data' => $responseData,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'PAYOUT_FAILED', 'Payout processing failed: ' . $e->getMessage());
        }

        Response::created('Payout request initiated.', $responseData);
    }
}
