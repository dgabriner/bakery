<?php
/**
 * Danny's baker day. Reads the same mix sheet, demand, and plan Juan uses.
 * Batch edits save a draft. Publish commits that draft so Juan's screens update.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/baker_mix.php';
require_once __DIR__ . '/demand_review.php';
require_once __DIR__ . '/formula_structure.php';
require_once __DIR__ . '/staff_driver_profile.php';
require_once __DIR__ . '/pack_list.php';
require_once __DIR__ . '/production_cadence.php';
require_once __DIR__ . '/route_load.php';
require_once __DIR__ . '/exception_desk.php';

function bakery_baker_day_zone(): DateTimeZone
{
    return new DateTimeZone('America/Los_Angeles');
}

/**
 * Use the language key when it exists. Until the integrator adds the key,
 * show the plain fallback so bakers still see the time, the short word, and the refusal.
 *
 * @param array<string,string> $replace
 */
function bakery_baker_day_label(string $key, array $replace, string $fallbackEn, string $fallbackEs): string
{
    if (function_exists('bakery_t')) {
        $text = bakery_t($key, $replace);
        if ($text !== $key) {
            return $text;
        }
    }
    $fallback = (function_exists('bakery_locale') && bakery_locale() === 'es') ? $fallbackEs : $fallbackEn;
    foreach ($replace as $name => $value) {
        $fallback = str_replace(':' . $name, (string)$value, $fallback);
    }
    return $fallback;
}

/**
 * Delivery date the bake sheet opens on. The sheet is keyed on the delivery
 * day, not the weekday the dough was mixed. Friday evening opens Saturday,
 * the first delivery of Friday's bake. Saturday opens Sunday. Sunday opens
 * Monday. The same calendar day names the same delivery at any hour.
 *
 * @return array{today:string, delivery_date:string, weekday:int, day_name:string}
 */
function bakery_baker_day_open_delivery(?string $clock = null): array
{
    $zone = bakery_baker_day_zone();
    $clock = $clock === null ? '' : trim($clock);
    if ($clock === '') {
        $now = new DateTimeImmutable('now', $zone);
    } else {
        $now = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $clock, $zone);
        if (!$now instanceof DateTimeImmutable) {
            $now = DateTimeImmutable::createFromFormat('!Y-m-d', $clock, $zone);
            if ($now instanceof DateTimeImmutable) {
                $now = $now->setTime(12, 0);
            }
        }
        if (!$now instanceof DateTimeImmutable) {
            throw new InvalidArgumentException(function_exists('bakery_t') ? bakery_t('baker_day.error_clock') : 'baker_day.error_clock');
        }
    }
    $delivery = $now->setTime(12, 0)->modify('+1 day');
    $weekday = (int)$delivery->format('N');
    $names = function_exists('bakery_day_names') ? bakery_day_names() : [];
    $dayName = (string)($names[$weekday] ?? $delivery->format('l'));

    return [
        'today' => $now->format('Y-m-d'),
        'delivery_date' => $delivery->format('Y-m-d'),
        'weekday' => $weekday,
        'day_name' => $dayName,
    ];
}

function bakery_baker_day_delivery_day_name(string $deliveryDate): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $deliveryDate, bakery_baker_day_zone());
    if (!$parsed instanceof DateTimeImmutable || $parsed->format('Y-m-d') !== $deliveryDate) {
        return '';
    }
    $weekday = (int)$parsed->format('N');
    $names = function_exists('bakery_day_names') ? bakery_day_names() : [];

    return (string)($names[$weekday] ?? $parsed->format('l'));
}

/**
 * Bake day that feeds the delivery the sheet opens on.
 * Daily pan dulce uses the family calendar. A make-ahead product can name
 * an earlier bake day; the sheet label uses the daily family unless a bake
 * date is passed in.
 */
function bakery_baker_day_bake_date_for_open(?string $clock = null, ?string $bakeDate = null): string
{
    if (is_string($bakeDate) && bakery_production_cadence_parse_date($bakeDate)) {
        return $bakeDate;
    }
    $open = bakery_baker_day_open_delivery($clock);
    $familyBake = bakery_production_cadence_bake_date_for_delivery(
        BAKERY_PRODUCTION_CADENCE_DAILY,
        $open['delivery_date']
    );
    return $familyBake ?: $open['today'];
}

/**
 * Bake-day names for the families on this sheet.
 *
 * @param list<string> $families
 * @return list<string>
 */
function bakery_baker_day_bake_day_names(string $deliveryDate, array $families): array
{
    $names = [];
    foreach (bakery_production_cadence_delivery_legs($deliveryDate) as $leg) {
        $family = (string)($leg['family'] ?? '');
        if ($families !== [] && !in_array($family, $families, true)) {
            continue;
        }
        $bakeDate = (string)($leg['bake_date'] ?? '');
        $name = bakery_baker_day_delivery_day_name($bakeDate);
        if ($name !== '' && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    return $names;
}

function bakery_baker_day_tomorrow_bake_label(?string $clock = null, ?string $bakeDate = null, ?string $dayNames = null): string
{
    if (is_string($dayNames) && $dayNames !== '') {
        $dayName = $dayNames;
    } else {
        $bake = bakery_baker_day_bake_date_for_open($clock, $bakeDate);
        $dayName = bakery_baker_day_delivery_day_name($bake);
    }
    $namedKey = 'baker_day.bake_day_named';
    $named = function_exists('bakery_t')
        ? bakery_t($namedKey, ['day' => $dayName])
        : $namedKey;
    if ($named !== $namedKey) {
        return $named;
    }
    $fallbackKey = 'baker_day.next_bake_named';
    $fallback = function_exists('bakery_t')
        ? bakery_t($fallbackKey, ['day' => $dayName])
        : $fallbackKey;
    if ($fallback !== $fallbackKey) {
        return $fallback;
    }
    $prefix = function_exists('bakery_t') ? bakery_t('baker_day.next_bake_day') : 'baker_day.next_bake_day';

    return $prefix . ': ' . $dayName;
}

/**
 * @param array<string,mixed> $item bake-list row
 */
function bakery_baker_day_make_ahead_text(array $item): string
{
    $days = (int)($item['make_ahead_days'] ?? 0);
    if ($days <= 0) {
        return '';
    }
    if (!empty($item['make_ahead_mismatch'])) {
        return function_exists('bakery_t')
            ? bakery_t('baker_day.make_ahead_mismatch', [
                'published' => (string)(int)($item['make_ahead_published'] ?? 0),
                'needed' => (string)(int)($item['make_ahead_needed'] ?? 0),
            ])
            : 'baker_day.make_ahead_mismatch';
    }
    $cover = is_array($item['ahead_cover_dates'] ?? null) ? $item['ahead_cover_dates'] : [];
    if (count($cover) <= 1) {
        return '';
    }
    $madeOn = (string)($item['made_on'] ?? '');
    if ($madeOn !== '') {
        $dayName = bakery_baker_day_delivery_day_name($madeOn);
        return function_exists('bakery_t')
            ? bakery_t('baker_day.make_ahead_made_on', ['day' => $dayName])
            : 'baker_day.make_ahead_made_on';
    }
    $byDate = is_array($item['ahead_by_date'] ?? null) ? $item['ahead_by_date'] : [];
    if ($cover === []) {
        return '';
    }
    $short = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $firstName = '';
    $lastName = '';
    $parts = [];
    foreach ($cover as $index => $coverDate) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$coverDate);
        $weekday = $parsed instanceof DateTimeImmutable ? (int)$parsed->format('N') : 0;
        $name = (string)($short[$weekday] ?? $coverDate);
        if ($index === 0) {
            $firstName = $name;
        }
        $lastName = $name;
        $parts[] = (string)(int)($byDate[$coverDate] ?? 0);
    }
    $range = $firstName === $lastName ? $firstName : ($firstName . '–' . $lastName);
    $total = (int)($item['ahead_quantity'] ?? 0);
    $bakeName = bakery_baker_day_delivery_day_name((string)($item['ahead_bake_date'] ?? ''));

    return function_exists('bakery_t')
        ? bakery_t('baker_day.make_ahead_bake', [
            'bake' => $bakeName,
            'days' => $range,
            'total' => (string)$total,
            'parts' => implode(' + ', $parts),
        ])
        : 'baker_day.make_ahead_bake';
}

/**
 * @param array<string,mixed> $item
 */
function bakery_baker_day_make_ahead_later(array $item): bool
{
    $cover = is_array($item['ahead_cover_dates'] ?? null) ? $item['ahead_cover_dates'] : [];
    return (int)($item['make_ahead_days'] ?? 0) > 0
        && count($cover) > 1
        && !empty($item['made_on']);
}

/**
 * Pack gap uses the real shaped count. On the first make-ahead day that
 * count is compared with the pooled total. A later covered day has no gap.
 *
 * @param array<string,mixed> $aheadRow
 */
function bakery_baker_day_pack_gap(int $shaped, int $ordered, array $aheadRow): bool
{
    if (bakery_baker_day_make_ahead_later($aheadRow)) {
        return false;
    }
    $cover = is_array($aheadRow['ahead_cover_dates'] ?? null) ? $aheadRow['ahead_cover_dates'] : [];
    if ((int)($aheadRow['make_ahead_days'] ?? 0) > 0 && count($cover) > 1 && empty($aheadRow['made_on'])) {
        return $shaped !== (int)($aheadRow['ahead_quantity'] ?? 0);
    }
    return $shaped !== $ordered;
}

/**
 * @param array<int,int> $quantities product_id => pieces
 * @return array<int,int>
 */
function bakery_baker_day_scale_quantities(array $quantities, float $newBatches, float $oldBatches, ?float $piecesPerBatch): array
{
    $clean = [];
    foreach ($quantities as $productId => $quantity) {
        $productId = (int)$productId;
        if ($productId <= 0) {
            continue;
        }
        $clean[$productId] = max(0, (int)$quantity);
    }
    if ($clean === []) {
        return [];
    }
    if ($newBatches <= 0) {
        foreach ($clean as $productId => $quantity) {
            $clean[$productId] = 0;
        }
        return $clean;
    }

    $oldTotal = array_sum($clean);
    if ($oldBatches <= 0 && $oldTotal > 0) {
        $oldBatches = 1.0;
    }
    if ($piecesPerBatch !== null && $piecesPerBatch > 0) {
        $target = (int)round($newBatches * $piecesPerBatch);
    } elseif ($oldBatches > 0 && $oldTotal > 0) {
        $target = (int)round($oldTotal * ($newBatches / $oldBatches));
    } else {
        $target = 0;
    }
    if ($target < 0) {
        $target = 0;
    }
    if ($oldTotal <= 0) {
        return bakery_baker_day_distribute(array_keys($clean), $target);
    }

    $floors = [];
    $assigned = 0;
    $largestId = null;
    $largestQty = -1;
    foreach ($clean as $productId => $quantity) {
        $share = ($quantity / $oldTotal) * $target;
        $floor = (int)floor($share + 1e-9);
        $floors[$productId] = $floor;
        $assigned += $floor;
        if ($quantity > $largestQty || ($quantity === $largestQty && ($largestId === null || $productId < $largestId))) {
            $largestQty = $quantity;
            $largestId = $productId;
        }
    }
    $remainder = $target - $assigned;
    if ($largestId !== null && $remainder > 0) {
        $floors[$largestId] += $remainder;
    }
    return $floors;
}

/**
 * @param list<int> $productIds
 * @return array<int,int>
 */
function bakery_baker_day_distribute(array $productIds, int $total): array
{
    $ids = [];
    foreach ($productIds as $productId) {
        $productId = (int)$productId;
        if ($productId > 0 && !in_array($productId, $ids, true)) {
            $ids[] = $productId;
        }
    }
    sort($ids);
    $count = count($ids);
    $out = [];
    if ($count === 0) {
        return $out;
    }
    $total = max(0, $total);
    $base = intdiv($total, $count);
    $remainder = $total - ($base * $count);
    foreach ($ids as $index => $productId) {
        $out[$productId] = $base + ($index === 0 ? $remainder : 0);
    }
    return $out;
}

function bakery_baker_day_normalize_batches(float $batches): float
{
    if ($batches <= 0) {
        return 0.0;
    }
    $steps = round($batches * 2) / 2;
    if ($steps < 0) {
        $steps = 0.0;
    }
    if ($steps > 40) {
        $steps = 40.0;
    }
    return (float)$steps;
}

function bakery_baker_day_step_batches(float $current, float $step): float
{
    $grid = bakery_baker_day_normalize_batches($current);
    return bakery_baker_day_normalize_batches($grid + $step);
}

function bakery_baker_day_format_batches(float $batches): string
{
    $text = number_format($batches, 1, '.', '');
    return rtrim(rtrim($text, '0'), '.');
}

/**
 * Pick the singular key only for exactly one; the value keeps its own formatting
 * ("1.5 tandas", "1,200 piezas").
 */
function bakery_baker_day_count_text(string $oneKey, string $manyKey, string $value): string
{
    return bakery_t($value === '1' ? $oneKey : $manyKey, ['count' => $value]);
}

/** "1 tanda · 127 piezas" on dough cards. */
function bakery_baker_day_row_meta_text(string $batchLabel, int $pieces): string
{
    return bakery_baker_day_count_text('baker_day.batches_one', 'baker_day.batches_many', $batchLabel)
        . ' · '
        . bakery_baker_day_count_text('baker_day.pieces_one', 'baker_day.pieces_many', number_format($pieces));
}

/** "54 piezas pedidas · 1 parada" on product cards: the first number is pieces, not orders. */
function bakery_baker_day_ordered_stops_text(int $ordered, int $stops): string
{
    return bakery_baker_day_count_text('baker_day.ordered_one', 'baker_day.ordered_many', number_format($ordered))
        . ' · '
        . bakery_baker_day_count_text('baker_day.stops_one', 'baker_day.stops_many', number_format($stops));
}

/**
 * @param array<string,mixed> $batch
 */
function bakery_baker_day_displayed_batches(array $batch): float
{
    $math = is_array($batch['batch_math'] ?? null) ? $batch['batch_math'] : [];
    $fromPieces = $math['batches_from_pieces'] ?? null;
    if ($fromPieces !== null && (float)$fromPieces > 0) {
        return (float)$fromPieces;
    }
    $theoretical = $math['theoretical_batches'] ?? null;
    if ($theoretical !== null && (float)$theoretical > 0) {
        return (float)$theoretical;
    }
    return (int)($batch['planned_units'] ?? 0) > 0 ? 1.0 : 0.0;
}

/**
 * @return array<int,int>
 */
function bakery_baker_day_working_quantities(PDO $db, string $date): array
{
    $quantities = [];
    $bakeList = bakery_baker_day_bake_list($db, $date);
    foreach ($bakeList['items'] as $item) {
        $quantities[(int)$item['product_id']] = (int)$item['bake_quantity'];
    }
    foreach (bakery_production_plan_draft_quantities($db, $date) as $productId => $quantity) {
        $quantities[(int)$productId] = max(0, (int)$quantity);
    }
    return $quantities;
}

/**
 * @param array<int,int> $quantities
 */
function bakery_baker_day_save_products(PDO $db, string $date, array $quantities, ?int $userId): void
{
    $planned = [];
    $allowed = [];
    foreach ($quantities as $productId => $quantity) {
        $productId = (int)$productId;
        if ($productId <= 0) {
            continue;
        }
        $planned[$productId] = max(0, (int)$quantity);
        $allowed[$productId] = true;
    }
    if ($planned === []) {
        return;
    }
    bakery_production_plan_save_targets($db, [$date => $planned], $allowed, $userId);
    bakery_baker_day_forget_bake_lists();
}

/**
 * @param array<string,mixed> $batch
 * @return list<array{name:string,unit:string,grams:float}>
 */
function bakery_baker_day_batch_amounts(array $batch): array
{
    $rows = [];
    $totalPct = (float)($batch['formula']['total_percentage'] ?? 0);
    $dough = (float)($batch['formula_dough_grams'] ?? $batch['total_weight_grams'] ?? 0);
    $ingredients = is_array($batch['ingredients'] ?? null) ? $batch['ingredients'] : [];
    if ($totalPct > 0 && $dough > 0 && $ingredients !== []) {
        $structure = is_array($batch['formula_structure'] ?? null) ? $batch['formula_structure'] : null;
        $normalized = $structure !== null ? bakery_formula_normalize_structure($structure) : null;
        $foldable = false;
        if ($normalized !== null) {
            foreach ($normalized['starters'] as $starter) {
                if (is_array($starter) && bakery_formula_starter_parts($starter) !== null) {
                    $foldable = true;
                    break;
                }
            }
        }
        foreach ($ingredients as $ingredient) {
            if (!empty($ingredient['subformula']['lines'])) {
                $foldable = true;
                break;
            }
        }
        if ($foldable && $normalized !== null) {
            $lines = [];
            foreach ($ingredients as $ingredient) {
                $line = [
                    'ingredient_id' => (int)($ingredient['ingredient_id'] ?? 0),
                    'ingredient_name' => (string)($ingredient['name'] ?? $ingredient['ingredient_name'] ?? ''),
                    'unit' => (string)($ingredient['unit'] ?? ''),
                    'percentage' => (float)($ingredient['percentage'] ?? 0),
                ];
                if (!empty($ingredient['subformula']) && is_array($ingredient['subformula'])) {
                    $line['subformula'] = $ingredient['subformula'];
                }
                $lines[] = $line;
            }
            $englishById = [];
            foreach ($ingredients as $ingredient) {
                $englishId = (int)($ingredient['ingredient_id'] ?? 0);
                if ($englishId > 0 && isset($ingredient['name_en'])) {
                    $englishById[$englishId] = (string)$ingredient['name_en'];
                }
            }
            $folded = bakery_formula_fold_formula($lines, $normalized['starters'], $dough);
            foreach ($folded['ingredients'] as $ingredient) {
                $foldedName = (string)($ingredient['ingredient_name'] ?? '');
                $foldedId = (int)($ingredient['ingredient_id'] ?? 0);
                $rows[] = [
                    'name' => $foldedName,
                    'key' => (string)($englishById[$foldedId] ?? $foldedName),
                    'unit' => (string)($ingredient['unit'] ?? ''),
                    'grams' => (float)($ingredient['grams'] ?? 0),
                ];
            }
        } else {
            $flour = $dough / ($totalPct / 100);
            foreach ($ingredients as $ingredient) {
                $rows[] = [
                    'name' => (string)($ingredient['name'] ?? ''),
                    'key' => (string)($ingredient['name_en'] ?? $ingredient['name'] ?? ''),
                    'unit' => (string)($ingredient['unit'] ?? ''),
                    'grams' => $flour * (((float)($ingredient['percentage'] ?? 0)) / 100),
                ];
            }
        }
    }
    foreach ($batch['add_in_rows'] ?? [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rows[] = [
            'name' => (string)($row['ingredient_name'] ?? ''),
            'key' => (string)($row['ingredient_name_en'] ?? $row['ingredient_name'] ?? ''),
            'unit' => (string)($row['unit'] ?? ''),
            'grams' => (float)($row['grams'] ?? 0),
        ];
    }
    return $rows;
}

/**
 * Spanish bakers read ingredients.name_es when it is filled in; English stays the fallback.
 * The English name is kept as name_en (ingredient_name_en on add-ins) so merges keep keying on it.
 * Display only: nothing is written.
 *
 * @param list<array<string,mixed>> $batches
 * @return list<array<string,mixed>>
 */
function bakery_baker_day_localize_ingredient_names(PDO $db, array $batches): array
{
    if ($batches === [] || !function_exists('bakery_locale') || bakery_locale() !== 'es') {
        return $batches;
    }
    if (!table_exists($db, 'ingredients') || !column_exists($db, 'ingredients', 'name_es')) {
        return $batches;
    }
    $ids = [];
    foreach ($batches as $batch) {
        foreach ((is_array($batch['ingredients'] ?? null) ? $batch['ingredients'] : []) as $ingredient) {
            $id = (int)($ingredient['ingredient_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        foreach ((is_array($batch['add_in_rows'] ?? null) ? $batch['add_in_rows'] : []) as $row) {
            $id = is_array($row) ? (int)($row['ingredient_id'] ?? 0) : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
    }
    if ($ids === []) {
        return $batches;
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT id, name_es FROM ingredients WHERE id IN ({$marks}) AND name_es IS NOT NULL AND TRIM(name_es) <> ''");
    $stmt->execute(array_values($ids));
    $spanish = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $spanish[(int)$row['id']] = trim((string)$row['name_es']);
    }
    if ($spanish === []) {
        return $batches;
    }
    foreach ($batches as &$batch) {
        if (is_array($batch['ingredients'] ?? null)) {
            foreach ($batch['ingredients'] as &$ingredient) {
                $id = (int)($ingredient['ingredient_id'] ?? 0);
                if (isset($spanish[$id])) {
                    $ingredient['name_en'] = (string)($ingredient['name'] ?? '');
                    $ingredient['name'] = $spanish[$id];
                }
            }
            unset($ingredient);
        }
        if (is_array($batch['add_in_rows'] ?? null)) {
            foreach ($batch['add_in_rows'] as &$row) {
                $id = is_array($row) ? (int)($row['ingredient_id'] ?? 0) : 0;
                if (isset($spanish[$id])) {
                    $row['ingredient_name_en'] = (string)($row['ingredient_name'] ?? '');
                    $row['ingredient_name'] = $spanish[$id];
                }
            }
            unset($row);
        }
    }
    unset($batch);
    return $batches;
}

/**
 * @param list<array<string,mixed>> $batches
 * @return list<array{name:string,unit:string,grams:float}>
 */
function bakery_baker_day_pull_list(array $batches): array
{
    $sum = [];
    foreach ($batches as $batch) {
        foreach (bakery_baker_day_batch_amounts($batch) as $row) {
            $name = trim($row['name']);
            if ($name === '' || $row['grams'] <= 0) {
                continue;
            }
            // Merge on the English name so two ingredients never fold together
            // just because they share a Spanish label.
            $keyName = trim((string)($row['key'] ?? ''));
            if ($keyName === '') {
                $keyName = $name;
            }
            $key = function_exists('bakery_staff_name_key')
                ? bakery_staff_name_key($keyName)
                : strtolower($keyName);
            if (!isset($sum[$key])) {
                $sum[$key] = ['name' => $name, 'unit' => $row['unit'], 'grams' => 0.0];
            }
            $sum[$key]['grams'] += $row['grams'];
        }
    }
    $rows = array_values($sum);
    usort($rows, static function (array $a, array $b): int {
        return strcasecmp($a['name'], $b['name']);
    });
    return $rows;
}

function bakery_baker_day_pile_label(array $pile): string
{
    $kind = (string)($pile['kind'] ?? '');
    if ($kind === 'driver') {
        $name = trim((string)($pile['driver_name'] ?? ''));
        return $name !== '' ? $name : bakery_t('baker_day.unassigned');
    }
    if ($kind === 'civic_center') {
        return bakery_t('baker_day.pile_civic');
    }
    if ($kind === 'noe_valley') {
        return bakery_t('baker_day.pile_noe');
    }
    if ($kind === 'capp') {
        return bakery_t('baker_day.pile_capp');
    }
    return bakery_t('baker_day.unassigned');
}

function bakery_baker_day_customer_pile(string $customerName): string
{
    if (!function_exists('bakery_staff_name_key')) {
        require_once __DIR__ . '/staff_driver_profile.php';
    }
    $key = bakery_staff_name_key($customerName);
    if ($key === '') {
        return 'route';
    }
    if (strpos($key, 'civic center') !== false) {
        return 'civic_center';
    }
    if (strpos($key, 'noe valley') !== false) {
        return 'noe_valley';
    }
    if ($key === 'capp') {
        return 'capp';
    }
    return 'route';
}

/**
 * Dated assignments win. Standing routes fill customers not assigned today.
 * Same rule as Pack List.
 *
 * @return array<int,array{driver_id:int,driver_name:string,route_order:int}>
 */
function bakery_baker_day_customer_routes(PDO $db, string $date): array
{
    $routes = [];
    if (!function_exists('bakery_standing_day_from_date')) {
        require_once __DIR__ . '/common_functions.php';
    }
    if (table_exists($db, 'daily_order_assignments') && table_exists($db, 'daily_orders')) {
        $assignStmt = $db->prepare(
            'SELECT do.customer_id, doa.driver_id, d.name AS driver_name,
                    COALESCE(doa.route_order, 2147483647) AS route_order
             FROM daily_orders do
             JOIN daily_order_assignments doa
               ON doa.daily_order_id = do.id AND doa.delivery_date = do.order_date
             JOIN drivers d ON d.id = doa.driver_id
             WHERE do.order_date = ?
             ORDER BY doa.driver_id, COALESCE(doa.route_order, 2147483647), doa.id'
        );
        $assignStmt->execute([$date]);
        foreach ($assignStmt->fetchAll(PDO::FETCH_ASSOC) as $assign) {
            $customerId = (int)$assign['customer_id'];
            if (isset($routes[$customerId])) {
                continue;
            }
            $routes[$customerId] = [
                'driver_id' => (int)$assign['driver_id'],
                'driver_name' => (string)$assign['driver_name'],
                'route_order' => (int)$assign['route_order'],
                'source' => 'dated',
            ];
        }
    }
    if (table_exists($db, 'standing_routes') && function_exists('bakery_standing_day_in_clause')) {
        if (!function_exists('bakery_sfb_ops_origin_clause')) {
            require_once __DIR__ . '/sfb_origin.php';
        }
        $day = bakery_standing_day_from_date($date);
        $dayClause = bakery_standing_day_in_clause($day);
        $standingStmt = $db->prepare(
            'SELECT sr.customer_id, sr.driver_id, d.name AS driver_name,
                    COALESCE(sr.route_order, 2147483647) AS route_order
             FROM standing_routes sr
             JOIN drivers d ON d.id = sr.driver_id
             JOIN customers c ON c.id = sr.customer_id AND COALESCE(c.is_active, 1) = 1
                 ' . bakery_sfb_ops_origin_clause('c', $db) . '
             WHERE sr.day_of_week ' . $dayClause['sql'] . '
             ORDER BY sr.driver_id, COALESCE(sr.route_order, 2147483647), sr.id'
        );
        $standingStmt->execute($dayClause['values']);
        foreach ($standingStmt->fetchAll(PDO::FETCH_ASSOC) as $route) {
            $customerId = (int)$route['customer_id'];
            if (isset($routes[$customerId])) {
                continue;
            }
            $routes[$customerId] = [
                'driver_id' => (int)$route['driver_id'],
                'driver_name' => (string)$route['driver_name'],
                'route_order' => (int)$route['route_order'],
                'source' => 'standing',
            ];
        }
    }
    return $routes;
}

/**
 * @param list<array<string,mixed>> $lines
 * @param array<int,array{driver_id:int,driver_name:string,route_order?:int}> $routesByCustomer
 * @return list<array{product_id:int,product_name:string,ordered:int,piles:list<array<string,mixed>>}>
 */
function bakery_baker_day_pack_products(array $lines, array $routesByCustomer): array
{
    $products = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $quantity = (int)($line['quantity'] ?? 0);
        $productId = (int)($line['product_id'] ?? 0);
        if ($quantity <= 0 || $productId <= 0) {
            continue;
        }
        $customerId = (int)($line['customer_id'] ?? 0);
        $customerName = (string)($line['customer_name'] ?? '');
        $productName = (string)($line['product_name'] ?? '');
        $route = $routesByCustomer[$customerId] ?? null;
        $driverName = is_array($route) ? (string)($route['driver_name'] ?? '') : '';
        $driverId = is_array($route) ? (int)($route['driver_id'] ?? 0) : 0;
        $standingFallback = is_array($route) && (($route['source'] ?? '') === 'standing');
        $pileKind = bakery_baker_day_customer_pile($customerName);
        if ($pileKind === 'route') {
            $pileKey = $driverId > 0 ? 'driver:' . $driverId : 'unassigned';
            $kind = $driverId > 0 ? 'driver' : 'unassigned';
        } else {
            $pileKey = $pileKind;
            $kind = $pileKind;
        }
        if (!isset($products[$productId])) {
            $products[$productId] = [
                'product_id' => $productId,
                'product_name' => $productName,
                'ordered' => 0,
                'piles' => [],
            ];
        }
        if ($products[$productId]['product_name'] === '' && $productName !== '') {
            $products[$productId]['product_name'] = $productName;
        }
        $products[$productId]['ordered'] += $quantity;
        if (!isset($products[$productId]['piles'][$pileKey])) {
            $products[$productId]['piles'][$pileKey] = [
                'key' => $pileKey,
                'kind' => $kind,
                'driver_id' => $kind === 'driver' ? $driverId : 0,
                'driver_name' => $kind === 'driver' ? $driverName : '',
                'quantity' => 0,
                'stops' => [],
            ];
        }
        $products[$productId]['piles'][$pileKey]['quantity'] += $quantity;
        $products[$productId]['piles'][$pileKey]['stops'][] = [
            'customer_id' => $customerId,
            'product_id' => $productId,
            'line_key' => $customerId > 0 ? bakery_pack_line_key($customerId, $productId) : '',
            'customer_name' => $customerName,
            'quantity' => $quantity,
            'driver_name' => $driverName,
            'standing_fallback' => $standingFallback,
        ];
    }

    $kindOrder = [
        'driver' => 0,
        'civic_center' => 1,
        'noe_valley' => 2,
        'capp' => 3,
        'unassigned' => 4,
    ];
    $out = [];
    foreach ($products as $product) {
        $piles = array_values($product['piles']);
        usort($piles, static function (array $a, array $b) use ($kindOrder): int {
            $aOrder = $kindOrder[$a['kind']] ?? 9;
            $bOrder = $kindOrder[$b['kind']] ?? 9;
            if ($aOrder !== $bOrder) {
                return $aOrder <=> $bOrder;
            }
            return strcasecmp((string)$a['driver_name'], (string)$b['driver_name']);
        });
        $product['piles'] = $piles;
        $out[] = $product;
    }
    usort($out, static function (array $a, array $b): int {
        return strcasecmp($a['product_name'], $b['product_name']);
    });
    return $out;
}

/**
 * Same pieces as the product sheet, grouped by driver and by Civic Center,
 * Noe Valley, and Capp. A market loaf stays out of the driver total.
 *
 * @param list<array<string,mixed>> $products
 * @return list<array<string,mixed>>
 */
function bakery_baker_day_pack_destinations(array $products): array
{
    $groups = [];
    foreach ($products as $product) {
        if (!is_array($product)) {
            continue;
        }
        foreach ($product['piles'] ?? [] as $pile) {
            if (!is_array($pile)) {
                continue;
            }
            $key = (string)($pile['key'] ?? '');
            if ($key === '') {
                continue;
            }
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'kind' => (string)($pile['kind'] ?? 'unassigned'),
                    'driver_id' => (int)($pile['driver_id'] ?? 0),
                    'driver_name' => (string)($pile['driver_name'] ?? ''),
                    'quantity' => 0,
                    'products' => [],
                ];
            }
            $quantity = (int)($pile['quantity'] ?? 0);
            $groups[$key]['quantity'] += $quantity;
            $groups[$key]['products'][] = [
                'product_id' => (int)($product['product_id'] ?? 0),
                'product_name' => (string)($product['product_name'] ?? ''),
                'quantity' => $quantity,
                'stops' => is_array($pile['stops'] ?? null) ? $pile['stops'] : [],
            ];
        }
    }
    $kindOrder = [
        'driver' => 0,
        'civic_center' => 1,
        'noe_valley' => 2,
        'capp' => 3,
        'unassigned' => 4,
    ];
    $out = array_values($groups);
    usort($out, static function (array $a, array $b) use ($kindOrder): int {
        $aOrder = $kindOrder[$a['kind']] ?? 9;
        $bOrder = $kindOrder[$b['kind']] ?? 9;
        if ($aOrder !== $bOrder) {
            return $aOrder <=> $bOrder;
        }
        return strcasecmp((string)$a['driver_name'], (string)$b['driver_name']);
    });
    foreach ($out as &$group) {
        usort($group['products'], static function (array $a, array $b): int {
            return strcasecmp((string)$a['product_name'], (string)$b['product_name']);
        });
    }
    unset($group);
    return $out;
}

/**
 * Same pieces grouped by customer stop so bakers/packers can bag customer-by-customer.
 *
 * @param list<array<string,mixed>> $lines
 * @param array<int,array{driver_id:int,driver_name:string,route_order?:int}> $routesByCustomer
 * @return list<array<string,mixed>>
 */
function bakery_baker_day_pack_customers(array $lines, array $routesByCustomer): array
{
    $customers = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $quantity = (int)($line['quantity'] ?? 0);
        $productId = (int)($line['product_id'] ?? 0);
        $customerId = (int)($line['customer_id'] ?? 0);
        if ($quantity <= 0 || $productId <= 0 || $customerId <= 0) {
            continue;
        }
        $customerName = (string)($line['customer_name'] ?? ('#' . $customerId));
        $productName = (string)($line['product_name'] ?? ('#' . $productId));
        $route = $routesByCustomer[$customerId] ?? null;
        $driverName = is_array($route) ? (string)($route['driver_name'] ?? '') : '';
        $driverId = is_array($route) ? (int)($route['driver_id'] ?? 0) : 0;
        $standingFallback = is_array($route) && (($route['source'] ?? '') === 'standing');
        $pileKind = bakery_baker_day_customer_pile($customerName);
        if (!isset($customers[$customerId])) {
            $customers[$customerId] = [
                'customer_id' => $customerId,
                'customer_name' => $customerName,
                'zone' => (string)($line['customer_zone'] ?? ''),
                'driver_id' => $driverId,
                'driver_name' => $driverName,
                'pile_kind' => $pileKind,
                'standing_fallback' => $standingFallback,
                'quantity' => 0,
                'products' => [],
            ];
        }
        $customers[$customerId]['quantity'] += $quantity;
        $customers[$customerId]['products'][] = [
            'product_id' => $productId,
            'product_name' => $productName,
            'quantity' => $quantity,
            'line_key' => bakery_pack_line_key($customerId, $productId),
        ];
    }
    $out = array_values($customers);
    usort($out, static function (array $a, array $b): int {
        return strcasecmp((string)$a['customer_name'], (string)$b['customer_name']);
    });
    foreach ($out as &$cust) {
        usort($cust['products'], static function (array $a, array $b): int {
            return strcasecmp((string)$a['product_name'], (string)$b['product_name']);
        });
    }
    unset($cust);
    return $out;
}

/**
 * Full inventory snapshot per product for a delivery date.
 *
 * @return array<int,array{produced:int,available:int,loaded:int}>
 */
function bakery_baker_day_inventory(PDO $db, string $date): array
{
    if (!table_exists($db, 'product_inventory_days')) {
        return [];
    }
    $stmt = $db->prepare(
        'SELECT product_id,
                COALESCE(produced_quantity, 0) AS produced_quantity,
                COALESCE(available_quantity, 0) AS available_quantity,
                COALESCE(loaded_quantity, 0) AS loaded_quantity
         FROM product_inventory_days
         WHERE delivery_date = ?'
    );
    $stmt->execute([$date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = [
            'produced' => (int)$row['produced_quantity'],
            'available' => (int)$row['available_quantity'],
            'loaded' => (int)$row['loaded_quantity'],
        ];
    }
    return $out;
}

/**
 * @return array<int,int>
 */
function bakery_baker_day_produced(PDO $db, string $date): array
{
    if (!table_exists($db, 'product_inventory_days')) {
        return [];
    }
    $stmt = $db->prepare(
        'SELECT product_id, produced_quantity
         FROM product_inventory_days
         WHERE delivery_date = ?'
    );
    $stmt->execute([$date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = (int)$row['produced_quantity'];
    }
    return $out;
}

/**
 * @return list<array{id:int,order_text:string,customer_name:string,status:string}>
 */
function bakery_baker_day_capp_counter(PDO $db, string $date): array
{
    if (!table_exists($db, 'counter_orders')) {
        return [];
    }
    $stmt = $db->prepare(
        "SELECT id, order_text, customer_name, status
         FROM counter_orders
         WHERE pickup_place = 'capp' AND pickup_date = ?
         ORDER BY id"
    );
    $stmt->execute([$date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $text = trim((string)($row['order_text'] ?? ''));
        if (strlen($text) > 160) {
            $text = substr($text, 0, 157) . '...';
        }
        $out[] = [
            'id' => (int)$row['id'],
            'order_text' => $text,
            'customer_name' => trim((string)($row['customer_name'] ?? '')),
            'status' => (string)($row['status'] ?? ''),
        ];
    }
    return $out;
}

/**
 * @param list<array<string,mixed>> $batches
 * @return list<array{id:int,name:string}>
 */
function bakery_baker_day_addable_doughs(PDO $db, array $batches): array
{
    $onDay = [];
    foreach ($batches as $batch) {
        $doughId = (int)($batch['dough_type_id'] ?? 0);
        if ($doughId > 0) {
            $onDay[$doughId] = true;
        }
    }
    $stmt = $db->query(
        'SELECT dt.id, dt.name
         FROM dough_types dt
         WHERE EXISTS (
             SELECT 1 FROM formula_ingredients fi WHERE fi.dough_type_id = dt.id
         )
         ORDER BY dt.name'
    );
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        if ($id <= 0 || isset($onDay[$id])) {
            continue;
        }
        $out[] = ['id' => $id, 'name' => (string)$row['name']];
    }
    return $out;
}

/**
 * @return array<int,int>
 */
function bakery_baker_day_standard_batch_quantities(PDO $db, int $doughTypeId): array
{
    if ($doughTypeId <= 0) {
        return [];
    }
    $active = '';
    if (function_exists('column_exists') && column_exists($db, 'products', 'is_active')) {
        $active = ' AND COALESCE(p.is_active, 1) = 1';
    }
    $stmt = $db->prepare(
        "SELECT p.id, p.weight_grams
         FROM products p
         WHERE p.dough_type_id = ? {$active}
         ORDER BY p.id"
    );
    $stmt->execute([$doughTypeId]);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($products === []) {
        return [];
    }
    $structures = bakery_formula_structure_load_map($db, [$doughTypeId]);
    $structure = $structures[$doughTypeId] ?? bakery_formula_normalize_structure([]);
    $pieces = $structure['pieces_per_batch'] ?? null;
    $grams = $structure['standard_batch_dough_grams'] ?? null;
    $ids = [];
    $weights = [];
    foreach ($products as $product) {
        $id = (int)$product['id'];
        $ids[] = $id;
        $weight = (int)($product['weight_grams'] ?? 0);
        if ($weight > 0) {
            $weights[$id] = $weight;
        }
    }
    if (($pieces === null || (float)$pieces <= 0) && $grams !== null && (float)$grams > 0 && $weights !== []) {
        $average = array_sum($weights) / count($weights);
        $pieces = $average > 0 ? (int)round((float)$grams / $average) : null;
    }
    $total = ($pieces !== null && (float)$pieces > 0) ? (int)round((float)$pieces) : count($ids);
    if ($total < 1) {
        $total = count($ids);
    }
    return bakery_baker_day_distribute($ids, $total);
}

/**
 * @param array<string,mixed> $bakeList
 * @param array<int,int> $working
 * @return array{matches:bool,committed:bool,juan_pieces:int,draft_pieces:int,delta:int}
 */
function bakery_baker_day_status(array $bakeList, array $working): array
{
    $juan = [];
    foreach ($bakeList['items'] ?? [] as $item) {
        $juan[(int)$item['product_id']] = (int)$item['bake_quantity'];
    }
    $ids = array_unique(array_merge(array_keys($juan), array_keys($working)));
    $matches = true;
    foreach ($ids as $id) {
        if ((int)($juan[$id] ?? 0) !== (int)($working[$id] ?? 0)) {
            $matches = false;
            break;
        }
    }
    $juanPieces = 0;
    foreach ($juan as $quantity) {
        $juanPieces += max(0, (int)$quantity);
    }
    $draftPieces = 0;
    foreach ($working as $quantity) {
        $draftPieces += max(0, (int)$quantity);
    }
    return [
        'matches' => $matches,
        'committed' => !empty($bakeList['committed']),
        'juan_pieces' => $juanPieces,
        'draft_pieces' => $draftPieces,
        'delta' => $draftPieces - $juanPieces,
    ];
}

/**
 * @return array{
 *   date:string,
 *   batches:list<array<string,mixed>>,
 *   starter_feedings:array,
 *   pull:list<array{name:string,unit:string,grams:float}>,
 *   addable:list<array{id:int,name:string}>,
 *   pack:list<array<string,mixed>>,
 *   produced:array<int,int>,
 *   counter:list<array<string,mixed>>,
 *   status:array{matches:bool,committed:bool,juan_pieces:int,draft_pieces:int,delta:int},
 *   working:array<int,int>
 * }
 */
function bakery_baker_day_view(PDO $db, string $date, ?array $bakerProductIds = null, bool $useDraftOverlay = true): array
{
    bakery_baker_day_preload_bake_lists($db, $date);
    $juan = bakery_baker_day_bake_list($db, $date);
    $workingAll = bakery_baker_day_working_quantities($db, $date);
    $juanQuantities = [];
    $demandByProduct = [];
    foreach ($juan['items'] ?? [] as $item) {
        $pid = (int)$item['product_id'];
        $juanQuantities[$pid] = max(0, (int)$item['bake_quantity']);
        $demandByProduct[$pid] = max(0, (int)$item['demand_quantity']);
    }
    $activeQuantities = $useDraftOverlay ? $workingAll : $juanQuantities;
    $working = $workingAll;
    if (is_array($bakerProductIds)) {
        $allowed = array_flip($bakerProductIds);
        $working = array_intersect_key($working, $allowed);
        $activeQuantities = array_intersect_key($activeQuantities, $allowed);
    }

    $lines = bakery_operating_demand_lines($db, $date);
    if (is_array($bakerProductIds)) {
        $allowed = array_flip($bakerProductIds);
        $lines = array_values(array_filter($lines, static function ($row) use ($allowed): bool {
            return is_array($row) && isset($allowed[(int)($row['product_id'] ?? 0)]);
        }));
    }
    $orderedByProduct = [];
    $stopsCountByProduct = [];
    $allLineKeys = [];
    foreach ($lines as $line) {
        $pid = (int)($line['product_id'] ?? 0);
        $cid = (int)($line['customer_id'] ?? 0);
        $qty = (int)($line['quantity'] ?? 0);
        if ($pid <= 0 || $qty <= 0) {
            continue;
        }
        $orderedByProduct[$pid] = ($orderedByProduct[$pid] ?? 0) + $qty;
        if ($cid > 0) {
            $stopsCountByProduct[$pid][$cid] = true;
            $allLineKeys[bakery_pack_line_key($cid, $pid)] = true;
        }
    }

    $inventory = bakery_baker_day_inventory($db, $date);
    $produced = [];
    foreach ($inventory as $pid => $invRow) {
        $produced[(int)$pid] = (int)$invRow['produced'];
    }

    $sheet = bakery_baker_mix_sheet($db, $date, $bakerProductIds, $activeQuantities);
    $sheet['batches'] = bakery_baker_day_localize_ingredient_names($db, is_array($sheet['batches'] ?? null) ? $sheet['batches'] : []);
    $batches = [];
    $targetUnits = 0;
    $madeUnits = 0;
    $leftUnits = 0;
    $completeProducts = 0;
    $totalProducts = 0;

    foreach ($sheet['batches'] as $batch) {
        if ((int)($batch['planned_units'] ?? 0) <= 0) {
            continue;
        }
        $batch['displayed_batches'] = bakery_baker_day_displayed_batches($batch);
        $doughMade = 0;
        $doughLeft = 0;
        $doughCompleteCount = 0;
        foreach ($batch['products'] as &$prod) {
            $pid = (int)$prod['product_id'];
            $plannedQty = max(0, (int)$prod['planned_quantity']);
            $madeQty = max(0, (int)($produced[$pid] ?? 0));
            $remQty = max(0, $plannedQty - $madeQty);
            $yield = function_exists('bakery_pack_product_yield') ? bakery_pack_product_yield($db, $pid) : null;
            $pcsPerTray = 0;
            if (is_array($yield) && strtolower((string)($yield['input_unit'] ?? '')) === 'tray') {
                $pcsPerTray = (int)round((float)($yield['pieces_per_input'] ?? $yield['pieces_per_tray'] ?? 0));
            }
            $trayHint = null;
            if ($pcsPerTray > 1 && $remQty > 0) {
                $trayHint = [
                    'trays' => intdiv($remQty, $pcsPerTray),
                    'loose' => $remQty % $pcsPerTray,
                    'pieces_per_tray' => $pcsPerTray,
                ];
            }
            $state = $remQty === 0 && $plannedQty > 0 ? 'complete' : ($madeQty > 0 ? 'partial' : 'pending');
            $prod['made_quantity'] = $madeQty;
            $prod['remaining_quantity'] = $remQty;
            $prod['ordered_quantity'] = (int)($orderedByProduct[$pid] ?? ($demandByProduct[$pid] ?? 0));
            $prod['stops_count'] = isset($stopsCountByProduct[$pid]) ? count($stopsCountByProduct[$pid]) : 0;
            $prod['pieces_per_tray'] = $pcsPerTray;
            $prod['tray_hint'] = $trayHint;
            $prod['completion_state'] = $state;
            $prod['make_ahead_text'] = '';
            $prod['bake_split_text'] = '';
            $prod['short_flag'] = false;

            if ($plannedQty > 0) {
                $totalProducts++;
                if ($remQty === 0) {
                    $completeProducts++;
                    $doughCompleteCount++;
                }
            }
            $targetUnits += $plannedQty;
            $madeUnits += min($madeQty, $plannedQty);
            $leftUnits += $remQty;
            $doughMade += min($madeQty, $plannedQty);
            $doughLeft += $remQty;
        }
        unset($prod);
        $batch['made_units'] = $doughMade;
        $batch['left_units'] = $doughLeft;
        $batch['complete_products'] = $doughCompleteCount;
        $batch['completion_state'] = ($doughLeft === 0 && (int)$batch['planned_units'] > 0)
            ? 'complete'
            : ($doughMade > 0 ? 'partial' : 'pending');
        $batches[] = $batch;
    }

    $routesByCustomer = bakery_baker_day_customer_routes($db, $date);
    $pack = bakery_baker_day_pack_products($lines, $routesByCustomer);
    $packCustomers = bakery_baker_day_pack_customers($lines, $routesByCustomer);

    $packProgressReady = bakery_pack_progress_ready($db);
    $checkedMap = [];
    if ($packProgressReady && $allLineKeys !== []) {
        $chkStmt = $db->prepare('SELECT line_key FROM pack_progress WHERE pack_date = ?');
        $chkStmt->execute([$date]);
        foreach ($chkStmt->fetchAll(PDO::FETCH_COLUMN) as $lk) {
            $lk = (string)$lk;
            if (isset($allLineKeys[$lk])) {
                $checkedMap[$lk] = true;
            }
        }
    }
    $checkedCount = count($checkedMap);
    $totalPackLines = count($allLineKeys);

    $addable = bakery_baker_day_addable_doughs($db, $batches);
    if (is_array($bakerProductIds) && $addable !== []) {
        $doughIds = [];
        if ($bakerProductIds !== []) {
            $placeholders = implode(',', array_fill(0, count($bakerProductIds), '?'));
            $doughStmt = $db->prepare("SELECT DISTINCT dough_type_id FROM products WHERE id IN ($placeholders)");
            $doughStmt->execute(array_values($bakerProductIds));
            foreach ($doughStmt->fetchAll(PDO::FETCH_COLUMN) as $doughId) {
                $doughIds[(int)$doughId] = true;
            }
        }
        $addable = array_values(array_filter($addable, static function (array $dough) use ($doughIds): bool {
            return isset($doughIds[(int)$dough['id']]);
        }));
    }

    $commitDiff = !empty($juan['committed']) ? bakery_production_commit_diff($db, $date) : [];
    if (is_array($bakerProductIds) && $commitDiff !== []) {
        $allowed = array_flip($bakerProductIds);
        $commitDiff = array_values(array_filter(
            $commitDiff,
            static fn(array $r): bool => isset($allowed[(int)$r['product_id']])
        ));
    }

    $juanScoped = $juan;
    if (is_array($bakerProductIds)) {
        $allowed = array_flip($bakerProductIds);
        $juanScoped['items'] = array_values(array_filter(
            $juan['items'] ?? [],
            static fn(array $it): bool => isset($allowed[(int)$it['product_id']])
        ));
    }
    $makeAheadByProduct = [];
    $makeAheadNotes = [];
    $makeAheadIds = [];
    foreach ($juanScoped['items'] ?? [] as $aheadItem) {
        $aheadText = bakery_baker_day_make_ahead_text($aheadItem);
        if ($aheadText === '') {
            continue;
        }
        $aheadPid = (int)($aheadItem['product_id'] ?? 0);
        $makeAheadByProduct[$aheadPid] = $aheadText;
        $makeAheadIds[] = $aheadPid;
        $makeAheadNotes[] = [
            'product_id' => $aheadPid,
            'product_name' => '',
            'text' => $aheadText,
            'made_on' => $aheadItem['made_on'] ?? null,
        ];
    }
    if ($makeAheadIds !== [] && table_exists($db, 'products')) {
        $placeholders = implode(',', array_fill(0, count($makeAheadIds), '?'));
        $nameStmt = $db->prepare("SELECT id, name FROM products WHERE id IN ($placeholders)");
        $nameStmt->execute($makeAheadIds);
        $aheadNames = [];
        foreach ($nameStmt->fetchAll(PDO::FETCH_ASSOC) as $nameRow) {
            $aheadNames[(int)$nameRow['id']] = (string)$nameRow['name'];
        }
        foreach ($makeAheadNotes as &$aheadNote) {
            $aheadNote['product_name'] = (string)($aheadNames[(int)$aheadNote['product_id']] ?? '');
        }
        unset($aheadNote);
    }
    foreach ($batches as &$batchForAhead) {
        foreach ($batchForAhead['products'] as &$prodForAhead) {
            $prodForAhead['make_ahead_text'] = (string)($makeAheadByProduct[(int)$prodForAhead['product_id']] ?? '');
        }
        unset($prodForAhead);
    }
    unset($batchForAhead);

    $bakeSplits = bakery_baker_day_bake_splits($db, $date, $juanScoped, $bakerProductIds, $batches);
    $shortageIds = bakery_baker_day_shortage_ids($db, $date, $bakerProductIds);
    $todayYmd = (new DateTimeImmutable('now', bakery_baker_day_zone()))->format('Y-m-d');
    foreach ($batches as &$batchForSplit) {
        foreach ($batchForSplit['products'] as &$prodForSplit) {
            $splitPid = (int)$prodForSplit['product_id'];
            $prodForSplit['bake_split_text'] = (string)($bakeSplits[$splitPid]['text'] ?? '');
            $prodForSplit['short_flag'] = isset($shortageIds[$splitPid])
                && bakery_baker_day_short_has_evidence($prodForSplit, $date, $todayYmd);
        }
        unset($prodForSplit);
    }
    unset($batchForSplit);

    $cycle = function_exists('bakery_production_cycle_window')
        ? bakery_production_cycle_window($db, $date, $bakerProductIds)
        : ['selected_date' => $date, 'home_delivery_date' => $date, 'bake_dates' => [], 'families' => [], 'days' => []];

    return [
        'date' => $date,
        'batches' => $batches,
        'starter_feedings' => is_array($sheet['starter_feedings'] ?? null) ? $sheet['starter_feedings'] : [],
        'pull' => bakery_baker_day_pull_list($batches),
        'addable' => $addable,
        'pack' => $pack,
        'pack_customers' => $packCustomers,
        'pack_progress' => [
            'ready' => $packProgressReady,
            'checked_map' => $checkedMap,
            'checked_count' => $checkedCount,
            'total_lines' => $totalPackLines,
            'percent' => $totalPackLines > 0 ? (int)round(($checkedCount / $totalPackLines) * 100) : 0,
            'all_line_keys' => array_keys($allLineKeys),
        ],
        'produced' => $produced,
        'inventory' => $inventory,
        'progress' => [
            'target_units' => $targetUnits,
            'made_units' => $madeUnits,
            'left_units' => $leftUnits,
            'complete_products' => $completeProducts,
            'total_products' => $totalProducts,
            'percent' => $targetUnits > 0 ? (int)round(($madeUnits / $targetUnits) * 100) : 0,
            'all_complete' => $targetUnits > 0 && $leftUnits === 0,
        ],
        'cycle' => $cycle,
        'bake_list' => $juanScoped,
        'make_ahead_notes' => $makeAheadNotes,
        'commit_diff' => $commitDiff,
        'counter' => bakery_baker_day_capp_counter($db, $date),
        'status' => bakery_baker_day_status($juanScoped, $working),
        'working' => $activeQuantities,
        'draft_working' => $working,
        'bake_splits' => $bakeSplits,
        'shortage_ids' => $shortageIds,
        'by_when' => bakery_baker_day_by_when($db, $date),
        'holidays' => bakery_baker_day_bake_holidays($date, $bakeSplits),
    ];
}

/**
 * Plan edits on Baker Day stay with the administrator, same as Publish.
 * Managers do not open this screen. A baker POST is refused before any plan row is written.
 */
function bakery_baker_day_require_plan_editor(): void
{
    $user = function_exists('bakery_current_user') ? bakery_current_user() : null;
    $role = is_array($user) ? (string)($user['role_slug'] ?? '') : '';
    if ($role !== 'administrator') {
        throw new RuntimeException(bakery_baker_day_label('baker_day.plan_admin_only', [], 'Changing the bake stays with the admin.', 'Cambiar el horneado se queda con el admin.'));
    }
}

function bakery_baker_day_guard_products(array $productIds, ?array $allowedProductIds): void
{
    if ($allowedProductIds === null) {
        return;
    }
    $allowed = array_flip($allowedProductIds);
    foreach ($productIds as $productId) {
        if (!isset($allowed[(int)$productId])) {
            throw new InvalidArgumentException(bakery_t('baker_day.error_dough_not_on_sheet'));
        }
    }
}

function bakery_baker_day_apply_batches(PDO $db, string $date, int $doughTypeId, float $newBatches, ?int $userId, ?array $allowedProductIds = null): void
{
    bakery_baker_day_require_plan_editor();
    if ($doughTypeId <= 0) {
        throw new InvalidArgumentException(bakery_t('baker_day.error_choose_dough'));
    }
    $newBatches = bakery_baker_day_normalize_batches($newBatches);
    $working = bakery_baker_day_working_quantities($db, $date);
    $sheet = bakery_baker_mix_sheet($db, $date, null, $working);
    $batch = null;
    foreach ($sheet['batches'] as $candidate) {
        if ((int)($candidate['dough_type_id'] ?? 0) === $doughTypeId) {
            $batch = $candidate;
            break;
        }
    }
    if ($batch === null) {
        throw new InvalidArgumentException(bakery_t('baker_day.error_dough_not_on_day'));
    }
    $current = [];
    foreach ($batch['products'] as $product) {
        $current[(int)$product['product_id']] = (int)$product['planned_quantity'];
    }
    bakery_baker_day_guard_products(array_keys($current), $allowedProductIds);
    $pieces = $batch['batch_math']['pieces_per_batch'] ?? null;
    $scaled = bakery_baker_day_scale_quantities(
        $current,
        $newBatches,
        bakery_baker_day_displayed_batches($batch),
        ($pieces !== null && (float)$pieces > 0) ? (float)$pieces : null
    );
    bakery_baker_day_save_products($db, $date, $scaled, $userId);
}

function bakery_baker_day_apply_shape(PDO $db, string $date, int $productId, int $quantity, ?int $userId, ?array $allowedProductIds = null): void
{
    bakery_baker_day_require_plan_editor();
    if ($productId <= 0 || $quantity < 0) {
        throw new InvalidArgumentException(bakery_t('baker_day.error_piece_counts'));
    }
    bakery_baker_day_guard_products([$productId], $allowedProductIds);
    bakery_baker_day_save_products($db, $date, [$productId => $quantity], $userId);
}

function bakery_baker_day_add_dough(PDO $db, string $date, int $doughTypeId, ?int $userId, ?array $allowedProductIds = null): void
{
    bakery_baker_day_require_plan_editor();
    $quantities = bakery_baker_day_standard_batch_quantities($db, $doughTypeId);
    if ($quantities === []) {
        throw new InvalidArgumentException(bakery_t('baker_day.error_dough_no_products'));
    }
    bakery_baker_day_guard_products(array_keys($quantities), $allowedProductIds);
    bakery_baker_day_save_products($db, $date, $quantities, $userId);
}

/**
 * Write the full screen (draft over the bake Juan sees) and commit it.
 *
 * @return array{products_count:int,units_count:int,delivery_date:string}
 */
function bakery_baker_day_publish(PDO $db, string $date, ?int $userId): array
{
    $working = bakery_baker_day_working_quantities($db, $date);
    $planned = [];
    foreach ($working as $productId => $quantity) {
        $productId = (int)$productId;
        if ($productId <= 0) {
            continue;
        }
        $planned[$productId] = max(0, (int)$quantity);
    }
    if ($planned === []) {
        throw new RuntimeException(bakery_t('baker_day.error_nothing_to_publish'));
    }
    if (table_exists($db, 'production_plan_items')) {
        $existing = bakery_production_plan_draft_quantities($db, $date);
        $drop = [];
        foreach ($existing as $productId => $quantity) {
            if (!array_key_exists((int)$productId, $planned)) {
                $drop[] = (int)$productId;
            }
        }
        if ($drop !== []) {
            $placeholders = implode(',', array_fill(0, count($drop), '?'));
            $delete = $db->prepare(
                "DELETE FROM production_plan_items WHERE delivery_date = ? AND product_id IN ($placeholders)"
            );
            $delete->execute(array_merge([$date], $drop));
        }
    }
    bakery_baker_day_save_products($db, $date, $planned, $userId);
    $committed = bakery_production_plan_commit($db, $date, $userId);
    bakery_baker_day_forget_bake_lists();
    return $committed;
}

/**
 * Confirm produced units (and optional waste) for one product from Baker Day.
 *
 * @return array{saved_units:int,saved_waste:int,produced_now:int}
 */
function bakery_baker_day_confirm_product(
    PDO $db,
    string $date,
    int $productId,
    int $quantity,
    ?int $expectedProduced = null,
    int $waste = 0,
    ?array $allowedProductIds = null
): array {
    if (!bakery_inventory_ready($db)) {
        throw new RuntimeException(bakery_t('production.error_inventory_baker'));
    }
    if ($productId <= 0 || $quantity < 0 || $waste < 0 || ($quantity + $waste) <= 0) {
        throw new InvalidArgumentException(bakery_t('production.error_enter_units'));
    }
    bakery_baker_day_guard_products([$productId], $allowedProductIds);
    $ownTx = !$db->inTransaction();
    if ($ownTx) {
        $db->beginTransaction();
    }
    try {
        bakery_inventory_record_production(
            $db,
            $date,
            $productId,
            $quantity,
            'Baker Day confirmed production',
            $expectedProduced,
            $waste
        );
        if ($ownTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    $produced = bakery_baker_day_produced($db, $date);
    return [
        'saved_units' => $quantity,
        'saved_waste' => $waste,
        'produced_now' => (int)($produced[$productId] ?? 0),
    ];
}

/**
 * Confirm remaining units for every product in one dough batch on Baker Day.
 *
 * @param array<int|string,int|string> $expectedByProduct
 * @return array{saved_units:int,products:int}
 */
function bakery_baker_day_confirm_dough(
    PDO $db,
    string $date,
    int $doughTypeId,
    array $expectedByProduct = [],
    ?array $allowedProductIds = null,
    bool $useDraftOverlay = false
): array {
    if (!bakery_inventory_ready($db)) {
        throw new RuntimeException(bakery_t('production.error_inventory_baker'));
    }
    if ($doughTypeId <= 0) {
        throw new InvalidArgumentException(bakery_t('baker_day.error_choose_dough'));
    }
    $view = bakery_baker_day_view($db, $date, $allowedProductIds, $useDraftOverlay);
    $targetBatch = null;
    foreach ($view['batches'] as $batch) {
        if ((int)($batch['dough_type_id'] ?? 0) === $doughTypeId) {
            $targetBatch = $batch;
            break;
        }
    }
    if ($targetBatch === null) {
        throw new InvalidArgumentException(bakery_t('baker_day.error_dough_not_on_day'));
    }

    $savedUnits = 0;
    $savedProducts = 0;
    $ownTx = !$db->inTransaction();
    if ($ownTx) {
        $db->beginTransaction();
    }
    try {
        foreach ($targetBatch['products'] as $product) {
            $pid = (int)$product['product_id'];
            $rem = max(0, (int)($product['remaining_quantity'] ?? 0));
            if ($pid <= 0 || $rem <= 0) {
                continue;
            }
            bakery_baker_day_guard_products([$pid], $allowedProductIds);
            $expected = array_key_exists($pid, $expectedByProduct)
                ? (int)$expectedByProduct[$pid]
                : (array_key_exists((string)$pid, $expectedByProduct) ? (int)$expectedByProduct[(string)$pid] : (int)($product['made_quantity'] ?? 0));
            bakery_inventory_record_production(
                $db,
                $date,
                $pid,
                $rem,
                'Baker Day confirmed dough batch',
                $expected,
                0
            );
            $savedUnits += $rem;
            $savedProducts++;
        }
        if ($ownTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return [
        'saved_units' => $savedUnits,
        'products' => $savedProducts,
    ];
}

/**
 * Confirm all remaining unproduced targets across the Baker Day sheet (or ordered demand fallback).
 *
 * @return array{saved_units:int,products:int}
 */
function bakery_baker_day_confirm_all_remaining(
    PDO $db,
    string $date,
    ?array $allowedProductIds = null,
    bool $useDraftOverlay = false
): array {
    if (!bakery_inventory_ready($db)) {
        throw new RuntimeException(bakery_t('production.error_inventory_baker'));
    }
    $view = bakery_baker_day_view($db, $date, $allowedProductIds, $useDraftOverlay);
    $targets = [];
    foreach ($view['batches'] as $batch) {
        foreach ($batch['products'] as $product) {
            $pid = (int)$product['product_id'];
            $planned = max(0, (int)($product['planned_quantity'] ?? 0));
            if ($pid > 0 && $planned > 0) {
                $targets[$pid] = $planned;
            }
        }
    }
    // Only fall back to pack demand on uncommitted dates for products without a dough batch.
    if (empty($view['bake_list']['committed'])) {
        foreach ($view['pack'] as $packProd) {
            $pid = (int)($packProd['product_id'] ?? 0);
            $ordered = max(0, (int)($packProd['ordered'] ?? 0));
            if ($pid > 0 && $ordered > 0 && !isset($targets[$pid])) {
                $targets[$pid] = $ordered;
            }
        }
    }
    if ($targets === []) {
        return ['saved_units' => 0, 'products' => 0];
    }
    bakery_baker_day_guard_products(array_keys($targets), $allowedProductIds);
    $summary = bakery_inventory_backfill_day_production(
        $db,
        $date,
        $targets,
        'Baker Day confirmed all remaining'
    );
    return [
        'saved_units' => (int)$summary['added_produced'],
        'products' => (int)$summary['updated'],
    ];
}

/**
 * Correct exact produced count for one product on Baker Day.
 *
 * @return array{changed:bool,product_id:int,produced_was:int,produced_now:int,available_now:int,delta:int}
 */
function bakery_baker_day_set_produced(
    PDO $db,
    string $date,
    int $productId,
    int $actualProduced,
    ?int $expectedProduced = null,
    ?array $allowedProductIds = null
): array {
    if (!bakery_inventory_ready($db)) {
        throw new RuntimeException(bakery_t('production.error_inventory_baker'));
    }
    if ($productId <= 0 || $actualProduced < 0) {
        throw new InvalidArgumentException(bakery_t('production.error_enter_units'));
    }
    bakery_baker_day_guard_products([$productId], $allowedProductIds);
    return bakery_inventory_set_produced_quantity(
        $db,
        $date,
        $productId,
        $actualProduced,
        'Baker Day corrected total made',
        $expectedProduced
    );
}

/**
 * @return array<string,array<string,mixed>>
 */
function &bakery_baker_day_bake_list_cache(): array
{
    static $cache = [];
    return $cache;
}

function bakery_baker_day_bake_list(PDO $db, string $date): array
{
    $cache = &bakery_baker_day_bake_list_cache();
    if (!isset($cache[$date])) {
        $cache[$date] = bakery_production_bake_list($db, $date);
    }
    return $cache[$date];
}

function bakery_baker_day_forget_bake_lists(): void
{
    $cache = &bakery_baker_day_bake_list_cache();
    $cache = [];
}

/**
 * Load bake lists for every delivery day this bake covers, before the cycle
 * window asks for the same lists again.
 */
function bakery_baker_day_preload_bake_lists(PDO $db, string $deliveryDate): void
{
    foreach (bakery_baker_day_bake_cover_dates($deliveryDate) as $coverDate) {
        bakery_baker_day_bake_list($db, $coverDate);
    }
}

/**
 * Delivery dates in the bake that feeds this sheet.
 *
 * @return list<string>
 */
function bakery_baker_day_bake_cover_dates(string $deliveryDate): array
{
    $dates = [];
    foreach (bakery_production_cadence_delivery_legs($deliveryDate) as $leg) {
        foreach ($leg['cover_dates'] as $coverDate) {
            $dates[(string)$coverDate] = true;
        }
    }
    if ($dates === []) {
        $dates[$deliveryDate] = true;
    }
    $out = array_keys($dates);
    sort($out);
    return $out;
}

/**
 * Per-product bake total and the delivery-day split, from bake lists and
 * make-ahead helpers. Does not recompute demand.
 *
 * @param array<string,mixed> $bakeList
 * @return array<int,array{text:string,total:int,parts:list<array{date:string,label:string,quantity:int}>,cover_dates:list<string>}>
 */
function bakery_baker_day_bake_splits(PDO $db, string $deliveryDate, array $bakeList, ?array $bakerProductIds = null, array $batches = []): array
{
    $allowed = is_array($bakerProductIds) ? array_flip($bakerProductIds) : null;
    $lineByProduct = [];
    foreach ($batches as $batch) {
        $lineName = (string)($batch['product_line_name'] ?? '');
        foreach ($batch['products'] ?? [] as $product) {
            $lineByProduct[(int)($product['product_id'] ?? 0)] = $lineName;
        }
    }

    $short = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $out = [];
    foreach ($bakeList['items'] ?? [] as $item) {
        $pid = (int)($item['product_id'] ?? 0);
        if ($pid <= 0 || ($allowed !== null && !isset($allowed[$pid]))) {
            continue;
        }
        $parts = [];
        $coverDates = [];
        $aheadCover = is_array($item['ahead_cover_dates'] ?? null) ? $item['ahead_cover_dates'] : [];
        $aheadByDate = is_array($item['ahead_by_date'] ?? null) ? $item['ahead_by_date'] : [];
        if ((int)($item['make_ahead_days'] ?? 0) > 0 && count($aheadCover) > 1) {
            $coverDates = array_values($aheadCover);
            foreach ($coverDates as $coverDate) {
                $parts[] = [
                    'date' => (string)$coverDate,
                    'label' => bakery_baker_day_short_day((string)$coverDate, $short),
                    'quantity' => (int)($aheadByDate[$coverDate] ?? 0),
                ];
            }
        } else {
            $family = bakery_production_cadence_family($lineByProduct[$pid] ?? '');
            $bakeDate = bakery_production_cadence_bake_date_for_delivery($family, $deliveryDate);
            $coverDates = $bakeDate ? bakery_production_cadence_cover_dates($family, $bakeDate) : [$deliveryDate];
            if ($coverDates === []) {
                $coverDates = [$deliveryDate];
            }
            foreach ($coverDates as $coverDate) {
                $dayList = bakery_baker_day_bake_list($db, (string)$coverDate);
                $qty = 0;
                foreach ($dayList['items'] ?? [] as $dayItem) {
                    if ((int)($dayItem['product_id'] ?? 0) === $pid) {
                        $qty = (int)($dayItem['bake_quantity'] ?? 0);
                        break;
                    }
                }
                $parts[] = [
                    'date' => (string)$coverDate,
                    'label' => bakery_baker_day_short_day((string)$coverDate, $short),
                    'quantity' => $qty,
                ];
            }
        }
        if (count($parts) <= 1) {
            continue;
        }
        $total = 0;
        $bits = [];
        foreach ($parts as $part) {
            $total += (int)$part['quantity'];
            $bits[] = $part['label'] . ' ' . (int)$part['quantity'];
        }
        $out[$pid] = [
            'text' => implode(' + ', $bits) . ' = ' . $total,
            'total' => $total,
            'parts' => $parts,
            'cover_dates' => $coverDates,
        ];
    }
    return $out;
}

/**
 * @param array<int,string> $short
 */
function bakery_baker_day_short_day(string $date, array $short): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $weekday = $parsed instanceof DateTimeImmutable ? (int)$parsed->format('N') : 0;
    return (string)($short[$weekday] ?? $date);
}

/**
 * The red "Short?" flag on a baker card needs proof that the bake fell short.
 * Before anything is made, a missing or empty stock row is not a shortage:
 * the "orders need N more" tag already covers a plan below orders.
 * Flag only while made still trails the orders and either the bake is
 * finished (pieces recorded and made reaches the target) or the delivery day
 * has come. A past or current delivery day is proof on its own, even when
 * nothing was recorded.
 *
 * @param array<string,mixed> $product
 */
function bakery_baker_day_short_has_evidence(array $product, string $date, string $todayYmd): bool
{
    $made = (int)($product['made_quantity'] ?? 0);
    $planned = (int)($product['planned_quantity'] ?? 0);
    $ordered = (int)($product['ordered_quantity'] ?? 0);
    if ($ordered <= 0 || $made >= $ordered) {
        return false;
    }
    $bakeFinished = $made > 0 && $planned > 0 && $made >= $planned;
    $deliveryDayReached = $date !== '' && $date <= $todayYmd;
    return $bakeFinished || $deliveryDayReached;
}

/**
 * Product ids the existing shortage handler marks short for this date.
 *
 * @return array<int,true>
 */
function bakery_baker_day_shortage_ids(PDO $db, string $date, ?array $bakerProductIds = null): array
{
    if (!function_exists('bakery_exception_desk_product_shortages')) {
        return [];
    }
    $ids = [];
    foreach (bakery_exception_desk_product_shortages($db, $date, $bakerProductIds) as $row) {
        $pid = (int)($row['product_id'] ?? 0);
        if ($pid > 0) {
            $ids[$pid] = true;
        }
    }
    return $ids;
}

/**
 * Median first driver clock-in over the last 4 same weekdays, plus route_start
 * when that setting is stored. Null when there is no clock-in data.
 *
 * @return array{median_label:string,route_start_label:string,sample_days:int}|null
 */
function bakery_baker_day_by_when(PDO $db, string $deliveryDate): ?array
{
    if (!table_exists($db, 'time_clock_punches') || !table_exists($db, 'users')) {
        return null;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $deliveryDate, bakery_baker_day_zone());
    if (!$parsed instanceof DateTimeImmutable || $parsed->format('Y-m-d') !== $deliveryDate) {
        return null;
    }
    $weekday = (int)$parsed->format('N');
    $days = [];
    $cursor = $parsed->modify('-1 day');
    while (count($days) < 4) {
        if ((int)$cursor->format('N') === $weekday) {
            $days[] = $cursor->format('Y-m-d');
        }
        $cursor = $cursor->modify('-1 day');
        if (count($days) === 0 && $cursor < $parsed->modify('-60 days')) {
            break;
        }
    }
    if ($days === []) {
        return null;
    }
    $placeholders = implode(',', array_fill(0, count($days), '?'));
    $driverClause = '0';
    if (column_exists($db, 'users', 'driver_id')) {
        $driverClause = '(u.driver_id IS NOT NULL AND u.driver_id > 0)';
    }
    if (table_exists($db, 'roles') && column_exists($db, 'users', 'role_id')) {
        $driverClause .= " OR EXISTS (SELECT 1 FROM roles r WHERE r.id = u.role_id AND r.slug IN ('driver', 'driver_assistant'))";
    }
    $stmt = $db->prepare(
        "SELECT DATE(p.clock_in_at) AS work_date, MIN(p.clock_in_at) AS first_in
         FROM time_clock_punches p
         INNER JOIN users u ON u.id = p.user_id
         WHERE ($driverClause)
           AND DATE(p.clock_in_at) IN ($placeholders)
         GROUP BY DATE(p.clock_in_at)"
    );
    $stmt->execute($days);
    $minutes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $stamp = (string)($row['first_in'] ?? '');
        $ts = strtotime($stamp);
        if ($ts === false) {
            continue;
        }
        $minutes[] = ((int)date('G', $ts) * 60) + (int)date('i', $ts);
    }
    if ($minutes === []) {
        return null;
    }
    sort($minutes);
    $count = count($minutes);
    $mid = intdiv($count, 2);
    $median = $count % 2 === 1
        ? $minutes[$mid]
        : (int)round(($minutes[$mid - 1] + $minutes[$mid]) / 2);
    $medianStamp = sprintf('2000-01-01 %02d:%02d:00', intdiv($median, 60), $median % 60);
    $medianLabel = function_exists('bakery_locale_time')
        ? bakery_locale_time($medianStamp)
        : sprintf('%d:%02d', intdiv($median, 60), $median % 60);

    $routeLabel = '';
    $routeStart = bakery_baker_day_saved_route_start($db);
    if ($routeStart !== '') {
        $routeLabel = function_exists('bakery_locale_time')
            ? bakery_locale_time('2000-01-01 ' . $routeStart)
            : $routeStart;
    }

    return [
        'median_label' => $medianLabel,
        'route_start_label' => $routeLabel,
        'sample_days' => $count,
        'median_minutes' => $median,
    ];
}

/**
 * Saved route start, or empty when no person-set time is stored.
 * Schema and fixtures seed 08:00:00, so that default is not shown.
 */
function bakery_baker_day_saved_route_start(PDO $db): string
{
    if (!table_exists($db, 'route_load_settings') || !column_exists($db, 'route_load_settings', 'route_start')) {
        return '';
    }
    $row = $db->query('SELECT route_start FROM route_load_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return '';
    }
    $routeStart = trim((string)($row['route_start'] ?? ''));
    if ($routeStart === '') {
        return '';
    }
    $normalized = function_exists('bakery_route_load_normalize_time')
        ? bakery_route_load_normalize_time($routeStart, '')
        : $routeStart;
    if ($normalized === '' || $normalized === '08:00:00') {
        return '';
    }
    return $normalized;
}

/**
 * Holidays that fall on the bake day or a covered delivery day.
 *
 * @param array<int,array<string,mixed>> $bakeSplits
 * @return list<array{date:string,name:string}>
 */
function bakery_baker_day_bake_holidays(string $deliveryDate, array $bakeSplits): array
{
    $dates = [];
    foreach (bakery_production_cadence_delivery_legs($deliveryDate) as $leg) {
        $dates[(string)$leg['bake_date']] = true;
        foreach ($leg['cover_dates'] as $coverDate) {
            $dates[(string)$coverDate] = true;
        }
    }
    foreach ($bakeSplits as $split) {
        foreach ($split['cover_dates'] ?? [] as $coverDate) {
            $dates[(string)$coverDate] = true;
        }
    }
    $dates[$deliveryDate] = true;
    $locale = function_exists('bakery_locale') ? bakery_locale() : 'en';
    $out = [];
    foreach (array_keys($dates) as $date) {
        $holiday = bakery_production_holiday_for_date((string)$date);
        if ($holiday === null) {
            continue;
        }
        $out[] = [
            'date' => (string)$date,
            'name' => $locale === 'es' ? (string)$holiday['name_es'] : (string)$holiday['name_en'],
        ];
    }
    usort($out, static function (array $a, array $b): int {
        return strcmp($a['date'], $b['date']);
    });
    return $out;
}
