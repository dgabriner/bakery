<?php
/**
 * Planning Console, part 12 of 16: Page renderers (section 3).
 * Loaded only by includes/planning_console.php, which holds the contract
 * and the shared requires. Split from that file without changes.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/* ------------------------------------------------------------------------
 * Page renderers (section 3). The page script only echoes these, so the
 * whole body can be rendered and checked from the test suite.
 * --------------------------------------------------------------------- */

/** Whole-dollar label for the narrow strip cards. Display only, from stored values. */
function bakery_planning_money_short(float $amount): string
{
    return '$' . number_format(round($amount), 0);
}

/** Filters that every console link carries (lens, date, span, view, zone, driver, state, search). */
function bakery_planning_self_params(array $m): array
{
    $req = $m['req'] ?? [];
    return [
        'lens' => (string)($m['lens'] ?? ($req['lens'] ?? 'today')),
        'date' => (string)($req['date'] ?? ''),
        'span' => (string)($req['span'] ?? 'next'),
        'view' => (string)($req['view'] ?? 'matrix'),
        'zone' => (string)($req['zone'] ?? ''),
        'driver' => (int)($req['driver_id'] ?? 0),
        'state' => (string)($req['state'] ?? ''),
        'q' => (string)($req['q'] ?? ''),
    ];
}

function bakery_planning_self_link(array $m, array $override = []): string
{
    $params = array_merge(bakery_planning_self_params($m), $override);
    if (($params['lens'] ?? '') === 'today') {
        unset($params['lens']);
    }
    // Span, view and the state chip belong to the week lens only.
    if (($params['lens'] ?? 'today') !== 'week') {
        unset($params['span'], $params['view'], $params['state']);
    }
    if (($params['span'] ?? '') === 'next') {
        unset($params['span']);
    }
    if (($params['view'] ?? '') === 'matrix') {
        unset($params['view']);
    }
    return bakery_planning_link('self', $params);
}

/** The matrix column shown on a phone: D, or the last date of a "last" span. */
function bakery_planning_active_date(array $m): string
{
    $dates = $m['dates'] ?? [];
    $D = (string)($m['req']['date'] ?? '');
    if (in_array($D, $dates, true)) {
        return $D;
    }
    return $dates !== [] ? (string)$dates[count($dates) - 1] : $D;
}

function bakery_planning_zone_display(string $zone): string
{
    return $zone === '__none' ? bakery_t('planning_console.no_zone') : $zone;
}

function bakery_planning_safe_color(string $color): string
{
    $color = strtolower(trim($color));
    return preg_match('/^#[0-9a-f]{6}$/', $color) === 1 ? $color : '';
}

function bakery_planning_driver_name(array $m, ?int $driverId): string
{
    if ($driverId === null) {
        return '';
    }
    return (string)($m['drivers'][$driverId]['name'] ?? ('#' . $driverId));
}

/** Page bootstrap for window.__PLANNING_CONSOLE__. Kept small: the inline script must stay under 2,000 chars. */
function bakery_planning_bootstrap(array $m, string $today): array
{
    $req = $m['req'] ?? [];
    $base = defined('BASE_URL') ? (string)BASE_URL : '';
    return [
        'date' => (string)($req['date'] ?? $today),
        'today' => $today,
        'lens' => (string)($m['lens'] ?? 'today'),
        'span' => (string)($req['span'] ?? 'next'),
        'view' => (string)($req['view'] ?? 'matrix'),
        'state' => (string)($req['state'] ?? ''),
        'q' => (string)($req['q'] ?? ''),
        'dates' => array_values($m['dates'] ?? []),
        'urls' => [
            'self' => $base . 'planning_console.php',
            'daily' => $base . 'daily_orders_api.php',
            'som' => $base . 'standing_orders_manager_api.php',
            'routes' => $base . 'standing_routes.php',
        ],
        'i18n' => [
            'saving' => bakery_t('planning_console.saving'),
            'saved' => bakery_t('planning_console.saved'),
            'save_failed' => bakery_t('planning_console.save_failed'),
            'session_expired' => bakery_t('planning_console.session_expired'),
            'network_error' => bakery_t('planning_console.network_error'),
            'loading' => bakery_t('planning_console.loading'),
            'row_stale' => bakery_t('planning_console.row_stale'),
        ],
    ];
}

function bakery_planning_render_header(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $req = $m['req'];
    $D = (string)$req['date'];
    $today = (string)$m['today'];
    $lens = (string)($m['lens'] ?? ($req['lens'] ?? 'week'));
    $step = in_array($lens, ['today', 'kitchen'], true) ? 1 : 7;
    $html = '<header class="pc-head"><div class="pc-head__copy">'
        . '<p class="pc-eyebrow">' . $h(bakery_t('planning_console.eyebrow')) . '</p>'
        . '<h1>' . $h(bakery_t('page.planning_console')) . '</h1>'
        . '<p class="pc-subtitle">' . $h(bakery_planning_date_label($D)) . '</p></div>';

    $html .= '<nav class="pc-head__nav" aria-label="' . $h(bakery_t('planning_console.date_label')) . '">'
        . '<div class="pc-seg">'
        . '<a class="pc-btn" href="' . $h(bakery_planning_self_link($m, ['date' => bakery_planning_add_days($D, -$step)])) . '">'
        . $h(bakery_t($step === 1 ? 'planning_console.back_1' : 'planning_console.back_7')) . '</a>'
        . '<a class="pc-btn' . ($D === $today ? ' is-current' : '') . '" href="' . $h(bakery_planning_self_link($m, ['date' => $today])) . '"' . ($D === $today ? ' aria-current="date"' : '') . '>' . $h(bakery_t('common.today')) . '</a>'
        . '<a class="pc-btn" href="' . $h(bakery_planning_self_link($m, ['date' => bakery_planning_add_days($D, $step)])) . '">'
        . $h(bakery_t($step === 1 ? 'planning_console.ahead_1' : 'planning_console.ahead_7')) . '</a>'
        . '</div>';
    if ($lens === 'week') {
        $toggle = static function (string $key, string $current, array $options) use ($m, $h): string {
            $out = '<div class="pc-seg" role="group">';
            foreach ($options as $value => $labelKey) {
                $on = $current === $value;
                $out .= '<a class="pc-btn' . ($on ? ' is-current' : '') . '" href="' . $h(bakery_planning_self_link($m, [$key => $value])) . '"'
                    . ($on ? ' aria-current="page"' : '') . '>' . $h(bakery_t($labelKey)) . '</a>';
            }
            return $out . '</div>';
        };
        $html .= $toggle('span', (string)$req['span'], ['next' => 'planning_console.span_next', 'last' => 'planning_console.span_last']);
        $html .= $toggle('view', (string)$req['view'], ['matrix' => 'planning_console.view_matrix', 'zones' => 'planning_console.view_zones']);
    }
    $html .= '</nav>';

    // Trust: a short chip; the full sentence opens under it.
    if (!empty($m['trust'])) {
        $html .= '<details class="pc-trust"><summary>' . $h(bakery_t('planning_console.trust_chip', ['pct' => (int)$m['trust']['pct']])) . '</summary>'
            . '<p>' . $h(bakery_t('planning_console.trust_banner', [
                'closed' => (int)$m['trust']['closed'],
                'total' => (int)$m['trust']['total'],
            ])) . '</p></details>';
    }
    $html .= '</header>';
    $html .= bakery_planning_render_lens_bar($m);

    if ($lens === 'week') {
        $html .= bakery_planning_render_filters($m);
    }
    if (in_array($lens, ['week', 'results'], true)) {
        $html .= '<details class="pc-howto"><summary>' . $h(bakery_t('planning_console.how_to_read')) . '</summary>'
            . '<p class="pc-note">' . $h(bakery_t('planning_console.money_note')) . '</p>'
            . '<p class="pc-note">' . $h(bakery_t('planning_console.carry_note')) . '</p></details>';
    }
    return $html;
}

/** Five lenses on one URL. Each link keeps the date and the zone, driver and search filters. */
function bakery_planning_render_lens_bar(array $m): string
{
    $h = 'bakery_planning_h';
    $lens = (string)($m['lens'] ?? 'week');
    static $keys = [
        'today' => 'planning_console.lens_today',
        'week' => 'planning_console.lens_week',
        'plan' => 'planning_console.lens_plan',
        'kitchen' => 'planning_console.lens_kitchen',
        'results' => 'planning_console.lens_results',
    ];
    $html = '<nav class="pc-lenses" aria-label="' . $h(bakery_t('planning_console.lens_label')) . '"><ul>';
    foreach (bakery_planning_lenses() as $id) {
        $on = $id === $lens;
        $html .= '<li><a class="pc-lens' . ($on ? ' is-current' : '') . '" data-pc-lens="' . $h($id) . '" href="'
            . $h(bakery_planning_self_link($m, ['lens' => $id])) . '"' . ($on ? ' aria-current="page"' : '') . '>'
            . $h(bakery_t($keys[$id])) . '</a></li>';
    }
    return $html . '</ul></nav>';
}

/** GET filter form for the week lens: zone, driver, search. */
function bakery_planning_render_filters(array $m): string
{
    $h = 'bakery_planning_h';
    $req = $m['req'];
    $D = (string)$req['date'];
    $action = (defined('BASE_URL') ? (string)BASE_URL : '') . 'planning_console.php';
    $html = '<form class="pc-filters" method="get" action="' . $h($action) . '">'
        . '<input type="hidden" name="lens" value="week">'
        . '<input type="hidden" name="date" value="' . $h($D) . '">';
    if ($req['span'] !== 'next') {
        $html .= '<input type="hidden" name="span" value="' . $h($req['span']) . '">';
    }
    if ($req['view'] !== 'matrix') {
        $html .= '<input type="hidden" name="view" value="' . $h($req['view']) . '">';
    }
    $zoneNames = [];
    foreach ($m['zone_catalog'] ?? [] as $z) {
        $zoneNames[strtolower((string)$z['name'])] = (string)$z['name'];
    }
    foreach ($m['zone_names'] ?? [] as $name) {
        if ($name !== '__none' && !isset($zoneNames[strtolower((string)$name)])) {
            $zoneNames[strtolower((string)$name)] = (string)$name;
        }
    }
    $html .= '<label class="pc-field"><span>' . $h(bakery_t('planning_console.filter_zone')) . '</span><select name="zone">'
        . '<option value="">' . $h(bakery_t('planning_console.filter_zone_all')) . '</option>';
    foreach ($zoneNames as $name) {
        $html .= '<option value="' . $h($name) . '"' . ((string)$req['zone'] === $name ? ' selected' : '') . '>' . $h($name) . '</option>';
    }
    $html .= '<option value="__none"' . ((string)$req['zone'] === '__none' ? ' selected' : '') . '>' . $h(bakery_t('planning_console.no_zone')) . '</option></select></label>';
    $html .= '<label class="pc-field"><span>' . $h(bakery_t('planning_console.filter_driver')) . '</span><select name="driver">'
        . '<option value="0">' . $h(bakery_t('planning_console.filter_driver_all')) . '</option>';
    foreach ($m['drivers'] ?? [] as $drv) {
        if (!empty($drv['archived']) && (int)$drv['id'] !== (int)$req['driver_id']) {
            continue;
        }
        $html .= '<option value="' . (int)$drv['id'] . '"' . ((int)$drv['id'] === (int)$req['driver_id'] ? ' selected' : '') . '>' . $h($drv['name']) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<label class="pc-field pc-field--search"><span>' . $h(bakery_t('planning_console.search_placeholder')) . '</span>'
        . '<input type="search" name="q" value="' . $h($req['q']) . '" placeholder="' . $h(bakery_t('planning_console.search_placeholder')) . '" autocomplete="off" data-pc-search></label>';
    return $html . '<button type="submit" class="pc-btn pc-btn--primary">' . $h(bakery_t('planning_console.apply')) . '</button></form>';
}

/**
 * Week lens: one line of totals over the strip. Past days count recorded pieces, confirmed
 * money and closed stops; days ahead keep orders on the books apart from the standing forecast.
 */
function bakery_planning_render_week_totals(array $m): string
{
    $h = 'bakery_planning_h';
    $today = (string)$m['today'];
    $D = (string)($m['req']['date'] ?? $today);
    // The strip is D-7..D+6. Days before today are recorded; days from today on are planned.
    // Each part names its own dates, so a past or future D never mislabels the span.
    $lastFrom = bakery_planning_add_days($D, -7);
    $lastTo = min(bakery_planning_add_days($D, 6), bakery_planning_add_days($today, -1));
    $nextFrom = max($lastFrom, $today);
    $nextTo = bakery_planning_add_days($D, 6);
    $last = ['pcs' => 0, 'confirmed' => 0.0, 'has_confirmed' => false, 'closed' => 0, 'stops' => 0, 'gap' => 0, 'days' => 0];
    $next = ['pcs' => 0, 'ordered' => 0.0, 'forecast' => 0, 'has_ordered' => false, 'days' => 0];
    foreach ($m['strip'] ?? [] as $d => $s) {
        $d = (string)$d;
        if ($d >= $lastFrom && $d <= $lastTo) {
            $last['days']++;
            $last['pcs'] += (int)$s['pcs'];
            $last['confirmed'] += (float)($s['confirmed_value'] ?? 0);
            $last['has_confirmed'] = $last['has_confirmed'] || (float)($s['confirmed_value'] ?? 0) > 0;
            $last['closed'] += (int)($s['closed_nc'] ?? 0);
            $last['stops'] += (int)$s['stops_nc'];
            $last['gap'] += !empty($s['under_recorded']) ? 1 : 0;
            continue;
        }
        if ($d < $nextFrom || $d > $nextTo) {
            continue;
        }
        // Dated beats standing per customer; standing counts only where no dated order exists yet.
        $dm = bakery_planning_demand_for_date($m['core'] ?? [], $d, $today, (string)$m['horizon_end']);
        $next['days']++;
        $next['pcs'] += (int)$dm['dated_pcs'];
        $next['forecast'] += (int)$dm['forecast_pcs'];
        if ((int)$dm['dated_pcs'] > 0 && $s['ordered_value'] !== null) {
            $next['ordered'] += (float)$s['ordered_value'];
            $next['has_ordered'] = true;
        }
    }
    $html = '<p class="pc-totals">';
    if ($last['days'] > 0) {
        // Nothing confirmed in the app is not $0: the sentence leaves the money out.
        $params = [
            'from' => bakery_planning_date_short($lastFrom),
            'to' => bakery_planning_date_short($lastTo),
            'pieces' => bakery_planning_n('pieces', $last['pcs']),
            'closed' => bakery_planning_num($last['closed']),
            'stops' => bakery_planning_n('stops', $last['stops']),
        ];
        $html .= '<span class="pc-totals__part">' . $h($last['has_confirmed']
            ? bakery_t('planning_console.totals_last', $params + ['money' => bakery_planning_money_short($last['confirmed'])])
            : bakery_t('planning_console.totals_last_no_money', $params)) . '</span>';
        if ($last['gap'] > 0) {
            $html .= ' <span class="pc-flag pc-flag--warn">' . $h(bakery_planning_t('planning_console.totals_gap', ['count' => $last['gap']])) . '</span>';
        }
    }
    if ($next['days'] > 0) {
        $params = [
            'from' => bakery_planning_date_short($nextFrom),
            'to' => bakery_planning_date_short($nextTo),
            'pieces' => bakery_planning_n('pieces', $next['pcs']),
        ];
        $html .= '<span class="pc-totals__part">' . $h($next['has_ordered']
            ? bakery_t('planning_console.totals_next', $params + ['money' => bakery_planning_money_short($next['ordered'])])
            : bakery_t('planning_console.totals_next_no_money', $params)) . '</span>';
        if ($next['forecast'] > 0) {
            $html .= ' <span class="pc-totals__part pc-muted">' . $h(bakery_t('planning_console.totals_forecast', [
                'pieces' => bakery_planning_n('pieces', $next['forecast']),
            ])) . '</span>';
        }
    }
    return $html . '</p>';
}

/** The carry-tonight estimate button. Today only; the JS fetches part=carry on click. */
function bakery_planning_render_carry_button(string $d): string
{
    $h = 'bakery_planning_h';
    $tpl = bakery_t('planning_console.carry_tonight', ['stops' => '%STOPS%', 'pieces' => '%PIECES%', 'date' => '%DATE%']);
    return '<div class="pc-carry"><button type="button" class="pc-btn pc-btn--sm" data-pc-carry="' . $h($d) . '"'
        . ' data-tpl-some="' . $h($tpl) . '" data-tpl-none="' . $h(bakery_t('planning_console.carry_tonight_none')) . '"'
        . ' data-tpl-unavailable="' . $h(bakery_t('planning_console.carry_tonight_unavailable')) . '"'
        . ' data-tpl-stops-one="' . $h(bakery_t('planning_console.n_stops_one', ['count' => '%N%'])) . '"'
        . ' data-tpl-stops-many="' . $h(bakery_t('planning_console.n_stops_many', ['count' => '%N%'])) . '"'
        . ' data-tpl-pieces-one="' . $h(bakery_t('planning_console.n_pieces_one', ['count' => '%N%'])) . '"'
        . ' data-tpl-pieces-many="' . $h(bakery_t('planning_console.n_pieces_many', ['count' => '%N%'])) . '"'
        . ' title="' . $h(bakery_t('planning_console.carry_tonight_note')) . '">'
        . $h(bakery_t('planning_console.carry_tonight_button')) . '</button>'
        . '<span class="pc-carry__out" data-pc-carry-out aria-live="polite"></span>'
        . '<p class="pc-note pc-carry__rule" data-pc-carry-note hidden></p></div>';
}

/** 14-day strip, D-7..D+6. Not recorded is never 0: a past day with no stops says so. */
function bakery_planning_render_strip(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $th = $m['th'] ?? bakery_planning_thresholds();
    $today = (string)$m['today'];
    $matrixDates = $m['dates'] ?? [];
    $active = bakery_planning_active_date($m);
    $html = '<section class="pc-strip" aria-label="' . $h(bakery_t('planning_console.date_label')) . '"><ol class="pc-strip__list">';
    foreach ($m['strip'] as $d => $s) {
        $d = (string)$d;
        $isPast = !empty($s['is_past']);
        $gap = $isPast && !empty($s['under_recorded']);
        $classes = ['pc-day'];
        if (!empty($s['is_today'])) {
            $classes[] = 'pc-day--today';
        }
        if ($isPast) {
            $classes[] = 'pc-day--past';
        }
        if ($gap) {
            $classes[] = 'pc-day--hatched';
        }
        if (in_array($d, $matrixDates, true)) {
            $classes[] = 'pc-day--in-matrix';
        }
        if ($d === $active) {
            $classes[] = 'is-active';
        }
        $html .= '<li class="' . $h(implode(' ', $classes)) . '" data-pc-day="' . $h($d) . '">';
        $html .= '<a class="pc-day__link" data-pc-strip="' . $h($d) . '" href="' . $h(bakery_planning_self_link($m, ['date' => $d, 'span' => 'next'])) . '"'
            . (!empty($s['is_today']) ? ' aria-current="date"' : '') . '>';
        // Line 1: the day.
        $html .= '<span class="pc-day__name">' . $h(bakery_planning_day_name((int)$s['dow'], true)) . ' <b>' . (int)substr($d, 8, 2) . '</b></span>';

        $ordersNc = (int)$s['orders_nc'];
        $stops = bakery_planning_n('stops', (int)$s['stops_nc']);
        $pieces = bakery_planning_n('pieces', (int)$s['pcs']);
        // A date the generator has not filled yet is still a forecast, even with a hand-made order.
        $forecastOnly = $d >= $today && ($ordersNc === 0 || !empty($s['not_generated']));
        $notRecordedShown = false;
        // Line 2: volume. A recording gap never prints a bare 0 as the day's quantity.
        if ($forecastOnly) {
            $html .= '<span class="pc-day__line pc-muted">' . $h(bakery_t('planning_console.strip_forecast_pieces', ['pieces' => bakery_planning_n('pieces', (int)$s['standing_pcs_forecast'])])) . '</span>';
        } elseif ($gap && $ordersNc === 0) {
            $html .= '<span class="pc-day__line pc-nr">' . $h(bakery_t('route_health.not_recorded')) . '</span>';
            $notRecordedShown = true;
        } elseif ($gap) {
            $html .= '<span class="pc-day__line pc-muted">' . $h(bakery_t('planning_console.strip_recorded_partial', ['stops' => $stops, 'pieces' => $pieces])) . '</span>';
        } else {
            $html .= '<span class="pc-day__line">' . $h(bakery_t('planning_console.strip_volume', ['stops' => $stops, 'pieces' => $pieces])) . '</span>';
        }
        // Line 3: against a typical day of this weekday.
        $typ = $s['typical'] ?? null;
        if (is_array($typ)) {
            if (!empty($typ['thin']) || $typ['pcs'] === null) {
                $html .= '<span class="pc-day__line pc-muted">' . $h(bakery_t('planning_console.strip_typical_thin')) . '</span>';
            } else {
                $typPcs = bakery_planning_num((int)round((float)$typ['pcs']));
                if ($s['delta_pct'] !== null) {
                    $pct = (int)$s['delta_pct'];
                    $arrow = abs($pct) >= (int)$th['trend_arrow_pct'] ? ($pct > 0 ? "\u{2191}" : "\u{2193}") : '';
                    $line = bakery_t('planning_console.strip_vs_typical', ['pct' => $arrow . ($pct > 0 ? '+' : '') . $pct, 'pieces' => $typPcs]);
                } else {
                    $line = bakery_t('planning_console.strip_typical', ['pieces' => $typPcs]);
                }
                $html .= '<span class="pc-day__line pc-day__typical">' . $h($line) . '</span>';
            }
        }
        // Line 4: money. Ahead: what was ordered. Past: what was confirmed and closed.
        $unpriced = (int)$s['unpriced_lines'];
        $moneyMark = static function (string $amount) use ($unpriced, $h): string {
            if ($unpriced <= 0) {
                return $h($amount);
            }
            $note = bakery_planning_t('planning_console.flag_unpriced', ['count' => $unpriced]);
            return '<span class="pc-floor" title="' . $h($note) . '">' . $h($amount) . '+<span class="pc-vh"> (' . $h($note) . ')</span></span>';
        };
        if (!$isPast) {
            if (!$forecastOnly && $ordersNc > 0 && $s['ordered_value'] !== null) {
                $html .= '<span class="pc-day__line">' . str_replace('%AMOUNT%', $moneyMark(bakery_planning_money_short((float)$s['ordered_value'])),
                    $h(bakery_t('planning_console.strip_ordered', ['amount' => '%AMOUNT%']))) . '</span>';
            }
        } elseif ((int)$s['stops_nc'] > 0 && $s['closed_nc'] !== null) {
            $closed = ['closed' => (int)$s['closed_nc'], 'stops' => (int)$s['stops_nc']];
            $muted = $gap ? ' pc-muted' : '';
            if ($s['confirmed_value'] !== null && (float)$s['confirmed_value'] > 0) {
                $html .= '<span class="pc-day__line' . $muted . '">' . str_replace('%AMOUNT%', $moneyMark(bakery_planning_money_short((float)$s['confirmed_value'])),
                    $h(bakery_t('planning_console.strip_past_money', ['amount' => '%AMOUNT%'] + $closed))) . '</span>';
            } else {
                $html .= '<span class="pc-day__line' . $muted . '">' . $h(bakery_t('planning_console.strip_closed', $closed)) . '</span>';
            }
        } elseif (!$notRecordedShown) {
            $html .= '<span class="pc-day__line pc-nr">' . $h(bakery_t('route_health.not_recorded')) . '</span>';
        }

        // Chips: worst first, at most 2, the rest behind "+N". Past days keep only what
        // happened (off-route open orders, carries, recording gaps); planning chips are for ahead.
        $flags = [];
        if (!$isPast) {
            if (!empty($s['not_generated'])) {
                $flags[] = ['warn', bakery_t('planning_console.flag_not_generated')];
            }
            if ((int)$s['missing'] > 0 && empty($s['not_generated'])) {
                $flags[] = ['warn', bakery_planning_t('planning_console.flag_missing', ['count' => (int)$s['missing']])];
            }
            if ((int)$s['unrouted'] > 0) {
                $flags[] = ['bad', bakery_planning_t('planning_console.flag_unrouted', ['count' => (int)$s['unrouted']])];
            }
            if ((int)$s['routed_empty'] > 0) {
                $flags[] = ['info', bakery_planning_t('planning_console.flag_route_empty', ['count' => (int)$s['routed_empty']])];
            }
            // The chip says generation will fill the full standing order. The bakery stays open on
            // holidays, so it is information, not a warning.
            if (!empty($s['holiday'])) {
                $flags[] = ['info', bakery_t('planning_console.flag_holiday')];
            }
        }
        if ((int)$s['orders_carry'] > 0) {
            $flags[] = ['carry', bakery_planning_t('planning_console.flag_carry', ['count' => (int)$s['orders_carry']])];
        }
        if ((int)$s['removed_open'] > 0) {
            $flags[] = ['bad', bakery_planning_t('planning_console.flag_removed_open', ['count' => (int)$s['removed_open']])];
        }
        if ($gap) {
            $flags[] = ['nr', bakery_t('planning_console.flag_under_recorded')];
        }
        if ($flags !== []) {
            $rank = ['bad' => 0, 'nr' => 1, 'warn' => 2, 'carry' => 3, 'info' => 4];
            $keyed = [];
            foreach ($flags as $i => $f) {
                $keyed[] = [$rank[$f[0]] ?? 5, $i, $f];
            }
            usort($keyed, static function ($a, $b) {
                return [$a[0], $a[1]] <=> [$b[0], $b[1]];
            });
            $flags = array_column($keyed, 2);
            $shown = array_slice($flags, 0, 2);
            $rest = array_slice($flags, 2);
            $html .= '<span class="pc-day__flags">';
            foreach ($shown as $f) {
                $html .= '<span class="pc-flag pc-flag--' . $h($f[0]) . '">' . $h($f[1]) . '</span>';
            }
            if ($rest !== []) {
                $restText = implode(', ', array_column($rest, 1));
                $html .= '<span class="pc-flag pc-flag--more" title="' . $h($restText) . '">+' . count($rest)
                    . '<span class="pc-vh">: ' . $h($restText) . '</span></span>';
            }
            $html .= '</span>';
        }
        $html .= '</a>';
        if (!empty($s['is_today']) && !empty($m['carry_today'])) {
            $html .= bakery_planning_render_carry_button($d);
        }
        $html .= '</li>';
    }
    return $html . '</ol></section>';
}

/** Client filter chips; counts come from the visible matrix rows. */
function bakery_planning_render_state_chips(array $m): string
{
    $h = 'bakery_planning_h';
    $counts = ['attention' => 0, 'unrouted' => 0, 'missing' => 0, 'changed' => 0, 'carry' => 0, 'route_empty' => 0, 'not_recorded' => 0];
    foreach ($m['rows'] as $row) {
        $attention = false;
        $seen = [];
        foreach ($row['cells'] as $cell) {
            $attention = $attention || !empty($cell['attention']);
            $seen[(string)$cell['state']] = true;
        }
        $counts['attention'] += $attention ? 1 : 0;
        foreach (['unrouted', 'missing', 'changed', 'carry', 'route_empty', 'not_recorded'] as $s) {
            $counts[$s] += isset($seen[$s]) ? 1 : 0;
        }
    }
    $labels = [
        '' => bakery_t('planning_console.filter_state_all'),
        'attention' => bakery_t('planning_console.filter_attention'),
        'unrouted' => bakery_t('planning_console.state_unrouted'),
        'missing' => bakery_t('planning_console.state_missing'),
        'changed' => bakery_t('planning_console.state_changed'),
        'carry' => bakery_planning_t('planning_console.flag_carry', ['count' => $counts['carry']]),
        'route_empty' => bakery_t('planning_console.state_route_empty'),
        'not_recorded' => bakery_t('route_health.not_recorded'),
    ];
    $current = (string)($m['req']['state'] ?? '');
    $html = '<div class="pc-chips" role="group" aria-label="' . $h(bakery_t('planning_console.filter_attention')) . '">';
    foreach ($labels as $state => $label) {
        $n = $state === '' ? count($m['rows']) : $counts[$state];
        if ($state !== '' && $state !== 'attention' && $state !== $current && $n === 0) {
            continue;
        }
        $on = $current === $state;
        $html .= '<button type="button" class="pc-chipbtn' . ($state !== '' ? ' pc-chipbtn--' . $h($state) : '') . ($on ? ' is-on' : '') . '"'
            . ' data-pc-filter="' . $h($state) . '" aria-pressed="' . ($on ? 'true' : 'false') . '">' . $h($label)
            . ($state !== 'carry' ? ' <span class="pc-chipbtn__n">' . (int)$n . '</span>' : '') . '</button>';
    }
    return $html . '</div>';
}

/** Row header: name, standing load, sparkline, typical and trend, kept, last and next, icons. */
function bakery_planning_render_rowhead(array $row, array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $th = $m['th'] ?? bakery_planning_thresholds();
    $c = $row['customer'];
    $cid = (int)$c['id'];
    $s = $row['summary'] ?? [];
    $D = (string)$m['req']['date'];
    $html = '<div class="pc-rh__top"><a class="pc-rh__name" href="' . $h(bakery_planning_link('hub', ['customer_id' => $cid, 'date' => $D])) . '">' . $h($c['name']) . '</a>';
    if ((int)$row['pcs_week'] > 0) {
        $html .= '<span class="pc-rh__load">' . $h(bakery_t('planning_console.per_week', ['pieces' => bakery_planning_num((int)$row['pcs_week'])])) . '</span>';
    }
    $icons = [
        'icon_lapsed' => 'planning_console.icon_lapsed',
        'icon_sell' => 'planning_console.icon_sell',
        'icon_late' => 'planning_console.icon_late',
        'icon_location' => 'planning_console.icon_location',
        'state_inactive' => 'planning_console.state_inactive',
    ];
    foreach ($row['icons'] ?? [] as $icon) {
        if (!isset($icons[$icon])) {
            continue;
        }
        $text = bakery_t($icons[$icon]);
        $html .= '<span class="pc-icon pc-icon--' . $h(str_replace('_', '-', $icon)) . '" title="' . $h($text) . '" role="img" aria-label="' . $h($text) . '"></span>';
    }
    $html .= '</div>';
    $html .= bakery_planning_lapse_html($row['lapse'] ?? null, $row['last_confirmed'] ?? null, (int)($row['lapse']['standing_week'] ?? $row['pcs_week'] ?? 0));

    $html .= '<div class="pc-rh__mid">' . bakery_planning_sparkline_svg($s['buckets'] ?? []);
    $partial = !empty($s['partial']) ? ' ' . bakery_t('planning_console.partial') : '';
    $html .= '<span class="pc-rh__facts pc-rh__more pc-rh__wide">';
    if (($s['typical_week'] ?? null) !== null) {
        $html .= '<span>' . $h(bakery_t('planning_console.typical_week', ['pieces' => bakery_planning_num((int)round((float)$s['typical_week']))])) . '</span>';
        $trend = $s['trend_pct'] ?? null;
        if ($trend !== null && abs((int)$trend) >= (int)$th['trend_arrow_pct']) {
            $html .= '<span class="pc-trend">' . $h(bakery_t((int)$trend > 0 ? 'planning_console.trend_up' : 'planning_console.trend_down', ['pct' => abs((int)$trend)])) . '</span>';
        }
    } else {
        $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.history_thin')) . '</span>';
    }
    if (($s['kept_pct'] ?? null) !== null) {
        $html .= '<span>' . $h(bakery_t('planning_console.kept', ['pct' => (int)$s['kept_pct'], 'count' => (int)$s['kept_n']]) . $partial) . '</span>';
        if (($s['returns_pct'] ?? null) !== null) {
            $html .= '<span>' . $h(bakery_t('planning_console.returns', ['pct' => (int)$s['returns_pct']]) . $partial) . '</span>';
        }
    }
    $html .= '</span></div>';

    $html .= '<div class="pc-rh__bottom">';
    $last = $s['last'] ?? null;
    $html .= '<span class="pc-rh__last pc-rh__more">';
    if ($last === null) {
        $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.last_none')) . '</span>';
    } else {
        if (($last['photo_id'] ?? null) !== null) {
            $pid = (int)$last['photo_id'];
            $html .= '<a class="pc-thumb" href="' . $h(bakery_planning_link('photo', ['id' => $pid])) . '"><img src="'
                . $h(bakery_planning_link('photo', ['id' => $pid, 'size' => 'thumb'])) . '" width="40" height="40" loading="lazy" alt="'
                . $h(bakery_t('planning_console.link_photo')) . '"></a>';
        }
        $html .= '<span>' . $h(bakery_t('planning_console.last_delivery', ['date' => bakery_planning_date_short((string)$last['date'])])) . '</span>';
        $outKeys = ['closed' => 'planning_console.last_closed', 'not_closed' => 'planning_console.last_not_closed', 'no_driver' => 'planning_console.last_no_driver'];
        $outcome = (string)($last['outcome'] ?? 'no_driver');
        $outcome = isset($outKeys[$outcome]) ? $outcome : 'no_driver';
        $html .= '<span class="pc-tag pc-tag--' . $h($outcome) . '">' . $h(bakery_t($outKeys[$outcome])) . '</span>';
    }
    $html .= '</span>';
    $next = $s['next'] ?? null;
    $html .= '<span class="pc-rh__next">';
    if ($next === null) {
        $html .= '<span class="pc-muted">' . $h(bakery_t('planning_console.next_none')) . '</span>';
    } else {
        $nd = $next['driver_id'] !== null ? (int)$next['driver_id'] : null;
        $html .= '<span>' . $h(bakery_t('planning_console.next_expected', ['date' => bakery_planning_date_label((string)$next['date'])])) . '</span>'
            . '<span>' . $h(bakery_planning_n('pieces', (int)$next['pcs'])) . '</span>'
            . bakery_planning_driver_chip($nd, bakery_planning_driver_name($m, $nd))
            . '<span class="pc-tag pc-tag--' . $h(preg_replace('/[^a-z_]/', '', (string)$next['basis'])) . '">' . $h(bakery_planning_state_text(['state' => (string)$next['basis']])) . '</span>';
    }
    $html .= '</span></div>';
    return $html;
}

/** Customer x day matrix grouped by zone, with a driver-load footer. */
function bakery_planning_render_matrix(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $dates = $m['dates'];
    $D = (string)$m['req']['date'];
    $today = (string)$m['today'];
    $active = bakery_planning_active_date($m);
    $colClass = static function (string $d) use ($active, $today): string {
        return 'pc-col' . ($d === $active ? ' is-active' : '') . ($d === $today ? ' is-today' : '') . ($d < $today ? ' is-past' : '');
    };
    $html = bakery_planning_render_state_chips($m);
    if ($m['rows'] === []) {
        return $html . '<p class="pc-empty">' . $h(bakery_t('planning_console.no_rows')) . '</p>';
    }
    $html .= '<p class="pc-empty" data-pc-empty hidden>' . $h(bakery_t('planning_console.no_rows')) . '</p>';
    $html .= '<div class="pc-matrix-wrap" data-pc-matrix><table class="pc-matrix">';
    $html .= '<thead><tr><th scope="col" class="pc-corner">' . $h(bakery_t('planning_console.col_customer')) . '</th>';
    foreach ($dates as $d) {
        $html .= '<th scope="col" class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '"><span class="pc-col__dow">'
            . $h(bakery_planning_day_name(bakery_planning_dow($d), true)) . '</span> <span class="pc-col__date">' . $h(bakery_planning_date_compact($d)) . '</span></th>';
    }
    $html .= '</tr></thead>';

    foreach ($m['zones'] as $zone) {
        $zname = (string)$zone['name'];
        $color = bakery_planning_safe_color((string)$zone['color']);
        $ids = $zone['customer_ids'];
        usort($ids, static function ($a, $b) use ($m) {
            return strnatcasecmp((string)$m['rows'][$a]['customer']['name'], (string)$m['rows'][$b]['customer']['name']);
        });
        $html .= '<tbody class="pc-zone" data-pc-zone="' . $h($zname) . '"' . ($color !== '' ? ' style="--pc-zone-color: ' . $h($color) . '"' : '') . '>';
        $html .= '<tr class="pc-zone__head"><th scope="rowgroup" class="pc-zone__label"><span class="pc-zone__bar" aria-hidden="true"></span>'
            . '<span class="pc-zone__name">' . $h(bakery_planning_zone_display($zname)) . '</span> '
            . '<span class="pc-muted">' . $h(bakery_planning_t('planning_console.zone_customers', ['count' => count($ids)])) . '</span></th>';
        foreach ($dates as $d) {
            $drv = [];
            foreach ($ids as $cid) {
                $cell = $m['rows'][$cid]['cells'][$d] ?? null;
                if ($cell !== null && $cell['driver_id'] !== null && !in_array($cell['state'], ['skipped', 'inactive', 'carry', 'none'], true)) {
                    $drv[(int)$cell['driver_id']] = true;
                }
            }
            $html .= '<td class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '">'
                . (count($drv) >= 2 ? '<span class="pc-flag pc-flag--warn">' . $h(bakery_t('planning_console.zone_split', ['count' => count($drv)])) . '</span>' : '')
                . '</td>';
        }
        $html .= '</tr>';
        foreach ($ids as $cid) {
            $row = $m['rows'][$cid];
            $attention = false;
            foreach ($row['cells'] as $cell) {
                $attention = $attention || !empty($cell['attention']);
            }
            $name = (string)$row['customer']['name'];
            $lname = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
            $html .= '<tr class="pc-row' . ((int)$row['customer']['is_active'] !== 1 ? ' pc-row--inactive' : '') . '" data-pc-row data-customer="' . (int)$cid . '"'
                . ' data-name="' . $h($lname) . '" data-attention="' . ($attention ? '1' : '0') . '">';
            $html .= '<th scope="row" class="pc-rowhead">' . bakery_planning_render_rowhead($row, $m, $ctx) . '</th>';
            foreach ($dates as $d) {
                $html .= '<td class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '">'
                    . (isset($row['cells'][$d]) ? bakery_planning_render_cell($row['cells'][$d], ['customer_name' => $name]) : '') . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody>';
    }

    // Footer: driver load per date. Column D adds the finish estimate when the route load report ran.
    $html .= '<tfoot><tr class="pc-foot"><th scope="row" class="pc-foot__label">' . $h(bakery_t('planning_console.drawer_route')) . '</th>';
    $maxStops = (int)($m['max_stops'] ?? 15);
    foreach ($dates as $d) {
        $html .= '<td class="' . $colClass($d) . '" data-pc-col="' . $h($d) . '"><ul class="pc-load">';
        $byDriver = $m['footers'][$d] ?? [];
        uasort($byDriver, static function ($a, $b) {
            return (int)$b['stops'] <=> (int)$a['stops'];
        });
        foreach ($byDriver as $did => $f) {
            $did = (int)$did;
            $over = !empty($f['over_max']);
            $html .= '<li class="pc-load__item' . ($over ? ' pc-load__item--over' : '') . '">'
                . bakery_planning_driver_chip($did, bakery_planning_driver_name($m, $did))
                . '<span>' . $h(bakery_t('planning_console.driver_load', ['stops' => bakery_planning_n('stops', (int)$f['stops']), 'pieces' => bakery_planning_n('pieces', (int)$f['pcs'])])) . '</span>';
            if ($over) {
                $html .= '<span class="pc-flag pc-flag--bad">' . $h(bakery_t('planning_console.over_max_stops', ['max' => $maxStops])) . '</span>';
            }
            if ($d === $D && ($f['finish'] ?? null) !== null) {
                $html .= '<span class="pc-muted' . (!empty($f['over_time']) ? ' pc-late' : '') . '">'
                    . $h(bakery_t(!empty($f['over_time']) ? 'planning_console.finish_late' : 'planning_console.finish', ['time' => (string)$f['finish']])) . '</span>';
            }
            $html .= '</li>';
        }
        $html .= '</ul></td>';
    }
    $html .= '</tr></tfoot></table></div>';
    return $html;
}

/** Zone x weekday summary of the standing plan and actual stops. */
function bakery_planning_render_zones(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $summary = $m['zone_summary'] ?? [];
    $D = (string)$m['req']['date'];
    $html = '<h2 class="pc-h2">' . $h(bakery_t('planning_console.zones_title')) . '</h2>';
    if ($summary === []) {
        return $html . '<p class="pc-empty">' . $h(bakery_t('planning_console.no_rows')) . '</p>';
    }
    $order = [];
    foreach ($m['zone_catalog'] ?? [] as $z) {
        foreach (array_keys($summary) as $label) {
            $label = (string)$label;
            if ($label !== '__none' && strtolower($label) === strtolower((string)$z['name']) && !in_array($label, $order, true)) {
                $order[] = $label;
            }
        }
    }
    $rest = array_values(array_diff(array_map('strval', array_keys($summary)), $order, ['__none']));
    sort($rest, SORT_NATURAL | SORT_FLAG_CASE);
    $order = array_merge($order, $rest, isset($summary['__none']) ? ['__none'] : []);
    $zoneFilter = (string)($m['req']['zone'] ?? '');

    $html .= '<div class="pc-matrix-wrap"><table class="pc-zones"><thead><tr><th scope="col" class="pc-corner">'
        . $h(bakery_t('planning_console.view_zones')) . '</th>';
    for ($dow = 1; $dow <= 7; $dow++) {
        $html .= '<th scope="col">' . $h(bakery_planning_day_name($dow, true)) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($order as $zone) {
        if ($zoneFilter !== '' && $zone !== $zoneFilter) {
            continue;
        }
        $color = bakery_planning_safe_color(bakery_zone_color($m['zone_catalog'] ?? [], $zone, ''));
        $html .= '<tr class="pc-zrow"' . ($color !== '' ? ' style="--pc-zone-color: ' . $h($color) . '"' : '') . '><th scope="row" class="pc-zone__label"><span class="pc-zone__bar" aria-hidden="true"></span>'
            . $h(bakery_planning_zone_display($zone)) . '</th>';
        for ($dow = 1; $dow <= 7; $dow++) {
            $cell = $summary[$zone][$dow] ?? null;
            if ($cell === null) {
                $html .= '<td class="pc-zcell pc-zcell--blank" data-dow="' . $dow . '"></td>';
                continue;
            }
            $nDrivers = count($cell['drivers']);
            $cls = 'pc-zcell' . ($nDrivers >= 3 ? ' pc-zcell--split3' : ($nDrivers === 2 ? ' pc-zcell--split2' : ''));
            $href = bakery_planning_self_link($m, ['view' => 'matrix', 'zone' => $zone, 'date' => bakery_planning_next_dow_date($D, $dow)]);
            $html .= '<td class="' . $cls . '" data-dow="' . $dow . '"><a class="pc-zcell__link" href="' . $h($href) . '">'
                . '<span class="pc-zcell__day">' . $h(bakery_planning_day_name($dow, true)) . '</span>';
            $byDriver = $cell['drivers'];
            arsort($byDriver);
            foreach ($byDriver as $did => $n) {
                $html .= bakery_planning_driver_chip((int)$did, bakery_planning_driver_name($m, (int)$did) . ' ' . "\u{00D7}" . (int)$n);
            }
            $html .= '<span class="pc-zcell__line">' . $h(bakery_t('planning_console.driver_load', ['stops' => bakery_planning_n('stops', (int)$cell['standing_stops']), 'pieces' => bakery_planning_n('pieces', (int)$cell['standing_pcs'])])) . '</span>';
            $actual = $cell['actual_per_week'];
            $html .= '<span class="pc-zcell__line pc-muted">' . $h($actual === null
                ? bakery_t('route_health.not_recorded')
                : bakery_t('planning_console.zones_actual', ['count' => rtrim(rtrim(number_format((float)$actual, 1), '0'), '.')])) . '</span>';
            if ((int)$cell['gap_no_route'] > 0) {
                $html .= '<span class="pc-flag pc-flag--bad">' . $h(bakery_planning_t('planning_console.zones_gap', ['count' => (int)$cell['gap_no_route']])) . '</span>';
            }
            $html .= '</a></td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/** Short heading for each rule group in the rail. Every key is listed so the i18n checks see it. */
function bakery_planning_rule_label(string $rule): string
{
    static $keys = [
        'R1' => 'planning_console.rule_r1',
        'R2' => 'planning_console.rule_r2',
        'R3a' => 'planning_console.rule_r3a',
        'R3b' => 'planning_console.rule_r3b',
        'R4' => 'planning_console.rule_r4',
        'T15' => 'planning_console.rule_t15',
        'R5' => 'planning_console.rule_r5',
        'T10' => 'planning_console.rule_t10',
        'R6' => 'planning_console.rule_r6',
        'R9' => 'planning_console.rule_r9',
        'I9' => 'planning_console.rule_i9',
        'R7' => 'planning_console.rule_r7',
        'R8' => 'planning_console.rule_r8',
        'T21' => 'planning_console.rule_t21',
        'R10' => 'planning_console.rule_r10',
        'NG' => 'planning_console.rule_ng',
        'R11' => 'planning_console.rule_r11',
        'R12' => 'planning_console.rule_r12',
    ];
    return isset($keys[$rule]) ? bakery_t($keys[$rule]) : $rule;
}

/**
 * Severity groups, then one group per rule inside them: the 3 items with the most at stake
 * show, the rest fold behind "Show N more". Rule groups with the most at stake come first.
 *
 * @return array<string,list<array{rule:string,items:list<array>,stake:int}>>
 */
function bakery_planning_rail_groups(array $insights): array
{
    $groups = ['high' => [], 'medium' => [], 'info' => []];
    foreach ($insights as $item) {
        $sev = (string)($item['severity'] ?? 'info');
        $sev = isset($groups[$sev]) ? $sev : 'info';
        $rule = (string)($item['rule'] ?? '');
        $groups[$sev][$rule][] = $item;
    }
    $stakeOf = static function (array $item): int {
        return (int)($item['n'] ?? 0);
    };
    $out = [];
    foreach ($groups as $sev => $byRule) {
        $list = [];
        foreach ($byRule as $rule => $items) {
            usort($items, static function ($a, $b) use ($stakeOf) {
                $c = $stakeOf($b) <=> $stakeOf($a);
                if ($c !== 0) {
                    return $c;
                }
                $c = strcmp((string)($a['date'] ?? '9999'), (string)($b['date'] ?? '9999'));
                if ($c !== 0) {
                    return $c;
                }
                return strnatcasecmp((string)($a['params']['customer'] ?? ''), (string)($b['params']['customer'] ?? ''));
            });
            $list[] = ['rule' => (string)$rule, 'items' => $items, 'stake' => array_sum(array_map($stakeOf, $items))];
        }
        usort($list, static function ($a, $b) {
            return [$b['stake'], count($b['items']), $a['rule']] <=> [$a['stake'], count($a['items']), $b['rule']];
        });
        $out[$sev] = $list;
    }
    return $out;
}

/** The "Needs attention" rail and the static owner cards. */
function bakery_planning_render_rail(array $m, array $ctx = []): string
{
    $h = 'bakery_planning_h';
    $top = 3;
    $html = '<aside class="pc-rail" aria-labelledby="pc-rail-title"><h2 class="pc-h2" id="pc-rail-title">' . $h(bakery_t('planning_console.insights_title')) . '</h2>';
    $groups = bakery_planning_rail_groups($m['insights'] ?? []);
    if ($groups['high'] === [] && $groups['medium'] === [] && $groups['info'] === []) {
        $html .= '<p class="pc-muted">' . $h(bakery_t('planning_console.insights_none')) . '</p>';
    }
    $ctx['self_params'] = bakery_planning_self_params($m);
    $sevKeys = ['high' => 'planning_console.severity_high', 'medium' => 'planning_console.severity_medium', 'info' => 'planning_console.severity_info'];
    foreach ($groups as $sev => $rules) {
        if ($rules === []) {
            continue;
        }
        $total = 0;
        foreach ($rules as $g) {
            $total += count($g['items']);
        }
        $html .= '<details class="pc-rail__group pc-rail__group--' . $sev . '" data-pc-rail-group' . ($sev === 'high' ? ' open' : '') . '>'
            . '<summary>' . $h(bakery_t($sevKeys[$sev])) . ' <span class="pc-chipbtn__n">' . $total . '</span></summary>';
        foreach ($rules as $g) {
            $items = $g['items'];
            $html .= '<section class="pc-rule" data-pc-rule="' . $h($g['rule']) . '"><h3 class="pc-rule__head">'
                . $h(bakery_planning_rule_label($g['rule'])) . ' <span class="pc-chipbtn__n">' . count($items) . '</span></h3>'
                . '<ul class="pc-ins-list">';
            foreach (array_slice($items, 0, $top) as $item) {
                $html .= bakery_planning_render_insight($item, $ctx);
            }
            $html .= '</ul>';
            $rest = array_slice($items, $top);
            if ($rest !== []) {
                $html .= '<details class="pc-rail__more"><summary>' . $h(bakery_planning_t('planning_console.show_more', ['count' => count($rest)])) . '</summary><ul class="pc-ins-list">';
                foreach ($rest as $item) {
                    $html .= bakery_planning_render_insight($item, $ctx);
                }
                $html .= '</ul></details>';
            }
            $html .= '</section>';
        }
        $html .= '</details>';
    }
    $html .= '<details class="pc-rail__group pc-rail__group--owner" data-pc-rail-group><summary>' . $h(bakery_t('planning_console.owner_title')) . '</summary><ul class="pc-owner">';
    foreach ($m['owner_cards'] ?? [] as $key) {
        $html .= '<li>' . $h(bakery_t((string)$key)) . '</li>';
    }
    return $html . '</ul></details></aside>';
}

