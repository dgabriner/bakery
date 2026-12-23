<?php
/**
 * Make-ahead shelf for finished goods.
 *
 * Read-only numbers for products with make_ahead_days > 0, plus an explicit
 * shelf count that writes through bakery_inventory_set_count only.
 * Windows come from includes/production_cadence.php. Nothing auto-adjusts.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/production_cadence.php';
require_once __DIR__ . '/product_inventory.php';
require_once __DIR__ . '/ui.php';
if (!function_exists('bakery_operating_demand_by_product')) {
    require_once __DIR__ . '/demand_review.php';
}

/**
 * Readable English and Spanish copy for inventory.* keys until the
 * integrator adds them to lang/en.php and lang/es.php.
 *
 * @return array<string, array{en:string, es:string}>
 */
function bakery_finished_goods_fallbacks(): array
{
    return [
        'inventory.title' => ['en' => 'Finished goods', 'es' => 'Producto terminado'],
        'inventory.lead' => ['en' => 'See what is on the make-ahead shelf, then count what is there.', 'es' => 'Mira el pan hecho por adelantado y cuenta lo que queda.'],
        'inventory.pickup_link' => ['en' => 'Assign driver pickups', 'es' => 'Asignar cargas de repartidores'],
        'inventory.date_label' => ['en' => 'Day', 'es' => 'Día'],
        'inventory.view_day' => ['en' => 'View day', 'es' => 'Ver día'],
        'inventory.shelf_heading' => ['en' => 'Make-ahead shelf', 'es' => 'Pan hecho por adelantado'],
        'inventory.shelf_empty' => ['en' => 'No make-ahead products yet. Set them in Products.', 'es' => 'Todavía no hay productos por adelantado. Configúralos en Productos.'],
        'inventory.shelf_empty_link' => ['en' => 'Open Products', 'es' => 'Abrir Productos'],
        'inventory.shelf_none_today' => ['en' => 'No make-ahead products sit on the shelf for this day.', 'es' => 'Hoy no hay productos por adelantado en el estante.'],
        'inventory.made' => ['en' => 'Made', 'es' => 'Hecho'],
        'inventory.made_planned' => ['en' => 'Made (planned)', 'es' => 'Hecho (planeado)'],
        'inventory.delivered' => ['en' => 'Delivered so far', 'es' => 'Entregado hasta ahora'],
        'inventory.today_orders' => ['en' => "Today's orders", 'es' => 'Pedidos de hoy'],
        'inventory.left_after_today' => ['en' => 'Left after today', 'es' => 'Queda después de hoy'],
        'inventory.covers_through' => ['en' => 'Covers through :day', 'es' => 'Alcanza hasta el :day'],
        'inventory.count_shelf' => ['en' => 'Count the shelf', 'es' => 'Contar el estante'],
        'inventory.count_shelf_for' => ['en' => 'Shelf count for :product', 'es' => 'Conteo del estante de :product'],
        'inventory.count_save' => ['en' => 'Save count', 'es' => 'Guardar conteo'],
        'inventory.last_count' => ['en' => 'Last count :qty by :who, :when', 'es' => 'Último conteo :qty, :who, :when'],
        'inventory.last_count_none' => ['en' => 'No shelf count yet', 'es' => 'Todavía no hay conteo del estante'],
        'inventory.last_count_someone' => ['en' => 'staff', 'es' => 'el personal'],
        'inventory.other_heading' => ['en' => 'Other products this week', 'es' => 'Otros productos de esta semana'],
        'inventory.other_empty' => ['en' => 'No other products had orders or counts in the last 7 days.', 'es' => 'Ningún otro producto tuvo pedidos o conteos en los últimos 7 días.'],
        'inventory.orders' => ['en' => 'Orders', 'es' => 'Pedidos'],
        'inventory.produced' => ['en' => 'Made', 'es' => 'Hecho'],
        'inventory.loaded' => ['en' => 'Loaded', 'es' => 'Cargado'],
        'inventory.available' => ['en' => 'Available now', 'es' => 'Disponible ahora'],
        'inventory.set_available' => ['en' => 'Set available', 'es' => 'Anotar disponible'],
        'inventory.count_for' => ['en' => 'Available count for :product', 'es' => 'Conteo disponible de :product'],
        'inventory.short' => ['en' => ':qty short', 'es' => 'Faltan :qty'],
        'inventory.covered' => ['en' => 'Covered', 'es' => 'Alcanza'],
        'inventory.count_saved' => ['en' => 'Count saved.', 'es' => 'Conteo guardado.'],
        'inventory.count_unavailable' => ['en' => 'Finished-goods inventory is not set up yet.', 'es' => 'El inventario de producto terminado todavía no está listo.'],
        'inventory.count_invalid' => ['en' => 'Enter a whole number of zero or more.', 'es' => 'Escribe un número entero de cero o más.'],
        'inventory.count_failed' => ['en' => 'The count could not be saved.', 'es' => 'No se pudo guardar el conteo.'],
        'inventory.shelf_count_note' => ['en' => 'Shelf count', 'es' => 'Conteo del estante'],
        'inventory.admin_count_note' => ['en' => 'Admin count', 'es' => 'Conteo de admin'],
        'inventory.attention_shortfall' => ['en' => 'Showing products that are short for this day', 'es' => 'Mostrando productos que no alcanzan para este día'],
        'inventory.card_heading' => ['en' => 'Shelf', 'es' => 'Estante'],
        'inventory.saving' => ['en' => 'Saving…', 'es' => 'Guardando…'],
    ];
}

/**
 * Catalog string when the key exists; otherwise the locale fallback.
 *
 * @param array<string, scalar|null> $params
 */
function bakery_finished_goods_text(string $key, array $params = []): string
{
    if (function_exists('bakery_t')) {
        $text = bakery_t($key, $params);
        if ($text !== '' && $text !== $key) {
            return $text;
        }
    }
    $fallbacks = bakery_finished_goods_fallbacks();
    $locale = (function_exists('bakery_locale') && bakery_locale() === 'es') ? 'es' : 'en';
    $text = (string)($fallbacks[$key][$locale] ?? $fallbacks[$key]['en'] ?? $key);
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $text = str_replace(':' . $token, (string)$value, $text);
    }
    return $text;
}

/** Echo a finished-goods label (HTML-escaped). */
function bakery_finished_goods_te(string $key, array $params = []): void
{
    echo bakery_ui_h(bakery_finished_goods_text($key, $params));
}

/**
 * Active make-ahead window for a product on $date.
 * A delivery day uses the window that contains it. The bake day uses the
 * window that starts the next morning.
 *
 * @return array{bake_date:string,cover_dates:list<string>,first_delivery:string,later_covered:bool}|null
 */
function bakery_finished_goods_shelf_window(int $days, string $date): ?array
{
    $parsed = bakery_production_cadence_parse_date($date);
    if (!$parsed) {
        return null;
    }
    $next = clone $parsed;
    $next->modify('+1 day');
    $nextWindow = bakery_production_make_ahead_window($days, $next->format('Y-m-d'));
    // On a bake day for a multi-day window, show the batch being made.
    // A one-day leftover window baked the day before still belongs to today's cover.
    if (is_array($nextWindow)
        && ($nextWindow['bake_date'] ?? '') === $date
        && count($nextWindow['cover_dates'] ?? []) > 1
    ) {
        return $nextWindow;
    }
    $window = bakery_production_make_ahead_window($days, $date);
    if (is_array($window) && in_array($date, $window['cover_dates'], true)) {
        return $window;
    }
    return null;
}

/**
 * Shelf rows for $date. Empty when the make-ahead column is missing or every
 * product is still at 0.
 *
 * @return list<array<string,mixed>>
 */
function bakery_finished_goods_shelf(PDO $db, string $date): array
{
    $date = bakery_inventory_validate_date($date);
    if (!function_exists('bakery_production_make_ahead_days_map')) {
        return [];
    }
    $daysMap = bakery_production_make_ahead_days_map($db);
    if ($daysMap === []) {
        return [];
    }

    $windows = [];
    $productIds = [];
    $neededDates = [$date => true];
    $bakeDates = [];
    foreach ($daysMap as $productId => $days) {
        $window = bakery_finished_goods_shelf_window((int)$days, $date);
        if ($window === null) {
            continue;
        }
        $productId = (int)$productId;
        $windows[$productId] = $window;
        $productIds[] = $productId;
        $bakeDates[$window['bake_date']] = true;
        $neededDates[$window['bake_date']] = true;
        $neededDates[$window['first_delivery']] = true;
        foreach ($window['cover_dates'] as $coverDate) {
            $neededDates[$coverDate] = true;
        }
    }
    if ($productIds === []) {
        return [];
    }

    $names = bakery_finished_goods_product_names($db, $productIds);
    $inventory = bakery_finished_goods_inventory_by_date($db, array_keys($neededDates), $productIds);
    $planned = bakery_finished_goods_planned_by_product($db, $windows, $bakeDates);
    $delivered = bakery_finished_goods_delivered_by_product_date($db, array_keys($neededDates), $productIds);
    $todayOrders = bakery_finished_goods_orders_by_product($db, $date, $productIds);
    $counts = bakery_finished_goods_last_counts($db, $date, $productIds);

    $rows = [];
    foreach ($productIds as $productId) {
        $window = $windows[$productId];
        $coverDates = $window['cover_dates'];
        $coversThrough = $coverDates[count($coverDates) - 1];
        $firstDelivery = $window['first_delivery'];
        $bakeDate = $window['bake_date'];

        $madeRecorded = (int)($inventory[$firstDelivery][$productId]['produced_quantity'] ?? 0);
        if ($madeRecorded <= 0) {
            $madeRecorded = (int)($inventory[$bakeDate][$productId]['produced_quantity'] ?? 0);
        }
        $madeIsPlanned = $madeRecorded <= 0;
        $made = $madeIsPlanned ? (int)($planned[$productId] ?? 0) : $madeRecorded;

        $deliveredSoFar = 0;
        foreach ($coverDates as $coverDate) {
            if ($coverDate < $date) {
                $deliveredSoFar += (int)($delivered[$coverDate][$productId] ?? 0);
            }
        }
        $onCoverDay = in_array($date, $coverDates, true);
        $ordersToday = $onCoverDay ? (int)($todayOrders[$productId] ?? 0) : 0;
        $left = $onCoverDay ? ($made - $deliveredSoFar - $ordersToday) : $made;
        $count = $counts[$productId] ?? [
            'quantity' => null,
            'who' => '',
            'when' => '',
        ];

        $rows[] = [
            'product_id' => $productId,
            'name' => (string)($names[$productId] ?? ''),
            'make_ahead_days' => (int)$daysMap[$productId],
            'bake_date' => $bakeDate,
            'cover_dates' => $coverDates,
            'first_delivery' => $firstDelivery,
            'covers_through' => $coversThrough,
            'made' => $made,
            'made_is_planned' => $madeIsPlanned,
            'delivered_so_far' => $deliveredSoFar,
            'today_orders' => $ordersToday,
            'left_after_today' => $left,
            'last_count' => $count['quantity'],
            'last_count_who' => (string)$count['who'],
            'last_count_when' => (string)$count['when'],
            'available_quantity' => (int)($inventory[$date][$productId]['available_quantity'] ?? 0),
        ];
    }

    usort($rows, static function (array $a, array $b): int {
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });
    return $rows;
}

/**
 * Record a shelf count. Writes bakery_inventory_set_count only.
 */
function bakery_finished_goods_shelf_count(
    PDO $db,
    string $date,
    int $productId,
    int $quantity,
    ?string $notes = null
): void {
    if (!bakery_inventory_ready($db)) {
        throw new RuntimeException(bakery_finished_goods_text('inventory.count_unavailable'));
    }
    $notes = ($notes !== null && trim($notes) !== '') ? trim($notes) : bakery_finished_goods_text('inventory.shelf_count_note');
    bakery_inventory_set_count($db, $date, $productId, $quantity, $notes);
}

/**
 * Products with make_ahead_days = 0 (or no column) that had orders, counts,
 * production, or loads in the 7 days ending on $date.
 *
 * @return list<array<string,mixed>>
 */
function bakery_finished_goods_recent_products(PDO $db, string $date): array
{
    $date = bakery_inventory_validate_date($date);
    $from = bakery_finished_goods_shift_date($date, -6);
    $aheadIds = [];
    if (function_exists('bakery_production_make_ahead_days_map')) {
        foreach (bakery_production_make_ahead_days_map($db) as $productId => $days) {
            $aheadIds[(int)$productId] = true;
        }
    }

    $activeIds = bakery_finished_goods_active_product_ids($db, $from, $date);
    $keep = [];
    foreach ($activeIds as $productId) {
        if (!isset($aheadIds[$productId])) {
            $keep[] = $productId;
        }
    }
    if ($keep === []) {
        return [];
    }

    $names = bakery_finished_goods_product_names($db, $keep);
    $inventory = bakery_finished_goods_inventory_by_date($db, [$date], $keep);
    $orders = bakery_finished_goods_orders_by_product($db, $date, $keep);
    $counts = bakery_finished_goods_last_counts($db, $date, $keep);

    $rows = [];
    foreach ($keep as $productId) {
        $inv = $inventory[$date][$productId] ?? [];
        $count = $counts[$productId] ?? [
            'quantity' => null,
            'who' => '',
            'when' => '',
        ];
        $ordered = (int)($orders[$productId] ?? 0);
        $available = (int)($inv['available_quantity'] ?? 0);
        $loaded = (int)($inv['loaded_quantity'] ?? 0);
        $rows[] = [
            'product_id' => $productId,
            'name' => (string)($names[$productId] ?? ''),
            'ordered_quantity' => $ordered,
            'produced_quantity' => (int)($inv['produced_quantity'] ?? 0),
            'loaded_quantity' => $loaded,
            'available_quantity' => $available,
            'counted_quantity' => array_key_exists('counted_quantity', $inv) ? $inv['counted_quantity'] : null,
            'gap' => max(0, $ordered - ($available + $loaded)),
            'last_count' => $count['quantity'],
            'last_count_who' => (string)$count['who'],
            'last_count_when' => (string)$count['when'],
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });
    return $rows;
}

/**
 * Compact shelf summary for Baker Day or Pack List to include later.
 */
function bakery_finished_goods_shelf_card_html(PDO $db, string $date): string
{
    try {
        $date = bakery_inventory_validate_date($date);
    } catch (Throwable $e) {
        return '';
    }
    $rows = bakery_finished_goods_shelf($db, $date);
    $html = '<section class="fg-shelf-card" aria-label="' . bakery_ui_h(bakery_finished_goods_text('inventory.card_heading')) . '">';
    $html .= '<h2 class="fg-shelf-card__title">' . bakery_ui_h(bakery_finished_goods_text('inventory.card_heading')) . '</h2>';
    if ($rows === []) {
        $html .= '<p class="fg-shelf-card__empty">' . bakery_ui_h(bakery_finished_goods_text('inventory.shelf_empty')) . '</p>';
        $html .= '</section>';
        return $html;
    }
    $html .= '<ul class="fg-shelf-card__list">';
    foreach ($rows as $row) {
        $madeLabel = !empty($row['made_is_planned'])
            ? bakery_finished_goods_text('inventory.made_planned')
            : bakery_finished_goods_text('inventory.made');
        $through = bakery_finished_goods_day_label((string)$row['covers_through']);
        $html .= '<li class="fg-shelf-card__item">';
        $html .= '<strong>' . bakery_ui_h((string)$row['name']) . '</strong>';
        $html .= '<span>' . bakery_ui_h($madeLabel) . ' ' . bakery_ui_h((string)(int)$row['made']) . '</span>';
        $html .= '<span>' . bakery_ui_h(bakery_finished_goods_text('inventory.left_after_today')) . ' ' . bakery_ui_h((string)(int)$row['left_after_today']) . '</span>';
        $html .= '<span>' . bakery_ui_h(bakery_finished_goods_text('inventory.covers_through', ['day' => $through])) . '</span>';
        $html .= '</li>';
    }
    $html .= '</ul></section>';
    return $html;
}

/**
 * @param list<int> $productIds
 * @return array<int,string>
 */
function bakery_finished_goods_product_names(PDO $db, array $productIds): array
{
    $productIds = bakery_finished_goods_id_list($productIds);
    if ($productIds === [] || !table_exists($db, 'products')) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare("SELECT id, name FROM products WHERE id IN ({$placeholders})");
    $stmt->execute($productIds);
    $names = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $names[(int)$row['id']] = (string)$row['name'];
    }
    return $names;
}

/**
 * @param list<string> $dates
 * @param list<int> $productIds
 * @return array<string,array<int,array<string,mixed>>>
 */
function bakery_finished_goods_inventory_by_date(PDO $db, array $dates, array $productIds): array
{
    $productIds = bakery_finished_goods_id_list($productIds);
    $dates = bakery_finished_goods_date_list($dates);
    if ($productIds === [] || $dates === [] || !bakery_inventory_ready($db)) {
        return [];
    }
    $datePlace = implode(',', array_fill(0, count($dates), '?'));
    $idPlace = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare(
        "SELECT delivery_date, product_id, available_quantity, produced_quantity,
                counted_quantity, loaded_quantity
         FROM product_inventory_days
         WHERE delivery_date IN ({$datePlace})
           AND product_id IN ({$idPlace})"
    );
    $stmt->execute(array_merge($dates, $productIds));
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string)$row['delivery_date']][(int)$row['product_id']] = $row;
    }
    return $out;
}

/**
 * Planned bake quantity per product: committed snapshot on the first covered
 * day when that day is committed, otherwise the pooled make-ahead total.
 *
 * @param array<int,array<string,mixed>> $windows
 * @param array<string,bool> $bakeDates
 * @return array<int,int>
 */
function bakery_finished_goods_planned_by_product(PDO $db, array $windows, array $bakeDates): array
{
    $planned = [];
    $aheadByBake = [];
    foreach (array_keys($bakeDates) as $bakeDate) {
        $aheadByBake[$bakeDate] = bakery_production_make_ahead($db, (string)$bakeDate);
    }

    $committedByDate = [];
    if (is_file(__DIR__ . '/production_plan.php')) {
        require_once __DIR__ . '/production_plan.php';
    }
    foreach ($windows as $productId => $window) {
        $productId = (int)$productId;
        $first = (string)$window['first_delivery'];
        $bakeDate = (string)$window['bake_date'];
        if (!isset($committedByDate[$first]) && function_exists('bakery_production_plan_committed_quantities')) {
            $committedByDate[$first] = bakery_production_plan_committed_quantities($db, $first);
        }
        $committed = $committedByDate[$first] ?? null;
        if (is_array($committed) && array_key_exists($productId, $committed)) {
            $planned[$productId] = (int)$committed[$productId];
            continue;
        }
        $planned[$productId] = (int)($aheadByBake[$bakeDate][$productId]['ahead_quantity'] ?? 0);
    }
    return $planned;
}

/**
 * Delivered goods by product and date. Store-credit lines are left out.
 *
 * @param list<string> $dates
 * @param list<int> $productIds
 * @return array<string,array<int,int>>
 */
function bakery_finished_goods_delivered_by_product_date(PDO $db, array $dates, array $productIds): array
{
    $productIds = bakery_finished_goods_id_list($productIds);
    $dates = bakery_finished_goods_date_list($dates);
    if ($productIds === [] || $dates === [] || !table_exists($db, 'daily_order_items')) {
        return [];
    }
    $hasDeliveredQty = function_exists('column_exists')
        && column_exists($db, 'daily_order_items', 'delivered_quantity');
    $deliveredExpr = $hasDeliveredQty
        ? 'COALESCE(doi.delivered_quantity, doi.quantity)'
        : 'doi.quantity';
    $goodsSql = bakery_order_goods_only_sql($db, 'doi');
    $datePlace = implode(',', array_fill(0, count($dates), '?'));
    $idPlace = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $db->prepare(
        "SELECT do.order_date, doi.product_id, COALESCE(SUM({$deliveredExpr}), 0) AS delivered_quantity
         FROM daily_orders do
         INNER JOIN daily_order_items doi ON doi.daily_order_id = do.id
         WHERE do.order_date IN ({$datePlace})
           AND do.status IN ('delivered', 'invoiced')
           AND doi.product_id IN ({$idPlace})
           {$goodsSql}
         GROUP BY do.order_date, doi.product_id"
    );
    $stmt->execute(array_merge($dates, $productIds));
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string)$row['order_date']][(int)$row['product_id']] = (int)$row['delivered_quantity'];
    }
    return $out;
}

/**
 * Operating demand for one date. Dated orders beat standing, per customer.
 * Store-credit lines stay out through the demand helpers.
 *
 * @param list<int> $productIds
 * @return array<int,int>
 */
function bakery_finished_goods_orders_by_product(PDO $db, string $date, array $productIds): array
{
    $productIds = bakery_finished_goods_id_list($productIds);
    if ($productIds === []) {
        return [];
    }
    if (!function_exists('bakery_operating_demand_by_product')) {
        require_once __DIR__ . '/demand_review.php';
    }
    $demand = bakery_operating_demand_by_product($db, $date);
    $byProduct = is_array($demand['by_product'] ?? null) ? $demand['by_product'] : [];
    $out = [];
    foreach ($productIds as $productId) {
        $out[$productId] = (int)($byProduct[$productId] ?? $byProduct[(string)$productId] ?? 0);
    }
    return $out;
}

/**
 * Latest shelf/admin count for each product on $date.
 *
 * @param list<int> $productIds
 * @return array<int,array{quantity:?int,who:string,when:string}>
 */
function bakery_finished_goods_last_counts(PDO $db, string $date, array $productIds): array
{
    $productIds = bakery_finished_goods_id_list($productIds);
    $out = [];
    foreach ($productIds as $productId) {
        $out[$productId] = ['quantity' => null, 'who' => '', 'when' => ''];
    }
    if ($productIds === [] || !bakery_inventory_ready($db)) {
        return $out;
    }
    $idPlace = implode(',', array_fill(0, count($productIds), '?'));
    $dayStmt = $db->prepare(
        "SELECT product_id, counted_quantity
         FROM product_inventory_days
         WHERE delivery_date = ?
           AND product_id IN ({$idPlace})"
    );
    $dayStmt->execute(array_merge([$date], $productIds));
    foreach ($dayStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $productId = (int)$row['product_id'];
        if ($row['counted_quantity'] !== null) {
            $out[$productId]['quantity'] = (int)$row['counted_quantity'];
        }
    }

    $moveStmt = $db->prepare(
        "SELECT m.product_id, m.created_at, u.display_name
         FROM inventory_movements m
         LEFT JOIN users u ON u.id = m.created_by_user_id
         INNER JOIN (
             SELECT product_id, MAX(id) AS max_id
             FROM inventory_movements
             WHERE delivery_date = ?
               AND movement_type = 'count'
               AND product_id IN ({$idPlace})
             GROUP BY product_id
         ) latest ON latest.max_id = m.id"
    );
    $moveStmt->execute(array_merge([$date], $productIds));
    foreach ($moveStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $productId = (int)$row['product_id'];
        $out[$productId]['who'] = trim((string)($row['display_name'] ?? ''));
        $out[$productId]['when'] = (string)($row['created_at'] ?? '');
    }
    return $out;
}

/**
 * @return list<int>
 */
function bakery_finished_goods_active_product_ids(PDO $db, string $from, string $to): array
{
    $ids = [];
    if (table_exists($db, 'daily_order_items') && table_exists($db, 'daily_orders')) {
        $goodsSql = bakery_order_goods_only_sql($db, 'doi');
        $stmt = $db->prepare(
            "SELECT DISTINCT doi.product_id
             FROM daily_order_items doi
             INNER JOIN daily_orders do ON do.id = doi.daily_order_id
             WHERE do.order_date BETWEEN ? AND ?
               AND do.status <> 'cancelled'
               {$goodsSql}"
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $productId) {
            $ids[(int)$productId] = true;
        }
    }
    if (bakery_inventory_ready($db)) {
        $stmt = $db->prepare(
            'SELECT DISTINCT product_id
             FROM product_inventory_days
             WHERE delivery_date BETWEEN ? AND ?
               AND (produced_quantity > 0 OR loaded_quantity > 0
                    OR available_quantity > 0 OR counted_quantity IS NOT NULL)'
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $productId) {
            $ids[(int)$productId] = true;
        }
        $stmt = $db->prepare(
            'SELECT DISTINCT product_id
             FROM inventory_movements
             WHERE delivery_date BETWEEN ? AND ?'
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $productId) {
            $ids[(int)$productId] = true;
        }
    }
    $list = array_map('intval', array_keys($ids));
    sort($list);
    return $list;
}

function bakery_finished_goods_day_label(string $date): string
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$parsed) {
        return $date;
    }
    if (function_exists('bakery_localized_date_label')) {
        return bakery_localized_date_label($parsed, false, true);
    }
    return $parsed->format('l, M j');
}

function bakery_finished_goods_when_label(string $when): string
{
    $when = trim($when);
    if ($when === '') {
        return '';
    }
    try {
        $parsed = new DateTime($when);
    } catch (Throwable $e) {
        return $when;
    }
    if (function_exists('bakery_localized_date_label')) {
        return bakery_localized_date_label($parsed, false, true) . ' ' . $parsed->format('H:i');
    }
    return $parsed->format('M j, H:i');
}

function bakery_finished_goods_shift_date(string $date, int $days): string
{
    $parsed = bakery_production_cadence_parse_date($date);
    if (!$parsed) {
        return $date;
    }
    if ($days !== 0) {
        $parsed->modify(($days > 0 ? '+' : '') . $days . ' days');
    }
    return $parsed->format('Y-m-d');
}

/**
 * @param list<int|string> $ids
 * @return list<int>
 */
function bakery_finished_goods_id_list(array $ids): array
{
    $out = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $out[$id] = $id;
        }
    }
    return array_values($out);
}

/**
 * @param list<string> $dates
 * @return list<string>
 */
function bakery_finished_goods_date_list(array $dates): array
{
    $out = [];
    foreach ($dates as $date) {
        $date = (string)$date;
        if (bakery_production_cadence_parse_date($date)) {
            $out[$date] = $date;
        }
    }
    $list = array_values($out);
    sort($list);
    return $list;
}
