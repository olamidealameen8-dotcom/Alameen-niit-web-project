<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\EntitlementService;

final class StorefrontController
{
    public static function defaultDraftConfig(string $storeName = 'TradeFlow Store'): array
    {
        return [
            'preset' => 'modern-lagos',
            'palette' => [
                'primary' => '#0F766E',
                'secondary' => '#111827',
                'accent' => '#F59E0B',
                'background' => '#FFFFFF',
                'surface' => '#F9FAFB',
                'text' => '#111827',
            ],
            'fonts' => [
                'heading' => 'Plus Jakarta Sans',
                'body' => 'Inter',
            ],
            'layout' => [
                'header_style' => 'sticky_search',
                'hero_style' => 'split_banner',
                'product_grid_cols' => 4,
                'card_aspect_ratio' => '4:5',
            ],
            'hero' => [
                'headline' => 'Welcome to ' . $storeName,
                'subheadline' => 'Discover curated products with fast nationwide delivery.',
                'cta_label' => 'Shop Now',
                'banner_url' => null,
            ],
            'features' => [
                'show_announcement_bar' => true,
                'announcement_text' => 'Nationwide delivery available across Nigeria',
                'show_search_bar' => true,
                'show_category_pills' => true,
                'show_quick_view' => true,
                'show_wishlist_button' => true,
                'show_stock_badge' => true,
                'show_low_stock_urgency' => true,
                'show_compare_at_price' => true,
                'show_reviews' => true,
                'show_whatsapp_chat' => true,
                'whatsapp_number' => null,
                'show_newsletter_signup' => true,
                'show_featured_collection' => true,
                'show_new_arrivals' => true,
                'show_about_section' => true,
                'enable_guest_checkout' => true,
                'enable_order_notes' => true,
                'enable_pickup_option' => true,
                'enable_currency_formatter' => true,
                'show_powered_by_tradeflow' => true,
            ],
        ];
    }

    public static function getDraft(PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare('SELECT * FROM storefront_configs WHERE store_id = ? LIMIT 1');
        $stmt->execute([$activeStore['id']]);
        $row = $stmt->fetch();

        $draft = $row ? (json_decode((string) $row['draft_config'], true) ?: []) : self::defaultDraftConfig($activeStore['name']);
        $published = ($row && !empty($row['published_config'])) ? json_decode((string) $row['published_config'], true) : null;
        $social = ($row && !empty($row['social_links'])) ? (json_decode((string) $row['social_links'], true) ?: new \stdClass()) : new \stdClass();

        Response::ok('Storefront draft loaded.', [
            'store_id' => $activeStore['id'],
            'draft_config' => $draft,
            'published_config' => $published,
            'published_version' => (int) ($row['published_version'] ?? 0),
            'about_page_html' => $row['about_page_html'] ?? null,
            'social_links' => $social,
        ]);
    }

    public static function updateDraft(Request $request, PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare('SELECT * FROM storefront_configs WHERE store_id = ? LIMIT 1');
        $stmt->execute([$activeStore['id']]);
        $row = $stmt->fetch();

        $currentDraft = $row ? (json_decode((string) $row['draft_config'], true) ?: []) : self::defaultDraftConfig($activeStore['name']);
        $incomingDraft = $request->input('draft_config');
        if ($incomingDraft !== null && !is_array($incomingDraft)) {
            Response::error(422, 'VALIDATION_ERROR', 'draft_config must be an object.');
        }

        $mergedDraft = is_array($incomingDraft) ? self::deepMerge($currentDraft, $incomingDraft) : $currentDraft;
        $aboutHtml = $request->input('about_page_html', $row['about_page_html'] ?? null);
        $socialLinks = $request->input('social_links');
        $socialJson = $socialLinks !== null
            ? json_encode($socialLinks, JSON_THROW_ON_ERROR)
            : ($row['social_links'] ?? json_encode(new \stdClass()));

        $now = gmdate('Y-m-d H:i:s');
        $draftJson = json_encode($mergedDraft, JSON_THROW_ON_ERROR);

        if ($row) {
            $pdo->prepare(
                'UPDATE storefront_configs SET draft_config = ?, about_page_html = ?, social_links = ?, updated_at = ? WHERE store_id = ?'
            )->execute([$draftJson, $aboutHtml, $socialJson, $now, $activeStore['id']]);
        } else {
            $pdo->prepare(
                'INSERT INTO storefront_configs (store_id, draft_config, published_config, published_version, about_page_html, social_links, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$activeStore['id'], $draftJson, null, 0, $aboutHtml, $socialJson, $now]);
        }

        // Update onboarding flag
        $onboarding = json_decode((string) ($activeStore['onboarding_steps'] ?? '{}'), true) ?: [];
        $onboarding['storefront_customized'] = true;
        $pdo->prepare('UPDATE stores SET onboarding_steps = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($onboarding, JSON_THROW_ON_ERROR), $now, $activeStore['id']]);

        Response::ok('Storefront draft saved.', [
            'draft_config' => $mergedDraft,
            'about_page_html' => $aboutHtml,
            'social_links' => json_decode((string) $socialJson, true) ?: new \stdClass(),
        ]);
    }

    public static function publish(Request $request, PDO $pdo, array $user, array $activeStore): never
    {
        $stmt = $pdo->prepare('SELECT * FROM storefront_configs WHERE store_id = ? LIMIT 1');
        $stmt->execute([$activeStore['id']]);
        $row = $stmt->fetch();

        $draftJson = $row['draft_config'] ?? json_encode(self::defaultDraftConfig($activeStore['name']), JSON_THROW_ON_ERROR);
        $nextVersion = ((int) ($row['published_version'] ?? 0)) + 1;
        $now = gmdate('Y-m-d H:i:s');
        $releaseId = Uuid::v4();

        $pdo->beginTransaction();
        try {
            if ($row) {
                $pdo->prepare(
                    'UPDATE storefront_configs SET published_config = ?, published_version = ?, updated_at = ? WHERE store_id = ?'
                )->execute([$draftJson, $nextVersion, $now, $activeStore['id']]);
            } else {
                $pdo->prepare(
                    'INSERT INTO storefront_configs (store_id, draft_config, published_config, published_version, social_links, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$activeStore['id'], $draftJson, $draftJson, $nextVersion, json_encode(new \stdClass()), $now]);
            }

            $pdo->prepare(
                'INSERT INTO storefront_releases (id, store_id, version, config_snapshot, published_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$releaseId, $activeStore['id'], $nextVersion, $draftJson, $user['id'], $now]);

            $onboarding = json_decode((string) ($activeStore['onboarding_steps'] ?? '{}'), true) ?: [];
            $onboarding['storefront_customized'] = true;
            $onboarding['storefront_published'] = true;
            $pdo->prepare('UPDATE stores SET onboarding_steps = ?, updated_at = ? WHERE id = ?')
                ->execute([json_encode($onboarding, JSON_THROW_ON_ERROR), $now, $activeStore['id']]);

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                Uuid::v4(),
                $activeStore['id'],
                $user['id'],
                'storefront.published',
                'storefront_release',
                $releaseId,
                json_encode(['version' => $nextVersion, 'cdn_purge_tag' => 'store:' . $activeStore['id']]),
                $request->ip(),
                $now,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            Response::error(500, 'PUBLISH_FAILED', 'Failed to publish storefront: ' . $e->getMessage());
        }

        Response::ok('Storefront published.', [
            'published_version' => $nextVersion,
            'release_id' => $releaseId,
            'cdn_purge_tag' => 'store:' . $activeStore['id'],
            'published_config' => json_decode($draftJson, true),
        ]);
    }

    public static function resolvePublic(PDO $pdo, array $store, array $config): never
    {
        $stmt = $pdo->prepare('SELECT * FROM storefront_configs WHERE store_id = ? LIMIT 1');
        $stmt->execute([$store['id']]);
        $row = $stmt->fetch();

        $publishedVersion = (int) ($row['published_version'] ?? 0);
        $themeConfig = null;
        if ($row && !empty($row['published_config'])) {
            $themeConfig = json_decode((string) $row['published_config'], true);
        } elseif ($row && !empty($row['draft_config'])) {
            $themeConfig = json_decode((string) $row['draft_config'], true);
        } else {
            $themeConfig = self::defaultDraftConfig($store['name']);
        }

        $catStmt = $pdo->prepare(
            'SELECT id, name, slug, image_url, sort_order FROM categories WHERE store_id = ? ORDER BY sort_order ASC, name ASC'
        );
        $catStmt->execute([$store['id']]);
        $categories = $catStmt->fetchAll();

        $entitlements = EntitlementService::resolve($pdo, $store);

        Response::ok('Storefront resolved.', [
            'store' => [
                'id' => $store['id'],
                'slug' => $store['slug'],
                'name' => $store['name'],
                'currency_code' => $store['currency_code'],
                'subdomain_url' => 'https://' . $store['slug'] . '.' . ($config['base_domain'] ?? 'tradeflow.app'),
            ],
            'is_published' => $publishedVersion > 0,
            'published_version' => $publishedVersion,
            'config' => $themeConfig,
            'about_page_html' => $row['about_page_html'] ?? null,
            'social_links' => ($row && !empty($row['social_links'])) ? (json_decode((string) $row['social_links'], true) ?: new \stdClass()) : new \stdClass(),
            'categories' => $categories,
            'capabilities' => [
                'manual_bank_transfer' => (bool) ($entitlements['features']['manual_bank_transfer'] ?? false),
                'shoppable_gallery' => (bool) ($entitlements['features']['shoppable_gallery'] ?? false),
            ],
        ]);
    }

    public static function publicCatalog(Request $request, PDO $pdo, array $store): never
    {
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(50, max(1, (int) $request->query('limit', 20)));
        $offset = ($page - 1) * $limit;
        $categorySlug = trim((string) $request->query('category', ''));
        $search = trim((string) $request->query('search', ''));
        $type = trim((string) $request->query('type', ''));

        $where = ['p.store_id = ?', 'p.status = ?'];
        $params = [$store['id'], 'active'];

        if ($categorySlug !== '') {
            $where[] = 'c.slug = ?';
            $params[] = $categorySlug;
        }
        if ($type === 'physical' || $type === 'digital') {
            $where[] = 'p.product_type = ?';
            $params[] = $type;
        }
        if ($search !== '') {
            $where[] = '(p.name LIKE ? OR p.slug LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM products p LEFT JOIN categories c ON c.id = p.category_id AND c.store_id = p.store_id WHERE $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $sql = "SELECT p.*, c.name AS category_name, c.slug AS category_slug
                FROM products p
                LEFT JOIN categories c ON c.id = p.category_id AND c.store_id = p.store_id
                WHERE $whereSql
                ORDER BY p.created_at DESC
                LIMIT $limit OFFSET $offset";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $products = $stmt->fetchAll();

        $formatted = ProductController::hydrateProducts($pdo, $store['id'], $products, true);

        Response::ok('Public catalog fetched.', $formatted, [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ]);
    }

    private static function deepMerge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = self::deepMerge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
