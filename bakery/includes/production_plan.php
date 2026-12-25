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

/**
 * Per-request bake list and commit header. Keyed by delivery date.
 * Plan writers clear this so a save in the same request is visible.
 * These buckets are used only while the demand memo is on.
 *
 * @return array{commit:array<string,?array>,committed_qty:array<string,?array>,bake:array<string,array>,draft:array<string,array>,summary:array<string,array>}
 */
function &bakery_production_plan_read_cache(): array
{
    static $cache = [
        'commit' => [],
        'committed_qty' => [],
        'bake' => [],
        'draft' => [],
        'summary' => [],
    ];
    return $cache;
}

function bakery_production_plan_read_memo_on(): bool
{
    return function_exists('bakery_demand_review_memo_enabled') && bakery_demand_review_memo_enabled();
}

function bakery_production_plan_read_forget(?string $date = null): void
{
    $cache = &bakery_production_plan_read_cache();
    if ($date === null || $date === '') {
        $cache['commit'] = [];
        $cache['committed_qty'] = [];
        $cache['bake'] = [];
        $cache['draft'] = [];
        $cache['summary'] = [];
        return;
    }
    unset($cache['commit'][$date], $cache['committed_qty'][$date], $cache['bake'][$date], $cache['draft'][$date]);
    foreach (array_keys($cache['summary']) as $summaryKey) {
        if (str_starts_with((string)$summaryKey, $date . '|')) {
            unset($cache['summary'][$summaryKey]);
        }
    }
}

function bakery_production_plan_write_forget(?string $date = null): void
{
    bakery_production_plan_read_forget($date);
    if (function_exists('bakery_production_make_ahead_forget')) {
        bakery_production_make_ahead_forget();
    } elseif (is_file(__DIR__ . '/production_cadence.php')) {
        require_once __DIR__ . '/production_cadence.php';
        bakery_production_make_ahead_forget();
    }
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
    bakery_production_plan_write_forget();
}

/**
 * Fetch the commit header for a date, or null.
 */
function bakery_production_plan_commit_get(PDO $db, string $date): ?array
{
    $cache = &bakery_production_plan_read_cache();
    $memo = bakery_production_plan_read_memo_on();
    if ($memo && !empty($cache['commit'][$date])) {
        return $cache['commit'][$date];
    }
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
    $commit = $row ?: null;
    if ($memo && $commit !== null) {
        $cache['commit'][$date] = $commit;
    }
    return $commit;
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
    bakery_production_plan_write_forget();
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
        bakery_production_plan_write_forget($date);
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
    $cache = &bakery_production_plan_read_cache();
    $memo = bakery_production_plan_read_memo_on();
    if ($memo && isset($cache['draft'][$date])) {
        return $cache['draft'][$date];
    }
    if (!table_exists($db, 'production_plan_items')) {
        if ($memo) {
            $cache['draft'][$date] = [];
        }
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
    if ($memo) {
        $cache['draft'][$date] = $out;
    }
    return $out;
}

/**
 * Committed bake quantities for a date, or null when the date is not committed.
 *
 * @return array<int,int>|null product_id => committed_quantity
 */
function bakery_production_plan_committed_quantities(PDO $db, string $date, ?array $knownCommit = null): ?array
{
    $cache = &bakery_production_plan_read_cache();
    $memo = bakery_production_plan_read_memo_on();
    if ($memo && array_key_exists($date, $cache['committed_qty'])) {
        return $cache['committed_qty'][$date];
    }
    $commit = $knownCommit ?? bakery_production_plan_commit_get($db, $date);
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
        if ($memo) {
            $cache['committed_qty'][$date] = $out;
        }
        return $out;
    }
    // Header exists but snapshot table is missing — use current saved items.
    $draft = bakery_production_plan_draft_quantities($db, $date);
    if ($memo) {
        $cache['committed_qty'][$date] = $draft;
    }
    return $draft;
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
 * A make-ahead product uses the pooled quantity on the first covered day
 * and 0 on later covered days. Committed: bake_quantity is the committed
 * snapshot; demand stays readable. demand_quantity stays that one delivery day.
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
    $cache = &bakery_production_plan_read_cache();
    $bakeMemo = function_exists('bakery_demand_review_memo_enabled') && bakery_demand_review_memo_enabled();
    if ($bakeMemo && isset($cache['bake'][$date])) {
        return $cache['bake'][$date];
    }
    $demand = bakery_operating_demand_by_product($db, $date);
    $state = bakery_production_plan_state($db, $date);
    $committedMap = bakery_production_plan_committed_quantities($db, $date, $state['commit']);
    $isCommitted = is_array($committedMap);
    if (!function_exists('bakery_production_make_ahead_bake_map')) {
        require_once __DIR__ . '/production_cadence.php';
    }
    $demandByProduct = [];
    foreach ($demand['by_product'] as $productId => $demandQty) {
        $demandByProduct[(int)$productId] = (int)$demandQty;
    }
    $bakeMap = $isCommitted ? [] : bakery_production_make_ahead_bake_map($db, $date, $demandByProduct);

    $productIds = array_keys($demandByProduct);
    if (!$isCommitted) {
        $productIds = array_values(array_unique(array_merge($productIds, array_keys($bakeMap))));
    }
    if ($isCommitted) {
        $productIds = array_values(array_unique(array_merge($productIds, array_keys($committedMap))));
    }

    $items = [];
    foreach ($productIds as $productId) {
        $productId = (int)$productId;
        $demandQty = (int)($demandByProduct[$productId] ?? 0);
        if ($isCommitted) {
            $bakeQty = (int)($committedMap[$productId] ?? 0);
            $source = 'committed_plan';
        } else {
            $bakeQty = (int)($bakeMap[$productId] ?? $demandQty);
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

    $items = bakery_production_bake_list_apply_make_ahead($db, $date, $items, $isCommitted);

    $list = [
        'available' => $state['available'],
        'committed' => $isCommitted,
        'commit' => $state['commit'],
        'changed_since' => $state['changed_since'],
        'has_daily' => !empty($demand['has_daily']),
        'items' => $items,
    ];
    if ($bakeMemo) {
        $cache['bake'][$date] = $list;
    }
    return $list;
}

/**
 * Overlay make-ahead pooling on bake-list rows. Products with N = 0, or a
 * missing make_ahead_days column, are returned unchanged. A committed date
 * keeps its snapshot bake_quantity; the pooled fields are still attached.
 *
 * @param list<array<string,mixed>> $items
 * @return list<array<string,mixed>>
 */
function bakery_production_bake_list_apply_make_ahead(PDO $db, string $date, array $items, bool $isCommitted): array
{
    if (!function_exists('bakery_production_make_ahead_days_map')) {
        require_once __DIR__ . '/production_cadence.php';
    }
    $daysMap = bakery_production_make_ahead_days_map($db);
    if ($daysMap === []) {
        return $items;
    }

    $byProduct = [];
    foreach ($items as $item) {
        $byProduct[(int)$item['product_id']] = $item;
    }

    $aheadByBake = [];
    foreach ($daysMap as $productId => $days) {
        $window = bakery_production_make_ahead_window($days, $date);
        if ($window === null) {
            continue;
        }
        $bakeDate = $window['bake_date'];
        if (!isset($aheadByBake[$bakeDate])) {
            $aheadByBake[$bakeDate] = bakery_production_make_ahead($db, $bakeDate);
        }
        $ahead = $aheadByBake[$bakeDate][$productId] ?? null;
        if ($ahead === null) {
            continue;
        }
        $row = $byProduct[$productId] ?? [
            'product_id' => $productId,
            'demand_quantity' => 0,
            'bake_quantity' => 0,
            'source' => $isCommitted ? 'committed_plan' : 'demand',
        ];
        $row['make_ahead_days'] = $days;
        $row['ahead_quantity'] = (int)$ahead['ahead_quantity'];
        $row['ahead_by_date'] = $ahead['by_date'];
        $row['ahead_cover_dates'] = $ahead['cover_dates'];
        $row['ahead_bake_date'] = $bakeDate;
        $coverCount = count($ahead['cover_dates']);
        $row['made_on'] = ($coverCount > 1 && $window['later_covered']) ? $bakeDate : null;
        $row['make_ahead_mismatch'] = false;
        $row['make_ahead_published'] = null;
        $row['make_ahead_needed'] = null;
        if (!$isCommitted && $coverCount > 1) {
            $row['bake_quantity'] = $window['later_covered'] ? 0 : (int)$ahead['ahead_quantity'];
            $row['source'] = $window['later_covered'] ? 'made_ahead' : 'make_ahead';
        }
        if ($isCommitted && $coverCount > 1) {
            $published = (int)$row['bake_quantity'];
            $needed = $window['later_covered'] ? 0 : (int)$ahead['ahead_quantity'];
            if ($published !== $needed) {
                $row['make_ahead_mismatch'] = true;
                $row['make_ahead_published'] = $published;
                $row['make_ahead_needed'] = $needed;
            }
        }
        if ((int)$row['bake_quantity'] <= 0 && (int)$row['demand_quantity'] <= 0 && (int)$row['ahead_quantity'] <= 0) {
            unset($byProduct[$productId]);
            continue;
        }
        $byProduct[$productId] = $row;
    }

    return array_values($byProduct);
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

    bakery_production_plan_write_forget($date);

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
    $cache = &bakery_production_plan_read_cache();
    $memo = bakery_production_plan_read_memo_on();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $day = (string)$row['delivery_date'];
        $out[$day] = $row;
        if ($memo) {
            $cache['commit'][$day] = $row;
        }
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
 * Materialize any unsaved demanded products into production_plan_items so a 1-click
 * commit from Production Center, Production Manager, or Daily Run never drops unedited
 * products to zero or fails when the regular cycle demand needs no manual overrides.
 *
 * Existing saved targets (including an intentional 0) are preserved.
 *
 * @return array<int,int> Full working plan map (product_id => planned_quantity)
 */
function bakery_production_plan_materialize_working(PDO $db, string $date, ?int $userId = null): array
{
    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if (!table_exists($db, 'production_plan_items')) {
        throw new RuntimeException('Saved production plans are not installed. Run database migrations.');
    }

    $demand = bakery_operating_demand_by_product($db, $date);
    $draft = bakery_production_plan_draft_quantities($db, $date);
    $committed = bakery_production_plan_committed_quantities($db, $date);
    if (!function_exists('bakery_production_make_ahead_bake_map')) {
        require_once __DIR__ . '/production_cadence.php';
    }
    $demandByProduct = [];
    foreach ($demand['by_product'] ?? [] as $productId => $demandQty) {
        $demandByProduct[(int)$productId] = max(0, (int)$demandQty);
    }
    $bakeMap = bakery_production_make_ahead_bake_map($db, $date, $demandByProduct);
    $daysMap = bakery_production_make_ahead_days_map($db);

    $toSave = [];
    $allowed = [];
    foreach ($bakeMap as $productId => $bakeQty) {
        $productId = (int)$productId;
        $bakeQty = max(0, (int)$bakeQty);
        $demandQty = (int)($demandByProduct[$productId] ?? 0);
        $makeAhead = isset($daysMap[$productId]);
        if ($productId <= 0) {
            continue;
        }
        if (!$makeAhead && $demandQty <= 0) {
            continue;
        }
        if ($makeAhead && $bakeQty <= 0 && $demandQty <= 0 && !array_key_exists($productId, $draft)) {
            continue;
        }
        if (!array_key_exists($productId, $draft)) {
            $fallbackQty = (is_array($committed) && array_key_exists($productId, $committed))
                ? max(0, (int)$committed[$productId])
                : ($makeAhead ? $bakeQty : $demandQty);
            $draft[$productId] = $fallbackQty;
            $toSave[$productId] = $fallbackQty;
            $allowed[$productId] = true;
        }
    }
    if ($toSave !== []) {
        bakery_production_plan_save_targets($db, [$date => $toSave], $allowed, $userId);
        bakery_production_plan_record_list_mark($db, $date, 'materialize', $toSave, $userId);
    }

    return $draft;
}

/**
 * Commit the full working plan for a delivery date (saved overrides + default demand).
 *
 * @return array{products_count:int,units_count:int,delivery_date:string}
 */
function bakery_production_plan_commit_working(PDO $db, string $date, ?int $userId = null): array
{
    bakery_production_plan_materialize_working($db, $date, $userId);
    return bakery_production_plan_commit($db, $date, $userId);
}

/**
 * Remember which plan rows Laura entered and which rows were filled from orders.
 * Stored on the existing plan-saved event so Match orders can refresh a filled
 * row whose number is still the order number.
 *
 * @param array<int,int> $quantities
 */
function bakery_production_plan_record_list_mark(
    PDO $db,
    string $date,
    string $source,
    array $quantities,
    ?int $userId = null
): void {
    if ($quantities === []) {
        return;
    }
    if (!function_exists('bakery_record_operational_event')) {
        require_once __DIR__ . '/operational_timeline.php';
    }
    if (!function_exists('bakery_record_operational_event') || !defined('BAKERY_OP_PRODUCTION_PLAN_SAVED')) {
        return;
    }
    $ids = [];
    $qtyMap = [];
    foreach ($quantities as $productId => $qty) {
        $productId = (int)$productId;
        if ($productId <= 0) {
            continue;
        }
        $ids[] = $productId;
        $qtyMap[(string)$productId] = max(0, (int)$qty);
    }
    if ($ids === []) {
        return;
    }
    $filled = in_array($source, ['materialize', 'sync_to_demand'], true);
    bakery_record_operational_event(
        $db,
        BAKERY_OP_PRODUCTION_PLAN_SAVED,
        ($filled ? 'Filled production targets from orders for ' : 'Saved kitchen-list targets for ')
            . date('D, M j', strtotime($date)),
        [
            'operational_date' => $date,
            'actor_user_id' => $userId,
            'metadata' => [
                'source' => $source,
                'delivery_date' => $date,
                'product_ids' => $ids,
                'quantities' => $qtyMap,
                'list_mark' => $filled ? 'filled' : 'hers',
            ],
        ]
    );
}

/**
 * Latest list marks for one bake date.
 *
 * @return array{hers:array<int,true>,filled:array<int,int>}
 */
function bakery_production_plan_list_marks(PDO $db, string $date): array
{
    $hers = [];
    $filled = [];
    if (!function_exists('bakery_operational_events_ready')) {
        require_once __DIR__ . '/operational_timeline.php';
    }
    if (!bakery_operational_events_ready($db) || !defined('BAKERY_OP_PRODUCTION_PLAN_SAVED')) {
        return ['hers' => $hers, 'filled' => $filled];
    }
    $stmt = $db->prepare(
        'SELECT metadata FROM operational_events
         WHERE event_type = ? AND operational_date = ?
         ORDER BY id ASC'
    );
    $stmt->execute([BAKERY_OP_PRODUCTION_PLAN_SAVED, $date]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $raw) {
        $meta = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($meta)) {
            continue;
        }
        $mark = (string)($meta['list_mark'] ?? '');
        $source = (string)($meta['source'] ?? '');
        if ($mark === '' && in_array($source, ['kitchen_note', 'plan_edit', 'save_and_send'], true)) {
            $mark = 'hers';
        }
        if ($mark === '' && in_array($source, ['materialize', 'sync_to_demand'], true)) {
            $mark = 'filled';
        }
        if ($mark !== 'hers' && $mark !== 'filled') {
            continue;
        }
        $qtyMap = is_array($meta['quantities'] ?? null) ? $meta['quantities'] : [];
        $ids = is_array($meta['product_ids'] ?? null) ? $meta['product_ids'] : array_keys($qtyMap);
        foreach ($ids as $productId) {
            $productId = (int)$productId;
            if ($productId <= 0) {
                continue;
            }
            if ($mark === 'hers') {
                $hers[$productId] = true;
                unset($filled[$productId]);
            } else {
                $filled[$productId] = (int)($qtyMap[(string)$productId] ?? $qtyMap[$productId] ?? 0);
                unset($hers[$productId]);
            }
        }
    }
    return ['hers' => $hers, 'filled' => $filled];
}

/**
 * What Match orders would change. A number Laura entered stays, including 0.
 * A row filled from orders, still equal to that fill, takes the current order.
 * Products with orders and no saved number take the order quantity.
 *
 * @return array{
 *   take_order:int,
 *   keep_list:int,
 *   take_order_ids:list<int>,
 *   keep_list_ids:list<int>,
 *   order_quantities:array<int,int>,
 *   demand_by_product:array<int,int>,
 *   existing:array<int,int>,
 *   bake_map:array<int,int>,
 *   days_map:array<int,mixed>
 * }
 */
function bakery_production_plan_match_preview(PDO $db, string $date): array
{
    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if (!function_exists('bakery_production_make_ahead_bake_map')) {
        require_once __DIR__ . '/production_cadence.php';
    }

    $demand = bakery_operating_demand_by_product($db, $date);
    $existing = bakery_production_plan_draft_quantities($db, $date);
    $marks = bakery_production_plan_list_marks($db, $date);
    $demandByProduct = [];
    foreach ($demand['by_product'] ?? [] as $productId => $qty) {
        $demandByProduct[(int)$productId] = max(0, (int)$qty);
    }
    $bakeMap = bakery_production_make_ahead_bake_map($db, $date, $demandByProduct);
    $daysMap = bakery_production_make_ahead_days_map($db);

    $takeIds = [];
    $keepIds = [];
    $orderQuantities = [];
    foreach ($bakeMap as $productId => $qty) {
        $productId = (int)$productId;
        if ($productId <= 0) {
            continue;
        }
        $qty = max(0, (int)$qty);
        $demandQty = (int)($demandByProduct[$productId] ?? 0);
        if (isset($daysMap[$productId]) && $qty <= 0 && $demandQty <= 0 && !array_key_exists($productId, $existing)) {
            continue;
        }
        $saved = array_key_exists($productId, $existing);
        $hers = !empty($marks['hers'][$productId]);
        $filledQty = $marks['filled'][$productId] ?? null;
        $refreshable = $saved
            && !$hers
            && $filledQty !== null
            && (int)$existing[$productId] === (int)$filledQty;
        if ($saved && !$refreshable) {
            $keepIds[] = $productId;
            continue;
        }
        if ($qty <= 0 && $demandQty <= 0 && !$saved) {
            continue;
        }
        $takeIds[] = $productId;
        $orderQuantities[$productId] = $qty;
    }

    foreach ($existing as $productId => $unusedQty) {
        $productId = (int)$productId;
        if ($productId > 0 && !in_array($productId, $keepIds, true) && !in_array($productId, $takeIds, true)) {
            $keepIds[] = $productId;
        }
    }

    return [
        'take_order' => count($takeIds),
        'keep_list' => count($keepIds),
        'take_order_ids' => $takeIds,
        'keep_list_ids' => $keepIds,
        'order_quantities' => $orderQuantities,
        'demand_by_product' => $demandByProduct,
        'existing' => $existing,
        'bake_map' => $bakeMap,
        'days_map' => $daysMap,
    ];
}

/**
 * Sync saved production_plan_items to current operating demand.
 *
 * Default keeps the older full rewrite: every demanded product takes the order
 * number, and a saved row that orders no longer name is set to 0. Production
 * Center Match orders passes $preserveSaved so a saved kitchen-list number,
 * including 0, stays exactly as saved and only products with no saved number
 * take the order quantity.
 *
 * @return array{saved:int,committed:bool,products_count:int,units_count:int,delivery_date:string,take_order:int,keep_list:int}
 */
function bakery_production_plan_sync_to_demand(
    PDO $db,
    string $date,
    ?int $userId = null,
    bool $commitAfter = false,
    bool $preserveSaved = false
): array {
    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if (!table_exists($db, 'production_plan_items')) {
        throw new RuntimeException('Saved production plans are not installed. Run database migrations.');
    }

    if (function_exists('bakery_production_make_ahead_forget')) {
        bakery_production_make_ahead_forget();
    }
    $preview = bakery_production_plan_match_preview($db, $date);
    $planned = [];
    $allowed = [];
    if ($preserveSaved) {
        $planned = $preview['order_quantities'];
        foreach ($planned as $productId => $unusedQty) {
            $allowed[(int)$productId] = true;
        }
    } else {
        $existing = $preview['existing'];
        $demandByProduct = $preview['demand_by_product'];
        $bakeMap = $preview['bake_map'];
        $daysMap = $preview['days_map'];
        foreach ($bakeMap as $productId => $qty) {
            $productId = (int)$productId;
            if ($productId <= 0) {
                continue;
            }
            $qty = max(0, (int)$qty);
            $demandQty = (int)($demandByProduct[$productId] ?? 0);
            if (isset($daysMap[$productId]) && $qty <= 0 && $demandQty <= 0 && !array_key_exists($productId, $existing)) {
                continue;
            }
            $planned[$productId] = $qty;
            $allowed[$productId] = true;
        }
        foreach ($existing as $productId => $unusedOldQty) {
            $productId = (int)$productId;
            if ($productId > 0 && !array_key_exists($productId, $planned)) {
                $planned[$productId] = 0;
                $allowed[$productId] = true;
            }
        }
    }

    $saved = 0;
    if ($planned !== []) {
        $saved = bakery_production_plan_save_targets($db, [$date => $planned], $allowed, $userId);
        // Always mark order-filled numbers, so Production Manager's sync never
        // turns them into "Laura's list" rows that Match orders can't refresh.
        bakery_production_plan_record_list_mark($db, $date, 'sync_to_demand', $planned, $userId);
    }

    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_PRODUCTION_PLAN_SAVED')) {
        bakery_record_operational_event(
            $db,
            BAKERY_OP_PRODUCTION_PLAN_SAVED,
            ($preserveSaved
                ? 'Filled kitchen-list gaps from customer orders for '
                : 'Synced production plan to customer orders for ') . date('D, M j', strtotime($date)),
            [
                'operational_date' => $date,
                'actor_user_id' => $userId,
                'metadata' => [
                    'targets_saved' => $saved,
                    'source' => 'sync_to_demand',
                    'kept_list' => (int)$preview['keep_list'],
                    'took_orders' => (int)$preview['take_order'],
                ],
            ]
        );
    }

    $draft = bakery_production_plan_draft_quantities($db, $date);
    $committed = false;
    $productsCount = count(array_filter($draft, static fn(int $q): bool => $q > 0));
    $unitsCount = (int)array_sum($draft);
    if ($commitAfter && $draft !== []) {
        $commitResult = bakery_production_plan_commit($db, $date, $userId);
        $committed = true;
        $productsCount = (int)$commitResult['products_count'];
        $unitsCount = (int)$commitResult['units_count'];
    }

    return [
        'saved' => $saved,
        'committed' => $committed,
        'products_count' => $productsCount,
        'units_count' => $unitsCount,
        'delivery_date' => $date,
        'take_order' => (int)$preview['take_order'],
        'keep_list' => (int)$preview['keep_list'],
    ];
}

/**
 * Summarize customer order changes vs the regular weekly standing cycle, plan/bake alignment,
 * and downstream output coverage (Confirmed Made -> Packed -> Loaded on Vans) for one delivery date.
 *
 * @param list<int>|null $allowedProductIds
 * @return array<string,mixed>
 */
function bakery_production_order_changes_summary(PDO $db, string $date, ?array $allowedProductIds = null): array
{
    $allowedKey = 'all';
    if (is_array($allowedProductIds)) {
        $ids = array_values(array_unique(array_map('intval', $allowedProductIds)));
        sort($ids);
        $allowedKey = implode(',', $ids);
    }
    $cache = &bakery_production_plan_read_cache();
    $summaryKey = $date . '|' . $allowedKey;
    $summaryMemo = function_exists('bakery_demand_review_memo_enabled') && bakery_demand_review_memo_enabled();
    if ($summaryMemo && isset($cache['summary'][$summaryKey])) {
        return $cache['summary'][$summaryKey];
    }
    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Invalid delivery date');
    }
    if (!function_exists('bakery_inventory_ready')) {
        require_once __DIR__ . '/product_inventory.php';
    }
    if (!function_exists('bakery_pack_line_key')) {
        require_once __DIR__ . '/pack_list.php';
    }

    $allowedSet = is_array($allowedProductIds)
        ? array_fill_keys(array_map('intval', $allowedProductIds), true)
        : null;

    $review = bakery_demand_review_build($db, $date, []);
    $demandLines = bakery_operating_demand_lines($db, $date);
    $bakeList = bakery_production_bake_list($db, $date);
    $draft = bakery_production_plan_draft_quantities($db, $date);
    $commitDiff = !empty($bakeList['committed']) ? bakery_production_commit_diff($db, $date) : [];
    if ($allowedSet !== null && $commitDiff !== []) {
        $commitDiff = array_values(array_filter(
            $commitDiff,
            static fn(array $r): bool => isset($allowedSet[(int)$r['product_id']])
        ));
    }

    $standingByProduct = [];
    $productNames = [];
    $customerReasonsByProduct = [];
    $changedCustomers = 0;
    $oneOffCustomers = 0;
    $pausedCustomers = 0;

    foreach ($review['customers'] ?? [] as $customer) {
        $state = (string)($customer['state'] ?? '');
        $cname = (string)($customer['customer_name'] ?? '');
        $sawCustomerDiff = false;
        $sawOneOff = false;
        $sawPaused = false;

        $isSkippedOrPaused = !empty($customer['customer_skipped'])
            || (!empty($customer['paused']) && empty($customer['has_daily']));
        $useDaily = !empty($customer['has_daily']) && $state !== 'missing_daily';
        if ($useDaily && $state === 'empty_daily') {
            $hasDailyQty = false;
            foreach ($customer['line_map'] ?? [] as $line) {
                if (($line['daily_qty'] ?? null) !== null && (int)$line['daily_qty'] > 0) {
                    $hasDailyQty = true;
                    break;
                }
            }
            if (!$hasDailyQty && empty($customer['standing_fill_blocked'])) {
                $useDaily = false;
            }
        }

        foreach ($customer['line_map'] ?? [] as $pid => $line) {
            $pid = (int)$pid;
            if ($pid <= 0 || ($allowedSet !== null && !isset($allowedSet[$pid]))) {
                continue;
            }
            $pname = (string)($line['product_name'] ?? '');
            if ($pname !== '') {
                $productNames[$pid] = $pname;
            }
            $sQty = (int)($line['standing_qty'] ?? 0);
            if ($sQty > 0) {
                $standingByProduct[$pid] = ($standingByProduct[$pid] ?? 0) + $sQty;
            }

            if ($isSkippedOrPaused) {
                if ($sQty > 0) {
                    $sawPaused = true;
                    $customerReasonsByProduct[$pid][] = [
                        'customer_name' => $cname,
                        'kind' => !empty($customer['customer_skipped']) ? 'skipped' : 'paused',
                        'from' => $sQty,
                        'to' => 0,
                        'delta' => -$sQty,
                    ];
                }
                continue;
            }

            if ($useDaily) {
                $dQty = $line['daily_qty'] !== null ? (int)$line['daily_qty'] : 0;
                if ($dQty !== $sQty) {
                    if ($sQty === 0 && $dQty > 0) {
                        $sawOneOff = true;
                        $kind = 'added';
                    } else {
                        $sawCustomerDiff = true;
                        $kind = $dQty === 0 ? 'removed' : 'changed';
                    }
                    $customerReasonsByProduct[$pid][] = [
                        'customer_name' => $cname,
                        'kind' => $kind,
                        'from' => $sQty,
                        'to' => $dQty,
                        'delta' => $dQty - $sQty,
                    ];
                }
            }
        }

        if ($sawPaused) {
            $pausedCustomers++;
        } elseif ($sawOneOff && !$sawCustomerDiff && empty($customer['has_standing'])) {
            $oneOffCustomers++;
        } elseif ($sawCustomerDiff || $sawOneOff) {
            $changedCustomers++;
        }
    }

    $demandByProduct = [];
    $allPackLineKeys = [];
    $orderedStopsByProduct = [];
    foreach ($demandLines as $line) {
        $pid = (int)($line['product_id'] ?? 0);
        $qty = (int)($line['quantity'] ?? 0);
        $cid = (int)($line['customer_id'] ?? 0);
        if ($pid <= 0 || $qty <= 0 || ($allowedSet !== null && !isset($allowedSet[$pid]))) {
            continue;
        }
        $demandByProduct[$pid] = ($demandByProduct[$pid] ?? 0) + $qty;
        // Standard Pan Dulce route fills are part of the regular weekly cycle baseline, not customer order exceptions.
        if (((string)($line['source'] ?? '')) === 'pan_dulce_standard') {
            $standingByProduct[$pid] = ($standingByProduct[$pid] ?? 0) + $qty;
        }
        if (($line['product_name'] ?? '') !== '') {
            $productNames[$pid] = (string)$line['product_name'];
        }
        if ($cid > 0) {
            $key = bakery_pack_line_key($cid, $pid);
            $allPackLineKeys[$key] = ['product_id' => $pid, 'quantity' => $qty];
            $orderedStopsByProduct[$pid][$cid] = true;
        }
    }

    $bakeByProduct = [];
    foreach ($bakeList['items'] ?? [] as $item) {
        $pid = (int)$item['product_id'];
        if ($pid <= 0 || ($allowedSet !== null && !isset($allowedSet[$pid]))) {
            continue;
        }
        $bakeByProduct[$pid] = (int)$item['bake_quantity'];
    }

    $inventoryReady = bakery_inventory_ready($db);
    $invByProduct = [];
    if ($inventoryReady && table_exists($db, 'product_inventory_days')) {
        $invStmt = $db->prepare(
            'SELECT product_id, COALESCE(available_quantity, 0) AS available_quantity,
                    COALESCE(produced_quantity, 0) AS produced_quantity,
                    COALESCE(loaded_quantity, 0) AS loaded_quantity
             FROM product_inventory_days
             WHERE delivery_date = ?'
        );
        $invStmt->execute([$date]);
        foreach ($invStmt->fetchAll(PDO::FETCH_ASSOC) as $invRow) {
            $pid = (int)$invRow['product_id'];
            if ($allowedSet !== null && !isset($allowedSet[$pid])) {
                continue;
            }
            $invByProduct[$pid] = [
                'available_quantity' => (int)$invRow['available_quantity'],
                'produced_quantity' => (int)$invRow['produced_quantity'],
                'loaded_quantity' => (int)$invRow['loaded_quantity'],
            ];
        }
    }

    $allProductIds = array_values(array_unique(array_merge(
        array_keys($standingByProduct),
        array_keys($demandByProduct),
        array_keys($bakeByProduct),
        array_keys($draft),
        array_keys($invByProduct)
    )));
    if ($allowedSet !== null) {
        $allProductIds = array_values(array_filter(
            $allProductIds,
            static fn(int $pid): bool => isset($allowedSet[$pid])
        ));
    }

    $missingNames = array_values(array_filter(
        $allProductIds,
        static fn(int $pid): bool => !isset($productNames[$pid]) || $productNames[$pid] === ''
    ));
    if ($missingNames !== [] && table_exists($db, 'products')) {
        $ph = implode(',', array_fill(0, count($missingNames), '?'));
        $nStmt = $db->prepare("SELECT id, name FROM products WHERE id IN ({$ph})");
        $nStmt->execute($missingNames);
        foreach ($nStmt->fetchAll(PDO::FETCH_ASSOC) as $nRow) {
            $productNames[(int)$nRow['id']] = (string)$nRow['name'];
        }
    }

    $coveredByProduct = $inventoryReady && $allProductIds !== []
        ? bakery_inventory_finished_goods_coverage($db, $date, $allProductIds, $invByProduct)
        : [];

    $checkedMap = [];
    if ($allPackLineKeys !== [] && bakery_pack_progress_ready($db)) {
        $pStmt = $db->prepare('SELECT line_key FROM pack_progress WHERE pack_date = ?');
        $pStmt->execute([$date]);
        foreach ($pStmt->fetchAll(PDO::FETCH_COLUMN) as $lk) {
            $checkedMap[(string)$lk] = true;
        }
    }
    $packCheckedLines = 0;
    $packedByProduct = [];
    foreach ($allPackLineKeys as $lk => $meta) {
        if (isset($checkedMap[$lk])) {
            $packCheckedLines++;
            $pid = (int)$meta['product_id'];
            $packedByProduct[$pid] = ($packedByProduct[$pid] ?? 0) + (int)$meta['quantity'];
        }
    }
    $packTotalLines = count($allPackLineKeys);

    $productOrderChanges = [];
    $shortProducts = [];
    $extraProducts = [];
    $outputShortProducts = [];

    $sumStanding = 0;
    $sumDemand = 0;
    $sumWorkingPlan = 0;
    $sumBakeTarget = 0;
    $sumMade = 0;
    $sumAvailable = 0;
    $sumLoaded = 0;
    $sumCovered = 0;

    foreach ($allProductIds as $pid) {
        $sQty = (int)($standingByProduct[$pid] ?? 0);
        $dQty = (int)($demandByProduct[$pid] ?? 0);
        $bQty = (int)($bakeByProduct[$pid] ?? 0);
        $hasDraft = array_key_exists($pid, $draft);
        $pQty = $hasDraft ? max(0, (int)$draft[$pid]) : (!empty($bakeList['committed']) ? $bQty : $dQty);
        $inv = $invByProduct[$pid] ?? ['available_quantity' => 0, 'produced_quantity' => 0, 'loaded_quantity' => 0];
        $madeQty = (int)$inv['produced_quantity'];
        $availQty = (int)$inv['available_quantity'];
        $loadQty = (int)$inv['loaded_quantity'];
        $covQty = (int)($coveredByProduct[$pid] ?? ($availQty + $loadQty));
        $pname = $productNames[$pid] ?? ('#' . $pid);

        $sumStanding += $sQty;
        $sumDemand += $dQty;
        $sumWorkingPlan += $pQty;
        $sumBakeTarget += $bQty;
        $sumMade += $madeQty;
        $sumAvailable += $availQty;
        $sumLoaded += $loadQty;
        $sumCovered += $covQty;

        $reasons = $customerReasonsByProduct[$pid] ?? [];
        if ($dQty !== $sQty || $reasons !== []) {
            usort($reasons, static fn(array $a, array $b): int => abs((int)$b['delta']) <=> abs((int)$a['delta']));
            $productOrderChanges[] = [
                'product_id' => $pid,
                'product_name' => $pname,
                'standing_qty' => $sQty,
                'demand_qty' => $dQty,
                'delta' => $dQty - $sQty,
                'reasons' => array_slice($reasons, 0, 6),
                'reason_count' => count($reasons),
            ];
        }

        $compareTarget = !empty($bakeList['committed']) ? $bQty : $pQty;
        if ($dQty > 0 && $compareTarget < $dQty) {
            $shortProducts[] = [
                'product_id' => $pid,
                'product_name' => $pname,
                'bake_qty' => $compareTarget,
                'planned_qty' => $pQty,
                'demand_qty' => $dQty,
                'short_qty' => $dQty - $compareTarget,
            ];
        } elseif ($compareTarget > $dQty && $compareTarget > 0) {
            $extraProducts[] = [
                'product_id' => $pid,
                'product_name' => $pname,
                'bake_qty' => $compareTarget,
                'demand_qty' => $dQty,
                'extra_qty' => $compareTarget - $dQty,
            ];
        }

        if ($inventoryReady && $dQty > 0 && $madeQty > 0 && $covQty < $dQty) {
            $outputShortProducts[] = [
                'product_id' => $pid,
                'product_name' => $pname,
                'made_qty' => $madeQty,
                'covered_qty' => $covQty,
                'demand_qty' => $dQty,
                'short_qty' => $dQty - $covQty,
            ];
        }
    }

    usort($productOrderChanges, static function (array $a, array $b): int {
        $cmp = abs((int)$b['delta']) <=> abs((int)$a['delta']);
        return $cmp !== 0 ? $cmp : strcasecmp($a['product_name'], $b['product_name']);
    });
    usort($shortProducts, static fn(array $a, array $b): int => ((int)$b['short_qty']) <=> ((int)$a['short_qty']));
    usort($outputShortProducts, static fn(array $a, array $b): int => ((int)$b['short_qty']) <=> ((int)$a['short_qty']));

    $loadProgress = $inventoryReady && function_exists('bakery_inventory_load_progress')
        ? bakery_inventory_load_progress($db, $date)
        : ['drivers_with_work' => 0, 'incomplete' => []];
    $driversWithWork = (int)($loadProgress['drivers_with_work'] ?? 0);
    $driversIncomplete = count($loadProgress['incomplete'] ?? []);

    $summary = [
        'date' => $date,
        'standing_units' => $sumStanding,
        'demand_units' => $sumDemand,
        'order_delta' => $sumDemand - $sumStanding,
        'changed_customers' => $changedCustomers,
        'one_off_customers' => $oneOffCustomers,
        'paused_customers' => $pausedCustomers,
        'product_order_changes' => $productOrderChanges,
        'committed' => !empty($bakeList['committed']),
        'commit' => $bakeList['commit'] ?? null,
        'drift_count' => (int)($bakeList['changed_since']['count'] ?? 0),
        'drift_examples' => $bakeList['changed_since']['examples'] ?? [],
        'commit_diff' => $commitDiff,
        'working_plan_units' => $sumWorkingPlan,
        'bake_units' => $sumBakeTarget,
        'plan_gap_units' => (!empty($bakeList['committed']) ? $sumBakeTarget : $sumWorkingPlan) - $sumDemand,
        'short_products' => $shortProducts,
        'extra_products' => $extraProducts,
        'output' => [
            'inventory_ready' => $inventoryReady,
            'target_units' => $sumBakeTarget,
            'made_units' => $sumMade,
            'left_units' => max(0, $sumBakeTarget - $sumMade),
            'available_units' => $sumAvailable,
            'loaded_units' => $sumLoaded,
            'covered_units' => $sumCovered,
            'output_short_products' => $outputShortProducts,
            'packed_by_product' => $packedByProduct,
            'stops_by_product' => array_map('count', $orderedStopsByProduct),
            'pack_checked_lines' => $packCheckedLines,
            'pack_total_lines' => $packTotalLines,
            'pack_percent' => $packTotalLines > 0 ? (int)round(($packCheckedLines / $packTotalLines) * 100) : 0,
            'drivers_with_work' => $driversWithWork,
            'drivers_loaded' => max(0, $driversWithWork - $driversIncomplete),
            'drivers_incomplete' => $driversIncomplete,
        ],
    ];
    if ($summaryMemo) {
        $cache['summary'][$summaryKey] = $summary;
    }
    return $summary;
}

/**
 * Cycle chip label. English keeps "Wed 12/23"; Spanish reads "Mié 23/12".
 */
function bakery_production_cycle_day_label(string $date): string
{
    $ts = strtotime($date);
    if ($ts === false) {
        return $date;
    }
    if (!function_exists('bakery_locale') || bakery_locale() !== 'es' || !function_exists('bakery_day_names')) {
        return date('D n/j', $ts);
    }
    $short = bakery_day_names(true);
    $weekday = (string)($short[(int)date('N', $ts)] ?? date('D', $ts));
    return $weekday . ' ' . date('j/n', $ts);
}

/**
 * Regular bake-cycle window around a delivery date (e.g. Friday's Sat/Sun/Mon cover window,
 * Tuesday's Wed/Thu/Fri Sour Flour window, or weekday bake -> next-day delivery).
 *
 * @param list<int>|null $allowedProductIds
 * @return array{
 *   selected_date:string,
 *   home_delivery_date:string,
 *   bake_dates:list<string>,
 *   families:list<string>,
 *   days:list<array<string,mixed>>
 * }
 */
function bakery_production_cycle_window(
    PDO $db,
    string $selectedDeliveryDate,
    ?array $allowedProductIds = null,
    ?string $today = null
): array {
    if (!function_exists('bakery_production_cadence_delivery_legs')) {
        require_once __DIR__ . '/production_cadence.php';
    }
    $today = $today ?: date('Y-m-d');
    // Home stays the next delivery day. The sheet is keyed on delivery date.
    // The Baker Day label names the bake day that feeds that delivery.
    $homeDeliveryDate = date('Y-m-d', strtotime($today . ' +1 day'));
    $dt = DateTime::createFromFormat('!Y-m-d', $selectedDeliveryDate);
    if (!$dt || $dt->format('Y-m-d') !== $selectedDeliveryDate) {
        $selectedDeliveryDate = $homeDeliveryDate;
    }

    $activeFamilies = [
        BAKERY_PRODUCTION_CADENCE_DAILY => true,
        BAKERY_PRODUCTION_CADENCE_SOUR_FLOUR => true,
    ];
    if (is_array($allowedProductIds)) {
        $activeFamilies = [];
        if ($allowedProductIds !== [] && table_exists($db, 'products')) {
            $ph = implode(',', array_fill(0, count($allowedProductIds), '?'));
            $fStmt = $db->prepare(
                "SELECT DISTINCT pl.name
                 FROM products p
                 LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
                 LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
                 WHERE p.id IN ({$ph})"
            );
            $fStmt->execute(array_values(array_map('intval', $allowedProductIds)));
            foreach ($fStmt->fetchAll(PDO::FETCH_COLUMN) as $lineName) {
                $fam = bakery_production_cadence_family((string)$lineName);
                $activeFamilies[$fam] = true;
            }
        }
        if ($activeFamilies === []) {
            $activeFamilies[BAKERY_PRODUCTION_CADENCE_DAILY] = true;
        }
    }

    $coverMap = [];
    $bakeDates = [];
    foreach (bakery_production_cadence_delivery_legs($selectedDeliveryDate) as $leg) {
        $fam = (string)$leg['family'];
        if (!isset($activeFamilies[$fam])) {
            continue;
        }
        $bakeDates[(string)$leg['bake_date']] = true;
        foreach ($leg['cover_dates'] as $cd) {
            $coverMap[$cd]['families'][$fam] = true;
            $coverMap[$cd]['bake_dates'][(string)$leg['bake_date']] = true;
        }
    }
    // Also include today's active bake cover dates when viewing today/tomorrow so multi-day cycles stay visible.
    if ($selectedDeliveryDate === $homeDeliveryDate || $selectedDeliveryDate === $today) {
        foreach (array_keys($activeFamilies) as $fam) {
            foreach (bakery_production_cadence_cover_dates($fam, $today) as $cd) {
                $bakeDates[$today] = true;
                $coverMap[$cd]['families'][$fam] = true;
                $coverMap[$cd]['bake_dates'][$today] = true;
            }
        }
    }
    if (!isset($coverMap[$selectedDeliveryDate])) {
        $coverMap[$selectedDeliveryDate] = [
            'families' => $activeFamilies,
            'bake_dates' => [],
        ];
    }
    if (!function_exists('bakery_production_make_ahead_days_map')) {
        require_once __DIR__ . '/production_cadence.php';
    }
    $makeAheadDays = bakery_production_make_ahead_days_map($db);
    if ($makeAheadDays !== []) {
        if (is_array($allowedProductIds)) {
            $makeAheadDays = array_intersect_key($makeAheadDays, array_fill_keys(array_map('intval', $allowedProductIds), true));
        }
        foreach ($makeAheadDays as $days) {
            $window = bakery_production_make_ahead_window((int)$days, $selectedDeliveryDate);
            if ($window === null) {
                continue;
            }
            $bakeDates[$window['bake_date']] = true;
            foreach ($window['cover_dates'] as $coverDate) {
                $coverMap[$coverDate]['families']['make_ahead'] = true;
                $coverMap[$coverDate]['bake_dates'][$window['bake_date']] = true;
            }
        }
    }
    ksort($coverMap);

    $allowedSet = is_array($allowedProductIds)
        ? array_fill_keys(array_map('intval', $allowedProductIds), true)
        : null;
    $inventoryReady = function_exists('bakery_inventory_ready') && bakery_inventory_ready($db);

    $producedByDate = [];
    $coverDates = array_keys($coverMap);
    if ($inventoryReady && $coverDates !== [] && table_exists($db, 'product_inventory_days')) {
        $placeholders = implode(',', array_fill(0, count($coverDates), '?'));
        $pStmt = $db->prepare(
            "SELECT delivery_date, product_id, COALESCE(produced_quantity, 0) AS produced_quantity
             FROM product_inventory_days WHERE delivery_date IN ({$placeholders})"
        );
        $pStmt->execute(array_values($coverDates));
        foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $producedRow) {
            $producedByDate[(string)$producedRow['delivery_date']][(int)$producedRow['product_id']] = (int)$producedRow['produced_quantity'];
        }
    }

    $days = [];
    foreach ($coverMap as $coverDate => $meta) {
        $bakeList = bakery_production_bake_list($db, $coverDate);
        $producedByProduct = $producedByDate[$coverDate] ?? [];
        $targetUnits = 0;
        $madeUnits = 0;
        $demandUnits = 0;
        foreach ($bakeList['items'] ?? [] as $item) {
            $pid = (int)$item['product_id'];
            if ($allowedSet !== null && !isset($allowedSet[$pid])) {
                continue;
            }
            $t = max(0, (int)$item['bake_quantity']);
            $m = max(0, (int)($producedByProduct[$pid] ?? 0));
            $targetUnits += $t;
            $madeUnits += min($m, $t);
            $demandUnits += max(0, (int)$item['demand_quantity']);
        }
        $leftUnits = max(0, $targetUnits - $madeUnits);
        $days[] = [
            'date' => $coverDate,
            'label' => bakery_production_cycle_day_label($coverDate),
            'families' => array_keys($meta['families'] ?? []),
            'bake_dates' => array_keys($meta['bake_dates'] ?? []),
            'target_units' => $targetUnits,
            'made_units' => $madeUnits,
            'left_units' => $leftUnits,
            'demand_units' => $demandUnits,
            'committed' => !empty($bakeList['committed']),
            'drift_count' => (int)($bakeList['changed_since']['count'] ?? 0),
            'complete' => $targetUnits > 0 && $leftUnits === 0,
            'is_selected' => $coverDate === $selectedDeliveryDate,
        ];
    }

    return [
        'selected_date' => $selectedDeliveryDate,
        'home_delivery_date' => $homeDeliveryDate,
        'bake_dates' => array_keys($bakeDates),
        'families' => array_keys($activeFamilies),
        'days' => $days,
    ];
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
