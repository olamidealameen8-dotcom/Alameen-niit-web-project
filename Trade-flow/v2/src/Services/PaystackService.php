<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use RuntimeException;

/**
 * Paystack Gateway & NUBAN Client.
 * Uses live Paystack API when PAYSTACK_SECRET_KEY is configured, and falls back
 * cleanly to deterministic sandbox simulation when no secret key is configured yet.
 */
final class PaystackService
{
    private const BASE_URL = 'https://api.paystack.co';

    public static function isConfigured(array $config): bool
    {
        return !empty($config['paystack']['secret_key']);
    }

    public static function initializeTransaction(
        string $email,
        int $amountMinor,
        string $reference,
        array $metadata,
        array $config,
        ?string $callbackUrl = null
    ): array {
        if (!self::isConfigured($config)) {
            $apiBase = rtrim((string) ($config['api_base_url'] ?? ''), '/');
            return [
                'mode' => 'sandbox_mock',
                'reference' => $reference,
                'authorization_url' => $apiBase . '/v1/storefront/checkout/mock-pay?reference=' . urlencode($reference),
                'access_code' => 'mock_' . substr(hash('sha256', $reference), 0, 16),
            ];
        }

        $payload = [
            'email' => $email,
            'amount' => $amountMinor,
            'reference' => $reference,
            'currency' => 'NGN',
            'metadata' => $metadata,
        ];
        if ($callbackUrl) {
            $payload['callback_url'] = $callbackUrl;
        }

        $resp = self::request('POST', '/transaction/initialize', $payload, (string) $config['paystack']['secret_key']);
        $data = $resp['data'] ?? [];

        return [
            'mode' => 'live',
            'reference' => (string) ($data['reference'] ?? $reference),
            'authorization_url' => (string) ($data['authorization_url'] ?? ''),
            'access_code' => (string) ($data['access_code'] ?? ''),
        ];
    }

    public static function resolveNuban(string $nuban, string $bankCode, array $config): array
    {
        if (!preg_match('/^\d{10}$/', $nuban)) {
            throw new RuntimeException('NUBAN account number must be exactly 10 digits.');
        }

        if (!self::isConfigured($config)) {
            return [
                'mode' => 'sandbox_mock',
                'account_number' => $nuban,
                'bank_code' => $bankCode,
                'account_name' => 'VERIFIED MERCHANT TEST (' . substr($nuban, -4) . ')',
                'recipient_code' => 'RCP_mock_' . substr(hash('sha256', $nuban . $bankCode), 0, 12),
            ];
        }

        $resp = self::request(
            'GET',
            '/bank/resolve?account_number=' . urlencode($nuban) . '&bank_code=' . urlencode($bankCode),
            null,
            (string) $config['paystack']['secret_key']
        );
        $data = $resp['data'] ?? [];

        $accountName = (string) ($data['account_name'] ?? '');
        if ($accountName === '') {
            throw new RuntimeException('Could not resolve NUBAN account name from Paystack.');
        }

        $rcpResp = self::request('POST', '/transferrecipient', [
            'type' => 'nuban',
            'name' => $accountName,
            'account_number' => $nuban,
            'bank_code' => $bankCode,
            'currency' => 'NGN',
        ], (string) $config['paystack']['secret_key']);

        return [
            'mode' => 'live',
            'account_number' => $nuban,
            'bank_code' => $bankCode,
            'account_name' => $accountName,
            'recipient_code' => (string) ($rcpResp['data']['recipient_code'] ?? ''),
        ];
    }

    public static function initiateTransfer(
        int $amountMinor,
        string $recipientCode,
        string $reference,
        string $reason,
        array $config
    ): array {
        if (!self::isConfigured($config)) {
            return [
                'mode' => 'sandbox_mock',
                'status' => 'processing',
                'transfer_code' => 'TRF_mock_' . substr(hash('sha256', $reference), 0, 12),
                'reference' => $reference,
            ];
        }

        $resp = self::request('POST', '/transfer', [
            'source' => 'balance',
            'amount' => $amountMinor,
            'recipient' => $recipientCode,
            'reference' => $reference,
            'reason' => $reason,
        ], (string) $config['paystack']['secret_key']);

        $data = $resp['data'] ?? [];
        $status = strtolower((string) ($data['status'] ?? 'pending'));

        return [
            'mode' => 'live',
            'status' => $status === 'success' ? 'settled' : 'processing',
            'transfer_code' => (string) ($data['transfer_code'] ?? ''),
            'reference' => (string) ($data['reference'] ?? $reference),
        ];
    }

    public static function verifyWebhookSignature(string $rawBody, string $signatureHeader, array $config): bool
    {
        $secret = (string) ($config['paystack']['webhook_secret'] ?: $config['paystack']['secret_key'] ?? '');
        if ($secret === '' || $signatureHeader === '') {
            return false;
        }
        $expected = hash_hmac('sha512', $rawBody, $secret);
        return hash_equals($expected, strtolower(trim($signatureHeader)));
    }

    private static function request(string $method, string $path, ?array $payload, string $secretKey): array
    {
        $ch = curl_init(self::BASE_URL . $path);
        $headers = [
            'Authorization: Bearer ' . $secretKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 20,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }

        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Paystack connection error: ' . $err);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || $httpCode >= 400 || empty($decoded['status'])) {
            $msg = is_array($decoded) ? ($decoded['message'] ?? 'Paystack request failed') : 'Invalid Paystack response';
            throw new RuntimeException($msg);
        }

        return $decoded;
    }
}
