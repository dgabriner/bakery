<?php
// Security check
define('ACCESS_ALLOWED', true);

// Load essential includes first
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/standing_route_analysis.php';
require_once 'includes/route_load.php';
require_once 'includes/ui.php';

/*
 * Standing Routes: the weekly customer-to-driver plan.
 *   ?view=stores  By store. Standing vs usual driver vs standing orders, one row per store.
 *   ?view=board   Driver board. Each driver's standing stops by weekday.
 * Both views write through save_route / apply_suggested below. There is no other write path.
 */

function bakery_sr_h($value): string
{
    return bakery_ui_h($value);
}

/** Color slot per driver id, so a driver keeps its color when someone else is archived. */
function bakery_sr_driver_slot(int $driverId): int
{
    return $driverId > 0 ? (($driverId - 1) % 8) + 1 : 0;
}

function bakery_sr_zone_label(string $zone): string
{
    return trim($zone) !== '' ? trim($zone) : bakery_t('standing_routes.no_zone');
}

/** Board order inside a day: by zone, no zone last, then by name. The JS inserts by the same key. */
function bakery_sr_stop_sort_key(array $customer): string
{
    $zone = trim((string)$customer['zone']);
    return mb_strtolower(($zone === '' ? '~' : $zone) . '|' . (string)$customer['name'], 'UTF-8');
}

/** One line of history for a day cell: the usual driver, the mix, or the standing-order units. */
function bakery_sr_cell_evidence(array $cell): string
{
    $mix = $cell['mix'] ?? [];
    usort($mix, static function ($a, $b) {
        return (int)$b['visits'] <=> (int)$a['visits'];
    });
    $total = 0;
    foreach ($mix as $row) {
        $total += (int)$row['visits'];
    }
    if (!empty($cell['usual_name'])) {
        return bakery_t(
            !empty($cell['usual_archived']) ? 'standing_routes.ev_usual_archived' : 'standing_routes.ev_usual',
            ['driver' => (string)$cell['usual_name'], 'visits' => (int)$cell['usual_visits'], 'total' => $total]
        );
    }
    if ($mix) {
        $bits = [];
        foreach ($mix as $row) {
            $bits[] = $row['name'] . ' ' . (int)$row['visits'];
        }
        return implode(' · ', $bits);
    }
    if (!empty($cell['has_orders'])) {
        return bakery_t('standing_routes.ev_orders', ['n' => (int)$cell['order_units']]);
    }
    return '';
}

/** Short visible note for the cells that need a person: [text, tone]. */
function bakery_sr_cell_note(array $cell, string $suggestName): array
{
    $params = $cell['reason_params'] ?? [];
    switch ((string)($cell['reason_key'] ?? '')) {
        case 'standing_routes.reason_standing_archived':
            return [bakery_t('standing_routes.note_archived', ['driver' => (string)($params['driver'] ?? '')]), 'warn'];
        case 'standing_routes.reason_usual_archived':
            return [bakery_t('standing_routes.note_archived', ['driver' => (string)($params['driver'] ?? '')]), 'ask'];
        case 'standing_routes.reason_zone':
            return !empty($cell['applyable']) && $suggestName !== ''
                ? [bakery_t('standing_routes.note_zone', ['driver' => $suggestName]), 'muted']
                : ['', ''];
        case 'standing_routes.reason_split':
            return [bakery_t('standing_routes.note_split'), 'ask'];
        case 'standing_routes.reason_fuzzy':
            return [bakery_t('standing_routes.note_fuzzy'), 'ask'];
        case 'standing_routes.reason_fill':
            return [bakery_t('standing_routes.note_fill'), 'ask'];
        case 'standing_routes.reason_orders':
            return [bakery_t('standing_routes.note_orders'), 'danger'];
    }
    return ['', ''];
}

/**
 * @param array<string,mixed> $store one entry of bakery_standing_route_store_analysis()['stores']
 * @param array{drivers:list<array<string,mixed>>,driver_names:array<int,string>,day_short:array<int,string>} $ctx
 */
function bakery_sr_store_row_html(array $store, array $ctx): string
{
    $id = (int)$store['id'];
    $name = (string)$store['name'];
    $statuses = [];
    foreach ($store['days'] as $cell) {
        $statuses[(string)$cell['status']] = true;
    }
    $out = '<tr class="sr-row" data-customer-id="' . $id . '" data-name="' . bakery_sr_h(mb_strtolower($name, 'UTF-8'))
        . '" data-zone="' . bakery_sr_h(bakery_sr_zone_label((string)$store['zone']))
        . '" data-statuses=" ' . bakery_sr_h(implode(' ', array_keys($statuses))) . ' ">';
    $out .= '<th scope="row" class="sr-store">'
        . '<a class="sr-store-name" href="customer_record.php?customer_id=' . $id . '">' . bakery_sr_h($name) . '</a>'
        // Delivery mode cannot open Standing Orders: leave the link out there (F04).
        . ((!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('standing_orders_manager.php'))
            ? '<a class="sr-store-sub" href="standing_orders_manager.php?customer_id=' . $id . '&amp;full_week=1">'
                . bakery_sr_h(bakery_t('standing_routes.orders_link')) . '</a>'
            : '');
    if ((int)$store['applyable_count'] > 0) {
        $out .= '<button type="button" class="sr-btn sr-btn-soft sr-apply-store" data-customer-id="' . $id . '">'
            . bakery_sr_h(bakery_t('standing_routes.apply_all', ['n' => (int)$store['applyable_count']])) . '</button>';
    }
    $out .= '</th>';

    foreach ($ctx['day_short'] as $dow => $dayLabel) {
        $cell = $store['days'][$dow];
        $status = (string)$cell['status'];
        $standingId = (int)($cell['standing_driver_id'] ?? 0);
        $suggestId = (int)($cell['suggest_driver_id'] ?? 0);
        $suggestName = $suggestId > 0 ? (string)($ctx['driver_names'][$suggestId] ?? '') : '';
        $evidence = bakery_sr_cell_evidence($cell);
        [$note, $tone] = bakery_sr_cell_note($cell, $suggestName);
        $quiet = $standingId === 0 && $status === 'empty' && $evidence === '';
        $reason = bakery_t((string)$cell['reason_key'], $cell['reason_params'] ?? []);

        $out .= '<td class="sr-cell is-' . bakery_sr_h($status) . ($quiet ? ' is-quiet' : '') . '" data-status="' . bakery_sr_h($status)
            . '" data-day="' . (int)$dow . '"' . ($quiet ? '' : ' title="' . bakery_sr_h($reason) . '"') . '>';
        $out .= '<select class="sr-pill sr-d' . bakery_sr_driver_slot($standingId) . '" data-customer-id="' . $id . '" data-day="' . (int)$dow
            . '" data-prev="' . $standingId . '" aria-label="' . bakery_sr_h(bakery_t('standing_routes.cell_label', ['store' => $name, 'day' => $dayLabel])) . '">';
        $out .= '<option value="0">' . bakery_sr_h(bakery_t('standing_routes.no_driver')) . '</option>';
        if (!empty($cell['standing_archived'])) {
            $out .= '<option value="' . $standingId . '" selected disabled>'
                . bakery_sr_h(bakery_t('standing_routes.archived', ['driver' => (string)($ctx['driver_names'][$standingId] ?? ('#' . $standingId))])) . '</option>';
        }
        foreach ($ctx['drivers'] as $driver) {
            $did = (int)$driver['id'];
            $out .= '<option value="' . $did . '"' . ($did === $standingId ? ' selected' : '') . '>' . bakery_sr_h((string)$driver['name']) . '</option>';
        }
        $out .= '</select>';
        if ($evidence !== '') {
            $out .= '<div class="sr-ev">' . bakery_sr_h($evidence) . '</div>';
        }
        if ($note !== '') {
            $out .= '<div class="sr-note is-' . bakery_sr_h($tone) . '">' . bakery_sr_h($note) . '</div>';
        }
        if (!empty($cell['applyable']) && $suggestName !== '') {
            $out .= '<button type="button" class="sr-btn sr-btn-soft sr-apply" data-customer-id="' . $id . '" data-day="' . (int)$dow . '">'
                . bakery_sr_h(bakery_t('standing_routes.apply_to', ['driver' => $suggestName])) . '</button>';
        }
        $last = $ctx['last_changes'][$id][$dow] ?? null;
        $lastLabel = is_array($last) ? (string)($last['label'] ?? '') : '';
        $noneLabel = bakery_standing_route_plain('standing_routes.last_none', 'No change recorded for this day yet.', [], 'Todavía no hay un cambio registrado para este día.');
        $tapLabel = bakery_standing_route_plain('standing_routes.last_change', 'Last change', [], 'Último cambio');
        $out .= '<button type="button" class="sr-last" data-last-change="' . bakery_sr_h($lastLabel !== '' ? $lastLabel : $noneLabel) . '"'
            . ($lastLabel === '' ? ' data-last-empty="1"' : '') . '>'
            . bakery_sr_h($tapLabel) . '</button>';
        $out .= '<div class="sr-last-text" hidden></div>';
        $out .= '</td>';
    }
    return $out . '</tr>';
}

/** Context the row renderer needs, shared by the page and the POST refresh. */
function bakery_sr_row_context(array $analysis, array $lastChanges = []): array
{
    return [
        'drivers' => $analysis['drivers'],
        'driver_names' => $analysis['driver_names'],
        'day_short' => bakery_day_names(true),
        'last_changes' => $lastChanges,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = (string)$_POST['action'];
    try {
        $customerId = (int)($_POST['customer_id'] ?? 0);
        if ($action === 'save_route') {
            bakery_standing_route_save(
                $db,
                $customerId,
                (int)$_POST['driver_id'],
                (int)$_POST['day_of_week']
            );
            $result = ['success' => true];
        } elseif ($action === 'apply_suggested') {
            $dayRaw = $_POST['day_of_week'] ?? '';
            $onlyDay = $dayRaw === '' || $dayRaw === null ? null : (int)$dayRaw;
            $applied = bakery_standing_route_apply_suggestions($db, $customerId, $onlyDay);
            $result = ['success' => true, 'applied' => $applied];
        } else {
            throw new RuntimeException('Unknown standing route action.');
        }
        // By store re-renders just the saved row instead of reloading every store.
        if ((string)($_POST['render'] ?? '') === 'row') {
            $one = bakery_standing_route_store_analysis($db, $customerId);
            $result['row_html'] = $one['stores']
                ? bakery_sr_store_row_html($one['stores'][0], bakery_sr_row_context($one, bakery_standing_route_last_changes($db, $customerId)))
                : '';
        }
        echo json_encode($result);
        exit;
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// Load the rest of the includes for normal page load
$page_title = bakery_t('page.standing_routes');
require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/standing_routes.css'); ?>">
<?php

$view = (string)($_GET['view'] ?? 'stores');
if ($view !== 'board') {
    $view = 'stores';
}
$days = bakery_day_names(false);
$dayShort = bakery_day_names(true);
$filterDriverId = max(0, (int)($_GET['driver_id'] ?? 0));
$maxStops = max(1, (int)(bakery_route_load_settings($db)['max_stops'] ?? 15));
$appUse = bakery_driver_last_app_use($db);

$i18nKeys = [
    'saved', 'save_failed', 'shown_count', 'board_stops', 'board_stop_one', 'board_over', 'board_remove', 'board_remove_confirm',
    'board_pool_all', 'board_pool_day', 'board_moved', 'board_removed', 'board_not_moved', 'archived', 'no_driver',
];
$i18n = [];
foreach ($i18nKeys as $key) {
    $i18n[$key] = bakery_t('standing_routes.' . $key);
}
$i18n['stop_limit'] = bakery_t('route_load.stop_limit');
$i18n['days'] = $days;
$i18n['days_short'] = $dayShort;

/** @return array{text:string, stale:bool} */
$appUseLabel = static function (int $driverId) use ($appUse): array {
    $use = $appUse[$driverId] ?? ['label' => '', 'stale' => true];
    $label = trim((string)($use['label'] ?? ''));
    return [
        'text' => $label !== '' ? $label : bakery_t('standing_routes.load_app_never'),
        'stale' => !empty($use['stale']),
    ];
};
?>

<div class="container sr-page" id="sr-root"
     data-view="<?php echo bakery_sr_h($view); ?>"
     data-limit="<?php echo (int)$maxStops; ?>"
     data-i18n="<?php echo bakery_sr_h(json_encode($i18n, JSON_UNESCAPED_UNICODE)); ?>">
    <header class="sr-head">
        <h1><?php echo bakery_sr_h($page_title); ?></h1>
        <nav class="sr-tabs" aria-label="<?php echo bakery_sr_h($page_title); ?>">
            <a class="sr-tab<?php echo $view === 'stores' ? ' is-active' : ''; ?>" href="standing_routes.php?view=stores"<?php echo $view === 'stores' ? ' aria-current="page"' : ''; ?>><?php bakery_te('standing_routes.view_stores'); ?></a>
            <a class="sr-tab<?php echo $view === 'board' ? ' is-active' : ''; ?>" href="standing_routes.php?view=board"<?php echo $view === 'board' ? ' aria-current="page"' : ''; ?>><?php bakery_te('standing_routes.view_board'); ?></a>
        </nav>
    </header>
<?php
if ($view === 'stores'):
    $analysis = bakery_standing_route_store_analysis($db);
    $ctx = bakery_sr_row_context($analysis, bakery_standing_route_last_changes($db));

    // Standing stops per driver per day, the same count the route builder starts from.
    $load = [];
    $loadDrivers = [];
    foreach ($analysis['drivers'] as $driver) {
        $loadDrivers[(int)$driver['id']] = ['name' => (string)$driver['name'], 'archived' => false];
    }
    $cellCounts = ['add' => 0, 'change' => 0, 'ask' => 0, 'orders' => 0, 'fill' => 0, 'match' => 0];
    foreach ($analysis['stores'] as $store) {
        foreach ($store['days'] as $dow => $cell) {
            $sid = (int)($cell['standing_driver_id'] ?? 0);
            if ($sid > 0) {
                $load[$sid][$dow] = ($load[$sid][$dow] ?? 0) + 1;
                if (!isset($loadDrivers[$sid])) {
                    $loadDrivers[$sid] = ['name' => (string)($analysis['driver_names'][$sid] ?? ('#' . $sid)), 'archived' => true];
                }
            }
            if (isset($cellCounts[$cell['status']])) {
                $cellCounts[$cell['status']]++;
            }
        }
    }
    $needs = $cellCounts['add'] + $cellCounts['change'] + $cellCounts['ask'] + $cellCounts['orders'];
    $chips = [
        'needs' => ['add change ask orders', $needs],
        'add' => ['add', $cellCounts['add']],
        'change' => ['change', $cellCounts['change']],
        'ask' => ['ask', $cellCounts['ask']],
        'orders' => ['orders', $cellCounts['orders']],
        'fill' => ['fill', $cellCounts['fill']],
        'match' => ['match', $cellCounts['match']],
        'all' => ['', count($analysis['stores'])],
    ];
    $activeChip = $needs > 0 ? 'needs' : 'all';
    $activeStatuses = $activeChip === 'all' ? [] : explode(' ', $chips[$activeChip][0]);

    $byZone = [];
    foreach ($analysis['stores'] as $store) {
        $byZone[bakery_sr_zone_label((string)$store['zone'])][] = $store;
    }
    $shown = 0;
?>
    <p class="sr-lede"><?php bakery_te('standing_routes.lede_stores', ['from' => $analysis['bounds'][0], 'to' => $analysis['bounds'][1]]); ?></p>
    <details class="sr-how">
        <summary><?php bakery_te('standing_routes.how_title'); ?></summary>
        <ul>
            <li><?php bakery_te('standing_routes.how_usual'); ?></li>
            <li><?php
                echo bakery_sr_h(bakery_standing_route_plain(
                    'standing_routes.how_zone_data',
                    'When a store has little history, the zone suggests the active driver who made the most deliveries in that zone on that weekday in the last eight weeks, and only on days the store has deliveries or standing orders.',
                    [],
                    'Si una tienda tiene poco historial, la zona sugiere al repartidor activo que más entregas hizo en esa zona ese día de la semana en las últimas ocho semanas, y solo los días en que la tienda tiene entregas o pedidos recurrentes.'
                ));
            ?></li>
            <li><?php bakery_te('standing_routes.how_mission'); ?></li>
            <li><?php bakery_te('standing_routes.how_dated'); ?></li>
        </ul>
    </details>

    <section class="sr-card sr-load" aria-labelledby="sr-load-title">
        <h2 id="sr-load-title"><?php bakery_te('standing_routes.load_title'); ?></h2>
        <div class="sr-scroll">
            <table class="sr-load-table">
                <thead>
                    <tr>
                        <th scope="col"><?php bakery_te('standing_routes.load_driver'); ?></th>
                        <?php foreach ($dayShort as $label): ?>
                            <th scope="col"><?php echo bakery_sr_h($label); ?></th>
                        <?php endforeach; ?>
                        <th scope="col" class="sr-load-app"><?php bakery_te('standing_routes.load_app'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($loadDrivers as $did => $info):
                    $use = $appUseLabel((int)$did);
                    ?>
                    <tr data-driver-id="<?php echo (int)$did; ?>"<?php echo $info['archived'] ? ' class="is-archived"' : ''; ?>>
                        <th scope="row"><span class="sr-dot sr-d<?php echo bakery_sr_driver_slot((int)$did); ?>" aria-hidden="true"></span><?php
                            echo bakery_sr_h($info['archived'] ? bakery_t('standing_routes.archived', ['driver' => $info['name']]) : $info['name']); ?></th>
                        <?php foreach ($dayShort as $dow => $label):
                            $n = (int)($load[$did][$dow] ?? 0);
                            ?>
                            <td data-load="<?php echo (int)$did . '-' . (int)$dow; ?>"<?php echo $n > $maxStops ? ' class="is-over" title="' . bakery_sr_h(bakery_t('standing_routes.load_over', ['limit' => $maxStops])) . '"' : ''; ?>><?php echo $n > 0 ? $n : ''; ?></td>
                        <?php endforeach; ?>
                        <td class="sr-load-app<?php echo $use['stale'] ? ' is-stale' : ''; ?>"><?php echo $info['archived'] ? '' : bakery_sr_h($use['text']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="sr-fine"><?php bakery_te('standing_routes.load_note', ['limit' => $maxStops]); ?></p>
    </section>

    <div class="sr-filters">
        <label class="sr-field">
            <span><?php bakery_te('standing_routes.search'); ?></span>
            <input type="search" id="sr-store-search" autocomplete="off" placeholder="<?php echo bakery_sr_h(bakery_t('standing_routes.search_placeholder')); ?>">
        </label>
        <label class="sr-field">
            <span><?php bakery_te('standing_routes.filter_zone'); ?></span>
            <select id="sr-filter-zone">
                <option value=""><?php bakery_te('standing_routes.all_zones'); ?></option>
                <?php foreach (array_keys($byZone) as $zoneName): ?>
                    <option value="<?php echo bakery_sr_h($zoneName); ?>"><?php echo bakery_sr_h($zoneName); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="sr-chips" role="group" aria-label="<?php echo bakery_sr_h(bakery_t('standing_routes.chips_label')); ?>">
            <?php foreach ($chips as $chipKey => [$chipStatuses, $chipCount]): ?>
                <button type="button" class="sr-chip sr-chip-<?php echo bakery_sr_h($chipKey); ?><?php echo $chipKey === $activeChip ? ' is-active' : ''; ?>"
                        data-chip="<?php echo bakery_sr_h($chipKey); ?>" data-statuses="<?php echo bakery_sr_h($chipStatuses); ?>"
                        aria-pressed="<?php echo $chipKey === $activeChip ? 'true' : 'false'; ?>"
                        <?php echo $chipCount === 0 && !in_array($chipKey, ['needs', 'all'], true) ? 'hidden' : ''; ?>>
                    <?php bakery_te('standing_routes.chip_' . $chipKey); ?>
                    <span class="sr-chip-n" data-count-for="<?php echo bakery_sr_h($chipKey); ?>"><?php echo (int)$chipCount; ?></span>
                </button>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="sr-card sr-table-card">
        <div class="sr-scroll sr-table-scroll">
            <table class="sr-table" id="sr-stores" data-chip="<?php echo bakery_sr_h($activeChip); ?>">
                <thead>
                    <tr>
                        <th scope="col" class="sr-store-h"><?php bakery_te('standing_routes.col_store'); ?></th>
                        <?php foreach ($dayShort as $dow => $label): ?>
                            <th scope="col" data-day="<?php echo (int)$dow; ?>"><?php echo bakery_sr_h($label); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <?php foreach ($byZone as $zoneName => $zoneStores):
                    $zoneShown = 0;
                    $rowsHtml = '';
                    foreach ($zoneStores as $store) {
                        $row = bakery_sr_store_row_html($store, $ctx);
                        $hit = $activeStatuses === [];
                        foreach ($store['days'] as $cell) {
                            if (in_array($cell['status'], $activeStatuses, true)) {
                                $hit = true;
                                break;
                            }
                        }
                        if (!$hit) {
                            $row = preg_replace('/^<tr /', '<tr hidden ', $row, 1);
                        } else {
                            $zoneShown++;
                        }
                        $rowsHtml .= $row;
                    }
                    $shown += $zoneShown;
                    ?>
                    <tbody class="sr-zone" data-zone="<?php echo bakery_sr_h($zoneName); ?>"<?php echo $zoneShown === 0 ? ' hidden' : ''; ?>>
                        <tr class="sr-zone-row"><th colspan="8" scope="colgroup"><?php echo bakery_sr_h($zoneName); ?> <span class="sr-zone-n"><?php echo count($zoneStores); ?></span></th></tr>
                        <?php echo $rowsHtml; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>
        <p class="sr-empty" id="sr-empty"<?php echo $shown > 0 ? ' hidden' : ''; ?>><?php bakery_te('standing_routes.no_results'); ?></p>
    </div>
    <p class="sr-fine" id="sr-shown"><?php bakery_te('standing_routes.shown_count', ['n' => $shown, 'total' => count($analysis['stores'])]); ?></p>
<?php
else:
    // Driver board: every active driver, plus any archived driver who still has standing stops.
    $boardDrivers = [];
    foreach (bakery_get_drivers($db) as $driver) {
        $boardDrivers[(int)$driver['id']] = ['name' => (string)$driver['name'], 'archived' => false];
    }
    $allDriverNames = [];
    foreach (bakery_get_drivers($db, true) as $driver) {
        $allDriverNames[(int)$driver['id']] = (string)$driver['name'];
    }
    $origin = bakery_sfb_ops_origin_clause('c', $db);
    $customers = $db->query("
        SELECT c.id, c.name, COALESCE(c.zone, '') AS zone
        FROM customers c
        WHERE c.is_active = 1 $origin
        ORDER BY CASE WHEN c.zone IS NULL OR c.zone = '' THEN 'ZZZ' ELSE c.zone END, c.name
    ")->fetchAll(PDO::FETCH_ASSOC);
    $customerById = [];
    foreach ($customers as $customer) {
        $customerById[(int)$customer['id']] = $customer;
    }
    $lastChanges = bakery_standing_route_last_changes($db);
    $routeRows = $db->query("
        SELECT sr.driver_id, sr.customer_id, sr.day_of_week
        FROM standing_routes sr
        JOIN customers c ON c.id = sr.customer_id
        WHERE c.is_active = 1 $origin
    ")->fetchAll(PDO::FETCH_ASSOC);
    $cells = [];
    foreach ($routeRows as $route) {
        $did = (int)$route['driver_id'];
        $cid = (int)$route['customer_id'];
        $dow = bakery_normalize_standing_day((int)$route['day_of_week']);
        if (!isset($customerById[$cid])) {
            continue;
        }
        if (!isset($boardDrivers[$did])) {
            $boardDrivers[$did] = ['name' => (string)($allDriverNames[$did] ?? ('#' . $did)), 'archived' => true];
        }
        $cells[$did][$dow][] = $customerById[$cid];
    }
    if ($filterDriverId > 0 && isset($boardDrivers[$filterDriverId])) {
        $boardDrivers = [$filterDriverId => $boardDrivers[$filterDriverId]];
    }
    $orderDays = [];
    if (table_exists($db, 'standing_orders')) {
        $orderRows = $db->query("
            SELECT so.customer_id, so.day_of_week
            FROM standing_orders so
            JOIN customers c ON c.id = so.customer_id
            WHERE so.quantity > 0 AND c.is_active = 1 $origin
            GROUP BY so.customer_id, so.day_of_week
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orderRows as $row) {
            $orderDays[(int)$row['customer_id']][bakery_normalize_standing_day((int)$row['day_of_week'])] = true;
        }
    }
    $zones = [];
    foreach ($customers as $customer) {
        $zones[bakery_sr_zone_label((string)$customer['zone'])] = bakery_standing_zone_key((string)$customer['zone']);
    }
    $stopHtml = static function (array $customer, string $driverName, string $dayLabel, int $dow) use ($lastChanges): string {
        $name = (string)$customer['name'];
        $zoneLabel = bakery_sr_zone_label((string)$customer['zone']);
        $sortKey = bakery_sr_stop_sort_key($customer);
        $last = $lastChanges[(int)$customer['id']][$dow] ?? null;
        $lastLabel = is_array($last) ? (string)($last['label'] ?? '') : '';
        if ($lastLabel === '') {
            $lastLabel = bakery_standing_route_plain('standing_routes.last_none', 'No change recorded for this day yet.', [], 'Todavía no hay un cambio registrado para este día.');
        }
        return '<li class="srb-stop z-' . bakery_sr_h(bakery_standing_zone_key((string)$customer['zone'])) . '"'
            . ' draggable="true"'
            . ' data-customer-id="' . (int)$customer['id'] . '" data-name="' . bakery_sr_h($name) . '" data-zone="' . bakery_sr_h($zoneLabel)
            . '" data-zone-key="' . bakery_sr_h(bakery_standing_zone_key((string)$customer['zone'])) . '" data-sort="' . bakery_sr_h($sortKey) . '"'
            . ' data-last-change="' . bakery_sr_h($lastLabel) . '"'
            . (is_array($last) ? '' : ' data-last-empty="1"') . '>'
            . '<button type="button" class="srb-stop-name" title="' . bakery_sr_h($zoneLabel) . '">' . bakery_sr_h($name) . '</button>'
            . '<button type="button" class="srb-x" aria-label="' . bakery_sr_h(bakery_t('standing_routes.board_remove', ['store' => $name, 'driver' => $driverName, 'day' => $dayLabel])) . '">&times;</button>'
            . '</li>';
    };
?>
    <p class="sr-lede"><?php bakery_te('standing_routes.lede_board'); ?></p>
    <?php if ($filterDriverId > 0 && isset($boardDrivers[$filterDriverId])):
        $filterName = (string)$boardDrivers[$filterDriverId]['name'];
        $filterShown = bakery_standing_route_plain('standing_routes.filter_driver', 'Showing :driver only', ['driver' => $filterName], 'Mostrando solo a :driver');
        $filterClear = bakery_standing_route_plain('standing_routes.filter_driver_clear', 'Show every driver', [], 'Mostrar todos los repartidores');
        ?>
        <p class="sr-fine"><?php echo bakery_sr_h($filterShown); ?>
            · <a href="standing_routes.php?view=board"><?php echo bakery_sr_h($filterClear); ?></a></p>
    <?php endif; ?>

    <div class="srb-toolbar">
        <div class="srb-days" role="group" aria-label="<?php echo bakery_sr_h(bakery_t('standing_routes.board_days_label')); ?>">
            <button type="button" class="srb-day is-active" data-day="0" aria-pressed="true"><?php bakery_te('standing_routes.board_week'); ?></button>
            <?php foreach ($dayShort as $dow => $label): ?>
                <button type="button" class="srb-day" data-day="<?php echo (int)$dow; ?>" aria-pressed="false"><?php echo bakery_sr_h($label); ?></button>
            <?php endforeach; ?>
        </div>
        <label class="sr-field srb-find">
            <span><?php bakery_te('standing_routes.board_search'); ?></span>
            <input type="search" id="srb-search" autocomplete="off" placeholder="<?php echo bakery_sr_h(bakery_t('standing_routes.search_placeholder')); ?>">
        </label>
    </div>

    <div class="srb-zones" aria-label="<?php echo bakery_sr_h(bakery_t('standing_routes.board_zones')); ?>">
        <span class="srb-zones-label"><?php bakery_te('standing_routes.board_zones'); ?></span>
        <?php foreach ($zones as $zoneLabel => $zoneKey): ?>
            <span class="srb-zone z-<?php echo bakery_sr_h($zoneKey); ?>"><?php echo bakery_sr_h($zoneLabel); ?></span>
        <?php endforeach; ?>
    </div>

    <section class="sr-card srb-pool" id="srb-pool">
        <details id="srb-pool-details">
            <summary><span id="srb-pool-title"><?php bakery_te('standing_routes.board_pool_all', ['n' => count($customers)]); ?></span></summary>
            <p class="sr-fine srb-pool-help"><?php bakery_te('standing_routes.board_pool_help'); ?></p>
            <div class="srb-chips" id="srb-pool-chips">
                <?php foreach ($customers as $customer):
                    $cid = (int)$customer['id'];
                    $od = isset($orderDays[$cid]) ? implode(' ', array_keys($orderDays[$cid])) : '';
                    ?>
                    <button type="button" class="srb-chip z-<?php echo bakery_sr_h(bakery_standing_zone_key((string)$customer['zone'])); ?>" draggable="true"
                            data-customer-id="<?php echo $cid; ?>" data-name="<?php echo bakery_sr_h($customer['name']); ?>"
                            data-zone="<?php echo bakery_sr_h(bakery_sr_zone_label((string)$customer['zone'])); ?>"
                            data-zone-key="<?php echo bakery_sr_h(bakery_standing_zone_key((string)$customer['zone'])); ?>"
                            data-order-days=" <?php echo bakery_sr_h($od); ?> "
                            title="<?php echo bakery_sr_h(bakery_sr_zone_label((string)$customer['zone'])); ?>"><?php echo bakery_sr_h($customer['name']); ?></button>
                <?php endforeach; ?>
            </div>
            <p class="srb-pool-empty" id="srb-pool-empty" hidden><?php bakery_te('standing_routes.board_pool_empty'); ?></p>
        </details>
    </section>

    <div class="sr-card srb-card">
        <div class="sr-scroll">
            <table class="srb-table" id="srb-grid">
                <thead>
                    <tr>
                        <th scope="col" class="srb-corner"><?php bakery_te('standing_routes.load_driver'); ?></th>
                        <?php foreach ($dayShort as $dow => $label): ?>
                            <th scope="col" data-day="<?php echo (int)$dow; ?>"><?php echo bakery_sr_h($days[$dow]); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($boardDrivers as $did => $info):
                    $use = $appUseLabel((int)$did);
                    $label = $info['archived'] ? bakery_t('standing_routes.archived', ['driver' => $info['name']]) : $info['name'];
                    ?>
                    <tr class="srb-row<?php echo $info['archived'] ? ' is-archived' : ''; ?>" data-driver-id="<?php echo (int)$did; ?>" data-driver-name="<?php echo bakery_sr_h($info['name']); ?>">
                        <th scope="row" class="srb-driver">
                            <span class="sr-dot sr-d<?php echo bakery_sr_driver_slot((int)$did); ?>" aria-hidden="true"></span>
                            <span class="srb-driver-name"><?php echo bakery_sr_h($label); ?></span>
                            <?php if (!$info['archived']): ?>
                                <span class="srb-app<?php echo $use['stale'] ? ' is-stale' : ''; ?>"><?php echo bakery_sr_h(bakery_t('standing_routes.board_app', ['date' => $use['text']])); ?></span>
                            <?php else: ?>
                                <span class="srb-app is-stale"><?php bakery_te('standing_routes.archived_row'); ?></span>
                            <?php endif; ?>
                        </th>
                        <?php foreach ($dayShort as $dow => $short):
                            $list = $cells[$did][$dow] ?? [];
                            usort($list, static function ($a, $b) {
                                return strcmp(bakery_sr_stop_sort_key($a), bakery_sr_stop_sort_key($b));
                            });
                            $n = count($list);
                            ?>
                            <td class="srb-cell<?php echo $n > $maxStops ? ' is-over' : ''; ?>" data-driver-id="<?php echo (int)$did; ?>" data-day="<?php echo (int)$dow; ?>"<?php echo $info['archived'] ? ' data-archived="1"' : ''; ?>>
                                <button type="button" class="srb-last" data-day="<?php echo (int)$dow; ?>"><?php
                                    echo bakery_sr_h(bakery_standing_route_plain('standing_routes.last_change', 'Last change', [], 'Último cambio'));
                                ?></button>
                                <div class="sr-last-text" hidden></div>
                                <div class="srb-count" data-n="<?php echo $n; ?>"><?php
                                    echo $n > 0 ? bakery_sr_h(bakery_t($n === 1 ? 'standing_routes.board_stop_one' : 'standing_routes.board_stops', ['n' => $n])) : '';
                                    if ($n > $maxStops) {
                                        echo ' <span class="srb-over">' . bakery_sr_h(bakery_t('standing_routes.board_over', ['limit' => $maxStops])) . '</span>';
                                    }
                                ?></div>
                                <ul class="srb-stops">
                                    <?php foreach ($list as $customer) {
                                        echo $stopHtml($customer, $info['name'], $days[$dow], (int)$dow);
                                    } ?>
                                </ul>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <dialog class="srb-dialog" id="srb-dialog" aria-labelledby="srb-dialog-title">
        <form method="dialog">
            <header class="srb-dialog-head">
                <h2 id="srb-dialog-title"></h2>
                <a id="srb-dialog-record" href="#"><?php bakery_te('standing_routes.board_record'); ?></a>
            </header>
            <p class="sr-fine"><?php bakery_te('standing_routes.board_week_help'); ?></p>
            <table class="srb-week">
                <tbody>
                <?php foreach ($days as $dow => $dayName): ?>
                    <tr data-day="<?php echo (int)$dow; ?>">
                        <th scope="row">
                            <label for="srb-week-<?php echo (int)$dow; ?>"><?php echo bakery_sr_h($dayName); ?></label>
                            <small class="srb-week-orders" hidden><?php bakery_te('standing_routes.orders_link'); ?></small>
                        </th>
                        <td>
                            <select class="sr-pill sr-d0" id="srb-week-<?php echo (int)$dow; ?>" data-day="<?php echo (int)$dow; ?>">
                                <option value="0"><?php bakery_te('standing_routes.no_driver'); ?></option>
                                <?php foreach ($boardDrivers as $did => $info):
                                    if ($info['archived']) {
                                        continue;
                                    } ?>
                                    <option value="<?php echo (int)$did; ?>"><?php echo bakery_sr_h($info['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td class="srb-week-state" aria-live="polite"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <footer class="srb-dialog-foot">
                <button type="submit" value="close" class="sr-btn sr-btn-go"><?php bakery_te('standing_routes.board_done'); ?></button>
            </footer>
        </form>
    </dialog>
<?php endif; ?>
    <div class="sr-toast" id="sr-toast" role="status" aria-live="polite" hidden></div>
</div>

<?php echo bakery_ui_script_tag(); ?>
<script src="<?php echo bakery_asset_href('includes/standing_routes.js'); ?>" defer></script>
<script>
(function () {
    function showLast(host, text) {
        if (!host) return;
        var box = host.querySelector('.sr-last-text');
        if (!box) {
            box = document.createElement('div');
            box.className = 'sr-last-text';
            host.appendChild(box);
        }
        box.hidden = false;
        box.textContent = text || '';
    }
    document.addEventListener('click', function (event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        var lastBtn = target.closest('.sr-last');
        if (lastBtn) {
            event.preventDefault();
            showLast(lastBtn.closest('.sr-cell'), lastBtn.getAttribute('data-last-change') || '');
            return;
        }
        var boardBtn = target.closest('.srb-last');
        if (boardBtn) {
            event.preventDefault();
            var cell = boardBtn.closest('.srb-cell');
            var labels = [];
            var none = '';
            if (cell) {
                cell.querySelectorAll('.srb-stop[data-last-change]').forEach(function (stop) {
                    var change = stop.getAttribute('data-last-change') || '';
                    if (!none) none = change;
                    if (change && stop.getAttribute('data-last-empty') !== '1') {
                        labels.push((stop.getAttribute('data-name') || '') + ': ' + change);
                    }
                });
            }
            showLast(cell, labels.length ? labels.join(' · ') : (none || ''));
        }
    });
}());
</script>

<?php require_once 'includes/footer.php'; ?>
