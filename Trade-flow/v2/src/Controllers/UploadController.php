<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Services\EntitlementService;
use TradeFlow\Services\StorageService;

final class UploadController
{
    public static function presign(Request $request, PDO $pdo, array $config, array $activeStore): never
    {
        $purpose = trim((string) $request->input('purpose', 'product_media'));
        $mimeType = trim((string) $request->input('mime_type', ''));
        $sizeBytes = (int) $request->input('size_bytes', 0);
        $productId = $request->input('product_id');

        if ($productId !== null && $productId !== '') {
            $entitlements = EntitlementService::resolve($pdo, $activeStore);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM product_media WHERE store_id = ? AND product_id = ?');
            $stmt->execute([$activeStore['id'], (string) $productId]);
            $currentCount = (int) ($stmt->fetchColumn() ?: 0);
            EntitlementService::requireProductImagesQuota($currentCount + 1, $entitlements);
        }

        $presigned = StorageService::createPresignedUpload(
            $activeStore['id'],
            $purpose,
            $mimeType,
            $sizeBytes,
            $config
        );

        Response::ok('Presigned upload generated.', $presigned);
    }

    public static function directLocalUpload(Request $request, array $config): never
    {
        $token = (string) $request->query('token', '');
        $sig = (string) $request->query('sig', '');

        $claims = StorageService::verifyUploadToken($token, $sig, $config);
        if (!$claims) {
            Response::error(403, 'INVALID_UPLOAD_TOKEN', 'Upload token is invalid or expired.');
        }

        $raw = $request->rawBody();
        $size = strlen($raw);
        if ($size === 0 || $size > (int) $claims['max_bytes']) {
            Response::error(422, 'INVALID_FILE_SIZE', 'Uploaded body is empty or exceeds max allowed size.');
        }

        if (class_exists('finfo')) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detectedMime = (string) $finfo->buffer($raw);
            if ($detectedMime !== $claims['mime_type']) {
                Response::error(422, 'MIME_MISMATCH', 'Uploaded file content does not match declared MIME type.');
            }
        }

        $baseDir = rtrim((string) $config['storage']['local_dir'], '/\\');
        $targetPath = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $claims['object_key']);
        $targetDir = dirname($targetPath);

        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            Response::error(500, 'STORAGE_ERROR', 'Could not prepare upload directory.');
        }

        if (file_put_contents($targetPath, $raw) === false) {
            Response::error(500, 'STORAGE_ERROR', 'Could not write uploaded file.');
        }

        $apiBase = rtrim((string) ($config['api_base_url'] ?? ''), '/');
        Response::created('File uploaded.', [
            'object_key' => $claims['object_key'],
            'public_url' => $apiBase . '/storage/uploads/' . $claims['object_key'],
            'size_bytes' => $size,
            'mime_type' => $claims['mime_type'],
        ]);
    }
}
