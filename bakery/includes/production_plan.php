<?php
/**
 * Production plan commit — the "Commit Production Plan" ritual.
 *
 * Saving production_plan_items is a draft. Commit copies those quantities into
 * production_plan_commit_items and stamps production_plan_commits for the
 * delivery date. Daily Production bakes the snapshot. Demand stays visible
 * beside it. Dated demand that moves after commit raises plan-drift; it does
 * not rewrite the bake sheet. Re-commit is allowed after review.
 *
 * Runtime-tolerant: when production_plan_commits is missing, lookups report
 * available=false and Daily Run falls back to saved-target coverage.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/demand_review.php';
require_once __DIR__ . '/demand_confirmation.php';
if (file_exists(__DIR__ . '/operational_timeline.php')) {
    require_once __DIR__ . '/operational_timeline.php';
}
if (file_exists(__DIR__ . '/schema_sql.php')) {
    require_once __DIR__ . '/schema_sql.php';
}

function bakery_production_plan_commits_ready(PDO $db): bool
{
    return table_exists($db, 'production_plan_commits');
}

function bakery_production_plan_commit_items_ready(PDO $db): bool
{
    return table_exists($db, 'production_plan_commit_items');
}

/**
 * Create commit tables from the schema file when missing (local/dev convenience;
 * production gets them via scripts/run_migrations.php).
 */
function bakery_production_plan_commits_ensure(PDO $db): void
{
    if (bakery_production_plan_commits_ready($db) && bakery_production_plan_commit_items_ready($db)) {
        return;
    }
    $path = dirname(__DIR__) . '/database/schema/048_production_plan_commits.sql';
    if (function_exists('bakery_run_sql_file_safe')) {
        bakery_run_sql_file_safe($db, $path);
    } elseif (is_readable($path)) {
        $sql = file_get_contents($path);
        if ($sql !== false && trim($sql) !== '') {
            try {
                $db->exec($sql);
            } catch (Throwable $e) {
                foreach (preg_split('/;\s*(?=CREATE\b)/i', $sql) as $statement) {
                    $statement = trim($statement, " \t\n\r\0\x0B;");
                    if ($statement === '') {
                        continue;
                    }
                    try {
                        $db->exec($statement);
                    } catch (Throwable $ignored) {
                        // Duplicate table during ensure.
                    }
                }
            }
        }
    }
    if (function_exists('bakery_forget_table_exists')) {
        bakery_forget_table_exists('production_plan_commits');
        bakery_forget_table_exists('production_plan_commit_items');
    }
}

/**
 * Fetch the commit header for a date, or null.
 */
function bakery_production_plan_commit_get(PDO $db, string $date): ?array
{
    if (!bakery_production_plan_commits_ready($db)) {
        return null;
    }
    $stmt = $db->prepare('
        SELECT delivery_date, committed_at, committed_by_user_id,
               products_count, units_count
        FROM production_plan_commits
        WHERE delivery_date = ?
        LIMIT 1
    ');
    $stmt->execute([$date]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Which delivery date Production Center should open.
 * `date=` wins. Legacy `week=` links (Manager passes the operating date as week)
 * open that day, not the Monday of the week.
 *
 * @return array{date:string,week_start:string,week_dates:list<string>}
 */
function bakery_production_center_resolve_focus(?string $dateParam, ?string $weekParam, ?string $today = null): array
{
    $today = $today ?: date('Y-m-d');
    $parse = static function ($value): ?string {
        $value = trim((string)$value);
        $dt = DateTime::createFromFormat('!Y-m-d', $value);
        if (!$dt || $dt->format('Y-m-d') !== $value) {
            return null;
        }
        return $value;
    };
    $selected = $parse($dateParam);
    if ($selected === null) {
        $selected = $parse($weekParam);
    }
    if ($selected === null) {
        $selected = $parse($today) ?: date('Y-m-d');
    }
    $weekStart = DateTime::createFromFormat('!Y-m-d', $selected);
    $weekStart->modify('monday this week');
    $weekStartStr = $weekStart->format('Y-m-d');
    $weekDates = [];
    for ($i = 0; $i < 7; $i++) {
        $weekDates[] = date('Y-m-d', strtotime($weekStartStr . ' +' . $i . ' days'));
    }
    return [
        'date' => $selected,
        'week_start' => $weekStartStr,
        'week_dates' => $weekDates,
    ];
}

/**
 * Upsert draft production targets. Saving is not commit.
 *
 * @param array<string, array<int|string, mixed>> $plannedByDate delivery_date => product_id => qty
 * @param array<int, true> $allowedProductIds
 */
function bakery_production_plan_save_targets(PDO $db, array $plannedByDate, array $allowedProductIds, ?int $userId): int
{
    if (!table_exists($db, 'production_plan_items')) {
        throw new RuntimeException('Saved production plans are not installed. Run scripts/run_migrations.php first.');
    }
    if ($plannedByDate === []) {
        throw new InvalidArgumentException('No changed targets to save. Edit a quantity, then save.');
    }
    $save = $db->prepare(
        'INSERT INTO production_plan_items (delivery_date, product_id, planned_quantity, created_by_user_id)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE planned_quantity = VALUES(planned_quantity), created_by_user_id = VALUES(created_by_user_id)'
    );
    $saved = 0;
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        foreach ($plannedByDate as $date => $productQuantities) {
            $date = (string)$date;
            $dt = DateTime::createFromFormat('!Y-m-d', $date);
            if (!$dt || $dt->format('Y-m-d') !== $date || !is_array($productQuantities)) {
                throw new InvalidArgumentException('A submitted plan item is outside the selected day.');
            }
            foreach ($productQuantities as $productId => $quantity) {
                $productId = (int)$productId;
                if (is_string($quantity)) {
                    $quantity = trim($quantity);
                }
                if ($quantity === '' || $quantity === null) {
                    throw new InvalidArgumentException('Batch targets cannot be blank. Use 0 if nothing is planned.');
                }
                $quantity = filter_var($quantity, FILTER_VALIDATE_INT);
                if (!isset($allowedProductIds[$productId]) || $quantity === false || $quantity < 0) {
                    throw new InvalidArgumentException('Batch targets must be whole numbers of zero or more.');
                }
                $save->execute([$date, $productId, $quantity, $userId]);
                $saved++;
            }
        }
        if ($saved === 0) {
            throw new InvalidArgumentException('No changed targets to save.');
        }
        if ($ownTransaction) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return $saved;
}

/**
 * Save one autosaved target only when it still matches the value the browser read.
 * This prevents an older tab or delayed request from silently replacing newer work.
 *
 * @return array{saved:int,planned_quantity:int,has_plan:bool}
 */
function bakery_production_plan_save_target_cas(
    PDO $db,
    string $date,
    int $productId,
    int $quantity,
    array $allowedProductIds,
    ?int $userId,
    bool $expectedHasPlan,
    int $expectedQuantity
): array {
    $dt = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('A submitted plan item is outside the selected day.');
    }
    if (!isset($allowedProductIds[$productId]) || $quantity < 0 || $expectedQuantity < 0) {
        throw new InvalidArgumentException('Batch targets must be whole numbers of zero or more.');
    }
    if (!table_exists($db, 'production_plan_items')) {
        throw new RuntimeException('Saved production plans are not installed. Run scripts/run_migrations.php first.');
    }

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) $db->beginTransaction();
    try {
        $read = $db->prepare(
            'SELECT planned_quantity FROM production_plan_items WHERE delivery_date = ? AND product_id = ? FOR UPDATE'
        );
        $read->execute([$date, $productId]);
        $current = $read->fetchColumn();
        $currentHasPlan = $current !== false;
        $currentQuantity = $currentHasPlan ? (int)$current : 0;
        if ($currentHasPlan !== $expectedHasPlan || ($currentHasPlan && $currentQuantity !== $expectedQuantity)) {
            throw new RuntimeException('production_plan_conflict:' . ($currentHasPlan ? (string)$currentQuantity : 'none'));
        }

        $save = $db->prepare(
            'INSERT INTO production_plan_items (delivery_date, product_id, planned_quantity, created_by_user_id)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE planned_quantity = VALUES(planned_quantity), created_by_user_id = VALUES(created_by_user_id)'
        );
        $save->execute([$date, $productId, $quantity, $userId]);
        if ($ownTransaction) $db->commit();
        return ['saved' => 1, 'planned_quantity' => $quantity, 'has_plan' => true];
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Saved (draft) plan quantities for a date. Not the baker's bake list until committed.
 *
 * @return array<int,int> product_id => planned_quantity
 */
function bakery_production_plan_draft_quantities(PDO $db, string $date): array
{
    if (!table_exists($db, 'production_plan_items')) {
        return [];
    }
    $stmt = $db->prepare('
        SELECT product_id, planned_quantity
        FROM production_plan_items
        WHERE delivery_date = ?
    ');
    $stmt->execute([$date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['product_id']] = (int)$row['planned_quantity'];
    }
    return $out;
}

/**
 * Committed bake quantities for a date, or null when the date is not committed.
 *
 * @return array<int,int>|null product_id => committed_quantity
 */
function bakery_production_plan_committed_quantities(PDO $db, string $date): ?array
{
    $commit = bakery_production_plan_commit_get($db, $date);
    if ($commit === null) {
        return null;
    }
    if (bakery_production_plan_commit_items_ready($db)) {
        $stmt = $db->prepare('
            SELECT product_id, committed_quantity
            FROM production_plan_commit_items
            WHERE delivery_date = ?
        ');
        $stmt->execute([$date]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int)$row['product_id']] = (int)$row['committed_quantity'];
        }
        return $out;
    }
    // Header exists but snapshot table is missing — use current saved items.
    return bakery_production_plan_draft_quantities($db, $date);
}

/**
 * Demand-affecting events recorded after a plan commit.
 *
 * @return array{count:int, latest:?string, examples:list<string>}
 */
function bakery_production_plan_changes_since(PDO $db, string $date, string $committedAt): array
{
    if (function_exists('bakery_demand_changes_since')) {
        return bakery_demand_changes_since($db, $date, $committedAt);
    }
    return ['count' => 0, 'latest' => null, 'examples' => []];
}

/**
 * Composite commit state for one delivery date.
 *
 * @return array{available:bool, commit:?array, changed_since:array}
 */
function bakery_production_plan_state(PDO $db, string $date): array
{
    $commit = bakery_production_plan_commit_get($db, $date);
    $changedSince = ['count' => 0, 'latest' => null, 'examples' => []];
    if ($commit !== null && !empty($commit['committed_at'])) {
        $changedSince = bakery_production_plan_changes_since($db, $date, (string)$commit['committed_at']);
    }
    return [
        'available' => bakery_production_plan_commits_ready($db),
        'commit' => $commit,
        'changed_since' => $changedSince,
    ];
}

/**
 * Quantities the Produce stage should treat as "done when made".
 *
 * Committed dates use the bake snapshot (plan below demand stays complete when
 * the baker finishes that bake). Uncommitted dates keep operating demand.
 *
 * @return array{
 *   by_product:array<int,int>,
 *   product_count:int,
 *   required_units:int,
 *   source:string,
 *   committed:bool
 * }
 */
function bakery_production_produce_targets_by_product(PDO $db, string $date): array
{
    $bakeList = bakery_production_bake_list($db, $date);
    $byProduct = [];
    foreach ($bakeList['items'] as $item) {
        $qty = (int)($item['bake_quantity'] ?? 0);
        if ($qty <= 0) {
            continue;
        }
        $byProduct[(int)$item['product_id']] = $qty;
    }

    return [
        'by_product' => $byProduct,
        'product_count' => count($byProduct),
        'required_units' => array_sum($byProduct),
        'source' => !empty($bakeList['committed']) ? 'committed_plan' : 'demand',
        'committed' => !empty($bakeList['committed']),
    ];
}

/**
 * Bake-sheet quantities for Daily Production.
 *
 * Uncommitted: bake_quantity is dated demand (saved targets are not truth).
 * Committed: bake_quantity is the committed snapshot; demand stays readable.
 *
 * @return array{
 *   available:bool,
 *   committed:bool,
 *   commit:?array,
 *   changed_since:array,
 *   has_daily:bool,
 *   items:list<array{product_id:int, demand_quantity:int, bake_quantity:int, source:string}>
 * }
 */
function bakery_production_bake_list(PDO $db, string $date): array
{
    $demand = bakery_operating_demand_by_product($db, $date);
    $state = bakery_production_plan_state($db, $date);
    $committedMap = bakery_production_plan_committed_quantities($db, $date);
    $isCommitted = is_array($committedMap);

    $productIds = array_keys($demand['by_product']);
    if ($isCommitted) {
        $productIds = array_values(array_unique(array_merge($productIds, array_keys($committedMap))));
    }

    $items = [];
    foreach ($productIds as $productId) {
        $productId = (int)$productId;
        $demandQty = (int)($demand['by_product'][$productId] ?? 0);
        if ($isCommitted) {
            $bakeQty = (int)($committedMap[$productId] ?? 0);
            $source = 'committed_plan';
        } else {
            $bakeQty = $demandQty;
            $source = 'demand';
        }
        if ($bakeQty <= 0 && $demandQty <= 0) {
            continue;
        }
        $items[] = [
            'product_id' => $productId,
            'demand_quantity' => $demandQty,
            'bake_quantity' => $bakeQty,
            'source' => $source,
        ];
    }

    return [
        'available' => $state['available'],
        'committed' => $isCommitted,
        'commit' => $state['commit'],
        'changed_since' => $state['changed_since'],
        'has_daily' => !empty($demand['has_daily']),
        'items' => $items,
    ];
}

/**
 * Record (or refresh) the manager's production-plan commit for a delivery date.
 *
 * Snapshots current production_plan_items. Does not touch produced_quantity
 * or inventory production movements.
 *
 * @throws RuntimeException
 */
function bakery_production_plan_commit(PDO $db, string $date, ?int $userId): array
{
    bakery_production_plan_commits_ensure($db);
    if (!bakery_production_plan_commits_ready($db)) {
        throw new RuntimeException('Production plan commit is not installed. Run database migrations.');
    }
    if (!table_exists($db, 'production_plan_items')) {
        throw new RuntimeException('Saved production plans are not installed. Run database migrations.');
    }

    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        throw new RuntimeException('Invalid delivery date');
    }

    $draft = bakery_production_plan_draft_quantities($db, $date);
    if ($draft === []) {
        throw new RuntimeException('Save production targets for this delivery date before committing.');
    }

    $productsCount = count($draft);
    $unitsCount = (int)array_sum($draft);

    // Capture the snapshot being replaced so re-commit diffs can be shown to
    // bakers later (schema 048 keeps a single commit row per delivery date).
    $previousItems = [];
    if (bakery_production_plan_commit_items_ready($db)) {
        $previousStmt = $db->prepare(
            'SELECT product_id, committed_quantity FROM production_plan_commit_items WHERE delivery_date = ?'
        );
        $previousStmt->execute([$date]);
        foreach ($previousStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $previousItems[(int)$row['product_id']] = (int)$row['committed_quantity'];
        }
    }

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        $stmt = $db->prepare('
            INSERT INTO production_plan_commits
                (delivery_date, committed_at, committed_by_user_id, products_count, units_count)
            VALUES (?, NOW(), ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                committed_at = NOW(),
                committed_by_user_id = VALUES(committed_by_user_id),
                products_count = VALUES(products_count),
                units_count = VALUES(units_count)
        ');
        $stmt->execute([$date, $userId, $productsCount, $unitsCount]);

        if (bakery_production_plan_commit_items_ready($db)) {
            $db->prepare('DELETE FROM production_plan_commit_items WHERE delivery_date = ?')->execute([$date]);
            $insertItem = $db->prepare('
                INSERT INTO production_plan_commit_items (delivery_date, product_id, committed_quantity)
                VALUES (?, ?, ?)
            ');
            foreach ($draft as $productId => $qty) {
                $insertItem->execute([$date, (int)$productId, (int)$qty]);
            }
        }

        if ($ownTransaction) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_PRODUCTION_PLAN_COMMITTED')) {
        $commitMetadata = [
            'products_count' => $productsCount,
            'units_count' => $unitsCount,
        ];
        if ($previousItems !== []) {
            $commitMetadata['previous_items'] = $previousItems;
        }
        bakery_record_operational_event($db, BAKERY_OP_PRODUCTION_PLAN_COMMITTED, 'Manager committed production plan for ' . $date, [
            'operational_date' => $date,
            'metadata' => $commitMetadata,
        ]);
    }

    return [
        'products_count' => $productsCount,
        'units_count' => $unitsCount,
        'delivery_date' => $date,
    ];
}

/**
 * Commit rows for a set of dates (Production Center week strip).
 *
 * @param list<string> $dates
 * @return array<string,array>
 */
function bakery_production_plan_commits_for_dates(PDO $db, array $dates): array
{
    if ($dates === [] || !bakery_production_plan_commits_ready($db)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($dates), '?'));
    $stmt = $db->prepare("
        SELECT delivery_date, committed_at, committed_by_user_id, products_count, units_count
        FROM production_plan_commits
        WHERE delivery_date IN ({$placeholders})
    ");
    $stmt->execute(array_values($dates));
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string)$row['delivery_date']] = $row;
    }
    return $out;
}

/**
 * Per-product deltas between the previous commit and the live commit for a date.
 *
 * Schema 048 keeps a single commit row per delivery date, so the replaced
 * quantities ride in the production_plan_committed event metadata captured at
 * re-commit time. Dates with fewer than two commits (or committed before that
 * capture existed) report no diff.
 *
 * @return list<array{product_id:int,product_name:string,previous_quantity:int,new_quantity:int}>
 */
function bakery_production_commit_diff(PDO $db, string $date): array
{
    if (!bakery_production_plan_commits_ready($db) || !bakery_production_plan_commit_items_ready($db)) {
        return [];
    }
    if (!function_exists('bakery_operational_events_ready')
        || !bakery_operational_events_ready($db)
        || !defined('BAKERY_OP_PRODUCTION_PLAN_COMMITTED')) {
        return [];
    }
    if (bakery_production_plan_commit_get($db, $date) === null) {
        return [];
    }

    $eventStmt = $db->prepare('
        SELECT metadata
        FROM operational_events
        WHERE event_type = ? AND operational_date = ?
        ORDER BY occurred_at DESC, id DESC
        LIMIT 50
    ');
    $eventStmt->execute([BAKERY_OP_PRODUCTION_PLAN_COMMITTED, $date]);
    $previousItems = null;
    foreach ($eventStmt->fetchAll(PDO::FETCH_COLUMN) as $rawMetadata) {
        $metadata = json_decode((string)$rawMetadata, true);
        if (is_array($metadata) && is_array($metadata['previous_items'] ?? null) && $metadata['previous_items'] !== []) {
            $previousItems = $metadata['previous_items'];
            break;
        }
    }
    if ($previousItems === null) {
        return [];
    }

    $itemStmt = $db->prepare(
        'SELECT product_id, committed_quantity FROM production_plan_commit_items WHERE delivery_date = ?'
    );
    $itemStmt->execute([$date]);
    $currentItems = [];
    foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $currentItems[(int)$row['product_id']] = (int)$row['committed_quantity'];
    }

    $productIds = array_values(array_unique(array_merge(
        array_map('intval', array_keys($previousItems)),
        array_keys($currentItems)
    )));
    if ($productIds === []) {
        return [];
    }

    $names = [];
    try {
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $nameStmt = $db->prepare("SELECT id, name FROM products WHERE id IN ({$placeholders})");
        $nameStmt->execute($productIds);
        foreach ($nameStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(int)$row['id']] = (string)$row['name'];
        }
    } catch (Throwable $e) {
        // Names are cosmetic; unknown products still render by id.
    }

    $diff = [];
    foreach ($productIds as $productId) {
        $previousQty = (int)($previousItems[$productId] ?? 0);
        $newQty = (int)($currentItems[$productId] ?? 0);
        if ($previousQty === $newQty) {
            continue;
        }
        $diff[] = [
            'product_id' => $productId,
            'product_name' => $names[$productId] ?? ('#' . $productId),
            'previous_quantity' => $previousQty,
            'new_quantity' => $newQty,
        ];
    }
    usort($diff, static function (array $a, array $b): int {
        return strcasecmp($a['product_name'], $b['product_name']);
    });
    return $diff;
}

/**
 * Made, packed and planned for one delivery date: the Kitchen tab and the
 * administrator desktop read this one build instead of inline maths.
 *
 * The bake target is bakery_production_bake_list: the committed plan, otherwise
 * live demand. Saved draft targets are never the bake target (they are only
 * counted in draft_products, which the release step reads). Made comes from
 * product_inventory_days; who and when come from the latest production movement.
 * Packed comes from pack_progress for pack_date. Callers decide recording state
 * from ledger rows (bakery_manager_phone_recording), never from these values.
 *
 * @return array{
 *   production_rows:list<array<string,mixed>>,
 *   production_summary:array<string,mixed>,
 *   packing_products:array<int,array<string,mixed>>,
 *   packing_summary:array<string,mixed>,
 *   errors:array{production:?string,packing:?string}
 * }
 */
function bakery_production_kitchen_state(PDO $db, string $date): array
{
    $productionRows = [];
    $productionSummary = [
        'demand' => 0,
        'target' => 0,
        'produced' => 0,
        'remaining' => 0,
        'planned_products' => 0,
        'has_daily' => false,
        'plan_available' => false,
        'inventory_available' => false,
        'target_source' => 'demand',
        'last_made_at' => null,
        'last_made_by' => '',
    ];
    $packingProducts = [];
    $packingSummary = [
        'required_lines' => 0,
        'checked_lines' => 0,
        'required_units' => 0,
        'checked_units' => 0,
        'percent' => 0,
        'tracking_available' => false,
        'last_checked_at' => null,
        'last_checked_by' => '',
    ];
    $errors = ['production' => null, 'packing' => null];

    try {
        $bakeList = bakery_production_bake_list($db, $date);
        $productionSummary['has_daily'] = !empty($bakeList['has_daily']);
        $productionSummary['target_source'] = !empty($bakeList['committed']) ? 'committed_plan' : 'demand';
        $productionSummary['plan_available'] = table_exists($db, 'production_plan_items');
        $productionSummary['inventory_available'] = table_exists($db, 'product_inventory_days');

        $demandByProduct = [];
        $targetByProduct = [];
        foreach ($bakeList['items'] as $item) {
            $productId = (int)$item['product_id'];
            $demandByProduct[$productId] = (int)$item['demand_quantity'];
            $targetByProduct[$productId] = (int)$item['bake_quantity'];
        }
        $productionSummary['demand'] = array_sum($demandByProduct);
        // Saved drafts are not the bake target; they only tell the release step there is something to commit.
        $draftByProduct = $productionSummary['plan_available'] ? bakery_production_plan_draft_quantities($db, $date) : [];
        $productionSummary['planned_products'] = count($draftByProduct);
        $committed = $productionSummary['target_source'] === 'committed_plan';

        $inventoryByProduct = [];
        if ($productionSummary['inventory_available']) {
            $inventoryStmt = $db->prepare(
                'SELECT product_id, produced_quantity, available_quantity, loaded_quantity
                 FROM product_inventory_days WHERE delivery_date = ?'
            );
            $inventoryStmt->execute([$date]);
            foreach ($inventoryStmt->fetchAll(PDO::FETCH_ASSOC) as $inventory) {
                $inventoryByProduct[(int)$inventory['product_id']] = $inventory;
            }
        }
        if (table_exists($db, 'inventory_movements')) {
            $madeStmt = $db->prepare(
                "SELECT im.created_at, COALESCE(u.display_name, '') AS made_by
                 FROM inventory_movements im
                 LEFT JOIN users u ON u.id = im.created_by_user_id
                 WHERE im.delivery_date = ? AND im.movement_type = 'production'
                 ORDER BY im.created_at DESC, im.id DESC
                 LIMIT 1"
            );
            $madeStmt->execute([$date]);
            $made = $madeStmt->fetch(PDO::FETCH_ASSOC);
            if ($made) {
                $productionSummary['last_made_at'] = (string)$made['created_at'];
                $productionSummary['last_made_by'] = (string)$made['made_by'];
            }
        }

        $productIds = array_values(array_unique(array_merge(
            array_keys($targetByProduct),
            array_keys($inventoryByProduct)
        )));
        if ($productIds) {
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $productStmt = $db->prepare(
                "SELECT p.id, p.name, COALESCE(dt.name, '') AS dough_type_name
                 FROM products p
                 LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
                 WHERE p.id IN ({$placeholders})"
            );
            $productStmt->execute($productIds);
            foreach ($productStmt->fetchAll(PDO::FETCH_ASSOC) as $product) {
                $productId = (int)$product['id'];
                $demandQuantity = (int)($demandByProduct[$productId] ?? 0);
                $targetQuantity = (int)($targetByProduct[$productId] ?? 0);
                $plannedQuantity = $committed ? $targetQuantity : null;
                $inventory = $inventoryByProduct[$productId] ?? [];
                $producedQuantity = (int)($inventory['produced_quantity'] ?? 0);
                $remainingQuantity = max(0, $targetQuantity - $producedQuantity);
                $productionRows[] = [
                    'product_id' => $productId,
                    'product_name' => (string)$product['name'],
                    'dough_type_name' => (string)$product['dough_type_name'],
                    'demand_quantity' => $demandQuantity,
                    'planned_quantity' => $plannedQuantity,
                    'target_quantity' => $targetQuantity,
                    'produced_quantity' => $producedQuantity,
                    'available_quantity' => (int)($inventory['available_quantity'] ?? 0),
                    'loaded_quantity' => (int)($inventory['loaded_quantity'] ?? 0),
                    'remaining_quantity' => $remainingQuantity,
                    'plan_gap' => $committed ? max(0, $demandQuantity - $targetQuantity) : 0,
                ];
                $productionSummary['target'] += $targetQuantity;
                $productionSummary['produced'] += min($producedQuantity, $targetQuantity);
                $productionSummary['remaining'] += $remainingQuantity;
            }
        }
        usort($productionRows, static function (array $a, array $b): int {
            if ($a['remaining_quantity'] !== $b['remaining_quantity']) {
                return $b['remaining_quantity'] <=> $a['remaining_quantity'];
            }
            return strcasecmp($a['product_name'], $b['product_name']);
        });
    } catch (Throwable $e) {
        error_log('kitchen state production: ' . $e->getMessage());
        $errors['production'] = $e->getMessage();
    }

    try {
        $packingLineMap = [];
        foreach (bakery_operating_demand_lines($db, $date) as $line) {
            $customerId = (int)($line['customer_id'] ?? 0);
            $productId = (int)($line['product_id'] ?? 0);
            $quantity = (int)($line['quantity'] ?? 0);
            if ($customerId <= 0 || $productId <= 0 || $quantity <= 0) {
                continue;
            }
            $packingLineMap["c{$customerId}_p{$productId}"] = [
                'product_id' => $productId,
                'product_name' => (string)($line['product_name'] ?? ('Product #' . $productId)),
                'quantity' => $quantity,
            ];
        }

        $packingChecks = [];
        $packingSummary['tracking_available'] = table_exists($db, 'pack_progress');
        if ($packingSummary['tracking_available']) {
            $packStmt = $db->prepare(
                'SELECT pp.line_key, pp.checked_at, COALESCE(u.display_name, \'Packing staff\') AS checked_by
                 FROM pack_progress pp
                 LEFT JOIN users u ON u.id = pp.checked_by_user_id
                 WHERE pp.pack_date = ?'
            );
            $packStmt->execute([$date]);
            foreach ($packStmt->fetchAll(PDO::FETCH_ASSOC) as $check) {
                $packingChecks[(string)$check['line_key']] = $check;
            }
        }

        foreach ($packingLineMap as $lineKey => $line) {
            $productId = $line['product_id'];
            if (!isset($packingProducts[$productId])) {
                $packingProducts[$productId] = [
                    'product_name' => $line['product_name'],
                    'required_lines' => 0,
                    'checked_lines' => 0,
                    'required_units' => 0,
                    'checked_units' => 0,
                ];
            }
            $packingSummary['required_lines']++;
            $packingSummary['required_units'] += $line['quantity'];
            $packingProducts[$productId]['required_lines']++;
            $packingProducts[$productId]['required_units'] += $line['quantity'];
            if (isset($packingChecks[$lineKey])) {
                $packingSummary['checked_lines']++;
                $packingSummary['checked_units'] += $line['quantity'];
                $packingProducts[$productId]['checked_lines']++;
                $packingProducts[$productId]['checked_units'] += $line['quantity'];
                $checkedAt = (string)($packingChecks[$lineKey]['checked_at'] ?? '');
                if ($checkedAt !== '' && ($packingSummary['last_checked_at'] === null || $checkedAt > $packingSummary['last_checked_at'])) {
                    $packingSummary['last_checked_at'] = $checkedAt;
                    $packingSummary['last_checked_by'] = (string)($packingChecks[$lineKey]['checked_by'] ?? 'Packing staff');
                }
            }
        }
        $packingSummary['percent'] = $packingSummary['required_lines'] > 0
            ? (int)round(($packingSummary['checked_lines'] / $packingSummary['required_lines']) * 100)
            : 0;
        uasort($packingProducts, static function (array $a, array $b): int {
            $aOpen = $a['required_lines'] - $a['checked_lines'];
            $bOpen = $b['required_lines'] - $b['checked_lines'];
            if ($aOpen !== $bOpen) {
                return $bOpen <=> $aOpen;
            }
            return strcasecmp($a['product_name'], $b['product_name']);
        });
    } catch (Throwable $e) {
        error_log('kitchen state packing: ' . $e->getMessage());
        $errors['packing'] = $e->getMessage();
    }

    return [
        'production_rows' => $productionRows,
        'production_summary' => $productionSummary,
        'packing_products' => $packingProducts,
        'packing_summary' => $packingSummary,
        'errors' => $errors,
    ];
}
