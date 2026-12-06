<?php
declare(strict_types=1);

namespace TradeFlow\Core;

/**
 * Standard API Response Envelope:
 * { "success": boolean, "message": string, "data": any, "meta"?: { page, limit, total }, "error_code"?: string }
 */
final class Response
{
    public static function json(
        int $statusCode,
        bool $success,
        string $message,
        mixed $data = null,
        ?array $meta = null,
        ?string $errorCode = null
    ): never {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=UTF-8');
        }

        $payload = [
            'success' => $success,
            'message' => $message,
            'data' => $data,
        ];

        if ($meta !== null) {
            $payload['meta'] = $meta;
        }

        if ($errorCode !== null) {
            $payload['error_code'] = $errorCode;
        }

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function ok(string $message, mixed $data = null, ?array $meta = null): never
    {
        self::json(200, true, $message, $data, $meta);
    }

    public static function created(string $message, mixed $data = null): never
    {
        self::json(201, true, $message, $data);
    }

    public static function error(
        int $statusCode,
        string $errorCode,
        string $message,
        mixed $data = null
    ): never {
        self::json($statusCode, false, $message, $data, null, $errorCode);
    }
}
