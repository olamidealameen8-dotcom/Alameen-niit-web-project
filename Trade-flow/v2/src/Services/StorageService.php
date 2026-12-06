<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

/**
 * Presigned Upload Service (Spec Section 05 & 06 Guardrails):
 * - Allowlisted MIME types: image/jpeg, image/png, image/webp, application/pdf
 * - Max file size: 5MB
 * - Randomized object keys scoped to store_id
 * - Supports local HMAC-signed upload tokens (works immediately on XAMPP/cPanel)
 *   and Cloudflare R2 / AWS S3 SigV4 presigned PUT URLs when configured.
 */
final class StorageService
{
    public const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public static function createPresignedUpload(
        string $storeId,
        string $purpose,
        string $mimeType,
        int $sizeBytes,
        array $config
    ): array {
        $mimeType = strtolower(trim($mimeType));
        if (!isset(self::ALLOWED_MIMES[$mimeType])) {
            Response::error(422, 'INVALID_MIME_TYPE', 'Allowed MIME types: image/jpeg, image/png, image/webp, application/pdf.');
        }

        $maxBytes = (int) ($config['storage']['max_upload_bytes'] ?? (5 * 1024 * 1024));
        if ($sizeBytes <= 0 || $sizeBytes > $maxBytes) {
            Response::error(422, 'FILE_TOO_LARGE', sprintf('File size must be between 1 byte and %d bytes (5MB).', $maxBytes));
        }

        $allowedPurposes = ['product_media', 'category_image', 'storefront_asset', 'digital_product', 'payment_proof'];
        if (!in_array($purpose, $allowedPurposes, true)) {
            $purpose = 'product_media';
        }

        $ext = self::ALLOWED_MIMES[$mimeType];
        $randomId = Uuid::v4();
        $objectKey = sprintf('stores/%s/%s/%s.%s', $storeId, $purpose, $randomId, $ext);
        $expiresIn = (int) ($config['storage']['upload_token_ttl'] ?? 900);
        $expiresAt = time() + $expiresIn;

        $driver = (string) ($config['storage']['driver'] ?? 'local');
        if ($driver === 's3' && !empty($config['storage']['s3']['bucket'])) {
            return self::createS3PresignedPut($objectKey, $mimeType, $expiresIn, $config);
        }

        $apiBase = rtrim((string) ($config['api_base_url'] ?? ''), '/');
        $payload = json_encode([
            'store_id' => $storeId,
            'object_key' => $objectKey,
            'mime_type' => $mimeType,
            'max_bytes' => $maxBytes,
            'exp' => $expiresAt,
        ], JSON_THROW_ON_ERROR);
        $token = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $token, (string) $config['jwt']['secret']);

        return [
            'driver' => 'local',
            'method' => 'PUT',
            'upload_url' => $apiBase . '/v1/uploads/direct?token=' . urlencode($token) . '&sig=' . urlencode($sig),
            'public_url' => $apiBase . '/storage/uploads/' . $objectKey,
            'object_key' => $objectKey,
            'headers' => [
                'Content-Type' => $mimeType,
            ],
            'expires_in' => $expiresIn,
        ];
    }

    public static function verifyUploadToken(string $token, string $sig, array $config): ?array
    {
        $expected = hash_hmac('sha256', $token, (string) $config['jwt']['secret']);
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $remainder = strlen($token) % 4;
        $padded = $remainder > 0 ? $token . str_repeat('=', 4 - $remainder) : $token;
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        if ($decoded === false) {
            return null;
        }
        $data = json_decode($decoded, true);
        if (!is_array($data) || (int) ($data['exp'] ?? 0) < time()) {
            return null;
        }
        return $data;
    }

    private static function createS3PresignedPut(string $objectKey, string $mimeType, int $expiresIn, array $config): array
    {
        $s3 = $config['storage']['s3'];
        $endpoint = rtrim((string) $s3['endpoint'], '/');
        $bucket = (string) $s3['bucket'];
        $region = (string) ($s3['region'] ?: 'auto');
        $accessKey = (string) $s3['access_key'];
        $secretKey = (string) $s3['secret_key'];

        $host = parse_url($endpoint, PHP_URL_HOST) ?: '';
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $credentialScope = "$dateStamp/$region/s3/aws4_request";
        $canonicalUri = '/' . $bucket . '/' . str_replace('%2F', '/', rawurlencode($objectKey));

        $queryParams = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "$accessKey/$credentialScope",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expiresIn,
            'X-Amz-SignedHeaders' => 'content-type;host',
        ];
        ksort($queryParams);
        $canonicalQuery = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
        $canonicalHeaders = "content-type:$mimeType\nhost:$host\n";
        $canonicalRequest = "PUT\n$canonicalUri\n$canonicalQuery\n$canonicalHeaders\ncontent-type;host\nUNSIGNED-PAYLOAD";

        $stringToSign = "AWS4-HMAC-SHA256\n$amzDate\n$credentialScope\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $uploadUrl = "$endpoint$canonicalUri?$canonicalQuery&X-Amz-Signature=$signature";
        $publicBase = rtrim((string) ($s3['public_base_url'] ?: "$endpoint/$bucket"), '/');

        return [
            'driver' => 's3',
            'method' => 'PUT',
            'upload_url' => $uploadUrl,
            'public_url' => "$publicBase/$objectKey",
            'object_key' => $objectKey,
            'headers' => [
                'Content-Type' => $mimeType,
            ],
            'expires_in' => $expiresIn,
        ];
    }
}
