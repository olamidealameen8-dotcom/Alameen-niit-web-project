<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\EntitlementService;

final class ProductController
{
    public static function index(Request $request, PDO $pdo, array $activeStore): never
    {
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(50, max(1, (int) $request->query('limit', 20)));
        $offset = ($page - 1) * $limit;
        $status = trim((string) $request->query('status', ''));
        $type = trim((string) $request->query('type', ''));
        $search = trim((string) $request->query('search', ''));

        $where = ['p.store_id = ?'];
        $params = [$activeStore['id']];

        if (in_array($status, ['draft', 'active', 'archived'], true)) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        } else {
            $where[] = 'p.status != ?';
            $params[] = 'archived';
        }

        if (in_array($type, ['physical', 'digital'], true)) {
            $where[] = 'p.product_type = ?';
            $params[] = $type;
        }

        if ($search !== '') {
            $where[] = '(p.name LIKE ? OR p.slug LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM products p WHERE $whereSql");
        $countStmt->execute($params);
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $stmt = $pdo->prepare(
            "SELECT p.*, c.name AS category_name, c.slug AS category_slug
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id AND c.store_id = p.store_id
             WHERE $whereSql
             ORDER BY p.created_at DESC
             LIMIT $limit OFFSET $offset"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $data = self::hydrateProducts($pdo, $activeStore['id'], $rows, false);

        Response::ok('Products fetched.', $data, [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ]);
    }

    public static function show(PDO $pdo, array $activeStore, string $productId): never
    {
        $stmt = $pdo->prepare(
            'SELECT p.*, c.name AS category_name, c.slug AS category_slug
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id AND c.store_id = p.store_id
             WHERE p.id = ? AND p.store_id = ?
             LIMIT 1'
        );
        $stmt->execute([$productId, $activeStore['id']]);
        $row = $stmt->fetch();

        if (!$row) {
            Response::error(404, 'PRODUCT_NOT_FOUND', 'Product not found in this store.');
        }

        $hydrated = self::hydrateProducts($pdo, $activeStore['id'], [$row], false);
        Response::ok('Product fetched.', $hydrated[0]);
    }

    public static function create(Request $request, PDO $pdo, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        EntitlementService::requireProductQuota($pdo, $activeStore['id'], $entitlements);

        $name = trim((string) $request->input('name', ''));
        if ($name === '') {
            Response::error(422, 'VALIDATION_ERROR', 'Product name is required.');
        }

        $productType = strtolower(trim((string) $request->input('product_type', 'physical')));
        if (!in_array($productType, ['physical', 'digital'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'product_type must be "physical" or "digital".');
        }

        $status = strtolower(trim((string) $request->input('status', 'active')));
        if (!in_array($status, ['draft', 'active'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'status must be "draft" or "active".');
        }

        // Enforce Non-Negotiable Rule #1: Zero Floating-Point Money (integer minor units / kobo)
        $basePriceMinor = self::parseMinorUnits($request->input('base_price_minor', 0), 'base_price_minor');
        $compareAtRaw = $request->input('compare_at_minor');
        $compareAtMinor = $compareAtRaw !== null ? self::parseMinorUnits($compareAtRaw, 'compare_at_minor') : null;

        $categoryId = $request->input('category_id');
        if ($categoryId !== null && $categoryId !== '') {
            $catCheck = $pdo->prepare('SELECT id FROM categories WHERE id = ? AND store_id = ? LIMIT 1');
            $catCheck->execute([(string) $categoryId, $activeStore['id']]);
            if (!$catCheck->fetch()) {
                Response::error(422, 'INVALID_CATEGORY', 'category_id does not belong to this store.');
            }
        } else {
            $categoryId = null;
        }

        $media = $request->input('media', []);
        if (!is_array($media)) {
            Response::error(422, 'VALIDATION_ERROR', 'media must be an array.');
        }
        EntitlementService::requireProductImagesQuota(count($media), $entitlements);

        $variants = $request->input('variants', []);
        if (!is_array($variants)) {
            Response::error(422, 'VALIDATION_ERROR', 'variants must be an array.');
        }

        $requestedSlug = trim((string) $request->input('slug', ''));
        $slug = Uuid::slugify($requestedSlug !== '' ? $requestedSlug : $name);
        $slugCheck = $pdo->prepare('SELECT id FROM products WHERE store_id = ? AND slug = ? LIMIT 1');
        $slugCheck->execute([$activeStore['id'], $slug]);
        if ($slugCheck->fetch()) {
            $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        }

        $productId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $descriptionHtml = $request->input('description_html');
        $digitalFileKey = $productType === 'digital' ? ($request->input('digital_file_key') ?: null) : null;
        $customFields = $request->input('custom_fields_schema');
        $dimensions = $request->input('dimensions_json');
        $seo = $request->input('seo_json');

        if (empty($variants)) {
            $variants = [[
                'sku' => strtoupper(substr($slug, 0, 12)) . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)),
                'options_json' => new \stdClass(),
                'price_minor' => $basePriceMinor,
                'stock_qty' => (int) $request->input('stock_qty', 0),
                'is_default' => true,
            ]];
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO products (id, store_id, category_id, product_type, status, name, slug, description_html, base_price_minor, compare_at_minor, digital_file_key, custom_fields_schema, dimensions_json, seo_json, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $productId,
                $activeStore['id'],
                $categoryId,
                $productType,
                $status,
                $name,
                $slug,
                $descriptionHtml,
                $basePriceMinor,
                $compareAtMinor,
                $digitalFileKey,
                $customFields !== null ? json_encode($customFields, JSON_THROW_ON_ERROR) : null,
                $dimensions !== null ? json_encode($dimensions, JSON_THROW_ON_ERROR) : null,
                $seo !== null ? json_encode($seo, JSON_THROW_ON_ERROR) : null,
                $now,
                $now,
            ]);

            $variantInsert = $pdo->prepare(
                'INSERT INTO product_variants (id, store_id, product_id, sku, options_json, price_minor, stock_qty, reserved_qty, is_default, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
            );

            foreach ($variants as $idx => $v) {
                $sku = trim((string) ($v['sku'] ?? ''));
                if ($sku === '') {
                    $sku = strtoupper(substr($slug, 0, 10)) . '-' . ($idx + 1) . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                }
                $priceMinor = self::parseMinorUnits($v['price_minor'] ?? $basePriceMinor, "variants[$idx].price_minor");
                $stockQty = max(0, (int) ($v['stock_qty'] ?? 0));
                $optionsJson = json_encode($v['options_json'] ?? new \stdClass(), JSON_THROW_ON_ERROR);
                $isDefault = !empty($v['is_default']) || $idx === 0 ? 1 : 0;

                $variantInsert->execute([
                    Uuid::v4(),
                    $activeStore['id'],
                    $productId,
                    $sku,
                    $optionsJson,
                    $priceMinor,
                    $stockQty,
                    $isDefault,
                    $now,
                    $now,
                ]);
            }

            $mediaInsert = $pdo->prepare(
                'INSERT INTO product_media (id, store_id, product_id, object_key, url, mime_type, size_bytes, sort_order, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($media as $idx => $m) {
                $objectKey = trim((string) ($m['object_key'] ?? ''));
                $url = trim((string) ($m['url'] ?? ''));
                $mimeType = trim((string) ($m['mime_type'] ?? 'image/jpeg'));
                $sizeBytes = max(0, (int) ($m['size_bytes'] ?? 0));
                if ($objectKey === '' && $url === '') {
                    continue;
                }
                $mediaInsert->execute([
                    Uuid::v4(),
                    $activeStore['id'],
                    $productId,
                    $objectKey !== '' ? $objectKey : $url,
                    $url !== '' ? $url : $objectKey,
                    $mimeType,
                    $sizeBytes,
                    $idx,
                    $now,
                ]);
            }

            $onboarding = json_decode((string) ($activeStore['onboarding_steps'] ?? '{}'), true) ?: [];
            $onboarding['first_product_added'] = true;
            $pdo->prepare('UPDATE stores SET onboarding_steps = ?, updated_at = ? WHERE id = ?')
                ->execute([json_encode($onboarding, JSON_THROW_ON_ERROR), $now, $activeStore['id']]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(422, 'PRODUCT_CREATE_FAILED', 'Failed to create product: ' . $e->getMessage());
        }

        $stmt = $pdo->prepare(
            'SELECT p.*, c.name AS category_name, c.slug AS category_slug
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id AND c.store_id = p.store_id
             WHERE p.id = ? AND p.store_id = ? LIMIT 1'
        );
        $stmt->execute([$productId, $activeStore['id']]);
        $row = $stmt->fetch();

        $hydrated = self::hydrateProducts($pdo, $activeStore['id'], [$row], false);
        Response::created('Product created.', $hydrated[0]);
    }

    public static function update(Request $request, PDO $pdo, array $activeStore, string $productId): never
    {
        $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$productId, $activeStore['id']]);
        $existing = $stmt->fetch();

        if (!$existing) {
            Response::error(404, 'PRODUCT_NOT_FOUND', 'Product not found in this store.');
        }

        $entitlements = EntitlementService::resolve($pdo, $activeStore);

        $name = trim((string) $request->input('name', $existing['name']));
        $status = strtolower(trim((string) $request->input('status', $existing['status'])));
        if (!in_array($status, ['draft', 'active', 'archived'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'Invalid product status.');
        }

        $basePriceMinor = $request->input('base_price_minor') !== null
            ? self::parseMinorUnits($request->input('base_price_minor'), 'base_price_minor')
            : (int) $existing['base_price_minor'];

        $compareAtRaw = $request->input('compare_at_minor');
        $compareAtMinor = $compareAtRaw !== null
            ? self::parseMinorUnits($compareAtRaw, 'compare_at_minor')
            : ($existing['compare_at_minor'] !== null ? (int) $existing['compare_at_minor'] : null);

        $media = $request->input('media');
        if ($media !== null) {
            if (!is_array($media)) {
                Response::error(422, 'VALIDATION_ERROR', 'media must be an array.');
            }
            EntitlementService::requireProductImagesQuota(count($media), $entitlements);
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE products
                 SET name = ?, status = ?, description_html = ?, base_price_minor = ?, compare_at_minor = ?,
                     custom_fields_schema = ?, dimensions_json = ?, seo_json = ?, updated_at = ?
                 WHERE id = ? AND store_id = ?'
            )->execute([
                $name,
                $status,
                $request->input('description_html', $existing['description_html']),
                $basePriceMinor,
                $compareAtMinor,
                $request->input('custom_fields_schema') !== null ? json_encode($request->input('custom_fields_schema'), JSON_THROW_ON_ERROR) : $existing['custom_fields_schema'],
                $request->input('dimensions_json') !== null ? json_encode($request->input('dimensions_json'), JSON_THROW_ON_ERROR) : $existing['dimensions_json'],
                $request->input('seo_json') !== null ? json_encode($request->input('seo_json'), JSON_THROW_ON_ERROR) : $existing['seo_json'],
                $now,
                $productId,
                $activeStore['id'],
            ]);

            if (is_array($media)) {
                $pdo->prepare('DELETE FROM product_media WHERE product_id = ? AND store_id = ?')
                    ->execute([$productId, $activeStore['id']]);
                $mediaInsert = $pdo->prepare(
                    'INSERT INTO product_media (id, store_id, product_id, object_key, url, mime_type, size_bytes, sort_order, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($media as $idx => $m) {
                    $mediaInsert->execute([
                        Uuid::v4(),
                        $activeStore['id'],
                        $productId,
                        (string) ($m['object_key'] ?? $m['url'] ?? ''),
                        (string) ($m['url'] ?? $m['object_key'] ?? ''),
                        (string) ($m['mime_type'] ?? 'image/jpeg'),
                        max(0, (int) ($m['size_bytes'] ?? 0)),
                        $idx,
                        $now,
                    ]);
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(422, 'PRODUCT_UPDATE_FAILED', 'Failed to update product: ' . $e->getMessage());
        }

        self::show($pdo, $activeStore, $productId);
    }

    public static function delete(PDO $pdo, array $activeStore, string $productId): never
    {
        $stmt = $pdo->prepare('DELETE FROM products WHERE id = ? AND store_id = ?');
        $stmt->execute([$productId, $activeStore['id']]);

        if ($stmt->rowCount() === 0) {
            Response::error(404, 'PRODUCT_NOT_FOUND', 'Product not found in this store.');
        }

        Response::ok('Product deleted.', ['id' => $productId]);
    }

    public static function hydrateProducts(PDO $pdo, string $storeId, array $products, bool $isPublic): array
    {
        if (empty($products)) {
            return [];
        }

        $ids = array_column($products, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $varStmt = $pdo->prepare(
            "SELECT * FROM product_variants WHERE store_id = ? AND product_id IN ($placeholders) ORDER BY is_default DESC, created_at ASC"
        );
        $varStmt->execute(array_merge([$storeId], $ids));
        $variantsByProduct = [];
        foreach ($varStmt->fetchAll() as $v) {
            $stock = (int) $v['stock_qty'];
            $reserved = (int) $v['reserved_qty'];
            $variantsByProduct[$v['product_id']][] = [
                'id' => $v['id'],
                'sku' => $v['sku'],
                'options' => json_decode((string) $v['options_json'], true) ?: new \stdClass(),
                'price_minor' => (int) $v['price_minor'],
                'stock_qty' => $stock,
                'reserved_qty' => $reserved,
                'available_qty' => max(0, $stock - $reserved),
                'is_default' => (bool) $v['is_default'],
            ];
        }

        $mediaStmt = $pdo->prepare(
            "SELECT * FROM product_media WHERE store_id = ? AND product_id IN ($placeholders) ORDER BY sort_order ASC"
        );
        $mediaStmt->execute(array_merge([$storeId], $ids));
        $mediaByProduct = [];
        foreach ($mediaStmt->fetchAll() as $m) {
            $mediaByProduct[$m['product_id']][] = [
                'id' => $m['id'],
                'object_key' => $m['object_key'],
                'url' => $m['url'],
                'mime_type' => $m['mime_type'],
                'size_bytes' => (int) $m['size_bytes'],
                'sort_order' => (int) $m['sort_order'],
            ];
        }

        $result = [];
        foreach ($products as $p) {
            $item = [
                'id' => $p['id'],
                'store_id' => $p['store_id'],
                'category_id' => $p['category_id'],
                'category_name' => $p['category_name'] ?? null,
                'category_slug' => $p['category_slug'] ?? null,
                'product_type' => $p['product_type'],
                'status' => $p['status'],
                'name' => $p['name'],
                'slug' => $p['slug'],
                'description_html' => $p['description_html'],
                'base_price_minor' => (int) $p['base_price_minor'],
                'compare_at_minor' => $p['compare_at_minor'] !== null ? (int) $p['compare_at_minor'] : null,
                'custom_fields_schema' => $p['custom_fields_schema'] ? json_decode((string) $p['custom_fields_schema'], true) : null,
                'dimensions_json' => $p['dimensions_json'] ? json_decode((string) $p['dimensions_json'], true) : null,
                'seo_json' => $p['seo_json'] ? json_decode((string) $p['seo_json'], true) : null,
                'variants' => $variantsByProduct[$p['id']] ?? [],
                'media' => $mediaByProduct[$p['id']] ?? [],
                'created_at' => $p['created_at'],
                'updated_at' => $p['updated_at'],
            ];

            // Security guardrail: Never expose private digital_file_key on public storefront catalog!
            if (!$isPublic) {
                $item['digital_file_key'] = $p['digital_file_key'];
            }

            $result[] = $item;
        }

        return $result;
    }

    private static function parseMinorUnits(mixed $value, string $field): int
    {
        if (is_float($value) || (is_string($value) && str_contains($value, '.'))) {
            Response::error(422, 'INVALID_MONEY_TYPE', "$field must be an integer in minor units (kobo). Floating-point money is forbidden.");
        }
        if (!is_numeric($value) || (int) $value < 0) {
            Response::error(422, 'VALIDATION_ERROR', "$field must be a non-negative integer in kobo.");
        }
        return (int) $value;
    }
}
