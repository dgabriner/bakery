<?php
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_record.php';
require_once __DIR__ . '/includes/operational_timeline.php';
require_once __DIR__ . '/includes/operational_exceptions.php';
require_once __DIR__ . '/includes/billing_aging.php';
require_once __DIR__ . '/includes/sales_leads.php';

$salesLookup = function_exists('bakery_user_is_sales') && bakery_user_is_sales();

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$page_title = bakery_t('page.customer_record');

// Archive / unarchive. CSRF is checked globally for POST; sales is lookup only.
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST'
    && in_array($_POST['action'] ?? '', ['archive_customer', 'unarchive_customer'], true)) {
    if ($salesLookup) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo bakery_t('customers.sales_forbidden') . "\n";
        exit;
    }
    require_once __DIR__ . '/includes/customer_order_mutations.php';
    require_once __DIR__ . '/includes/audit_log.php';
    $archiveCustomerId = max(0, (int)($_POST['customer_id'] ?? 0));
    $archive = ($_POST['action'] ?? '') === 'archive_customer';
    $archiveQuery = ['customer_id' => $archiveCustomerId];
    try {
        bakery_customer_set_archived(
            $db,
            $archiveCustomerId,
            $archive,
            mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255)
        );
        $archiveQuery['archive_result'] = $archive ? 'archived' : 'unarchived';
    } catch (Throwable $e) {
        error_log('customer_record archive: ' . $e->getMessage());
        $archiveQuery['archive_result'] = 'failed';
    }
    header('Location: customer_record.php?' . http_build_query($archiveQuery));
    exit;
}

$customerId = max(0, (int)($_GET['customer_id'] ?? 0));
$selectedDate = trim((string)($_GET['date'] ?? ''));
if ($selectedDate === '') {
    $selectedDate = date('Y-m-d', strtotime('+1 day'));
}
$dateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate);
if (!$dateObj || $dateObj->format('Y-m-d') !== $selectedDate) {
    $selectedDate = date('Y-m-d', strtotime('+1 day'));
    $dateObj = new DateTimeImmutable($selectedDate);
}
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$pageReturnKey = $returnTarget['key'] ?? null;

$record = null;
$error = null;

if ($customerId > 0) {
    try {
        $record = bakery_customer_record_build($db, $customerId, $selectedDate);
        $page_title = bakery_t('page.customer_record') . ' · ' . $record['customer']['name'];
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

require_once __DIR__ . '/includes/customer_order_mutations.php';
$archiveReady = bakery_customer_archive_ready($db);
// Archived customers leave the picker; the one being viewed stays selectable.
if ($archiveReady) {
    $customerListStmt = $db->prepare(
        'SELECT id, name, zone, is_active, archived_at FROM customers
         WHERE archived_at IS NULL OR id = ?
         ORDER BY name'
    );
    $customerListStmt->execute([$customerId]);
    $customerList = $customerListStmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $customerList = $db->query(
        'SELECT id, name, zone, is_active FROM customers ORDER BY name'
    )->fetchAll(PDO::FETCH_ASSOC);
}

$dayShort = function_exists('bakery_day_names') ? bakery_day_names(true) : bakery_customer_record_day_short_labels();
$dayLong = function_exists('bakery_day_names') ? bakery_day_names(false) : bakery_customer_record_day_labels();

/** Escaped translation for this page. */
$crT = static function (string $key, array $params = []): string {
    return htmlspecialchars(bakery_t($key, $params), ENT_QUOTES, 'UTF-8');
};

/**
 * Locale-aware date for this page.
 * long: "Wednesday, Dec 30, 2026" / "miércoles 30 de diciembre de 2026"
 * medium: "Dec 30, 2026" / "30 dic 2026"
 * short: "Dec 30" / "30 dic"
 */
$crDate = static function ($when, string $style = 'medium'): string {
    $ts = is_int($when) ? $when : strtotime((string)$when);
    if ($ts === false) {
        return (string)$when;
    }
    $d = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    $isEs = function_exists('bakery_locale') && bakery_locale() === 'es';
    if ($style === 'long') {
        return $isEs && function_exists('bakery_localized_date_label')
            ? bakery_localized_date_label($d, true, true)
            : $d->format('l, M j, Y');
    }
    $short = function_exists('bakery_localized_compact_date') ? bakery_localized_compact_date($d) : $d->format('M j');
    if ($style === 'short') {
        return $short;
    }
    return $isEs ? $short . ' ' . $d->format('Y') : $d->format('M j, Y');
};

/** Translated status slug, falling back to the prettified slug. */
$crStatus = static function (string $prefix, $slug): string {
    $slug = (string)$slug;
    $key = $prefix . $slug;
    $text = bakery_t($key);
    return $text !== $key ? $text : ucwords(str_replace('_', ' ', $slug));
};

$crUnits = static function (int $count): string {
    return bakery_t_count('customer_record.units_one', 'customer_record.units_many', $count);
};

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
?>

<style>
.cr-container {
    max-width: 1200px;
    margin: 0 auto;
    padding: 20px;
}
.cr-header {
    background: linear-gradient(135deg, #295578 0%, #296da6 100%);
    color: #fff;
    border-radius: 14px;
    padding: 24px 28px;
    margin-bottom: 24px;
    box-shadow: 0 8px 24px rgba(41, 85, 120, 0.25);
}
.cr-header h1 {
    margin: 0 0 6px;
    font-size: 1.8rem;
    color: #fff;
}
.cr-header .cr-subtitle {
    opacity: 0.92;
    margin: 0;
}
.cr-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: end;
    background: #fff;
    border-radius: 12px;
    padding: 16px 18px;
    margin-bottom: 20px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.06);
}
.cr-toolbar label {
    display: block;
    font-size: 0.78rem;
    font-weight: 600;
    color: #5d5349;
    margin-bottom: 4px;
    text-transform: uppercase;
    letter-spacing: 0.03em;
}
.cr-toolbar select,
.cr-date-hint {
    margin: 6px 0 0;
    font-size: 0.82rem;
    color: #5d5349;
}
.cr-date-hint a {
    margin-left: 8px;
    font-weight: 700;
    color: #296da6;
}
.cr-toolbar input[type="date"] {
    min-width: 200px;
    padding: 8px 10px;
    border: 1px solid #d9d3ce;
    border-radius: 8px;
    font-size: 0.95rem;
}
.cr-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 14px;
    border-radius: 8px;
    font-size: 0.88rem;
    font-weight: 600;
    text-decoration: none;
    border: 1px solid transparent;
    cursor: pointer;
    white-space: nowrap;
}
.cr-btn-primary { background: #3084c8; color: #fff; }
.cr-btn-secondary { background: #ecf2f7; color: #4a3124; border-color: #d9d3ce; }
.cr-btn-ghost { background: transparent; color: #3084c8; border-color: #c5e2f9; }
.cr-summary {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 18px;
    margin-bottom: 20px;
}
@media (max-width: 900px) {
    .cr-summary { grid-template-columns: 1fr; }
}
.cr-card {
    background: #fff;
    border-radius: 12px;
    padding: 18px 20px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.06);
    margin-bottom: 18px;
}
.cr-card h2 {
    margin: 0 0 14px;
    font-size: 1.05rem;
    color: #4a3124;
    border-bottom: 2px solid #ecf2f7;
    padding-bottom: 8px;
}
.cr-meta-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 10px 16px;
}
.cr-meta-item .label {
    display: block;
    font-size: 0.72rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #8d7c6e;
    margin-bottom: 2px;
}
.cr-meta-item .value {
    font-size: 0.95rem;
    color: #2b1c15;
    word-break: break-word;
}
.cr-status-badge {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 0.78rem;
    font-weight: 700;
}
.cr-status-active { background: #c3f6db; color: #22553a; }
.cr-status-inactive { background: #fed8d4; color: #762922; }
.cr-status-archived { background: #e4e0dc; color: #4a3124; }
.cr-archive {
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px solid #ece6e1;
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    font-size: 0.88rem;
    color: #5d5349;
}
.cr-archive form { margin: 0; }
.cr-btn-archive { background: #fff; color: #762922; border-color: #f0b8b1; }
.cr-hints {
    list-style: none;
    margin: 0;
    padding: 0;
}
.cr-hints li {
    padding: 8px 12px;
    border-radius: 8px;
    margin-bottom: 8px;
    font-size: 0.88rem;
}
.cr-hint-alert { background: #fff5f4; border-left: 4px solid #e34233; color: #762922; }
.cr-hint-warn { background: #fffae8; border-left: 4px solid #dc6b20; color: #852921; }
.cr-hint-info { background: #eef8ff; border-left: 4px solid #3084c8; color: #295578; }
.cr-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 14px;
}
.cr-week-grid {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 8px;
}
@media (max-width: 768px) {
    .cr-week-grid { grid-template-columns: repeat(2, 1fr); }
}
.cr-day-col {
    border: 1px solid #eee6d7;
    border-radius: 10px;
    padding: 10px;
    background: #f7fafc;
    min-height: 80px;
}
.cr-day-col.is-selected {
    border-color: #3084c8;
    background: #eef8ff;
    box-shadow: 0 0 0 2px rgba(48, 132, 200, 0.15);
}
.cr-day-col.has-standing { background: #f2fef8; }
.cr-day-col .day-name {
    font-size: 0.75rem;
    font-weight: 700;
    text-transform: uppercase;
    color: #5d5349;
    margin-bottom: 6px;
}
.cr-day-col .day-units {
    font-size: 1.1rem;
    font-weight: 700;
    color: #2f8657;
}
.cr-day-col .day-driver {
    font-size: 0.75rem;
    color: #5d5349;
    margin-top: 4px;
}
.cr-day-col .day-empty {
    font-size: 0.8rem;
    color: #b6aba1;
    font-style: italic;
}
.cr-compare {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
}
@media (max-width: 768px) {
    .cr-compare { grid-template-columns: 1fr; }
}
.cr-compare-panel {
    border: 1px solid #eee6d7;
    border-radius: 10px;
    overflow: hidden;
    /* A wide table (large system font) scrolls inside the panel, not cut off. */
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}
.cr-compare-panel header {
    padding: 10px 14px;
    font-weight: 700;
    font-size: 0.85rem;
    text-transform: uppercase;
    letter-spacing: 0.03em;
}
.cr-panel-standing header { background: #ecfdf4; color: #6b3c24; }
.cr-panel-daily header { background: #eef8ff; color: #295578; }
.cr-compare-panel table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.88rem;
}
.cr-compare-panel th,
.cr-compare-panel td {
    padding: 8px 12px;
    border-top: 1px solid #ecf2f7;
    text-align: left;
}
.cr-compare-panel th { background: #f7fafc; font-size: 0.75rem; color: #8d7c6e; }
.cr-compare-panel .num { text-align: right; font-variant-numeric: tabular-nums; }
@media (max-width: 480px) {
    .cr-compare-panel th,
    .cr-compare-panel td { padding: 8px; }
}
.cr-state-badge {
    display: inline-block;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 0.8rem;
    font-weight: 700;
    margin-bottom: 12px;
}
.state-ok { background: #c3f6db; color: #22553a; }
.state-warn { background: #feeead; color: #852921; }
.state-alert { background: #fed8d4; color: #762922; }
.state-info { background: #c5e2f9; color: #295578; }
.state-muted { background: #ecf2f7; color: #5d5349; }
.cr-diff-table td.diff { color: #b85d20; font-weight: 600; }
.cr-route-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
@media (max-width: 700px) {
    .cr-route-row { grid-template-columns: 1fr; }
}
.cr-route-box {
    border: 1px solid #eee6d7;
    border-radius: 10px;
    padding: 12px 14px;
    background: #f7fafc;
}
.cr-route-box h3 {
    margin: 0 0 8px;
    font-size: 0.78rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #8d7c6e;
}
.cr-history-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.88rem;
}
.cr-history-table th,
.cr-history-table td {
    padding: 8px 10px;
    border-bottom: 1px solid #ecf2f7;
    text-align: left;
}
.cr-history-table th {
    font-size: 0.75rem;
    text-transform: uppercase;
    color: #8d7c6e;
    background: #f7fafc;
}
.cr-history-table .num { text-align: right; font-variant-numeric: tabular-nums; }
.cr-table-scroll {
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}
@media (max-width: 480px) {
    .cr-container { padding: 12px; }
    .cr-header { padding: 18px 16px; }
    .cr-header h1 { font-size: 1.45rem; }
    .cr-card { padding: 14px 12px; }
    .cr-btn { min-height: 44px; }
    .cr-history-table th,
    .cr-history-table td { padding: 6px; }
    .cr-history-table td .cr-btn { margin: 2px 0; }
}
.cr-variance-pos { color: #2f8657; }
.cr-variance-neg { color: #be3a2e; }
.cr-estimated { display: block; font-size: 0.75rem; font-weight: 700; color: #a55018; }
.cr-empty {
    color: #8d7c6e;
    font-style: italic;
    padding: 12px 0;
}
.cr-error {
    background: #fff5f4;
    border: 1px solid #feb2ac;
    color: #762922;
    padding: 14px 18px;
    border-radius: 10px;
    margin-bottom: 18px;
}
.cr-success {
    background: #f2fef8;
    border: 1px solid #98e6bc;
    color: #22553a;
    padding: 12px 16px;
    border-radius: 10px;
    margin-bottom: 18px;
}
.cr-picker {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.cr-picker input[type="search"] {
    min-width: 220px;
    padding: 8px 10px;
    border: 1px solid #d9d3ce;
    border-radius: 8px;
    font-size: 0.95rem;
}
.cr-jump {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 0 0 20px;
    padding: 14px 16px;
    background: #fff;
    border-radius: 12px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.06);
}
.cr-jump-label {
    width: 100%;
    font-size: 0.72rem;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #8d7c6e;
    font-weight: 700;
    margin-bottom: 2px;
}
.cr-back {
    margin-bottom: 12px;
}
.customer-hub-link {
    color: inherit;
    text-decoration: none;
    font-weight: 600;
}
.customer-hub-link:hover {
    color: #296da6;
    text-decoration: underline;
}
</style>

<?php
// Delivery and Production modes refuse some pages: their buttons are left out
// and inline links show as plain text. Full Admin and other roles are unchanged.
$crModeFilter = function_exists('bakery_admin_workspace_mode_allows_href') && function_exists('bakery_admin_workspace_mode')
    && bakery_admin_workspace_mode() !== 'full';
if ($crModeFilter) {
    ob_start();
}
?>
<div class="cr-container">
    <?php echo bakery_ops_render_return_banner($returnTarget, ''); ?>
    <div class="cr-back">
        <a class="cr-btn cr-btn-ghost" href="customers.php<?php echo $customerId > 0 ? '?highlight=' . (int)$customerId : ''; ?>"><?php echo $crT('customer_record.back_to_list'); ?></a>
        <?php if (!$salesLookup): ?>
        <a class="cr-btn cr-btn-ghost" href="account_health.php"><?php echo htmlspecialchars(bakery_t('account_health.link'), ENT_QUOTES, 'UTF-8'); ?></a>
        <?php endif; ?>
        <?php if ($customerId > 0 && $record && !$salesLookup): ?>
        <button type="button" class="cr-btn cr-btn-primary" data-open-store-photo data-customer-id="<?php echo (int)$customerId; ?>" data-customer-name="<?php echo htmlspecialchars($record['customer']['name'], ENT_QUOTES, 'UTF-8'); ?>" data-date="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">&#128247; <?php bakery_te('store_photo.menu_cta'); ?></button>
        <?php endif; ?>
    </div>
    <div class="cr-header">
        <h1><?php echo $customerId > 0 && $record ? htmlspecialchars($record['customer']['name']) : $crT('page.customer_record'); ?></h1>
        <p class="cr-subtitle"><?php echo $crT('customer_record.subtitle'); ?></p>
    </div>

    <?php if (!empty($_GET['created']) && !$salesLookup): ?>
    <div class="cr-success"><?php echo $crT('customer_record.created'); ?></div>
    <?php endif; ?>
    <?php
    $archiveResult = (string)($_GET['archive_result'] ?? '');
    $archiveResultName = $record ? (string)$record['customer']['name'] : '';
    ?>
    <?php if ($archiveResult === 'archived' || $archiveResult === 'unarchived'): ?>
    <div class="cr-success" data-archive-result="<?php echo htmlspecialchars($archiveResult, ENT_QUOTES, 'UTF-8'); ?>"><?php
        echo htmlspecialchars(bakery_t($archiveResult === 'archived' ? 'customer_archive.done' : 'customer_archive.undone', ['name' => $archiveResultName]));
    ?></div>
    <?php elseif ($archiveResult === 'failed'): ?>
    <div class="cr-error" data-archive-result="failed"><?php echo htmlspecialchars(bakery_t('customer_archive.failed')); ?></div>
    <?php endif; ?>
    <?php if ($salesLookup): ?>
    <p class="cr-sales-readonly" data-sales-readonly="1"><?php echo htmlspecialchars(bakery_t('customer_record.sales_readonly')); ?></p>
    <?php endif; ?>

    <form class="cr-toolbar" method="get" action="customer_record.php" id="crToolbar">
        <div class="cr-picker">
            <label for="customer_filter"><?php echo $crT('customer_record.find'); ?></label>
            <input type="search" id="customer_filter" placeholder="<?php echo $crT('customer_record.find_placeholder'); ?>" autocomplete="off" aria-controls="customer_id">
            <label for="customer_id" class="cr-visually-hidden" style="position:absolute;left:-9999px;"><?php echo $crT('customer_record.customer'); ?></label>
            <select name="customer_id" id="customer_id" required>
                <option value=""><?php echo $crT('customer_record.select_customer'); ?></option>
                <?php foreach ($customerList as $c): ?>
                <option value="<?php echo (int)$c['id']; ?>"
                    data-search="<?php echo htmlspecialchars(strtolower(trim($c['name'] . ' ' . ($c['zone'] ?? '') . (!(bool)$c['is_active'] ? ' inactive' : ''))), ENT_QUOTES, 'UTF-8'); ?>"
                    <?php echo (int)$c['id'] === $customerId ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($c['name']); ?>
                    <?php if (!empty($c['archived_at'])): ?> <?php echo htmlspecialchars(bakery_t('customer_archive.picker_suffix')); ?><?php elseif (!(bool)$c['is_active']): ?> <?php echo $crT('customer_record.inactive_suffix'); ?><?php endif; ?>
                    <?php if (!empty($c['zone'])): ?> - <?php echo htmlspecialchars($c['zone']); ?><?php endif; ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="date"><?php echo $crT('customer_record.delivery_date'); ?></label>
            <input type="date" name="date" id="date" value="<?php echo htmlspecialchars($selectedDate); ?>"
                   onchange="if (document.getElementById('customer_id').value) this.form.submit();">
            <?php
            $crToday = date('Y-m-d');
            $crTomorrow = date('Y-m-d', strtotime('+1 day'));
            $crWhenKey = $selectedDate === $crToday
                ? 'today.when.today'
                : ($selectedDate === $crTomorrow ? 'today.when.tomorrow' : ($selectedDate < $crToday ? 'today.when.past' : ''));
            $crDayNames = function_exists('bakery_day_names') ? bakery_day_names() : [];
            $crDayName = (string)($crDayNames[(int)$dateObj->format('N')] ?? $dateObj->format('l'));
            $crDayLabel = $crDayName . ', ' . (function_exists('bakery_localized_month_day') ? bakery_localized_month_day($dateObj) : $dateObj->format('M j'));
            $crJump = static function (string $date) use ($customerId): string {
                return $customerId > 0
                    ? bakery_customer_record_url($customerId, $date)
                    : 'customer_record.php?' . http_build_query(['date' => $date]);
            };
            ?>
            <p class="cr-date-hint" data-cr-date-hint="1">
                <?php echo htmlspecialchars($crWhenKey !== ''
                    ? bakery_t('customer_record.date_hint', ['day' => $crDayLabel, 'when' => bakery_t($crWhenKey)])
                    : bakery_t('customer_record.date_hint_plain', ['day' => $crDayLabel]), ENT_QUOTES, 'UTF-8'); ?>
                <?php if ($selectedDate !== $crToday): ?>
                    <a href="<?php echo htmlspecialchars($crJump($crToday), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('common.today'); ?></a>
                <?php endif; ?>
                <?php if ($selectedDate !== $crTomorrow): ?>
                    <a href="<?php echo htmlspecialchars($crJump($crTomorrow), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('common.tomorrow'); ?></a>
                <?php endif; ?>
            </p>
        </div>
        <?php if ($customerId > 0): ?>
        <button type="submit" class="cr-btn cr-btn-primary"><?php echo $crT('customer_record.refresh'); ?></button>
        <?php endif; ?>
    </form>

    <?php if ($error): ?>
    <div class="cr-error"><?php echo htmlspecialchars($error); ?></div>
    <?php elseif ($customerId <= 0): ?>
    <div class="cr-card">
        <p class="cr-empty"><?php echo $crT('customer_record.pick_prompt'); ?></p>
    </div>
    <?php elseif ($record): ?>
    <?php
        $cust = $record['customer'];
        $ctx = $record['date_context'];
        $zoneLabel = $record['zone_label'];
        if ($zoneLabel === 'No Zone') {
            $zoneLabel = bakery_t('customers.no_zone');
        }
        $crDeliveryDays = [];
        foreach ($record['standing_by_day'] as $crDayNum => $crDayInfo) {
            if (($crDayInfo['total_units'] ?? 0) > 0 || !empty($crDayInfo['driver_name'])) {
                $crDeliveryDays[] = $dayLong[$crDayNum] ?? (string)$crDayNum;
            }
        }
        if ($crDeliveryDays === [] && $record['delivery_days']) {
            $crDeliveryDays = $record['delivery_days'];
        }
        $isActive = (bool)($cust['is_active'] ?? 1);
        $isArchived = $archiveReady && !empty($cust['archived_at']);
        $deliverWindow = '';
        if (!empty($cust['deliver_by']) || !empty($cust['deliver_after'])) {
            $parts = [];
            if (!empty($cust['deliver_after'])) {
                $parts[] = bakery_t('customer_record.window_after', ['time' => bakery_locale_time(strtotime($cust['deliver_after']))]);
            }
            if (!empty($cust['deliver_by'])) {
                $parts[] = bakery_t('customer_record.window_by', ['time' => bakery_locale_time(strtotime($cust['deliver_by']))]);
            }
            $deliverWindow = implode(', ', $parts);
        }
        $customerNameEnc = rawurlencode($cust['name']);
        $zoneEnc = rawurlencode($cust['zone'] ?? '');
        $recordUrl = bakery_customer_record_url($customerId, $selectedDate);
        $hubBalance = null;
        if (!$salesLookup) {
            try {
                $hubBalance = bakery_billing_customer_balance($db, $customerId);
            } catch (Throwable $e) {
                error_log('customer_record balance chip: ' . $e->getMessage());
            }
        }
    ?>

    <div class="cr-summary">
        <div class="cr-card" style="margin-bottom:0;">
            <h2><?php echo htmlspecialchars($cust['name']); ?></h2>
            <div class="cr-meta-grid">
                <div class="cr-meta-item">
                    <span class="label"><?php echo $crT('common.status'); ?></span>
                    <span class="value">
                        <?php if ($isArchived): ?>
                        <span class="cr-status-badge cr-status-archived" data-archived="1"><?php echo htmlspecialchars(bakery_t('customer_archive.badge')); ?></span>
                        <?php else: ?>
                        <span class="cr-status-badge <?php echo $isActive ? 'cr-status-active' : 'cr-status-inactive'; ?>">
                            <?php echo $crT($isActive ? 'customers_list.active' : 'customers_list.inactive'); ?>
                        </span>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="cr-meta-item">
                    <span class="label"><?php echo $crT('customers_list.zone'); ?></span>
                    <span class="value"><?php echo htmlspecialchars($zoneLabel); ?></span>
                </div>
                <div class="cr-meta-item">
                    <span class="label"><?php echo $crT('customers_list.phone'); ?></span>
                    <span class="value"><?php echo $cust['phone'] ? htmlspecialchars($cust['phone']) : '-'; ?></span>
                </div>
                <div class="cr-meta-item">
                    <span class="label"><?php echo $crT('customers_list.email'); ?></span>
                    <span class="value"><?php echo $cust['email'] ? htmlspecialchars($cust['email']) : '-'; ?></span>
                </div>
                <div class="cr-meta-item" style="grid-column: span 2;">
                    <span class="label"><?php echo $crT('customers_list.address'); ?></span>
                    <span class="value"><?php echo $cust['address'] ? htmlspecialchars($cust['address']) : '-'; ?></span>
                </div>
                <?php if (trim((string)($cust['neighborhood'] ?? '')) !== ''): ?>
                <div class="cr-meta-item">
                    <span class="label"><?php echo htmlspecialchars(bakery_t('leads.field_neighborhood')); ?></span>
                    <span class="value"><?php echo htmlspecialchars((string)$cust['neighborhood']); ?></span>
                </div>
                <?php endif; ?>
                <div class="cr-meta-item">
                    <span class="label"><?php echo $crT('customer_record.delivery_pattern'); ?></span>
                    <span class="value">
                        <?php if ($record['delivery_days']): ?>
                            <?php echo htmlspecialchars(implode(', ', $crDeliveryDays)); ?>
                        <?php else: ?>
                            <?php echo $crT('customer_record.no_standing'); ?>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="cr-meta-item">
                    <span class="label"><?php echo $crT('customer_record.delivery_window'); ?></span>
                    <span class="value"><?php echo $deliverWindow !== '' ? htmlspecialchars($deliverWindow) : '-'; ?></span>
                </div>
                <?php if (!$salesLookup): ?>
                <div class="cr-meta-item">
                    <span class="label"><?php echo $crT('customer_record.pricing_tier'); ?></span>
                    <span class="value"><?php echo htmlspecialchars($crStatus('customer_record.tier_', $cust['pricing_tier'] ?? 'retail')); ?></span>
                </div>
                <div class="cr-meta-item">
                    <span class="label"><?php echo htmlspecialchars(bakery_t('hub.balance_label')); ?></span>
                    <span class="value">
                        <a href="billing_center.php?panel=customer&amp;customer_id=<?php echo $customerId; ?>">
                            <?php
                                $balanceKnown = is_array($hubBalance)
                                    && function_exists('bakery_billing_aging_snapshot_ready')
                                    && bakery_billing_aging_snapshot_ready($db);
                                $balanceOutstanding = $balanceKnown && (int)$hubBalance['outstanding_count'] > 0;
                            ?>
                            <?php if ($balanceOutstanding): ?>
                            <span class="cr-state-badge state-alert"><?php
                                echo htmlspecialchars(bakery_t('hub.balance_due', [
                                    'total' => '$' . number_format((float)$hubBalance['outstanding_total'], 2),
                                    'days' => (int)$hubBalance['oldest_days'],
                                ]));
                            ?></span>
                            <?php elseif ($balanceKnown): ?>
                            <span class="cr-state-badge state-muted"><?php echo htmlspecialchars(bakery_t('hub.balance_current')); ?></span>
                            <?php else: ?>
                            <span class="cr-state-badge state-muted"><?php echo htmlspecialchars(bakery_t('hub.balance_none')); ?></span>
                            <?php endif; ?>
                        </a>
                    </span>
                </div>
                <?php endif; ?>
            </div>
            <?php if (!$salesLookup): ?>
            <div class="cr-actions">
                <a class="cr-btn cr-btn-secondary" href="customers.php?q=<?php echo $customerNameEnc; ?>&amp;highlight=<?php echo $customerId; ?>"><?php echo $crT('customer_record.edit_contact'); ?></a>
                <a class="cr-btn cr-btn-secondary" href="standing_orders_manager.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.standing_orders'); ?></a>
                <a class="cr-btn cr-btn-secondary" href="special_orders.php?customer_id=<?php echo $customerId; ?>&amp;date=<?php echo htmlspecialchars(rawurlencode($selectedDate)); ?>"><?php echo htmlspecialchars(bakery_t('special_order.open_page')); ?></a>
                <a class="cr-btn cr-btn-secondary" href="customer_schedule.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.delivery_schedule'); ?></a>
                <a class="cr-btn cr-btn-secondary" href="customer_pricing.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.custom_pricing'); ?></a>
                <a class="cr-btn cr-btn-secondary" href="billing_center.php?panel=customer&amp;customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.billing'); ?></a>
                <a class="cr-btn cr-btn-secondary" href="service_issues.php?status=all&amp;customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.service_issues'); ?></a>
                <a class="cr-btn cr-btn-ghost" href="customer_overview.php"><?php echo $crT('customer_record.zone_overview'); ?></a>
                <a class="cr-btn cr-btn-ghost" href="map.php"><?php echo $crT('customer_record.map'); ?></a>
            </div>
            <?php if ($archiveReady): ?>
            <div class="cr-archive" data-customer-archive="1">
                <?php if ($isArchived): ?>
                <span><?php echo htmlspecialchars(bakery_t('customer_archive.notice', [
                    'date' => $crDate((string)$cust['archived_at'], 'medium'),
                ])); ?>
                <?php if (trim((string)($cust['inactive_reason'] ?? '')) !== ''): ?>
                    <?php echo htmlspecialchars(bakery_t('customer_archive.reason', ['reason' => (string)$cust['inactive_reason']])); ?>
                <?php endif; ?></span>
                <form method="post" action="customer_record.php">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="unarchive_customer">
                    <input type="hidden" name="customer_id" value="<?php echo (int)$customerId; ?>">
                    <button type="submit" class="cr-btn cr-btn-secondary"><?php echo htmlspecialchars(bakery_t('customer_archive.unarchive')); ?></button>
                </form>
                <?php else: ?>
                <form method="post" action="customer_record.php" id="crArchiveForm"
                      data-confirm="<?php echo htmlspecialchars(bakery_t('customer_archive.confirm', ['name' => (string)$cust['name']]), ENT_QUOTES, 'UTF-8'); ?>"
                      data-reason-prompt="<?php echo htmlspecialchars(bakery_t('customer_archive.reason_prompt'), ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="archive_customer">
                    <input type="hidden" name="customer_id" value="<?php echo (int)$customerId; ?>">
                    <input type="hidden" name="reason" value="">
                    <button type="submit" class="cr-btn cr-btn-archive"><?php echo htmlspecialchars(bakery_t('customer_archive.button')); ?></button>
                </form>
                <script>
                document.getElementById('crArchiveForm').addEventListener('submit', function (event) {
                    if (!window.confirm(this.dataset.confirm)) {
                        event.preventDefault();
                        return;
                    }
                    var reason = window.prompt(this.dataset.reasonPrompt, '');
                    if (reason === null) {
                        event.preventDefault();
                        return;
                    }
                    this.elements.reason.value = reason.trim();
                });
                </script>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php
        $leadHistory = ($customerId > 0 && bakery_sales_leads_ready($db))
            ? bakery_sales_leads_history_for_customer($db, $customerId)
            : [];
        ?>
        <?php if ($leadHistory !== []): ?>
        <div class="cr-card" style="margin-bottom:16px;">
            <h2><?php echo htmlspecialchars(bakery_t('leads.customer_history_title')); ?></h2>
            <?php foreach ($leadHistory as $leadBundle): ?>
                <?php
                $historyLead = $leadBundle['lead'];
                $historyActivity = $leadBundle['activity'];
                $historyPublicId = trim((string)($historyLead['external_id'] ?? ''));
                if ($historyPublicId === '') {
                    $historyPublicId = (string)(int)$historyLead['id'];
                }
                $historyHref = BASE_URL . 'leads.php?lead=' . rawurlencode($historyPublicId);
                ?>
                <p>
                    <a href="<?php echo htmlspecialchars($historyHref); ?>"><?php echo htmlspecialchars(bakery_t('leads.customer_history_open')); ?> <?php echo htmlspecialchars($historyPublicId); ?></a>
                </p>
                <?php if ($historyActivity === []): ?>
                    <p><?php echo htmlspecialchars(bakery_t('leads.activity_empty')); ?></p>
                <?php else: ?>
                    <div class="sales-leads-table-wrap">
                        <table class="sales-leads-table">
                            <thead>
                                <tr>
                                    <th><?php echo htmlspecialchars(bakery_t('leads.activity_date')); ?></th>
                                    <th><?php echo htmlspecialchars(bakery_t('leads.activity_user')); ?></th>
                                    <th><?php echo htmlspecialchars(bakery_t('leads.activity_note')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($historyActivity as $entry): ?>
                                <?php
                                $historyUser = trim((string)($entry['user_name'] ?? ''));
                                if ($historyUser === '') {
                                    $historyUser = bakery_t('leads.activity_system');
                                }
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars((string)$entry['activity_date']); ?></td>
                                    <td><?php echo htmlspecialchars($historyUser); ?></td>
                                    <td><?php echo htmlspecialchars((string)($entry['note'] ?? '')); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php
        $recordHints = $record['hints'];
        if ($salesLookup) {
            $recordHints = array_values(array_filter($recordHints, static function ($hint): bool {
                return strpos((string)($hint['message'] ?? ''), '$') === false;
            }));
        }
        ?>
        <?php if ($recordHints): ?>
        <div class="cr-card" style="margin-bottom:0;">
            <h2><?php echo $crT('customer_record.notes_title'); ?></h2>
            <ul class="cr-hints">
                <?php foreach ($recordHints as $hint): ?>
                <li class="cr-hint-<?php echo htmlspecialchars($hint['level']); ?>">
                    <?php echo htmlspecialchars($hint['message']); ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$salesLookup): ?>
    <nav class="cr-jump" aria-label="<?php echo $crT('customer_record.jump_aria'); ?>">
        <div class="cr-jump-label"><?php echo $crT('customer_record.jump_label'); ?></div>
        <a class="cr-btn cr-btn-primary" href="daily_orders.php?date=<?php echo htmlspecialchars($selectedDate); ?>&amp;customer=<?php echo $customerNameEnc; ?>&amp;view=edit"><?php echo $crT('customer_record.jump_orders'); ?></a>
        <a class="cr-btn cr-btn-secondary" href="standing_orders_manager.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.jump_standing'); ?></a>
        <a class="cr-btn cr-btn-secondary" href="customer_schedule.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.jump_route'); ?></a>
        <a class="cr-btn cr-btn-secondary" href="customer_pricing.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.jump_pricing'); ?></a>
        <a class="cr-btn cr-btn-secondary" href="billing_center.php?panel=invoices&amp;customer_id=<?php echo $customerId; ?>&amp;range=month"><?php echo $crT('customer_record.jump_invoices'); ?></a>
        <a class="cr-btn cr-btn-secondary" href="billing_center.php?panel=customer&amp;customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.jump_account'); ?></a>
        <a class="cr-btn cr-btn-secondary" href="service_issues.php?status=all&amp;customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.service_issues'); ?></a>
        <a class="cr-btn cr-btn-ghost" href="operational_timeline.php?context=customer&amp;customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.jump_timeline'); ?></a>
    </nav>
    <?php endif; ?>

    <div class="cr-card">
        <h2><?php echo $crT('customer_record.schedule_title'); ?></h2>
        <p style="margin:0 0 14px;color:#8d7c6e;font-size:0.88rem;">
            <?php echo $crT('customer_record.schedule_help', ['date' => $crDate($selectedDate, 'medium')]); ?>
        </p>
        <div class="cr-week-grid">
            <?php foreach ($dayShort as $dayNum => $dayLabel): ?>
            <?php
                $dayInfo = $record['standing_by_day'][$dayNum] ?? ['items' => [], 'total_units' => 0];
                $hasStanding = ($dayInfo['total_units'] ?? 0) > 0;
                $isSelectedDay = ($dayNum === (int)$record['day_of_week']);
                $colClass = 'cr-day-col';
                if ($isSelectedDay) {
                    $colClass .= ' is-selected';
                }
                if ($hasStanding) {
                    $colClass .= ' has-standing';
                }
            ?>
            <div class="<?php echo $colClass; ?>">
                <div class="day-name"><?php echo htmlspecialchars($dayLabel); ?></div>
                <?php if ($hasStanding): ?>
                    <div class="day-units"><?php echo htmlspecialchars($crUnits((int)$dayInfo['total_units'])); ?></div>
                    <div class="day-driver">
                        <?php if (!empty($dayInfo['driver_name'])): ?>
                            🚚 <?php echo htmlspecialchars($dayInfo['driver_name']); ?>
                            <?php if (!empty($dayInfo['route_order'])): ?>
                                · <?php echo $crT('customer_record.stop', ['num' => (int)$dayInfo['route_order']]); ?>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php echo $crT('customer_record.no_recurring_driver'); ?>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="day-empty"><?php echo $crT('customer_record.no_standing_order'); ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if (!$salesLookup): ?>
        <div class="cr-actions">
            <a class="cr-btn cr-btn-ghost" href="standing_orders_manager.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.open_standing_editor'); ?></a>
            <a class="cr-btn cr-btn-ghost" href="customer_routes.php"><?php echo $crT('customer_record.view_routes'); ?></a>
            <a class="cr-btn cr-btn-ghost" href="standing_routes.php"><?php echo $crT('customer_record.edit_routes'); ?></a>
            <a class="cr-btn cr-btn-ghost" href="customer_schedule.php?customer_id=<?php echo $customerId; ?>"><?php echo $crT('customer_record.delivery_schedule'); ?></a>
        </div>
        <?php endif; ?>
    </div>

    <?php
    $relatedSituations = [];
    if (!$salesLookup) {
    try {
        $relatedSituations = bakery_ops_customer_related_situations($db, $customerId, $selectedDate, $pageReturnKey);
    } catch (Throwable $e) {
        error_log('customer_record situations: ' . $e->getMessage());
    }
    }
    if (!$salesLookup) {
        echo bakery_ops_render_customer_related_strip($relatedSituations, $selectedDate);
    }
    ?>

    <div class="cr-card">
        <h2><?php echo $crT('customer_record.selected_date', ['date' => $crDate($selectedDate, 'long')]); ?></h2>
        <span class="cr-state-badge <?php echo bakery_customer_record_state_class($ctx['state']); ?>">
            <?php
            $crStateKey = 'customer_record.state_' . (string)$ctx['state'];
            $crStateText = bakery_t($crStateKey);
            echo htmlspecialchars($crStateText !== $crStateKey ? $crStateText : bakery_customer_record_state_label($ctx['state']));
            ?>
        </span>
        <?php if (!empty($ctx['paused'])): ?>
        <span class="cr-state-badge state-muted"><?php echo $crT('customer_record.paused'); ?></span>
        <?php endif; ?>

        <div class="cr-compare">
            <div class="cr-compare-panel cr-panel-standing">
                <header><?php echo $crT('customer_record.standing_for', ['day' => $crDayName]); ?></header>
                <?php if ($ctx['standing_lines']): ?>
                <table>
                    <thead><tr><th><?php echo $crT('customer_record.product'); ?></th><th class="num"><?php echo $crT('customer_record.qty'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($ctx['standing_lines'] as $line): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($line['product_name']); ?></td>
                            <td class="num"><?php echo (int)$line['standing_qty']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr><th><?php echo $crT('customer_record.total_units'); ?></th><th class="num"><?php echo (int)$ctx['standing_units']; ?></th></tr>
                    </tfoot>
                </table>
                <?php else: ?>
                <p class="cr-empty" style="padding:12px;"><?php echo $crT('customer_record.no_standing_day'); ?></p>
                <?php endif; ?>
            </div>

            <div class="cr-compare-panel cr-panel-daily">
                <header><?php echo $crT('customer_record.daily_order'); ?></header>
                <?php if ($ctx['daily_order_id']): ?>
                <table>
                    <thead>
                        <tr>
                            <th><?php echo $crT('customer_record.product'); ?></th>
                            <th class="num"><?php echo $crT('customer_record.ordered'); ?></th>
                            <th class="num"><?php echo $crT('customer_record.delivered'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($ctx['daily_lines'] as $line): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($line['product_name']); ?></td>
                            <td class="num"><?php echo (int)$line['daily_qty']; ?></td>
                            <td class="num">
                                <?php
                                if ($line['delivered_quantity'] !== null && $line['delivered_quantity'] !== '') {
                                    echo (int)$line['delivered_quantity'];
                                    if (!empty($line['delivered_quantity_estimated'])) {
                                        echo '<span class="cr-estimated">' . htmlspecialchars(bakery_t('billing.line_estimated'), ENT_QUOTES, 'UTF-8') . '</span>';
                                    }
                                } else {
                                    echo '-';
                                }
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!empty($ctx['unallocated_delivered_pieces'])): ?>
                        <tr>
                            <td><?php echo htmlspecialchars(bakery_t('billing.unallocated_pieces'), ENT_QUOTES, 'UTF-8'); ?></td>
                            <td class="num">0</td>
                            <td class="num"><?php echo (int)$ctx['unallocated_delivered_pieces']; ?></td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th><?php echo $crT('customer_record.total_status'); ?></th>
                            <td class="num" colspan="2">
                                <?php echo htmlspecialchars($crUnits((int)$ctx['daily_units'])); ?>
                                · <?php echo htmlspecialchars($crStatus('customer_record.order_status_', $ctx['status'])); ?>
                            </td>
                        </tr>
                    </tfoot>
                </table>
                <?php if (!empty($ctx['order_notes'])): ?>
                <p style="padding:8px 12px;margin:0;font-size:0.85rem;color:#5d5349;">
                    <strong><?php echo $crT('customer_record.order_notes'); ?></strong> <?php echo htmlspecialchars($ctx['order_notes']); ?>
                </p>
                <?php endif; ?>
                <?php else: ?>
                <p class="cr-empty" style="padding:12px;"><?php echo $crT('customer_record.no_daily_order'); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($ctx['diff_lines']): ?>
        <h3 style="margin:16px 0 8px;font-size:0.92rem;color:#5d5349;"><?php echo $crT('customer_record.diff_title'); ?></h3>
        <div class="cr-table-scroll">
        <table class="cr-history-table cr-diff-table">
            <thead>
                <tr><th><?php echo $crT('customer_record.product'); ?></th><th class="num"><?php echo $crT('customer_record.col_standing'); ?></th><th class="num"><?php echo $crT('customer_record.col_daily'); ?></th><th><?php echo $crT('customer_record.col_change'); ?></th></tr>
            </thead>
            <tbody>
            <?php foreach ($ctx['diff_lines'] as $diff): ?>
                <tr>
                    <td><?php echo htmlspecialchars($diff['product_name']); ?></td>
                    <td class="num"><?php echo $diff['standing_qty'] === null ? '-' : (int)$diff['standing_qty']; ?></td>
                    <td class="num"><?php echo $diff['daily_qty'] === null ? '-' : (int)$diff['daily_qty']; ?></td>
                    <td class="diff">
                        <?php
                        if ($diff['kind'] === 'missing_on_daily') {
                            echo $crT('customer_record.diff_missing_today');
                        } elseif ($diff['kind'] === 'daily_only') {
                            echo $crT('customer_record.diff_daily_only');
                        } else {
                            echo $crT('customer_record.diff_qty');
                        }
                        ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>

        <div class="cr-route-row" style="margin-top:16px;">
            <div class="cr-route-box">
                <h3><?php echo $crT('customer_record.route_standing'); ?></h3>
                <?php if (!empty($ctx['standing_route']['driver_name'])): ?>
                    <div><strong><?php echo htmlspecialchars($ctx['standing_route']['driver_name']); ?></strong></div>
                    <?php if (!empty($ctx['standing_route']['route_order'])): ?>
                    <div style="font-size:0.85rem;color:#5d5349;"><?php echo $crT('customer_record.stop_on', ['num' => (int)$ctx['standing_route']['route_order'], 'day' => $crDayName]); ?></div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="cr-empty" style="padding:0;"><?php echo $crT('customer_record.no_route_day'); ?></div>
                <?php endif; ?>
            </div>
            <div class="cr-route-box">
                <h3><?php echo $crT('customer_record.route_dated', ['date' => $crDate($selectedDate, 'short')]); ?></h3>
                <?php if (!empty($ctx['dated_route']['driver_name'])): ?>
                    <div><strong><?php echo htmlspecialchars($ctx['dated_route']['driver_name']); ?></strong></div>
                    <?php if (!empty($ctx['dated_route']['route_order'])): ?>
                    <div style="font-size:0.85rem;color:#5d5349;"><?php echo $crT('customer_record.stop', ['num' => (int)$ctx['dated_route']['route_order']]); ?></div>
                    <?php endif; ?>
                    <?php if (!empty($ctx['dated_route']['assignment_status'])): ?>
                    <div style="font-size:0.85rem;color:#5d5349;"><?php echo $crT('customer_record.status_value', ['status' => $crStatus('route_summary.status_', $ctx['dated_route']['assignment_status'])]); ?></div>
                    <?php endif; ?>
                    <?php
                    $standingDriver = $ctx['standing_route']['driver_id'] ?? null;
                    $datedDriver = $ctx['dated_route']['driver_id'] ?? null;
                    if ($standingDriver && $datedDriver && (int)$standingDriver !== (int)$datedDriver):
                    ?>
                    <div style="font-size:0.82rem;color:#b85d20;margin-top:4px;"><?php echo $crT('customer_record.route_differs'); ?></div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="cr-empty" style="padding:0;"><?php echo $crT('customer_record.no_driver_date'); ?></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$salesLookup): ?>
        <div class="cr-actions">
            <a class="cr-btn cr-btn-primary"
               href="daily_orders.php?date=<?php echo htmlspecialchars($selectedDate); ?>&amp;customer=<?php echo $customerNameEnc; ?>&amp;view=edit">
                <?php echo $crT('customer_record.view_daily'); ?>
            </a>
            <?php if ($ctx['daily_order_id']): ?>
            <a class="cr-btn cr-btn-secondary"
               href="billing_center.php?panel=invoices&amp;customer_id=<?php echo $customerId; ?>&amp;range=custom&amp;start_date=<?php echo htmlspecialchars($selectedDate); ?>&amp;end_date=<?php echo htmlspecialchars($selectedDate); ?>">
                <?php echo $crT('customer_record.view_billing'); ?>
            </a>
            <a class="cr-btn cr-btn-secondary"
               href="customer_invoice.php?daily_order_id=<?php echo (int)$ctx['daily_order_id']; ?>"
               target="_blank" rel="noopener">
                <?php echo htmlspecialchars(bakery_t('billing.view_invoice')); ?>
            </a>
            <?php endif; ?>
            <a class="cr-btn cr-btn-ghost"
               href="driver_assignment.php?date=<?php echo htmlspecialchars($selectedDate); ?>">
                <?php echo $crT('customer_record.driver_assignment'); ?>
            </a>
            <?php if (!empty($cust['zone'])): ?>
            <a class="cr-btn cr-btn-ghost"
               href="daily_orders.php?date=<?php echo htmlspecialchars($selectedDate); ?>&amp;zone=<?php echo $zoneEnc; ?>">
                <?php echo $crT('customer_record.daily_in_zone'); ?>
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$salesLookup && $customerId > 0 && bakery_operational_events_ready($db)): ?>
    <?php
        $timelinePreview = bakery_operational_timeline_fetch($db, [
            'customer_id' => $customerId,
            'since' => date('Y-m-d H:i:s', strtotime('-60 days')),
            'limit' => 8,
        ]);
    ?>
    <div class="cr-card">
        <h2><?php echo $crT('customer_record.timeline_title'); ?></h2>
        <?php if ($timelinePreview): ?>
        <ul style="list-style:none;margin:0;padding:0;">
            <?php foreach ($timelinePreview as $tlEntry): ?>
            <li style="padding:10px 0;border-bottom:1px solid #eee6d7;">
                <strong><?= htmlspecialchars(bakery_operational_format_time($tlEntry['occurred_at'])) ?></strong>
                <?= htmlspecialchars($crDate($tlEntry['occurred_at'], 'short')) ?>
                - <?= htmlspecialchars($tlEntry['summary']) ?>
                <?php if (!empty($tlEntry['detail_lines'])): ?>
                <div style="font-size:0.85rem;color:#8d7c6e;margin-top:4px;">
                    <?= htmlspecialchars(implode(' · ', $tlEntry['detail_lines'])) ?>
                </div>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php else: ?>
        <p class="cr-empty"><?php echo $crT('customer_record.timeline_empty'); ?></p>
        <?php endif; ?>
        <div class="cr-actions" style="margin-top:12px;">
            <a class="cr-btn cr-btn-ghost"
               href="operational_timeline.php?context=customer&amp;customer_id=<?= $customerId ?>">
                <?php echo $crT('customer_record.timeline_full'); ?>
            </a>
        </div>
    </div>
    <?php endif; ?>

    <div class="cr-card">
        <h2><?php echo $crT('customer_record.history_title'); ?></h2>
        <?php if ($record['recent_orders']): ?>
        <div class="cr-table-scroll">
        <table class="cr-history-table">
            <thead>
                <tr>
                    <th><?php echo $crT('common.date'); ?></th>
                    <th><?php echo $crT('common.status'); ?></th>
                    <th class="num"><?php echo $crT('customer_record.ordered'); ?></th>
                    <th class="num"><?php echo $crT('customer_record.delivered'); ?></th>
                    <?php if (!$salesLookup): ?>
                    <th class="num"><?php echo $crT('customer_record.amount'); ?></th>
                    <th></th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($record['recent_orders'] as $order): ?>
                <tr>
                    <td>
                        <a href="<?php echo htmlspecialchars(bakery_customer_record_url($customerId, $order['order_date'])); ?>">
                            <?php echo htmlspecialchars($crDate($order['order_date'], 'medium')); ?>
                        </a>
                    </td>
                    <td><?php echo htmlspecialchars($crStatus('customer_record.order_status_', $order['status'])); ?></td>
                    <td class="num"><?php echo (int)$order['ordered_units']; ?></td>
                    <td class="num">
                        <?php if ($order['delivery_confirmed_at']): ?>
                            <span class="<?php echo $order['variance'] < 0 ? 'cr-variance-neg' : ($order['variance'] > 0 ? 'cr-variance-pos' : ''); ?>">
                                <?php echo (int)$order['delivered_units']; ?>
                                <?php if ($order['variance'] !== 0): ?>
                                    (<?php echo $order['variance'] > 0 ? '+' : ''; ?><?php echo (int)$order['variance']; ?>)
                                <?php endif; ?>
                            </span>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <?php if (!$salesLookup): ?>
                    <td class="num">$<?php echo number_format($order['display_amount'], 2); ?></td>
                    <td>
                        <a class="cr-btn cr-btn-ghost" style="padding:4px 8px;font-size:0.78rem;"
                           href="daily_orders.php?date=<?php echo htmlspecialchars($order['order_date']); ?>&amp;customer=<?php echo $customerNameEnc; ?>">
                            <?php echo $crT('customer_record.daily_order_link'); ?>
                        </a>
                        <?php if ($order['delivery_confirmed_at']): ?>
                        <a class="cr-btn cr-btn-ghost" style="padding:4px 8px;font-size:0.78rem;"
                           href="billing_center.php?panel=invoices&amp;customer_id=<?php echo $customerId; ?>&amp;range=custom&amp;start_date=<?php echo htmlspecialchars($order['order_date']); ?>&amp;end_date=<?php echo htmlspecialchars($order['order_date']); ?>">
                            <?php echo $crT('customer_record.billing_link'); ?>
                        </a>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if (!$salesLookup): ?>
        <div class="cr-actions">
            <a class="cr-btn cr-btn-ghost"
               href="billing_center.php?panel=customer&amp;customer_id=<?php echo $customerId; ?>&amp;start_date=<?php echo urlencode(date('Y-m-01')); ?>&amp;end_date=<?php echo urlencode(date('Y-m-d')); ?>">
                <?php echo $crT('customer_record.billing_account'); ?>
            </a>
            <a class="cr-btn cr-btn-ghost"
               href="billing_center.php?panel=invoices&amp;customer_id=<?php echo $customerId; ?>&amp;range=month">
                <?php echo $crT('customer_record.invoices_month'); ?>
            </a>
            <a class="cr-btn cr-btn-ghost" href="daily_orders.php"><?php echo $crT('customer_record.daily_orders'); ?></a>
        </div>
        <?php endif; ?>
        <?php else: ?>
        <p class="cr-empty"><?php echo $crT('customer_record.history_empty'); ?></p>
        <?php endif; ?>
    </div>

    <?php endif; ?>
</div>

<script>
(function () {
    var filter = document.getElementById('customer_filter');
    var select = document.getElementById('customer_id');
    if (!filter || !select) return;

    var options = Array.prototype.slice.call(select.options);

    function applyFilter() {
        var q = filter.value.trim().toLowerCase();
        var firstVisible = null;
        options.forEach(function (opt, index) {
            if (index === 0) {
                opt.hidden = false;
                return;
            }
            var blob = (opt.getAttribute('data-search') || opt.textContent || '').toLowerCase();
            var match = q === '' || blob.indexOf(q) !== -1;
            opt.hidden = !match;
            if (match && !firstVisible) firstVisible = opt;
        });
        if (q !== '' && firstVisible && (select.selectedOptions[0] && select.selectedOptions[0].hidden)) {
            select.value = firstVisible.value;
        }
    }

    filter.addEventListener('input', applyFilter);
    select.addEventListener('change', function () {
        if (select.value) {
            document.getElementById('crToolbar').submit();
        }
    });
    filter.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        applyFilter();
        if (select.value) {
            document.getElementById('crToolbar').submit();
        }
    });
})();
</script>

<?php
if ($crModeFilter) {
    $crBody = (string)ob_get_clean();
    $crFiltered = preg_replace_callback('~<a\b([^>]*)>(.*?)</a>~s', static function (array $m): string {
        if (!preg_match('~\bhref\s*=\s*"([^"]*)"~i', $m[1], $hm)
            || bakery_admin_workspace_mode_allows_href(html_entity_decode($hm[1], ENT_QUOTES, 'UTF-8'))) {
            return $m[0];
        }
        return preg_match('~\bclass\s*=\s*"[^"]*\bcr-btn\b~', $m[1]) ? '' : '<span>' . $m[2] . '</span>';
    }, $crBody);
    echo is_string($crFiltered) ? $crFiltered : $crBody;
}
require_once __DIR__ . '/includes/footer.php';
?>
