<?php
/**
 * Demand confirmation — the "Tomorrow, confirmed" ritual.
 *
 * A manager confirms that the dated demand for one operating date has been
 * reviewed and is ready for the next stage. When the demand_confirmations
 * table is installed, Daily Run stage 1 is complete only after confirmation,
 * which hard-gates later-stage closeout progress. Drift after confirmation is
 * derived from operational_events, not stored.
 *
 * Runtime-tolerant: when the demand_confirmations table is missing, state
 * lookups report 'available' => false and Daily Run falls back to
 * generation-completeness only (mirrors the operational_timeline / closeout
 * patterns).
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/demand_review.php';
if (file_exists(__DIR__ . '/operational_timeline.php')) {
    require_once __DIR__ . '/operational_timeline.php';
}

function bakery_demand_confirmation_ready(PDO $db): bool
{
    return table_exists($db, 'demand_confirmations');
}

/**
 * Create the table from the schema file when missing (local/dev convenience;
 * production gets it via scripts/run_migrations.php).
 */
function bakery_demand_confirmation_ensure(PDO $db): void
{
    if (bakery_demand_confirmation_ready($db)) {
        return;
    }
    $path = dirname(__DIR__) . '/database/schema/031_demand_confirmations.sql';
    if (!is_readable($path)) {
        return;
    }
    $sql = file_get_contents($path);
    if ($sql === false || trim($sql) === '') {
        return;
    }
    $db->exec($sql);
}

/**
 * Fetch the confirmation row for a date, or null.
 */
function bakery_demand_confirmation_get(PDO $db, string $date): ?array
{
    if (!bakery_demand_confirmation_ready($db)) {
        return null;
    }
    $stmt = $db->prepare('
        SELECT operating_date, confirmed_at, confirmed_by_user_id,
               customers_count, units_count
        FROM demand_confirmations
        WHERE operating_date = ?
        LIMIT 1
    ');
    $stmt->execute([$date]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Event types that mean "demand for this date changed". Status progression
 * and delivery events are deliberately excluded — they are execution, not demand.
 *
 * Day skip / unskip, production cut, and production assign are included because
 * those writers already record them. Production cut and assign also write
 * per-store quantity events; the change list drops the summary row when those
 * store lines are present so one cut is not counted twice.
 */
function bakery_demand_change_event_types(): array
{
    return [
        'daily_order_generated',
        'daily_order_quantity_changed',
        'daily_order_item_added',
        'daily_order_cleared',
        'daily_order_day_skipped',
        'daily_order_day_unskipped',
        'portal_daily_changed',
        'portal_delivery_skipped',
        'portal_delivery_unskipped',
        'portal_pause_created',
        'portal_pause_removed',
        'portal_change_requested',
        'production_cut',
        'production_assigned',
    ];
}

/**
 * Soft late label: a change on or after this many days before delivery.
 * Label only — never a block. Owner default is the day before delivery.
 */
function bakery_demand_late_cutoff_days(): int
{
    return 1;
}

function bakery_demand_change_is_late(string $deliveryDate, string $occurredAt): bool
{
    $cutDays = bakery_demand_late_cutoff_days();
    $cutoff = date('Y-m-d', strtotime($deliveryDate . ' -' . $cutDays . ' day'));
    $occurredDay = substr($occurredAt, 0, 10);
    return $occurredDay !== '' && $occurredDay >= $cutoff;
}

/**
 * @return array<string,mixed>
 */
function bakery_demand_event_metadata($raw): array
{
    if (is_array($raw)) {
        return $raw;
    }
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * One query of demand events since $sinceAt, plus one grouped read of skip
 * snapshots when an unskip needs the pieces that came back.
 *
 * @return array{
 *   count:int,
 *   late_count:int,
 *   latest:?string,
 *   examples:list<string>,
 *   changes:list<array<string,mixed>>,
 *   net_by_line:array<string,int>
 * }
 */
function bakery_demand_change_list_since(PDO $db, string $date, string $sinceAt): array
{
    $empty = [
        'count' => 0,
        'late_count' => 0,
        'latest' => null,
        'examples' => [],
        'changes' => [],
        'net_by_line' => [],
    ];
    if (!function_exists('bakery_operational_events_ready') || !bakery_operational_events_ready($db)) {
        return $empty;
    }

    $types = bakery_demand_change_event_types();
    $placeholders = implode(',', array_fill(0, count($types), '?'));
    $stmt = $db->prepare("
        SELECT e.id, e.event_type, e.occurred_at, e.customer_id, e.product_id,
               e.daily_order_id, e.summary, e.metadata,
               COALESCE(c.name, '') AS customer_name,
               COALESCE(p.name, '') AS product_name
        FROM operational_events e
        LEFT JOIN customers c ON c.id = e.customer_id
        LEFT JOIN products p ON p.id = e.product_id
        WHERE e.operational_date = ?
          AND e.occurred_at > ?
          AND e.event_type IN ({$placeholders})
        ORDER BY e.occurred_at ASC, e.id ASC
    ");
    $stmt->execute(array_merge([$date, $sinceAt], $types));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $needSnapshots = [];
    $assignProducts = [];
    foreach ($rows as $row) {
        $type = (string)$row['event_type'];
        $meta = bakery_demand_event_metadata($row['metadata'] ?? null);
        if ($type === 'daily_order_day_unskipped' || $type === 'portal_delivery_skipped' || $type === 'portal_delivery_unskipped') {
            $orderId = (int)($row['daily_order_id'] ?? 0);
            if ($orderId > 0) {
                $needSnapshots[$orderId] = true;
            }
        }
        if ($type === 'daily_order_quantity_changed' && (($meta['source'] ?? '') === 'production_assign')) {
            $pid = (int)($row['product_id'] ?? 0);
            if ($pid > 0) {
                $assignProducts[$pid] = true;
            }
        }
    }

    $snapshotsByOrder = [];
    $productNames = [];
    $missingNameIds = [];
    foreach ($rows as $row) {
        $meta = bakery_demand_event_metadata($row['metadata'] ?? null);
        if (empty($meta['lines']) || !is_array($meta['lines'])) {
            continue;
        }
        foreach ($meta['lines'] as $line) {
            $pid = (int)($line['product_id'] ?? 0);
            if ($pid > 0) {
                $missingNameIds[$pid] = true;
            }
        }
    }
    if ($needSnapshots !== []) {
        $orderIds = array_map('intval', array_keys($needSnapshots));
        $in = implode(',', array_fill(0, count($orderIds), '?'));
        $snapStmt = $db->prepare("
            SELECT daily_order_id, metadata
            FROM operational_events
            WHERE daily_order_id IN ({$in})
              AND event_type IN ('daily_order_day_skipped', 'portal_delivery_skipped')
            ORDER BY id DESC
        ");
        $snapStmt->execute($orderIds);
        foreach ($snapStmt->fetchAll(PDO::FETCH_ASSOC) as $snap) {
            $orderId = (int)$snap['daily_order_id'];
            if (isset($snapshotsByOrder[$orderId])) {
                continue;
            }
            $meta = bakery_demand_event_metadata($snap['metadata'] ?? null);
            if (!empty($meta['lines']) && is_array($meta['lines'])) {
                $snapshotsByOrder[$orderId] = $meta['lines'];
                foreach ($meta['lines'] as $line) {
                    $pid = (int)($line['product_id'] ?? 0);
                    if ($pid > 0) {
                        $missingNameIds[$pid] = true;
                    }
                }
            }
        }
    } elseif ($missingNameIds !== []) {
        $pids = array_map('intval', array_keys($missingNameIds));
        $pin = implode(',', array_fill(0, count($pids), '?'));
        $nameStmt = $db->prepare("SELECT id, name FROM products WHERE id IN ({$pin})");
        $nameStmt->execute($pids);
        foreach ($nameStmt->fetchAll(PDO::FETCH_ASSOC) as $nameRow) {
            $productNames[(int)$nameRow['id']] = (string)$nameRow['name'];
        }
    }
    if ($needSnapshots !== [] && $missingNameIds !== [] && $productNames === []) {
        $pids = array_map('intval', array_keys($missingNameIds));
        $pin = implode(',', array_fill(0, count($pids), '?'));
        $nameStmt = $db->prepare("SELECT id, name FROM products WHERE id IN ({$pin})");
        $nameStmt->execute($pids);
        foreach ($nameStmt->fetchAll(PDO::FETCH_ASSOC) as $nameRow) {
            $productNames[(int)$nameRow['id']] = (string)$nameRow['name'];
        }
    }

    $changes = [];
    foreach ($rows as $row) {
        $type = (string)$row['event_type'];
        $meta = bakery_demand_event_metadata($row['metadata'] ?? null);
        $productId = (int)($row['product_id'] ?? 0);
        if (($type === 'production_cut' || $type === 'production_assigned')
            && $productId > 0
            && isset($assignProducts[$productId])
        ) {
            continue;
        }
        foreach (bakery_demand_expand_event_changes($row, $meta, $snapshotsByOrder) as $change) {
            $pid = (int)($change['product_id'] ?? 0);
            if (($change['product_name'] ?? '') === '' && $pid > 0 && isset($productNames[$pid])) {
                $change['product_name'] = $productNames[$pid];
            }
            $change['late'] = bakery_demand_change_is_late($date, (string)$change['occurred_at']);
            $changes[] = $change;
        }
    }

    $netByLine = [];
    $lateCount = 0;
    $examples = [];
    foreach ($changes as $change) {
        if (!empty($change['late'])) {
            $lateCount++;
        }
        $customerId = (int)($change['customer_id'] ?? 0);
        $pid = (int)($change['product_id'] ?? 0);
        $delta = (int)($change['pieces_delta'] ?? 0);
        if ($customerId > 0 && $pid > 0 && $delta !== 0) {
            $key = 'c' . $customerId . '_p' . $pid;
            $netByLine[$key] = ($netByLine[$key] ?? 0) + $delta;
        }
        if (count($examples) < 3) {
            $examples[] = (string)($change['summary'] ?? '');
        }
    }

    $latest = null;
    if ($changes !== []) {
        $latest = (string)$changes[count($changes) - 1]['occurred_at'];
    }

    return [
        'count' => count($changes),
        'late_count' => $lateCount,
        'latest' => $latest,
        'examples' => $examples,
        'changes' => $changes,
        'net_by_line' => $netByLine,
    ];
}

/**
 * @param array<string,mixed> $row
 * @param array<string,mixed> $meta
 * @param array<int,list<array<string,mixed>>> $snapshotsByOrder
 * @return list<array<string,mixed>>
 */
function bakery_demand_expand_event_changes(array $row, array $meta, array $snapshotsByOrder): array
{
    $type = (string)($row['event_type'] ?? '');
    $base = [
        'event_type' => $type,
        'occurred_at' => (string)($row['occurred_at'] ?? ''),
        'customer_id' => (int)($row['customer_id'] ?? 0),
        'customer_name' => (string)($row['customer_name'] ?? ''),
        'product_id' => (int)($row['product_id'] ?? 0),
        'product_name' => (string)($row['product_name'] ?? ($meta['product_name'] ?? '')),
        'summary' => (string)($row['summary'] ?? ''),
        'pieces_delta' => 0,
        'late' => false,
    ];

    $fromLines = static function (array $lines, int $sign) use ($base): array {
        $out = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $qty = (int)($line['quantity'] ?? 0);
            $pid = (int)($line['product_id'] ?? 0);
            if ($pid <= 0 || $qty === 0) {
                continue;
            }
            $item = $base;
            $item['product_id'] = $pid;
            $item['pieces_delta'] = $sign * $qty;
            $out[] = $item;
        }
        return $out !== [] ? $out : [$base];
    };

    switch ($type) {
        case 'daily_order_quantity_changed':
        case 'portal_daily_changed':
            $old = (int)($meta['old_quantity'] ?? 0);
            $new = (int)($meta['new_quantity'] ?? 0);
            $base['pieces_delta'] = $new - $old;
            if ($base['product_name'] === '' && !empty($meta['product_name'])) {
                $base['product_name'] = (string)$meta['product_name'];
            }
            return [$base];
        case 'daily_order_item_added':
            if (!empty($meta['products']) && is_array($meta['products'])) {
                $expanded = [];
                foreach ($meta['products'] as $prod) {
                    if (!is_array($prod)) {
                        continue;
                    }
                    $item = $base;
                    $item['product_id'] = (int)($prod['product_id'] ?? $prod['id'] ?? 0);
                    $item['product_name'] = (string)($prod['product_name'] ?? $prod['name'] ?? $item['product_name']);
                    $item['pieces_delta'] = (int)($prod['quantity'] ?? 0);
                    if ($item['product_id'] > 0 && $item['pieces_delta'] !== 0) {
                        $expanded[] = $item;
                    }
                }
                return $expanded !== [] ? $expanded : [$base];
            }
            $base['pieces_delta'] = (int)($meta['quantity'] ?? 0);
            return [$base];
        case 'daily_order_day_skipped':
            $lines = (!empty($meta['lines']) && is_array($meta['lines'])) ? $meta['lines'] : [];
            return $fromLines($lines, -1);
        case 'daily_order_day_unskipped':
        case 'portal_delivery_unskipped':
            $orderId = (int)($row['daily_order_id'] ?? 0);
            $lines = $snapshotsByOrder[$orderId] ?? [];
            return $fromLines(is_array($lines) ? $lines : [], 1);
        case 'portal_delivery_skipped':
            $orderId = (int)($row['daily_order_id'] ?? 0);
            $lines = (!empty($meta['lines']) && is_array($meta['lines']))
                ? $meta['lines']
                : ($snapshotsByOrder[$orderId] ?? []);
            return $fromLines(is_array($lines) ? $lines : [], -1);
        case 'production_cut':
            $base['pieces_delta'] = -1 * (int)($meta['cut_units'] ?? 0);
            return [$base];
        case 'production_assigned':
            return [$base];
        case 'daily_order_generated':
        case 'daily_order_cleared':
        case 'portal_pause_created':
        case 'portal_pause_removed':
        case 'portal_change_requested':
            return [$base];
        default:
            return [$base];
    }
}

/**
 * Demand-affecting events recorded after a confirmation.
 *
 * count is the number of listed per-product changes, so Daily Run and the
 * pack banner stay on the same number.
 *
 * @return array{count:int, latest:?string, examples:list<string>, late_count:int, changes:list<array<string,mixed>>, net_by_line:array<string,int>}
 */
function bakery_demand_changes_since(PDO $db, string $date, string $confirmedAt): array
{
    $list = bakery_demand_change_list_since($db, $date, $confirmedAt);
    return [
        'count' => (int)$list['count'],
        'latest' => $list['latest'],
        'examples' => $list['examples'],
        'late_count' => (int)$list['late_count'],
        'changes' => $list['changes'],
        'net_by_line' => $list['net_by_line'],
    ];
}

/**
 * Changes since the bake sheet for this date was committed.
 * Empty when the date is not committed.
 *
 * @return array{
 *   count:int,
 *   late_count:int,
 *   latest:?string,
 *   examples:list<string>,
 *   changes:list<array<string,mixed>>,
 *   net_by_line:array<string,int>,
 *   committed_at:?string
 * }
 */
function bakery_pack_sheet_changes(PDO $db, string $date): array
{
    $empty = [
        'count' => 0,
        'late_count' => 0,
        'latest' => null,
        'examples' => [],
        'changes' => [],
        'net_by_line' => [],
        'committed_at' => null,
    ];
    if (!function_exists('table_exists') || !table_exists($db, 'production_plan_commits')) {
        return $empty;
    }
    $stmt = $db->prepare('SELECT committed_at FROM production_plan_commits WHERE delivery_date = ? LIMIT 1');
    $stmt->execute([$date]);
    $committedAt = $stmt->fetchColumn();
    if ($committedAt === false || $committedAt === null || $committedAt === '') {
        return $empty;
    }
    $list = bakery_demand_change_list_since($db, $date, (string)$committedAt);
    $list['committed_at'] = (string)$committedAt;
    return $list;
}

/**
 * Composite confirmation state for one date (read-only, no review build).
 *
 * @return array{available:bool, confirmation:?array, changed_since:array}
 */
function bakery_demand_confirmation_state(PDO $db, string $date): array
{
    $confirmation = bakery_demand_confirmation_get($db, $date);
    $changedSince = ['count' => 0, 'latest' => null, 'examples' => []];
    if ($confirmation !== null && !empty($confirmation['confirmed_at'])) {
        $changedSince = bakery_demand_changes_since($db, $date, (string)$confirmation['confirmed_at']);
    }
    return [
        'available' => bakery_demand_confirmation_ready($db),
        'confirmation' => $confirmation,
        'changed_since' => $changedSince,
    ];
}

/**
 * Whether a demand-review summary is in a confirmable shape: dated orders
 * exist, no standing customer is left without a dated order, and no
 * generateable standing product line is still missing from those orders.
 * Changed (quantity edits), one-off, and paused rows are review inputs,
 * not blockers.
 */
function bakery_demand_is_confirmable(array $summary): bool
{
    return (int)$summary['customers_with_daily'] > 0
        && (int)$summary['missing_daily'] === 0
        && (int)$summary['empty_daily'] === 0
        && (int)($summary['missing_standing_lines'] ?? 0) === 0;
}

/**
 * Record (or refresh) the manager's demand confirmation for a date.
 *
 * @throws RuntimeException when the date has no confirmable demand
 */
function bakery_demand_confirmation_confirm(PDO $db, string $date, ?int $userId): array
{
    bakery_demand_confirmation_ensure($db);
    if (!bakery_demand_confirmation_ready($db)) {
        throw new RuntimeException('Demand confirmation is not installed. Run database migrations.');
    }

    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date) {
        throw new RuntimeException('Invalid operating date');
    }

    if (!function_exists('bakery_ensure_daily_orders_for_date')) {
        require_once __DIR__ . '/daily_order_generation.php';
    }
    bakery_ensure_daily_orders_for_date($db, $date, [
        'assign_routes' => true,
    ]);

    $review = bakery_demand_review_build($db, $date, []);
    $summary = $review['summary'];
    if (!bakery_demand_is_confirmable($summary)) {
        throw new RuntimeException(
            'Demand cannot be confirmed yet: generate dated orders for every standing customer first.'
        );
    }

    $customers = (int)$summary['customers_with_daily'];
    $units = (int)$summary['daily_units'];

    $stmt = $db->prepare('
        INSERT INTO demand_confirmations
            (operating_date, confirmed_at, confirmed_by_user_id, customers_count, units_count)
        VALUES (?, NOW(), ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            confirmed_at = NOW(),
            confirmed_by_user_id = VALUES(confirmed_by_user_id),
            customers_count = VALUES(customers_count),
            units_count = VALUES(units_count)
    ');
    $stmt->execute([$date, $userId, $customers, $units]);

    if (function_exists('bakery_record_operational_event') && defined('BAKERY_OP_DEMAND_CONFIRMED')) {
        bakery_record_operational_event($db, BAKERY_OP_DEMAND_CONFIRMED, 'Manager confirmed demand for ' . $date, [
            'operational_date' => $date,
            'metadata' => [
                'customers_count' => $customers,
                'units_count' => $units,
            ],
        ]);
    }

    return [
        'customers_count' => $customers,
        'units_count' => $units,
        'changed' => (int)$summary['changed'],
        'one_off' => (int)$summary['one_off'],
        'paused' => (int)$summary['paused'],
    ];
}

/**
 * Compact readiness snapshot for one date — powers the dashboard
 * tomorrow strip. Reuses the demand-review summary; no new exception system.
 *
 * state: no_demand | not_generated | incomplete | ready_unconfirmed
 *      | confirmed | confirmed_with_changes | unavailable
 */
function bakery_demand_readiness(PDO $db, string $date): array
{
    $dayName = date('l', strtotime($date));
    $base = [
        'date' => $date,
        'day_name' => $dayName,
        'state' => 'unavailable',
        'expected_customers' => 0,
        'customers_with_daily' => 0,
        'daily_units' => 0,
        'changed' => 0,
        'one_off' => 0,
        'paused' => 0,
        'missing_daily' => 0,
        'empty_daily' => 0,
        'missing_standing_lines' => 0,
        'confirmable' => false,
        'confirmation' => null,
        'changed_since' => ['count' => 0, 'latest' => null, 'examples' => []],
    ];

    try {
        if (!table_exists($db, 'daily_orders')) {
            return $base;
        }
        $review = bakery_demand_review_build($db, $date, []);
    } catch (Throwable $e) {
        error_log('demand readiness: ' . $e->getMessage());
        return $base;
    }

    $summary = $review['summary'];
    $confirmationState = bakery_demand_confirmation_state($db, $date);

    $base['expected_customers'] = (int)$summary['expected_customers'];
    $base['customers_with_daily'] = (int)$summary['customers_with_daily'];
    $base['daily_units'] = (int)$summary['daily_units'];
    $base['changed'] = (int)$summary['changed'];
    $base['one_off'] = (int)$summary['one_off'];
    $base['paused'] = (int)$summary['paused'];
    $base['missing_daily'] = (int)$summary['missing_daily'];
    $base['empty_daily'] = (int)$summary['empty_daily'];
    $base['missing_standing_lines'] = (int)($summary['missing_standing_lines'] ?? 0);
    $base['confirmable'] = bakery_demand_is_confirmable($summary);
    $base['confirmation'] = $confirmationState['confirmation'];
    $base['changed_since'] = $confirmationState['changed_since'];

    $hasDemand = $base['expected_customers'] > 0 || $base['customers_with_daily'] > 0;
    if (!$hasDemand) {
        $base['state'] = 'no_demand';
    } elseif ($base['customers_with_daily'] === 0) {
        $base['state'] = 'not_generated';
    } elseif ($base['missing_daily'] > 0 || $base['empty_daily'] > 0 || $base['missing_standing_lines'] > 0) {
        $base['state'] = 'incomplete';
    } elseif ($confirmationState['confirmation'] === null) {
        $base['state'] = 'ready_unconfirmed';
    } elseif ($confirmationState['changed_since']['count'] > 0) {
        $base['state'] = 'confirmed_with_changes';
    } else {
        $base['state'] = 'confirmed';
    }

    return $base;
}

/**
 * Manager lookahead: default mid-week is bake tomorrow for the next route.
 * Friday pan dulce and Sour Flour use the cover windows in production_cadence.php.
 *
 * @param 'dashboard'|'daily_run' $returnKey
 */
function bakery_render_demand_cadence_strip(PDO $db, string $fromDate, string $returnKey = 'dashboard'): void
{
    if (!function_exists('bakery_demand_cadence_dates')) {
        require_once __DIR__ . '/daily_order_generation.php';
    }
    if (!function_exists('bakery_ops_link_daily_orders')) {
        require_once __DIR__ . '/operational_exceptions.php';
    }

    $cadence = bakery_demand_cadence_dates($fromDate);
    $routeDate = $cadence['route_date'];
    $bakeDay = $cadence['bake_day'];
    $productionDate = $cadence['production_date'];
    $readiness = bakery_demand_readiness($db, $routeDate);
    $state = (string)($readiness['state'] ?? 'unavailable');
    $bakeDt = new DateTime($bakeDay);
    $routeDt = new DateTime($routeDate);
    $dayNames = function_exists('bakery_day_names') ? bakery_day_names() : [];
    $bakeDow = function_exists('bakery_standing_day_from_date') ? bakery_standing_day_from_date($bakeDay) : (int)$bakeDt->format('N');
    $routeDow = function_exists('bakery_standing_day_from_date') ? bakery_standing_day_from_date($routeDate) : (int)$routeDt->format('N');
    $bakeLabel = trim(($dayNames[$bakeDow] ?? $bakeDt->format('l')) . ', ' . (function_exists('bakery_localized_month_day') ? bakery_localized_month_day($bakeDt) : $bakeDt->format('M j')));
    $routeLabel = trim(($dayNames[$routeDow] ?? $routeDt->format('l')) . ', ' . (function_exists('bakery_localized_month_day') ? bakery_localized_month_day($routeDt) : $routeDt->format('M j')));
    $units = number_format((int)($readiness['daily_units'] ?? 0));
    $customers = (int)($readiness['customers_with_daily'] ?? 0);

    $confirmHref = bakery_ops_link_daily_orders($routeDate, ['review' => 'differences'], $returnKey);
    $productionHref = bakery_ops_link_production($productionDate, [], $returnKey);
    $routeHref = bakery_ops_link_driver_assignment($routeDate, [], $returnKey);
    $runHref = (defined('BASE_URL') ? BASE_URL : '') . 'daily_run.php?date=' . rawurlencode($routeDate);

    echo '<section class="ops-cadence" aria-label="' . htmlspecialchars(bakery_t('cadence.aria'), ENT_QUOTES, 'UTF-8') . '">';
    echo '<div class="ops-cadence-head">';
    echo '<strong>' . htmlspecialchars(bakery_t('cadence.title')) . '</strong>';
    echo '<span>' . htmlspecialchars(bakery_t('cadence.lead', [
        'bake_day' => $bakeLabel,
        'route_day' => $routeLabel,
    ])) . '</span>';
    echo '</div>';
    echo '<ol class="ops-cadence-legs">';

    echo '<li class="ops-cadence-leg">';
    echo '<span class="ops-cadence-kicker">' . htmlspecialchars(bakery_t('cadence.confirm_kicker')) . '</span>';
    echo '<a href="' . htmlspecialchars($confirmHref, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($routeLabel) . '</a>';
    echo '<span class="ops-cadence-meta">' . htmlspecialchars(bakery_t('cadence.confirm_meta', [
        'customers' => $customers,
        'units' => $units,
        'state' => bakery_t('cadence.state.' . $state),
    ])) . '</span>';
    echo '</li>';

    echo '<li class="ops-cadence-leg">';
    echo '<span class="ops-cadence-kicker">' . htmlspecialchars(bakery_t('cadence.bake_kicker')) . '</span>';
    echo '<a href="' . htmlspecialchars($productionHref, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($bakeLabel) . '</a>';
    echo '<span class="ops-cadence-meta">' . htmlspecialchars(bakery_t('cadence.bake_meta', [
        'route_day' => $routeLabel,
    ])) . '</span>';
    echo '</li>';

    echo '<li class="ops-cadence-leg">';
    echo '<span class="ops-cadence-kicker">' . htmlspecialchars(bakery_t('cadence.route_kicker')) . '</span>';
    echo '<a href="' . htmlspecialchars($routeHref, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($routeLabel) . '</a>';
    echo '<span class="ops-cadence-meta"><a href="' . htmlspecialchars($runHref, ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars(bakery_t('cadence.open_run')) . '</a></span>';
    echo '</li>';

    echo '</ol>';
    echo '<p class="ops-cadence-note">' . htmlspecialchars(bakery_t('cadence.horizon_note', [
        'days' => bakery_demand_horizon_days(),
    ])) . '</p>';
    echo '<p class="ops-cadence-note">' . htmlspecialchars(bakery_t('cadence.cover_note')) . '</p>';
    echo '</section>';
}
