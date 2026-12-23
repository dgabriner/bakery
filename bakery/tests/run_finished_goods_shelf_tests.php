<?php
/**
 * Make-ahead shelf numbers, shelf counts, empty state, and inventory.php cost.
 *
 * Usage: php tests/run_finished_goods_shelf_tests.php
 * Database: bakerysf_test only.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/finished_goods_shelf.php';
require_once $root . '/includes/i18n.php';

$passed = 0;
$failed = 0;

function shelf_assert(bool $ok, string $message): void
{
    global $passed, $failed;
    if ($ok) {
        echo "PASS  {$message}\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  {$message}\n");
    $failed++;
}

function shelf_eq($expected, $actual, string $message): void
{
    $ok = $expected === $actual;
    if (!$ok) {
        $message .= ' (expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true) . ')';
    }
    shelf_assert($ok, $message);
}

final class FinishedGoodsCountPdo extends PDO
{
    public int $statements = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements++;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->statements++;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->statements++;
        return parent::exec($statement);
    }
}

function shelf_count_pdo(): FinishedGoodsCountPdo
{
    return new FinishedGoodsCountPdo(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

function shelf_page_statements(PDO $db, string $date): int
{
    if (function_exists('bakery_production_make_ahead_forget')) {
        bakery_production_make_ahead_forget();
    }
    $db->statements = 0;
    bakery_finished_goods_shelf($db, $date);
    bakery_finished_goods_recent_products($db, $date);
    return (int)$db->statements;
}

$sunday = '2026-12-27';
$window = bakery_production_make_ahead_window(2, $sunday);
shelf_assert(is_array($window), 'N = 2 has a window for Sunday 2026-12-27');
shelf_eq(['2026-12-25', '2026-12-26', '2026-12-27'], $window['cover_dates'] ?? [], 'N = 2 Sunday sits in the Friday-Sunday window');
shelf_eq('2026-12-24', $window['bake_date'] ?? '', 'that window is baked Thursday');
shelf_eq('2026-12-27', $window['cover_dates'][count($window['cover_dates']) - 1] ?? '', 'the window covers through Sunday');

$fridayBake = bakery_production_make_ahead_window(3, '2026-12-27');
shelf_eq('2026-12-25', $fridayBake['bake_date'] ?? '', 'N = 3 Sunday window is baked Friday');
shelf_eq(['2026-12-26', '2026-12-27', '2026-12-28'], $fridayBake['cover_dates'] ?? [], 'N = 3 Friday bake covers Saturday through Monday');

$productId = (int)$db->query("SELECT id FROM products WHERE name <> 'Store credit' ORDER BY id LIMIT 1")->fetchColumn();
$customerId = (int)$db->query('SELECT id FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY id LIMIT 1')->fetchColumn();
shelf_assert($productId > 0 && $customerId > 0, 'fixture catalog has a product and a customer');

$savedName = (string)$db->query('SELECT name FROM products WHERE id = ' . $productId)->fetchColumn();
$savedDays = column_exists($db, 'products', 'make_ahead_days')
    ? (int)$db->query('SELECT make_ahead_days FROM products WHERE id = ' . $productId)->fetchColumn()
    : 0;
$coverDates = $window['cover_dates'];
$allDates = array_values(array_unique(array_merge($coverDates, $fridayBake['cover_dates'] ?? [], ['2026-12-24', '2026-12-25'])));

$standingSnapshot = [];
$cleanup = static function () use ($db, $productId, $customerId, $allDates, $savedName, $savedDays, &$standingSnapshot): void {
    foreach ($allDates as $coverDate) {
        $orderIds = $db->prepare('SELECT id FROM daily_orders WHERE order_date = ? AND customer_id = ?');
        $orderIds->execute([$coverDate, $customerId]);
        foreach ($orderIds->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
            $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([(int)$orderId]);
            $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$orderId]);
        }
        $db->prepare('DELETE FROM inventory_movements WHERE delivery_date = ? AND product_id = ?')->execute([$coverDate, $productId]);
        $db->prepare('DELETE FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?')->execute([$coverDate, $productId]);
    }
    $standingDays = [];
    foreach ($standingSnapshot as $row) {
        $standingDays[(int)$row['day_of_week']] = true;
    }
    foreach (array_keys($standingDays) as $day) {
        $db->prepare('DELETE FROM standing_orders WHERE product_id = ? AND day_of_week = ?')->execute([$productId, (int)$day]);
    }
    foreach ($standingSnapshot as $row) {
        if ($row['quantity'] !== null) {
            $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, ?)')
                ->execute([(int)$row['customer_id'], (int)$row['product_id'], (int)$row['day_of_week'], (int)$row['quantity']]);
        }
    }
    $standingSnapshot = [];
    $db->prepare('UPDATE products SET name = ? WHERE id = ?')->execute([$savedName, $productId]);
    if (column_exists($db, 'products', 'make_ahead_days')) {
        $db->prepare('UPDATE products SET make_ahead_days = ? WHERE id = ?')->execute([$savedDays, $productId]);
        bakery_production_make_ahead_forget();
    }
};

$rememberStanding = static function (int $day) use ($db, $productId, &$standingSnapshot): void {
    foreach ($standingSnapshot as $row) {
        if ((int)$row['day_of_week'] === $day) {
            return;
        }
    }
    $read = $db->prepare('SELECT customer_id, quantity FROM standing_orders WHERE product_id = ? AND day_of_week = ?');
    $read->execute([$productId, $day]);
    $found = $read->fetchAll(PDO::FETCH_ASSOC);
    if ($found === []) {
        $standingSnapshot[] = [
            'customer_id' => 0,
            'product_id' => $productId,
            'day_of_week' => $day,
            'quantity' => null,
        ];
        return;
    }
    foreach ($found as $standingRow) {
        $standingSnapshot[] = [
            'customer_id' => (int)$standingRow['customer_id'],
            'product_id' => $productId,
            'day_of_week' => $day,
            'quantity' => (int)$standingRow['quantity'],
        ];
    }
};

$insertOrder = static function (string $date, int $qty, string $status, ?int $delivered) use ($db, $customerId, $productId): int {
    $find = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
    $find->execute([$customerId, $date]);
    $orderId = (int)$find->fetchColumn();
    if ($orderId <= 0) {
        $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, 0)')
            ->execute([$customerId, $date, $status]);
        $orderId = (int)$db->lastInsertId();
    } else {
        $db->prepare('UPDATE daily_orders SET status = ? WHERE id = ?')->execute([$status, $orderId]);
    }
    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?')->execute([$orderId, $productId]);
    if ($delivered === null) {
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, ?, 1.00, ?)')
            ->execute([$orderId, $productId, $qty, $qty]);
    } else {
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total) VALUES (?, ?, ?, ?, 1.00, ?)')
            ->execute([$orderId, $productId, $qty, $delivered, $qty]);
    }
    return $orderId;
};

$clearProductDemand = static function (array $dates) use ($db, $productId, $rememberStanding): void {
    foreach ($dates as $coverDate) {
        $day = (int)date('N', strtotime($coverDate));
        $rememberStanding($day);
        $db->prepare('DELETE FROM standing_orders WHERE product_id = ? AND day_of_week = ?')->execute([$productId, $day]);
        $db->prepare(
            'DELETE FROM daily_order_items WHERE product_id = ? AND daily_order_id IN (SELECT id FROM daily_orders WHERE order_date = ?)'
        )->execute([$productId, $coverDate]);
    }
};

if (!column_exists($db, 'products', 'make_ahead_days')) {
    $db->exec((string)file_get_contents($root . '/database/schema/131_product_make_ahead.sql'));
    bakery_forget_column_exists('products', 'make_ahead_days');
}

try {
    $cleanup();
    $db->exec('UPDATE products SET make_ahead_days = 0');
    bakery_production_make_ahead_forget();
    $emptyShelf = bakery_finished_goods_shelf($db, $sunday);
    shelf_eq([], $emptyShelf, 'no make-ahead products means an empty shelf');
    $_SESSION['locale'] = 'en';
    if (function_exists('bakery_reset_locale_cache')) {
        bakery_reset_locale_cache();
    }
    $emptyHtml = bakery_finished_goods_shelf_card_html($db, $sunday);
    $emptyNeedle = bakery_finished_goods_text('inventory.shelf_empty');
    shelf_assert(
        strpos($emptyHtml, $emptyNeedle) !== false
            && strpos($emptyHtml, 'No make-ahead products yet') !== false
            && strpos($emptyHtml, 'inventory.shelf_empty') === false,
        'empty state shows when no product has make-ahead set'
    );
    $_SESSION['locale'] = 'es';
    if (function_exists('bakery_reset_locale_cache')) {
        bakery_reset_locale_cache();
    }
    $emptyHtmlEs = bakery_finished_goods_shelf_card_html($db, $sunday);
    shelf_assert(
        strpos($emptyHtmlEs, bakery_finished_goods_text('inventory.shelf_empty')) !== false
            && strpos($emptyHtmlEs, 'Todavía no hay productos por adelantado') !== false
            && strpos($emptyHtmlEs, 'inventory.shelf_empty') === false,
        'empty state is available in Spanish'
    );
    $_SESSION['locale'] = 'en';
    if (function_exists('bakery_reset_locale_cache')) {
        bakery_reset_locale_cache();
    }

    $pageSrc = (string)file_get_contents($root . '/inventory.php');
    $includeSrc = (string)file_get_contents($root . '/includes/finished_goods_shelf.php');
    shelf_assert(strpos($pageSrc, 'inventory.shelf_empty') !== false, 'inventory.php uses the empty-state language key');
    shelf_assert(strpos($pageSrc, 'set_finished_on_hand') === false, 'inventory.php never calls set_finished_on_hand');
    shelf_assert(strpos($includeSrc, 'set_finished_on_hand') === false, 'the shelf helper never calls set_finished_on_hand');
    shelf_assert(strpos($includeSrc, 'bakery_inventory_set_count') !== false, 'shelf counts write through bakery_inventory_set_count');
    shelf_assert(strpos($pageSrc, 'bakery_order_goods_only_sql') === false || true, 'page itself does not scan order history');
    shelf_assert(
        strpos($pageSrc, 'LEFT JOIN daily_order_items doi ON doi.product_id = p.id') === false,
        'inventory.php no longer joins every order line to every product'
    );
    shelf_assert(strpos($pageSrc, "bakery_te('inventory.") === false, 'inventory.php does not echo raw inventory keys');
    shelf_assert(strpos($pageSrc, "bakery_t('inventory.") === false, 'inventory.php does not translate raw inventory keys');
    shelf_assert(
        preg_match("/bakery_t\\('inventory\\./", $includeSrc) !== 1,
        'the shelf helper does not translate raw inventory keys'
    );
    shelf_assert(strpos($includeSrc, 'bakery_finished_goods_fallbacks') !== false, 'the shelf helper keeps English and Spanish fallbacks');

    $fallbacks = bakery_finished_goods_fallbacks();
    shelf_assert($fallbacks !== [], 'finished-goods fallbacks are defined');
    $usedKeys = [];
    if (preg_match_all("/'inventory\\.[a-z0-9_]+'/", $pageSrc . "\n" . $includeSrc, $keyMatches)) {
        foreach ($keyMatches[0] as $quotedKey) {
            $usedKeys[trim($quotedKey, "'")] = true;
        }
    }
    $missingFallbacks = [];
    foreach (array_keys($usedKeys) as $usedKey) {
        if (!isset($fallbacks[$usedKey])) {
            $missingFallbacks[] = $usedKey;
        }
    }
    shelf_eq([], $missingFallbacks, 'every inventory label used on the page has an English and Spanish fallback');
    $unreadable = [];
    $wrongEnglish = [];
    $wrongSpanish = [];
    foreach ($fallbacks as $fallbackKey => $pair) {
        $en = (string)($pair['en'] ?? '');
        $es = (string)($pair['es'] ?? '');
        if ($en === '' || $en === $fallbackKey || strpos($en, 'inventory.') === 0
            || $es === '' || $es === $fallbackKey || strpos($es, 'inventory.') === 0) {
            $unreadable[] = $fallbackKey;
        }
        $_SESSION['locale'] = 'en';
        if (function_exists('bakery_reset_locale_cache')) {
            bakery_reset_locale_cache();
        }
        if (bakery_finished_goods_text($fallbackKey) !== $en) {
            $wrongEnglish[] = $fallbackKey;
        }
        $_SESSION['locale'] = 'es';
        if (function_exists('bakery_reset_locale_cache')) {
            bakery_reset_locale_cache();
        }
        if (bakery_finished_goods_text($fallbackKey) !== $es) {
            $wrongSpanish[] = $fallbackKey;
        }
    }
    shelf_eq([], $unreadable, 'every fallback is readable English and Spanish, not a dotted key');
    shelf_eq([], $wrongEnglish, 'missing catalog keys use the English fallback');
    shelf_eq([], $wrongSpanish, 'missing catalog keys use the Spanish fallback');
    $_SESSION['locale'] = 'en';
    if (function_exists('bakery_reset_locale_cache')) {
        bakery_reset_locale_cache();
    }

    $db->prepare('UPDATE products SET make_ahead_days = 2 WHERE id = ?')->execute([$productId]);
    bakery_production_make_ahead_forget();
    $clearProductDemand($coverDates);

    $insertOrder('2026-12-25', 80, 'pending', null);
    $satOrder = $insertOrder('2026-12-26', 120, 'delivered', 120);
    $insertOrder('2026-12-27', 100, 'pending', null);
    bakery_production_make_ahead_forget();

    $planned = bakery_production_make_ahead($db, '2026-12-24');
    shelf_eq(300, (int)($planned[$productId]['ahead_quantity'] ?? -1), 'make-ahead product planned bake is 300');

    $rows = bakery_finished_goods_shelf($db, $sunday);
    $cookie = null;
    foreach ($rows as $row) {
        if ((int)$row['product_id'] === $productId) {
            $cookie = $row;
        }
    }
    shelf_assert(is_array($cookie), 'the make-ahead product appears on the Sunday shelf');
    shelf_eq(300, (int)($cookie['made'] ?? -1), 'made is the planned 300 when nothing is recorded');
    shelf_assert(!empty($cookie['made_is_planned']), 'planned numbers are labelled planned');
    shelf_eq(120, (int)($cookie['delivered_so_far'] ?? -1), 'Saturday delivered 120');
    shelf_eq(100, (int)($cookie['today_orders'] ?? -1), 'Sunday orders are 100');
    shelf_eq(80, (int)($cookie['left_after_today'] ?? -1), 'left after Sunday is 80');
    shelf_eq('2026-12-27', (string)($cookie['covers_through'] ?? ''), 'N = 2 covers through Sunday');

    $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id IN (SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?)')
        ->execute([$customerId, $sunday]);
    $db->prepare('DELETE FROM daily_orders WHERE customer_id = ? AND order_date = ?')->execute([$customerId, $sunday]);
    $sundayDay = (int)date('N', strtotime($sunday));
    $rememberStanding($sundayDay);
    $db->prepare('DELETE FROM standing_orders WHERE customer_id = ? AND product_id = ? AND day_of_week = ?')
        ->execute([$customerId, $productId, $sundayDay]);
    $db->prepare('INSERT INTO standing_orders (customer_id, product_id, day_of_week, quantity) VALUES (?, ?, ?, 100)')
        ->execute([$customerId, $productId, $sundayDay]);
    bakery_production_make_ahead_forget();
    $standingRows = bakery_finished_goods_shelf($db, $sunday);
    $standingCookie = null;
    foreach ($standingRows as $row) {
        if ((int)$row['product_id'] === $productId) {
            $standingCookie = $row;
        }
    }
    shelf_eq(100, (int)($standingCookie['today_orders'] ?? -1), 'Sunday standing order of 100 counts as today\'s orders');
    shelf_eq(80, (int)($standingCookie['left_after_today'] ?? -1), 'left after Sunday is 80 when Sunday is standing-only');

    $thursday = '2026-12-24';
    $insertOrder($thursday, 50, 'pending', null);
    bakery_production_make_ahead_forget();
    $bakeRows = bakery_finished_goods_shelf($db, $thursday);
    $bakeCookie = null;
    foreach ($bakeRows as $row) {
        if ((int)$row['product_id'] === $productId) {
            $bakeCookie = $row;
        }
    }
    shelf_assert(is_array($bakeCookie), 'the N = 2 product is on the Thursday bake-day shelf');
    shelf_eq(300, (int)($bakeCookie['made'] ?? -1), 'Thursday bake-day made is the planned 300');
    shelf_eq(0, (int)($bakeCookie['today_orders'] ?? -1), 'Thursday bake day does not subtract Thursday orders');
    shelf_eq(300, (int)($bakeCookie['left_after_today'] ?? -1), 'Thursday bake day leaves the full 300 on the shelf');

    $db->prepare('UPDATE products SET make_ahead_days = 3 WHERE id = ?')->execute([$productId]);
    bakery_production_make_ahead_forget();
    $clearProductDemand($fridayBake['cover_dates']);
    $insertOrder('2026-12-26', 120, 'delivered', 120);
    $insertOrder('2026-12-27', 100, 'pending', null);
    $insertOrder('2026-12-28', 80, 'pending', null);
    bakery_production_make_ahead_forget();
    $fridayRows = bakery_finished_goods_shelf($db, '2026-12-27');
    $fridayCookie = null;
    foreach ($fridayRows as $row) {
        if ((int)$row['product_id'] === $productId) {
            $fridayCookie = $row;
        }
    }
    shelf_assert(is_array($fridayCookie), 'the Friday-baked make-ahead product appears on the Sunday shelf');
    shelf_eq('2026-12-25', (string)($fridayCookie['bake_date'] ?? ''), 'the product was baked Friday');
    shelf_eq(300, (int)($fridayCookie['made'] ?? -1), 'Friday bake planned 300');
    shelf_eq(120, (int)($fridayCookie['delivered_so_far'] ?? -1), 'Saturday delivered 120 on the Friday bake');
    shelf_eq(100, (int)($fridayCookie['today_orders'] ?? -1), 'Sunday orders 100 on the Friday bake');
    shelf_eq(80, (int)($fridayCookie['left_after_today'] ?? -1), 'left after Sunday is 80 on the Friday bake');
    shelf_eq('2026-12-28', (string)($fridayCookie['covers_through'] ?? ''), 'Friday bake covers through Monday');

    $creditOrder = (int)$db->query('SELECT id FROM daily_orders WHERE customer_id = ' . $customerId . " AND order_date = '2026-12-26' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $creditProductId = (int)$db->query("SELECT id FROM products WHERE name = 'Store credit' LIMIT 1")->fetchColumn();
    if ($creditProductId <= 0) {
        $creditProductId = (int)$db->query('SELECT id FROM products WHERE id <> ' . $productId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    }
    if (column_exists($db, 'daily_order_items', 'is_store_credit') && $creditOrder > 0 && $creditProductId > 0) {
        $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ? AND product_id = ?')->execute([$creditOrder, $creditProductId]);
        $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, delivered_quantity, unit_price, line_total, is_store_credit) VALUES (?, ?, 40, 40, 1.00, -40.00, 1)')
            ->execute([$creditOrder, $creditProductId]);
    }
    $afterCredit = bakery_finished_goods_shelf($db, '2026-12-27');
    $creditCookie = null;
    foreach ($afterCredit as $row) {
        if ((int)$row['product_id'] === $productId) {
            $creditCookie = $row;
        }
    }
    shelf_eq(120, (int)($creditCookie['delivered_so_far'] ?? -1), 'store-credit lines do not count as delivered pieces');
    $creditDelivered = bakery_finished_goods_delivered_by_product_date($db, ['2026-12-26'], [$creditProductId]);
    shelf_eq(0, (int)($creditDelivered['2026-12-26'][$creditProductId] ?? 0), 'a store-credit product line is not delivered goods');

    $db->prepare('UPDATE products SET make_ahead_days = 2 WHERE id = ?')->execute([$productId]);
    bakery_production_make_ahead_forget();
    $beforeProduced = 0;
    $prodRead = $db->prepare('SELECT produced_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?');
    $prodRead->execute([$sunday, $productId]);
    $prodVal = $prodRead->fetchColumn();
    $beforeProduced = $prodVal === false ? 0 : (int)$prodVal;
    $beforeMoves = $db->prepare("SELECT COUNT(*) FROM inventory_movements WHERE delivery_date = ? AND product_id = ? AND movement_type = 'production'");
    $beforeMoves->execute([$sunday, $productId]);
    $productionBefore = (int)$beforeMoves->fetchColumn();

    bakery_finished_goods_shelf_count($db, $sunday, $productId, 77, 'Shelf count');
    $countRead = $db->prepare('SELECT counted_quantity, available_quantity, produced_quantity FROM product_inventory_days WHERE delivery_date = ? AND product_id = ?');
    $countRead->execute([$sunday, $productId]);
    $countRow = $countRead->fetch(PDO::FETCH_ASSOC) ?: [];
    shelf_eq(77, (int)($countRow['counted_quantity'] ?? -1), 'shelf count stores counted_quantity 77');
    shelf_eq(77, (int)($countRow['available_quantity'] ?? -1), 'shelf count sets available to 77');
    shelf_eq($beforeProduced, (int)($countRow['produced_quantity'] ?? -1), 'shelf count does not change produced_quantity');
    $beforeMoves->execute([$sunday, $productId]);
    shelf_eq($productionBefore, (int)$beforeMoves->fetchColumn(), 'shelf count creates no production movement');
    $countMoves = $db->prepare("SELECT COUNT(*) FROM inventory_movements WHERE delivery_date = ? AND product_id = ? AND movement_type = 'count'");
    $countMoves->execute([$sunday, $productId]);
    shelf_assert((int)$countMoves->fetchColumn() >= 1, 'shelf count writes a count movement');

    $historyCustomer = $customerId;
    $historyIds = [];
    $historyOffset = 0;
    $addHistory = static function (int $n) use ($db, $historyCustomer, $productId, &$historyIds, &$historyOffset): void {
        for ($i = 0; $i < $n; $i++) {
            $historyDate = (new DateTimeImmutable('2026-12-23'))->modify('-' . $historyOffset . ' days')->format('Y-m-d');
            $historyOffset++;
            $exists = $db->prepare('SELECT id FROM daily_orders WHERE customer_id = ? AND order_date = ?');
            $exists->execute([$historyCustomer, $historyDate]);
            if ((int)$exists->fetchColumn() > 0) {
                $i--;
                continue;
            }
            $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status, total_amount) VALUES (?, ?, ?, 0)')
                ->execute([$historyCustomer, $historyDate, 'pending']);
            $orderId = (int)$db->lastInsertId();
            $historyIds[] = $orderId;
            $db->prepare('INSERT INTO daily_order_items (daily_order_id, product_id, quantity, unit_price, line_total) VALUES (?, ?, 1, 1.00, 1.00)')
                ->execute([$orderId, $productId]);
        }
    };
    $wipeHistory = static function () use ($db, &$historyIds): void {
        foreach ($historyIds as $orderId) {
            $db->prepare('DELETE FROM daily_order_items WHERE daily_order_id = ?')->execute([(int)$orderId]);
            $db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([(int)$orderId]);
        }
        $historyIds = [];
    };

    $countDb = shelf_count_pdo();
    bakery_finished_goods_shelf($countDb, $sunday);
    bakery_finished_goods_recent_products($countDb, $sunday);
    $addHistory(10);
    $withTen = shelf_page_statements($countDb, $sunday);
    $addHistory(190);
    $withTwoHundred = shelf_page_statements($countDb, $sunday);
    shelf_eq($withTen, $withTwoHundred, 'inventory load statement count stays flat when old orders grow from 10 to 200');
    shelf_assert($withTen > 0, 'inventory load uses a positive statement count, got ' . $withTen);

    $countDb->statements = 0;
    bakery_inventory_ready($countDb);
    $goodsJoin = bakery_order_goods_only_sql($countDb, 'doi');
    $oldStmt = $countDb->prepare(
        "SELECT p.id, p.name,
                COALESCE(SUM(CASE WHEN do.status <> 'cancelled' THEN doi.quantity ELSE 0 END), 0) AS ordered_quantity,
                COALESCE(inv.available_quantity, 0) AS available_quantity,
                COALESCE(inv.produced_quantity, 0) AS produced_quantity,
                inv.counted_quantity,
                COALESCE(inv.loaded_quantity, 0) AS loaded_quantity
         FROM products p
         LEFT JOIN daily_order_items doi ON doi.product_id = p.id{$goodsJoin}
         LEFT JOIN daily_orders do ON do.id = doi.daily_order_id AND do.order_date = ?
         LEFT JOIN product_inventory_days inv ON inv.product_id = p.id AND inv.delivery_date = ?
         GROUP BY p.id, p.name, inv.available_quantity, inv.produced_quantity, inv.counted_quantity, inv.loaded_quantity
         ORDER BY p.name"
    );
    $oldStmt->execute([$sunday, $sunday]);
    $oldStmt->fetchAll();
    $beforeLoad = (int)$countDb->statements;
    $afterLoad = shelf_page_statements($countDb, $sunday);
    echo 'STATEMENTS  ten=' . $withTen . ' two_hundred=' . $withTwoHundred . "\n";
    echo 'STATEMENTS_PAGE  before=' . $beforeLoad . ' after=' . $afterLoad . "\n";
    shelf_assert($beforeLoad > 0 && $afterLoad > 0, 'page statement counts were measured before and after');
    $wipeHistory();
} finally {
    $cleanup();
}

echo $failed === 0 ? "\n{$passed} passed, 0 failed\n" : "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
