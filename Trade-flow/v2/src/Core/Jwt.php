<?php
declare(strict_types=1);

namespace TradeFlow\Core;

use RuntimeException;

/**
 * Pure-PHP HS256 JWT signer & verifier (zero external dependencies for cPanel portability).
 */
final class Jwt
{
    public static function encode(array $payload, string $secret, int $ttlSeconds = 604800, string $issuer = 'tradeflow-v2-api'): string
    {
        $now = time();
        $claims = array_merge($payload, [
            'iss' => $issuer,
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
        ]);

        $headerB64 = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'HS256'], JSON_THROW_ON_ERROR));
        $payloadB64 = self::base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', "$headerB64.$payloadB64", $secret, true);
        $sigB64 = self::base64UrlEncode($signature);

        return "$headerB64.$payloadB64.$sigB64";
    }

    public static function decode(string $token, string $secret): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed JWT token.');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $header = json_decode(self::base64UrlDecode($headerB64), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            throw new RuntimeException('Unsupported JWT algorithm.');
        }

        $expectedSig = self::base64UrlEncode(hash_hmac('sha256', "$headerB64.$payloadB64", $secret, true));
        if (!hash_equals($expectedSig, $sigB64)) {
            throw new RuntimeException('Invalid JWT signature.');
        }

        $claims = json_decode(self::base64UrlDecode($payloadB64), true);
        if (!is_array($claims)) {
            throw new RuntimeException('Invalid JWT claims.');
        }

        if (isset($claims['exp']) && time() >= (int) $claims['exp']) {
            throw new RuntimeException('JWT token expired.');
        }

        return $claims;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url segment.');
        }
        return $decoded;
    }
}
