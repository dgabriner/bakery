<?php
/**
 * Sales Home. Today's plan, search, sign-ups waiting, and My stores.
 * Administrators and managers may open it. Sales lands here.
 */
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/sales_leads.php';
require_once __DIR__ . '/includes/lead_signup.php';
require_once __DIR__ . '/includes/sales_queue.php';
require_once __DIR__ . '/includes/sales_accounts.php';
require_once __DIR__ . '/includes/ui.php';

bakery_sales_leads_require_access();

$ready = isset($db) && $db instanceof PDO
    && function_exists('table_exists')
    && table_exists($db, 'leads')
    && table_exists($db, 'lead_activity');
$salesToday = date('Y-m-d');
$queryText = trim((string)($_GET['q'] ?? ''));
$longParam = (string)($_GET['long'] ?? '');
$showLong = $longParam === '1' || $longParam === 'all';
// "Show" opens the 20 most overdue follow-ups; "Show all" opens the rest.
$longLimit = $longParam === 'all' ? 0 : 20;
$signupsWaiting = [];
$searchHits = ['leads' => [], 'customers' => []];
$plan = [
    'today' => [],
    'overdue' => [],
    'long' => [],
    'next' => [],
    'long_count' => 0,
    'show_long' => $showLong,
];
$stores = [];
$undatedAll = (string)($_GET['undated'] ?? '') === 'all';
$undated = ['count' => 0, 'rows' => []];
$notice = '';
$error = '';

if ($ready && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'snooze') {
        $actor = bakery_current_user();
        $actorId = (int)($actor['id'] ?? 0);
        $snoozed = bakery_sales_queue_snooze($db, (int)($_POST['lead_id'] ?? 0), $actorId, $salesToday);
        if (!empty($snoozed['ok'])) {
            header('Location: ' . BASE_URL . 'sales_home.php?snoozed=1');
            exit;
        }
        $error = bakery_sales_leads_error_text((string)($snoozed['error'] ?? 'save_failed'));
    }
}

if ((string)($_GET['snoozed'] ?? '') === '1') {
    $notice = bakery_t('sales_home.snoozed');
}

if ($ready) {
    $signupsWaiting = bakery_lead_signup_waiting($db);
    $plan = bakery_sales_queue_plan($db, $salesToday, $showLong, $longLimit);
    $stores = bakery_sales_accounts_rows($db, $salesToday);
    $undated = bakery_sales_queue_undated($db, $undatedAll ? 0 : 10);
    if ($queryText !== '') {
        $searchHits = bakery_sales_home_search($db, $queryText);
    }
}

$salesPublicId = static function (array $row): string {
    $external = trim((string)($row['external_id'] ?? ''));
    return $external !== '' ? $external : (string)(int)($row['id'] ?? 0);
};
$salesText = static function (string $value): string {
    return bakery_sales_leads_h($value);
};
// Queue rows show the last note through bakery_sales_leads_localize_note().

$page_title = bakery_t('page.sales_home');
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
?>
<div class="sales-home" data-sales-home="1">
    <h1><?php echo $salesText(bakery_t('page.sales_home')); ?></h1>
    <p class="sales-home__intro"><?php echo $salesText(bakery_t('sales_home.intro_plan')); ?></p>
    <?php if (!$ready): ?>
        <p class="sales-home__empty" role="alert"><?php echo $salesText(bakery_t('leads.schema_missing')); ?></p>
    <?php else: ?>
        <?php if ($notice !== ''): ?>
            <p class="sales-home__banner" role="status"><?php echo $salesText($notice); ?></p>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <p class="sales-home__empty" role="alert"><?php echo $salesText($error); ?></p>
        <?php endif; ?>
        <a class="sales-home__add" data-sales-add="1" href="<?php echo $salesText(BASE_URL . 'leads.php?lead=new'); ?>"><?php echo $salesText(bakery_t('sales_home.add')); ?></a>
        <?php
        bakery_sales_search_render(
            BASE_URL . 'sales_home.php',
            $queryText,
            $searchHits,
            'sales-home-q'
        );
        ?>
        <?php if ($signupsWaiting !== []): ?>
            <section class="sales-signup-waiting" data-signup-waiting="1">
                <h2><?php echo $salesText(bakery_t(bakery_user_is_sales() ? 'signup.sales_waiting_title' : 'signup.waiting_title')); ?> (<?php echo count($signupsWaiting); ?>)</h2>
                <ul class="sales-home__hits">
                    <?php foreach ($signupsWaiting as $waitingRow): ?>
                        <?php
                        $waitingKey = trim((string)($waitingRow['external_id'] ?? ''));
                        if ($waitingKey === '') {
                            $waitingKey = (string)(int)$waitingRow['lead_id'];
                        }
                        ?>
                        <li>
                            <a href="<?php echo $salesText(BASE_URL . 'leads.php?lead=' . rawurlencode($waitingKey) . '&from=home#signup'); ?>">
                                <?php echo $salesText((string)$waitingRow['name']); ?>
                                <span><?php echo $salesText(bakery_lead_signup_date_label((string)$waitingRow['completed_at'])); ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
        <?php bakery_sales_queue_render($plan, $salesToday, bakery_csrf_field()); ?>
        <?php bakery_sales_queue_render_undated($undated, $undatedAll); ?>
        <?php bakery_sales_accounts_render($stores); ?>
        <section data-sales-pipeline="1">
            <h2><?php echo $salesText(bakery_t('sales_home.pipeline')); ?></h2>
            <p class="sales-home__more"><a href="<?php echo $salesText(BASE_URL); ?>leads.php?view=pipeline"><?php echo $salesText(bakery_t('pipeline.all')); ?></a></p>
        </section>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/includes/ui.php'; echo bakery_ui_script_tag(); ?>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
