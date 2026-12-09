<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Services\EntitlementService;

final class SettingsController
{
    public static function updatePayments(Request $request, PDO $pdo, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);

        $currentPolicy = json_decode((string) ($activeStore['fee_split_policy'] ?? '{}'), true) ?: ['mode' => 'customer_100', 'custom_pct' => 0];
        $currentChannels = json_decode((string) ($activeStore['payment_channels'] ?? '{}'), true) ?: [
            'paystack' => true,
            'manual_bank_transfer' => false,
            'cod' => false,
            'bank_details' => null,
        ];

        $incomingPolicy = $request->input('fee_split_policy');
        if (is_array($incomingPolicy)) {
            $mode = (string) ($incomingPolicy['mode'] ?? $currentPolicy['mode']);
            if (!in_array($mode, ['customer_100', 'merchant_100', 'split_50_50', 'custom'], true)) {
                Response::error(422, 'VALIDATION_ERROR', 'Invalid fee_split_policy.mode.');
            }
            $customPct = (float) ($incomingPolicy['custom_pct'] ?? ($currentPolicy['custom_pct'] ?? 0));
            $currentPolicy = ['mode' => $mode, 'custom_pct' => $customPct];
        }

        $incomingChannels = $request->input('payment_channels');
        if (is_array($incomingChannels)) {
            if (!empty($incomingChannels['manual_bank_transfer'])) {
                EntitlementService::requireFeature($entitlements, 'manual_bank_transfer');
            }
            $currentChannels = array_merge($currentChannels, $incomingChannels);
        }

        $pdo->prepare('UPDATE stores SET fee_split_policy = ?, payment_channels = ?, updated_at = ? WHERE id = ?')
            ->execute([
                json_encode($currentPolicy, JSON_THROW_ON_ERROR),
                json_encode($currentChannels, JSON_THROW_ON_ERROR),
                gmdate('Y-m-d H:i:s'),
                $activeStore['id'],
            ]);

        Response::ok('Payment settings updated.', [
            'fee_split_policy' => $currentPolicy,
            'payment_channels' => $currentChannels,
        ]);
    }
}
