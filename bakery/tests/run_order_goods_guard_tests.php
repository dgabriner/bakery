<?php
/**
 * Guard: piece sums over daily_order_items.quantity / delivered_quantity
 * must use the goods helper, unless the site is an explicit money sum or a
 * file another loop owns this round.
 *
 * Usage: php tests/run_order_goods_guard_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
    } else {
        echo "FAIL  $msg\n";
        $fail++;
    }
};

$allowFiles = [
    'driver.php' => 'loop 01',
    'includes/pan_carry.php' => 'loop 02',
    'planning_console.php' => 'loop 08',
    'includes/planning_console.php' => 'loop 08',
    'includes/closeout_radar.php' => 'loop 10 deletes it',
    'complete_delivery.php' => 'loop 12',
    'includes/baker_day.php' => 'loop 03',
    'includes/production_plan.php' => 'loop 03',
    'pack_list.php' => 'loop 05',
    'includes/pack_list.php' => 'loop 05',
    'includes/billing.php' => 'money',
    'includes/billing_header.php' => 'money',
    'includes/billing_aging.php' => 'money',
    'includes/order_reprice.php' => 'money',
    'order_reprice.php' => 'money',
];

$helperNeedles = [
    'bakery_order_goods_only_sql',
    'bakery_order_goods_condition_sql',
    'is_store_credit',
    'not_credit',
    '$goodsSql',
    '$goodsJoin',
    '$goodsDoi',
    '$goodsDoi2',
    '{$goodsSql}',
    '{$goodsJoin}',
];

$files = [];
foreach ([$root, $root . '/includes'] as $dir) {
    foreach (glob($dir . '/*.php') ?: [] as $path) {
        $files[] = $path;
    }
}

$offenders = [];
foreach ($files as $path) {
    $rel = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
    if (isset($allowFiles[$rel])) {
        continue;
    }
    if (strpos($rel, 'planning_console') !== false || strpos($rel, 'pack_list') !== false) {
        continue;
    }
    if (preg_match('/(?:^|\/)billing[^\/]*\.php$/', $rel) === 1) {
        continue;
    }
    $src = (string)file_get_contents($path);
    $lines = preg_split("/\r\n|\n|\r/", $src) ?: [];
    $count = count($lines);
    for ($i = 0; $i < $count; $i++) {
        $line = $lines[$i];
        if (stripos($line, 'SUM(') === false) {
            continue;
        }
        if (stripos($line, 'line_total') !== false && stripos($line, 'quantity') === false) {
            continue;
        }
        $window = implode("\n", array_slice($lines, max(0, $i - 16), 28));
        $isPieceSum = (bool)preg_match(
            '/SUM\s*\(\s*(?:COALESCE\s*\(\s*)?(?:CASE\s+WHEN\s+.+?\s+THEN\s+)?(?:[A-Za-z_][A-Za-z0-9_]*\.)?(?:delivered_)?quantity/i',
            $line . "\n" . ($lines[$i + 1] ?? '')
        );
        if (!$isPieceSum) {
            continue;
        }
        if (stripos($window, 'standing_orders') !== false && stripos($window, 'daily_order_items') === false) {
            continue;
        }
        if (stripos($window, 'daily_order_items') === false && stripos($window, 'doi.') === false) {
            continue;
        }
        if ($rel === 'includes/daily_run.php' && strpos($window, 'SELECT doi.product_id, SUM(doi.quantity) AS qty') !== false) {
            continue;
        }
        if ($rel === 'includes/customer_order_mutations.php' && strpos($window, 'bakery_billing_chargeable_line_sum_sql') !== false) {
            continue;
        }
        $hasHelper = false;
        foreach ($helperNeedles as $needle) {
            if (strpos($window, $needle) !== false) {
                $hasHelper = true;
                break;
            }
        }
        if (!$hasHelper) {
            $offenders[] = $rel . ':' . ($i + 1) . ' ' . trim($line);
        }
    }
}

$assert($offenders === [], 'no unguarded goods SUM remains (' . implode(' | ', $offenders) . ')');

$helperSrc = (string)file_get_contents($root . '/includes/order_goods.php');
$assert(strpos($helperSrc, 'function bakery_order_goods_condition_sql') !== false, 'bare goods condition helper exists');
$assert(strpos($helperSrc, 'function bakery_order_goods_only_sql') !== false, 'AND goods helper still exists');

echo $fail === 0 ? "\n$pass passed, 0 failed\n" : "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
