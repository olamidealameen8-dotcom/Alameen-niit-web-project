<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

final class ShippingZoneController
{
    public static function index(PDO $pdo, array $store, bool $activeOnly = false): never
    {
        $sql = 'SELECT id, store_id, name, region_code, rate_minor, is_pickup, pickup_instructions, is_active, created_at, updated_at
                FROM shipping_zones
                WHERE store_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . '
                ORDER BY is_pickup ASC, rate_minor ASC, name ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$store['id']]);
        $zones = $stmt->fetchAll();

        foreach ($zones as &$z) {
            $z['rate_minor'] = (int) $z['rate_minor'];
            $z['is_pickup'] = (bool) $z['is_pickup'];
            $z['is_active'] = (bool) $z['is_active'];
        }
        unset($z);

        Response::ok('Shipping zones fetched.', $zones);
    }

    public static function create(Request $request, PDO $pdo, array $activeStore): never
    {
        $name = trim((string) $request->input('name', ''));
        $regionCode = strtoupper(trim((string) $request->input('region_code', 'NG-ALL')));
        $rateRaw = $request->input('rate_minor', 0);

        if ($name === '') {
            Response::error(422, 'VALIDATION_ERROR', 'Shipping zone name is required.');
        }
        if (is_float($rateRaw) || (is_string($rateRaw) && str_contains($rateRaw, '.')) || !is_numeric($rateRaw) || (int) $rateRaw < 0) {
            Response::error(422, 'INVALID_MONEY_TYPE', 'rate_minor must be a non-negative integer in kobo.');
        }

        $rateMinor = (int) $rateRaw;
        $isPickup = !empty($request->input('is_pickup')) ? 1 : 0;
        $pickupInstructions = $request->input('pickup_instructions');
        $isActive = $request->input('is_active', true) ? 1 : 0;

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        $pdo->prepare(
            'INSERT INTO shipping_zones (id, store_id, name, region_code, rate_minor, is_pickup, pickup_instructions, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $activeStore['id'], $name, $regionCode, $rateMinor, $isPickup, $pickupInstructions ?: null, $isActive, $now, $now]);

        Response::created('Shipping zone created.', [
            'id' => $id,
            'store_id' => $activeStore['id'],
            'name' => $name,
            'region_code' => $regionCode,
            'rate_minor' => $rateMinor,
            'is_pickup' => (bool) $isPickup,
            'pickup_instructions' => $pickupInstructions ?: null,
            'is_active' => (bool) $isActive,
        ]);
    }

    public static function update(Request $request, PDO $pdo, array $activeStore, string $zoneId): never
    {
        $stmt = $pdo->prepare('SELECT * FROM shipping_zones WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$zoneId, $activeStore['id']]);
        $zone = $stmt->fetch();
        if (!$zone) {
            Response::error(404, 'SHIPPING_ZONE_NOT_FOUND', 'Shipping zone not found.');
        }

        $rateRaw = $request->input('rate_minor', $zone['rate_minor']);
        if (is_float($rateRaw) || (is_string($rateRaw) && str_contains($rateRaw, '.')) || !is_numeric($rateRaw) || (int) $rateRaw < 0) {
            Response::error(422, 'INVALID_MONEY_TYPE', 'rate_minor must be a non-negative integer in kobo.');
        }

        $name = trim((string) $request->input('name', $zone['name']));
        $regionCode = strtoupper(trim((string) $request->input('region_code', $zone['region_code'])));
        $rateMinor = (int) $rateRaw;
        $isPickup = $request->input('is_pickup') !== null ? ($request->input('is_pickup') ? 1 : 0) : (int) $zone['is_pickup'];
        $pickupInstructions = $request->input('pickup_instructions', $zone['pickup_instructions']);
        $isActive = $request->input('is_active') !== null ? ($request->input('is_active') ? 1 : 0) : (int) $zone['is_active'];

        $pdo->prepare(
            'UPDATE shipping_zones SET name = ?, region_code = ?, rate_minor = ?, is_pickup = ?, pickup_instructions = ?, is_active = ?, updated_at = ?
             WHERE id = ? AND store_id = ?'
        )->execute([$name, $regionCode, $rateMinor, $isPickup, $pickupInstructions, $isActive, gmdate('Y-m-d H:i:s'), $zoneId, $activeStore['id']]);

        Response::ok('Shipping zone updated.', [
            'id' => $zoneId,
            'name' => $name,
            'region_code' => $regionCode,
            'rate_minor' => $rateMinor,
            'is_pickup' => (bool) $isPickup,
            'pickup_instructions' => $pickupInstructions,
            'is_active' => (bool) $isActive,
        ]);
    }

    public static function delete(PDO $pdo, array $activeStore, string $zoneId): never
    {
        $stmt = $pdo->prepare('DELETE FROM shipping_zones WHERE id = ? AND store_id = ?');
        $stmt->execute([$zoneId, $activeStore['id']]);
        if ($stmt->rowCount() === 0) {
            Response::error(404, 'SHIPPING_ZONE_NOT_FOUND', 'Shipping zone not found.');
        }
        Response::ok('Shipping zone deleted.', ['id' => $zoneId]);
    }
}
