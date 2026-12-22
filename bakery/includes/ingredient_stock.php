<?php
/**
 * One writer for ingredient stock.
 *
 * Only a person's count, receipt, or "ran out" changes quantity_on_hand.
 * Baking never subtracts stock (decision 63B). Planned use is an estimate.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/ingredient_units.php';

function bakery_ingredient_stock_fields_ready(PDO $db): bool
{
    return function_exists('column_exists')
        && column_exists($db, 'ingredients', 'counted_at')
        && column_exists($db, 'ingredients', 'counted_by_user_id')
        && column_exists($db, 'ingredients', 'name_es')
        && column_exists($db, 'ingredients', 'item_kind');
}

function bakery_ingredient_stock_kind_ready(PDO $db): bool
{
    return function_exists('column_exists') && column_exists($db, 'ingredients', 'item_kind');
}

function bakery_ingredient_stock_qty_equal($left, $right): bool
{
    if ($left === null || $left === '') {
        return $right === null || $right === '';
    }
    if ($right === null || $right === '') {
        return false;
    }
    return abs((float)$left - (float)$right) < 0.0005;
}

function bakery_ingredient_stock_is_volume_unit(?string $unit): bool
{
    $token = strtolower(trim((string)$unit));
    $token = str_replace(['.', ' '], '', $token);
    return in_array($token, [
        'l', 'lt', 'ltr', 'liter', 'liters', 'litre', 'litres',
        'ml', 'milliliter', 'milliliters', 'millilitre', 'millilitres',
        'gal', 'gallon', 'gallons',
    ], true);
}

function bakery_ingredient_stock_display_name(array $row): string
{
    $english = trim((string)($row['name'] ?? ''));
    $spanish = trim((string)($row['name_es'] ?? ''));
    if (function_exists('bakery_locale') && bakery_locale() === 'es' && $spanish !== '') {
        return $spanish;
    }
    return $english !== '' ? $english : $spanish;
}

function bakery_ingredient_stock_item_kind(array $row): string
{
    $kind = strtolower(trim((string)($row['item_kind'] ?? 'ingredient')));
    return $kind === 'packaging' ? 'packaging' : 'ingredient';
}

function bakery_ingredient_stock_step(array $row): float
{
    $package = $row['package_size'] ?? null;
    if ($package !== null && $package !== '' && (float)$package > 0) {
        return (float)$package;
    }
    return 1.0;
}

function bakery_ingredient_stock_format_qty($value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    return rtrim(rtrim(number_format((float)$value, 3, '.', ''), '0'), '.');
}

/**
 * @return array<string, mixed>
 */
function bakery_ingredient_stock_load(PDO $db, int $ingredientId): array
{
    if ($ingredientId <= 0) {
        throw new InvalidArgumentException(bakery_t('ingredient_stock.error_item'));
    }
    $stmt = $db->prepare('SELECT * FROM ingredients WHERE id = ? LIMIT 1');
    $stmt->execute([$ingredientId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new InvalidArgumentException(bakery_t('ingredient_stock.error_item'));
    }
    return $row;
}

function bakery_ingredient_stock_user_name(PDO $db, int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    $stmt = $db->prepare('SELECT display_name FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $name = trim((string)$stmt->fetchColumn());
    return $name;
}

function bakery_ingredient_stock_counted_label(array $row): string
{
    $at = trim((string)($row['counted_at'] ?? ''));
    if ($at === '') {
        return '';
    }
    $moment = function_exists('bakery_locale_moment') ? bakery_locale_moment($at) : null;
    if (!$moment) {
        return '';
    }
    $days = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $day = $days[(int)$moment->format('N')] ?? $moment->format('D');
    $time = function_exists('bakery_locale_time') ? bakery_locale_time($moment) : $moment->format('g:i A');
    $who = trim((string)($row['counted_by_name'] ?? ''));
    if ($who === '') {
        return bakery_t('ingredient_stock.counted_when', ['day' => $day, 'time' => $time]);
    }
    return bakery_t('ingredient_stock.counted_when_who', ['day' => $day, 'time' => $time, 'name' => $who]);
}

function bakery_ingredient_stock_record_event(
    PDO $db,
    string $eventType,
    int $ingredientId,
    string $name,
    $oldQty,
    float $newQty,
    int $userId,
    array $extra = []
): void {
    if (!function_exists('bakery_record_operational_event')) {
        $timeline = __DIR__ . '/operational_timeline.php';
        if (is_readable($timeline)) {
            require_once $timeline;
        }
    }
    if (!function_exists('bakery_record_operational_event')) {
        return;
    }
    $oldLabel = ($oldQty === null || $oldQty === '') ? bakery_t('ingredient_stock.not_counted') : bakery_ingredient_stock_format_qty($oldQty);
    $newLabel = bakery_ingredient_stock_format_qty($newQty);
    $summary = bakery_t('ingredient_stock.event_summary', [
        'name' => $name,
        'old' => $oldLabel,
        'new' => $newLabel,
    ]);
    $metadata = array_merge([
        'ingredient_id' => $ingredientId,
        'old_qty' => ($oldQty === null || $oldQty === '') ? null : (float)$oldQty,
        'new_qty' => $newQty,
    ], $extra);
    bakery_record_operational_event($db, $eventType, $summary, [
        'actor_user_id' => $userId > 0 ? $userId : null,
        'operational_date' => date('Y-m-d'),
        'metadata' => $metadata,
    ]);
}

/**
 * @return array{ok:bool, changed:bool, quantity_on_hand:?float, counted_at:?string, row:array<string,mixed>}
 */
function bakery_ingredient_stock_count(PDO $db, int $ingredientId, float $qtyInBaseUnit, int $userId, array $extra = []): array
{
    if (!function_exists('bakery_ingredients_inventory_ready') || !bakery_ingredients_inventory_ready($db)) {
        throw new RuntimeException(bakery_t('ingredient_stock.error_not_ready'));
    }
    if ($qtyInBaseUnit < 0) {
        throw new InvalidArgumentException(bakery_t('ingredient_stock.error_qty'));
    }
    $qty = round($qtyInBaseUnit, 3);
    $row = bakery_ingredient_stock_load($db, $ingredientId);
    $old = $row['quantity_on_hand'];
    if (bakery_ingredient_stock_qty_equal($old, $qty) && $old !== null && $old !== '') {
        return [
            'ok' => true,
            'changed' => false,
            'quantity_on_hand' => (float)$old,
            'counted_at' => $row['counted_at'] ?? null,
            'row' => $row,
        ];
    }

    $fieldsReady = bakery_ingredient_stock_fields_ready($db);
    if ($fieldsReady) {
        $stmt = $db->prepare(
            'UPDATE ingredients
             SET quantity_on_hand = ?, counted_at = NOW(), counted_by_user_id = ?
             WHERE id = ?'
        );
        $stmt->execute([$qty, $userId > 0 ? $userId : null, $ingredientId]);
    } else {
        $stmt = $db->prepare('UPDATE ingredients SET quantity_on_hand = ? WHERE id = ?');
        $stmt->execute([$qty, $ingredientId]);
    }

    $eventType = defined('BAKERY_OP_INGREDIENT_STOCK_COUNT')
        ? BAKERY_OP_INGREDIENT_STOCK_COUNT
        : 'ingredient_stock_count';
    bakery_ingredient_stock_record_event(
        $db,
        $eventType,
        $ingredientId,
        (string)$row['name'],
        $old,
        $qty,
        $userId,
        $extra
    );

    $fresh = bakery_ingredient_stock_load($db, $ingredientId);
    return [
        'ok' => true,
        'changed' => true,
        'quantity_on_hand' => (float)$fresh['quantity_on_hand'],
        'counted_at' => $fresh['counted_at'] ?? null,
        'row' => $fresh,
    ];
}

/**
 * Empty box on the manager page: back to "not counted". Does not store NULL as 0.
 *
 * @return array{ok:bool, changed:bool, quantity_on_hand:null, counted_at:null, row:array<string,mixed>}
 */
function bakery_ingredient_stock_clear(PDO $db, int $ingredientId, int $userId): array
{
    if (!function_exists('bakery_ingredients_inventory_ready') || !bakery_ingredients_inventory_ready($db)) {
        throw new RuntimeException(bakery_t('ingredient_stock.error_not_ready'));
    }
    $row = bakery_ingredient_stock_load($db, $ingredientId);
    $old = $row['quantity_on_hand'];
    if ($old === null || $old === '') {
        return [
            'ok' => true,
            'changed' => false,
            'quantity_on_hand' => null,
            'counted_at' => null,
            'row' => $row,
        ];
    }
    $fieldsReady = bakery_ingredient_stock_fields_ready($db);
    if ($fieldsReady) {
        $stmt = $db->prepare(
            'UPDATE ingredients
             SET quantity_on_hand = NULL, counted_at = NULL, counted_by_user_id = NULL
             WHERE id = ?'
        );
        $stmt->execute([$ingredientId]);
    } else {
        $stmt = $db->prepare('UPDATE ingredients SET quantity_on_hand = NULL WHERE id = ?');
        $stmt->execute([$ingredientId]);
    }
    $eventType = defined('BAKERY_OP_INGREDIENT_STOCK_COUNT')
        ? BAKERY_OP_INGREDIENT_STOCK_COUNT
        : 'ingredient_stock_count';
    bakery_ingredient_stock_record_event(
        $db,
        $eventType,
        $ingredientId,
        (string)$row['name'],
        $old,
        0.0,
        $userId,
        ['cleared' => true]
    );
    $fresh = bakery_ingredient_stock_load($db, $ingredientId);
    return [
        'ok' => true,
        'changed' => true,
        'quantity_on_hand' => null,
        'counted_at' => null,
        'row' => $fresh,
    ];
}

function bakery_ingredient_stock_pack_grams(array $row): ?float
{
    $package = $row['package_size'] ?? null;
    if ($package === null || $package === '' || (float)$package <= 0) {
        return null;
    }
    $size = (float)$package;
    $unit = (string)($row['unit'] ?? '');
    if (function_exists('bakery_ingredient_unit_to_grams')) {
        return bakery_ingredient_unit_to_grams($size, $unit);
    }
    return null;
}

function bakery_ingredient_stock_tick_purchase_note(PDO $db, int $ingredientId, int $userId, string $bakeDate): bool
{
    if (!function_exists('bakery_ingredient_purchase_note_get')) {
        $notes = __DIR__ . '/ingredient_purchase_notes.php';
        if (is_readable($notes)) {
            require_once $notes;
        }
    }
    if (!function_exists('bakery_ingredient_purchase_note_get')
        || !function_exists('bakery_ingredient_purchase_note_upsert')
    ) {
        return false;
    }
    $note = bakery_ingredient_purchase_note_get($db, $ingredientId, $bakeDate);
    if (!$note) {
        return false;
    }
    bakery_ingredient_purchase_note_upsert($db, $ingredientId, $bakeDate, [
        'ordered' => !empty($note['ordered']),
        'received' => 1,
        'note' => (string)($note['note'] ?? ''),
    ], $userId);
    return true;
}

/**
 * @return array{ok:bool, quantity_on_hand:float, added:float, price_row:?array, note_ticked:bool, row:array<string,mixed>}
 */
function bakery_ingredient_stock_receive(
    PDO $db,
    int $ingredientId,
    float $packs,
    int $userId,
    ?float $pricePerPack = null
): array {
    if (!function_exists('bakery_ingredients_inventory_ready') || !bakery_ingredients_inventory_ready($db)) {
        throw new RuntimeException(bakery_t('ingredient_stock.error_not_ready'));
    }
    if ($packs <= 0) {
        throw new InvalidArgumentException(bakery_t('ingredient_stock.error_packs'));
    }
    if ($pricePerPack !== null && $pricePerPack < 0) {
        throw new InvalidArgumentException(bakery_t('ingredient_stock.error_price'));
    }
    $row = bakery_ingredient_stock_load($db, $ingredientId);
    $package = $row['package_size'] ?? null;
    if ($package === null || $package === '' || (float)$package <= 0) {
        throw new RuntimeException(bakery_t('ingredient_stock.error_package_size'));
    }
    $added = round($packs * (float)$package, 3);
    $packGrams = bakery_ingredient_stock_pack_grams($row);
    $writePrice = $pricePerPack !== null && $packGrams !== null && $packGrams > 0;
    if ($writePrice && !function_exists('bakery_ingredient_price_from_receive')) {
        require_once __DIR__ . '/ingredient_prices.php';
    }

    $startedTx = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $startedTx = true;
    }
    try {
        $lock = $db->prepare('SELECT quantity_on_hand, name FROM ingredients WHERE id = ? LIMIT 1 FOR UPDATE');
        $lock->execute([$ingredientId]);
        $locked = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$locked) {
            throw new InvalidArgumentException(bakery_t('ingredient_stock.error_item'));
        }
        $old = $locked['quantity_on_hand'];
        $stmt = $db->prepare(
            'UPDATE ingredients
             SET quantity_on_hand = ROUND(COALESCE(quantity_on_hand, 0) + ?, 3)
             WHERE id = ?'
        );
        $stmt->execute([$added, $ingredientId]);

        $priceRow = null;
        if ($writePrice) {
            $priceResult = bakery_ingredient_price_from_receive(
                $db,
                $ingredientId,
                $pricePerPack,
                $userId,
                $packGrams
            );
            if (!($priceResult['ok'] ?? false)) {
                throw new RuntimeException(bakery_t((string)($priceResult['error'] ?? 'ingredient_prices.invalid_ingredient')));
            }
            $priceRow = $priceResult['row'] ?? null;
        }

        $noteDate = date('Y-m-d');
        $noteTicked = bakery_ingredient_stock_tick_purchase_note($db, $ingredientId, $userId, $noteDate);

        $fresh = bakery_ingredient_stock_load($db, $ingredientId);
        $newQty = (float)$fresh['quantity_on_hand'];
        $eventType = defined('BAKERY_OP_INGREDIENT_STOCK_RECEIVE')
            ? BAKERY_OP_INGREDIENT_STOCK_RECEIVE
            : 'ingredient_stock_receive';
        bakery_ingredient_stock_record_event(
            $db,
            $eventType,
            $ingredientId,
            (string)($locked['name'] ?? $row['name']),
            $old,
            $newQty,
            $userId,
            ['packs' => $packs, 'package_size' => (float)$package, 'added' => $added]
        );
        if ($startedTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $fresh = bakery_ingredient_stock_load($db, $ingredientId);
    return [
        'ok' => true,
        'quantity_on_hand' => (float)$fresh['quantity_on_hand'],
        'added' => $added,
        'price_row' => $priceRow ?? null,
        'note_ticked' => $noteTicked ?? false,
        'row' => $fresh,
    ];
}

/**
 * @return array{ok:bool, quantity_on_hand:float, row:array<string,mixed>}
 */
function bakery_ingredient_stock_mark_out(PDO $db, int $ingredientId, int $userId): array
{
    $result = bakery_ingredient_stock_count($db, $ingredientId, 0.0, $userId, ['out' => true]);
    $result['quantity_on_hand'] = 0.0;
    return $result;
}

/**
 * Daily planned use keyed by ingredient id, in grams.
 * Empty when loop 15 is missing, returns nothing, or the call fails.
 *
 * Loop 15 documents bakery_ingredient_plan_usage(PDO $db, array $dates).
 * by_date keys are the bake-list dates passed in.
 *
 * @return array<int, float>
 */
function bakery_ingredient_stock_plan_usage_map(PDO $db, string $date): array
{
    try {
        if (!function_exists('bakery_ingredient_plan_usage')) {
            $planner = __DIR__ . '/ingredient_requirements.php';
            if (is_readable($planner)) {
                require_once $planner;
            }
        }
        if (!function_exists('bakery_ingredient_plan_usage')) {
            return [];
        }
        $raw = bakery_ingredient_plan_usage($db, [$date]);
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        return bakery_ingredient_stock_plan_usage_from_planner($raw, $date);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Read grams for one date from the planner return shape.
 *
 * @param array<mixed> $raw
 * @return array<int, float>
 */
function bakery_ingredient_stock_plan_usage_from_planner(array $raw, string $date): array
{
    $rows = $raw;
    if (isset($raw['ingredients']) && is_array($raw['ingredients'])) {
        $rows = $raw['ingredients'];
    } elseif (isset($raw['by_date'][$date]['ingredient_grams']) && is_array($raw['by_date'][$date]['ingredient_grams'])) {
        $rows = $raw['by_date'][$date]['ingredient_grams'];
    }
    if ($rows === []) {
        return [];
    }
    $map = [];
    foreach ($rows as $key => $value) {
        if (is_array($value)) {
            $id = (int)($value['ingredient_id'] ?? $key);
            if (isset($value['by_date']) && is_array($value['by_date']) && array_key_exists($date, $value['by_date'])) {
                $qty = $value['by_date'][$date];
            } else {
                $qty = $value['quantity'] ?? $value['qty'] ?? $value['grams'] ?? $value['daily_use'] ?? $value['use'] ?? $value['total_grams'] ?? null;
            }
        } else {
            $id = (int)$key;
            $qty = $value;
        }
        if ($id > 0 && is_numeric($qty) && (float)$qty > 0) {
            $map[$id] = (float)$qty;
        }
    }
    return $map;
}

function bakery_ingredient_stock_runs_out_label(array $row, ?float $dailyUse): string
{
    if ($dailyUse === null || $dailyUse <= 0) {
        return '';
    }
    $onHand = $row['quantity_on_hand'] ?? null;
    if ($onHand === null || $onHand === '') {
        return '';
    }
    $unit = (string)($row['unit'] ?? '');
    if (bakery_ingredient_stock_is_volume_unit($unit)) {
        return '';
    }
    $qty = (float)$onHand;
    $use = $dailyUse;
    if (function_exists('bakery_ingredient_stock_unit_comparable')
        && bakery_ingredient_stock_unit_comparable($unit)
        && function_exists('bakery_ingredient_grams_to_unit')
    ) {
        $converted = bakery_ingredient_grams_to_unit($dailyUse, $unit);
        if ($converted !== null && $converted > 0) {
            $use = $converted;
        }
    } elseif (!bakery_ingredient_stock_unit_comparable($unit) && $unit !== '' && strtolower($unit) !== 'g') {
        return '';
    }
    if ($use <= 0) {
        return '';
    }
    $days = (int)floor($qty / $use);
    if ($days < 0) {
        $days = 0;
    }
    $when = new DateTimeImmutable('today');
    if ($days > 0) {
        $when = $when->modify('+' . $days . ' day');
    }
    $dayNames = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $day = $dayNames[(int)$when->format('N')] ?? $when->format('D');
    return bakery_t('ingredient_stock.runs_out_about', ['day' => $day]);
}

function bakery_ingredient_stock_is_out(array $row): bool
{
    $qty = $row['quantity_on_hand'] ?? null;
    return $qty !== null && $qty !== '' && (float)$qty <= 0.0;
}

function bakery_ingredient_stock_is_stale(array $row, int $days = 14): bool
{
    $at = trim((string)($row['counted_at'] ?? ''));
    if ($at === '') {
        return true;
    }
    $ts = strtotime($at);
    if ($ts === false) {
        return true;
    }
    return $ts < (time() - ($days * 86400));
}

function bakery_ingredient_stock_is_low_row(array $row): bool
{
    if (bakery_ingredient_stock_is_out($row)) {
        return true;
    }
    if (function_exists('bakery_ingredient_is_low_stock') && bakery_ingredient_is_low_stock($row)) {
        return true;
    }
    return bakery_ingredient_stock_is_stale($row, 14);
}

/**
 * @param array{kind?:string, baker_product_ids?:?array, date?:string, include_inactive?:bool} $opts
 * @return list<array<string, mixed>>
 */
function bakery_ingredient_stock_list(PDO $db, array $opts = []): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'ingredients')) {
        return [];
    }
    $fieldsReady = bakery_ingredient_stock_fields_ready($db);
    $purchasingReady = function_exists('bakery_ingredients_purchasing_ready') && bakery_ingredients_purchasing_ready($db);
    $inventoryReady = function_exists('bakery_ingredients_inventory_ready') && bakery_ingredients_inventory_ready($db);

    $sql = 'SELECT i.*';
    if ($fieldsReady) {
        $sql .= ', u.display_name AS counted_by_name';
    }
    $sql .= ' FROM ingredients i';
    if ($fieldsReady) {
        $sql .= ' LEFT JOIN users u ON u.id = i.counted_by_user_id';
    }
    if (empty($opts['include_inactive'])) {
        $sql .= ' WHERE COALESCE(i.is_active, 1) = 1';
    }
    $sql .= ' ORDER BY i.name';
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $kindFilter = strtolower(trim((string)($opts['kind'] ?? '')));
    $bakerIds = $opts['baker_product_ids'] ?? null;
    $bakerIngredientIds = [];
    if (is_array($bakerIds) && $bakerIds !== [] && table_exists($db, 'formula_ingredients') && table_exists($db, 'products')) {
        $placeholders = implode(',', array_fill(0, count($bakerIds), '?'));
        $stmt = $db->prepare(
            'SELECT DISTINCT fi.ingredient_id
             FROM formula_ingredients fi
             INNER JOIN products p ON p.dough_type_id = fi.dough_type_id
             WHERE p.id IN (' . $placeholders . ')'
        );
        $stmt->execute(array_map('intval', $bakerIds));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $bakerIngredientIds[(int)$id] = true;
        }
    }

    $date = (string)($opts['date'] ?? date('Y-m-d'));
    $usage = bakery_ingredient_stock_plan_usage_map($db, $date);

    $out = [];
    foreach ($rows as $row) {
        $kind = $fieldsReady ? bakery_ingredient_stock_item_kind($row) : 'ingredient';
        if ($kindFilter === 'ingredient' || $kindFilter === 'packaging') {
            if ($kind !== $kindFilter) {
                continue;
            }
        }
        $id = (int)$row['id'];
        $qty = $inventoryReady ? ($row['quantity_on_hand'] ?? null) : null;
        $low = $inventoryReady && function_exists('bakery_ingredient_is_low_stock')
            ? bakery_ingredient_is_low_stock($row)
            : false;
        $isOut = $inventoryReady && bakery_ingredient_stock_is_out($row);
        $stale = $fieldsReady ? bakery_ingredient_stock_is_stale($row, 14) : false;
        $dailyUse = $usage[$id] ?? null;
        $runsOut = ($dailyUse !== null) ? bakery_ingredient_stock_runs_out_label($row, $dailyUse) : '';
        $group = 'rest';
        if ($kind === 'packaging') {
            $group = 'packaging';
        } elseif ($bakerIngredientIds !== [] && isset($bakerIngredientIds[$id])) {
            $group = 'mine';
        } elseif ($bakerIngredientIds === []) {
            $group = 'rest';
        }
        $out[] = [
            'id' => $id,
            'name' => (string)($row['name'] ?? ''),
            'name_es' => $fieldsReady ? (string)($row['name_es'] ?? '') : '',
            'display_name' => bakery_ingredient_stock_display_name($fieldsReady ? $row : ['name' => $row['name'] ?? '']),
            'item_kind' => $kind,
            'unit' => (string)($row['unit'] ?? ''),
            'package_size' => $purchasingReady ? ($row['package_size'] ?? null) : null,
            'package_label' => function_exists('bakery_ingredient_package_label')
                ? bakery_ingredient_package_label($row)
                : null,
            'step' => bakery_ingredient_stock_step($purchasingReady ? $row : ['package_size' => null]),
            'quantity_on_hand' => ($qty === null || $qty === '') ? null : (float)$qty,
            'reorder_level' => $inventoryReady ? ($row['reorder_level'] ?? null) : null,
            'counted_at' => $fieldsReady ? ($row['counted_at'] ?? null) : null,
            'counted_by_user_id' => $fieldsReady ? ($row['counted_by_user_id'] ?? null) : null,
            'counted_by_name' => $fieldsReady ? (string)($row['counted_by_name'] ?? '') : '',
            'counted_label' => $fieldsReady ? bakery_ingredient_stock_counted_label($row) : '',
            'low' => $low,
            'out' => $isOut,
            'stale' => $stale,
            'soon' => $isOut || $low || $stale,
            'volume' => bakery_ingredient_stock_is_volume_unit((string)($row['unit'] ?? '')),
            'runs_out_label' => $runsOut,
            'group' => $group,
            'supplier_name' => (string)($row['supplier_name'] ?? ''),
        ];
    }

    usort($out, static function (array $a, array $b): int {
        $rank = ['mine' => 0, 'rest' => 1, 'packaging' => 2];
        $ga = $rank[$a['group']] ?? 9;
        $gb = $rank[$b['group']] ?? 9;
        if ($ga !== $gb) {
            return $ga <=> $gb;
        }
        return strcasecmp((string)$a['display_name'], (string)$b['display_name']);
    });
    return $out;
}

/**
 * Running-out strip: out first, then low, then not counted in 14 days.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function bakery_ingredient_stock_soon_list(array $rows): array
{
    $soon = [];
    foreach ($rows as $row) {
        if (!empty($row['soon'])) {
            $soon[] = $row;
        }
    }
    usort($soon, static function (array $a, array $b): int {
        $score = static function (array $row): int {
            if (!empty($row['out'])) {
                return 0;
            }
            if (!empty($row['low'])) {
                return 1;
            }
            return 2;
        };
        $sa = $score($a);
        $sb = $score($b);
        if ($sa !== $sb) {
            return $sa <=> $sb;
        }
        return strcasecmp((string)$a['display_name'], (string)$b['display_name']);
    });
    return $soon;
}

/**
 * Save a posted count map. Empty means not counted. Unchanged rows are skipped.
 * When $seen is given, a row is also skipped if the posted value still matches
 * the quantity the page showed, so a later count is not overwritten.
 *
 * @param array<int|string, mixed> $counts
 * @param array<int|string, mixed> $seen
 * @return array{updated:int, skipped:int}
 */
function bakery_ingredient_stock_save_counts(PDO $db, array $counts, int $userId, array $seen = []): array
{
    $updated = 0;
    $skipped = 0;
    foreach ($counts as $id => $qty) {
        $id = (int)$id;
        if ($id <= 0) {
            continue;
        }
        if ($seen !== [] && array_key_exists($id, $seen)) {
            $shown = $seen[$id];
            $postedEmpty = $qty === null || $qty === '';
            $shownEmpty = $shown === null || $shown === '';
            if ($postedEmpty && $shownEmpty) {
                $skipped++;
                continue;
            }
            if (!$postedEmpty && !$shownEmpty && is_numeric($qty) && is_numeric($shown)
                && bakery_ingredient_stock_qty_equal($qty, $shown)
            ) {
                $skipped++;
                continue;
            }
        }
        if ($qty === null || $qty === '') {
            $result = bakery_ingredient_stock_clear($db, $id, $userId);
        } else {
            if (!is_numeric($qty)) {
                throw new InvalidArgumentException(bakery_t('ingredient_stock.error_qty'));
            }
            $result = bakery_ingredient_stock_count($db, $id, (float)$qty, $userId);
        }
        if (!empty($result['changed'])) {
            $updated++;
        } else {
            $skipped++;
        }
    }
    return ['updated' => $updated, 'skipped' => $skipped];
}
