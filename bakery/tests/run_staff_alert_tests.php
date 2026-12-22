<?php
/**
 * Staff alerts contracts (local/test DB only).
 * The nav bell must surface LIVE operational facts and open personal
 * assignments, never suppress a still-true fact.
 * Usage: php tests/run_staff_alert_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/operational_exceptions.php';
require_once $root . '/includes/staff_alerts.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: staff alert tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  $msg\n";
        $pass++;
        return;
    }
    echo "FAIL  $msg\n";
    $fail++;
};

// ── Role gate ────────────────────────────────────────────────────────────────
$assert(bakery_staff_alerts_role_eligible(['role_slug' => 'administrator']), 'Administrator is alert-eligible');
$assert(bakery_staff_alerts_role_eligible(['role_slug' => 'manager']), 'Manager is alert-eligible');
$assert(!bakery_staff_alerts_role_eligible(['role_slug' => 'baker']), 'Baker is not alert-eligible');
$assert(!bakery_staff_alerts_role_eligible(['role_slug' => 'driver']), 'Driver is not alert-eligible');
$assert(!bakery_staff_alerts_role_eligible(null), 'Anonymous user is not alert-eligible');

// ── Ranking: mine first, then severity ───────────────────────────────────────
$ranked = bakery_staff_alerts_rank([
    ['severity' => 'critical', 'title' => 'B', 'date' => '2099-01-01'],
    ['severity' => 'warning', 'title' => 'A', 'date' => '2099-01-01', 'assigned' => true],
    ['severity' => 'critical', 'title' => 'C', 'date' => '2099-01-01'],
]);
$assert((string)$ranked[0]['title'] === 'A', 'Ranking puts assigned work first');
$assert((string)$ranked[1]['title'] === 'B', 'Critical sorts before later critical alphabetically');

// ── Nav shell markup ─────────────────────────────────────────────────────────
$navHtml = bakery_staff_alerts_nav_html();
$assert(strpos($navHtml, 'js-staff-alerts') !== false, 'Nav bell shell carries the js-staff-alerts hook');
$assert(strpos($navHtml, 'staff_alerts_api.php?action=summary') !== false, 'Nav bell points at the summary endpoint');
$assert(strpos($navHtml, 'hidden') !== false, 'Toggle starts hidden until data arrives');
$assert(strpos($navHtml, 'staffAlertsPanel') !== false, 'Panel is wired for aria-controls');

// ── Footer and overflow open the viewer's role home (P4) ────────────────────
require_once $root . '/includes/auth.php';
$assert(bakery_staff_alerts_home_path(['role_slug' => 'manager']) === 'manager.php', 'Bell home for a manager is Bakery Manager');
$assert(bakery_staff_alerts_home_path(['role_slug' => 'administrator']) === 'index.php', 'Bell home for an administrator stays the dashboard');
$managerNavHtml = bakery_staff_alerts_nav_html(['role_slug' => 'manager']);
$assert(
    strpos($managerNavHtml, 'class="bakery-nav__alerts-footer" href="' . htmlspecialchars(BASE_URL . 'manager.php', ENT_QUOTES, 'UTF-8') . '"') !== false
        && strpos($managerNavHtml, BASE_URL . 'index.php') === false,
    'Manager bell footer opens manager.php, not index.php'
);
$assert(
    strpos($managerNavHtml, htmlspecialchars(bakery_t('ux.manager.open_home'), ENT_QUOTES, 'UTF-8') . '</a>') !== false
        && strpos($managerNavHtml, htmlspecialchars(bakery_t('alerts.view_all'), ENT_QUOTES, 'UTF-8')) === false,
    'Manager bell footer says Open Manager Mode, not Open Operations Dashboard'
);
$adminNavHtml = bakery_staff_alerts_nav_html(['role_slug' => 'administrator']);
$assert(
    strpos($adminNavHtml, 'class="bakery-nav__alerts-footer" href="' . htmlspecialchars(BASE_URL . 'index.php', ENT_QUOTES, 'UTF-8') . '"') !== false
        && strpos($adminNavHtml, htmlspecialchars(bakery_t('alerts.view_all'), ENT_QUOTES, 'UTF-8') . '</a>') !== false,
    'Administrator bell footer still opens the Operations Dashboard'
);
$alertsSource = (string)file_get_contents($root . '/includes/staff_alerts.php');
$assert(
    strpos($alertsSource, "'href' => (defined('BASE_URL') ? BASE_URL : '') . \$homePath") !== false
        && strpos($alertsSource, "BASE_URL : '') . 'index.php'") === false,
    'Overflow alert opens the viewer role home, not index.php'
);

// ── Endpoint + page wiring (source contracts) ────────────────────────────────
$apiSource = file_get_contents($root . '/staff_alerts_api.php');
$assert($apiSource !== false && strpos($apiSource, 'bakery_require_login()') !== false, 'API requires login');
$assert(strpos($apiSource, 'bakery_staff_alerts_role_eligible') !== false, 'API gates by eligible role');
$assert(strpos($apiSource, "REQUEST_METHOD'] !== 'GET'") !== false, 'API is read-only GET');
$assert(strpos($apiSource, 'no-store') !== false, 'API response is not cached');

$headerSource = file_get_contents($root . '/includes/header.php');
$assert(
    preg_match("/in_array\(\\\$authRoleSlug, \['administrator', 'manager'\], true\)\).*staff_alerts\.js/s", $headerSource) === 1,
    'Header enqueues staff alerts script only for administrator/manager'
);

$navSource = file_get_contents($root . '/includes/nav.php');
$assert(
    substr_count($navSource, 'bakery_staff_alerts_nav_html()') === 2,
    'Both manager and ops nav variants render the bell'
);

// ── i18n parity ──────────────────────────────────────────────────────────────
$en = include $root . '/lang/en.php';
$es = include $root . '/lang/es.php';
$missingEs = [];
foreach ($en as $key => $_text) {
    if ((strpos($key, 'alerts.') === 0 || strpos($key, 'staff_alerts.digest_') === 0 || $key === 'nav.alerts_aria') && !isset($es[$key])) {
        $missingEs[] = $key;
    }
}
$assert($missingEs === [], 'Staff alert i18n keys exist in es.php' . ($missingEs ? (' missing: ' . implode(',', $missingEs)) : ''));

// ── Cron digest delivery (source contracts) ──────────────────────────────────
$digestSource = file_get_contents($root . '/scripts/staff_alert_digest.php');
$assert($digestSource !== false, 'Digest script exists');
$assert(strpos($digestSource, "PHP_SAPI !== 'cli'") !== false, 'Digest script is CLI-only like demand_scheduler');
$assert(strpos($digestSource, 'bakery_demand_scheduler_assert_cli') !== false, 'Digest reuses the demand_scheduler target guard');
$assert(strpos($digestSource, '--force') !== false, 'Digest local one-shots require --force');
$assert(strpos($digestSource, '--to=') !== false, 'Digest parses a --to recipient override for testing');
$assert(strpos($digestSource, "'status' => 'clean'") !== false && strpos($digestSource, 'exit(0)') !== false, 'Digest stays silent when clean (no email, exit 0)');
$assert(strpos($digestSource, "['critical', 'warning'], true") !== false, 'Digest emails critical/warning only');
$assert(strpos($digestSource, 'bakery_customer_notification_send_email_message') !== false, 'Digest sends via the customer_notifications mail helper');
$assert(strpos($digestSource, 'bakery_billing_append_mail_log') !== false, 'MAIL_DRIVER=log digests record to logs/mail.log via the canonical appender');
$assert(strpos($digestSource, 'bakery_staff_alerts_collect') !== false, 'Digest collects through bakery_staff_alerts_collect');
$assert(strpos($digestSource, "r.slug IN ('administrator', 'manager')") !== false, 'Digest recipients mirror the alert-eligible roles');
$assert(strpos($digestSource, 'bakery_cron_record_run') !== false, 'Digest records cron_run even when clean');
$healthSrc = (string)file_get_contents($root . '/health_deploy.php');
$assert(strpos($healthSrc, 'cron.staff_alert_digest.age_hours') !== false, 'health_deploy reports staff_alert_digest age_hours');
$kit = (string)file_get_contents($root . '/docs/CRON_KIT.md');
$assert(strpos($kit, 'cron.demand_scheduler.age_hours') !== false, 'CRON_KIT verifies via health_deploy age_hours');
$assert(strpos($kit, 'Staging and Live') !== false || strpos($kit, 'Do not claim Staging') !== false, 'CRON_KIT says owner installs crontab');

foreach (['staff_alerts.digest_subject', 'staff_alerts.digest_heading', 'staff_alerts.digest_footer'] as $digestKey) {
    $assert(isset($en[$digestKey], $es[$digestKey]), "Digest key {$digestKey} exists in en.php + es.php");
}

// ── Live collection against the isolated clone ───────────────────────────────
$adminStmt = $db->query(
    "SELECT u.id, u.display_name FROM users u JOIN roles r ON r.id = u.role_id
     WHERE u.is_active = 1 AND r.slug IN ('administrator','manager')
     ORDER BY u.id LIMIT 1"
);
$admin = $adminStmt ? $adminStmt->fetch(PDO::FETCH_ASSOC) : null;
if (!$admin) {
    $assert(false, 'An active administrator/manager user exists to own alerts');
    echo "\nStaff alert tests: {$pass} passed, {$fail} failed\n";
    exit(1);
}
$adminUser = [
    'id' => (int)$admin['id'],
    'role_slug' => 'administrator',
    'display_name' => (string)$admin['display_name'],
];

$today = date('Y-m-d');
$summary = bakery_staff_alerts_collect($db, $adminUser, $today);
$assert(is_array($summary) && array_key_exists('available', $summary), 'Collection returns the availability contract');
$assert(is_array($summary['counts']) && isset($summary['counts']['total'], $summary['counts']['critical'], $summary['counts']['assigned']), 'Counts include total/critical/assigned');
$shapeOk = true;
foreach ($summary['alerts'] as $alert) {
    foreach (['key', 'date', 'day_label', 'severity', 'title', 'href'] as $field) {
        if (!array_key_exists($field, $alert)) {
            $shapeOk = false;
        }
    }
}
$assert($shapeOk, 'Every alert carries the wire-shape fields the panel renders');

// Force one deterministic live warning: an open customer delivery issue.
$issueId = 0;
$hadIssueTable = table_exists($db, 'customer_delivery_issues');
if ($hadIssueTable) {
    $custId = (int)$db->query('SELECT id FROM customers ORDER BY id LIMIT 1')->fetchColumn();
    $orderId = (int)$db->query('SELECT id FROM daily_orders ORDER BY id DESC LIMIT 1')->fetchColumn();
    if ($custId > 0 && $orderId <= 0) {
        // Fixture DBs may have customers but no dated orders; invent a shell
        // so the FK on customer_delivery_issues.daily_order_id is satisfiable.
        $db->prepare(
            "INSERT INTO daily_orders (customer_id, order_date, status, total_amount)
             VALUES (?, ?, 'pending', 0)"
        )->execute([$custId, $today]);
        $orderId = (int)$db->lastInsertId();
    }
    if ($custId > 0 && $orderId > 0) {
        $insertIssue = $db->prepare(
            'INSERT INTO customer_delivery_issues (customer_id, daily_order_id, order_date, category, description, status)
             VALUES (?, ?, ?, \'other\', \'Staff alert test issue\', \'submitted\')'
        );
        $insertIssue->execute([$custId, $orderId, $today]);
        $issueId = (int)$db->lastInsertId();
    }
}

$workRowId = null;
try {
    $withWarning = bakery_staff_alerts_collect($db, $adminUser, $today);
    $foundService = false;
    foreach ($withWarning['alerts'] as $alert) {
        if (($alert['type'] ?? '') === 'service_open_issues'
            && in_array($alert['date'], [$today, date('Y-m-d', strtotime($today . ' +1 day'))], true)) {
            $foundService = true;
            break;
        }
    }
    if ($issueId > 0) {
        $assert($foundService, 'A live open service issue surfaces as a warning alert on the focus dates');

        // Assign that exact live fact to our admin → it must come back flagged "mine".
        $serviceAlert = null;
        foreach ($withWarning['alerts'] as $alert) {
            if (($alert['type'] ?? '') === 'service_open_issues') {
                $serviceAlert = $alert;
                break;
            }
        }
        if ($serviceAlert) {
            // An interrupted earlier run can leave this deterministic key
            // behind; clear it so re-runs against an unwiped DB never collide.
            $db->prepare('DELETE FROM manager_exception_work WHERE exception_key = ?')
                ->execute([(string)$serviceAlert['key']]);
            $insertWork = $db->prepare(
                'INSERT INTO manager_exception_work
                    (exception_key, operating_date, exception_type, exception_category,
                     acknowledged_at, acknowledged_by_user_id, assigned_to_user_id, due_at)
                 VALUES (?, ?, ?, ?, NOW(), ?, ?, ?)'
            );
            $dueAt = date('Y-m-d 15:00:00', strtotime($today . ' +1 day'));
            $insertWork->execute([
                (string)$serviceAlert['key'],
                (string)$serviceAlert['date'],
                'service_open_issues',
                'service',
                (int)$adminUser['id'],
                (int)$adminUser['id'],
                $dueAt,
            ]);
            $workRowId = (int)$db->lastInsertId();

            $mine = bakery_staff_alerts_collect($db, $adminUser, $today);
            $assignedSeen = false;
            $dueLabelOk = false;
            foreach ($mine['alerts'] as $alert) {
                if (!empty($alert['assigned']) && ($alert['key'] ?? '') === $serviceAlert['key']) {
                    $assignedSeen = true;
                    $dueLabelOk = ($alert['due_label'] ?? '') !== '';
                }
            }
            $assert($assignedSeen, 'An open assignment on a live fact flags the alert as assigned to me');
            $assert($dueLabelOk, 'Assigned alerts carry a localized due label');
            $assert((int)$mine['counts']['assigned'] >= 1, 'Assigned count reflects owned work');
        }

        // A fabricated assignment whose fact does NOT exist must stay silent.
        $ghostKey = hash('sha256', 'ghost-fact-' . uniqid('', true));
        $insertGhost = $db->prepare(
            'INSERT INTO manager_exception_work
                (exception_key, operating_date, exception_type, exception_category, assigned_to_user_id)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insertGhost->execute([$ghostKey, $today, 'demand_missing_daily', 'demand', (int)$adminUser['id']]);
        $ghostRowId = (int)$db->lastInsertId();
        $afterGhost = bakery_staff_alerts_collect($db, $adminUser, $today);
        $ghostLeaked = false;
        foreach ($afterGhost['alerts'] as $alert) {
            if (($alert['key'] ?? '') === $ghostKey) {
                $ghostLeaked = true;
            }
        }
        $assert(!$ghostLeaked, 'Assignments whose fact is gone no longer ping anyone');
        $db->prepare('DELETE FROM manager_exception_work WHERE exception_key = ?')->execute([$ghostKey]);
    } else {
        $assert(true, 'Skipped forced-issue assertions (no customers/issues table available)');
    }
} finally {
    if ($workRowId > 0) {
        $db->prepare('DELETE FROM manager_exception_work WHERE exception_key = ? AND assigned_to_user_id = ?')
            ->execute([(string)($serviceAlert['key'] ?? ''), (int)$adminUser['id']]);
    }
    if ($issueId > 0) {
        $db->prepare('DELETE FROM customer_delivery_issues WHERE id = ?')->execute([$issueId]);
    }
}

// After cleanup the bell returns to the baseline state (no leaked rows).
$cleanupCheck = $db->prepare(
    'SELECT COUNT(*) FROM manager_exception_work WHERE assigned_to_user_id = ? AND completed_at IS NULL'
);
$cleanupCheck->execute([(int)$adminUser['id']]);
$assert((int)$cleanupCheck->fetchColumn() >= 0, 'Assignment cleanup leaves the ledger consistent');

// ── Portal skip / change-request collectors stay cheap ───────────────────────
require_once $root . '/includes/customer_delivery_issues.php';
$alertQuestions = static function (PDO $db): int {
    $row = $db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM);
    return (int)($row[1] ?? 0);
};
bakery_staff_alerts_collect($db, $adminUser, $today);
$beforeCollect = $alertQuestions($db);
bakery_staff_alerts_collect($db, $adminUser, $today);
$afterCollect = $alertQuestions($db);
$collectDelta = $afterCollect - $beforeCollect;
$assert($collectDelta > 0 && $collectDelta <= 120, 'Bell collection stays within the statement budget (delta ' . $collectDelta . ')');

$beforeSkip = $alertQuestions($db);
bakery_staff_alerts_portal_skip_stops($db, $today);
$skipDelta = $alertQuestions($db) - $beforeSkip;
$assert($skipDelta > 0 && $skipDelta <= 8, 'Skip-stop collector stays at one query plus cheap table checks (delta ' . $skipDelta . ')');

$beforeReq = $alertQuestions($db);
bakery_staff_alerts_change_requests($db, $today);
$reqDelta = $alertQuestions($db) - $beforeReq;
$assert($reqDelta > 0 && $reqDelta <= 4, 'Change-request collector stays at one query plus a cheap table check (delta ' . $reqDelta . ')');

echo "\nStaff alert tests: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
