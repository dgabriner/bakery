<?php
/**
 * Integrated Materials / Ingredient Planner.
 *
 * Bake list → formula grams per piece → ingredient needs → reported stock → purchase hints.
 * Estimates only. Does not write stock or create purchase orders.
 */
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/product_inventory.php';
require_once 'includes/ingredient_requirements.php';
require_once 'includes/ingredient_purchase_notes.php';
require_once 'includes/operational_exceptions.php';
require_once 'includes/ui.php';

$page_title = bakery_t('page.ingredient_requirements');

function bakery_ingredient_planner_h(string $key, string $fallback, array $params = []): string
{
    return bakery_ui_h(bakery_ingredient_planner_text($key, $fallback, $params));
}

$selectedDate = bakery_ingredient_requirements_resolve_date(
    isset($_GET['date']) ? (string)$_GET['date'] : (isset($_POST['date']) ? (string)$_POST['date'] : null)
);
$selectedSource = bakery_ingredient_requirements_resolve_source(
    isset($_GET['source']) ? (string)$_GET['source'] : (isset($_POST['source']) ? (string)$_POST['source'] : null)
);
$sources = bakery_ingredient_requirements_sources();
$exportCsv = isset($_GET['export']) && (string)$_GET['export'] === 'csv';
$attentionExceptions = (string)($_GET['attention'] ?? '') === 'exceptions';
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$attentionLabel = $attentionExceptions
    ? bakery_ingredient_planner_text('ingredient_planner.showing_exceptions', 'Showing configuration exceptions')
    : '';
$plannerNotice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'save_purchase_note') {
    if (function_exists('bakery_require_csrf')) {
        bakery_require_csrf();
    }
    bakery_require_role(['administrator', 'manager', 'baker']);
    try {
        bakery_ingredient_purchase_note_upsert(
            $db,
            (int)($_POST['ingredient_id'] ?? 0),
            $selectedDate,
            [
                'ordered' => !empty($_POST['ordered']),
                'received' => !empty($_POST['received']),
                'note' => (string)($_POST['note'] ?? ''),
            ],
            (int)(bakery_current_user()['id'] ?? 0)
        );
        $plannerNotice = bakery_ingredient_planner_text('ingredient_planner.note_saved', 'Purchase note saved.');
    } catch (Throwable $e) {
        $plannerNotice = function_exists('bakery_error_message_for_user')
            ? bakery_error_message_for_user($e)
            : bakery_ingredient_planner_text('ingredient_planner.note_failed', 'Could not save purchase note.');
    }
}

$plan = bakery_ingredient_requirements_build($db, $selectedDate, $selectedSource);

$sourceLabel = bakery_ingredient_planner_text(
    'ingredient_planner.source_' . $selectedSource,
    (string)($sources[$selectedSource]['label'] ?? $plan['source_label'])
);
$sourceDetailKey = 'ingredient_planner.source_' . $selectedSource . '_detail';
$sourceDetailTranslated = bakery_t($sourceDetailKey);
$sourceDetail = $sourceDetailTranslated !== $sourceDetailKey
    ? $sourceDetailTranslated
    : (string)$plan['source_detail'];

if ($exportCsv && $plan['error'] === null) {
    $filename = 'ingredient-planner-' . $selectedDate . '-' . $selectedSource . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, [
        bakery_ingredient_planner_text('ingredient_planner.csv_ingredient', 'Ingredient'),
        bakery_ingredient_planner_text('ingredient_planner.csv_required_g', 'Required (g)'),
        bakery_ingredient_planner_text('ingredient_planner.csv_required_kg', 'Required (kg)'),
        bakery_ingredient_planner_text('ingredient_planner.csv_demand_g', 'Demand (g)'),
        bakery_ingredient_planner_text('ingredient_planner.csv_on_hand', 'On Hand'),
        bakery_ingredient_planner_text('ingredient_planner.csv_shortage', 'Shortage'),
        bakery_ingredient_planner_text('ingredient_planner.csv_suggested', 'Suggested purchase'),
        bakery_ingredient_planner_text('ingredient_planner.csv_source', 'Quantity source'),
        bakery_ingredient_planner_text('ingredient_planner.csv_date', 'Planning date'),
    ]);
    foreach ($plan['ingredients'] as $row) {
        fputcsv($out, [
            $row['ingredient_name'],
            number_format((float)$row['required_grams'], 3, '.', ''),
            number_format((float)$row['required_grams'] / 1000, 6, '.', ''),
            $row['demand_grams'] !== null ? number_format((float)$row['demand_grams'], 3, '.', '') : '',
            $row['on_hand_display'] ?? '',
            $row['shortage_display'] ?? '',
            $row['suggested_purchase'] ?? '',
            $sourceLabel,
            $selectedDate,
        ]);
    }
    fclose($out);
    exit;
}

require_once 'includes/header.php';
require_once 'includes/nav.php';

$locale = function_exists('bakery_locale') ? bakery_locale() : 'en';
$dateLabel = $selectedDate;
if (class_exists('IntlDateFormatter')) {
    $fmt = new IntlDateFormatter(
        $locale === 'es' ? 'es_MX' : 'en_US',
        IntlDateFormatter::FULL,
        IntlDateFormatter::NONE
    );
    $formatted = $fmt->format(strtotime($selectedDate . ' 12:00:00'));
    if (is_string($formatted) && $formatted !== '') {
        $dateLabel = $formatted;
    }
}
$queryBase = [
    'date' => $selectedDate,
    'source' => $selectedSource,
];
$horizon = is_array($plan['horizon'] ?? null) ? $plan['horizon'] : ['dates' => [], 'ingredients' => []];
?>

<div class="ipl-page">
    <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
    <?php if ($plannerNotice !== ''): ?>
        <div class="ipl-notice ipl-notice--info" role="status"><?php echo bakery_ui_h($plannerNotice); ?></div>
    <?php endif; ?>
    <header class="ipl-header">
        <div>
            <p class="ipl-eyebrow"><?php echo bakery_ingredient_planner_h('ingredient_planner.eyebrow', 'Production · materials planning'); ?></p>
            <h1><?php echo bakery_ui_h(bakery_t('page.ingredient_requirements')); ?></h1>
            <p class="ipl-lead">
                <?php echo bakery_ingredient_planner_h('ingredient_planner.lead', 'See what the bake list will use, what is reported on hand, and which ingredients may run short. Numbers are estimates. Nothing here changes stock.'); ?>
            </p>
        </div>
        <div class="ipl-actions no-print">
            <a class="btn btn-outline" href="production_center.php?date=<?php echo urlencode($selectedDate); ?>"><?php echo bakery_ingredient_planner_h('ingredient_planner.link_production_center', 'Production Center'); ?></a>
            <a class="btn btn-outline" href="production.php?date=<?php echo urlencode($selectedDate); ?>"><?php echo bakery_ingredient_planner_h('ingredient_planner.link_daily_production', 'Daily Production'); ?></a>
            <a class="btn btn-outline" href="ingredients.php"><?php echo bakery_ingredient_planner_h('ingredient_planner.link_ingredients', 'Ingredients'); ?></a>
            <?php if ($plan['error'] === null && !empty($plan['ingredients'])): ?>
                <a class="btn btn-primary" href="?<?php echo bakery_ui_h(http_build_query(array_merge($queryBase, ['export' => 'csv']))); ?>"><?php echo bakery_ingredient_planner_h('ingredient_planner.export_csv', 'Export CSV'); ?></a>
            <?php endif; ?>
            <button type="button" class="btn btn-outline" onclick="window.print()"><?php echo bakery_ingredient_planner_h('ingredient_planner.print', 'Print'); ?></button>
        </div>
    </header>

    <form class="ipl-controls no-print" method="get" action="ingredient_requirements.php">
        <label>
            <span><?php echo bakery_ingredient_planner_h('ingredient_planner.date_label', 'Bake / delivery date'); ?></span>
            <input type="date" name="date" value="<?php echo bakery_ui_h($selectedDate); ?>" required>
        </label>
        <fieldset class="ipl-source-fieldset">
            <legend><?php echo bakery_ingredient_planner_h('ingredient_planner.source_legend', 'Quantity source'); ?></legend>
            <?php foreach ($sources as $key => $meta): ?>
                <label class="ipl-source-option">
                    <input type="radio" name="source" value="<?php echo bakery_ui_h($key); ?>"
                        <?php echo $selectedSource === $key ? 'checked' : ''; ?>>
                    <span>
                        <strong><?php echo bakery_ingredient_planner_h('ingredient_planner.source_' . $key, (string)$meta['label']); ?></strong>
                        <small><?php echo bakery_ingredient_planner_h('ingredient_planner.source_' . $key . '_detail', (string)$meta['description']); ?></small>
                    </span>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <button type="submit" class="btn btn-primary"><?php echo bakery_ingredient_planner_h('ingredient_planner.calculate', 'Calculate'); ?></button>
    </form>

    <section class="ipl-context" aria-label="<?php echo bakery_ingredient_planner_h('ingredient_planner.context', 'Planning context'); ?>">
        <div>
            <span><?php echo bakery_ingredient_planner_h('ingredient_planner.date_label_short', 'Date'); ?></span>
            <strong><?php echo bakery_ui_h($dateLabel); ?></strong>
        </div>
        <div>
            <span><?php echo bakery_ingredient_planner_h('ingredient_planner.source_legend', 'Quantity source'); ?></span>
            <strong class="ipl-source-badge ipl-source-badge--<?php echo bakery_ui_h($selectedSource); ?>">
                <?php echo bakery_ui_h($sourceLabel); ?>
            </strong>
            <small><?php echo bakery_ui_h($sourceDetail); ?></small>
        </div>
        <div>
            <span><?php echo bakery_ingredient_planner_h('ingredient_planner.demand_mode', 'Demand mode'); ?></span>
            <strong><?php echo bakery_ui_h((string)($plan['demand_mode_label'] ?? bakery_ingredient_requirements_demand_mode_label((string)$plan['demand_mode']))); ?></strong>
            <small><?php echo bakery_ingredient_planner_h('ingredient_planner.demand_mode_note', 'This is how orders were read for the date. The quantity source above is what the grams follow.'); ?></small>
        </div>
        <?php if (($selectedSource === 'plan' || $selectedSource === 'bake') && empty($plan['error'])): ?>
        <div>
            <span><?php echo bakery_ingredient_planner_h('ingredient_planner.vs_demand', 'Bake vs demand'); ?></span>
            <strong>
                <?php
                $delta = (int)$plan['comparison']['delta_units'];
                echo ($delta > 0 ? '+' : '') . number_format($delta) . ' ' . bakery_ingredient_planner_h('ingredient_planner.units', 'units');
                ?>
            </strong>
            <small>
                <?php echo bakery_ingredient_planner_h('ingredient_planner.bake_units', 'Bake'); ?>
                <?php echo number_format((int)$plan['comparison']['plan_units']); ?> ·
                <?php echo bakery_ingredient_planner_h('ingredient_planner.demand_units', 'Demand'); ?>
                <?php echo number_format((int)$plan['comparison']['demand_units']); ?>
            </small>
        </div>
        <?php endif; ?>
        <div>
            <span><?php echo bakery_ingredient_planner_h('ingredient_planner.stock', 'Ingredient stock'); ?></span>
            <strong><?php echo $plan['on_hand_trustworthy']
                ? bakery_ingredient_planner_h('ingredient_planner.stock_some', 'Comparable for some rows')
                : bakery_ingredient_planner_h('ingredient_planner.stock_limited', 'Limited comparison'); ?></strong>
            <small><?php echo bakery_ui_h((string)$plan['on_hand_note']); ?></small>
        </div>
    </section>

    <?php if ($plan['error'] !== null): ?>
        <div class="ipl-notice ipl-notice--error" role="alert">
            <?php echo bakery_ui_h($plan['error']); ?>
        </div>
    <?php else: ?>

        <?php foreach ($plan['notes'] as $note): ?>
            <div class="ipl-notice ipl-notice--info"><?php echo bakery_ui_h($note); ?></div>
        <?php endforeach; ?>

        <section class="ipl-summary-metrics" aria-label="<?php echo bakery_ingredient_planner_h('ingredient_planner.totals', 'Totals'); ?>">
            <div>
                <span><?php echo bakery_ingredient_planner_h('ingredient_planner.products', 'Products'); ?></span>
                <strong><?php echo number_format((int)$plan['totals']['products']); ?></strong>
            </div>
            <div>
                <span><?php echo bakery_ingredient_planner_h('ingredient_planner.finished_units', 'Finished units'); ?></span>
                <strong><?php echo number_format((int)$plan['totals']['units']); ?></strong>
            </div>
            <div>
                <span><?php echo bakery_ingredient_planner_h('ingredient_planner.total_dough', 'Total dough'); ?></span>
                <strong><?php echo bakery_ui_h(bakery_ingredient_requirements_format_grams((float)$plan['totals']['dough_grams'])); ?></strong>
            </div>
            <div>
                <span><?php echo bakery_ingredient_planner_h('ingredient_planner.ingredients', 'Ingredients'); ?></span>
                <strong><?php echo number_format((int)$plan['totals']['ingredients']); ?></strong>
            </div>
            <div class="<?php echo (int)$plan['totals']['exceptions'] > 0 ? 'needs-attention' : ''; ?>">
                <span><?php echo bakery_ingredient_planner_h('ingredient_planner.config_errors', 'Config errors'); ?></span>
                <strong><?php echo number_format((int)$plan['totals']['exceptions']); ?></strong>
            </div>
        </section>

        <section class="ipl-section" id="horizon">
            <header class="ipl-section__header">
                <h2><?php echo bakery_ingredient_planner_h('ingredient_planner.horizon_title', 'Next 7 bake days'); ?></h2>
                <p><?php echo bakery_ingredient_planner_h('ingredient_planner.horizon_lead', 'Estimate only. Needed amounts follow the bake list. On hand is the reported quantity. Remaining after each day does not count a delivery that has not been recorded.'); ?></p>
            </header>
            <?php if (empty($horizon['ingredients'])): ?>
                <p class="ipl-empty"><?php echo bakery_ingredient_planner_h('ingredient_planner.horizon_empty', 'No bake-list ingredients in the next 7 days. Check Daily Production for these dates.'); ?></p>
            <?php else: ?>
                <div class="ipl-table-wrap ipl-table-wrap--sticky">
                    <table class="ipl-table ipl-table--horizon">
                        <thead>
                            <tr>
                                <th class="ipl-sticky"><?php echo bakery_ingredient_planner_h('ingredient_planner.ingredient', 'Ingredient'); ?></th>
                                <th><?php echo bakery_ingredient_planner_h('ingredient_planner.on_hand', 'On hand'); ?></th>
                                <?php foreach ($horizon['dates'] as $horizonDate): ?>
                                    <?php
                                    $horizonTs = strtotime($horizonDate);
                                    $horizonDow = (int)date('N', $horizonTs);
                                    $horizonDayNames = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
                                    $horizonDayLabel = (string)($horizonDayNames[$horizonDow] ?? date('D', $horizonTs));
                                    ?>
                                    <th><?php echo bakery_ui_h($horizonDayLabel . ' ' . date('j', $horizonTs)); ?></th>
                                <?php endforeach; ?>
                                <th><?php echo bakery_ingredient_planner_h('ingredient_planner.run_out', 'Run-out day'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($horizon['ingredients'] as $hRow): ?>
                            <tr>
                                <td class="ipl-sticky">
                                    <strong><?php echo bakery_ui_h($hRow['ingredient_name']); ?></strong>
                                    <?php if (!empty($hRow['cant_compare'])): ?>
                                        <small class="ipl-unit-warn"><?php echo bakery_ingredient_planner_h('ingredient_planner.cant_compare', 'Can\'t compare'); ?></small>
                                    <?php elseif (!empty($hRow['missing_on_hand'])): ?>
                                        <small class="ipl-muted"><?php echo bakery_ingredient_planner_h('ingredient_planner.no_on_hand', 'No reported on-hand quantity'); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($hRow['on_hand_display'])): ?>
                                        <?php echo bakery_ui_h($hRow['on_hand_display']); ?>
                                    <?php else: ?>
                                        <span class="ipl-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <?php foreach ($horizon['dates'] as $horizonDate): ?>
                                    <?php $cell = $hRow['by_date'][$horizonDate] ?? null; ?>
                                    <td>
                                        <?php if (is_array($cell)): ?>
                                            <strong><?php echo bakery_ui_h((string)$cell['needed_display']); ?></strong>
                                            <?php if ($cell['remaining_display'] !== null): ?>
                                                <small><?php echo bakery_ingredient_planner_h('ingredient_planner.after_day', 'After'); ?>
                                                    <?php echo bakery_ui_h((string)$cell['remaining_display']); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="ipl-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                                <td>
                                    <?php if (!empty($hRow['cant_compare'])): ?>
                                        <span class="ipl-muted"><?php echo bakery_ingredient_planner_h('ingredient_planner.cant_compare', 'Can\'t compare'); ?></span>
                                    <?php elseif (!empty($hRow['missing_on_hand'])): ?>
                                        <span class="ipl-muted"><?php echo bakery_ingredient_planner_h('ingredient_planner.no_on_hand', 'No reported on-hand quantity'); ?></span>
                                    <?php elseif (!empty($hRow['run_out_date'])): ?>
                                        <?php
                                        $runOutTs = strtotime((string)$hRow['run_out_date']);
                                        $runOutDow = (int)date('N', $runOutTs);
                                        $runOutDayNames = function_exists('bakery_day_names') ? bakery_day_names(true) : [];
                                        $runOutLabel = (string)($runOutDayNames[$runOutDow] ?? date('D', $runOutTs)) . ' ' . date('j', $runOutTs);
                                        ?>
                                        <span class="ipl-short"><?php echo bakery_ui_h($runOutLabel); ?></span>
                                        <small><?php echo bakery_ingredient_planner_h('ingredient_planner.estimate', 'Estimate'); ?></small>
                                    <?php else: ?>
                                        <span class="ipl-ok"><?php echo bakery_ingredient_planner_h('ingredient_planner.covers_horizon', 'Covers these 7 days'); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if (!empty($plan['production_rows'])): ?>
        <section class="ipl-section" id="production">
            <header class="ipl-section__header">
                <h2><?php echo bakery_ingredient_planner_h('ingredient_planner.batches_title', 'Bake quantities and batches'); ?></h2>
                <p><?php echo bakery_ingredient_planner_h('ingredient_planner.batches_lead', 'Pieces from the selected source, turned into dough grams with the formula piece weight. Whole batches are rounded up for reference only.'); ?></p>
            </header>
            <div class="ipl-table-wrap ipl-table-wrap--sticky">
                <table class="ipl-table">
                    <thead>
                        <tr>
                            <th class="ipl-sticky"><?php echo bakery_ingredient_planner_h('ingredient_planner.product', 'Product'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.planned', 'Bake'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.demand', 'Demand'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.delta', 'Bake − demand'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.weight', 'Weight'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.dough', 'Dough'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.yield', 'Reference yield'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.batches', 'Theoretical batches'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.whole_batches', 'Suggested whole'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.status', 'Status'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($plan['production_rows'] as $row): ?>
                        <?php
                        $batches = $row['batches'] ?? [];
                        $fixHref = null;
                        if (!$row['explodable']) {
                            if (empty($row['dough_type_id'])) {
                                $fixHref = 'dough_types.php';
                            } elseif (empty($row['weight_grams'])) {
                                $fixHref = 'dough_types.php';
                            } else {
                                $fixHref = 'formulas.php?dough_type=' . (int)$row['dough_type_id'];
                            }
                        }
                        ?>
                        <tr class="<?php echo $row['explodable'] ? '' : 'ipl-row-error'; ?>">
                            <td class="ipl-sticky">
                                <strong><?php echo bakery_ui_h($row['product_name']); ?></strong>
                                <?php if (!empty($row['dough_type_name'])): ?>
                                    <small><?php echo bakery_ui_h($row['dough_type_name']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><strong><?php echo number_format((int)$row['planned_quantity']); ?></strong></td>
                            <td><?php echo number_format((int)$row['demand_quantity']); ?></td>
                            <td class="<?php echo (int)$row['plan_vs_demand_delta'] !== 0 ? 'ipl-delta' : ''; ?>">
                                <?php
                                $d = (int)$row['plan_vs_demand_delta'];
                                echo ($d > 0 ? '+' : '') . number_format($d);
                                ?>
                            </td>
                            <td><?php echo $row['weight_grams'] ? number_format((int)$row['weight_grams']) . ' g' : '-'; ?></td>
                            <td><?php echo $row['dough_grams'] !== null ? bakery_ui_h(bakery_ingredient_requirements_format_grams((float)$row['dough_grams'])) : '-'; ?></td>
                            <td>
                                <?php if (!empty($batches['batch_reference_configured']) && !empty($batches['reference_yield_units'])): ?>
                                    <?php echo rtrim(rtrim(number_format((float)$batches['reference_yield_units'], 2), '0'), '.'); ?>
                                    <?php echo bakery_ingredient_planner_h('ingredient_planner.units_per_batch', 'units/batch'); ?>
                                <?php else: ?>
                                    <span class="ipl-muted"><?php echo bakery_ingredient_planner_h('ingredient_planner.not_configured', 'Not configured'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($batches['theoretical_product_batches'])): ?>
                                    <?php echo rtrim(rtrim(number_format((float)$batches['theoretical_product_batches'], 3), '0'), '.'); ?>
                                <?php elseif ($row['dough_grams'] !== null): ?>
                                    <span class="ipl-muted"><?php echo bakery_ui_h(bakery_ingredient_requirements_format_grams((float)$row['dough_grams'])); ?></span>
                                <?php else: ?>-<?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($batches['suggested_whole_product_batches'])): ?>
                                    <?php echo number_format((int)$batches['suggested_whole_product_batches']); ?>
                                <?php else: ?>-<?php endif; ?>
                            </td>
                            <td>
                                <?php if ($row['explodable']): ?>
                                    <span class="ipl-ok"><?php echo bakery_ingredient_planner_h('ingredient_planner.ok', 'OK'); ?></span>
                                <?php elseif ($fixHref): ?>
                                    <a href="<?php echo bakery_ui_h($fixHref); ?>"><?php echo bakery_ingredient_planner_h('ingredient_planner.fix_config', 'Fix config'); ?></a>
                                <?php else: ?>
                                    <span class="ipl-warn"><?php echo bakery_ingredient_planner_h('ingredient_planner.error', 'Error'); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <section class="ipl-section" id="summary">
            <header class="ipl-section__header">
                <h2><?php echo bakery_ingredient_planner_h('ingredient_planner.requirements_title', 'Ingredient requirements'); ?></h2>
                <p><?php echo bakery_ingredient_planner_h('ingredient_planner.requirements_lead', 'Required totals from the selected quantity source. Shortage shows only when on hand can be compared to grams.'); ?></p>
            </header>
            <?php if (empty($plan['ingredients'])): ?>
                <p class="ipl-empty"><?php echo bakery_ingredient_planner_h('ingredient_planner.requirements_empty', 'No ingredient requirements for this date and source. Check configuration exceptions or choose another quantity source.'); ?></p>
            <?php else: ?>
                <div class="ipl-table-wrap ipl-table-wrap--sticky">
                    <table class="ipl-table">
                        <thead>
                            <tr>
                                <th class="ipl-sticky"><?php echo bakery_ingredient_planner_h('ingredient_planner.ingredient', 'Ingredient'); ?></th>
                                <th><?php echo bakery_ingredient_planner_h('ingredient_planner.required', 'Required'); ?></th>
                                <?php if ($selectedSource !== 'demand'): ?><th><?php echo bakery_ingredient_planner_h('ingredient_planner.demand', 'Demand'); ?></th><?php endif; ?>
                                <th><?php echo bakery_ingredient_planner_h('ingredient_planner.on_hand_reported', 'Reported on hand'); ?></th>
                                <th><?php echo bakery_ingredient_planner_h('ingredient_planner.shortage', 'Shortage / surplus'); ?></th>
                                <th><?php echo bakery_ingredient_planner_h('ingredient_planner.suggested', 'Suggested purchase'); ?></th>
                                <th><?php echo bakery_ingredient_planner_h('ingredient_planner.ordered_received', 'Ordered / received'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($plan['ingredients'] as $row): ?>
                            <tr>
                                <td class="ipl-sticky">
                                    <strong><?php echo bakery_ui_h($row['ingredient_name']); ?></strong>
                                    <a class="ipl-drill no-print" href="#contrib-<?php echo (int)$row['ingredient_id']; ?>"><?php echo bakery_ingredient_planner_h('ingredient_planner.sources', 'Sources'); ?></a>
                                    <?php if (!empty($row['stock_note']) && empty($row['stock_trustworthy'])): ?>
                                        <small class="ipl-unit-warn"><?php echo bakery_ui_h($row['stock_note']); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?php echo bakery_ui_h(bakery_ingredient_format_grams_in_catalogue_unit((float)$row['required_grams'], $row['catalogue_unit'] ?? null, $row['ingredient_name'] ?? null)); ?></strong>
                                    <small><?php echo number_format((float)$row['required_grams'], 1); ?> g</small>
                                </td>
                                <?php if ($selectedSource !== 'demand'): ?>
                                <td>
                                    <?php if ($row['demand_grams'] !== null): ?>
                                        <?php echo number_format((float)$row['demand_grams'], 1); ?> g
                                        <?php if ($row['plan_vs_demand_grams'] !== null && abs((float)$row['plan_vs_demand_grams']) >= 0.1): ?>
                                            <small class="ipl-delta"><?php echo ((float)$row['plan_vs_demand_grams'] > 0 ? '+' : '') . number_format((float)$row['plan_vs_demand_grams'], 1); ?>
                                                <?php echo bakery_ingredient_planner_h('ingredient_planner.vs_demand_short', 'vs demand'); ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="ipl-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                                <td>
                                    <?php if ($row['on_hand_display'] !== null): ?>
                                        <?php echo bakery_ui_h($row['on_hand_display']); ?>
                                    <?php else: ?>
                                        <span class="ipl-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['stock_trustworthy'])): ?>
                                        <?php if ((float)$row['shortage_grams'] > 0): ?>
                                            <span class="ipl-short">−<?php echo bakery_ui_h($row['shortage_display'] ?? bakery_ingredient_requirements_format_grams((float)$row['shortage_grams'])); ?></span>
                                        <?php elseif ((float)$row['surplus_grams'] > 0): ?>
                                            <span class="ipl-surplus">+<?php echo bakery_ui_h(bakery_ingredient_requirements_format_grams((float)$row['surplus_grams'])); ?></span>
                                        <?php else: ?>
                                            <span class="ipl-ok"><?php echo bakery_ingredient_planner_h('ingredient_planner.covered', 'Covered'); ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="ipl-muted"><?php echo empty($row['stock_unit_comparable'])
                                            ? bakery_ingredient_planner_h('ingredient_planner.cant_compare', 'Can\'t compare')
                                            : '-'; ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['suggested_purchase'])): ?>
                                        <?php echo bakery_ui_h($row['suggested_purchase']); ?>
                                        <?php if ($plan['purchasing_ready']): ?>
                                            <small><a href="ingredients.php"><?php echo bakery_ingredient_planner_h('ingredient_planner.update_ingredients', 'Update in Ingredients'); ?></a></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="ipl-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="ipl-purchase-note no-print">
                                    <?php
                                      $pn = is_array($row['purchase_note'] ?? null) ? $row['purchase_note'] : [];
                                      $pnOrdered = !empty($pn['ordered']);
                                      $pnReceived = !empty($pn['received']);
                                      $pnNote = (string)($pn['note'] ?? '');
                                      $pnWho = trim((string)($pn['updated_by_name'] ?? ''));
                                      $pnWhen = (string)($pn['updated_at'] ?? '');
                                    ?>
                                    <form method="post" class="ipl-note-form">
                                        <?php echo bakery_csrf_field(); ?>
                                        <input type="hidden" name="action" value="save_purchase_note">
                                        <input type="hidden" name="date" value="<?php echo bakery_ui_h($selectedDate); ?>">
                                        <input type="hidden" name="source" value="<?php echo bakery_ui_h($selectedSource); ?>">
                                        <input type="hidden" name="ingredient_id" value="<?php echo (int)$row['ingredient_id']; ?>">
                                        <label><input type="checkbox" name="ordered" value="1" <?php echo $pnOrdered ? 'checked' : ''; ?>> <?php echo bakery_ui_h(bakery_t('ingredient_planner.ordered')); ?></label>
                                        <label><input type="checkbox" name="received" value="1" <?php echo $pnReceived ? 'checked' : ''; ?>> <?php echo bakery_ui_h(bakery_t('ingredient_planner.received')); ?></label>
                                        <input type="text" name="note" maxlength="500" value="<?php echo bakery_ui_h($pnNote); ?>" placeholder="<?php echo bakery_ui_h(bakery_t('ingredient_planner.note_ph')); ?>">
                                        <button type="submit" class="btn btn-outline btn-sm"><?php echo bakery_ui_h(bakery_t('common.save')); ?></button>
                                    </form>
                                    <?php if ($pnWho !== '' || $pnWhen !== ''): ?>
                                        <small class="ipl-muted"><?php echo bakery_ui_h(trim($pnWho . ($pnWhen !== '' ? ' · ' . $pnWhen : ''))); ?></small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if (!empty($plan['purchase_suggestions'])): ?>
        <section class="ipl-section" id="purchase">
            <header class="ipl-section__header">
                <h2><?php echo bakery_ingredient_planner_h('ingredient_planner.purchase_title', 'Suggested purchase need'); ?></h2>
                <p><?php echo bakery_ingredient_planner_h('ingredient_planner.purchase_lead', 'Recommendations only. Nothing is ordered automatically. Update ingredient counts in Ingredients after purchasing.'); ?></p>
            </header>
            <div class="ipl-table-wrap ipl-table-wrap--sticky">
                <table class="ipl-table">
                    <thead>
                        <tr>
                            <th class="ipl-sticky"><?php echo bakery_ingredient_planner_h('ingredient_planner.ingredient', 'Ingredient'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.required', 'Required'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.on_hand', 'On hand'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.shortage_only', 'Shortage'); ?></th>
                            <th><?php echo bakery_ingredient_planner_h('ingredient_planner.suggested_qty', 'Suggested quantity'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($plan['purchase_suggestions'] as $row): ?>
                        <tr>
                            <td class="ipl-sticky"><strong><?php echo bakery_ui_h($row['ingredient_name']); ?></strong></td>
                            <td><?php echo number_format((float)$row['required_grams'], 1); ?> g</td>
                            <td><?php echo bakery_ui_h($row['on_hand_display'] ?? '-'); ?></td>
                            <td class="ipl-short"><?php echo bakery_ui_h($row['shortage_display'] ?? ''); ?></td>
                            <td><?php echo bakery_ui_h($row['suggested_purchase'] ?? '-'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <section class="ipl-section" id="detail">
            <header class="ipl-section__header">
                <h2><?php echo bakery_ingredient_planner_h('ingredient_planner.trace_title', 'Traceability'); ?></h2>
                <p><?php echo bakery_ingredient_planner_h('ingredient_planner.trace_lead', 'Open an ingredient to see the products that use it, and the dough totals.'); ?></p>
            </header>

            <?php if (!empty($plan['dough_types'])): ?>
                <div class="ipl-dough-blocks">
                    <?php foreach ($plan['dough_types'] as $dough): ?>
                        <details class="ipl-dough">
                            <summary>
                                <strong><?php echo bakery_ui_h($dough['dough_type_name']); ?></strong>
                                <span>
                                    <?php echo number_format((int)$dough['units']); ?>
                                    <?php echo bakery_ingredient_planner_h('ingredient_planner.units', 'units'); ?> ·
                                    <?php echo bakery_ui_h(bakery_ingredient_requirements_format_grams((float)$dough['dough_grams'])); ?>
                                    <?php echo bakery_ingredient_planner_h('ingredient_planner.dough', 'Dough'); ?>
                                    <?php if (!empty($dough['theoretical_dough_batches'])): ?>
                                        · <?php echo rtrim(rtrim(number_format((float)$dough['theoretical_dough_batches'], 3), '0'), '.'); ?>
                                        <?php echo bakery_ingredient_planner_h('ingredient_planner.batches_word', 'batches'); ?>
                                        (<?php echo bakery_ingredient_planner_h('ingredient_planner.suggest', 'suggest'); ?>
                                        <?php echo (int)$dough['suggested_whole_dough_batches']; ?>)
                                    <?php endif; ?>
                                </span>
                            </summary>
                            <ul class="ipl-product-list">
                                <?php foreach ($dough['products'] as $p): ?>
                                    <li>
                                        <span><?php echo bakery_ui_h($p['product_name']); ?></span>
                                        <span>
                                            <?php echo number_format((int)$p['quantity']); ?>
                                            <?php echo bakery_ingredient_planner_h('ingredient_planner.planned_word', 'planned'); ?> ·
                                            <?php echo bakery_ui_h(bakery_ingredient_requirements_format_grams((float)$p['dough_grams'])); ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <p class="ipl-dough-links no-print">
                                <a href="formulas.php?dough_type=<?php echo (int)$dough['dough_type_id']; ?>"><?php echo bakery_ingredient_planner_h('ingredient_planner.edit_formula', 'Edit formula'); ?></a>
                                · <a href="dough_types.php"><?php echo bakery_ingredient_planner_h('ingredient_planner.set_batch', 'Set batch reference'); ?></a>
                            </p>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($plan['ingredients'])): ?>
                <?php foreach ($plan['ingredients'] as $ing): ?>
                    <details class="ipl-contrib" id="contrib-<?php echo (int)$ing['ingredient_id']; ?>">
                        <summary>
                            <strong><?php echo bakery_ui_h($ing['ingredient_name']); ?></strong>
                            <span><?php echo number_format((float)$ing['required_grams'], 1); ?> g
                                <?php echo bakery_ingredient_planner_h('ingredient_planner.required_word', 'required'); ?></span>
                        </summary>
                        <ul class="ipl-product-list">
                            <?php foreach ($ing['contributors'] as $c): ?>
                                <li>
                                    <span><?php echo bakery_ui_h($c['product_name']); ?></span>
                                    <span>
                                        <?php echo number_format((int)$c['finished_units']); ?>
                                        <?php echo bakery_ingredient_planner_h('ingredient_planner.units', 'units'); ?> →
                                        <?php echo number_format((float)$c['required_grams'], 1); ?> g
                                        <?php if ($c['formula_percentage'] !== null): ?>
                                        @ <?php echo rtrim(rtrim(number_format((float)$c['formula_percentage'], 2), '0'), '.'); ?>%
                                        <?php endif; ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>

        <section class="ipl-section" id="exceptions">
            <header class="ipl-section__header">
                <h2><?php echo bakery_ingredient_planner_h('ingredient_planner.exceptions_title', 'Configuration exceptions'); ?></h2>
                <p><?php echo bakery_ingredient_planner_h('ingredient_planner.exceptions_lead', 'Products and dough types that could not be fully exploded. Nothing with planned production disappears silently.'); ?></p>
            </header>
            <?php
            $errors = array_filter($plan['exceptions'], static fn($ex) => ($ex['severity'] ?? 'error') === 'error');
            $infos = array_filter($plan['exceptions'], static fn($ex) => ($ex['severity'] ?? '') !== 'error');
            ?>
            <?php if (empty($plan['exceptions'])): ?>
                <p class="ipl-empty ipl-empty--ok"><?php echo bakery_ingredient_planner_h('ingredient_planner.exceptions_none', 'No configuration gaps for products included in this calculation.'); ?></p>
            <?php else: ?>
                <?php if ($errors): ?>
                    <h3 class="ipl-subhead"><?php echo bakery_ingredient_planner_h('ingredient_planner.errors', 'Errors'); ?></h3>
                    <ul class="ipl-exceptions ipl-exceptions--error">
                        <?php foreach ($errors as $ex): ?>
                            <li>
                                <code><?php echo bakery_ui_h($ex['code']); ?></code>
                                <span><?php echo bakery_ui_h($ex['message']); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($infos): ?>
                    <h3 class="ipl-subhead"><?php echo bakery_ingredient_planner_h('ingredient_planner.info', 'Informational'); ?></h3>
                    <ul class="ipl-exceptions ipl-exceptions--info">
                        <?php foreach ($infos as $ex): ?>
                            <li>
                                <code><?php echo bakery_ui_h($ex['code']); ?></code>
                                <span><?php echo bakery_ui_h($ex['message']); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="ipl-section ipl-method" id="method">
            <header class="ipl-section__header">
                <h2><?php echo bakery_ingredient_planner_h('ingredient_planner.method_title', 'How this is calculated'); ?></h2>
            </header>
            <ul>
                <li><?php echo bakery_ui_h($plan['yield_note']); ?></li>
                <li><?php echo bakery_ui_h($plan['batch_note']); ?></li>
                <li><?php echo bakery_ui_h($plan['unit_note']); ?></li>
                <li><?php echo bakery_ui_h($plan['stock_formula_note']); ?></li>
                <li><?php echo bakery_ingredient_planner_h('ingredient_planner.read_only', 'Read-only: does not deduct stock, create purchase orders, or alter production plans.'); ?></li>
            </ul>
        </section>
    <?php endif; ?>
</div>

<style>
.ipl-page { max-width: 1180px; margin: 0 auto 40px; padding: 8px 12px 32px; color: #36231a; }
.ipl-header { display: flex; flex-wrap: wrap; gap: 16px; justify-content: space-between; align-items: flex-start; margin-bottom: 18px; }
.ipl-eyebrow { margin: 0 0 4px; text-transform: uppercase; letter-spacing: .06em; font-size: .75rem; color: #786b5e; font-weight: 700; }
.ipl-header h1 { margin: 0 0 8px; font-size: 1.75rem; color: #56301d; }
.ipl-lead { margin: 0; max-width: 68ch; color: #675b51; line-height: 1.45; }
.ipl-actions { display: flex; flex-wrap: wrap; gap: 8px; }
.ipl-actions .btn, .ipl-controls .btn, .ipl-note-form .btn { min-height: 44px; }
.ipl-controls { display: grid; gap: 14px; padding: 16px; margin-bottom: 16px; background: #f3faf7; border: 1px solid #cbe9d9; border-radius: 12px; }
.ipl-controls label > span { display: block; font-weight: 700; margin-bottom: 6px; font-size: .9rem; }
.ipl-controls input[type="date"], .ipl-note-form input[type="text"] { min-height: 44px; padding: 8px 10px; border: 1px solid #64bd8e; border-radius: 8px; font-size: 16px; }
.ipl-source-fieldset { border: 1px solid #c0e4d1; border-radius: 10px; padding: 10px 12px; margin: 0; }
.ipl-source-fieldset legend { padding: 0 6px; font-weight: 700; }
.ipl-source-option { display: grid; grid-template-columns: auto 1fr; gap: 10px; align-items: start; padding: 10px 4px; cursor: pointer; min-height: 44px; }
.ipl-source-option input { width: 20px; height: 20px; margin-top: 4px; }
.ipl-source-option small { display: block; color: #786b5e; margin-top: 2px; line-height: 1.35; }
.ipl-context { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 16px; }
.ipl-context > div { background: #fff; border: 1px solid #cfebdc; border-radius: 10px; padding: 12px 14px; }
.ipl-context span { display: block; font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: #786a5e; font-weight: 700; }
.ipl-context strong { display: block; margin-top: 4px; font-size: 1.05rem; color: #56301d; }
.ipl-context small { display: block; margin-top: 4px; color: #786b5e; line-height: 1.35; }
.ipl-source-badge--bake { color: #1f5f3d; }
.ipl-source-badge--plan { color: #1e4f78; }
.ipl-source-badge--demand { color: #1f5f3d; }
.ipl-source-badge--to_produce { color: #9c3f00; }
.ipl-summary-metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 10px; margin-bottom: 20px; }
.ipl-summary-metrics > div { background: #fff; border: 1px solid #cfebdc; border-radius: 10px; padding: 12px; }
.ipl-summary-metrics span { display: block; font-size: .78rem; color: #786a5e; text-transform: uppercase; letter-spacing: .03em; }
.ipl-summary-metrics strong { display: block; margin-top: 4px; font-size: 1.35rem; color: #56301d; }
.ipl-summary-metrics .needs-attention { border-color: #f3c5a7; background: #fffaf6; }
.ipl-section { margin-bottom: 28px; }
.ipl-section__header h2 { margin: 0 0 6px; font-size: 1.25rem; color: #56301d; }
.ipl-section__header p { margin: 0 0 12px; color: #675b51; }
.ipl-subhead { font-size: 1rem; margin: 12px 0 8px; color: #56301d; }
.ipl-table-wrap { overflow-x: auto; border: 1px solid #cfebdc; border-radius: 10px; background: #fff; -webkit-overflow-scrolling: touch; }
.ipl-table { width: 100%; border-collapse: collapse; font-size: .95rem; }
.ipl-table th, .ipl-table td { padding: 10px 12px; border-bottom: 1px solid #ddf1e6; text-align: left; vertical-align: top; }
.ipl-table--horizon th, .ipl-table--horizon td, .ipl-table--horizon td strong { white-space: nowrap; }
.ipl-table--horizon td:last-child, .ipl-table--horizon th:last-child { white-space: normal; min-width: 7.5rem; }
.ipl-table th { background: #f3faf7; font-size: .78rem; text-transform: uppercase; letter-spacing: .04em; color: #5a4f47; }
.ipl-table td small { display: block; color: #786a5e; margin-top: 2px; }
.ipl-table .ipl-muted, .ipl-muted { color: #a19488; }
.ipl-sticky { position: sticky; left: 0; background: #fff; z-index: 1; box-shadow: 1px 0 0 #ddf1e6; }
.ipl-table th.ipl-sticky { background: #f3faf7; z-index: 2; }
.ipl-row-error { background: #fff8f8; }
.ipl-row-error .ipl-sticky { background: #fff8f8; }
.ipl-delta { color: #9c3f00; font-weight: 600; }
.ipl-short { color: #b1362a; font-weight: 700; }
.ipl-surplus { color: #1f6a42; font-weight: 700; }
.ipl-ok { color: #1f6a42; font-weight: 700; }
.ipl-warn { color: #9c3f00; font-weight: 700; }
.ipl-unit-warn { display: block; color: #9c3f00; font-size: .8rem; margin-top: 4px; }
.ipl-drill { font-size: .78rem; margin-left: 8px; }
.ipl-dough-blocks, .ipl-contrib { margin-bottom: 10px; }
.ipl-dough, .ipl-contrib { border: 1px solid #cfebdc; border-radius: 10px; background: #fff; padding: 0 12px; }
.ipl-dough summary, .ipl-contrib summary { cursor: pointer; padding: 12px 4px; display: flex; flex-wrap: wrap; gap: 8px 16px; justify-content: space-between; min-height: 44px; }
.ipl-dough summary span, .ipl-contrib summary span { color: #786b5e; font-size: .9rem; }
.ipl-product-list { list-style: none; margin: 0 0 12px; padding: 0; display: grid; gap: 6px; }
.ipl-product-list li { display: flex; justify-content: space-between; gap: 12px; padding: 8px 10px; background: #f7fbf9; border-radius: 8px; }
.ipl-dough-links { margin: 0 0 12px; font-size: .88rem; }
.ipl-exceptions { list-style: none; margin: 0 0 12px; padding: 0; display: grid; gap: 8px; }
.ipl-exceptions li { display: grid; grid-template-columns: minmax(120px, auto) 1fr; gap: 10px; padding: 10px 12px; border-radius: 8px; }
.ipl-exceptions--error li { background: #fff5f4; border: 1px solid #eec3bf; }
.ipl-exceptions--info li { background: #fffaf6; border: 1px solid #f3c5a7; }
.ipl-exceptions code { font-size: .78rem; font-weight: 700; }
.ipl-exceptions--error code { color: #992f26; }
.ipl-exceptions--info code { color: #9c3f00; }
.ipl-notice { padding: 12px 14px; border-radius: 10px; margin-bottom: 12px; line-height: 1.4; }
.ipl-notice--error { background: #fdeceb; border: 1px solid #e6a29c; color: #76251e; }
.ipl-notice--info { background: #edf5fb; border: 1px solid #b4cde2; color: #1e4f78; }
.ipl-empty { padding: 16px; background: #fbf9f6; border: 1px dashed #d9d4cf; border-radius: 10px; color: #675b51; }
.ipl-empty--ok { background: #f3fbf6; border-color: #acdbc2; color: #1f5f3d; }
.ipl-method ul { margin: 0; padding-left: 1.2rem; color: #675b51; line-height: 1.5; }
.ipl-method li { margin-bottom: 8px; }
.ipl-note-form { display: grid; gap: 8px; }
.ipl-note-form label { min-height: 44px; display: flex; align-items: center; gap: 8px; }
@media print {
    .no-print, .navbar, nav, .main-nav, header.site-header { display: none !important; }
    .ipl-page { max-width: none; padding: 0; }
}
@media (max-width: 700px) {
    .ipl-exceptions li, .ipl-product-list li { grid-template-columns: 1fr; flex-direction: column; }
    .ipl-page { padding: 8px 8px 28px; }
    .ipl-header h1 { font-size: 1.4rem; }
}
</style>

<?php if ($attentionExceptions): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var el = document.getElementById('exceptions');
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
});
</script>
<?php endif; ?>
<?php echo bakery_ui_script_tag(); ?>

<?php require_once 'includes/footer.php'; ?>
