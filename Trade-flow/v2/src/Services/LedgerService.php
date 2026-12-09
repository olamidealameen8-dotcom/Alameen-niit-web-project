<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use PDO;
use RuntimeException;
use TradeFlow\Core\Uuid;

/**
 * Immutable Double-Entry Financial Ledger (Spec Section 01 Rule #3 & 4.1).
 * Never mutates a balance column; all balances are computed from balanced
 * debit/credit rows in `ledger_entries` where SUM(debits) === SUM(credits).
 */
final class LedgerService
{
    public static function getOrCreateAccount(PDO $pdo, ?string $storeId, string $accountType, string $currency = 'NGN'): string
    {
        $accountCode = $storeId === null
            ? "platform:$accountType:$currency"
            : "store:$storeId:$accountType:$currency";

        $stmt = $pdo->prepare('SELECT id FROM ledger_accounts WHERE account_code = ? LIMIT 1');
        $stmt->execute([$accountCode]);
        $id = $stmt->fetchColumn();
        if ($id) {
            return (string) $id;
        }

        $newId = Uuid::v4();
        $pdo->prepare(
            'INSERT INTO ledger_accounts (id, store_id, account_code, account_type, currency_code, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$newId, $storeId, $accountCode, $accountType, $currency, gmdate('Y-m-d H:i:s')]);

        return $newId;
    }

    /**
     * Inserts a strictly balanced journal entry.
     * @param array<int, array{store_id: ?string, account_type: string, direction: string, amount_minor: int}> $lines
     */
    public static function postJournal(
        PDO $pdo,
        string $refType,
        string $refId,
        string $description,
        array $lines,
        string $currency = 'NGN'
    ): string {
        $debits = 0;
        $credits = 0;
        $resolvedLines = [];

        foreach ($lines as $line) {
            $amount = (int) $line['amount_minor'];
            if ($amount <= 0) {
                continue;
            }
            $dir = strtolower((string) $line['direction']);
            if ($dir !== 'debit' && $dir !== 'credit') {
                throw new RuntimeException('Invalid ledger direction: ' . $dir);
            }
            if ($dir === 'debit') {
                $debits += $amount;
            } else {
                $credits += $amount;
            }
            $resolvedLines[] = [
                'store_id' => $line['store_id'],
                'account_id' => self::getOrCreateAccount($pdo, $line['store_id'], $line['account_type'], $currency),
                'direction' => $dir,
                'amount_minor' => $amount,
            ];
        }

        if (empty($resolvedLines)) {
            return '';
        }

        if ($debits !== $credits) {
            throw new RuntimeException("Unbalanced ledger journal: debits ($debits) !== credits ($credits).");
        }

        $journalId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'INSERT INTO ledger_entries (id, store_id, journal_id, account_id, direction, amount_minor, ref_type, ref_id, description, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($resolvedLines as $rl) {
            $stmt->execute([
                Uuid::v4(),
                $rl['store_id'],
                $journalId,
                $rl['account_id'],
                $rl['direction'],
                $rl['amount_minor'],
                $refType,
                $refId,
                $description,
                $now,
            ]);
        }

        return $journalId;
    }

    public static function recordVerifiedOrderPayment(PDO $pdo, array $store, array $order): string
    {
        $buyerTotal = (int) $order['total_paid_minor'];
        $merchantNet = (int) $order['merchant_net_minor'];
        $platformTotalFee = (int) $order['buyer_fee_minor'] + (int) $order['merchant_fee_minor'];

        $referralCommission = 0;
        $referrerStoreId = $store['referred_by_store_id'] ?? null;
        if ($referrerStoreId && $platformTotalFee > 0 && !empty($store['created_at'])) {
            $storeCreatedTs = strtotime((string) $store['created_at']);
            $twelveMonthsAgo = strtotime('-12 months');
            if ($storeCreatedTs !== false && $storeCreatedTs >= $twelveMonthsAgo) {
                $referralCommission = (int) floor($platformTotalFee * 0.20);
            }
        }

        $platformRevenue = $platformTotalFee - $referralCommission;

        $lines = [
            [
                'store_id' => null,
                'account_type' => 'platform_gateway_clearing',
                'direction' => 'debit',
                'amount_minor' => $buyerTotal,
            ],
            [
                'store_id' => $store['id'],
                'account_type' => 'merchant_pending',
                'direction' => 'credit',
                'amount_minor' => $merchantNet,
            ],
        ];

        if ($platformRevenue > 0) {
            $lines[] = [
                'store_id' => null,
                'account_type' => 'platform_fee_revenue',
                'direction' => 'credit',
                'amount_minor' => $platformRevenue,
            ];
        }

        if ($referralCommission > 0 && $referrerStoreId) {
            $lines[] = [
                'store_id' => (string) $referrerStoreId,
                'account_type' => 'merchant_available',
                'direction' => 'credit',
                'amount_minor' => $referralCommission,
            ];
        }

        return self::postJournal(
            $pdo,
            'order_payment',
            (string) $order['id'],
            'Order payment verified: ' . $order['order_number'],
            $lines,
            (string) ($store['currency_code'] ?? 'NGN')
        );
    }

    public static function recordVerifiedInvoicePayment(PDO $pdo, array $store, array $invoice, array $invPayment): string
    {
        $buyerTotal = (int) $invPayment['total_paid_minor'];
        $merchantNet = (int) $invPayment['merchant_net_minor'];
        $platformTotalFee = (int) $invPayment['buyer_fee_minor'] + (int) $invPayment['merchant_fee_minor'];

        $referralCommission = 0;
        $referrerStoreId = $store['referred_by_store_id'] ?? null;
        if ($referrerStoreId && $platformTotalFee > 0 && !empty($store['created_at'])) {
            $storeCreatedTs = strtotime((string) $store['created_at']);
            if ($storeCreatedTs !== false && $storeCreatedTs >= strtotime('-12 months')) {
                $referralCommission = (int) floor($platformTotalFee * 0.20);
            }
        }
        $platformRevenue = $platformTotalFee - $referralCommission;

        $lines = [
            ['store_id' => null, 'account_type' => 'platform_gateway_clearing', 'direction' => 'debit', 'amount_minor' => $buyerTotal],
            ['store_id' => $store['id'], 'account_type' => 'merchant_available', 'direction' => 'credit', 'amount_minor' => $merchantNet],
        ];
        if ($platformRevenue > 0) {
            $lines[] = ['store_id' => null, 'account_type' => 'platform_fee_revenue', 'direction' => 'credit', 'amount_minor' => $platformRevenue];
        }
        if ($referralCommission > 0 && $referrerStoreId) {
            $lines[] = ['store_id' => (string) $referrerStoreId, 'account_type' => 'merchant_available', 'direction' => 'credit', 'amount_minor' => $referralCommission];
        }

        return self::postJournal(
            $pdo,
            'invoice_payment',
            (string) $invPayment['id'],
            'Invoice payment verified: ' . $invoice['invoice_number'],
            $lines,
            (string) ($store['currency_code'] ?? 'NGN')
        );
    }

    public static function releasePendingToAvailable(PDO $pdo, string $storeId, string $orderId, int $amountMinor, string $orderNumber = ''): string
    {
        if ($amountMinor <= 0) {
            return '';
        }

        return self::postJournal($pdo, 'order_settlement', $orderId, 'Order delivered settlement: ' . $orderNumber, [
            ['store_id' => $storeId, 'account_type' => 'merchant_pending', 'direction' => 'debit', 'amount_minor' => $amountMinor],
            ['store_id' => $storeId, 'account_type' => 'merchant_available', 'direction' => 'credit', 'amount_minor' => $amountMinor],
        ]);
    }

    public static function holdForPayout(PDO $pdo, string $storeId, string $payoutRequestId, int $amountMinor): string
    {
        return self::postJournal($pdo, 'payout_hold', $payoutRequestId, 'NUBAN payout hold', [
            ['store_id' => $storeId, 'account_type' => 'merchant_available', 'direction' => 'debit', 'amount_minor' => $amountMinor],
            ['store_id' => $storeId, 'account_type' => 'merchant_payout_hold', 'direction' => 'credit', 'amount_minor' => $amountMinor],
        ]);
    }

    public static function settlePayout(PDO $pdo, string $storeId, string $payoutRequestId, int $amountMinor): string
    {
        return self::postJournal($pdo, 'payout_settled', $payoutRequestId, 'NUBAN payout settled', [
            ['store_id' => $storeId, 'account_type' => 'merchant_payout_hold', 'direction' => 'debit', 'amount_minor' => $amountMinor],
            ['store_id' => null, 'account_type' => 'platform_gateway_clearing', 'direction' => 'credit', 'amount_minor' => $amountMinor],
        ]);
    }

    public static function rollbackPayoutHold(PDO $pdo, string $storeId, string $payoutRequestId, int $amountMinor): string
    {
        return self::postJournal($pdo, 'payout_rollback', $payoutRequestId, 'Failed NUBAN payout rollback', [
            ['store_id' => $storeId, 'account_type' => 'merchant_payout_hold', 'direction' => 'debit', 'amount_minor' => $amountMinor],
            ['store_id' => $storeId, 'account_type' => 'merchant_available', 'direction' => 'credit', 'amount_minor' => $amountMinor],
        ]);
    }

    public static function getWalletSummary(PDO $pdo, string $storeId): array
    {
        $stmt = $pdo->prepare(
            "SELECT la.account_type,
                    COALESCE(SUM(CASE WHEN le.direction = 'credit' THEN le.amount_minor ELSE -le.amount_minor END), 0) AS balance_minor,
                    COALESCE(SUM(CASE WHEN le.direction = 'credit' AND le.ref_type = 'order_payment' THEN le.amount_minor ELSE 0 END), 0) AS order_credits_minor
             FROM ledger_accounts la
             LEFT JOIN ledger_entries le ON le.account_id = la.id
             WHERE la.store_id = ?
             GROUP BY la.account_type"
        );
        $stmt->execute([$storeId]);

        $balances = [
            'available_minor' => 0,
            'pending_minor' => 0,
            'payout_hold_minor' => 0,
            'lifetime_earned_minor' => 0,
        ];

        foreach ($stmt->fetchAll() as $row) {
            $bal = (int) $row['balance_minor'];
            switch ($row['account_type']) {
                case 'merchant_available':
                    $balances['available_minor'] = $bal;
                    break;
                case 'merchant_pending':
                    $balances['pending_minor'] = $bal;
                    $balances['lifetime_earned_minor'] += (int) $row['order_credits_minor'];
                    break;
                case 'merchant_payout_hold':
                    $balances['payout_hold_minor'] = $bal;
                    break;
            }
        }

        return $balances;
    }

    public static function verifyGlobalInvariant(PDO $pdo): array
    {
        $row = $pdo->query(
            "SELECT COALESCE(SUM(CASE WHEN direction = 'debit' THEN amount_minor ELSE 0 END), 0) AS total_debits,
                    COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE 0 END), 0) AS total_credits
             FROM ledger_entries"
        )->fetch();

        $debits = (int) ($row['total_debits'] ?? 0);
        $credits = (int) ($row['total_credits'] ?? 0);

        return [
            'balanced' => $debits === $credits,
            'total_debits_minor' => $debits,
            'total_credits_minor' => $credits,
        ];
    }
}
