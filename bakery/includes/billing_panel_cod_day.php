<?php
/**
 * Daily money by driver: ordered, billed, and cash recorded.
 * Read only. Invoice and check accounts stay on the invoice list for sending,
 * and still show here so the day's billed total is complete.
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

$moneyLabel = static function ($amount): string {
    if ($amount === null || $amount === '') {
        return bakery_t('billing.money_not_recorded');
    }
    return '$' . number_format((float)$amount, 2);
};
$cashLabel = static function (array $row) use ($moneyLabel): string {
    $state = (string)($row['cash_state'] ?? '');
    if ($state === 'not_cash') {
        return bakery_t('billing.money_not_cash');
    }
    if ($state === 'not_recorded' || ($row['collected_recorded'] ?? null) === null) {
        return bakery_t('billing.money_not_recorded');
    }
    return $moneyLabel($row['collected_recorded']);
};
$roleLabel = static function (string $role): string {
    if ($role === 'driver' || $role === 'driver_assistant') {
        $label = bakery_t('billing.money_role_driver');
        return $label === 'billing.money_role_driver' ? $role : $label;
    }
    if ($role === 'manager' || $role === 'administrator') {
        $label = bakery_t('billing.money_role_manager');
        return $label === 'billing.money_role_manager' ? $role : $label;
    }
    return $role;
};
$recordedBy = static function (string $name, string $role): string {
    $translated = bakery_t('billing.money_recorded_by', ['name' => $name, 'role' => $role]);
    if ($translated === 'billing.money_recorded_by' || strpos($translated, $name) === false) {
        return trim($name . ($role !== '' ? ' (' . $role . ')' : ''));
    }
    return $translated;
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
    <h2 style="margin:0 0 8px;font-size:1.1rem"><?php echo htmlspecialchars(bakery_t('billing.cod_day_title')); ?></h2>
    <p class="bc-note"><?php echo htmlspecialchars(bakery_t('billing.money_day_note')); ?></p>
    <form class="bc-form" method="get">
        <input type="hidden" name="panel" value="cod">
        <label><?php echo htmlspecialchars(bakery_t('billing.cod_day_date')); ?>
            <input type="date" name="cod_date" value="<?php echo htmlspecialchars($codDate); ?>">
        </label>
        <button class="bc-btn bc-btn-primary" type="submit"><?php echo htmlspecialchars(bakery_t('billing.cod_day_show')); ?></button>
    </form>
    <div class="bc-grid">
        <div class="bc-metric"><strong><?php echo htmlspecialchars($moneyLabel($moneyDay['ordered'])); ?></strong><span><?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?></span></div>
        <div class="bc-metric"><strong><?php echo htmlspecialchars($moneyLabel($moneyDay['billed'])); ?></strong><span><?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?></span></div>
        <div class="bc-metric"><strong><?php echo htmlspecialchars($moneyDay['collected_recorded'] === null ? bakery_t('billing.money_not_recorded') : $moneyLabel($moneyDay['collected_recorded'])); ?></strong><span><?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?></span></div>
    </div>
    <?php if ($codRows === []): ?>
        <?php
        $emptyText = bakery_t('billing.money_day_empty');
        if ($emptyText === 'billing.money_day_empty') {
            $emptyText = bakery_t('billing.cod_day_empty');
        }
        ?>
        <p><?php echo htmlspecialchars($emptyText); ?></p>
    <?php else: ?>
        <table class="bc-table">
            <thead>
                <tr>
                    <th><?php echo htmlspecialchars(bakery_t('billing.cod_driver')); ?></th>
                    <th class="num"><?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?></th>
                    <th class="num"><?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?></th>
                    <th class="num"><?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($codRows as $row): ?>
                <?php
                $turnin = is_array($row['turnin'] ?? null) ? $row['turnin'] : null;
                $driverCashState = ($row['collected_recorded'] ?? null) === null ? 'not_recorded' : 'recorded';
                $driverHasCashStop = false;
                $driverMissingCash = false;
                foreach ($row['stores'] as $storeRow) {
                    if (($storeRow['cash_state'] ?? '') !== 'not_cash') {
                        $driverHasCashStop = true;
                    }
                    if (($storeRow['cash_state'] ?? '') === 'not_recorded') {
                        $driverMissingCash = true;
                    }
                }
                if (!$driverHasCashStop) {
                    $driverCashState = 'not_cash';
                }
                ?>
                <tr class="bc-driver">
                    <td data-label="<?php echo htmlspecialchars(bakery_t('billing.cod_driver')); ?>">
                        <?php echo htmlspecialchars((string)$row['driver_name']); ?>
                        <?php if (!empty($driverMissingCash)): ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?>: <?php echo htmlspecialchars(bakery_t('billing.money_not_recorded')); ?></div>
                        <?php endif; ?>
                        <?php if ((int)$row['unconfirmed'] > 0): ?>
                            <?php
                            $unconfirmedText = bakery_t('billing.money_unconfirmed', ['n' => (string)(int)$row['unconfirmed']]);
                            if ($unconfirmedText === 'billing.money_unconfirmed' || strpos($unconfirmedText, (string)(int)$row['unconfirmed']) === false) {
                                $unconfirmedText = (string)(int)$row['unconfirmed'] . ' ' . $unconfirmedText;
                            }
                            ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars($unconfirmedText); ?></div>
                        <?php endif; ?>
                        <?php if ($turnin !== null): ?>
                            <?php
                            $who = trim((string)($turnin['recorded_by_name'] ?? ''));
                            $role = $roleLabel((string)($turnin['recorded_by_role'] ?? ''));
                            $when = trim((string)($turnin['recorded_at'] ?? ''));
                            $turninText = bakery_t('billing.money_turnin') . ' $' . number_format((float)$turnin['amount'], 2);
                            if ($who !== '') {
                                $turninText .= ' · ' . $recordedBy($who, $role);
                            }
                            if ($when !== '') {
                                $turninText .= ' · ' . $when;
                            }
                            ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars($turninText); ?></div>
                        <?php elseif ($driverHasCashStop): ?>
                            <div class="bc-turnin"><?php echo htmlspecialchars(bakery_t('billing.money_turnin')); ?>: <?php echo htmlspecialchars(bakery_t('billing.money_not_recorded')); ?></div>
                        <?php endif; ?>
                        <?php if (($row['variance'] ?? null) !== null): ?>
                            <?php $varianceClass = !empty($row['variance_alert']) ? 'bc-turnin bc-variance-alert' : 'bc-turnin'; ?>
                            <div class="<?php echo $varianceClass; ?>"><?php echo htmlspecialchars(bakery_t('billing.money_variance')); ?> $<?php echo number_format((float)$row['variance'], 2); ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?>"><?php echo htmlspecialchars($moneyLabel($row['ordered'])); ?></td>
                    <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?>"><?php echo htmlspecialchars($moneyLabel($row['billed'])); ?></td>
                    <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?>"><?php echo htmlspecialchars($cashLabel(['cash_state' => $driverCashState, 'collected_recorded' => $row['collected_recorded']])); ?></td>
                </tr>
                <?php foreach ($row['stores'] as $store): ?>
                    <tr class="bc-store">
                        <td data-label="<?php echo htmlspecialchars(bakery_t('billing.money_store')); ?>"><?php echo htmlspecialchars((string)$store['store_name']); ?></td>
                        <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_ordered')); ?>"><?php echo htmlspecialchars($moneyLabel($store['ordered'])); ?></td>
                        <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_billed')); ?>"><?php echo htmlspecialchars($moneyLabel($store['billed'])); ?></td>
                        <td class="num" data-label="<?php echo htmlspecialchars(bakery_t('billing.money_collected')); ?>"><?php echo htmlspecialchars($cashLabel($store)); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
