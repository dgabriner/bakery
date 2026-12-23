<?php
/**
 * Planning Console, part 2 of 16: 9. Links out (allowlisted).
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 9. Links out (allowlisted)
 * --------------------------------------------------------------------- */

/**
 * @return array<string,array{path:string,keys:list<string>,return:bool,label:string}>
 */
function bakery_planning_link_targets(): array
{
    return [
        'self' => ['path' => 'planning_console.php', 'keys' => ['lens', 'date', 'span', 'view', 'zone', 'driver', 'state', 'q', 'customer_id', 'on'], 'return' => false, 'label' => 'page.planning_console'],
        'hub' => ['path' => 'customer_record.php', 'keys' => ['customer_id', 'date'], 'return' => true, 'label' => 'nav.item.customer_record'],
        'daily_orders' => ['path' => 'daily_orders.php', 'keys' => ['date', 'view', 'review', 'customer', 'driver_id', 'zone'], 'return' => true, 'label' => 'nav.item.daily_orders'],
        'som' => ['path' => 'standing_orders_manager.php', 'keys' => ['customer_id', 'day', 'full_week'], 'return' => false, 'label' => 'nav.item.standing_orders_manager'],
        'route_summary' => ['path' => 'route_summary.php', 'keys' => ['date', 'driver_id', 'filter'], 'return' => false, 'label' => 'nav.item.route_summary'],
        'journey' => ['path' => 'route_photo_journey.php', 'keys' => ['date', 'driver_id'], 'return' => false, 'label' => 'nav.item.route_photo_journey'],
        'driver_assignment' => ['path' => 'driver_assignment.php', 'keys' => ['date', 'filter', 'attention'], 'return' => true, 'label' => 'nav.item.driver_assignment'],
        'closeout' => ['path' => 'route_closeout.php', 'keys' => ['date', 'driver_id', 'attention'], 'return' => true, 'label' => 'nav.item.route_closeout'],
        'standing_routes' => ['path' => 'standing_routes.php', 'keys' => ['view'], 'return' => false, 'label' => 'nav.item.standing_routes'],
        'review' => ['path' => 'delivery_manager_review.php', 'keys' => ['view', 'customer', 'driver', 'from', 'to'], 'return' => false, 'label' => 'nav.item.delivery_manager_review'],
        'invoice' => ['path' => 'customer_invoice.php', 'keys' => ['daily_order_id'], 'return' => false, 'label' => 'planning_console.link_invoice'],
        'billing' => ['path' => 'billing_center.php', 'keys' => ['panel', 'customer_id'], 'return' => true, 'label' => 'nav.item.billing_center'],
        'daily_run' => ['path' => 'daily_run.php', 'keys' => ['date'], 'return' => false, 'label' => 'nav.item.daily_run'],
        'customers' => ['path' => 'customers.php', 'keys' => ['q', 'highlight'], 'return' => false, 'label' => 'nav.item.customers'],
        'zones' => ['path' => 'zones.php', 'keys' => [], 'return' => false, 'label' => 'nav.item.zones'],
        'photo' => ['path' => 'driver_photo.php', 'keys' => ['id', 'size'], 'return' => false, 'label' => 'planning_console.link_photo'],
        'production' => ['path' => 'production.php', 'keys' => ['date'], 'return' => true, 'label' => 'nav.item.production'],
        'pack_list' => ['path' => 'pack_list.php', 'keys' => ['date'], 'return' => true, 'label' => 'nav.item.pack_list'],
        'production_center' => ['path' => 'production_center.php', 'keys' => ['date'], 'return' => true, 'label' => 'nav.item.production_center'],
        'baker_mix' => ['path' => 'baker_mix.php', 'keys' => ['date'], 'return' => false, 'label' => 'nav.item.baker_mix'],
        'manager' => ['path' => 'manager.php', 'keys' => ['view', 'date'], 'return' => false, 'label' => 'nav.item.manager'],
        'daily_brief' => ['path' => 'daily_brief.php', 'keys' => [], 'return' => false, 'label' => 'nav.item.daily_brief'],
    ];
}

/**
 * Allowlisted URL builder. Unknown targets return ''. Unknown params are
 * dropped. Empty values are dropped. Targets that honor return= get
 * return=planning. daily_orders takes order_id as its #order-ID anchor.
 */
function bakery_planning_link(string $target, array $params = []): string
{
    $targets = bakery_planning_link_targets();
    if (!isset($targets[$target])) {
        return '';
    }
    $spec = $targets[$target];
    if ($target === 'som') {
        $params['full_week'] = 1;
    }
    if ($target === 'standing_routes' && !isset($params['view'])) {
        $params['view'] = 'stores';
    }
    $query = [];
    foreach ($spec['keys'] as $key) {
        if (!array_key_exists($key, $params)) {
            continue;
        }
        $value = $params[$key];
        if ($value === null || $value === '' || $value === false || (is_int($value) && $value === 0 && $key !== 'full_week')) {
            continue;
        }
        if (!is_scalar($value)) {
            continue;
        }
        $query[$key] = (string)$value;
    }
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    $href = $base . $spec['path'];
    if ($query !== []) {
        $href .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    if ($spec['return']) {
        // Back from the target page reopens the console on this lens and date.
        $ctx = bakery_planning_link_context();
        $href = bakery_ops_link_append_return($href, bakery_ops_return_value('planning', $ctx['lens'], $ctx['date']));
    }
    if ($target === 'daily_orders' && !empty($params['order_id']) && (int)$params['order_id'] > 0) {
        $href .= '#order-' . (int)$params['order_id'];
    }
    return $href;
}

/** [label_key, href] pair for the rail and the drawer. */
function bakery_planning_link_pair(string $target, array $params = [], ?string $labelKey = null): array
{
    $targets = bakery_planning_link_targets();
    $label = $labelKey ?? ($targets[$target]['label'] ?? $target);
    return [$label, bakery_planning_link($target, $params)];
}

