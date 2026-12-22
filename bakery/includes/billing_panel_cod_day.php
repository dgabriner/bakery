<?php
/**
 * Daily money by driver: ordered, billed, expected cash, and cash recorded.
 * Read only.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/money_day.php';

$codDate = trim((string)($_GET['cod_date'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $codDate)) {
    $codDate = date('Y-m-d');
}
$moneyDay = bakery_money_day($db, $codDate);
$codRows = $moneyDay['drivers'];

$moneyLabel = static function ($amount, bool $partial = false): string {
    if ($amount === null || $amount === '') {
        return bakery_t('billing.money_not_recorded');
    }
    $text = '$' . number_format((float)$amount, 2);
    if ($partial) {
        $text .= ' ' . bakery_t('billing.money_ordered_partial');
    }
    return $text;
};
$stateLabel = static function (array $row, string $stateKey, string $amountKey) use ($moneyLabel): string {
    $state = (string)($row[$stateKey] ?? '');
    if ($state === 'not_cash') {
        return bakery_t('billing.money_not_cash');
    }
    if ($state === 'not_recorded' || ($row[$amountKey] ?? null) === null) {
        return bakery_t('billing.money_not_recorded');
    }
    return $moneyLabel($row[$amountKey]);
};
$roleLabel = static function (string $role): string {
    if ($role === '') {
        return '';
    }
    return bakery_t('role.' . $role);
};
$clockLabel = static function (string $when): string {
    $ts = strtotime($when);
    if ($ts === false) {
        return $when;
    }
    return date('g:i A', $ts);
};
$varianceLabel = static function (?float $variance): string {
    if ($variance === null) {
        return '';
    }
    $amount = '$' . number_format(abs($variance), 2);
    if ($variance > 0) {
        return bakery_t('billing.money_short', ['amount' => $amount]);
    }
    if ($variance < 0) {
        return bakery_t('billing.money_over', ['amount' => $amount]);
    }
    return bakery_t('billing.money_variance_even');
};
?>
<style>
#cod-day-report .bc-form input,
#cod-day-report .bc-form button { min-height: 44px; font-size: 16px; }
#cod-day-report .bc-store td { color: #5d5349; }
#cod-day-report .bc-store td:first-child { padding-left: 28px; }
#cod-day-report .bc-turnin { margin: 6px 0 0; font-size: .82rem; color: #5d5349; }
#cod-day-report .bc-turnin.bc-variance-alert { color: #b42318; font-weight: 800; }
@media (max-width: 720px) {
    #cod-day-report .bc-table thead { display: none; }
    #cod-day-report .bc-table,
    #cod-day-report .bc-table tbody,
    #cod-day-report .bc-table tr,
    #cod-day-report .bc-table td { display: block; width: auto; }
    #cod-day-report .bc-table tr {
        border-bottom: 1px solid #eee6d7;
        padding: 10px 0;
    }
    #cod-day-report .bc-table td { padding: 2px 0; text-align: left; }
    #cod-day-report .bc-store td:first-child { padding-left: 12px; }
    #cod-day-report .bc-table td::before {
        content: attr(data-label);
        display: block;
        color: #7f7064;
        font-size: .72rem;
        font-weight: 700;
    }
}
</style>
<section class="bc-panel" id="cod-day-report">
    <h2 style="margin:0 0 8px;font-size:1.1rem"><?php echo htmlspecialchars(bakery_t('billing.money_day_title')); ?></h2>
    <p class="bc-note"><?php echo htmlspecialchars(bakery_t('billing.money_day_note')); ?></p>
    <form class="bc-form" method="get">
        <input type="hidden" name="panel" value="cod">
        <label><?php echo htmlspecialchars(bakery_t('billing.cod_day_date')); ?>
            <input type="date" name="cod_date" value="<?php echo htmlspecialchars($codDate); ?>">
        </label>
        <button class="bc-btn bc-btn-primary" type="submit"><?php echo htmlspecialchars(bakery_t('billing.cod_day_show')); ?></button>
    </form>
    <div class="bc-grid">
        <div class="bc-metric"><strong><?php echo htmlspecialchars($moneyLabel($moneyDay['ordered'], !empty($moneyDay['ordered_partial']))); ?></strong><span><?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?></span></div>
        <div class="bc-metric"><strong><?php echo htmlspecialchars($moneyLabel($moneyDay['billed'])); ?></strong><span><?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?></span></div>
        <div class="bc-metric"><strong><?php echo htmlspecialchars($moneyDay['cod_expected'] === null ? bakery_t('billing.money_not_recorded') : $moneyLabel($moneyDay['cod_expected'])); ?></strong><span><?php echo htmlspecialchars(bakery_t('billing.money_expected')); ?></span></div>
        <div class="bc-metric"><strong><?php echo htmlspecialchars($moneyDay['collected_recorded'] === null ? bakery_t('billing.money_not_recorded') : $moneyLabel($moneyDay['collected_recorded'])); ?></strong><span><?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?></span></div>
    </div>
    <?php if ($codRows === []): ?>
        <p><?php echo htmlspecialchars(bakery_t('billing.money_day_empty')); ?></p>
    <?php else: ?>
        <table class="bc-table">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(bakery_t('billing.cod_driver')); ?></th>
                    <th class="num"><?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?></th>
                    <th class="num"><?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?></th>
                    <th class="num"><?php echo htmlspecialchars(bakery_t('billing.money_expected')); ?></th>
                    <th class="num"><?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($codRows as $row): ?>
                <?php
                $turnin = is_array($row['turnin'] ?? null) ? $row['turnin'] : null;
                $driverHasCashStop = false;
                foreach ($row['stores'] as $storeRow) {
                    if (($storeRow['cash_state'] ?? '') !== 'not_cash' || ($storeRow['expected_state'] ?? '') !== 'not_cash') {
                        $driverHasCashStop = true;
                        break;
                    }
                }
                $driverCollected = $row['collected_recorded'];
                $driverExpected = $row['cod_expected'];
                ?>
                <tr class="bc-driver">
                    <td data-label="<?php echo htmlspecialchars(bakery_t('billing.cod_driver')); ?>">
                        <?php echo htmlspecialchars((string)$row['driver_name']); ?>
                        <?php if ((int)($row['cash_unrecorded'] ?? 0) > 0): ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('ux.manager.cash_unrecorded_stops', ['n' => (string)(int)$row['cash_unrecorded']])); ?></div>
                        <?php endif; ?>
                        <?php if ((int)$row['unconfirmed'] > 0): ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('billing.money_not_closed', ['n' => (string)(int)$row['unconfirmed']])); ?></div>
                        <?php endif; ?>
                        <?php if ((int)($row['failed'] ?? 0) > 0): ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('billing.money_failed', ['n' => (string)(int)$row['failed']])); ?></div>
                        <?php endif; ?>
                        <?php if ($turnin !== null): ?>
                            <?php
                            $who = trim((string)($turnin['recorded_by_name'] ?? ''));
                            $role = $roleLabel((string)($turnin['recorded_by_role'] ?? ''));
                            $when = $clockLabel(trim((string)($turnin['recorded_at'] ?? '')));
                            $amount = number_format((float)$turnin['amount'], 2);
                            if ($who !== '') {
                                $turninText = bakery_t('billing.money_turnin') . ' · ' . bakery_t('ux.manager.turnin_recorded_by', [
                                    'time' => $when,
                                    'name' => $who . ($role !== '' ? ' (' . $role . ')' : ''),
                                    'amount' => $amount,
                                ]);
                            } else {
                                $turninText = bakery_t('billing.money_turnin') . ' · ' . bakery_t('ux.manager.turnin_recorded', [
                                    'time' => $when,
                                    'amount' => $amount,
                                ]);
                            }
                            ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars($turninText); ?></div>
                        <?php elseif ($driverHasCashStop): ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('billing.money_turnin')); ?>: <?php echo htmlspecialchars(bakery_t('billing.money_not_recorded')); ?></div>
                        <?php endif; ?>
                        <?php if (($row['variance'] ?? null) !== null): ?>
                            <?php $varianceClass = !empty($row['variance_alert']) ? 'bc-turnin bc-variance-alert' : 'bc-turnin'; ?>
                            <div class="<?php echo $varianceClass; ?>"><?php echo htmlspecialchars($varianceLabel((float)$row['variance'])); ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?>"><?php echo htmlspecialchars($moneyLabel($row['ordered'], !empty($row['ordered_partial']))); ?></td>
                    <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?>"><?php echo htmlspecialchars($moneyLabel($row['billed'])); ?></td>
                    <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_expected')); ?>"><?php echo htmlspecialchars($driverExpected === null ? ($driverHasCashStop ? bakery_t('billing.money_not_recorded') : bakery_t('billing.money_not_cash')) : $moneyLabel($driverExpected)); ?></td>
                    <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?>"><?php echo htmlspecialchars($driverCollected === null ? ($driverHasCashStop ? bakery_t('billing.money_not_recorded') : bakery_t('billing.money_not_cash')) : $moneyLabel($driverCollected)); ?></td>
                </tr>
                <?php foreach ($row['stores'] as $store): ?>
                    <tr class="bc-store">
                        <td data-label="<?php echo htmlspecialchars(bakery_t('billing.money_store')); ?>">
                            <?php echo htmlspecialchars((string)$store['store_name']); ?>
                            <?php if (!empty($store['terms_changed'])): ?>
                                <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('billing.money_terms_changed')); ?></div>
                            <?php endif; ?>
                            <?php if (!empty($store['failed'])): ?>
                                <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('billing.money_failed_stop')); ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?>"><?php echo htmlspecialchars($moneyLabel($store['ordered'], !empty($store['ordered_partial']))); ?></td>
                        <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?>"><?php echo htmlspecialchars(!empty($store['failed']) ? bakery_t('billing.money_not_recorded') : $moneyLabel($store['billed'])); ?></td>
                        <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_expected')); ?>"><?php echo htmlspecialchars($stateLabel($store, 'expected_state', 'cod_expected')); ?></td>
                        <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?>"><?php echo htmlspecialchars($stateLabel($store, 'cash_state', 'collected_recorded')); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
