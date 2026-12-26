<?php
/**
 * Bakery Watcher facts: the shared operational definitions, written once as
 * SQL fragments so every Watcher routine asks the same question the same way.
 *
 * Each helper returns a bare boolean SQL condition (no leading AND) or a
 * scalar expression, built from the table aliases the caller passes in. The
 * helpers never touch the database and never bind parameters: dates come
 * from the caller's own columns or named params (:today etc.), so a fragment
 * can sit inside any rule's SELECT. Inner aliases start with wf_ so they never
 * clash with a rule's own aliases.
 *
 * Two different questions about routes, never one:
 *
 *   OPERATIONAL coverage (today and ahead): will a working driver take this
 *   dated order on that date? Only a non-cancelled assignment on the order
 *   date to a driver that is not archived counts. A stop left on an archived
 *   driver is not covered: Driver Assignment lists it as unassigned
 *   (bakery_unassigned_for_date) and the Golden Week checks GW-2 (driver
 *   archived after that day's stops were generated) and GW-3 (driver archived
 *   before generation) require that it never disappears from both the active
 *   routes and the unassigned list.
 *     -> bakery_watcher_sql_routed_working(), bakery_watcher_sql_needs_driver()
 *
 *   HISTORICAL assignment (look-backs): was this order on a driver's list at
 *   the time? A driver archived later still drove those days, so archiving
 *   must not rewrite history.
 *     -> bakery_watcher_sql_assigned_ever(), bakery_watcher_sql_routed_on_day()
 *
 * Decisions that mean "no delivery that day" are not gaps:
 *   - a cancelled assignment is a stop skipped by a driver or manager
 *     (includes/delivery_skip.php): it stays on the list but is not on the van;
 *   - a dated_route_removals row is a manager's one-day removal (a tombstone
 *     that also stops the next fill from copying the stop back);
 *   - customer_delivery_skips, customer_delivery_pauses and
 *     standing_order_pauses are the store saying "not that day/week";
 *   - an empty dated order (no goods line above 0 and no open special-order
 *     line above 0) is no delivery: dated beats standing, and an explicit
 *     dated 0 is the same as an empty header.
 *   route_stop_changes is only the move/undo history of stops between drivers;
 *   it never removes a stop and is not a decision here.
 *
 * MySQL 8 (Staging/Live) runs ONLY_FULL_GROUP_BY. These fragments are
 * correlated EXISTS subqueries: use them in WHERE, in ON, or in the SELECT
 * list of a query that is not grouped (a CTE or derived table), then group
 * the result outside. Never put one in the SELECT list of a grouped query.
 *
 * A rule that uses a helper must list the tables from
 * bakery_watcher_facts_requires() in its 'requires', or the rule is skipped
 * on a database that lacks them.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** A table alias: letters, digits and underscores. */
function bakery_watcher_facts_alias(string $alias): string
{
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid table alias for a Watcher fact: ' . $alias);
    }
    return $alias;
}

/**
 * A short SQL expression for a value the caller owns: alias.column, a named
 * param (:today), a quoted Y-m-d date, or a simple function of those.
 * No statement separators, comments or subqueries.
 */
function bakery_watcher_facts_expr(string $expr): string
{
    $expr = trim($expr);
    if ($expr === ''
        || preg_match("/^[A-Za-z0-9_.:()' ,+\\-]+$/", $expr) !== 1
        || strpos($expr, '--') !== false
        || stripos($expr, 'select') !== false
    ) {
        throw new InvalidArgumentException('Invalid expression for a Watcher fact: ' . $expr);
    }
    return $expr;
}

/**
 * Tables each helper reads, for a rule's 'requires'.
 *
 * @return list<string>
 */
function bakery_watcher_facts_requires(string ...$helpers): array
{
    $map = [
        'real_customer' => ['customers'],
        'human_user' => ['users'],
        'goods_line' => ['daily_order_items'],
        'goods_qty' => ['daily_order_items'],
        'has_goods' => ['daily_order_items'],
        'has_special' => ['special_orders', 'special_order_lines'],
        'has_positive_qty' => ['daily_order_items', 'special_orders', 'special_order_lines'],
        'customer_absent' => ['customer_delivery_skips', 'customer_delivery_pauses', 'standing_order_pauses'],
        'wants_delivery' => ['daily_order_items', 'special_orders', 'special_order_lines',
            'customer_delivery_skips', 'customer_delivery_pauses', 'standing_order_pauses'],
        'removed_for_day' => ['dated_route_removals'],
        'stop_skipped' => ['daily_order_assignments'],
        'driver_working' => ['drivers'],
        'driver_working_on' => ['drivers'],
        'routed_working' => ['daily_order_assignments', 'drivers'],
        'routed_on_day' => ['daily_order_assignments', 'drivers'],
        'assigned_ever' => ['daily_order_assignments'],
        'needs_driver' => ['daily_order_items', 'special_orders', 'special_order_lines',
            'customer_delivery_skips', 'customer_delivery_pauses', 'standing_order_pauses',
            'daily_order_assignments', 'drivers', 'dated_route_removals'],
        'delivered' => ['daily_order_assignments'],
        'not_carry' => ['route_carry_forwards'],
        'carried_from' => ['route_carry_forwards'],
        'open_stop' => ['customer_delivery_skips', 'dated_route_removals', 'route_carry_forwards'],
        'standing_day' => [],
    ];
    $tables = [];
    foreach ($helpers as $helper) {
        if (!isset($map[$helper])) {
            throw new InvalidArgumentException('Unknown Watcher fact: ' . $helper);
        }
        foreach ($map[$helper] as $table) {
            $tables[$table] = true;
        }
    }
    return array_keys($tables);
}

/* ---------------------------------------------------------------------------
 * Who counts
 * ------------------------------------------------------------------------- */

/**
 * A real store, not a synthetic SF Baker account. A missing origin is human.
 *
 * Canonical: includes/sfb_origin.php:bakery_sfb_ops_origin_clause (the same
 * clause Driver Assignment's unassigned list, routes, pack and invoices use).
 *
 * @param string $customerAlias alias of customers
 */
function bakery_watcher_sql_real_customer(string $customerAlias = 'c'): string
{
    $c = bakery_watcher_facts_alias($customerAlias);
    return "COALESCE({$c}.sfb_origin, 'human') <> 'synthetic'";
}

/**
 * A person, not an agent or bot login. field_audit.actor_type says human for
 * bot and self-heal work, so join users and use this instead.
 *
 * Canonical: includes/actor_identity.php:bakery_actor_user_with_bot_flag
 * (users.is_bot; the known-bot display names there only backfill databases
 * without the column).
 *
 * @param string $userAlias alias of users (LEFT JOIN is fine: no user = human)
 */
function bakery_watcher_sql_human_user(string $userAlias = 'u'): string
{
    $u = bakery_watcher_facts_alias($userAlias);
    return "COALESCE({$u}.is_bot, 0) = 0";
}

/* ---------------------------------------------------------------------------
 * Goods
 * ------------------------------------------------------------------------- */

/**
 * A goods line: anything but a door-credit line. A credit line's quantity is
 * the number of credits taken back, not pieces, and its line_total is
 * negative. Barras and bolillos are goods (products.counted_separately only
 * splits them out of the piece count; see the note in the handoff on
 * delivered_pieces before and after 2026-12-21).
 *
 * Canonical: includes/order_goods.php:bakery_order_goods_condition_sql and
 * bakery_order_line_is_goods.
 *
 * @param string $lineAlias alias of daily_order_items
 */
function bakery_watcher_sql_goods_line(string $lineAlias = 'i'): string
{
    $i = bakery_watcher_facts_alias($lineAlias);
    return "COALESCE({$i}.is_store_credit, 0) = 0";
}

/**
 * Ordered goods pieces on one line, for a caller's sum: credit lines and
 * negative or zero quantities give 0.
 *
 * Canonical: includes/order_goods.php:bakery_dated_order_has_positive_goods
 * (positive goods quantity only).
 *
 * @param string $lineAlias alias of daily_order_items
 */
function bakery_watcher_sql_goods_qty(string $lineAlias = 'i'): string
{
    $i = bakery_watcher_facts_alias($lineAlias);
    return "CASE WHEN COALESCE({$i}.is_store_credit, 0) = 0 AND {$i}.quantity > 0 THEN {$i}.quantity ELSE 0 END";
}

/**
 * The dated order has at least one goods line above 0.
 *
 * Canonical: includes/order_goods.php:bakery_dated_order_has_positive_goods.
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_has_goods(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    // A one-row index probe. MariaDB turns an EXISTS here into a build over the
    // whole line table; this form stays a per-order lookup on both engines.
    return "(SELECT 1 FROM daily_order_items wf_i
                    WHERE wf_i.daily_order_id = {$o}.id AND wf_i.quantity > 0
                      AND COALESCE(wf_i.is_store_credit, 0) = 0 LIMIT 1) IS NOT NULL";
}

/**
 * The dated order carries an open special order with a line above 0.
 * Special-order lines live in special_order_lines, not daily_order_items.
 *
 * Canonical: includes/special_orders.php:bakery_special_order_has_positive_qty.
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_has_special(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return "EXISTS (SELECT 1 FROM special_orders wf_so
                    JOIN special_order_lines wf_sol ON wf_sol.special_order_id = wf_so.id
                    WHERE wf_so.daily_order_id = {$o}.id AND wf_so.status = 'open' AND wf_sol.quantity > 0)";
}

/**
 * The dated order is not empty: a goods line above 0 or an open special-order
 * line above 0. False for an empty dated header and for explicit dated zeros
 * (GW-1: a dated 0 stays 0 and gets no stop), which both mean no delivery.
 *
 * Canonical: includes/driver_assignments.php:bakery_dated_order_has_no_positive_quantity
 * (this is its negation); the same pair decides an empty order in
 * includes/daily_order_generation.php:bakery_generation_protected_order_sql.
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_has_positive_qty(string $orderAlias = 'o'): string
{
    return '(' . bakery_watcher_sql_has_goods($orderAlias) . ' OR ' . bakery_watcher_sql_has_special($orderAlias) . ')';
}

/* ---------------------------------------------------------------------------
 * The store said no
 * ------------------------------------------------------------------------- */

/**
 * The store is not taking a delivery on that date: an explicit skip, a
 * date-range pause covering it, or a paused standing week (week_start is the
 * Monday of the paused week).
 *
 * Canonical: includes/customer_order_mutations.php:bakery_customer_delivery_is_paused
 * (week, range or skip; generation in bakery_generate_daily_orders_from_standing
 * and bakery_date_has_unassigned_standing_route_stops skip the same three).
 *
 * @param string $customerIdExpr e.g. o.customer_id
 * @param string $dateExpr       e.g. o.order_date or :today
 */
function bakery_watcher_sql_customer_absent(string $customerIdExpr, string $dateExpr): string
{
    $cid = bakery_watcher_facts_expr($customerIdExpr);
    $d = bakery_watcher_facts_expr($dateExpr);
    return "(EXISTS (SELECT 1 FROM customer_delivery_skips wf_sk
                     WHERE wf_sk.customer_id = {$cid} AND wf_sk.skip_date = {$d})
             OR EXISTS (SELECT 1 FROM customer_delivery_pauses wf_cp
                        WHERE wf_cp.customer_id = {$cid} AND wf_cp.pause_start <= {$d} AND wf_cp.pause_end >= {$d})
             OR EXISTS (SELECT 1 FROM standing_order_pauses wf_sp
                        WHERE wf_sp.customer_id = {$cid}
                          AND wf_sp.week_start = DATE_SUB({$d}, INTERVAL WEEKDAY({$d}) DAY)))";
}

/**
 * The dated order is a real delivery request: it is not empty (goods or an
 * open special order above 0) and the store is not skipped or paused that day.
 * Says nothing about routing, removal or delivery.
 *
 * Canonical: includes/driver_assignments.php:bakery_dated_order_has_no_positive_quantity
 * plus includes/customer_order_mutations.php:bakery_customer_delivery_is_paused
 * (a skip empties the goods lines and leaves the stop for a manager to remove;
 * a week or range pause can leave an earlier-built order with goods).
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_wants_delivery(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return '(' . bakery_watcher_sql_has_positive_qty($o)
        . ' AND NOT ' . bakery_watcher_sql_customer_absent($o . '.customer_id', $o . '.order_date') . ')';
}

/* ---------------------------------------------------------------------------
 * Dispatch decisions
 * ------------------------------------------------------------------------- */

/**
 * A manager or driver removed this store from the route for that one day
 * (a tombstone; the stop's assignment row is deleted). The order may still
 * hold pieces: Planning Console counts those as "removed_open", apart from
 * unrouted orders.
 *
 * Canonical: includes/daily_order_generation.php:bakery_dated_route_removed_customer_ids
 * and bakery_dated_route_log_removal; read the same way by
 * includes/planning_console_loaders.php:bakery_planning_load_orders and
 * includes/stop_closeout.php:bakery_stop_closeout_list.
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_removed_for_day(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return "EXISTS (SELECT 1 FROM dated_route_removals wf_rm
                    WHERE wf_rm.customer_id = {$o}.customer_id AND wf_rm.delivery_date = {$o}.order_date)";
}

/**
 * The stop on that date was skipped (assignment cancelled) by a driver or a
 * manager. It is still on the driver's list but not on the van.
 *
 * Canonical: includes/delivery_skip.php:bakery_skip_delivery_stop_work
 * ('cancelled' is the only status that takes a stop off the van; generation
 * and bakery_date_has_unassigned_standing_route_stops leave it in place).
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_stop_skipped(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return "EXISTS (SELECT 1 FROM daily_order_assignments wf_ka
                    WHERE wf_ka.daily_order_id = {$o}.id AND wf_ka.delivery_date = {$o}.order_date
                      AND wf_ka.delivery_status = 'cancelled')";
}

/**
 * A driver who can take routes now (not archived).
 *
 * Canonical: includes/delivery_manager.php:bakery_dm_active_drivers and
 * includes/driver_assignments.php:bakery_unassigned_for_date
 * (COALESCE(d.archived, 0) = 0).
 *
 * @param string $driverAlias alias of drivers (LEFT JOIN is fine)
 */
function bakery_watcher_sql_driver_working(string $driverAlias = 'd'): string
{
    $d = bakery_watcher_facts_alias($driverAlias);
    return "COALESCE({$d}.archived, 0) = 0";
}

/**
 * A driver who was still on the books on that date: not archived, or archived
 * on a later day. On the archive day itself the driver counts as archived,
 * as people_driver_account_mismatch and GW-2 treat it (that day's stops need
 * a new driver). An archived driver with no archive time counts as archived.
 *
 * Canonical: drivers.archived / archived_at as written by the driver archive
 * (tests/golden_week/orders.php archives with archived_at = NOW()); there is
 * no app helper for "working on a past day", so this is the Watcher's
 * definition for look-backs.
 *
 * @param string $driverAlias alias of drivers
 * @param string $dateExpr    e.g. a.delivery_date
 */
function bakery_watcher_sql_driver_working_on(string $driverAlias, string $dateExpr): string
{
    $d = bakery_watcher_facts_alias($driverAlias);
    $day = bakery_watcher_facts_expr($dateExpr);
    return "(COALESCE({$d}.archived, 0) = 0 OR ({$d}.archived_at IS NOT NULL AND DATE({$d}.archived_at) > {$day}))";
}

/**
 * OPERATIONAL coverage: a working driver will take this dated order on its
 * date. True only for a non-cancelled assignment on the order date to a real
 * driver (driver_id <> 0) who is not archived now.
 *
 * Canonical: includes/driver_assignments.php:bakery_unassigned_for_date (real
 * driver = driver_id <> 0 and not archived; GW-2/GW-3) combined with
 * includes/planning_console_loaders.php:bakery_planning_load_orders and the gap
 * check in includes/daily_order_generation.php:bakery_generate_daily_orders_from_standing
 * (a cancelled assignment is not a stop on the van).
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_routed_working(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return "EXISTS (SELECT 1 FROM daily_order_assignments wf_wa
                    LEFT JOIN drivers wf_wd ON wf_wd.id = wf_wa.driver_id
                    WHERE wf_wa.daily_order_id = {$o}.id AND wf_wa.delivery_date = {$o}.order_date
                      AND wf_wa.driver_id <> 0
                      AND COALESCE(wf_wa.delivery_status, 'pending') <> 'cancelled'
                      AND COALESCE(wf_wd.archived, 0) = 0)";
}

/**
 * HISTORICAL assignment: the dated order was on a driver's list for its date,
 * whatever has happened to that driver since. Skipped (cancelled) stops are
 * left out unless $includeSkipped. Reads daily_order_assignments only: the
 * legacy daily_orders.driver_id column can be stale (it survives some paths
 * that drop the assignment), so it never decides routing.
 *
 * Canonical: includes/planning_console_loaders.php:bakery_planning_load_orders
 * (one non-cancelled assignment per order and date = a stop) and
 * includes/demand_review.php:bakery_demand_visit_was_assigned; generation's
 * comment "daily_order_assignments remains canonical" covers the legacy column.
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_assigned_ever(string $orderAlias = 'o', bool $includeSkipped = false): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    $status = $includeSkipped ? '' : "\n                      AND COALESCE(wf_ea.delivery_status, 'pending') <> 'cancelled'";
    return "EXISTS (SELECT 1 FROM daily_order_assignments wf_ea
                    WHERE wf_ea.daily_order_id = {$o}.id AND wf_ea.delivery_date = {$o}.order_date{$status})";
}

/**
 * HISTORICAL coverage: a non-cancelled assignment on the order date to a
 * driver who was still on the books that day (archived later, or never).
 * Use for look-backs that judge drivers' days, so archiving a driver today
 * does not erase or orphan the weeks they drove.
 *
 * Canonical: as bakery_watcher_sql_routed_working, with
 * bakery_watcher_sql_driver_working_on in place of "not archived now".
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_routed_on_day(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return "EXISTS (SELECT 1 FROM daily_order_assignments wf_ha
                    LEFT JOIN drivers wf_hd ON wf_hd.id = wf_ha.driver_id
                    WHERE wf_ha.daily_order_id = {$o}.id AND wf_ha.delivery_date = {$o}.order_date
                      AND wf_ha.driver_id <> 0
                      AND COALESCE(wf_ha.delivery_status, 'pending') <> 'cancelled'
                      AND " . bakery_watcher_sql_driver_working_on('wf_hd', "{$o}.order_date") . ')';
}

/**
 * The dated order still needs a driver: the store wants a delivery
 * (bakery_watcher_sql_wants_delivery), no real non-archived driver holds an
 * assignment for that date (a stop on an archived driver does not count:
 * GW-2/GW-3), and nobody removed the store for that day. A stop skipped
 * (cancelled) on a working driver is a decision, not a gap, exactly as
 * Driver Assignment's list treats it. Join customers with
 * bakery_watcher_sql_real_customer() as that list does. Delivered status is
 * not checked: add bakery_watcher_sql_delivered() for past dates.
 *
 * Canonical: includes/driver_assignments.php:bakery_unassigned_for_date
 * (any assignment status on a real, non-archived driver covers the order),
 * includes/delivery_manager.php:bakery_dm_unassigned_orders (pieces > 0),
 * the skip/pause exclusions of generation, and the removed_open split in
 * includes/planning_console_derive.php:bakery_planning_series.
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_needs_driver(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return '(' . bakery_watcher_sql_wants_delivery($o) . "
        AND NOT EXISTS (SELECT 1 FROM daily_order_assignments wf_na
                        LEFT JOIN drivers wf_nd ON wf_nd.id = wf_na.driver_id
                        WHERE wf_na.daily_order_id = {$o}.id AND wf_na.delivery_date = {$o}.order_date
                          AND wf_na.driver_id <> 0 AND COALESCE(wf_nd.archived, 0) = 0)
        AND NOT " . bakery_watcher_sql_removed_for_day($o) . ')';
}

/* ---------------------------------------------------------------------------
 * Delivered, carried, open
 * ------------------------------------------------------------------------- */

/**
 * The stop was delivered: any one of three signals. The order status is
 * delivered or invoiced, the delivery was confirmed (closeout time set), or
 * the assignment says delivered. Pass $assignmentAlias when the query already
 * joins the order's assignment for that date; otherwise an EXISTS is used.
 * A failed stop is not delivered.
 *
 * Canonical: includes/daily_order_generation.php:bakery_generation_protected_order_sql
 * (its first three conditions), includes/sales_accounts.php:bakery_sales_accounts_delivered_sql,
 * includes/planning_console_derive.php:bakery_planning_order_closed and
 * includes/demand_review.php:bakery_demand_visit_was_delivered.
 *
 * @param string      $orderAlias      alias of daily_orders
 * @param string|null $assignmentAlias alias of daily_order_assignments already joined
 */
function bakery_watcher_sql_delivered(string $orderAlias = 'o', ?string $assignmentAlias = null): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    if ($assignmentAlias !== null) {
        $a = bakery_watcher_facts_alias($assignmentAlias);
        $assigned = "{$a}.delivery_status = 'delivered'";
    } else {
        $assigned = "EXISTS (SELECT 1 FROM daily_order_assignments wf_da
                             WHERE wf_da.daily_order_id = {$o}.id AND wf_da.delivery_status = 'delivered')";
    }
    return "({$o}.status IN ('delivered', 'invoiced') OR {$o}.delivery_confirmed_at IS NOT NULL OR {$assigned})";
}

/**
 * The dated order is not a "Pendiente de ayer" carry-forward copy of a missed
 * stop. Carry copies are not orders or stops of their own: leave them out of
 * baselines, demand and stop counts. A 'deduped' row only points at an order
 * the store already had, so it is not a copy.
 *
 * Canonical: includes/planning_console_derive.php:bakery_planning_is_carry with the
 * carry join in includes/planning_console_loaders.php:bakery_planning_load_orders
 * (status 'active', outcome carried or restored, target_daily_order_id = order).
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_not_carry(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    // Uncorrelated: route_carry_forwards.target_daily_order_id has no index, so a
    // correlated NOT EXISTS scanned the table once per order. Exact, because
    // daily_orders.id is never NULL and NULL targets are left out.
    return "{$o}.id NOT IN (SELECT wf_cf.target_daily_order_id FROM route_carry_forwards wf_cf
                        WHERE wf_cf.target_daily_order_id IS NOT NULL AND wf_cf.status = 'active'
                          AND wf_cf.outcome IN ('carried', 'restored'))";
}

/**
 * This stop's goods were carried forward to another day (the missed stop was
 * handled by carrying it), so it is not an open stop any more.
 *
 * Canonical: includes/stop_closeout.php:bakery_stop_closeout_list
 * (source_date = stop date, status 'active', outcome requested, carried,
 * restored or deduped; a 'skipped' carry did not place anything).
 *
 * @param string $orderAlias alias of daily_orders
 */
function bakery_watcher_sql_carried_from(string $orderAlias = 'o'): string
{
    $o = bakery_watcher_facts_alias($orderAlias);
    return "EXISTS (SELECT 1 FROM route_carry_forwards wf_cs
                    WHERE wf_cs.customer_id = {$o}.customer_id AND wf_cs.source_date = {$o}.order_date
                      AND wf_cs.status = 'active'
                      AND wf_cs.outcome IN ('requested', 'carried', 'restored', 'deduped'))";
}

/**
 * A stop nobody closed: on a route (pending, in transit, rescheduled or
 * blank), not delivered by any signal, not skipped by the store, not removed
 * for the day and not carried forward. The driver's archive state is not
 * checked: a past stop on a since-archived driver still needs closing.
 * Does not check pieces; callers that care about money add has_goods.
 *
 * Canonical: includes/stop_closeout.php:bakery_stop_closeout_list (the
 * manager's close-out list). Its "Skipped:" note check is left out: a skipped
 * stop is 'cancelled', and the note survives an unskip.
 *
 * @param string $assignmentAlias alias of daily_order_assignments
 * @param string $orderAlias      alias of daily_orders (joined on the assignment's date)
 */
function bakery_watcher_sql_open_stop(string $assignmentAlias = 'a', string $orderAlias = 'o'): string
{
    $a = bakery_watcher_facts_alias($assignmentAlias);
    $o = bakery_watcher_facts_alias($orderAlias);
    return "({$a}.delivery_status IN ('pending', 'in_transit', 'rescheduled', '')
             AND NOT " . bakery_watcher_sql_delivered($o, $a) . "
             AND NOT EXISTS (SELECT 1 FROM customer_delivery_skips wf_osk
                             WHERE wf_osk.customer_id = {$o}.customer_id AND wf_osk.skip_date = {$a}.delivery_date)
             AND NOT " . bakery_watcher_sql_removed_for_day($o) . '
             AND NOT ' . bakery_watcher_sql_carried_from($o) . ')';
}

/* ---------------------------------------------------------------------------
 * Standing weekdays
 * ------------------------------------------------------------------------- */

/**
 * A standing_orders / standing_routes day_of_week matches a date. Days run
 * 1 = Monday to 7 = Sunday; a legacy 0 also means Sunday.
 *
 * Canonical: includes/common_functions.php:bakery_standing_day_match_values
 * and bakery_standing_day_in_clause.
 *
 * @param string $dayColumn e.g. sr.day_of_week
 * @param string $dateExpr  e.g. o.order_date
 */
function bakery_watcher_sql_standing_day(string $dayColumn, string $dateExpr): string
{
    $col = bakery_watcher_facts_expr($dayColumn);
    $d = bakery_watcher_facts_expr($dateExpr);
    return "({$col} = WEEKDAY({$d}) + 1 OR (WEEKDAY({$d}) = 6 AND {$col} = 0))";
}
