<?php
/**
 * Production Center action handlers — pure functions for page and API dispatch.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/**
 * @return array<int, true>
 */
function bakery_production_center_allowed_product_ids(PDO $db): array
{
    $bakerProductIds = function_exists('bakery_baker_product_ids') ? bakery_baker_product_ids($db) : null;
    $productClause = '';
    if (is_array($bakerProductIds)) {
        $productClause = empty($bakerProductIds) ? ' WHERE 1 = 0' : ' WHERE p.id IN (' . implode(',', array_fill(0, count($bakerProductIds), '?')) . ')';
    }
    $productStmt = $db->prepare(
        "SELECT p.id
         FROM products p
         LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
         LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
         {$productClause}
         ORDER BY dt.name, p.name"
    );
    $productStmt->execute($bakerProductIds ?? []);
    $productIds = array_map(static fn(array $product): int => (int)$product['id'], $productStmt->fetchAll(PDO::FETCH_ASSOC));

    return array_fill_keys($productIds, true);
}

/**
 * @return array{
 *   default_date:string,
 *   selected_date:string,
 *   week_start:string,
 *   week_dates:list<string>,
 *   allowed_product_ids:array<int, true>,
 *   plan_table_ready:bool,
 *   kitchen_note:string
 * }
 */
function bakery_production_center_resolve_context(PDO $db, array $input): array
{
    $defaultDate = date('Y-m-d', strtotime('+1 day'));
    $focus = bakery_production_center_resolve_focus(
        (string)($input['date'] ?? $input['delivery_date'] ?? ''),
        (string)($input['week'] ?? ''),
        $defaultDate
    );

    return [
        'default_date' => $defaultDate,
        'selected_date' => $focus['date'],
        'week_start' => $focus['week_start'],
        'week_dates' => $focus['week_dates'],
        'allowed_product_ids' => bakery_production_center_allowed_product_ids($db),
        'plan_table_ready' => table_exists($db, 'production_plan_items'),
        'kitchen_note' => trim((string)($input['kitchen_note'] ?? '')),
    ];
}

function bakery_production_center_action_save_plan(PDO $db, array $input, ?array $user, array $context, bool $wantsJson): array
{
    if (!$context['plan_table_ready']) {
        throw new RuntimeException('Saved production plans are not installed yet. Run scripts/run_migrations.php first.');
    }

    $selectedDate = $context['selected_date'];
    $allowedProductIds = $context['allowed_product_ids'];
    $planned = $input['planned'] ?? [];
    if (!is_array($planned) || $planned === []) {
        throw new InvalidArgumentException('No changed targets to save. Edit a quantity, then save.');
    }
    foreach (array_keys($planned) as $postedDate) {
        if ($postedDate !== $selectedDate) {
            throw new InvalidArgumentException('A submitted plan item is outside the selected day.');
        }
    }

    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $productId = 0;
    $quantity = 0;

    if ($wantsJson) {
        if (count($planned) !== 1) {
            throw new InvalidArgumentException('Autosave accepts one target at a time.');
        }
        $postedDate = (string)array_key_first($planned);
        $postedProducts = $planned[$postedDate];
        if (!is_array($postedProducts) || count($postedProducts) !== 1) {
            throw new InvalidArgumentException('Autosave accepts one target at a time.');
        }
        $productId = (int)array_key_first($postedProducts);
        $quantity = filter_var($postedProducts[$productId], FILTER_VALIDATE_INT);
        $expectedQuantity = filter_var($input['expected_quantity'] ?? null, FILTER_VALIDATE_INT);
        $expectedHasPlan = (string)($input['expected_has_plan'] ?? '') === '1';
        if ($quantity === false || $expectedQuantity === false) {
            throw new InvalidArgumentException('Batch targets must be whole numbers of zero or more.');
        }
        $result = bakery_production_plan_save_target_cas(
            $db,
            $postedDate,
            $productId,
            (int)$quantity,
            $allowedProductIds,
            $userId,
            $expectedHasPlan,
            (int)$expectedQuantity
        );
        $saved = $result['saved'];
    } else {
        $saved = bakery_production_plan_save_targets($db, $planned, $allowedProductIds, $userId);
    }

    bakery_record_operational_event($db, BAKERY_OP_PRODUCTION_PLAN_SAVED,
        'Saved ' . $saved . ' production target' . ($saved === 1 ? '' : 's') . ' for ' . date('D, M j', strtotime($selectedDate)), [
        'operational_date' => $selectedDate,
        'metadata' => ['targets_saved' => $saved, 'delivery_date' => $selectedDate],
    ]);
    $notice = bakery_t('production_center.autosave_notice', ['count' => $saved]);
    $notice .= ' ' . bakery_t('production_center.save_is_not_commit');

    if ($wantsJson) {
        return [
            'response' => 'json',
            'payload' => [
                'ok' => true,
                'saved' => $saved,
                'notice' => $notice,
                'batch_label' => bakery_pack_batch_label($db, $productId, (int)$quantity),
                'planned_quantity' => (int)$quantity,
            ],
        ];
    }

    return [
        'response' => 'page',
        'notice' => $notice,
    ];
}

function bakery_production_center_action_product_formula(PDO $db, array $input, ?array $user, array $context): array
{
    $productId = (int)($input['product_id'] ?? 0);
    if ($productId <= 0 || empty($context['allowed_product_ids'][$productId])) {
        throw new InvalidArgumentException('Unknown product.');
    }
    $pieces = max(0, (int)($input['pieces'] ?? 0));

    return [
        'response' => 'json',
        'payload' => ['ok' => true, 'formula' => bakery_pack_formula_sheet($db, $productId, $pieces)],
    ];
}

function bakery_production_center_action_store_demand(PDO $db, array $input, ?array $user, array $context): array
{
    $selectedDate = $context['selected_date'];
    $productId = (int)($input['product_id'] ?? 0);
    if ($productId <= 0 || empty($context['allowed_product_ids'][$productId])) {
        throw new InvalidArgumentException('Unknown product.');
    }

    $pool = max(0, (int)($input['pool'] ?? 0));
    if ($pool <= 0 && table_exists($db, 'production_plan_items')) {
        $poolStmt = $db->prepare(
            'SELECT planned_quantity FROM production_plan_items WHERE delivery_date = ? AND product_id = ? LIMIT 1'
        );
        $poolStmt->execute([$selectedDate, $productId]);
        $pool = max(0, (int)$poolStmt->fetchColumn());
    }

    $customers = bakery_production_store_demand_rows($db, $selectedDate, $productId, $pool);
    $nameStmt = $db->prepare('SELECT name FROM products WHERE id = ? LIMIT 1');
    $nameStmt->execute([$productId]);

    return [
        'response' => 'json',
        'payload' => [
            'ok' => true,
            'date' => $selectedDate,
            'product_id' => $productId,
            'product_name' => (string)$nameStmt->fetchColumn(),
            'customers' => $customers,
        ],
    ];
}

function bakery_production_center_action_save_store_demand(PDO $db, array $input, ?array $user, array $context): array
{
    $selectedDate = $context['selected_date'];
    $productId = (int)($input['product_id'] ?? 0);
    if ($productId <= 0 || empty($context['allowed_product_ids'][$productId])) {
        throw new InvalidArgumentException('Unknown product.');
    }

    $pool = max(0, (int)($input['pool'] ?? 0));
    if ($pool <= 0 && table_exists($db, 'production_plan_items')) {
        $poolStmt = $db->prepare(
            'SELECT planned_quantity FROM production_plan_items WHERE delivery_date = ? AND product_id = ? LIMIT 1'
        );
        $poolStmt->execute([$selectedDate, $productId]);
        $pool = max(0, (int)$poolStmt->fetchColumn());
    }

    $customerId = (int)($input['customer_id'] ?? 0);
    $quantity = filter_var($input['quantity'] ?? null, FILTER_VALIDATE_INT);
    if ($customerId <= 0 || $quantity === false || $quantity < 0) {
        throw new InvalidArgumentException('Store quantity must be a whole number of zero or more.');
    }

    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $saved = bakery_production_store_demand_save(
        $db,
        $selectedDate,
        $productId,
        $customerId,
        (int)$quantity,
        $userId,
        $pool
    );

    return [
        'response' => 'json',
        'payload' => [
            'ok' => true,
            'customers' => $saved['customers'],
            'saved_quantity' => $saved['quantity'],
            'demand_total' => $saved['demand_total'],
            'customer_id' => $customerId,
            'product_id' => $productId,
            'notice' => bakery_t('production_center.store_demand_saved'),
        ],
    ];
}

function bakery_production_center_action_parse_kitchen_note(PDO $db, array $input, ?array $user, array $context): array
{
    if (!bakery_pack_yields_ready($db)) {
        throw new RuntimeException(bakery_t('pan_dulce.err_pack_not_ready'));
    }
    if ($context['kitchen_note'] === '') {
        throw new InvalidArgumentException(bakery_t('production_center.kitchen_empty'));
    }

    $kitchenParse = bakery_pack_parse_kitchen_note($db, $context['kitchen_note']);
    $routeCapacity = bakery_production_route_desired_vs_bake($db, $context['selected_date'], $kitchenParse['by_product']);

    return [
        'response' => 'page',
        'kitchen_parse' => $kitchenParse,
        'route_capacity' => $routeCapacity,
    ];
}

function bakery_production_center_action_apply_kitchen_note(PDO $db, array $input, ?array $user, array $context): array
{
    if (!bakery_pack_yields_ready($db)) {
        throw new RuntimeException(bakery_t('pan_dulce.err_pack_not_ready'));
    }
    if ($context['kitchen_note'] === '') {
        throw new InvalidArgumentException(bakery_t('production_center.kitchen_empty'));
    }

    $kitchenParse = bakery_pack_parse_kitchen_note($db, $context['kitchen_note']);
    if ($kitchenParse['by_product'] === []) {
        throw new InvalidArgumentException(bakery_t('production_center.kitchen_empty'));
    }
    if (!$context['plan_table_ready']) {
        throw new RuntimeException('Saved production plans are not installed yet. Run scripts/run_migrations.php first.');
    }

    $selectedDate = $context['selected_date'];
    $allowedProductIds = $context['allowed_product_ids'];
    $planQtys = $kitchenParse['by_product'];
    foreach (bakery_pack_kitchen_managed_ids($db) as $pid) {
        if (!isset($planQtys[$pid]) && !empty($allowedProductIds[$pid])) {
            $planQtys[$pid] = 0;
        }
    }
    $planned = [$selectedDate => $planQtys];
    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $saved = bakery_production_plan_save_targets($db, $planned, $allowedProductIds, $userId);
    bakery_record_operational_event($db, BAKERY_OP_PRODUCTION_PLAN_SAVED,
        'Saved kitchen-note production targets for ' . date('D, M j', strtotime($selectedDate)), [
        'operational_date' => $selectedDate,
        'metadata' => [
            'targets_saved' => $saved,
            'delivery_date' => $selectedDate,
            'source' => 'kitchen_note',
            'unknown' => $kitchenParse['unknown'],
        ],
    ]);

    return [
        'response' => 'redirect',
        'redirect' => 'production_center.php?date=' . rawurlencode($selectedDate) . '&from_kitchen=1',
    ];
}

function bakery_production_center_action_cut_apply_all(PDO $db, array $input, ?array $user, array $context): array
{
    $cutDate = trim((string)($input['delivery_date'] ?? $input['date'] ?? $context['selected_date']));
    if ($cutDate !== $context['selected_date']) {
        throw new InvalidArgumentException('Cut the day you are viewing.');
    }
    if ($cutDate < date('Y-m-d')) {
        throw new InvalidArgumentException('Cannot cut past deliveries');
    }

    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $result = bakery_production_cut_apply_all_recommended($db, $cutDate, $context['allowed_product_ids'], $userId);
    if ((int)$result['updated'] === 0) {
        $notice = bakery_t('production_center.cut_apply_all_none');
    } else {
        $notice = bakery_t('production_center.cut_apply_all_saved', [
            'products' => (int)$result['products'],
            'count' => (int)$result['updated'],
            'skipped' => (int)$result['skipped'],
        ]);
    }

    return [
        'response' => 'page',
        'notice' => $notice,
    ];
}

function bakery_production_center_action_assign_preview(PDO $db, array $input, ?array $user, array $context): array
{
    $productId = (int)($input['product_id'] ?? 0);
    if ($productId <= 0 || empty($context['allowed_product_ids'][$productId])) {
        throw new InvalidArgumentException('Unknown product.');
    }
    $assignDate = trim((string)($input['delivery_date'] ?? $input['date'] ?? $context['selected_date']));
    if ($assignDate !== $context['selected_date']) {
        throw new InvalidArgumentException('Assign the day you are viewing.');
    }
    $pool = max(0, (int)($input['pool'] ?? 0));
    $customers = bakery_production_assign_preview($db, $assignDate, $productId, $pool);
    $demand = 0;
    foreach ($customers as $row) {
        $demand += (int)$row['quantity'];
    }

    return [
        'response' => 'json',
        'payload' => [
            'ok' => true,
            'date' => $assignDate,
            'product_id' => $productId,
            'pool' => $pool,
            'demand' => $demand,
            'customers' => $customers,
        ],
    ];
}

function bakery_production_center_action_cut_preview(PDO $db, array $input, ?array $user, array $context): array
{
    $productId = (int)($input['product_id'] ?? 0);
    if ($productId <= 0 || empty($context['allowed_product_ids'][$productId])) {
        throw new InvalidArgumentException('Unknown product.');
    }
    $assignDate = trim((string)($input['delivery_date'] ?? $input['date'] ?? $context['selected_date']));
    if ($assignDate !== $context['selected_date']) {
        throw new InvalidArgumentException('Cut the day you are viewing.');
    }
    $pool = max(0, (int)($input['pool'] ?? 0));
    $customers = bakery_production_cut_preview($db, $assignDate, $productId, $pool);
    $demand = 0;
    foreach ($customers as $row) {
        $demand += (int)$row['quantity'];
    }

    return [
        'response' => 'json',
        'payload' => [
            'ok' => true,
            'date' => $assignDate,
            'product_id' => $productId,
            'pool' => $pool,
            'demand' => $demand,
            'customers' => $customers,
        ],
    ];
}

/**
 * @return list<array{customer_id:int, quantity:int}>
 */
function bakery_production_center_parse_assignments(array $input, string $assignAction): array
{
    $raw = $input['assignments'] ?? [];
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw) || $raw === []) {
        throw new InvalidArgumentException($assignAction === 'cut_apply' ? 'No customer quantities to cut.' : 'No customer quantities to assign.');
    }

    $assignments = [];
    foreach ($raw as $row) {
        if (!is_array($row)) {
            continue;
        }
        $assignments[] = [
            'customer_id' => (int)($row['customer_id'] ?? $row['id'] ?? 0),
            'quantity' => (int)($row['quantity'] ?? 0),
        ];
    }

    return $assignments;
}

function bakery_production_center_action_assign_apply(PDO $db, array $input, ?array $user, array $context): array
{
    $productId = (int)($input['product_id'] ?? 0);
    if ($productId <= 0 || empty($context['allowed_product_ids'][$productId])) {
        throw new InvalidArgumentException('Unknown product.');
    }
    $assignDate = trim((string)($input['delivery_date'] ?? $input['date'] ?? $context['selected_date']));
    if ($assignDate !== $context['selected_date']) {
        throw new InvalidArgumentException('Assign the day you are viewing.');
    }

    $assignments = bakery_production_center_parse_assignments($input, 'assign_apply');
    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $scope = (string)($input['scope'] ?? 'standing');
    $result = bakery_production_assign_apply(
        $db,
        $assignDate,
        $productId,
        $assignments,
        $scope,
        $userId
    );
    $notice = bakery_t('production_center.assign_saved', [
        'count' => (int)$result['updated'],
        'skipped' => (int)$result['skipped'],
    ]);

    return [
        'response' => 'json',
        'payload' => [
            'ok' => true,
            'result' => $result,
            'notice' => $notice,
        ],
    ];
}

function bakery_production_center_action_cut_apply(PDO $db, array $input, ?array $user, array $context): array
{
    $productId = (int)($input['product_id'] ?? 0);
    if ($productId <= 0 || empty($context['allowed_product_ids'][$productId])) {
        throw new InvalidArgumentException('Unknown product.');
    }
    $assignDate = trim((string)($input['delivery_date'] ?? $input['date'] ?? $context['selected_date']));
    if ($assignDate !== $context['selected_date']) {
        throw new InvalidArgumentException('Cut the day you are viewing.');
    }

    $assignments = bakery_production_center_parse_assignments($input, 'cut_apply');
    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $result = bakery_production_cut_apply($db, $assignDate, $productId, $assignments, $userId);
    $notice = bakery_t('production_center.cut_saved', [
        'count' => (int)$result['updated'],
        'skipped' => (int)$result['skipped'],
    ]);

    return [
        'response' => 'json',
        'payload' => [
            'ok' => true,
            'result' => $result,
            'notice' => $notice,
        ],
    ];
}

/**
 * Translate a Production Center key. Until the integrator adds lang rows,
 * Spanish pages use the Spanish fallback instead of the English catalog.
 *
 * @param array<string, scalar|null> $params
 */
function bakery_production_center_copy(string $key, string $en, string $es, array $params = []): string
{
    $locale = function_exists('bakery_locale') ? bakery_locale() : 'en';
    if (function_exists('bakery_i18n_catalog')) {
        $catalog = bakery_i18n_catalog();
        if (isset($catalog[$key]) && is_string($catalog[$key]) && $catalog[$key] !== '') {
            return bakery_t($key, $params);
        }
    }
    $text = $locale === 'es' ? $es : $en;
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $text = str_replace(':' . $token, (string)$value, $text);
    }
    return $text;
}

function bakery_production_center_copy_e(string $key, string $en, string $es, array $params = []): void
{
    echo htmlspecialchars(bakery_production_center_copy($key, $en, $es, $params), ENT_QUOTES, 'UTF-8');
}

/**
 * True when the kitchen list and the orders differ by more than 10% or 12 pieces.
 */
function bakery_production_center_list_diff_warns(int $listQty, int $orderQty): bool
{
    $diff = abs($listQty - $orderQty);
    if ($diff > 12) {
        return true;
    }
    if ($orderQty <= 0) {
        return $listQty !== 0;
    }
    return $diff > (0.10 * $orderQty);
}

/**
 * Delivery days this bake covers for one product.
 * Friday Pan Dulce covers Saturday, Sunday, and Monday.
 * A make-ahead product uses its own window when that window is the longer one.
 *
 * @return array{bake_date:string,cover_dates:list<string>,pooled:bool}
 */
function bakery_production_center_cover_days(PDO $db, string $deliveryDate, int $productId, string $family): array
{
    if (!function_exists('bakery_production_cadence_bake_date_for_delivery')) {
        require_once __DIR__ . '/production_cadence.php';
    }
    $bakeDate = bakery_production_cadence_bake_date_for_delivery($family, $deliveryDate) ?: $deliveryDate;
    $cover = bakery_production_cadence_cover_dates($family, $bakeDate);
    if ($cover === []) {
        $cover = [$deliveryDate];
    }
    $pooled = count($cover) > 1;
    $daysMap = bakery_production_make_ahead_days_map($db);
    if (isset($daysMap[$productId])) {
        $window = bakery_production_make_ahead_window((int)$daysMap[$productId], $deliveryDate);
        if ($window !== null && count($window['cover_dates']) > 1) {
            if (count($cover) <= 1 || $window['cover_dates'] === $cover) {
                return [
                    'bake_date' => (string)$window['bake_date'],
                    'cover_dates' => $window['cover_dates'],
                    'pooled' => true,
                ];
            }
        }
    }
    return [
        'bake_date' => $bakeDate,
        'cover_dates' => $cover,
        'pooled' => $pooled,
    ];
}

/**
 * Laura's list beside the orders for each delivery day this bake covers.
 *
 * @param array<int,int> $listByProduct product_id => pieces on her list
 * @param list<array<string,mixed>> $products
 * @return list<array<string,mixed>>
 */
function bakery_production_center_list_vs_orders(
    PDO $db,
    string $deliveryDate,
    array $listByProduct,
    array $products,
    array $demandByDate = []
): array {
    $productMeta = [];
    foreach ($products as $product) {
        $productMeta[(int)$product['id']] = $product;
    }
    $productIds = array_values(array_unique(array_merge(
        array_map('intval', array_keys($listByProduct)),
        array_keys($productMeta)
    )));

    $coverByProduct = [];
    $neededDates = [];
    foreach ($productIds as $productId) {
        if ($productId <= 0) {
            continue;
        }
        $family = bakery_production_cadence_family($productMeta[$productId]['product_line_name'] ?? null);
        $cover = bakery_production_center_cover_days($db, $deliveryDate, $productId, $family);
        $coverByProduct[$productId] = $cover;
        foreach ($cover['cover_dates'] as $coverDate) {
            $neededDates[$coverDate] = true;
        }
    }

    foreach (array_keys($neededDates) as $coverDate) {
        if (!isset($demandByDate[$coverDate])) {
            $demandByDate[$coverDate] = bakery_operating_demand_by_product($db, $coverDate);
        }
    }

    $rows = [];
    foreach ($productIds as $productId) {
        if ($productId <= 0 || !isset($coverByProduct[$productId])) {
            continue;
        }
        $cover = $coverByProduct[$productId];
        $byDate = [];
        $orderSum = 0;
        foreach ($cover['cover_dates'] as $coverDate) {
            $qty = (int)($demandByDate[$coverDate]['by_product'][$productId] ?? 0);
            $byDate[$coverDate] = $qty;
            $orderSum += $qty;
        }
        $onList = array_key_exists($productId, $listByProduct);
        $listQty = $onList ? (int)$listByProduct[$productId] : 0;
        if (!$onList && $orderSum <= 0) {
            continue;
        }
        $diff = $listQty - $orderSum;
        $batch = '';
        if ($onList && $listQty > 0 && function_exists('bakery_pack_batch_label')) {
            $batch = bakery_pack_batch_label($db, $productId, $listQty);
        }
        $rows[] = [
            'product_id' => $productId,
            'product_name' => (string)($productMeta[$productId]['name'] ?? ('#' . $productId)),
            'on_list' => $onList,
            'list_qty' => $listQty,
            'batch_label' => $batch,
            'orders_by_date' => $byDate,
            'orders_sum' => $orderSum,
            'pooled' => !empty($cover['pooled']),
            'bake_date' => (string)$cover['bake_date'],
            'cover_dates' => $cover['cover_dates'],
            'diff' => $diff,
            'warn' => $onList && bakery_production_center_list_diff_warns($listQty, $orderSum),
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        return strcasecmp((string)$a['product_name'], (string)$b['product_name']);
    });
    return $rows;
}

/**
 * Who sent the committed list, and when.
 *
 * @return array{name:string,at:string,user_id:int}|null
 */
function bakery_production_center_commit_sender(PDO $db, ?array $commit): ?array
{
    if ($commit === null || empty($commit['committed_at'])) {
        return null;
    }
    $userId = (int)($commit['committed_by_user_id'] ?? 0);
    $name = '';
    if ($userId > 0) {
        $stmt = $db->prepare('SELECT display_name FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $name = trim((string)$stmt->fetchColumn());
    }
    $stamp = function_exists('bakery_format_user_stamp')
        ? bakery_format_user_stamp(strtotime((string)$commit['committed_at']), 'M j, g:i A')
        : (string)$commit['committed_at'];
    return [
        'name' => $name,
        'at' => $stamp,
        'user_id' => $userId,
    ];
}

function bakery_production_center_action_commit_plan(PDO $db, array $input, ?array $user, array $context): array
{
    $postedFocus = bakery_production_center_resolve_focus('', (string)($input['week'] ?? ''), $context['default_date']);
    if ($postedFocus['week_start'] !== $context['week_start']) {
        throw new InvalidArgumentException('The production week changed. Reload the page and try again.');
    }
    $commitDate = trim((string)($input['delivery_date'] ?? ''));
    if ($commitDate !== $context['selected_date']) {
        throw new InvalidArgumentException('Commit the day you are viewing.');
    }

    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $result = bakery_production_plan_commit_working($db, $commitDate, $userId);
    $notice = bakery_t('production_center.commit_notice', [
        'date' => date('l, M j', strtotime($commitDate)),
        'products' => (int)$result['products_count'],
        'units' => number_format((int)$result['units_count']),
    ]);

    return [
        'response' => 'page',
        'notice' => $notice,
    ];
}

function bakery_production_center_action_sync_plan_to_demand(PDO $db, array $input, ?array $user, array $context): array
{
    $syncDate = trim((string)($input['delivery_date'] ?? $input['date'] ?? $context['selected_date']));
    if ($syncDate !== $context['selected_date']) {
        throw new InvalidArgumentException('Sync the day you are viewing.');
    }
    // Match orders fills gaps only. Sending to bakers is a separate tap.
    $userId = isset($user['id']) ? (int)$user['id'] : null;
    $result = bakery_production_plan_sync_to_demand($db, $syncDate, $userId, false, true);

    $notice = bakery_production_center_copy(
        'production_center.match_saved_notice',
        'Filled :take products from the orders for :date. :keep of your numbers stayed.',
        'Se llenaron :take productos con los pedidos del :date. Se quedaron :keep números suyos.',
        [
            'date' => date('l, M j', strtotime($syncDate)),
            'take' => (int)$result['take_order'],
            'keep' => (int)$result['keep_list'],
        ]
    );

    return [
        'response' => 'page',
        'notice' => $notice,
    ];
}

function bakery_production_center_action_save_and_send(PDO $db, array $input, ?array $user, array $context): array
{
    if (!$context['plan_table_ready']) {
        throw new RuntimeException('Saved production plans are not installed yet. Run scripts/run_migrations.php first.');
    }
    $selectedDate = $context['selected_date'];
    $allowedProductIds = $context['allowed_product_ids'];
    $userId = isset($user['id']) ? (int)$user['id'] : null;

    $planned = $input['planned'] ?? [];
    if (is_array($planned) && $planned !== []) {
        foreach (array_keys($planned) as $postedDate) {
            if ((string)$postedDate !== $selectedDate) {
                throw new InvalidArgumentException('A submitted plan item is outside the selected day.');
            }
        }
        bakery_production_plan_save_targets($db, $planned, $allowedProductIds, $userId);
    }

    $kitchenNote = trim((string)($input['kitchen_note'] ?? $context['kitchen_note'] ?? ''));
    if ($kitchenNote !== '') {
        if (!bakery_pack_yields_ready($db)) {
            throw new RuntimeException(bakery_t('pan_dulce.err_pack_not_ready'));
        }
        $kitchenParse = bakery_pack_parse_kitchen_note($db, $kitchenNote);
        if ($kitchenParse['by_product'] !== []) {
            $planQtys = $kitchenParse['by_product'];
            bakery_production_plan_save_targets($db, [$selectedDate => $planQtys], $allowedProductIds, $userId);
        }
    }

    $before = 0;
    if (bakery_production_plan_commits_ready($db)) {
        $countStmt = $db->prepare('SELECT COUNT(*) FROM production_plan_commits WHERE delivery_date = ?');
        $countStmt->execute([$selectedDate]);
        $before = (int)$countStmt->fetchColumn();
    }

    $result = bakery_production_plan_commit_working($db, $selectedDate, $userId);

    $after = $before;
    if (bakery_production_plan_commits_ready($db)) {
        $countStmt = $db->prepare('SELECT COUNT(*) FROM production_plan_commits WHERE delivery_date = ?');
        $countStmt->execute([$selectedDate]);
        $after = (int)$countStmt->fetchColumn();
    }
    if ($after !== 1) {
        throw new RuntimeException('The bake list was not sent.');
    }

    $commit = bakery_production_plan_commit_get($db, $selectedDate);
    $sender = bakery_production_center_commit_sender($db, $commit);
    $who = $sender && $sender['name'] !== '' ? $sender['name'] : bakery_production_center_copy(
        'production_center.sender_unknown',
        'a manager',
        'un encargado'
    );
    $when = $sender['at'] ?? '';
    $notice = bakery_production_center_copy(
        'production_center.send_notice',
        'Sent to bakers by :who at :when. :products products · :units pieces.',
        'Enviado a los panaderos por :who a las :when. :products productos · :units piezas.',
        [
            'who' => $who,
            'when' => $when,
            'products' => (int)$result['products_count'],
            'units' => number_format((int)$result['units_count']),
        ]
    );

    $view = ((string)($input['view'] ?? '')) === 'list' ? '&view=list' : '';
    return [
        'response' => 'redirect',
        'redirect' => 'production_center.php?date=' . rawurlencode($selectedDate) . $view . '&sent=1',
        'notice' => $notice,
        'commits_before' => $before,
        'commits_after' => $after,
    ];
}

function bakery_production_center_dispatch(PDO $db, array $input, ?array $user = null, array $options = []): array
{
    $action = (string)($input['action'] ?? '');
    $wantsJson = (bool)($options['wants_json'] ?? false);
    $context = bakery_production_center_resolve_context($db, $input);

    if (in_array($action, ['product_formula', 'store_demand', 'save_store_demand'], true)) {
        bakery_require_csrf();
    }

    switch ($action) {
        case 'save_plan':
            return bakery_production_center_action_save_plan($db, $input, $user, $context, $wantsJson);
        case 'product_formula':
            return bakery_production_center_action_product_formula($db, $input, $user, $context);
        case 'store_demand':
            return bakery_production_center_action_store_demand($db, $input, $user, $context);
        case 'save_store_demand':
            return bakery_production_center_action_save_store_demand($db, $input, $user, $context);
        case 'parse_kitchen_note':
            return bakery_production_center_action_parse_kitchen_note($db, $input, $user, $context);
        case 'apply_kitchen_note':
            return bakery_production_center_action_apply_kitchen_note($db, $input, $user, $context);
        case 'cut_apply_all':
            return bakery_production_center_action_cut_apply_all($db, $input, $user, $context);
        case 'assign_preview':
            return bakery_production_center_action_assign_preview($db, $input, $user, $context);
        case 'cut_preview':
            return bakery_production_center_action_cut_preview($db, $input, $user, $context);
        case 'assign_apply':
            return bakery_production_center_action_assign_apply($db, $input, $user, $context);
        case 'cut_apply':
            return bakery_production_center_action_cut_apply($db, $input, $user, $context);
        case 'commit_plan':
            return bakery_production_center_action_commit_plan($db, $input, $user, $context);
        case 'sync_plan_to_demand':
            return bakery_production_center_action_sync_plan_to_demand($db, $input, $user, $context);
        case 'save_and_send':
            return bakery_production_center_action_save_and_send($db, $input, $user, $context);
        default:
            throw new InvalidArgumentException('Unknown action');
    }
}

function bakery_production_center_format_dispatch_error(Throwable $e, bool $wantsJson): array
{
    $error = bakery_error_message_for_user($e);
    if ($wantsJson && str_starts_with($error, 'production_plan_conflict:')) {
        $current = substr($error, strlen('production_plan_conflict:'));
        return [
            'response' => 'json',
            'http_status' => 409,
            'payload' => [
                'ok' => false,
                'conflict' => true,
                'current_has_plan' => $current !== 'none',
                'current_quantity' => $current === 'none' ? 0 : (int)$current,
                'error' => bakery_t('production_center.autosave_conflict'),
            ],
        ];
    }

    if ($wantsJson) {
        return [
            'response' => 'json',
            'http_status' => 400,
            'payload' => ['ok' => false, 'error' => $error],
        ];
    }

    return [
        'response' => 'page',
        'error' => $error,
    ];
}
