<?php
/**
 * Stage counts and pipeline rows for the sales workspace.
 * Expects $pipelineRows, $pipelineCounts, $salesToday, $salesPublicId, $salesText.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/sales_queue.php';

$activeStage = (string)($activeStage ?? '');
$activeDue = !empty($activeDue);
$activeFocus = (string)($activeFocus ?? '');
$activeZone = (string)($activeZone ?? '');
$queryText = trim((string)($queryText ?? ''));
$zones = isset($zones) && is_array($zones) ? $zones : [];
$searchHits = ($queryText !== '' && isset($db) && $db instanceof PDO) ? bakery_sales_home_search($db, $queryText) : ['leads' => [], 'customers' => []];
$boardAction = BASE_URL . 'leads.php';
?>
<div data-sales-pipeline="1">
    <a class="sales-home__add" data-sales-add="1" href="<?php echo $salesText(BASE_URL . 'leads.php?lead=new'); ?>"><?php echo $salesText(bakery_t('sales_home.add')); ?></a>
    <?php
    bakery_sales_search_render(
        $boardAction,
        $queryText,
        $searchHits,
        'sales-pipeline-q',
        ['view' => 'pipeline']
    );
    ?>

    <h2><?php echo $salesText(bakery_t('sales_home.pipeline')); ?></h2>
    <div class="sales-pipe__tabs" role="tablist">
        <?php
        // The zone filter stays on when switching tabs.
        $zoneSuffix = ($activeZone !== '' && ctype_digit($activeZone)) ? '&zone=' . rawurlencode($activeZone) : '';
        $allHref = 'leads.php?view=pipeline' . $zoneSuffix;
        $dueHref = 'leads.php?view=pipeline&due=1' . $zoneSuffix;
        ?>
        <a class="<?php echo $activeStage === '' && !$activeDue && $activeFocus === '' ? 'is-active' : ''; ?>" href="<?php echo $salesText(BASE_URL . $allHref); ?>"><?php echo $salesText(bakery_t('pipeline.all')); ?></a>
        <a class="<?php echo $activeDue ? 'is-active' : ''; ?>" href="<?php echo $salesText(BASE_URL . $dueHref); ?>"><?php echo $salesText(bakery_t('pipeline.due')); ?></a>
        <?php foreach (bakery_sales_leads_stages() as $stage): ?>
            <a class="<?php echo $activeStage === $stage ? 'is-active' : ''; ?>" href="<?php echo $salesText(BASE_URL . 'leads.php?view=pipeline&stage=' . rawurlencode($stage) . $zoneSuffix); ?>">
                <?php echo $salesText(bakery_t('leads.stage.' . $stage)); ?>
                <span><?php echo (int)($pipelineCounts[$stage] ?? 0); ?></span>
            </a>
        <?php endforeach; ?>
    </div>
    <?php if ($activeFocus === 'leads' || $activeFocus === 'prospects'): ?>
        <p class="sales-home__meta"><?php echo $salesText(bakery_t($activeFocus === 'leads' ? 'leads.view_leads_help' : 'leads.view_prospects_help')); ?></p>
    <?php endif; ?>
    <?php if ($zones !== []): ?>
        <form class="sales-home__search" method="get" action="<?php echo $salesText($boardAction); ?>">
            <input type="hidden" name="view" value="pipeline">
            <?php if ($activeStage !== ''): ?>
                <input type="hidden" name="stage" value="<?php echo $salesText($activeStage); ?>">
            <?php endif; ?>
            <?php if ($activeDue): ?>
                <input type="hidden" name="due" value="1">
            <?php endif; ?>
            <?php if ($activeFocus !== ''): ?>
                <input type="hidden" name="focus" value="<?php echo $salesText($activeFocus); ?>">
            <?php endif; ?>
            <label for="sales-pipeline-zone"><?php echo $salesText(bakery_t('pipeline.zone')); ?>
                <select id="sales-pipeline-zone" name="zone" onchange="this.form.submit()">
                    <option value=""><?php echo $salesText(bakery_t('leads.zone_any')); ?></option>
                    <?php foreach ($zones as $zone): ?>
                        <option value="<?php echo (int)$zone['id']; ?>" <?php echo $activeZone === (string)$zone['id'] ? 'selected' : ''; ?>><?php echo $salesText((string)$zone['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit"><?php echo $salesText(bakery_t('leads.filter_apply')); ?></button>
        </form>
    <?php endif; ?>

    <?php if ($pipelineRows === []): ?>
        <p class="sales-home__empty"><?php echo $salesText(bakery_t('leads.empty')); ?></p>
    <?php else: ?>
        <?php
        $rowBackSuffix = bakery_sales_leads_back_suffix(bakery_sales_leads_back_params([
            'from' => 'pipeline',
            'stage' => $activeStage,
            'due' => $activeDue ? '1' : '',
            'zone' => $activeZone,
            'focus' => $activeFocus,
        ]));
        ?>
        <ul class="sales-pipe__list">
            <?php foreach ($pipelineRows as $item): ?>
                <?php
                $href = BASE_URL . 'leads.php?lead=' . rawurlencode($salesPublicId($item)) . $rowBackSuffix;
                $stageName = (string)($item['stage'] ?? '');
                $stageLabel = $stageName !== '' ? bakery_t('leads.stage.' . $stageName) : '';
                $when = substr((string)($item['next_action_date'] ?? ''), 0, 10);
                $whenDate = $when !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $when) : false;
                $whenLabel = $whenDate instanceof DateTimeImmutable ? bakery_localized_compact_date($whenDate) : $when;
                $rowNote = bakery_sales_leads_localize_note((string)($item['last_note'] ?? ''));
                $bucket = bakery_sales_leads_followup_bucket($item, $salesToday);
                ?>
                <li class="sales-pipe__row<?php echo $bucket === 'overdue' || $bucket === 'today' ? ' is-due' : ''; ?>">
                    <a href="<?php echo $salesText($href); ?>">
                        <strong><?php echo $salesText((string)($item['customer_name'] ?? '')); ?></strong>
                        <span><?php echo $salesText($stageLabel); ?></span>
                        <span class="sales-pipe__date"><?php if ($when !== ''): ?><time datetime="<?php echo $salesText($when); ?>"><?php echo $salesText($whenLabel); ?></time><?php endif; ?></span>
                        <?php if ($rowNote !== ''): ?>
                            <span class="sales-pipe__note"><?php echo $salesText($rowNote); ?></span>
                        <?php endif; ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
