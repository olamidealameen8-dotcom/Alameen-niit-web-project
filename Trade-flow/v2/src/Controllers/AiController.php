<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Services\EntitlementService;

final class AiController
{
    private const DAILY_LIMITS = [
        'free' => 15,
        'pro' => 100,
        'elite' => 500,
    ];

    public static function magicTheme(Request $request, PDO $pdo, array $config, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        EntitlementService::requireFeature($entitlements, 'ai_magic_setup');
        $quota = self::consumeAiQuota($pdo, $activeStore);

        $brandName = trim((string) $request->input('brand_name', $activeStore['name']));
        $industry = trim((string) $request->input('industry', 'Fashion & Lifestyle'));
        $vibe = strtolower(trim((string) $request->input('vibe', 'modern')));
        $primaryColor = trim((string) $request->input('primary_color', ''));

        $generated = self::tryLlmJson(
            "Generate a JSON theme object for Nigerian e-commerce store '$brandName' in industry '$industry' with vibe '$vibe'. Required top-level keys: preset (string), palette (object with hex strings: primary, secondary, accent, background, surface, text), fonts (object: heading, body), hero (object: headline, subheadline, cta_label).",
            $config
        );

        if (!is_array($generated) || !isset($generated['palette']['primary'], $generated['hero']['headline'])) {
            $paletteMap = [
                'luxury' => ['primary' => '#1C1917', 'secondary' => '#78350F', 'accent' => '#D97706', 'background' => '#FFFBEB', 'surface' => '#FEF3C7', 'text' => '#1C1917'],
                'vibrant' => ['primary' => '#7C3AED', 'secondary' => '#1E1B4B', 'accent' => '#EC4899', 'background' => '#FFFFFF', 'surface' => '#F5F3FF', 'text' => '#111827'],
                'modern' => ['primary' => '#0F766E', 'secondary' => '#111827', 'accent' => '#F59E0B', 'background' => '#FFFFFF', 'surface' => '#F9FAFB', 'text' => '#111827'],
            ];
            $palette = $paletteMap[$vibe] ?? $paletteMap['modern'];
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) {
                $palette['primary'] = strtoupper($primaryColor);
            }
            $generated = [
                'preset' => $vibe === 'luxury' ? 'abuja-atelier' : ($vibe === 'vibrant' ? 'yaba-pop' : 'modern-lagos'),
                'palette' => $palette,
                'fonts' => [
                    'heading' => $vibe === 'luxury' ? 'Playfair Display' : 'Plus Jakarta Sans',
                    'body' => 'Inter',
                ],
                'hero' => [
                    'headline' => "$brandName — Curated $industry",
                    'subheadline' => "Shop authentic $industry essentials with fast nationwide delivery & instant checkout.",
                    'cta_label' => 'Explore Collection',
                ],
            ];
        }

        // Write ONLY to draft_config (never modifies published_config)
        $sfStmt = $pdo->prepare('SELECT draft_config FROM storefront_configs WHERE store_id = ? LIMIT 1');
        $sfStmt->execute([$activeStore['id']]);
        $existingDraft = json_decode((string) ($sfStmt->fetchColumn() ?: '{}'), true) ?: StorefrontController::defaultDraftConfig($activeStore['name']);

        $mergedDraft = array_replace_recursive($existingDraft, $generated);
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('UPDATE storefront_configs SET draft_config = ?, updated_at = ? WHERE store_id = ?')
            ->execute([json_encode($mergedDraft, JSON_THROW_ON_ERROR), $now, $activeStore['id']]);

        Response::ok('AI Magic Theme applied to draft_config.', [
            'draft_config' => $mergedDraft,
            'written_to' => 'draft_config',
            'ai_quota' => $quota,
        ]);
    }

    public static function writeProduct(Request $request, PDO $pdo, array $config, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        EntitlementService::requireFeature($entitlements, 'ai_magic_setup');
        $quota = self::consumeAiQuota($pdo, $activeStore);

        $name = trim((string) $request->input('name', ''));
        if ($name === '') {
            Response::error(422, 'VALIDATION_ERROR', 'Product name is required.');
        }

        $category = trim((string) $request->input('category', 'General'));
        $productType = strtolower(trim((string) $request->input('product_type', 'physical')));
        $features = $request->input('key_features', []);
        $featuresText = is_array($features) ? implode(', ', $features) : (string) $features;

        $generated = self::tryLlmJson(
            "Write Nigerian e-commerce product copy JSON for '$name' ($productType, category '$category', features: '$featuresText'). Required keys: description_html (string), seo_json ({title, description, keywords: string[]}), suggested_tags (string[]).",
            $config
        );

        if (!is_array($generated) || empty($generated['description_html']) || empty($generated['seo_json'])) {
            $bulletHtml = '';
            if (is_array($features) && !empty($features)) {
                $lis = array_map(static fn($f): string => '<li>' . htmlspecialchars((string) $f, ENT_QUOTES, 'UTF-8') . '</li>', $features);
                $bulletHtml = '<ul>' . implode('', $lis) . '</ul>';
            }
            $deliveryLine = $productType === 'digital'
                ? 'Instant digital download link delivered right after verified payment.'
                : 'Available for nationwide shipping across Nigeria and quick store pickup.';

            $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
            $generated = [
                'description_html' => "<p><strong>$safeName</strong> — crafted for everyday quality and standout style in $category.</p>$bulletHtml<p>$deliveryLine</p>",
                'seo_json' => [
                    'title' => "$name | {$activeStore['name']}",
                    'description' => "Order $name from {$activeStore['name']}. $deliveryLine",
                    'keywords' => array_values(array_filter([strtolower($name), strtolower($category), 'nigeria', 'tradeflow'])),
                ],
                'suggested_tags' => array_values(array_filter([strtolower($category), $productType, 'bestseller'])),
            ];
        }

        Response::ok('AI product copy generated.', array_merge($generated, [
            'ai_quota' => $quota,
        ]));
    }

    public static function refreshInsights(Request $request, PDO $pdo, array $config, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        EntitlementService::requireFeature($entitlements, 'ai_store_manager');

        $force = (string) $request->query('force', '0') === '1';
        $now = gmdate('Y-m-d H:i:s');

        if (!$force) {
            $cacheStmt = $pdo->prepare('SELECT insights_json, generated_at, expires_at FROM ai_insights_cache WHERE store_id = ? LIMIT 1');
            $cacheStmt->execute([$activeStore['id']]);
            $cached = $cacheStmt->fetch();
            if ($cached && $cached['expires_at'] > $now) {
                Response::ok('AI store insights loaded from 24h cache.', [
                    'cached' => true,
                    'generated_at' => $cached['generated_at'],
                    'expires_at' => $cached['expires_at'],
                    'insights' => json_decode((string) $cached['insights_json'], true) ?: [],
                ]);
            }
        }

        $quota = self::consumeAiQuota($pdo, $activeStore);

        // Gather live store signals
        $lowStmt = $pdo->prepare('SELECT COUNT(*) FROM product_variants WHERE store_id = ? AND (stock_qty - reserved_qty) <= 5');
        $lowStmt->execute([$activeStore['id']]);
        $lowStockCount = (int) ($lowStmt->fetchColumn() ?: 0);

        $pendStmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE store_id = ? AND status = 'proof_submitted'");
        $pendStmt->execute([$activeStore['id']]);
        $pendingProofs = (int) ($pendStmt->fetchColumn() ?: 0);

        $vipStmt = $pdo->prepare('SELECT COUNT(*) FROM customers WHERE store_id = ? AND total_spent_minor >= ' . CustomerController::VIP_THRESHOLD_MINOR);
        $vipStmt->execute([$activeStore['id']]);
        $vipCount = (int) ($vipStmt->fetchColumn() ?: 0);

        $cards = [
            [
                'id' => 'low-stock-alert',
                'severity' => $lowStockCount > 0 ? 'warning' : 'info',
                'title' => $lowStockCount > 0 ? "$lowStockCount SKU(s) running low on stock" : 'Inventory levels look healthy',
                'summary' => $lowStockCount > 0
                    ? 'Restock low-inventory variants before running promo campaigns to prevent checkout stockouts.'
                    : 'All active variants have >5 units available.',
                'action_label' => 'Review Inventory',
                'action_route' => '/dashboard/products',
            ],
            [
                'id' => 'pending-proofs',
                'severity' => $pendingProofs > 0 ? 'action_required' : 'info',
                'title' => $pendingProofs > 0 ? "$pendingProofs manual transfer receipt(s) awaiting review" : 'No pending transfer proofs',
                'summary' => $pendingProofs > 0
                    ? 'Approve verified receipts promptly so pending ledger balances settle faster.'
                    : 'All manual transfer orders are up to date.',
                'action_label' => 'Review Orders',
                'action_route' => '/dashboard/orders?status=proof_submitted',
            ],
            [
                'id' => 'vip-retention',
                'severity' => 'opportunity',
                'title' => $vipCount > 0 ? "Engage your $vipCount VIP customer(s)" : 'Launch a VIP promo voucher',
                'summary' => $vipCount > 0
                    ? 'Send an exclusive discount campaign to VIP customers (₦100k+ spend) to drive repeat orders.'
                    : 'Create a 10% launch voucher to convert first-time buyers into repeat customers.',
                'action_label' => $vipCount > 0 ? 'Create Campaign' : 'Create Discount',
                'action_route' => $vipCount > 0 ? '/dashboard/campaigns' : '/dashboard/discounts',
            ],
        ];

        $expiresAt = gmdate('Y-m-d H:i:s', strtotime('+24 hours'));
        $cardsJson = json_encode($cards, JSON_THROW_ON_ERROR);

        $existsStmt = $pdo->prepare('SELECT store_id FROM ai_insights_cache WHERE store_id = ? LIMIT 1');
        $existsStmt->execute([$activeStore['id']]);
        if ($existsStmt->fetch()) {
            $pdo->prepare('UPDATE ai_insights_cache SET insights_json = ?, generated_at = ?, expires_at = ? WHERE store_id = ?')
                ->execute([$cardsJson, $now, $expiresAt, $activeStore['id']]);
        } else {
            $pdo->prepare('INSERT INTO ai_insights_cache (store_id, insights_json, generated_at, expires_at) VALUES (?, ?, ?, ?)')
                ->execute([$activeStore['id'], $cardsJson, $now, $expiresAt]);
        }

        Response::ok('AI store insights refreshed.', [
            'cached' => false,
            'generated_at' => $now,
            'expires_at' => $expiresAt,
            'insights' => $cards,
            'ai_quota' => $quota,
        ]);
    }

    private static function consumeAiQuota(PDO $pdo, array $activeStore): array
    {
        $wallet = CampaignController::getOrCreateWallet($pdo, $activeStore['id']);
        $today = gmdate('Y-m-d');
        $callsToday = ($wallet['ai_last_reset_date'] === $today) ? (int) $wallet['ai_calls_today'] : 0;

        $tier = strtolower((string) ($activeStore['plan_tier'] ?? 'free'));
        $limit = self::DAILY_LIMITS[$tier] ?? 15;

        if ($callsToday >= $limit) {
            Response::error(429, 'AI_RATE_LIMIT_EXCEEDED', "Daily AI limit ($limit calls/day on $tier plan) reached.");
        }

        $newCalls = $callsToday + 1;
        $pdo->prepare('UPDATE store_credit_wallets SET ai_calls_today = ?, ai_last_reset_date = ?, updated_at = ? WHERE store_id = ?')
            ->execute([$newCalls, $today, gmdate('Y-m-d H:i:s'), $activeStore['id']]);

        return [
            'used_today' => $newCalls,
            'daily_limit' => $limit,
            'remaining_today' => max(0, $limit - $newCalls),
        ];
    }

    private static function tryLlmJson(string $prompt, array $config): ?array
    {
        $apiKey = (string) ($config['integrations']['llm_api_key'] ?? '');
        if ($apiKey === '') {
            return null;
        }

        $endpoint = (string) ($config['integrations']['llm_endpoint'] ?? 'https://api.openai.com/v1/chat/completions');
        $model = (string) ($config['integrations']['llm_model'] ?? 'gpt-4o-mini');

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $model,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => 'Return valid JSON only matching the requested schema.'],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.5,
            ]),
        ]);

        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $code >= 400) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $content = $decoded['choices'][0]['message']['content'] ?? '';
        $parsed = json_decode((string) $content, true);
        return is_array($parsed) ? $parsed : null;
    }
}
