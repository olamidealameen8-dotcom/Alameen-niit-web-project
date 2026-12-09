<?php
declare(strict_types=1);

namespace TradeFlow\Controllers;

use PDO;
use TradeFlow\Core\Request;
use TradeFlow\Core\Response;
use TradeFlow\Core\Uuid;

final class DiscountController
{
    public static function index(PDO $pdo, array $activeStore): never
    {
        $stmt = $pdo->prepare('SELECT * FROM discounts WHERE store_id = ? ORDER BY created_at DESC');
        $stmt->execute([$activeStore['id']]);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['value'] = (int) $r['value'];
            $r['min_spend_minor'] = (int) $r['min_spend_minor'];
            $r['max_uses'] = $r['max_uses'] !== null ? (int) $r['max_uses'] : null;
            $r['uses_count'] = (int) $r['uses_count'];
            $r['is_active'] = (bool) $r['is_active'];
            $r['scope_json'] = $r['scope_json'] ? json_decode((string) $r['scope_json'], true) : null;
        }
        unset($r);

        Response::ok('Discounts fetched.', $rows);
    }

    public static function create(Request $request, PDO $pdo, array $activeStore): never
    {
        $mode = strtolower(trim((string) $request->input('mode', 'voucher')));
        $type = strtolower(trim((string) $request->input('type', 'percent')));
        $title = trim((string) $request->input('title', ''));
        $code = $mode === 'voucher' ? strtoupper(trim((string) $request->input('code', ''))) : null;
        $valueRaw = $request->input('value', 0);
        $minSpendRaw = $request->input('min_spend_minor', 0);

        if (!in_array($mode, ['voucher', 'automatic'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'mode must be "voucher" or "automatic".');
        }
        if (!in_array($type, ['percent', 'fixed', 'free_shipping'], true)) {
            Response::error(422, 'VALIDATION_ERROR', 'type must be "percent", "fixed", or "free_shipping".');
        }
        if ($mode === 'voucher' && $code === '') {
            Response::error(422, 'VALIDATION_ERROR', 'code is required for voucher discounts.');
        }
        if ($title === '') {
            $title = $code ? "Promo $code" : 'Automatic Discount';
        }
        if (is_float($valueRaw) || is_float($minSpendRaw) || !is_numeric($valueRaw) || !is_numeric($minSpendRaw)) {
            Response::error(422, 'INVALID_MONEY_TYPE', 'value and min_spend_minor must be integers.');
        }

        $value = max(0, (int) $valueRaw);
        if ($type === 'percent' && ($value < 1 || $value > 100)) {
            Response::error(422, 'VALIDATION_ERROR', 'Percent discount value must be between 1 and 100.');
        }

        if ($code !== null) {
            $chk = $pdo->prepare('SELECT id FROM discounts WHERE store_id = ? AND code = ? LIMIT 1');
            $chk->execute([$activeStore['id'], $code]);
            if ($chk->fetch()) {
                Response::error(409, 'DISCOUNT_CODE_EXISTS', 'That discount code already exists in your store.');
            }
        }

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $minSpend = max(0, (int) $minSpendRaw);
        $maxUses = $request->input('max_uses') !== null ? max(1, (int) $request->input('max_uses')) : null;
        $scope = $request->input('scope_json');
        $startsAt = $request->input('starts_at') ?: null;
        $endsAt = $request->input('ends_at') ?: null;

        $pdo->prepare(
            'INSERT INTO discounts (id, store_id, mode, code, title, type, value, min_spend_minor, max_uses, uses_count, scope_json, starts_at, ends_at, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 1, ?, ?)'
        )->execute([
            $id,
            $activeStore['id'],
            $mode,
            $code,
            $title,
            $type,
            $value,
            $minSpend,
            $maxUses,
            $scope !== null ? json_encode($scope, JSON_THROW_ON_ERROR) : null,
            $startsAt,
            $endsAt,
            $now,
            $now,
        ]);

        Response::created('Discount created.', [
            'id' => $id,
            'mode' => $mode,
            'code' => $code,
            'title' => $title,
            'type' => $type,
            'value' => $value,
            'min_spend_minor' => $minSpend,
            'max_uses' => $maxUses,
            'is_active' => true,
        ]);
    }

    public static function update(Request $request, PDO $pdo, array $activeStore, string $discountId): never
    {
        $stmt = $pdo->prepare('SELECT * FROM discounts WHERE id = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$discountId, $activeStore['id']]);
        $disc = $stmt->fetch();
        if (!$disc) {
            Response::error(404, 'DISCOUNT_NOT_FOUND', 'Discount not found.');
        }

        $isActive = $request->input('is_active') !== null ? ($request->input('is_active') ? 1 : 0) : (int) $disc['is_active'];
        $title = trim((string) $request->input('title', $disc['title']));
        $maxUses = $request->input('max_uses') !== null ? (int) $request->input('max_uses') : $disc['max_uses'];

        $pdo->prepare('UPDATE discounts SET title = ?, is_active = ?, max_uses = ?, updated_at = ? WHERE id = ? AND store_id = ?')
            ->execute([$title, $isActive, $maxUses, gmdate('Y-m-d H:i:s'), $discountId, $activeStore['id']]);

        Response::ok('Discount updated.', [
            'id' => $discountId,
            'title' => $title,
            'is_active' => (bool) $isActive,
            'max_uses' => $maxUses !== null ? (int) $maxUses : null,
        ]);
    }

    public static function delete(PDO $pdo, array $activeStore, string $discountId): never
    {
        $stmt = $pdo->prepare('DELETE FROM discounts WHERE id = ? AND store_id = ?');
        $stmt->execute([$discountId, $activeStore['id']]);
        if ($stmt->rowCount() === 0) {
            Response::error(404, 'DISCOUNT_NOT_FOUND', 'Discount not found.');
        }
        Response::ok('Discount deleted.', ['id' => $discountId]);
    }
}
