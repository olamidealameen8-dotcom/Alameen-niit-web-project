<?php
declare(strict_types=1);

namespace TradeFlow\Services;

/**
 * Deterministic Fee-Splitting Calculator (Spec Section 4.1).
 * Shared contract with Frontend Simulator. All amounts are integer minor units (kobo).
 */
final class FeeCalculator
{
    public const DEFAULT_FEE_RATE = 0.02; // 2.0% platform/gateway rate

    public static function calculate(
        int $subtotalMinor,
        int $shippingMinor,
        int $discountMinor,
        array $feeSplitPolicy,
        float $feeRate = self::DEFAULT_FEE_RATE
    ): array {
        $taxableBase = max(0, $subtotalMinor + $shippingMinor - $discountMinor);
        $feeMinor = (int) round($taxableBase * $feeRate);

        $mode = (string) ($feeSplitPolicy['mode'] ?? 'customer_100');
        $customPctRaw = (float) ($feeSplitPolicy['custom_pct'] ?? 0);
        // Accept both 0..1 fraction (e.g. 0.3) and 0..100 percentage (e.g. 30)
        $customPct = $customPctRaw > 1.0 ? ($customPctRaw / 100.0) : $customPctRaw;
        $customPct = max(0.0, min(1.0, $customPct));

        switch ($mode) {
            case 'merchant_100':
                $buyerFee = 0;
                $merchantFee = $feeMinor;
                break;
            case 'split_50_50':
                $buyerFee = (int) ceil($feeMinor / 2);
                $merchantFee = $feeMinor - $buyerFee;
                break;
            case 'custom':
                $buyerFee = (int) ceil($feeMinor * $customPct);
                $merchantFee = $feeMinor - $buyerFee;
                break;
            case 'customer_100':
            default:
                $mode = 'customer_100';
                $buyerFee = $feeMinor;
                $merchantFee = 0;
                break;
        }

        return [
            'mode' => $mode,
            'taxable_base_minor' => $taxableBase,
            'total_fee_minor' => $feeMinor,
            'buyer_fee_minor' => $buyerFee,
            'merchant_fee_minor' => $merchantFee,
            'buyer_total_minor' => $taxableBase + $buyerFee,
            'merchant_net_minor' => max(0, $taxableBase - $merchantFee),
        ];
    }
}
