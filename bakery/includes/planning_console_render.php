<?php
/**
 * Planning Console, part 11 of 16: 4.8 Renderers.
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * 4.8 Renderers. All text through bakery_t, all values escaped.
 * --------------------------------------------------------------------- */

function bakery_planning_h($value): string
{
    return bakery_ui_h($value);
}

function bakery_planning_state_text(array $cell): string
{
    $state = (string)($cell['state'] ?? '');
    if ($state === 'not_recorded') {
        return bakery_t('route_health.not_recorded');
    }
    if ($state === 'carry') {
        return bakery_t('planning_console.state_carry', ['date' => bakery_planning_date_short((string)($cell['carry_source'] ?? ''))]);
    }
    if ($state === 'skipped' && !empty($cell['paused'])) {
        return bakery_t('planning_console.state_paused');
    }
    // A past "same as standing" with no outcome had no route stop: no delivery, never a match.
    if ($state === 'matches' && ($cell['outcome'] ?? null) === null
        && isset($cell['date'], $cell['today']) && (string)$cell['date'] < (string)$cell['today']) {
        return bakery_t('planning_console.state_none');
    }
    $keys = [
        'matches' => 'planning_console.state_matches',
        'changed' => 'planning_console.state_changed',
        'one_off' => 'planning_console.state_one_off',
        'missing' => 'planning_console.state_missing',
        'forecast' => 'planning_console.state_forecast',
        'unrouted' => 'planning_console.state_unrouted',
        'planned' => 'planning_console.state_planned',
        'route_empty' => 'planning_console.state_route_empty',
        'empty' => 'planning_console.state_empty',
        'skipped' => 'planning_console.state_skipped',
        'removed_open' => 'planning_console.state_removed_open',
        'inactive' => 'planning_console.state_inactive',
        'none' => 'planning_console.state_none',
    ];
    return bakery_t($keys[$state] ?? 'planning_console.state_none');
}

function bakery_planning_lock_text(?string $lock): string
{
    $keys = [
        'lock_past' => 'planning_console.lock_past',
        'lock_today' => 'planning_console.lock_today',
        'lock_advanced' => 'planning_console.lock_advanced',
        'lock_skipped' => 'planning_console.lock_skipped',
        'lock_paused' => 'planning_console.lock_paused',
        'lock_carry' => 'planning_console.lock_carry',
        'lock_inactive' => 'planning_console.lock_inactive',
    ];
    return $lock !== null && isset($keys[$lock]) ? bakery_t($keys[$lock]) : '';
}

function bakery_planning_driver_chip(?int $driverId, ?string $name, bool $ghost = false): string
{
    if ($driverId === null) {
        return '<span class="pc-chip pc-chip--none">' . bakery_planning_h(bakery_t('planning_console.no_driver')) . '</span>';
    }
    $label = $ghost ? bakery_t('planning_console.ghost_standing', ['driver' => (string)$name]) : (string)$name;
    return '<span class="pc-chip' . ($ghost ? ' pc-chip--ghost' : '') . '" data-palette="' . bakery_planning_driver_palette($driverId) . '">'
        . bakery_planning_h($label) . '</span>';
}

/** Cell pieces text. Not recorded is never 0. */
function bakery_planning_cell_pieces_text(array $cell): string
{
    $state = (string)$cell['state'];
    $dated = $cell['dated_pcs'];
    $standing = (int)$cell['standing_pcs'];
    if ($state === 'not_recorded' && ($dated === null || (int)$dated <= 0)) {
        return bakery_t('route_health.not_recorded');
    }
    if (in_array($state, ['skipped', 'inactive', 'none'], true)) {
        return '';
    }
    if ($dated === null) {
        return $standing > 0 ? (string)$standing : '';
    }
    if ($standing > 0 && (int)$dated !== $standing) {
        return $standing . "\u{2192}" . (int)$dated;
    }
    return (string)(int)$dated;
}

/**
 * State and outcome classes for a cell. A past cell takes its outcome color:
 * the green matches class is only emitted with no outcome on a date >= today.
 */
function bakery_planning_cell_class(array $cell): string
{
    $state = preg_replace('/[^a-z_]/', '', (string)($cell['state'] ?? ''));
    $outcome = ($cell['outcome'] ?? null) !== null ? preg_replace('/[^a-z_]/', '', (string)$cell['outcome']) : '';
    $isPast = isset($cell['date'], $cell['today']) && (string)$cell['date'] < (string)$cell['today'];
    $stateClass = ($state === 'matches' && ($outcome !== '' || $isPast)) ? 'past' : $state;
    return 'pc-cell--' . $stateClass . ($outcome !== '' ? ' pc-cell--' . $outcome : '');
}

function bakery_planning_render_cell(array $cell, array $ctx = []): string
{
    $state = preg_replace('/[^a-z_]/', '', (string)$cell['state']);
    $name = (string)($ctx['customer_name'] ?? $cell['customer_name'] ?? '');
    $aria = $name . ', ' . bakery_planning_date_label((string)$cell['date']) . ', ' . bakery_planning_state_text($cell);
    $class = 'pc-cell ' . bakery_planning_cell_class($cell);
    $html = '<button type="button" class="' . bakery_planning_h($class) . '" data-pc-cell'
        . ' data-customer="' . (int)$cell['customer_id'] . '" data-date="' . bakery_planning_h($cell['date']) . '"'
        . ' data-state="' . bakery_planning_h($state) . '" data-attention="' . (!empty($cell['attention']) ? '1' : '0') . '"'
        . ' aria-label="' . bakery_planning_h($aria) . '">';
    if ($cell['driver_id'] !== null) {
        $html .= bakery_planning_driver_chip((int)$cell['driver_id'], (string)$cell['driver_name']);
    } elseif ($cell['ghost_driver_id'] !== null) {
        $html .= bakery_planning_driver_chip((int)$cell['ghost_driver_id'], (string)$cell['ghost_driver_name'], true);
    }
    $pieces = bakery_planning_cell_pieces_text($cell);
    if ($pieces !== '') {
        $html .= '<span class="pc-cell__qty">' . bakery_planning_h($pieces) . '</span>';
    }
    // Only exceptions print a word: an empty, inactive or future same-as-standing cell keeps
    // its state in the aria-label and its color.
    $isPast = (string)$cell['date'] < (string)($cell['today'] ?? '');
    $quiet = in_array($state, ['none', 'inactive'], true)
        || ($state === 'matches' && ($cell['outcome'] ?? null) === null && !$isPast);
    if (!$quiet) {
        $html .= '<span class="pc-cell__state">' . bakery_planning_h(bakery_planning_state_text($cell)) . '</span>';
    }
    if (!empty($cell['marks']['no_route'])) {
        $html .= '<span class="pc-cell__note">' . bakery_planning_h(bakery_t('planning_console.no_standing_route')) . '</span>';
    }
    $marks = '';
    if (!empty($cell['marks']['photo'])) {
        $marks .= '<span class="pc-mark pc-mark--photo" title="' . bakery_planning_h(bakery_t('planning_console.mark_photo')) . '"></span>';
    }
    if (!empty($cell['marks']['confirmed'])) {
        $marks .= '<span class="pc-mark pc-mark--confirmed" title="' . bakery_planning_h(bakery_t('planning_console.mark_confirmed')) . '"></span>';
    }
    if (!empty($cell['marks']['unpriced'])) {
        $marks .= '<span class="pc-mark pc-mark--unpriced" title="' . bakery_planning_h(bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)$cell['marks']['unpriced']])) . '"></span>';
    }
    if ($marks !== '') {
        $html .= '<span class="pc-cell__marks">' . $marks . '</span>';
    }
    return $html . '</button>';
}

function bakery_planning_render_action(array $action, string $extraAttrs = ''): string
{
    $label = bakery_t($action['label_key'], $action['label_params'] ?? []);
    $attrs = ' data-pc-action="' . bakery_planning_h($action['action'] ?? ($action['kind'] ?? '')) . '"'
        . ' data-pc-endpoint="' . bakery_planning_h($action['endpoint'] ?? '') . '"'
        . ' data-pc-payload="' . bakery_planning_h(json_encode($action['payload'] ?? [], JSON_UNESCAPED_UNICODE)) . '"';
    // The shared route writer re-inserts the row, so any driver change sends the stop to the
    // end of that driver's route. Say so before every driver change, one-click rail buttons included.
    if (empty($action['confirm_key']) && ($action['action'] ?? ($action['kind'] ?? '')) === 'save_route') {
        $action['confirm_key'] = 'planning_console.confirm_route_change';
        $action['confirm_params'] = ['day' => bakery_planning_day_param((int)($action['payload']['day_of_week'] ?? 1))];
    }
    if (!empty($action['confirm_key'])) {
        $attrs .= ' data-confirm="' . bakery_planning_h(bakery_t($action['confirm_key'], $action['confirm_params'] ?? [])) . '"';
    }
    $variant = preg_replace('/[^a-z]/', '', (string)($action['variant'] ?? ''));
    return '<button type="button" class="pc-btn' . ($variant !== '' ? ' pc-btn--' . $variant : '') . '"' . $attrs . $extraAttrs . '>' . bakery_planning_h($label) . '</button>';
}

function bakery_planning_render_links(array $links): string
{
    $html = '';
    foreach ($links as $pair) {
        if (!is_array($pair) || count($pair) < 2 || (string)$pair[1] === '') {
            continue;
        }
        $html .= '<a class="pc-link" href="' . bakery_planning_h($pair[1]) . '">' . bakery_planning_h(bakery_t((string)$pair[0])) . '</a>';
    }
    return $html === '' ? '' : '<p class="pc-links">' . $html . '</p>';
}

function bakery_planning_render_drawer(array $d, array $ctx = []): string
{
    $cell = $d['cell'];
    $cust = $d['customer'];
    $cid = (int)$cust['id'];
    $date = (string)$d['date'];
    $dow = (int)$d['dow'];
    $dayName = bakery_planning_day_name($dow);
    $dayParam = bakery_planning_day_param($dow);
    $h = 'bakery_planning_h';
    $html = '<section class="pc-drawer__body" data-pc-drawer-body data-customer="' . $cid . '" data-date="' . $h($date) . '"'
        . ' data-pc-dirty-text="' . $h(bakery_t('planning_console.drawer_dirty')) . '"'
        . ' data-pc-other-dirty-text="' . $h(bakery_t('planning_console.other_column_dirty')) . '"'
        . ' data-pc-none-text="' . $h(bakery_t('planning_console.nothing_changed')) . '">';
    $html .= '<header class="pc-drawer__head"><h2><a href="' . $h(bakery_planning_link('hub', ['customer_id' => $cid, 'date' => $date])) . '">'
        . $h($cust['name']) . '</a></h2>'
        . '<p class="pc-drawer__date">' . $h(bakery_planning_date_label($date)) . '</p>'
        . '<p class="pc-drawer__state ' . $h(bakery_planning_cell_class($cell)) . '">' . $h(bakery_planning_state_text($cell)) . '</p>'
        . '<button type="button" class="pc-btn pc-drawer__close" data-pc-close>' . $h(bakery_t('common.close')) . '</button></header>';

    // 1. Summary: standing against this day, and the stored order value.
    $parts = [];
    if ((int)$cell['standing_pcs'] > 0) {
        $parts[] = bakery_t('planning_console.summary_standing', ['pieces' => bakery_planning_n('pieces', (int)$cell['standing_pcs'])]);
    }
    if ($cell['order_id'] !== null && $cell['dated_pcs'] !== null) {
        $parts[] = bakery_t('planning_console.summary_dated', ['pieces' => bakery_planning_n('pieces', (int)$cell['dated_pcs'])]);
    }
    if (is_array($d['order'] ?? null)) {
        $money = bakery_planning_money($d['order'], $date <= (string)($d['today'] ?? $date));
        $parts[] = bakery_t('planning_console.strip_ordered', ['amount' => bakery_planning_money_label($money['ordered'])])
            . (!empty($money['ordered_partial']) ? ' (' . bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)($d['order']['unpriced_lines'] ?? 0)]) . ')' : '');
    }
    if (!empty($cell['marks']['no_route'])) {
        $parts[] = bakery_t('planning_console.no_standing_route');
    }
    if ($parts !== []) {
        $html .= '<p class="pc-drawer__summary">' . $h(implode(' · ', $parts)) . '</p>';
    }
    $html .= bakery_planning_lapse_html(
        is_array($d['lapse'] ?? null) ? $d['lapse'] : null,
        isset($d['last_confirmed']) && is_string($d['last_confirmed']) ? $d['last_confirmed'] : null,
        (int)($d['standing_week'] ?? 0)
    );

    // Order changes close the day before delivery (today is already locked): tomorrow's drawer says so.
    if (!empty($cell['editable']) && $date === bakery_planning_add_days((string)($d['today'] ?? $date), 1)) {
        $html .= '<p class="pc-note pc-drawer__cutoff">' . $h(bakery_t('planning_console.today_ready_cutoff_today')) . '</p>';
    }
    if ($cell['lock'] !== null) {
        $html .= '<p class="pc-lock">' . $h(bakery_planning_lock_text($cell['lock'])) . '</p>';
        if ($cell['lock'] === 'lock_carry') {
            $html .= bakery_planning_render_links([bakery_planning_link_pair('driver_assignment', ['date' => $date], 'planning_console.action_remove_carry')]);
        } else {
            $html .= bakery_planning_render_links([bakery_planning_link_pair('daily_orders', ['date' => $date, 'view' => 'edit', 'review' => 'all', 'customer' => (string)$cust['name'], 'order_id' => (int)($cell['order_id'] ?? 0)])]);
        }
    }

    $actionsByProduct = [];
    $otherActions = [];
    foreach ($d['actions'] ?? [] as $a) {
        if ($a['product_id'] !== null) {
            $actionsByProduct[(int)$a['product_id']][$a['action']] = $a;
        } else {
            $otherActions[] = $a;
        }
    }

    // 2. What happened on this weekday: photos, amounts, outcome.
    $html .= '<h3>' . $h(bakery_t('planning_console.drawer_history', ['day' => bakery_planning_day_param($dow, true)])) . '</h3>';
    if (empty($d['history'])) {
        $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.history_none')) . '</p>';
    } else {
        $html .= '<ul class="pc-history">';
        foreach ($d['history'] as $hst) {
            $outcomeText = $hst['visit_key'] !== null ? bakery_t((string)$hst['visit_key'])
                : bakery_t('planning_console.last_no_driver');
            if ($hst['outcome'] === 'not_recorded') {
                $outcomeText = bakery_t('route_health.not_recorded');
            }
            $html .= '<li class="pc-history__item pc-cell--' . $h($hst['outcome']) . '">';
            if ($hst['hero'] !== null) {
                $html .= '<a href="' . $h($hst['hero']['full']) . '"><img src="' . $h($hst['hero']['thumb']) . '" width="40" height="40" loading="lazy" alt="' . $h(bakery_t('planning_console.link_photo')) . '"></a>';
            }
            $html .= '<strong>' . $h(bakery_planning_date_label($hst['date'])) . '</strong> ';
            $html .= bakery_planning_driver_chip($hst['driver_id'], $hst['driver']) . ' <span>' . $h($outcomeText) . '</span>';
            if ($hst['carry']) {
                $html .= ' <span class="pc-tag">' . $h(bakery_t('planning_console.state_carry', ['date' => ''])) . '</span>';
            }
            $money = $hst['money'];
            $amount = bakery_planning_money_label($money['ordered']);
            if (!empty($money['ordered_partial'])) {
                $amount .= ' (' . bakery_planning_t('planning_console.flag_unpriced', ['count' => (int)($hst['unpriced'] ?? 0)]) . ')';
            }
            $html .= '<br><span>' . $h(bakery_t('planning_console.history_ordered', ['pieces' => bakery_planning_n('pieces', (int)$hst['pcs']), 'amount' => $amount])) . '</span>';
            $html .= ' <span>' . $h($money['confirmed'] !== null ? bakery_t('planning_console.history_confirmed', ['amount' => bakery_route_summary_format_money($money['confirmed'])]) : bakery_t('planning_console.history_unconfirmed')) . '</span>';
            if ($money['cash'] !== null) {
                $html .= ' <span>' . $h(bakery_t('planning_console.history_cash', ['amount' => bakery_route_summary_format_money($money['cash'])])) . '</span>';
            }
            if ($hst['kept'] !== null) {
                $html .= ' <span>' . $h(bakery_t('planning_console.history_kept', ['kept' => bakery_planning_num((int)$hst['kept']), 'ordered' => bakery_planning_num((int)$hst['pcs'])])) . '</span>';
            }
            if ($hst['credits'] !== null && (int)$hst['credits'] > 0) {
                $html .= ' <span>' . $h(bakery_planning_t('planning_console.history_credits', ['count' => (int)$hst['credits']])) . '</span>';
            }
            $html .= ' <span>' . $h($hst['photos'] !== [] ? bakery_planning_t('planning_console.history_photos', ['count' => count($hst['photos'])]) : bakery_t('planning_console.history_no_photo')) . '</span>';
            if ($hst['money']['confirmed'] !== null) {
                $html .= ' <a class="pc-link" href="' . $h(bakery_planning_link('invoice', ['daily_order_id' => (int)$hst['order_id']])) . '">' . $h(bakery_t('planning_console.link_invoice')) . '</a>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    $acc = $d['acceptance'];
    if ($acc === null || $acc['pct'] === null) {
        $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.acceptance_thin')) . '</p>';
    } else {
        $html .= '<p>' . $h(bakery_planning_t('planning_console.acceptance', ['pct' => (int)$acc['pct'], 'count' => (int)$acc['n']])) . '</p>';
        if ($acc['est_pct'] !== null && $acc['est_pct'] > 0) {
            $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.acceptance_estimated', ['pct' => (int)$acc['est_pct']])) . '</p>';
        }
    }

    // 3. Route.
    $html .= '<h3>' . $h(bakery_t('planning_console.drawer_route')) . '</h3><dl class="pc-route">';
    $sd = $d['standing_driver'];
    $html .= '<dt>' . $h(bakery_t('planning_console.standing_driver', ['day' => $dayParam])) . '</dt><dd>'
        . bakery_planning_driver_chip($sd['id'] ?? null, $sd['name'] ?? null) . '</dd>';
    $dd = $d['dated_driver'];
    $html .= '<dt>' . $h(bakery_t('planning_console.dated_driver')) . '</dt><dd>' . bakery_planning_driver_chip($dd['id'] ?? null, $dd['name'] ?? null) . '</dd>';
    $usual = $d['usual'] ?? [];
    if (($usual['usual_driver_id'] ?? null) !== null) {
        $html .= '<dt></dt><dd>' . $h(bakery_t('planning_console.usual_driver', [
            'driver' => (string)$usual['usual_name'],
            'visits' => (int)$usual['usual_visits'],
            'total' => (int)($usual['total'] ?? 0),
        ])) . '</dd>';
    }
    $html .= '</dl>';
    if (!empty($d['removal'])) {
        $r = $d['removal'];
        $text = !empty($r['bot']) ? bakery_t('planning_console.removed_by_bot')
            : (($r['by_name'] ?? null) !== null ? bakery_t('planning_console.removed_by', ['name' => (string)$r['by_name']]) : bakery_t('planning_console.removed_by_unknown'));
        $html .= '<p class="pc-note">' . $h($text) . '</p>';
    }
    $routeActions = array_values(array_filter($otherActions, static function ($a) {
        return $a['action'] === 'save_route';
    }));
    if ($routeActions !== []) {
        $selId = 'pc-drv-' . $cid . '-' . $dow;
        $html .= '<p class="pc-route-edit"><select id="' . $h($selId) . '" class="pc-select" aria-label="' . $h(bakery_t('planning_console.standing_driver', ['day' => $dayParam])) . '">';
        $html .= '<option value="0">' . $h(bakery_t('planning_console.no_driver')) . '</option>';
        foreach ($d['drivers'] ?? [] as $drv) {
            if (!empty($drv['archived'])) {
                continue;
            }
            $selected = (int)($sd['id'] ?? 0) === (int)$drv['id'] ? ' selected' : '';
            $html .= '<option value="' . (int)$drv['id'] . '"' . $selected . '>' . $h($drv['name']) . '</option>';
        }
        $html .= '</select>';
        $danger = '';
        foreach ($routeActions as $a) {
            if (($a['variant'] ?? '') === 'danger') {
                $danger .= bakery_planning_render_action($a);
                continue;
            }
            $extra = $a['label_key'] === 'planning_console.action_set_driver' ? ' data-pc-input="' . $h($selId) . '" data-pc-input-field="driver_id"' : '';
            $html .= bakery_planning_render_action($a, $extra);
        }
        $html .= '</p>';
        if ($danger !== '') {
            // Kept apart from the select so it never reads as one of its values.
            $html .= '<p class="pc-route-remove">' . $danger . '</p>';
        }
        if (!empty($d['planned_driver_dates'])) {
            $pairs = [];
            foreach ($d['planned_driver_dates'] as $pd) {
                $pairs[] = '<a class="pc-link" href="' . $h(bakery_planning_link('driver_assignment', ['date' => $pd])) . '">' . $h(bakery_planning_date_short($pd)) . '</a>';
            }
            $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.notice_planned_driver')) . ' ' . implode(' ', $pairs) . '</p>';
        }
    }

    // 4. Products: one compact table, one pair of save buttons for the changed lines.
    $html .= '<h3>' . $h(bakery_t('planning_console.drawer_lines')) . '</h3>';
    $showDelivered = false;
    foreach ($d['lines'] as $line) {
        $showDelivered = $showDelivered || $line['delivered_qty'] !== null;
    }
    $html .= '<table class="pc-lines' . ($showDelivered ? ' pc-lines--delivered' : '') . '"><thead><tr><th>' . $h(bakery_t('planning_console.col_product')) . '</th><th>'
        . $h(bakery_t('planning_console.col_standing', ['day' => $dayParam])) . '</th><th>' . $h(bakery_t('planning_console.col_dated')) . '</th>'
        . ($showDelivered ? '<th>' . $h(bakery_t('planning_console.col_delivered')) . '</th>' : '') . '</tr></thead><tbody>';
    $hasStandingInputs = false;
    $hasDatedInputs = false;
    $restoreDiffers = false;
    $standingPositive = false;
    $input = static function (string $id, string $field, int $pid, int $value, array $action, string $label, ?int $standingValue = null) use ($h): string {
        return '<input type="number" min="0" step="1" inputmode="numeric" class="pc-qty" id="' . $h($id) . '"'
            . ' value="' . $value . '" data-orig="' . $value . '" data-pc-line="' . $pid . '" data-pc-field="' . $h($field) . '"'
            . ($standingValue !== null ? ' data-standing="' . $standingValue . '"' : '')
            . ' data-pc-line-action="' . $h($action['action']) . '" data-pc-line-endpoint="' . $h($action['endpoint']) . '"'
            . ' data-pc-payload="' . $h(json_encode($action['payload'], JSON_UNESCAPED_UNICODE)) . '"'
            . ' aria-label="' . $h($label) . '">';
    };
    foreach ($d['lines'] as $pid => $line) {
        $pid = (int)$pid;
        $base = 'pc-q-' . $cid . '-' . preg_replace('/[^0-9]/', '', $date) . '-' . $pid;
        $standingQty = $line['standing_qty'] === null ? 0 : (int)$line['standing_qty'];
        $standingPositive = $standingPositive || $standingQty > 0;
        $html .= '<tr data-pc-product="' . $h($line['name']) . '"><td>' . $h($line['name']) . '</td>';
        if (isset($actionsByProduct[$pid]['save_order'])) {
            $hasStandingInputs = true;
            $html .= '<td>' . $input($base . '-s', 'standing', $pid, $standingQty, $actionsByProduct[$pid]['save_order'],
                bakery_t('planning_console.col_standing', ['day' => $dayParam]) . ' ' . $line['name']) . '</td>';
        } else {
            $html .= '<td>' . $h($line['standing_qty'] === null ? '' : bakery_planning_num((int)$line['standing_qty'])) . '</td>';
        }
        if (isset($actionsByProduct[$pid]['set_dated_quantity'])) {
            $hasDatedInputs = true;
            if ($line['dated_qty'] === null ? $standingQty > 0 : (int)$line['dated_qty'] !== $standingQty) {
                $restoreDiffers = true;
            }
            $html .= '<td>' . $input($base . '-d', 'dated', $pid, (int)($line['dated_qty'] ?? $line['standing_qty'] ?? 0), $actionsByProduct[$pid]['set_dated_quantity'],
                bakery_t('planning_console.col_dated') . ' ' . $line['name'], $standingQty) . '</td>';
        } else {
            $html .= '<td>' . $h($line['dated_qty'] === null ? '' : bakery_planning_num((int)$line['dated_qty'])) . '</td>';
        }
        $delivered = $line['delivered_qty'] === null ? '' : bakery_planning_num((int)$line['delivered_qty']) . ($line['estimated'] ? ' (' . bakery_t('planning_console.estimated') . ')' : '');
        $html .= ($showDelivered ? '<td>' . $h($delivered) . '</td>' : '') . '</tr>';
    }
    $html .= '</tbody></table>';
    if ($hasStandingInputs || $hasDatedInputs) {
        $html .= '<p class="pc-batch">';
        if ($hasStandingInputs) {
            $confirmParams = ['day' => bakery_planning_day_param($dow, true), 'customer' => (string)$cust['name']];
            $html .= '<button type="button" class="pc-btn pc-btn--primary" data-pc-batch="standing"'
                . ' data-confirm-one="' . $h(bakery_t('planning_console.confirm_standing_ahead_batch_one', ['count' => 1] + $confirmParams)) . '"'
                . ' data-confirm-many="' . $h(bakery_t('planning_console.confirm_standing_ahead_batch', ['count' => '%COUNT%'] + $confirmParams)) . '">'
                . $h(bakery_t('planning_console.action_save_standing', ['day' => $dayParam])) . '</button>';
            $html .= '<button type="button" class="pc-btn" data-pc-zero="standing">' . $h(bakery_t('planning_console.action_zero_standing', ['day' => $dayParam])) . '</button>';
        }
        if ($hasDatedInputs) {
            $html .= '<button type="button" class="pc-btn pc-btn--primary" data-pc-batch="dated">' . $h(bakery_t('planning_console.action_save_dated')) . '</button>';
            // Every differing line goes back to its standing quantity (0 for lines not in standing),
            // one set_dated_quantity per line. Offered only when a line differs.
            if ($cell['order_id'] !== null && $standingPositive && $restoreDiffers) {
                $html .= '<button type="button" class="pc-btn" data-pc-restore>' . $h(bakery_t('planning_console.action_restore_standing')) . '</button>';
            }
        }
        $html .= '</p>';
    }
    $html .= bakery_planning_render_links([bakery_planning_link_pair('som', ['customer_id' => $cid, 'day' => $dow], 'planning_console.other_products')]);
    // Generated dated orders keep their quantities when standing changes, the drawer's own date included.
    $unchanged = array_values($d['unchanged_dates'] ?? []);
    if ($unchanged !== []) {
        $html .= '<p class="pc-note">' . $h(bakery_t('planning_console.notice_unchanged_days', ['dates' => implode(', ', array_map('bakery_planning_date_short', $unchanged))])) . '</p>';
    }

    // 5. Day actions.
    $dayActions = array_values(array_filter($otherActions, static function ($a) {
        return $a['action'] !== 'save_route';
    }));
    if ($dayActions !== []) {
        $html .= '<p class="pc-actions">';
        foreach ($dayActions as $a) {
            $extra = !empty($a['none_text_key']) ? ' data-pc-none-text="' . $h(bakery_t((string)$a['none_text_key'])) . '"' : '';
            $html .= bakery_planning_render_action($a, $extra);
        }
        $html .= '</p>';
    }
    $html .= bakery_planning_render_links($d['links'] ?? []);
    return $html . '</section>';
}

function bakery_planning_insight_text(string $key, array $params): string
{
    return bakery_planning_t($key, $params);
}

function bakery_planning_render_insight(array $item, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $sev = preg_replace('/[^a-z]/', '', (string)$item['severity']);
    $html = '<li class="pc-ins pc-ins--' . $h($sev) . '" data-pc-insight="' . $h($item['id']) . '"'
        . ($item['customer_id'] !== null ? ' data-customer="' . (int)$item['customer_id'] . '"' : '')
        . ($item['date'] !== null ? ' data-date="' . $h($item['date']) . '"' : '') . '>';
    $html .= '<p class="pc-ins__text">' . $h(bakery_planning_insight_text((string)$item['key'], $item['params'] ?? [])) . '</p>';
    foreach ($item['sub'] ?? [] as $sub) {
        $html .= '<p class="pc-ins__sub">' . $h(bakery_planning_t((string)$sub[0], $sub[1] ?? [])) . '</p>';
    }
    $action = $item['action'] ?? null;
    if (is_array($action)) {
        if ($action['kind'] === 'drawer') {
            $href = bakery_planning_link('self', array_merge($ctx['self_params'] ?? [], [
                'customer_id' => (int)$action['payload']['customer_id'],
                'on' => (string)$action['payload']['on'],
            ]));
            // Say what the click does and whom it opens, not just a date.
            $on = (string)$action['payload']['on'];
            $cust = trim((string)($item['params']['customer'] ?? ''));
            $label = $cust === ''
                ? bakery_planning_date_label($on)
                : bakery_t((string)($action['label_key'] ?? 'planning_console.action_open_day'), ['customer' => $cust, 'date' => bakery_planning_date_label($on)]);
            $html .= '<p><a class="pc-btn" data-pc-open-drawer data-customer="' . (int)$action['payload']['customer_id'] . '" data-date="'
                . $h($on) . '" href="' . $h($href) . '" aria-label="' . $h($label) . '">' . $h($label) . '</a></p>';
        } else {
            $html .= '<p>' . bakery_planning_render_action([
                'action' => $action['kind'],
                'endpoint' => $action['endpoint'],
                'payload' => $action['payload'],
                'label_key' => $action['label_key'] ?? ($action['kind'] === 'save_route' ? 'planning_console.action_set_driver' : 'planning_console.action_skip_day'),
                'label_params' => $action['label_params'] ?? [],
                'confirm_key' => $action['confirm_key'] ?? null,
                'confirm_params' => $action['confirm_params'] ?? [],
            ]) . '</p>';
        }
    }
    $html .= bakery_planning_render_links($item['links'] ?? []);
    return $html . '</li>';
}

