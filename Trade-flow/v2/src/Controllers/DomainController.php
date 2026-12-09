<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;
use TradeFlow\Services\EntitlementService;

final class DomainController
{
    public static function index(PDO $pdo, array $activeStore, array $config): never
    {
        $stmt = $pdo->prepare(
            'SELECT id, domain, is_primary, verify_token, ssl_status, created_at, updated_at
             FROM store_domains WHERE store_id = ? ORDER BY is_primary DESC, created_at DESC'
        );
        $stmt->execute([$activeStore['id']]);
        $domains = $stmt->fetchAll();

        foreach ($domains as &$d) {
            $d['is_primary'] = (bool) $d['is_primary'];
        }
        unset($d);

        Response::ok('Custom domains fetched.', [
            'subdomain' => $activeStore['slug'] . '.' . ($config['base_domain'] ?? 'tradeflow.app'),
            'cname_target' => 'shops.' . ($config['base_domain'] ?? 'tradeflow.app'),
            'domains' => $domains,
        ]);
    }

    public static function create(Request $request, PDO $pdo, array $config, array $user, array $activeStore): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        EntitlementService::requireFeature($entitlements, 'custom_domain');

        $domain = strtolower(trim((string) $request->input('domain', '')));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = rtrim(explode('/', $domain)[0], '.');

        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $domain)) {
            Response::error(422, 'INVALID_DOMAIN', 'Provide a valid domain name (e.g., shop.mybrand.com).');
        }

        $baseDomain = strtolower((string) ($config['base_domain'] ?? 'tradeflow.app'));
        if ($domain === $baseDomain || str_ends_with($domain, '.' . $baseDomain)) {
            Response::error(422, 'RESERVED_DOMAIN', "Cannot add a *.$baseDomain subdomain as a custom domain.");
        }

        $dup = $pdo->prepare('SELECT id FROM store_domains WHERE domain = ? LIMIT 1');
        $dup->execute([$domain]);
        if ($dup->fetch()) {
            Response::error(409, 'DOMAIN_ALREADY_EXISTS', 'This domain is already connected to a store.');
        }

        $id = Uuid::v4();
        $verifyToken = 'tf-verify-' . bin2hex(random_bytes(8));
        $now = gmdate('Y-m-d H:i:s');
        $isPrimary = !empty($request->input('is_primary')) ? 1 : 0;

        if ($isPrimary) {
            $pdo->prepare('UPDATE store_domains SET is_primary = 0 WHERE store_id = ?')->execute([$activeStore['id']]);
        }

        $pdo->prepare(
            'INSERT INTO store_domains (id, store_id, domain, is_primary, verify_token, ssl_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $activeStore['id'], $domain, $isPrimary, $verifyToken, 'pending', $now, $now]);

        $pdo->prepare(
            'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'domain.added', 'store_domain', $id, json_encode(['domain' => $domain]), $request->ip(), $now]);

        Response::created('Custom domain added. Configure DNS records and verify.', [
            'id' => $id,
            'domain' => $domain,
            'is_primary' => (bool) $isPrimary,
            'ssl_status' => 'pending',
            'verify_token' => $verifyToken,
            'dns_records' => [
                ['type' => 'CNAME', 'host' => $domain, 'value' => 'shops.' . $baseDomain],
                ['type' => 'TXT', 'host' => '_tradeflow-verify.' . $domain, 'value' => $verifyToken],
            ],
        ]);
    }

    public static function verify(Request $request, PDO $pdo, array $config, array $user, array $activeStore, string $domainId): never
    {
        $entitlements = EntitlementService::resolve($pdo, $activeStore);
        EntitlementService::requireFeature($entitlements, 'custom_domain');

        $stmt = $pdo->prepare('SELECT * FROM store_domains WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$domainId, $activeStore['id']]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error(404, 'DOMAIN_NOT_FOUND', 'Custom domain not found.');
        }

        $domain = (string) $row['domain'];
        $expectedCname = 'shops.' . strtolower((string) ($config['base_domain'] ?? 'tradeflow.app'));
        $expectedTxt = (string) $row['verify_token'];

        $verified = false;
        if (!empty($config['integrations']['allow_dns_mock'])) {
            $verified = true;
        } else {
            $cnameRecords = @dns_get_record($domain, DNS_CNAME) ?: [];
            $txtRecords = @dns_get_record('_tradeflow-verify.' . $domain, DNS_TXT) ?: [];

            $cnameOk = false;
            foreach ($cnameRecords as $rec) {
                if (strtolower(rtrim((string) ($rec['target'] ?? ''), '.')) === $expectedCname) {
                    $cnameOk = true;
                    break;
                }
            }
            $txtOk = false;
            foreach ($txtRecords as $rec) {
                if (trim((string) ($rec['txt'] ?? '')) === $expectedTxt) {
                    $txtOk = true;
                    break;
                }
            }
            $verified = $cnameOk && $txtOk;
        }

        if (!$verified) {
            Response::error(422, 'DNS_VERIFICATION_PENDING', 'DNS records have not propagated yet.', [
                'expected_cname' => ['host' => $domain, 'target' => $expectedCname],
                'expected_txt' => ['host' => '_tradeflow-verify.' . $domain, 'value' => $expectedTxt],
            ]);
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('UPDATE store_domains SET ssl_status = ?, updated_at = ? WHERE id = ? AND store_id = ?')
            ->execute(['active', $now, $domainId, $activeStore['id']]);

        $pdo->prepare(
            'INSERT INTO audit_logs (id, store_id, actor_user_id, action, target_type, target_id, metadata_json, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([Uuid::v4(), $activeStore['id'], $user['id'], 'domain.verified', 'store_domain', $domainId, json_encode(['domain' => $domain]), $request->ip(), $now]);

        Response::ok('Domain DNS verified and SSL provisioned.', [
            'id' => $domainId,
            'domain' => $domain,
            'ssl_status' => 'active',
        ]);
    }

    public static function delete(PDO $pdo, array $activeStore, string $domainId): never
    {
        $stmt = $pdo->prepare('DELETE FROM store_domains WHERE id = ? AND store_id = ?');
        $stmt->execute([$domainId, $activeStore['id']]);
        if ($stmt->rowCount() === 0) {
            Response::error(404, 'DOMAIN_NOT_FOUND', 'Custom domain not found.');
        }
        Response::ok('Custom domain removed.', ['id' => $domainId]);
    }
}
