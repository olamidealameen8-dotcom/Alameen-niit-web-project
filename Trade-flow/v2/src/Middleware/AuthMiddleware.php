<?php
declare(strict_types=1);

namespace TradeFlow\Middleware;

use PDO;
use RuntimeException;
use TradeFlow\Core\Jwt;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;

/**
 * Verifies Bearer JWT and loads the authenticated user record.
 */
final class AuthMiddleware
{
    public static function requireUser(Request $request, PDO $pdo, array $config): array
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '') {
            Response::error(401, 'UNAUTHORIZED', 'Missing Authorization Bearer token.');
        }

        try {
            $claims = Jwt::decode($token, $config['jwt']['secret']);
        } catch (RuntimeException $e) {
            Response::error(401, 'INVALID_TOKEN', $e->getMessage());
        }

        $userId = (string) ($claims['sub'] ?? '');
        if ($userId === '') {
            Response::error(401, 'INVALID_TOKEN', 'Token subject is missing.');
        }

        $stmt = $pdo->prepare('SELECT id, email, full_name, phone, email_verified_at, avatar_url, created_at FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            Response::error(401, 'USER_NOT_FOUND', 'Authenticated user no longer exists.');
        }

        return $user;
    }
}
