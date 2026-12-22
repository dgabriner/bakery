<?php
/**
 * Texting Command Center — every SMS on one screen, several views.
 *
 * Inbox (customer / test / general), activity feed, delivery health, and ops.
 * Sends go through bakery_text_send() only. The API stays read-only.
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/text_comms.php';
require_once __DIR__ . '/includes/text_comms_media.php';
require_once __DIR__ . '/includes/customer_notifications.php';
require_once __DIR__ . '/includes/ui.php';

bakery_require_role(['administrator', 'manager']);

$user = bakery_current_user();
$today = date('Y-m-d');

$view = strtolower(trim((string)($_REQUEST['view'] ?? 'inbox')));
if (!in_array($view, bakery_text_views(), true)) {
    $view = 'inbox';
}
$laneFilter = strtolower(trim((string)($_REQUEST['lane'] ?? 'all')));
if ($laneFilter !== 'all' && !in_array($laneFilter, bakery_text_lanes(), true)) {
    $laneFilter = 'all';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'sync') {
    bakery_require_csrf();
    $days = max(1, min(180, (int)($_POST['days'] ?? 30)));
    $returnView = in_array($view, bakery_text_views(), true) ? $view : 'inbox';
    if (!bakery_text_messages_ready($db)) {
        safe_redirect('text_comms.php?error=unavailable&view=' . urlencode($returnView));
    }
    if (!twilio_is_configured()) {
        safe_redirect('text_comms.php?sync_error=not_configured&view=' . urlencode($returnView));
    }
    $result = bakery_text_sync_history($db, $days);
    safe_redirect('text_comms.php?sync=1'
        . '&found=' . (int)$result['found']
        . '&inserted=' . (int)$result['inserted']
        . '&updated=' . (int)$result['updated']
        . '&skipped=' . (int)$result['skipped']
        . '&view=' . urlencode($returnView));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'send') {
    bakery_require_csrf();

    $manualTo = trim((string)($_POST['to_manual'] ?? ''));
    $customerChoice = trim((string)($_POST['to_customer'] ?? ''));
    $to = $manualTo !== '' ? $manualTo : $customerChoice;
    $body = trim((string)($_POST['body'] ?? ''));
    if (mb_strlen($body) > 1600) {
        $body = mb_substr($body, 0, 1600);
    }
    $date = trim((string)($_POST['date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = $today;
    }
    $purpose = strtolower(trim((string)($_POST['purpose'] ?? 'customer')));
    $contextType = bakery_text_context_from_purpose($purpose);
    $returnPhone = bakery_text_normalize_phone($to);
    $returnView = in_array($view, bakery_text_views(), true) ? $view : 'inbox';

    if (!bakery_text_messages_ready($db)) {
        safe_redirect('text_comms.php?error=unavailable&view=' . urlencode($returnView));
    }

    $result = bakery_text_send($db, $to, $body, [
        'staff_user_id' => (int)($user['id'] ?? 0),
        'context_type' => $contextType,
        'operating_date' => $date,
    ]);

    $qs = 'date=' . urlencode($date)
        . '&phone=' . urlencode($returnPhone)
        . '&view=' . urlencode($returnView)
        . '&lane=' . urlencode($laneFilter);
    if ($result['ok']) {
        safe_redirect('text_comms.php?' . $qs . '&sent=1');
    }
    if (!empty($result['recorded_only']) || !empty($result['recorded_only'])) {
        safe_redirect('text_comms.php?' . $qs . '&recorded=1');
    }
    $errorCode = 'send_failed';
    if (in_array($result['error'], ['missing_to', 'missing_to'], true)) {
        $errorCode = 'missing_to';
    } elseif (in_array($result['error'], ['missing_body', 'missing_body'], true)) {
        $errorCode = 'missing_body';
    }
    safe_redirect('text_comms.php?' . $qs . '&error=' . $errorCode);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'survey_send') {
    bakery_require_csrf();

    $returnView = 'surveys';
    if (!bakery_text_messages_ready($db)) {
        safe_redirect('text_comms.php?error=unavailable&view=' . urlencode($returnView));
    }

    require_once __DIR__ . '/includes/surveys.php';
    if (!bakery_surveys_ready($db)) {
        safe_redirect('text_comms.php?error=survey_tables&view=' . urlencode($returnView));
    }

    try {
        $kind = (string)($_POST['survey_kind'] ?? 'route_review');
        $driverId = (int)($_POST['driver_id'] ?? 0);
        $deliveryDate = trim((string)($_POST['date'] ?? ''));
        if ($deliveryDate === $today) {
            bakery_survey_dual_hub_links($db, 0, $today, (int)($user['id'] ?? 0));
        }
        if ($kind === 'store_verify' && $driverId <= 0) {
            $survey = bakery_survey_ensure_store_verify(
                $db,
                0,
                $deliveryDate,
                (int)($user['id'] ?? 0)
            );
        } elseif ($kind === 'route_order') {
            $survey = bakery_survey_ensure_route_order(
                $db,
                $driverId > 0 ? $driverId : 0,
                $deliveryDate,
                (int)($user['id'] ?? 0)
            );
        } else {
            $survey = bakery_survey_create($db, [
                'mode' => (string)($_POST['survey_mode'] ?? 'link'),
                'kind' => $kind,
                'audience' => (string)($_POST['survey_audience'] ?? 'driver'),
                'driver_id' => $driverId,
                'target_phone' => trim((string)($_POST['to_manual'] ?? '')),
                'question' => (string)($_POST['question'] ?? ''),
                'title' => trim((string)($_POST['title'] ?? '')),
                'questions' => isset($_POST['q_text']) && is_array($_POST['q_text']) ? bakery_survey_collect_questions_from_post($_POST) : [],
                'delivery_date' => $deliveryDate,
                'created_by' => (int)($user['id'] ?? 0),
            ]);
        }
        $result = bakery_survey_send($db, $survey, (int)($user['id'] ?? 0));
        $flag = !empty($result['send']['ok']) ? 'sent' : (!empty($result['send']['recorded_only']) ? 'recorded' : 'error');
        safe_redirect('text_comms.php?view=surveys&survey=' . urlencode($flag)
            . '&token=' . urlencode((string)$survey['token']));
    } catch (Throwable $e) {
        error_log('survey_send: ' . $e->getMessage());
        safe_redirect('text_comms.php?view=surveys&survey=invalid&reason=' . urlencode($e->getMessage()));
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'create_today_link') {
    bakery_require_csrf();
    bakery_require_role(['administrator', 'manager']);
    require_once __DIR__ . '/includes/surveys.php';
    if (!bakery_surveys_ready($db)) {
        safe_redirect('text_comms.php?error=survey_tables&view=surveys');
    }
    try {
        bakery_survey_dual_hub_links($db, 0, $today, (int)($user['id'] ?? 0));
    } catch (Throwable $e) {
        error_log('create today link: ' . $e->getMessage());
        safe_redirect('text_comms.php?view=surveys&survey=invalid&reason=' . urlencode($e->getMessage()));
    }
    safe_redirect('text_comms.php?view=surveys');
}

$page_title = (string)bakery_t('page.text_comms');
if ($view === 'surveys') {
    $page_title = (string)bakery_t('page.survey_center');
}

$date = trim((string)($_GET['date'] ?? $today));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = $today;
}
$selectedPhone = trim((string)($_GET['phone'] ?? ''));

$tablesReady = bakery_text_messages_ready($db);
$liveReady = twilio_is_configured();
$credsSane = twilio_credentials_look_sane();

$summary = $tablesReady
    ? bakery_text_summary($db, $date)
    : [
        'available' => false,
        'counts' => ['outbound' => 0, 'sent' => 0, 'delivered' => 0, 'failed' => 0, 'logged' => 0, 'received' => 0, 'unread' => 0],
        'lanes' => ['customer' => 0, 'test' => 0, 'general' => 0],
    ];

$conversations = $tablesReady ? bakery_text_conversations($db, 14)['conversations'] : [];
if ($laneFilter !== 'all') {
    $conversations = array_values(array_filter($conversations, static function (array $c) use ($laneFilter): bool {
        return (string)($c['lane'] ?? 'general') === $laneFilter;
    }));
}

$thread = [];
if ($tablesReady && $selectedPhone !== '') {
    $threadData = bakery_text_thread($db, $selectedPhone, true);
    $thread = $threadData['messages'];
    if (count($thread) > 200) {
        $thread = array_slice($thread, -200);
    }
    $selectedPhone = bakery_text_normalize_phone($selectedPhone);
}

$feed = ($tablesReady && $view === 'feed') ? bakery_text_feed($db, 14, 200)['messages'] : [];
$delivery = ($tablesReady && $view === 'delivery')
    ? bakery_text_delivery($db, 14)
    : ['failed' => [], 'in_flight' => [], 'logged' => []];
$ops = ($tablesReady && $view === 'ops')
    ? bakery_text_ops_snapshot($db, $date)
    : ['lanes' => ['customer' => 0, 'test' => 0, 'general' => 0], 'lanes_window' => ['customer' => 0, 'test' => 0, 'general' => 0], 'contexts' => [], 'from_number' => '', 'live' => false];

$surveysReady = false;
$surveyRows = [];
$driverChoices = [];
$surveyDetail = null;
$surveyDetailRow = null;
$surveyInteractions = ['opens' => 0, 'submits' => 0, 'rows' => []];
$surveyInteractionsFeed = [];
$surveyPanel = trim((string)($_GET['panel'] ?? ''));
$surveyComposerDate = $date;
$surveyCoverage = [
    'delivery_date' => $date,
    'hq_url' => '',
    'hq_token' => '',
    'drivers' => [],
    'unassigned' => [],
    'empty_drivers' => [],
    'today_date' => $today,
    'today_verify_url' => '',
    'today_order_url' => '',
];
if ($view === 'surveys') {
    require_once __DIR__ . '/includes/surveys.php';
    $surveysReady = bakery_surveys_ready($db);
    if (function_exists('bakery_survey_center_date')) {
        $weekdays = function_exists('bakery_survey_delivery_weekdays')
            ? bakery_survey_delivery_weekdays($db)
            : [1, 2, 3, 4, 5, 6];
        $requestedSurveyDate = array_key_exists('date', $_GET) ? trim((string)$_GET['date']) : '';
        $surveyComposerDate = bakery_survey_center_date($requestedSurveyDate, $today, $weekdays);
    }
    if ($surveysReady) {
        $surveyRows = $db->query(
            'SELECT s.*,
                d.name AS driver_name,
                (SELECT COUNT(*) FROM survey_responses sr WHERE sr.survey_id = s.id AND sr.action <> \'sent\') AS response_count
             FROM surveys s
             LEFT JOIN drivers d ON d.id = s.driver_id
             ORDER BY s.id DESC LIMIT 50'
        )->fetchAll(PDO::FETCH_ASSOC);
        $driverChoices = bakery_survey_driver_choices($db);

        if ((string)($_GET['sid'] ?? '') !== '') {
            $sid = (int)$_GET['sid'];
            foreach ($surveyRows as $row) {
                if ((int)$row['id'] === $sid) {
                    $surveyDetailRow = $row;
                    break;
                }
            }
            if ($surveyDetailRow) {
                $surveyDetail = bakery_survey_results($db, $sid);
                if (function_exists('bakery_survey_interactions_for_survey')) {
                    $surveyInteractions = bakery_survey_interactions_for_survey($db, $sid);
                }
            }
        }

        if ($surveyPanel === 'interactions' && function_exists('bakery_survey_interactions_recent')) {
            $surveyInteractionsFeed = bakery_survey_interactions_recent($db, 80);
        }

        // Coverage radar: next delivery day — Step 1 lock stores + Step 2 set order.
        try {
            $coverageDate = $surveyComposerDate;
            $hqGroups = bakery_survey_store_verify_hq_data($db, $coverageDate);
            $hqHub = bakery_survey_dual_hub_existing($db, 0, $coverageDate);
            $driverLinks = [];
            foreach ($hqGroups as $group) {
                $gid = (int)($group['driver_id'] ?? 0);
                if ($gid <= 0) {
                    continue;
                }
                $hub = bakery_survey_dual_hub_existing($db, $gid, $coverageDate);
                $driverLinks[] = [
                    'driver_id' => $gid,
                    'driver_name' => (string)($group['driver_name'] ?? ''),
                    'assigned_count' => count($group['assigned'] ?? []),
                    'verify_url' => $hub['verify_url'],
                    'order_url' => $hub['order_url'],
                    // Back-compat keys used by older markup/tests.
                    'token' => $hub['verify_token'],
                    'url' => $hub['verify_url'],
                ];
            }
            $todayHub = bakery_survey_dual_hub_existing($db, 0, $today);
            $surveyCoverage = [
                'delivery_date' => $coverageDate,
                'hq_token' => $hqHub['verify_token'],
                'hq_url' => $hqHub['verify_url'],
                'hq_verify_url' => $hqHub['verify_url'],
                'hq_order_url' => $hqHub['order_url'],
                'drivers' => $driverLinks,
                'unassigned' => bakery_unassigned_for_date($db, $coverageDate),
                'empty_drivers' => bakery_survey_store_verify_empty_drivers($hqGroups),
                'today_date' => $today,
                'today_verify_url' => (string)($todayHub['verify_url'] ?? ''),
                'today_order_url' => (string)($todayHub['order_url'] ?? ''),
            ];
        } catch (Throwable $e) {
            error_log('survey coverage board: ' . $e->getMessage());
        }
    }
}

$composeCustomers = [];
try {
    $stmt = $db->query(
        "SELECT id, name, COALESCE(NULLIF(phone,''), NULLIF(portal_phone,''), NULLIF(delivery_contact_phone,''), NULLIF(ordering_contact_phone,'')) AS phone
         FROM customers
         WHERE is_active = 1
           AND COALESCE(NULLIF(phone,''), NULLIF(portal_phone,''), NULLIF(delivery_contact_phone,''), NULLIF(ordering_contact_phone,'')) <> ''
         ORDER BY name"
    );
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $normalized = bakery_text_normalize_phone((string)$row['phone']);
        if ($normalized !== '') {
            $composeCustomers[] = ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'phone' => $normalized];
        }
    }
} catch (Throwable $e) {
    error_log('text comms compose targets: ' . $e->getMessage());
}
$selectedCustomerId = 0;
foreach ($composeCustomers as $c) {
    if ($selectedPhone !== '' && bakery_text_phone_tail($c['phone']) === bakery_text_phone_tail($selectedPhone)) {
        $selectedCustomerId = $c['id'];
        break;
    }
}

$noticeHealth = bakery_customer_notice_health($db);

$banner = '';
if (isset($_GET['sync'])) {
    $syncMsg = (string)bakery_t('texts.sync_done', [
        'found' => (string)max(0, (int)($_GET['found'] ?? 0)),
        'inserted' => (string)max(0, (int)($_GET['inserted'] ?? 0)),
        'updated' => (string)max(0, (int)($_GET['updated'] ?? 0)),
    ]);
    $banner = '<div class="tc-banner tc-banner-ok">' . htmlspecialchars($syncMsg, ENT_QUOTES, 'UTF-8') . '</div>';
} elseif (isset($_GET['sync_error'])) {
    $banner = '<div class="tc-banner tc-banner-error">' . htmlspecialchars((string)bakery_t('texts.sync_not_configured'), ENT_QUOTES, 'UTF-8') . '</div>';
} elseif (isset($_GET['sent'])) {
    $banner = '<div class="tc-banner tc-banner-ok">' . htmlspecialchars((string)bakery_t('texts.sent_ok'), ENT_QUOTES, 'UTF-8') . '</div>';
} elseif (isset($_GET['recorded'])) {
    $banner = '<div class="tc-banner tc-banner-warn">' . htmlspecialchars((string)bakery_t('texts.recorded_only'), ENT_QUOTES, 'UTF-8') . '</div>';
} elseif (isset($_GET['error'])) {
    $errorKeyMap = [
        'missing_to' => 'texts.error_missing_to',
        'missing_body' => 'texts.error_missing_body',
        'unavailable' => 'texts.unavailable_table',
        'send_failed' => 'texts.send_failed',
        'survey_tables' => 'texts.surveys_unavailable',
    ];
    $errorKey = $errorKeyMap[(string)$_GET['error']] ?? 'texts.send_failed';
    $banner = '<div class="tc-banner tc-banner-error">' . htmlspecialchars((string)bakery_t($errorKey), ENT_QUOTES, 'UTF-8') . '</div>';
}

if (isset($_GET['survey'])) {
    $surveyFlag = (string)$_GET['survey'];
    if ($surveyFlag === 'sent') {
        $banner .= '<div class="tc-banner tc-banner-ok">' . htmlspecialchars((string)bakery_t('texts.survey_sent_ok'), ENT_QUOTES, 'UTF-8') . '</div>';
    } elseif ($surveyFlag === 'recorded') {
        $banner .= '<div class="tc-banner tc-banner-warn">' . htmlspecialchars((string)bakery_t('texts.survey_sent_recorded'), ENT_QUOTES, 'UTF-8') . '</div>';
    } elseif ($surveyFlag === 'closed') {
        $banner .= '<div class="tc-banner tc-banner-ok">' . htmlspecialchars((string)bakery_t('texts.survey_closed_ok'), ENT_QUOTES, 'UTF-8') . '</div>';
    } elseif ($surveyFlag === 'invalid') {
        $reason = trim((string)($_GET['reason'] ?? ''));
        $msg = (string)bakery_t('texts.survey_send_invalid');
        if ($reason !== '') {
            $msg .= ' (' . $reason . ')';
        }
        $banner .= '<div class="tc-banner tc-banner-error">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div>';
    }
}

function bakery_text_status_label_key(string $direction, string $status): string
{
    if ($direction === 'inbound') {
        return 'texts.status_received';
    }
    switch ($status) {
        case 'delivered': return 'texts.status_delivered';
        case 'failed':
        case 'undelivered': return 'texts.status_failed';
        case 'logged': return 'texts.not_connected';
        default: return 'texts.status_sent';
    }
}

/** Render stored MMS media for a ledger row: inline thumbnails + full-size links. */
function bakery_text_media_thumbs(array $msg): string
{
    $id = (int)($msg['id'] ?? 0);
    if ($id <= 0 || !defined('BASE_URL')) {
        return '';
    }
    $media = bakery_text_media_decode((string)($msg['media_json'] ?? ''));
    if ($media === []) {
        // Row knows media exists (e.g. synced before download finished) but no
        // local files yet — say so instead of pretending.
        if ((int)($msg['media_count'] ?? 0) > 0) {
            return '<div class="tc-media"><span class="tc-hint">'
                . htmlspecialchars((string)bakery_t('texts.media_pending'), ENT_QUOTES, 'UTF-8')
                . '</span></div>';
        }
        return '';
    }
    $out = '';
    foreach ($media as $i => $m) {
        $url = htmlspecialchars(BASE_URL . 'text_media.php?id=' . $id . '&i=' . (int)$i, ENT_QUOTES, 'UTF-8');
        $isImage = strpos((string)($m['content_type'] ?? ''), 'image/') === 0;
        if ($isImage) {
            $out .= '<a class="tc-thumb" href="' . $url . '" target="_blank" rel="noopener">'
                . '<img src="' . $url . '" alt="' . htmlspecialchars((string)bakery_t('texts.media_image'), ENT_QUOTES, 'UTF-8') . '" loading="lazy"></a>';
        } else {
            $name = basename((string)($m['path'] ?? 'file'));
            $out .= '<a class="tc-thumb tc-thumb-file" href="' . $url . '">' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a>';
        }
    }
    return $out !== '' ? '<div class="tc-media">' . $out . '</div>' : '';
}

function bakery_text_cc_qs(string $date, string $view, string $lane, string $phone = ''): string
{
    $qs = 'date=' . urlencode($date) . '&view=' . urlencode($view) . '&lane=' . urlencode($lane);
    if ($phone !== '') {
        $qs .= '&phone=' . urlencode($phone);
    }
    return $qs;
}

function bakery_text_lane_label_key(string $lane): string
{
    switch ($lane) {
        case 'customer': return 'texts.lane_customer';
        case 'test': return 'texts.lane_test';
        default: return 'texts.lane_general';
    }
}

function bakery_text_render_compose(string $date, string $view, string $laneFilter, string $selectedPhone, array $composeCustomers, bool $liveReady, bool $credsSane): void
{
    $defaultPurpose = $view === 'ops' ? 'test' : ($laneFilter === 'test' ? 'test' : ($laneFilter === 'general' ? 'general' : 'customer'));
    ?>
        <form method="post" class="tc-compose" autocomplete="off">
            <?php echo bakery_csrf_field(); ?>
            <input type="hidden" name="action" value="send">
            <input type="hidden" name="date" value="<?php echo htmlspecialchars($date, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="view" value="<?php echo htmlspecialchars($view, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="lane" value="<?php echo htmlspecialchars($laneFilter, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="tc-row-3">
                <div>
                    <label for="toCustomer"><?php bakery_te('texts.compose_customer'); ?></label>
                    <select id="toCustomer" name="to_customer">
                        <option value=""><?php bakery_te('texts.compose_pick_customer'); ?></option>
                        <?php foreach ($composeCustomers as $c): ?>
                            <option value="<?php echo htmlspecialchars($c['phone'], ENT_QUOTES, 'UTF-8'); ?>"
                                <?php echo ($selectedPhone !== '' && bakery_text_phone_tail($c['phone']) === bakery_text_phone_tail($selectedPhone)) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['name'] . ' - ' . $c['phone'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="toManual"><?php bakery_te('texts.compose_manual'); ?></label>
                    <input type="text" id="toManual" name="to_manual" dir="ltr"
                           placeholder="+14155551234"
                           value="<?php echo htmlspecialchars($selectedPhone, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div>
                    <label for="tcPurpose"><?php bakery_te('texts.compose_purpose'); ?></label>
                    <select id="tcPurpose" name="purpose">
                        <option value="customer" <?php echo $defaultPurpose === 'customer' ? 'selected' : ''; ?>><?php bakery_te('texts.lane_customer'); ?></option>
                        <option value="test" <?php echo $defaultPurpose === 'test' ? 'selected' : ''; ?>><?php bakery_te('texts.lane_test'); ?></option>
                        <option value="general" <?php echo $defaultPurpose === 'general' ? 'selected' : ''; ?>><?php bakery_te('texts.lane_general'); ?></option>
                    </select>
                </div>
            </div>
            <div>
                <label for="tcBody"><?php bakery_te('texts.compose_body'); ?></label>
                <textarea id="tcBody" name="body" maxlength="1600" required
                          placeholder="<?php bakery_te('texts.compose_placeholder'); ?>"></textarea>
            </div>
            <div class="tc-send-row">
                <span class="tc-hint">
                    <?php if ($liveReady && $credsSane) { bakery_te('texts.hint_live'); } else { bakery_te('texts.hint_record_only'); } ?>
                </span>
                <button type="submit" class="tc-btn"><?php bakery_te($liveReady && $credsSane ? 'texts.send_button' : 'texts.not_connected'); ?></button>
            </div>
        </form>
    <?php
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
?>
<style>
.tc-wrap { max-width: 1280px; margin: 0 auto; padding: 16px; display: grid; grid-template-columns: minmax(280px, 360px) 1fr; gap: 16px; }
@media (max-width: 900px) { .tc-wrap { grid-template-columns: 1fr; } }
.tc-strip { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin: 12px 0 4px; }
.tc-chip { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px; font-size: 13px; background: var(--sf-surface, #fff); border: 1px solid rgba(0,0,0,.12); }
.tc-chip strong { font-size: 15px; }
.tc-chip-ok strong { color: #1a7e49; }
.tc-chip-fail strong { color: #b32518; }
.tc-chip-warn strong { color: #90420e; }
.tc-banner { margin: 10px 0; padding: 10px 14px; border-radius: 8px; font-size: 14px; }
.tc-banner-ok { background: #e6f5ed; color: #145231; }
.tc-banner-warn { background: #fef3c6; color: #75370f; }
.tc-banner-error { background: #fee2e0; color: #79241c; }
.tc-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 12px 0 8px; }
.tc-tab { display: inline-block; padding: 8px 14px; border-radius: 8px; text-decoration: none; color: inherit; border: 1px solid rgba(0,0,0,.12); background: var(--sf-surface, #fff); font-weight: 600; font-size: 14px; }
.tc-tab.is-active { background: var(--sf-accent, #1170bd); color: #fff; border-color: transparent; }
.tc-filters { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0 12px; }
.tc-filters a { font-size: 13px; padding: 4px 10px; border-radius: 999px; text-decoration: none; color: inherit; border: 1px solid rgba(0,0,0,.12); }
.tc-filters a.is-active { background: #170f0c; color: #fff; border-color: #170f0c; }
.tc-lane { font-size: 10px; text-transform: uppercase; letter-spacing: .04em; padding: 0 6px; border-radius: 999px; border: 1px solid currentColor; opacity: .85; }
.tc-panel { background: var(--sf-surface, #fff); border: 1px solid rgba(0,0,0,.1); border-radius: 10px; overflow: hidden; display: flex; flex-direction: column; }
.tc-panel-head { padding: 12px 16px; border-bottom: 1px solid rgba(0,0,0,.08); font-weight: 600; display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
.tc-panel-head small { font-weight: 400; opacity: .7; }
.tc-convo-list { list-style: none; margin: 0; padding: 0; overflow-y: auto; max-height: 62vh; }
.tc-convo { border-bottom: 1px solid rgba(0,0,0,.05); }
.tc-convo a { display: block; padding: 10px 16px; text-decoration: none; color: inherit; }
.tc-convo a:hover { background: rgba(0,0,0,.03); }
.tc-convo.is-active { background: rgba(11, 135, 237, .08); box-shadow: inset 3px 0 0 var(--sf-accent, #1170bd); }
.tc-convo-top { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
.tc-convo-name { font-weight: 600; font-size: 14px; }
.tc-convo-phone { font-size: 12px; opacity: .65; direction: ltr; }
.tc-convo-preview { font-size: 13px; opacity: .75; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; margin-top: 2px; }
.tc-badge { display: inline-block; min-width: 20px; text-align: center; padding: 1px 6px; border-radius: 999px; background: #d73223; color: #fff; font-size: 11px; font-weight: 700; }
.tc-badge-fail { background: #b32518; }
.tc-thread { flex: 1; overflow-y: auto; max-height: 52vh; padding: 14px 16px; display: flex; flex-direction: column; gap: 8px; background: rgba(0,0,0,.02); }
.tc-msg { max-width: 72%; padding: 8px 12px; border-radius: 12px; font-size: 14px; line-height: 1.45; word-break: break-word; }
.tc-msg-out { align-self: flex-end; background: var(--sf-accent, #1170bd); color: #fff; border-bottom-right-radius: 3px; }
.tc-msg-in { align-self: flex-start; background: #fff; border: 1px solid rgba(0,0,0,.1); border-bottom-left-radius: 3px; }
.tc-msg-meta { font-size: 11px; opacity: .75; margin-top: 4px; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.tc-status { font-size: 11px; padding: 0 5px; border-radius: 999px; border: 1px solid currentColor; }
.tc-empty { padding: 40px 20px; text-align: center; opacity: .6; }
.tc-compose { border-top: 1px solid rgba(0,0,0,.08); padding: 14px 16px; display: grid; gap: 10px; }
.tc-compose label { font-size: 12px; font-weight: 600; opacity: .75; display: block; margin-bottom: 3px; }
.tc-compose input[type="text"], .tc-compose select, .tc-compose textarea {
    width: 100%; padding: 8px 10px; border: 1px solid rgba(0,0,0,.18); border-radius: 8px; font: inherit; box-sizing: border-box;
}
.tc-compose textarea { min-height: 84px; resize: vertical; }
.tc-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.tc-row-3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; }
@media (max-width: 700px) { .tc-row, .tc-row-3 { grid-template-columns: 1fr; } }
.tc-send-row { display: flex; justify-content: space-between; align-items: center; gap: 10px; }
.tc-btn { padding: 9px 18px; border-radius: 8px; border: none; background: var(--sf-accent, #1170bd); color: #fff; font-weight: 600; cursor: pointer; }
.tc-btn:hover { filter: brightness(.94); }
.tc-hint { font-size: 12px; opacity: .65; }
.tc-unassigned-names { margin: 6px 0 0; padding-left: 18px; }
.tc-unassigned-names li { margin: 2px 0; }
.tc-date-form { display: flex; gap: 8px; align-items: center; margin: 10px 0 0; }
.tc-sync { display: flex; gap: 8px; align-items: center; margin: 12px 0 0; padding: 10px 14px; background: var(--sf-surface, #fff); border: 1px solid rgba(0,0,0,.1); border-radius: 8px; font-size: 13px; }
.tc-sync select { padding: 5px 8px; border: 1px solid rgba(0,0,0,.18); border-radius: 6px; }
.tc-media { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
.tc-thumb { display: inline-block; line-height: 0; border-radius: 8px; overflow: hidden; border: 1px solid rgba(255,255,255,.4); }
.tc-msg-in .tc-thumb { border-color: rgba(0,0,0,.12); }
.tc-thumb img { width: 132px; height: 132px; object-fit: cover; display: block; }
.tc-thumb-file { font-size: 12px; padding: 14px 12px; background: rgba(0,0,0,.06); text-decoration: none; color: inherit; }
.tc-feed { list-style: none; margin: 0; padding: 0; }
.tc-feed li { padding: 12px 16px; border-bottom: 1px solid rgba(0,0,0,.06); display: grid; gap: 4px; }
.tc-feed-top { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; font-size: 13px; }
.tc-feed-body { font-size: 14px; white-space: pre-wrap; }
.tc-cols { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
@media (max-width: 900px) { .tc-cols { grid-template-columns: 1fr; } }
.tc-ops { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; }
@media (max-width: 800px) { .tc-ops { grid-template-columns: 1fr; } }
.tc-metric { padding: 16px; }
.tc-metric strong { display: block; font-size: 28px; }
.tc-wide { max-width: 1280px; margin: 0 auto; padding: 0 16px 24px; }
</style>

<div class="page-header">
    <h1><?php bakery_te('page.text_comms'); ?></h1>
    <p class="subtitle"><?php bakery_te('texts.subtitle'); ?></p>
</div>

<?php
$healthEmail = $noticeHealth['email'];
$healthReady = !empty($healthEmail['ready']);
?>
<section class="tc-health" aria-label="<?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_card_label', 'Message health', 'Salud de los mensajes')); ?>" style="max-width:1280px;margin:12px auto 0;padding:0 16px;">
    <div class="tc-panel" style="padding:14px 16px;">
        <div class="tc-panel-head" style="padding:0 0 10px;border:0;">
            <?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_card_title', 'Can messages go out?', '¿Pueden salir los mensajes?')); ?>
        </div>
        <p style="margin:0 0 10px;font-size:15px;">
            <?php if ($healthReady): ?>
                <?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_email_ready', 'Email is ready.', 'El correo está listo.')); ?>
                <span class="tc-hint">(<?php echo bakery_ui_h((string)$healthEmail['mode']); ?>)</span>
            <?php else: ?>
                <strong><?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_email_not_setup', 'Email isn\'t set up yet.', 'El correo aún no está configurado.')); ?></strong>
                <?php echo bakery_ui_h(bakery_email_ready_reason_text($healthEmail)); ?>
            <?php endif; ?>
        </p>
        <div class="tc-strip" style="margin:0 0 10px;">
            <span class="tc-chip"><strong><?php echo (int)$noticeHealth['queued_7d']; ?></strong> <?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_queued', 'waiting (7 days)', 'en espera (7 días)')); ?></span>
            <span class="tc-chip tc-chip-ok"><strong><?php echo (int)$noticeHealth['sent_7d']; ?></strong> <?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_sent', 'sent (7 days)', 'enviados (7 días)')); ?></span>
            <span class="tc-chip tc-chip-fail"><strong><?php echo (int)$noticeHealth['failed_7d']; ?></strong> <?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_failed', 'failed (7 days)', 'fallidos (7 días)')); ?></span>
            <span class="tc-chip tc-chip-warn"><strong><?php echo (int)$noticeHealth['expired_7d']; ?></strong> <?php echo bakery_ui_h(bakery_customer_notice_t('texts.health_expired', 'expired (7 days)', 'vencidos (7 días)')); ?></span>
        </div>
        <p class="tc-hint" style="margin:0 0 6px;">
            <?php
            if (!empty($noticeHealth['oldest_queued'])) {
                echo bakery_ui_h(bakery_customer_notice_t('texts.health_oldest_queued', 'Oldest waiting notice:', 'Aviso en espera más antiguo:') . ' ' . format_date((string)$noticeHealth['oldest_queued'], 'M j, Y g:i A'));
            } else {
                echo bakery_ui_h(bakery_customer_notice_t('texts.health_no_queued', 'No notices are waiting to send.', 'No hay avisos esperando envío.'));
            }
            ?>
        </p>
        <p class="tc-hint" style="margin:0 0 6px;">
            <?php
            $smsQueued = (int)$noticeHealth['sms_queued'];
            if ($smsQueued > 0) {
                $since = !empty($noticeHealth['sms_queued_since'])
                    ? format_date((string)$noticeHealth['sms_queued_since'], 'M j, Y g:i A')
                    : '';
                echo bakery_ui_h($smsQueued . ' ' . bakery_customer_notice_t('texts.health_sms_stuck', 'texts still waiting', 'textos que siguen en espera'));
                if ($since !== '') {
                    echo bakery_ui_h(' · ' . bakery_customer_notice_t('texts.health_sms_since', 'since', 'desde') . ' ' . $since);
                }
            } else {
                echo bakery_ui_h(bakery_customer_notice_t('texts.health_sms_none_stuck', 'No texts are stuck waiting.', 'No hay textos atorados en espera.'));
            }
            ?>
        </p>
        <p class="tc-hint" style="margin:0 0 6px;">
            <?php
            echo bakery_ui_h(
                !empty($noticeHealth['twilio_callback_seen'])
                    ? bakery_customer_notice_t('texts.health_callback_yes', 'Twilio has sent a delivery update at least once.', 'Twilio ya envió al menos una actualización de entrega.')
                    : bakery_customer_notice_t('texts.health_callback_no', 'Twilio has never sent a delivery update to this site.', 'Twilio nunca ha enviado una actualización de entrega a este sitio.')
            );
            ?>
        </p>
        <ul class="tc-hint" style="margin:8px 0 0;padding-left:18px;">
            <?php
            $cronLabels = [
                'demand_scheduler' => bakery_customer_notice_t('texts.health_cron_demand', 'Overnight orders', 'Pedidos de la noche'),
                'staff_alert_digest' => bakery_customer_notice_t('texts.health_cron_staff', 'Staff alert email', 'Correo de alertas del personal'),
                'survey_dual_open' => bakery_customer_notice_t('texts.health_cron_survey', 'Evening survey links', 'Enlaces de encuesta de la tarde'),
                'delivery_manager_suggestions' => bakery_customer_notice_t('texts.health_cron_routes', 'Route suggestions', 'Sugerencias de ruta'),
                'log_retention' => bakery_customer_notice_t('texts.health_cron_logs', 'Old log cleanup', 'Limpieza de registros viejos'),
                'customer_notice_send' => bakery_customer_notice_t('texts.health_cron_notices', 'Customer notice email', 'Correo de avisos al cliente'),
            ];
            foreach ($noticeHealth['cron'] as $cronName => $cronRow):
                $label = $cronLabels[$cronName] ?? (string)$cronName;
            ?>
                <li>
                    <?php
                    if (is_array($cronRow) && !empty($cronRow['last_run_at'])) {
                        $when = function_exists('bakery_cron_format_pt')
                            ? bakery_cron_format_pt((string)$cronRow['last_run_at'])
                            : (string)$cronRow['last_run_at'];
                        echo bakery_ui_h($label . ': ' . $when);
                    } else {
                        echo bakery_ui_h($label . ': ' . bakery_customer_notice_t('texts.health_cron_never', 'never seen', 'nunca se ha visto'));
                    }
                    ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</section>
<?php echo bakery_ui_script_tag(); ?>

<?php echo $banner; ?>

<div class="tc-strip">
    <?php if (!$tablesReady): ?>
 <span class="tc-chip tc-chip-warn"><strong>-</strong> <?php bakery_te('texts.unavailable_table'); ?></span>
    <?php elseif (!$liveReady): ?>
        <span class="tc-chip tc-chip-warn"><strong>⏸</strong> <?php bakery_te('texts.badge_log'); ?></span>
    <?php elseif (!$credsSane): ?>
        <span class="tc-chip tc-chip-warn" title="<?php bakery_te('texts.token_warning'); ?>"><strong>?</strong> <?php bakery_te('texts.token_warning'); ?></span>
    <?php else: ?>
        <span class="tc-chip tc-chip-ok"><strong>●</strong> <?php bakery_te('texts.badge_live'); ?></span>
    <?php endif; ?>
    <span class="tc-chip"><strong><?php echo (int)$summary['counts']['outbound']; ?></strong> <?php bakery_te('texts.chip_outbound'); ?></span>
    <span class="tc-chip tc-chip-ok"><strong><?php echo (int)$summary['counts']['delivered']; ?></strong> <?php bakery_te('texts.chip_delivered'); ?></span>
    <span class="tc-chip"><strong><?php echo (int)$summary['counts']['sent']; ?></strong> <?php bakery_te('texts.chip_in_flight'); ?></span>
    <span class="tc-chip tc-chip-fail"><strong><?php echo (int)$summary['counts']['failed']; ?></strong> <?php bakery_te('texts.chip_failed'); ?></span>
    <?php if (!$liveReady): ?>
        <span class="tc-chip tc-chip-warn"><strong><?php echo (int)$summary['counts']['logged']; ?></strong> <?php bakery_te('texts.chip_logged'); ?></span>
    <?php endif; ?>
    <span class="tc-chip"><strong><?php echo (int)$summary['counts']['received']; ?></strong> <?php bakery_te('texts.chip_inbound'); ?></span>
    <?php if ((int)$summary['counts']['unread'] > 0): ?>
        <span class="tc-chip tc-chip-fail"><strong><?php echo (int)$summary['counts']['unread']; ?></strong> <?php bakery_te('texts.chip_unread'); ?></span>
    <?php endif; ?>
    <span class="tc-chip"><strong><?php echo (int)($summary['lanes']['customer'] ?? 0); ?></strong> <?php bakery_te('texts.lane_customer'); ?></span>
    <span class="tc-chip"><strong><?php echo (int)($summary['lanes']['test'] ?? 0); ?></strong> <?php bakery_te('texts.lane_test'); ?></span>
    <span class="tc-chip"><strong><?php echo (int)($summary['lanes']['general'] ?? 0); ?></strong> <?php bakery_te('texts.lane_general'); ?></span>
</div>

<?php if ($tablesReady): ?>
<form method="post" class="tc-sync">
    <?php echo bakery_csrf_field(); ?>
    <input type="hidden" name="action" value="sync">
    <label for="tcSyncDays"><?php bakery_te('texts.sync_label'); ?>:</label>
    <select id="tcSyncDays" name="days">
        <option value="7">7</option>
        <option value="30" selected>30</option>
        <option value="90">90</option>
        <option value="180">180</option>
    </select>
    <button type="submit" class="tc-btn" style="padding:6px 14px;"><?php bakery_te('texts.sync_button'); ?></button>
    <span class="tc-hint"><?php bakery_te('texts.sync_hint'); ?></span>
</form>
<?php endif; ?>

<nav class="tc-tabs" aria-label="<?php bakery_te('texts.views_label'); ?>">
    <?php foreach (['inbox' => 'texts.view_inbox', 'feed' => 'texts.view_feed', 'delivery' => 'texts.view_delivery', 'ops' => 'texts.view_ops', 'surveys' => 'texts.view_surveys'] as $viewKey => $viewLabel): ?>
        <a class="tc-tab<?php echo $view === $viewKey ? ' is-active' : ''; ?>" href="text_comms.php?<?php echo htmlspecialchars(bakery_text_cc_qs($date, $viewKey, $laneFilter, $selectedPhone), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te($viewLabel); ?></a>
    <?php endforeach; ?>
</nav>

<form method="get" class="tc-date-form">
    <label for="tcDate"><?php bakery_te('common.date'); ?>:</label>
    <input type="date" id="tcDate" name="date" value="<?php echo htmlspecialchars($date, ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="view" value="<?php echo htmlspecialchars($view, ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="lane" value="<?php echo htmlspecialchars($laneFilter, ENT_QUOTES, 'UTF-8'); ?>">
    <?php if ($selectedPhone !== ''): ?><input type="hidden" name="phone" value="<?php echo htmlspecialchars($selectedPhone, ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?>
    <button type="submit" class="tc-btn" style="padding:6px 14px;"><?php bakery_te('common.view'); ?></button>
</form>

<?php if ($view === 'inbox'): ?>
<div class="tc-filters">
    <?php foreach (['all' => 'texts.lane_all', 'customer' => 'texts.lane_customer', 'test' => 'texts.lane_test', 'general' => 'texts.lane_general'] as $laneKey => $laneLabel): ?>
        <a class="<?php echo $laneFilter === $laneKey ? 'is-active' : ''; ?>" href="text_comms.php?<?php echo htmlspecialchars(bakery_text_cc_qs($date, 'inbox', $laneKey, $selectedPhone), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te($laneLabel); ?></a>
    <?php endforeach; ?>
</div>

<div class="tc-wrap">
    <section class="tc-panel">
        <div class="tc-panel-head">
            <?php bakery_te('texts.conversations_title'); ?>
            <small><?php bakery_te('texts.conversations_window'); ?></small>
        </div>
        <?php if (!$tablesReady): ?>
            <div class="tc-empty"><?php bakery_te('texts.unavailable_table'); ?></div>
        <?php elseif ($conversations === []): ?>
            <div class="tc-empty"><?php bakery_te('texts.no_conversations'); ?></div>
        <?php else: ?>
            <ul class="tc-convo-list">
                <?php foreach ($conversations as $convo): ?>
                    <?php
                        $phoneAttr = htmlspecialchars((string)$convo['phone'], ENT_QUOTES, 'UTF-8');
                        $isActive = $selectedPhone !== '' && bakery_text_phone_tail($selectedPhone) === bakery_text_phone_tail((string)$convo['phone']);
                        $lane = (string)($convo['lane'] ?? 'general');
                        $displayName = (string)($convo['label'] !== '' ? $convo['label'] : $convo['phone']);
                    ?>
                    <li class="tc-convo<?php echo $isActive ? ' is-active' : ''; ?>">
                        <a href="text_comms.php?<?php echo htmlspecialchars(bakery_text_cc_qs($date, 'inbox', $laneFilter, (string)$convo['phone']), ENT_QUOTES, 'UTF-8'); ?>">
                            <span class="tc-convo-top">
                                <span class="tc-convo-name">
                                    <?php echo htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8'); ?>
                                    <span class="tc-lane"><?php bakery_te(bakery_text_lane_label_key($lane)); ?></span>
                                    <?php if ((int)$convo['unread'] > 0): ?><span class="tc-badge"><?php echo (int)$convo['unread']; ?></span><?php endif; ?>
                                    <?php if ((int)$convo['failed'] > 0): ?><span class="tc-badge tc-badge-fail">!</span><?php endif; ?>
                                </span>
                                <span class="tc-convo-phone"><?php echo $phoneAttr; ?></span>
                            </span>
                            <span class="tc-convo-preview">
                                <?php echo ($convo['last_direction'] === 'inbound' ? '← ' : '→ ') . htmlspecialchars(mb_substr(trim((string)$convo['last_body']), 0, 90), ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="tc-panel">
        <div class="tc-panel-head">
            <?php if ($selectedPhone !== ''): ?>
                <span>
                    <?php echo htmlspecialchars($selectedPhone, ENT_QUOTES, 'UTF-8'); ?>.
                    <?php if ($selectedCustomerId > 0): ?>
                        <a href="<?php echo htmlspecialchars(BASE_URL . 'customers.php?search=' . urlencode($selectedPhone), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.open_customer'); ?></a>
                    <?php endif; ?>
                </span>
                <small><?php echo count($thread); ?> <?php bakery_te('texts.messages_count_suffix'); ?></small>
            <?php else: ?>
                <span><?php bakery_te('texts.thread_title'); ?></span>
                <small><?php bakery_te('texts.thread_pick_hint'); ?></small>
            <?php endif; ?>
        </div>
        <div class="tc-thread">
            <?php if ($selectedPhone === ''): ?>
                <div class="tc-empty"><?php bakery_te('texts.thread_empty'); ?></div>
            <?php elseif ($thread === []): ?>
                <div class="tc-empty"><?php bakery_te('texts.thread_no_messages'); ?></div>
            <?php else: ?>
                <?php foreach ($thread as $msg): ?>
                    <?php
                        $isOut = (string)$msg['direction'] === 'outbound';
                        $statusKey = bakery_text_status_label_key((string)$msg['direction'], (string)$msg['status']);
                        $when = format_date((string)$msg['created_at'], 'M j g:i A');
                    ?>
                    <div class="tc-msg <?php echo $isOut ? 'tc-msg-out' : 'tc-msg-in'; ?>">
                        <?php if ((string)($msg['body'] ?? '') !== ''): ?>
                            <?php echo nl2br(htmlspecialchars((string)$msg['body'], ENT_QUOTES, 'UTF-8')); ?>
                        <?php endif; ?>
                        <?php echo bakery_text_media_thumbs($msg); ?>
                        <div class="tc-msg-meta">
                            <span><?php echo htmlspecialchars($when, ENT_QUOTES, 'UTF-8'); ?></span>
                            <span class="tc-status"><?php bakery_te($statusKey); ?></span>
                            <?php if ((string)($msg['kind'] ?? 'sms') === 'mms'): ?><span class="tc-status">MMS</span><?php endif; ?>
                            <span class="tc-lane"><?php bakery_te(bakery_text_lane_label_key((string)($msg['lane'] ?? bakery_text_lane($msg)))); ?></span>
                            <?php if (!empty($msg['error_message'])): ?>
                                <span title="<?php echo htmlspecialchars((string)$msg['error_message'], ENT_QUOTES, 'UTF-8'); ?>">⚠</span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php bakery_text_render_compose($date, $view, $laneFilter, $selectedPhone, $composeCustomers, $liveReady, $credsSane); ?>
    </section>
</div>

<?php elseif ($view === 'feed'): ?>
<div class="tc-wide">
    <section class="tc-panel">
        <div class="tc-panel-head">
            <?php bakery_te('texts.feed_title'); ?>
            <small><?php bakery_te('texts.feed_window'); ?></small>
        </div>
        <?php if ($feed === []): ?>
            <div class="tc-empty"><?php bakery_te('texts.feed_empty'); ?></div>
        <?php else: ?>
            <ul class="tc-feed">
                <?php foreach ($feed as $row): ?>
                    <li>
                        <div class="tc-feed-top">
                            <span>
                                <strong><?php echo htmlspecialchars((string)(($row['label'] !== '' ? $row['label'] : $row['counterpart'])), ENT_QUOTES, 'UTF-8'); ?></strong>
                                <span class="tc-lane"><?php bakery_te(bakery_text_lane_label_key((string)$row['lane'])); ?></span>
                                <span class="tc-status"><?php bakery_te(bakery_text_status_label_key((string)$row['direction'], (string)$row['status'])); ?></span>
                            </span>
                            <span>
                                <?php echo htmlspecialchars(format_date((string)$row['created_at'], 'M j g:i A'), ENT_QUOTES, 'UTF-8'); ?>
                                · <a href="text_comms.php?<?php echo htmlspecialchars(bakery_text_cc_qs($date, 'inbox', 'all', (string)$row['counterpart']), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.open_thread'); ?></a>
                            </span>
                        </div>
                        <div class="tc-feed-body">
                            <?php if ((string)($row['body'] ?? '') !== ''): ?>
                                <?php echo htmlspecialchars((string)$row['body'], ENT_QUOTES, 'UTF-8'); ?>
                            <?php elseif ((int)($row['media_count'] ?? 0) > 0): ?>
                                <span class="tc-hint"><?php bakery_te('texts.media_only'); ?></span>
                            <?php endif; ?>
                        </div>
                        <?php echo bakery_text_media_thumbs($row); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php bakery_text_render_compose($date, $view, $laneFilter, $selectedPhone, $composeCustomers, $liveReady, $credsSane); ?>
    </section>
</div>

<?php elseif ($view === 'delivery'): ?>
<div class="tc-wide">
    <?php if ($liveReady && TWILIO_STATUS_CALLBACK_URL === ''): ?>
        <div class="tc-banner tc-banner-warn"><?php bakery_te('texts.delivery_no_callback_hint'); ?></div>
    <?php endif; ?>
    <div class="tc-cols">
        <?php foreach (['failed' => 'texts.delivery_failed', 'in_flight' => 'texts.delivery_in_flight', 'logged' => 'texts.delivery_logged'] as $bucket => $titleKey): ?>
            <section class="tc-panel">
                <div class="tc-panel-head"><?php bakery_te($titleKey); ?> <small><?php echo count($delivery[$bucket]); ?></small></div>
                <?php if ($delivery[$bucket] === []): ?>
                    <div class="tc-empty"><?php bakery_te('texts.delivery_empty'); ?></div>
<?php else: ?>
                    <ul class="tc-feed">
                        <?php foreach ($delivery[$bucket] as $row): ?>
                            <li>
                                <div class="tc-feed-top">
                                    <span>
                                        <?php echo htmlspecialchars((string)$row['counterpart'], ENT_QUOTES, 'UTF-8'); ?>
                                        <span class="tc-lane"><?php bakery_te(bakery_text_lane_label_key((string)$row['lane'])); ?></span>
                                    </span>
                                    <span><?php echo htmlspecialchars(format_date((string)$row['created_at'], 'M j g:i A'), ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <div class="tc-feed-body"><?php echo htmlspecialchars((string)$row['body'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php if (!empty($row['error_message'])): ?>
                                    <div class="tc-hint"><?php echo htmlspecialchars((string)$row['error_message'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
</div>

<?php elseif ($view === 'surveys'): ?>
<div class="tc-wide">
    <?php if (!$surveysReady): ?>
        <div class="tc-banner tc-banner-warn"><?php bakery_te('texts.surveys_unavailable'); ?></div>
    <?php else: ?>
    <?php if (!is_array($surveyDetailRow)): ?>
    <?php if ($surveyPanel === 'interactions' && function_exists('bakery_survey_interactions_ready') && bakery_survey_interactions_ready($db)): ?>
    <section class="tc-panel" style="margin-bottom:14px;">
        <div class="tc-panel-head">
            <?php bakery_te('texts.survey_interactions_title'); ?>
            <small><a href="text_comms.php?view=surveys"><?php bakery_te('texts.survey_back_to_list'); ?></a></small>
        </div>
        <?php if ($surveyInteractionsFeed === []): ?>
            <div class="tc-empty"><?php bakery_te('texts.survey_interactions_empty'); ?></div>
        <?php else: ?>
        <ul class="tc-feed">
            <?php foreach ($surveyInteractionsFeed as $ix): ?>
            <li>
                <div class="tc-feed-top">
                    <span>
                        <span class="tc-status"><?php
                            echo htmlspecialchars(
                                (string)bakery_t(
                                    (string)$ix['interaction_type'] === 'submit'
                                        ? 'texts.survey_interaction_submit'
                                        : 'texts.survey_interaction_open',
                                    [],
                                    (string)$ix['interaction_type']
                                ),
                                ENT_QUOTES,
                                'UTF-8'
                            );
                        ?></span>
                        <?php if (!empty($ix['submit_action'])): ?>
                            <strong><?php echo htmlspecialchars((string)$ix['submit_action'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        <?php endif; ?>
                        · <?php echo htmlspecialchars(bakery_survey_interaction_who_label($ix), ENT_QUOTES, 'UTF-8'); ?>
                        <?php if (!empty($ix['match_source'])): ?>
                            <span class="tc-hint">(<?php echo htmlspecialchars(bakery_survey_interaction_match_label((string)$ix['match_source']), ENT_QUOTES, 'UTF-8'); ?>)</span>
                        <?php endif; ?>
                    </span>
                    <span><?php echo htmlspecialchars(format_date((string)$ix['created_at'], 'M j g:i A'), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="tc-feed-body tc-hint">
                    <?php
                        $kindKey = 'texts.survey_kind_' . (
                            (string)($ix['kind'] ?? '') === 'store_verify' ? 'stores' : (
                                (string)($ix['kind'] ?? '') === 'route_order' ? 'order' : (
                                    (string)($ix['kind'] ?? '') === 'route_review' ? 'route' : 'question'
                                )
                            )
                        );
                    ?>
                    <?php echo htmlspecialchars((string)bakery_t($kindKey, [], (string)($ix['kind'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>
                    · <a href="text_comms.php?view=surveys&amp;sid=<?php echo (int)$ix['survey_id']; ?>"><?php bakery_te('texts.survey_view_results'); ?></a>
                    <?php if (!empty($ix['ip_address'])): ?>
                        · <?php echo htmlspecialchars((string)$ix['ip_address'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="tc-panel" style="margin-bottom:14px;">
        <div class="tc-panel-head">
            <?php bakery_te('texts.survey_coverage_title'); ?>
            <small>
                <?php echo htmlspecialchars((string)$surveyCoverage['delivery_date'], ENT_QUOTES, 'UTF-8'); ?>
                <?php if (function_exists('bakery_survey_interactions_ready') && bakery_survey_interactions_ready($db)): ?>
                    · <a href="text_comms.php?view=surveys&amp;panel=interactions"><?php bakery_te('texts.survey_interactions_link'); ?></a>
                <?php endif; ?>
            </small>
        </div>
        <div style="padding:12px 16px; display:grid; gap:12px;">
            <p class="tc-hint" style="margin:0;"><?php bakery_te('texts.survey_coverage_help'); ?></p>
            <div style="display:grid; gap:10px; grid-template-columns:repeat(auto-fit,minmax(220px,1fr));">
                <div style="border:1px solid rgba(0,0,0,.1); border-radius:10px; padding:10px 12px; background:#fff;">
                    <div style="font-weight:700; margin-bottom:4px;"><?php bakery_te('texts.survey_step1_title'); ?></div>
                    <p class="tc-hint" style="margin:0 0 8px;"><?php bakery_te('texts.survey_step1_help'); ?></p>
                    <?php if (!empty($surveyCoverage['hq_verify_url'])): ?>
                    <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                        <a class="tc-btn" href="<?php echo htmlspecialchars((string)$surveyCoverage['hq_verify_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_coverage_open_hq_verify'); ?></a>
                        <button type="button" class="tc-btn" data-copy-url="<?php echo htmlspecialchars((string)$surveyCoverage['hq_verify_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_coverage_copy_hq_verify'); ?></button>
                    </div>
                    <?php endif; ?>
                </div>
                <div style="border:1px solid rgba(0,0,0,.1); border-radius:10px; padding:10px 12px; background:#fff;">
                    <div style="font-weight:700; margin-bottom:4px;"><?php bakery_te('texts.survey_step2_title'); ?></div>
                    <p class="tc-hint" style="margin:0 0 8px;"><?php bakery_te('texts.survey_step2_help'); ?></p>
                    <?php if (!empty($surveyCoverage['hq_order_url'])): ?>
                    <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                        <a class="tc-btn" href="<?php echo htmlspecialchars((string)$surveyCoverage['hq_order_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_coverage_open_hq_order'); ?></a>
                        <button type="button" class="tc-btn" data-copy-url="<?php echo htmlspecialchars((string)$surveyCoverage['hq_order_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_coverage_copy_hq_order'); ?></button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <div style="border:1px solid rgba(0,0,0,.1); border-radius:10px; padding:10px 12px; background:#fff;">
                <div style="font-weight:700; margin-bottom:4px;"><?php bakery_te('texts.survey_today_link'); ?></div>
                <p class="tc-hint" style="margin:0 0 8px;"><?php bakery_te('texts.survey_today_help'); ?></p>
                <?php if (!empty($surveyCoverage['today_verify_url'])): ?>
                <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                    <a class="tc-btn" href="<?php echo htmlspecialchars((string)$surveyCoverage['today_verify_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_coverage_open_hq_verify'); ?></a>
                    <button type="button" class="tc-btn" data-copy-url="<?php echo htmlspecialchars((string)$surveyCoverage['today_verify_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_coverage_copy_hq_verify'); ?></button>
                </div>
                <?php else: ?>
                <form method="post" action="text_comms.php?view=surveys">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="create_today_link">
                    <button type="submit" class="tc-btn"><?php bakery_te('texts.survey_today_create'); ?></button>
                </form>
                <?php endif; ?>
            </div>

            <?php if ($surveyCoverage['empty_drivers'] || $surveyCoverage['unassigned']): ?>
            <div class="tc-banner tc-banner-warn" style="margin:0;">
                <?php if ($surveyCoverage['empty_drivers']): ?>
                    <div><strong><?php bakery_te('texts.survey_coverage_empty_drivers', ['count' => count($surveyCoverage['empty_drivers'])]); ?></strong>
                    <?php
                      $names = array_map(static fn($d) => (string)($d['driver_name'] ?? ''), $surveyCoverage['empty_drivers']);
                      $nameList = implode(', ', array_filter($names));
                      if ($nameList !== '') {
                          echo ': ' . htmlspecialchars($nameList, ENT_QUOTES, 'UTF-8');
                      }
                    ?></div>
                <?php endif; ?>
                <?php if ($surveyCoverage['unassigned']): ?>
                    <div style="margin-top:6px;"><strong><?php bakery_te('texts.survey_coverage_unassigned', ['count' => count($surveyCoverage['unassigned'])]); ?></strong>
                    <ul class="tc-unassigned-names">
                    <?php foreach ($surveyCoverage['unassigned'] as $store): ?>
                        <li><?php echo htmlspecialchars((string)($store['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></li>
                    <?php endforeach; ?>
                    </ul>
                    </div>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div class="tc-banner" style="margin:0;"><?php bakery_te('texts.survey_coverage_all_clear'); ?></div>
            <?php endif; ?>

            <div style="display:grid; gap:8px;">
                <?php foreach ($surveyCoverage['drivers'] as $row): ?>
                <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center; justify-content:space-between; border-top:1px solid rgba(0,0,0,.08); padding-top:8px;">
                    <div>
                        <strong><?php echo htmlspecialchars((string)$row['driver_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        <span class="tc-hint"> · <?php bakery_te('texts.survey_coverage_assigned', ['count' => (int)$row['assigned_count']]); ?></span>
                    </div>
                    <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                        <?php if (!empty($row['verify_url'])): ?>
                        <a href="<?php echo htmlspecialchars((string)$row['verify_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_open_verify'); ?></a>
                        <button type="button" class="tc-btn" style="padding:4px 10px;" data-copy-url="<?php echo htmlspecialchars((string)$row['verify_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_copy_verify'); ?></button>
                        <?php endif; ?>
                        <?php if (!empty($row['order_url'])): ?>
                        <a href="<?php echo htmlspecialchars((string)$row['order_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_open_order'); ?></a>
                        <button type="button" class="tc-btn" style="padding:4px 10px;" data-copy-url="<?php echo htmlspecialchars((string)$row['order_url'], ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_copy_order'); ?></button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <script>
    (function () {
      document.querySelectorAll('[data-copy-url]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var url = btn.getAttribute('data-copy-url') || '';
          if (!url) return;
          // Keep Live /bake/ (and any BASE_URL prefix) when absolutizing.
          try {
            url = new URL(url, window.location.href).href;
          } catch (e) {
            return;
          }
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(url).then(function () {
              var prev = btn.textContent;
              btn.textContent = '✓';
              setTimeout(function () { btn.textContent = prev; }, 1200);
            }).catch(function () { window.prompt('Copy', url); });
          } else {
            window.prompt('Copy', url);
          }
        });
      });
    })();
    </script>
    <?php endif; ?>
    <?php if (is_array($surveyDetailRow) && is_array($surveyDetail)): ?>
    <?php
        $dRow = $surveyDetailRow;
        $dRes = $surveyDetail;
        $maxTally = 1;
        foreach ($dRes['questions'] as $dq) {
            foreach ($dq['tally'] as $n) {
                $maxTally = max($maxTally, (int)$n);
            }
        }
    ?>
    <div class="tc-cols" style="grid-template-columns: 1fr;">
        <section class="tc-panel">
            <div class="tc-panel-head">
                <span>
                    <?php echo htmlspecialchars((string)(($dRow['title'] ?? '') !== '' ? $dRow['title'] : bakery_t($dRow['kind'] === 'route_review' ? 'texts.survey_kind_route' : ($dRow['kind'] === 'store_verify' ? 'texts.survey_kind_stores' : ($dRow['kind'] === 'route_order' ? 'texts.survey_kind_order' : 'texts.survey_kind_question')))), ENT_QUOTES, 'UTF-8'); ?>
                    <span class="tc-lane"><?php bakery_te($dRow['status'] === 'open' ? 'texts.survey_status_open' : 'texts.survey_status_closed'); ?></span>
                </span>
                <small>
                    <a href="text_comms.php?view=surveys"><?php bakery_te('texts.survey_back_to_list'); ?></a>
                    · <a href="<?php echo htmlspecialchars(bakery_survey_link_url((string)$dRow['token'], (string)($dRow['delivery_date'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_open_link'); ?></a>
                </small>
            </div>
            <div style="padding:12px 16px; display:flex; flex-wrap:wrap; gap:14px; font-size:13px;">
                <span><strong><?php echo (int)$dRes['respondents']; ?></strong> <?php bakery_te('texts.survey_stat_respondents'); ?></span>
                <span><strong><?php echo (int)$surveyInteractions['opens']; ?></strong> <?php bakery_te('texts.survey_stat_opens'); ?></span>
                <span><strong><?php echo (int)$surveyInteractions['submits']; ?></strong> <?php bakery_te('texts.survey_stat_submits'); ?></span>
                <span><strong><?php echo (int)($dRes['action_counts']['skip'] ?? 0); ?></strong> <?php bakery_te('texts.survey_stat_skips'); ?></span>
                <span><strong><?php echo (int)($dRes['action_counts']['claim'] ?? 0); ?></strong> <?php bakery_te('texts.survey_stat_claims'); ?></span>
                <span><strong><?php echo (int)($dRes['action_counts']['answer'] ?? 0) + (int)($dRes['action_counts']['reply'] ?? 0); ?></strong> <?php bakery_te('texts.survey_stat_answers'); ?></span>
                <form method="post" action="<?php echo htmlspecialchars(BASE_URL . 'survey.php?t=' . rawurlencode((string)$dRow['token']), ENT_QUOTES, 'UTF-8'); ?>" style="margin-left:auto">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="<?php echo $dRow['status'] === 'open' ? 'close' : 'reopen'; ?>">
                    <button type="submit" class="tc-btn" style="padding:6px 14px;"><?php bakery_te($dRow['status'] === 'open' ? 'texts.survey_close_button' : 'texts.survey_reopen_button'); ?></button>
                </form>
            </div>
        </section>

        <?php if (function_exists('bakery_survey_interactions_ready') && bakery_survey_interactions_ready($db)): ?>
        <section class="tc-panel">
            <div class="tc-panel-head">
                <?php bakery_te('texts.survey_interactions_title'); ?>
                <small><?php echo count($surveyInteractions['rows']); ?></small>
            </div>
            <?php if ($surveyInteractions['rows'] === []): ?>
                <div class="tc-empty"><?php bakery_te('texts.survey_interactions_empty'); ?></div>
            <?php else: ?>
            <ul class="tc-feed">
                <?php foreach ($surveyInteractions['rows'] as $ix): ?>
                <li>
                    <div class="tc-feed-top">
                        <span>
                            <span class="tc-status"><?php
                                echo htmlspecialchars(
                                    (string)bakery_t(
                                        (string)$ix['interaction_type'] === 'submit'
                                            ? 'texts.survey_interaction_submit'
                                            : 'texts.survey_interaction_open',
                                        [],
                                        (string)$ix['interaction_type']
                                    ),
                                    ENT_QUOTES,
                                    'UTF-8'
                                );
                            ?></span>
                            <?php if (!empty($ix['submit_action'])): ?>
                                <strong><?php echo htmlspecialchars((string)$ix['submit_action'], ENT_QUOTES, 'UTF-8'); ?></strong>
                            <?php endif; ?>
                            · <strong><?php echo htmlspecialchars(bakery_survey_interaction_who_label($ix), ENT_QUOTES, 'UTF-8'); ?></strong>
                            <?php if (!empty($ix['match_source'])): ?>
                                <span class="tc-hint">(<?php echo htmlspecialchars(bakery_survey_interaction_match_label((string)$ix['match_source']), ENT_QUOTES, 'UTF-8'); ?>)</span>
                            <?php endif; ?>
                        </span>
                        <span><?php echo htmlspecialchars(format_date((string)$ix['created_at'], 'M j g:i A'), ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <div class="tc-feed-body tc-hint">
                        <?php if (!empty($ix['target_phone'])): ?>
                            <?php echo htmlspecialchars((string)$ix['target_phone'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php endif; ?>
                        <?php if (!empty($ix['ip_address'])): ?>
                            <?php echo !empty($ix['target_phone']) ? ' · ' : ''; ?><?php echo htmlspecialchars((string)$ix['ip_address'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php endif; ?>
                        <?php
                            $ua = trim((string)($ix['user_agent'] ?? ''));
                            if ($ua !== '' && function_exists('bakery_login_audit_parse_user_agent')) {
                                $parsed = bakery_login_audit_parse_user_agent($ua);
                                echo ' · ' . htmlspecialchars((string)($parsed['device_type'] ?? '') . ' / ' . ($parsed['browser'] ?? ''), ENT_QUOTES, 'UTF-8');
                            }
                        ?>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($dRes['questions']): ?>
        <section class="tc-panel">
            <div class="tc-panel-head"><?php bakery_te('texts.survey_results_title'); ?></div>
            <div style="padding:12px 16px; display:grid; gap:16px;">
                <?php foreach ($dRes['questions'] as $dq): ?>
                <div>
                    <div style="font-weight:600; margin-bottom:6px;"><?php echo htmlspecialchars((string)$dq['text'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php if ($dq['type'] === 'text'): ?>
                        <?php if ($dq['free'] === []): ?>
                            <div class="tc-hint"><?php bakery_te('texts.survey_no_answers_yet'); ?></div>
                        <?php else: ?>
                        <ul class="tc-feed">
                            <?php foreach ($dq['free'] as $free): ?>
                            <li>
                                <div class="tc-feed-top"><span><?php echo htmlspecialchars((string)$free['respondent'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <span><?php echo htmlspecialchars(format_date((string)$free['at'], 'M j g:i A'), ENT_QUOTES, 'UTF-8'); ?></span></div>
                                <div class="tc-feed-body"><?php echo nl2br(htmlspecialchars((string)$free['text'], ENT_QUOTES, 'UTF-8')); ?></div>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php endif; ?>
                    <?php else: ?>
                        <?php if ($dq['total'] === 0): ?>
                            <div class="tc-hint"><?php bakery_te('texts.survey_no_answers_yet'); ?></div>
                        <?php else: ?>
                        <div style="display:grid; gap:6px;">
                            <?php foreach ($dq['tally'] as $label => $n): ?>
                            <div style="display:grid; grid-template-columns: minmax(120px, 220px) 1fr 40px; gap:8px; align-items:center; font-size:13px;">
                                <span><?php echo htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8'); ?></span>
                                <span style="background:rgba(17, 112, 189, .15); border-radius:4px; height:14px;"><span style="display:block; height:14px; width:<?php echo (int)round(($n / max(1, $dq['total'])) * 100); ?>%; background:var(--sf-accent, #1170bd); border-radius:4px;"></span></span>
                                <span style="text-align:right"><?php echo (int)$n; ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($dRes['actions']): ?>
        <section class="tc-panel">
            <div class="tc-panel-head"><?php bakery_te('texts.survey_actions_title'); ?> <small><?php echo count($dRes['actions']); ?></small></div>
            <ul class="tc-feed">
                <?php foreach ($dRes['actions'] as $act): ?>
                <li>
                    <div class="tc-feed-top">
                        <span>
                            <span class="tc-status"><?php
                                $actKey = 'survey.action_' . strtolower((string)$act['action']);
                                echo htmlspecialchars((string)bakery_t($actKey, [], (string)$act['action']), ENT_QUOTES, 'UTF-8');
                            ?></span>
                            <?php if ($act['customer'] !== ''): ?><strong><?php echo htmlspecialchars((string)$act['customer'], ENT_QUOTES, 'UTF-8'); ?></strong><?php endif; ?>
                        </span>
                        <span><?php echo htmlspecialchars(format_date((string)$act['created_at'], 'M j g:i A'), ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <?php if ($act['response'] !== '' || $act['respondent'] !== ''): ?>
                    <div class="tc-feed-body"><?php
                        $line2 = trim($act['respondent'] . ($act['response'] !== '' ? ($act['respondent'] !== '' ? ': ' : '') . $act['response'] : ''));
                        echo htmlspecialchars($line2, ENT_QUOTES, 'UTF-8');
                    ?></div>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="tc-cols" style="grid-template-columns: minmax(280px, 420px) 1fr;">
        <section class="tc-panel">
            <div class="tc-panel-head">
                <?php bakery_te('texts.survey_compose_title'); ?>
                <small><?php bakery_te($liveReady && $credsSane ? 'texts.hint_live' : 'texts.not_connected'); ?></small>
            </div>
            <form method="post" class="tc-compose" autocomplete="off">
                <?php echo bakery_csrf_field(); ?>
                <input type="hidden" name="action" value="survey_send">
                <div class="tc-row">
                    <div>
                        <label for="svAudience"><?php bakery_te('texts.survey_audience'); ?></label>
                        <select id="svAudience" name="survey_audience">
                            <option value="driver"><?php bakery_te('texts.survey_audience_driver'); ?></option>
                            <option value="staff"><?php bakery_te('texts.survey_audience_staff'); ?></option>
                        </select>
                    </div>
                    <div>
                        <label for="svDriver"><?php bakery_te('texts.survey_driver'); ?></label>
                        <select id="svDriver" name="driver_id">
                            <?php foreach ($driverChoices as $d): ?>
                                <option value="<?php echo (int)$d['id']; ?>"><?php echo htmlspecialchars((string)$d['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                            <option value="0"><?php bakery_te('texts.survey_driver_all'); ?></option>
                        </select>
                    </div>
                </div>
                <div class="tc-row">
                    <div>
                        <label for="svKind"><?php bakery_te('texts.survey_kind'); ?></label>
                        <select id="svKind" name="survey_kind">
                            <option value="route_review"><?php bakery_te('texts.survey_kind_route'); ?></option>
                            <option value="store_verify"><?php bakery_te('texts.survey_kind_stores'); ?></option>
                            <option value="route_order"><?php bakery_te('texts.survey_kind_order'); ?></option>
                            <option value="question"><?php bakery_te('texts.survey_kind_question'); ?></option>
                        </select>
                    </div>
                    <div>
                        <label for="svMode"><?php bakery_te('texts.survey_mode'); ?></label>
                        <select id="svMode" name="survey_mode">
                            <option value="link"><?php bakery_te('texts.survey_mode_link'); ?></option>
                            <option value="text_reply"><?php bakery_te('texts.survey_mode_reply'); ?></option>
                        </select>
                    </div>
                </div>
                <div>
                    <label for="svPhone"><?php bakery_te('texts.compose_manual'); ?></label>
                    <input type="text" id="svPhone" name="to_manual" dir="ltr" placeholder="+14155551234" required>
                </div>
                <div>
                    <label for="svDate"><?php bakery_te('common.date'); ?></label>
                    <input type="date" id="svDate" name="date" value="<?php echo htmlspecialchars($surveyComposerDate, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div id="svCustomQuestions">
                    <label><?php bakery_te('texts.survey_questions_label'); ?></label>
                    <div id="svQuestionRows" style="display:grid; gap:8px;">
                        <div class="sv-qrow" style="border:1px solid rgba(0,0,0,.12); border-radius:8px; padding:8px; display:grid; gap:6px;">
                            <input type="text" name="q_text[]" maxlength="300" placeholder="<?php bakery_te('texts.survey_question_placeholder'); ?>">
                            <div class="tc-row">
                                <select name="q_type[]">
                                    <option value="yes_no"><?php bakery_te('texts.survey_type_yes_no'); ?></option>
                                    <option value="choice"><?php bakery_te('texts.survey_type_choice'); ?></option>
                                    <option value="text"><?php bakery_te('texts.survey_type_text'); ?></option>
                                </select>
                                <textarea name="q_options[]" rows="2" placeholder="<?php bakery_te('texts.survey_options_placeholder'); ?>"></textarea>
                            </div>
                        </div>
                    </div>
                    <button type="button" id="svAddQuestion" class="tc-btn" style="margin-top:8px; padding:5px 12px; font-size:13px;"><?php bakery_te('texts.survey_add_question'); ?></button>
                </div>
                <div class="tc-send-row">
                    <span class="tc-hint"><?php bakery_te($liveReady && $credsSane ? 'texts.hint_live' : 'texts.not_connected'); ?></span>
                    <button type="submit" class="tc-btn"><?php bakery_te($liveReady && $credsSane ? 'texts.survey_send_button' : 'texts.not_connected'); ?></button>
                </div>
            </form>
        </section>

        <section class="tc-panel">
            <div class="tc-panel-head">
                <?php bakery_te('texts.surveys_recent_title'); ?>
                <small><?php echo count($surveyRows); ?></small>
            </div>
            <?php if ($surveyRows === []): ?>
                <div class="tc-empty"><?php bakery_te('texts.surveys_none'); ?></div>
            <?php else: ?>
            <ul class="tc-feed">
                <?php foreach ($surveyRows as $s): ?>
                    <?php
                        $detailQs = 'text_comms.php?view=surveys&sid=' . (int)$s['id'];
                        $listTitle = (string)($s['title'] ?? '');
                        if ($listTitle === '' && !empty($s['question'])) {
                            $listTitle = mb_substr((string)$s['question'], 0, 90);
                        }
                    ?>
                    <li>
                        <div class="tc-feed-top">
                            <span>
                                <a href="<?php echo htmlspecialchars($detailQs, ENT_QUOTES, 'UTF-8'); ?>" style="font-weight:600; color:inherit; text-decoration:underline;">
                                    <?php echo htmlspecialchars($listTitle !== '' ? $listTitle : bakery_t('texts.survey_kind_question'), ENT_QUOTES, 'UTF-8'); ?>
                                </a>
                                <?php
                                    $surveyDriverId = (int)($s['driver_id'] ?? 0);
                                    $surveyDriverName = trim((string)($s['driver_name'] ?? ''));
                                    if ($surveyDriverName === '' || $surveyDriverId <= 0) {
                                        $surveyDriverName = (string)bakery_t('texts.survey_driver_hq');
                                    }
                                ?>
                                <span class="tc-survey-driver"><?php echo htmlspecialchars($surveyDriverName, ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="tc-lane"><?php bakery_te($s['kind'] === 'route_review' ? 'texts.survey_kind_route' : ($s['kind'] === 'store_verify' ? 'texts.survey_kind_stores' : ($s['kind'] === 'route_order' ? 'texts.survey_kind_order' : 'texts.survey_kind_question'))); ?></span>
                                <span class="tc-lane"><?php bakery_te($s['audience'] === 'driver' ? 'texts.survey_audience_driver' : 'texts.survey_audience_staff'); ?></span>
                                <span class="tc-status"><?php bakery_te($s['status'] === 'open' ? 'texts.survey_status_open' : 'texts.survey_status_closed'); ?></span>
                            </span>
                            <span><?php echo htmlspecialchars(format_date((string)$s['created_at'], 'M j g:i A'), ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                        <div class="tc-feed-body"><?php echo htmlspecialchars((string)$s['target_phone'], ENT_QUOTES, 'UTF-8'); ?><?php echo $s['delivery_date'] !== null && $s['delivery_date'] !== '' ? ' · ' . htmlspecialchars((string)$s['delivery_date'], ENT_QUOTES, 'UTF-8') : ''; ?></div>
                        <div class="tc-feed-top">
                            <span class="tc-hint">
                                <?php echo (int)$s['response_count']; ?> <?php bakery_te('texts.survey_responses_suffix'); ?>
                                · <a href="<?php echo htmlspecialchars($detailQs, ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_view_results'); ?></a>
                                · <a href="<?php echo htmlspecialchars(bakery_survey_link_url((string)$s['token'], (string)($s['delivery_date'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('texts.survey_open_link'); ?></a>
                            </span>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php else: ?>
<div class="tc-wide">
    <div class="tc-ops">
        <section class="tc-panel tc-metric">
            <div class="tc-panel-head"><?php bakery_te('texts.ops_live'); ?></div>
            <strong><?php bakery_te($liveReady && $credsSane ? 'texts.badge_live' : 'texts.badge_log'); ?></strong>
            <p class="tc-hint"><?php echo htmlspecialchars((string)($ops['from_number'] !== '' ? $ops['from_number'] : bakery_t('texts.ops_no_from')), ENT_QUOTES, 'UTF-8'); ?></p>
        </section>
        <section class="tc-panel tc-metric">
            <div class="tc-panel-head"><?php bakery_te('texts.ops_window'); ?></div>
            <p><strong><?php echo (int)($ops['lanes_window']['customer'] ?? 0); ?></strong> <?php bakery_te('texts.lane_customer'); ?></p>
            <p><strong><?php echo (int)($ops['lanes_window']['test'] ?? 0); ?></strong> <?php bakery_te('texts.lane_test'); ?></p>
            <p><strong><?php echo (int)($ops['lanes_window']['general'] ?? 0); ?></strong> <?php bakery_te('texts.lane_general'); ?></p>
        </section>
        <section class="tc-panel">
            <div class="tc-panel-head"><?php bakery_te('texts.ops_contexts'); ?></div>
            <?php if (empty($ops['contexts'])): ?>
                <div class="tc-empty"><?php bakery_te('texts.feed_empty'); ?></div>
            <?php else: ?>
                <ul class="tc-feed">
                    <?php foreach ($ops['contexts'] as $ctx): ?>
                        <li><?php echo htmlspecialchars((string)$ctx['context_type'], ENT_QUOTES, 'UTF-8'); ?> - <?php echo (int)$ctx['n']; ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <section class="tc-panel">
            <div class="tc-panel-head"><?php bakery_te('texts.compose_purpose'); ?></div>
            <?php bakery_text_render_compose($date, $view, $laneFilter, $selectedPhone, $composeCustomers, $liveReady, $credsSane); ?>
        </section>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    var picker = document.getElementById('toCustomer');
    var manual = document.getElementById('toManual');
    if (picker && manual) {
        picker.addEventListener('change', function () {
            if (picker.value !== '') manual.value = picker.value;
        });
        manual.addEventListener('input', function () {
            if (manual.value.trim() === '') picker.value = '';
        });
    }

    var addBtn = document.getElementById('svAddQuestion');
    var rows = document.getElementById('svQuestionRows');
    if (addBtn && rows) {
        addBtn.addEventListener('click', function () {
            if (rows.children.length >= 12) return;
            var row = document.createElement('div');
            row.className = 'sv-qrow';
            row.style.cssText = 'border:1px solid rgba(0,0,0,.12); border-radius:8px; padding:8px; display:grid; gap:6px;';
            var text = document.createElement('input');
            text.type = 'text';
            text.name = 'q_text[]';
            text.maxLength = 300;
            text.placeholder = <?php echo json_encode((string)bakery_t('texts.survey_question_placeholder')); ?>;
            var grid = document.createElement('div');
            grid.className = 'tc-row';
            var type = document.createElement('select');
            type.name = 'q_type[]';
            [['yes_no', <?php echo json_encode((string)bakery_t('texts.survey_type_yes_no')); ?>],
             ['choice', <?php echo json_encode((string)bakery_t('texts.survey_type_choice')); ?>],
             ['text', <?php echo json_encode((string)bakery_t('texts.survey_type_text')); ?>]].forEach(function (pair) {
                var opt = document.createElement('option');
                opt.value = pair[0];
                opt.textContent = pair[1];
                type.appendChild(opt);
            });
            var opts = document.createElement('textarea');
            opts.name = 'q_options[]';
            opts.rows = 2;
            opts.placeholder = <?php echo json_encode((string)bakery_t('texts.survey_options_placeholder')); ?>;
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'tc-btn';
            remove.style.cssText = 'padding:4px 10px; font-size:12px; background:#b42318;';
            remove.textContent = '\u00d7';
            remove.addEventListener('click', function () { row.remove(); });
            grid.appendChild(type);
            grid.appendChild(opts);
            row.appendChild(text);
            row.appendChild(grid);
            row.appendChild(remove);
            rows.appendChild(row);
        });
    }
})();
</script>
<?php
require_once __DIR__ . '/includes/footer.php';
