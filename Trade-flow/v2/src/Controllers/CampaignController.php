<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use Throwable;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\EntitlementService;

final class CampaignController
{
    public static function getOrCreateWallet(PDO $pdo, string $storeId): array
    {
        $stmt = $pdo->prepare('SELECT * FROM store_credit_wallets WHERE store_id = ? LIMIT 1');
        $stmt->execute([$storeId]);
        $row = $stmt->fetch();
        if ($row) {
            return $row;
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO store_credit_wallets (store_id, email_credits, ai_calls_today, updated_at) VALUES (?, 50, 0, ?)')
            ->execute([$storeId, $now]);

        return [
            'store_id' => $storeId,
            'email_credits' => 50,
            'ai_calls_today' => 0,
            'ai_last_reset_date' => null,
            'updated_at' => $now,
        ];
    }

    public static function index(PDO $pdo, array $activeStore): never
    {
        $wallet = self::getOrCreateWallet($pdo, $activeStore['id']);
        $stmt = $pdo->prepare('SELECT * FROM email_campaigns WHERE store_id = ? ORDER BY created_at DESC');
        $stmt->execute([$activeStore['id']]);
        $campaigns = $stmt->fetchAll();

        foreach ($campaigns as &$c) {
            $c['recipient_count'] = (int) $c['recipient_count'];
            $c['credits_cost'] = (int) $c['credits_cost'];
            $c['segment_rules'] = $c['segment_rules_json'] ? json_decode((string) $c['segment_rules_json'], true) : new \stdClass();
        }
        unset($c);

        Response::ok('Campaigns fetched.', [
            'email_credits' => (int) $wallet['email_credits'],
            'campaigns' => $campaigns,
        ]);
    }

    public static function estimateAudience(Request $request, PDO $pdo, array $activeStore): never
    {
        $rules = $request->input('segment_rules', []);
        if (!is_array($rules)) {
            $rules = [];
        }

        $recipients = self::querySegment($pdo, $activeStore['id'], $rules);
        $count = count($recipients);
        $wallet = self::getOrCreateWallet($pdo, $activeStore['id']);
        $availableCredits = (int) $wallet['email_credits'];

        Response::ok('Audience estimated.', [
            'recipient_count' => $count,
            'credits_cost' => $count,
            'available_credits' => $availableCredits,
            'sufficient_credits' => $availableCredits >= $count,
        ]);
    }

    public static function create(Request $request, PDO $pdo, array $config, array $user, array $activeStore): never
    {
        $title = trim((string) $request->input('title', ''));
        $subject = trim((string) $request->input('subject', ''));
        $bodyHtml = trim((string) $request->input('body_html', ''));
        $rules = $request->input('segment_rules', []);
        if (!is_array($rules)) {
            $rules = [];
        }

        if ($title === '' || $subject === '' || $bodyHtml === '') {
            Response::error(422, 'VALIDATION_ERROR', 'title, subject, and body_html are required.');
        }

        $recipients = self::querySegment($pdo, $activeStore['id'], $rules);
        $count = count($recipients);
        $creditsCost = $count;

        $wallet = self::getOrCreateWallet($pdo, $activeStore['id']);
        $available = (int) $wallet['email_credits'];
        if ($available < $creditsCost) {
            Response::error(
                409,
                'INSUFFICIENT_EMAIL_CREDITS',
                "Need $creditsCost email credits but only $available remaining.",
                ['required_credits' => $creditsCost, 'available_credits' => $available]
            );
        }

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            if ($creditsCost > 0) {
                $pdo->prepare('UPDATE store_credit_wallets SET email_credits = email_credits - ?, updated_at = ? WHERE store_id = ?')
                    ->execute([$creditsCost, $now, $activeStore['id']]);
            }

            // Dispatch via Resend if configured (best-effort batch)
            if (!empty($config['integrations']['resend_api_key']) && $count > 0) {
                foreach ($recipients as $r) {
                    self::sendResendEmail((string) $r['email'], $subject, $bodyHtml, $config);
                }
            }

            $pdo->prepare(
                'INSERT INTO email_campaigns (id, store_id, title, subject, body_html, segment_rules_json, recipient_count, credits_cost, status, sent_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $id,
                $activeStore['id'],
                $title,
                $subject,
                $bodyHtml,
                json_encode($rules, JSON_THROW_ON_ERROR),
                $count,
                $creditsCost,
                'sent',
                $now,
                $now,
                $now,
            ]);

            $pdo->prepare(
                'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'campaign.sent', 'email_campaign', $id, json_encode(['recipients' => $count, 'credits_cost' => $creditsCost]), $request->ip(), $now]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error(500, 'CAMPAIGN_SEND_FAILED', 'Failed to send campaign: ' . $e->getMessage());
        }

        Response::created('Email campaign sent.', [
            'id' => $id,
            'title' => $title,
            'subject' => $subject,
            'recipient_count' => $count,
            'credits_cost' => $creditsCost,
            'remaining_credits' => $available - $creditsCost,
            'status' => 'sent',
        ]);
    }

    public static function runAbandonedCartWorker(PDO $pdo, array $config, int $minAgeSeconds = 3600): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - $minAgeSeconds);
        $stage = $minAgeSeconds >= 86400 ? '24h' : '1h';

        $stmt = $pdo->prepare(
            "SELECT DISTINCT se.store_id, se.session_id, se.customer_email
             FROM store_events se
             WHERE se.event_type IN ('add_to_cart', 'checkout_started')
               AND se.customer_email IS NOT NULL
               AND se.created_at <= ?
               AND NOT EXISTS (
                   SELECT 1 FROM store_events paid
                   WHERE paid.store_id = se.store_id AND paid.session_id = se.session_id AND paid.event_type = 'order_paid'
               )
               AND NOT EXISTS (
                   SELECT 1 FROM abandoned_cart_notifications acn
                   WHERE acn.store_id = se.store_id AND acn.session_id = se.session_id AND acn.stage = ?
               )"
        );
        $stmt->execute([$cutoff, $stage]);
        $candidates = $stmt->fetchAll();

        $sent = 0;
        $storeCache = [];
        $now = gmdate('Y-m-d H:i:s');

        foreach ($candidates as $c) {
            $storeId = (string) $c['store_id'];
            if (!isset($storeCache[$storeId])) {
                $sStmt = $pdo->prepare('SELECT * FROM stores WHERE id = ? LIMIT 1');
                $sStmt->execute([$storeId]);
                $store = $sStmt->fetch();
                if (!$store) {
                    $storeCache[$storeId] = false;
                } else {
                    $ent = EntitlementService::resolve($pdo, $store);
                    $storeCache[$storeId] = !empty($ent['features']['abandoned_cart_recovery']) ? $store : false;
                }
            }

            if (empty($storeCache[$storeId])) {
                continue;
            }

            $store = $storeCache[$storeId];
            $restoreToken = bin2hex(random_bytes(16));
            $pdo->prepare(
                'INSERT INTO abandoned_cart_notifications (id, store_id, session_id, customer_email, stage, restore_token, sent_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([Uuid::v4(), $storeId, $c['session_id'], $c['customer_email'], $stage, $restoreToken, $now]);

            if (!empty($config['integrations']['resend_api_key'])) {
                $restoreUrl = 'https://' . $store['slug'] . '.' . ($config['base_domain'] ?? 'tradeflow.app') . '/checkout?restore=' . $restoreToken;
                self::sendResendEmail(
                    (string) $c['customer_email'],
                    "You left items in your {$store['name']} cart",
                    "<p>Complete your order here: <a href=\"$restoreUrl\">Restore Cart</a></p>",
                    $config
                );
            }
            $sent++;
        }

        return $sent;
    }

    private static function querySegment(PDO $pdo, string $storeId, array $rules): array
    {
        $where = ['store_id = ?'];
        $params = [$storeId];

        $tier = strtolower(trim((string) ($rules['tier'] ?? 'all')));
        if ($tier === 'vip') {
            $where[] = 'total_spent_minor >= ' . CustomerController::VIP_THRESHOLD_MINOR;
        } elseif ($tier === 'regular') {
            $where[] = 'total_spent_minor > 0 AND total_spent_minor < ' . CustomerController::VIP_THRESHOLD_MINOR;
        } elseif ($tier === 'low') {
            $where[] = 'total_spent_minor = 0';
        }

        $freq = strtolower(trim((string) ($rules['freq'] ?? 'all')));
        if ($freq === 'repeat') {
            $where[] = 'orders_count >= 2';
        } elseif ($freq === 'one_time') {
            $where[] = 'orders_count = 1';
        }

        if (isset($rules['min_spent_minor']) && is_numeric($rules['min_spent_minor'])) {
            $where[] = 'total_spent_minor >= ' . max(0, (int) $rules['min_spent_minor']);
        }

        $sql = 'SELECT id, email, name FROM customers WHERE ' . implode(' AND ', $where);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private static function sendResendEmail(string $to, string $subject, string $html, array $config): void
    {
        $apiKey = (string) ($config['integrations']['resend_api_key'] ?? '');
        if ($apiKey === '') {
            return;
        }
        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'from' => $config['integrations']['resend_from'] ?? 'TradeFlow <noreply@tradeflow.app>',
                'to' => [$to],
                'subject' => $subject,
                'html' => $html,
            ]),
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}
