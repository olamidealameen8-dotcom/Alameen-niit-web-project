<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

final class CategoryController
{
    public static function index(PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare(
            'SELECT id, store_id, name, slug, image_url, sort_order, created_at, updated_at
             FROM categories
             WHERE store_id = ?
             ORDER BY sort_order ASC, name ASC'
        );
        $stmt->execute([$activeStore['id']]);
        $categories = $stmt->fetchAll();

        Response::ok('Categories fetched.', $categories);
    }

    public static function create(Request $request, PDO $pdo, array $activeStore): never
    {
        $name = trim((string) $request->input('name', ''));
        if ($name === '') {
            Response::error(422, 'VALIDATION_ERROR', 'Category name is required.');
        }

        $requestedSlug = trim((string) $request->input('slug', ''));
        $slug = Uuid::slugify($requestedSlug !== '' ? $requestedSlug : $name);
        $imageUrl = $request->input('image_url');
        $sortOrder = (int) $request->input('sort_order', 0);

        $check = $pdo->prepare('SELECT id FROM categories WHERE store_id = ? AND slug = ? LIMIT 1');
        $check->execute([$activeStore['id'], $slug]);
        if ($check->fetch()) {
            Response::error(409, 'CATEGORY_SLUG_EXISTS', 'A category with this slug already exists in your store.');
        }

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        $pdo->prepare(
            'INSERT INTO categories (id, store_id, name, slug, image_url, sort_order, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $activeStore['id'], $name, $slug, $imageUrl ?: null, $sortOrder, $now, $now]);

        $onboarding = json_decode((string) ($activeStore['onboarding_steps'] ?? '{}'), true) ?: [];
        $onboarding['first_category_added'] = true;
        $pdo->prepare('UPDATE stores SET onboarding_steps = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($onboarding, JSON_THROW_ON_ERROR), $now, $activeStore['id']]);

        Response::created('Category created.', [
            'id' => $id,
            'store_id' => $activeStore['id'],
            'name' => $name,
            'slug' => $slug,
            'image_url' => $imageUrl ?: null,
            'sort_order' => $sortOrder,
            'created_at' => $now,
        ]);
    }
}
