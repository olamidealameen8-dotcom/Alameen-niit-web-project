<?php
declare(strict_types=1);

namespace TradeFlow\Services;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

/**
 * Idempotency Guard (Non-Negotiable Rule #4).
 * Replays stored responses for identical (store_id, idempotency_key, payload_hash),
 * and rejects key reuse with a different payload (HTTP 409 IDEMPOTENCY_CONFLICT).
 */
final class IdempotencyService
{
    public static function requireKey(Request $request): string
    {
        $key = trim((string) ($request->header('idempotency-key') ?? ''));
        if ($key === '' || strlen($key) > 128) {
            Response::error(400, 'MISSING_IDEMPOTENCY_KEY', 'Idempotency-Key header (1-128 chars) is required for this operation.');
        }
        return $key;
    }

    public static function checkReplay(PDO $pdo, string $storeId, string $key, string $route, array $payload): string
    {
        $requestHash = hash('sha256', $route . '|' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $stmt = $pdo->prepare(
            'SELECT request_hash, response_status, response_body
             FROM idempotency_keys
             WHERE store_id = ? AND idempotency_key = ?
             LIMIT 1'
        );
        $stmt->execute([$storeId, $key]);
        $existing = $stmt->fetch();

        if ($existing) {
            if (!hash_equals((string) $existing['request_hash'], $requestHash)) {
                Response::error(409, 'IDEMPOTENCY_CONFLICT', 'Idempotency-Key was already used with a different request payload.');
            }
            if (!headers_sent()) {
                http_response_code((int) $existing['response_status']);
                header('Content-Type: application/json; charset=UTF-8');
                header('X-Idempotent-Replay: true');
            }
            echo $existing['response_body'];
            exit;
        }

        return $requestHash;
    }

    public static function storeResponse(
        PDO $pdo,
        string $storeId,
        string $key,
        string $route,
        string $requestHash,
        int $statusCode,
        array $envelope
    ): string {
        $json = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $pdo->prepare(
            'INSERT INTO idempotency_keys (id, store_id, idempotency_key, route, request_hash, response_status, response_body, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            Uuid::v4(),
            $storeId,
            $key,
            $route,
            $requestHash,
            $statusCode,
            $json,
            gmdate('Y-m-d H:i:s'),
        ]);

        return $json;
    }
}
