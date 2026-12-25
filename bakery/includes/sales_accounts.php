<?php
/**
 * My stores: customers already linked from a lead.
 *
 * Pieces only, never dollars. Store-credit lines are not goods.
 * Status uses the account-health lapse and shrink rules, on the
 * 28-day windows named in the constant block.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/account_health.php';
require_once __DIR__ . '/order_goods.php';
require_once __DIR__ . '/ui.php';

const BAKERY_SALES_ACCOUNTS_WINDOW_DAYS = 28;
const BAKERY_SALES_ACCOUNTS_LAPSE_DAYS = 28;

/**
 * @return array{window_days:int,lapse_days:int}
 */
function bakery_sales_accounts_thresholds(): array
{
    return [
        'window_days' => BAKERY_SALES_ACCOUNTS_WINDOW_DAYS,
        'lapse_days' => BAKERY_SALES_ACCOUNTS_LAPSE_DAYS,
    ];
}

function bakery_sales_accounts_date_ok(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $date;
}

/**
 * Inclusive windows ending on $asOf.
 *
 * @return array{as_of:string,recent_start:string,prior_start:string,prior_end:string,lapse_start:string}
 */
function bakery_sales_accounts_windows(string $asOf): array
{
    if (!bakery_sales_accounts_date_ok($asOf)) {
        throw new InvalidArgumentException('My stores as-of date must be YYYY-MM-DD');
    }
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $asOf);
    $recentStart = $end->sub(new DateInterval('P' . (BAKERY_SALES_ACCOUNTS_WINDOW_DAYS - 1) . 'D'));
    $priorEnd = $recentStart->sub(new DateInterval('P1D'));
    $priorStart = $priorEnd->sub(new DateInterval('P' . (BAKERY_SALES_ACCOUNTS_WINDOW_DAYS - 1) . 'D'));
    $lapseStart = $end->sub(new DateInterval('P' . (BAKERY_SALES_ACCOUNTS_LAPSE_DAYS - 1) . 'D'));
    return [
        'as_of' => $asOf,
        'recent_start' => $recentStart->format('Y-m-d'),
        'prior_start' => $priorStart->format('Y-m-d'),
        'prior_end' => $priorEnd->format('Y-m-d'),
        'lapse_start' => $lapseStart->format('Y-m-d'),
    ];
}

/**
 * new | growing | steady | shrinking | lapsed
 *
 * New is a store that has never had a delivery (just signed up), so it is not
 * called Lapsed. Lapsed and shrinking follow bakery_account_health_status().
 * A store that is neither, and sold more pieces than the window before, is growing.
 *
 * @param array<string, mixed> $row
 */
function bakery_sales_accounts_status(array $row): string
{
    if (array_key_exists('first_delivery', $row)
        && ($row['first_delivery'] === null || (string)$row['first_delivery'] === '')
        && (int)($row['recent_delivered_units'] ?? 0) <= 0
        && (int)($row['prior_delivered_units'] ?? 0) <= 0
    ) {
        return 'new';
    }
    $health = bakery_account_health_status($row);
    if ($health === 'lapsed') {
        return 'lapsed';
    }
    if ($health === 'shrinking') {
        return 'shrinking';
    }
    $recent = (int)($row['recent_delivered_units'] ?? 0);
    $prior = (int)($row['prior_delivered_units'] ?? 0);
    if ($recent > $prior) {
        return 'growing';
    }
    return 'steady';
}

function bakery_sales_accounts_status_label(string $status): string
{
    switch ($status) {
        case 'growing':
            return bakery_t('sales_home.store_growing');
        case 'steady':
            return bakery_t('sales_home.store_steady');
        case 'shrinking':
            return bakery_t('sales_home.store_shrinking');
        case 'lapsed':
            return bakery_t('sales_home.store_lapsed');
        case 'new':
            return bakery_t('sales_home.store_new');
        default:
            return bakery_t('sales_home.store_steady');
    }
}

/**
 * @return list<int>
 */
function bakery_sales_accounts_day_list(?string $concat): array
{
    $days = [];
    foreach (explode(',', (string)$concat) as $raw) {
        $raw = trim($raw);
        if ($raw === '' || !ctype_digit($raw)) {
            continue;
        }
        $day = function_exists('bakery_normalize_standing_day')
            ? bakery_normalize_standing_day((int)$raw)
            : (((int)$raw === 0) ? 7 : (int)$raw);
        if ($day >= 1 && $day <= 7 && !in_array($day, $days, true)) {
            $days[] = $day;
        }
    }
    sort($days);
    return $days;
}

function bakery_sales_accounts_days_label(array $days): string
{
    if ($days === []) {
        return bakery_t('sales_home.store_no_days');
    }
    $short = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
    $labels = [];
    foreach ($days as $day) {
        $labels[] = (string)($short[$day] ?? (string)$day);
    }
    return implode(', ', $labels);
}

function bakery_sales_accounts_delivered_sql(PDO $db, string $alias = 'do'): string
{
    unset($db);
    if ($alias !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid order alias');
    }
    return '(' . $alias . ".status IN ('delivered', 'invoiced') OR " . $alias . '.delivery_confirmed_at IS NOT NULL)';
}

/**
 * Linked stores for Sales Home. A fixed handful of statements, never one per store.
 *
 * @return list<array<string, mixed>>
 */
function bakery_sales_accounts_rows(PDO $db, string $asOf): array
{
    if (!bakery_sales_accounts_date_ok($asOf)) {
        return [];
    }
    if (!function_exists('table_exists')
        || !table_exists($db, 'leads')
        || !table_exists($db, 'customers')
    ) {
        return [];
    }

    $windows = bakery_sales_accounts_windows($asOf);
    $orderDays = table_exists($db, 'standing_orders')
        ? "(SELECT GROUP_CONCAT(DISTINCT CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END
                    ORDER BY CASE WHEN so.day_of_week = 0 THEN 7 ELSE so.day_of_week END)
            FROM standing_orders so
            WHERE so.customer_id = c.id AND so.quantity > 0)"
        : 'NULL';
    $routeDays = table_exists($db, 'standing_routes')
        ? "(SELECT GROUP_CONCAT(DISTINCT CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END
                    ORDER BY CASE WHEN sr.day_of_week = 0 THEN 7 ELSE sr.day_of_week END)
            FROM standing_routes sr
            WHERE sr.customer_id = c.id)"
        : 'NULL';
    $photoDays = table_exists($db, 'driver_photos')
        ? "(SELECT COUNT(DISTINCT dp.delivery_date) FROM driver_photos dp
            WHERE dp.customer_id = c.id
              AND dp.delivery_date >= '" . $windows['lapse_start'] . "'
              AND dp.delivery_date <= '" . $asOf . "')"
        : '0';

    $delivered = bakery_sales_accounts_delivered_sql($db, 'do');
    $pieceExpr = 'doi.quantity';
    $goodsJoin = '';
    $separateJoin = '';
    $separatePred = '1=1';
    if (table_exists($db, 'daily_order_items')) {
        $goodsJoin = bakery_order_goods_only_sql($db, 'doi');
        $pieceExpr = 'COALESCE(doi.delivered_quantity, doi.quantity)';
        $separateJoin = ' LEFT JOIN products p ON p.id = doi.product_id';
        $separatePred = 'COALESCE(p.counted_separately, 0) = 0';
    }
    $pieceSum = static function (string $from, string $to) use ($delivered, $pieceExpr, $goodsJoin, $separateJoin, $separatePred): string {
        if ($goodsJoin === '' && $separateJoin === '') {
            return '0';
        }
        return "(SELECT COALESCE(SUM(CASE WHEN {$separatePred} THEN {$pieceExpr} ELSE 0 END), 0)
            FROM daily_orders do
            INNER JOIN daily_order_items doi ON doi.daily_order_id = do.id{$goodsJoin}
            {$separateJoin}
            WHERE do.customer_id = c.id
              AND {$delivered}
              AND do.order_date >= '{$from}'
              AND do.order_date <= '{$to}')";
    };
    $recentPieces = $pieceSum($windows['recent_start'], $asOf);
    $priorPieces = $pieceSum($windows['prior_start'], $windows['prior_end']);
    $firstDelivery = table_exists($db, 'daily_orders')
        ? "(SELECT MIN(do.order_date) FROM daily_orders do
            WHERE do.customer_id = c.id AND do.order_date <= '" . $asOf . "' AND {$delivered})"
        : 'NULL';
    $lastDelivery = table_exists($db, 'daily_orders')
        ? "(SELECT MAX(do.order_date) FROM daily_orders do
            WHERE do.customer_id = c.id AND do.order_date <= '" . $asOf . "' AND {$delivered})"
        : 'NULL';
    $datedLapse = table_exists($db, 'daily_orders')
        ? "(SELECT COUNT(*) FROM daily_orders do
            WHERE do.customer_id = c.id
              AND (do.order_date >= '" . $windows['lapse_start'] . "'))"
        : '0';
    $evidenceDays = table_exists($db, 'daily_orders')
        ? "(SELECT COUNT(DISTINCT do.order_date) FROM daily_orders do
            WHERE do.customer_id = c.id
              AND do.order_date >= '" . $windows['lapse_start'] . "'
              AND do.order_date <= '" . $asOf . "'
              AND {$delivered})"
        : '0';

    // Archived stores are closed; they do not belong in My stores.
    $notArchived = (function_exists('column_exists') && column_exists($db, 'customers', 'archived_at'))
        ? ' AND c.archived_at IS NULL'
        : '';
    $customerSql = "SELECT c.*,
                           {$orderDays} AS order_days,
                           {$routeDays} AS route_days,
                           {$photoDays} AS photo_days,
                           {$recentPieces} AS recent_pieces,
                           {$priorPieces} AS prior_pieces,
                           {$firstDelivery} AS first_delivery,
                           {$lastDelivery} AS last_delivery,
                           {$datedLapse} AS dated_orders_in_lapse,
                           {$evidenceDays} AS evidence_days
                    FROM customers c
                    WHERE c.id IN (
                        SELECT DISTINCT l.customer_id FROM leads l
                        WHERE l.customer_id IS NOT NULL AND l.customer_id > 0
                    ){$notArchived}
                    ORDER BY c.name ASC, c.id ASC";
    try {
        $customers = $db->query($customerSql);
    } catch (Throwable $e) {
        error_log('sales accounts: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($customers->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $days = bakery_sales_accounts_day_list((string)($row['order_days'] ?? ''));
        if ($days === []) {
            $days = bakery_sales_accounts_day_list((string)($row['route_days'] ?? ''));
        }
        $evidence = (int)($row['evidence_days'] ?? 0);
        $photos = (int)($row['photo_days'] ?? 0);
        $store = [
            'customer_id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'portal_on' => (int)($row['portal_enabled'] ?? 0) === 1,
            'delivery_days' => $days,
            'first_delivery' => $row['first_delivery'] !== null && $row['first_delivery'] !== ''
                ? substr((string)$row['first_delivery'], 0, 10) : null,
            'last_delivery' => $row['last_delivery'] !== null && $row['last_delivery'] !== ''
                ? substr((string)$row['last_delivery'], 0, 10) : null,
            'recent_pieces' => (int)($row['recent_pieces'] ?? 0),
            'prior_pieces' => (int)($row['prior_pieces'] ?? 0),
            'dated_orders_in_lapse' => (int)($row['dated_orders_in_lapse'] ?? 0),
            'delivery_evidence_in_lapse' => max($evidence, $photos),
        ];
        $store['recent_delivered_units'] = $store['recent_pieces'];
        $store['prior_delivered_units'] = $store['prior_pieces'];
        $store['status'] = bakery_sales_accounts_status($store);
        $out[] = $store;
    }
    return $out;
}

/**
 * @param list<array<string, mixed>> $stores
 */
function bakery_sales_accounts_render(array $stores): void
{
    $h = static function (string $value): string {
        return bakery_ui_h($value);
    };
    echo '<section class="sales-stores" data-sales-stores="1">';
    echo '<h2>' . $h(bakery_t('sales_home.stores_title')) . '</h2>';
    if ($stores === []) {
        echo '<p class="sales-home__empty">' . $h(bakery_t('sales_home.stores_empty')) . '</p>';
        echo '</section>';
        return;
    }
    echo '<ul class="sales-stores__list">';
    foreach ($stores as $store) {
        $id = (int)($store['customer_id'] ?? 0);
        $status = (string)($store['status'] ?? 'steady');
        $href = BASE_URL . 'customer_record.php?customer_id=' . $id;
        $first = (string)($store['first_delivery'] ?? '');
        $last = (string)($store['last_delivery'] ?? '');
        echo '<li class="sales-stores__row" data-store-status="' . $h($status) . '">';
        echo '<a class="sales-stores__link" href="' . $h($href) . '">';
        echo '<strong>' . $h((string)($store['name'] ?? '')) . '</strong>';
        echo '<span class="sales-stores__status">' . $h(bakery_sales_accounts_status_label($status)) . '</span>';
        echo '<span>' . $h(!empty($store['portal_on']) ? bakery_t('sales_home.portal_on') : bakery_t('sales_home.portal_off')) . '</span>';
        echo '<span>' . $h(bakery_t('sales_home.store_days', [
            'days' => bakery_sales_accounts_days_label(isset($store['delivery_days']) && is_array($store['delivery_days']) ? $store['delivery_days'] : []),
        ])) . '</span>';
        echo '<span>' . $h(bakery_t('sales_home.store_first', [
            'date' => $first !== '' ? $first : bakery_t('sales_home.touch_never'),
        ])) . '</span>';
        echo '<span>' . $h(bakery_t('sales_home.store_last', [
            'date' => $last !== '' ? $last : bakery_t('sales_home.touch_never'),
        ])) . '</span>';
        echo '<span>' . $h(bakery_t('sales_home.store_pieces', [
            'recent' => (string)(int)($store['recent_pieces'] ?? 0),
            'prior' => (string)(int)($store['prior_pieces'] ?? 0),
        ])) . '</span>';
        echo '</a></li>';
    }
    echo '</ul></section>';
}
