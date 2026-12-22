<?php
/**
 * Owner sales board for the manager leads page.
 * Sales reps never see this. No schema change: activity kind is used only
 * when loop 06's kind column is already on lead_activity.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_sales_board_can_view(): bool
{
    return function_exists('bakery_user_has_role')
        && bakery_user_has_role(['administrator', 'manager']);
}

/**
 * Inclusive window: $days calendar days ending on $today.
 *
 * @return array{start:string,end:string}
 */
function bakery_sales_board_window(string $today, int $days): array
{
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', substr($today, 0, 10));
    if (!$end instanceof DateTimeImmutable || $days < 1) {
        return ['start' => '', 'end' => ''];
    }
    return [
        'start' => $end->modify('-' . ($days - 1) . ' days')->format('Y-m-d'),
        'end' => $end->format('Y-m-d'),
    ];
}

function bakery_sales_board_has_kind(PDO $db): bool
{
    return function_exists('column_exists') && column_exists($db, 'lead_activity', 'kind');
}

/**
 * Last activity date per lead. One query.
 *
 * @return array<int, string>
 */
function bakery_sales_board_last_touches(PDO $db): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'lead_activity')) {
        return [];
    }
    $rows = $db->query(
        'SELECT lead_id, MAX(activity_date) AS last_touch
         FROM lead_activity
         GROUP BY lead_id'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $map = [];
    foreach ($rows as $row) {
        $id = (int)($row['lead_id'] ?? 0);
        $day = substr((string)($row['last_touch'] ?? ''), 0, 10);
        if ($id > 0 && $day !== '') {
            $map[$id] = $day;
        }
    }
    return $map;
}

function bakery_sales_board_is_stale(?string $lastTouch, string $today): bool
{
    $cutoff = bakery_sales_board_window($today, 30);
    if ($cutoff['start'] === '') {
        return false;
    }
    if ($lastTouch === null || $lastTouch === '') {
        return true;
    }
    return substr($lastTouch, 0, 10) < $cutoff['start'];
}

/**
 * @return array<string, mixed>|null
 */
function bakery_sales_board_load(PDO $db, string $today): ?array
{
    if (!bakery_sales_board_can_view() || !bakery_sales_leads_ready($db)) {
        return null;
    }
    $week = bakery_sales_board_window($today, 7);
    $monthWindow = bakery_sales_board_window($today, 30);
    if ($week['start'] === '' || $monthWindow['start'] === '') {
        return null;
    }
    $hasKind = bakery_sales_board_has_kind($db);
    $kindSelect = $hasKind ? ', a.kind' : '';
    $monthStart = substr($today, 0, 7) . '-01';
    $activityStart = $monthStart < $monthWindow['start'] ? $monthStart : $monthWindow['start'];

    $reps = [];
    $userStmt = $db->query(
        "SELECT u.id, u.display_name
         FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         WHERE r.slug = 'sales' AND u.is_active = 1
         ORDER BY u.display_name ASC, u.id ASC"
    );
    foreach ($userStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $user) {
        $id = (int)($user['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $reps[$id] = [
            'user_id' => $id,
            'name' => (string)($user['display_name'] ?? ''),
            'days7' => 0,
            'days30' => 0,
            'kinds7' => [],
            'kinds30' => [],
        ];
    }

    $activity = $db->prepare(
        'SELECT a.lead_id, a.user_id, a.activity_date, a.stage_from, a.stage_to' . $kindSelect . '
         FROM lead_activity a
         WHERE a.activity_date >= ? AND a.activity_date <= ?'
    );
    $activity->execute([$activityStart, $monthWindow['end']]);
    $stageMoves7 = 0;
    $stageMoves30 = 0;
    $wins = 0;
    $wonLeads = [];
    $activity7 = 0;
    foreach ($activity->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $day = substr((string)($row['activity_date'] ?? ''), 0, 10);
        $userId = (int)($row['user_id'] ?? 0);
        $kind = 'touch';
        if ($hasKind) {
            $rawKind = strtolower(trim((string)($row['kind'] ?? '')));
            $kind = $rawKind !== '' ? $rawKind : 'touch';
        }
        $inWeek = $day >= $week['start'] && $day <= $week['end'];
        $inMonthWindow = $day >= $monthWindow['start'] && $day <= $monthWindow['end'];
        if ($inWeek) {
            $activity7++;
        }
        if ($inMonthWindow && isset($reps[$userId])) {
            $reps[$userId]['days30']++;
            $reps[$userId]['kinds30'][$kind] = (int)($reps[$userId]['kinds30'][$kind] ?? 0) + 1;
            if ($inWeek) {
                $reps[$userId]['days7']++;
                $reps[$userId]['kinds7'][$kind] = (int)($reps[$userId]['kinds7'][$kind] ?? 0) + 1;
            }
        }
        $from = trim((string)($row['stage_from'] ?? ''));
        $to = trim((string)($row['stage_to'] ?? ''));
        if ($inMonthWindow && $to !== '' && strcasecmp($to, $from) !== 0) {
            $stageMoves30++;
            if ($inWeek) {
                $stageMoves7++;
            }
        }
        if ($to === 'Won' && $day >= $monthStart && $day <= $today) {
            $wonLeads[(int)($row['lead_id'] ?? 0)] = true;
        }
    }
    unset($wonLeads[0]);
    $wins = count($wonLeads);

    $signup = ['made' => 0, 'opened' => 0, 'signed_up' => 0, 'confirmed' => 0, 'ready' => false];
    if (function_exists('table_exists') && table_exists($db, 'lead_signups')) {
        $signup['ready'] = true;
        $signupRow = $db->query(
            'SELECT
                COUNT(*) AS made,
                SUM(opened_at IS NOT NULL) AS opened,
                SUM(completed_at IS NOT NULL) AS signed_up,
                SUM(confirmed_at IS NOT NULL) AS confirmed
             FROM lead_signups'
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $signup['made'] = (int)($signupRow['made'] ?? 0);
        $signup['opened'] = (int)($signupRow['opened'] ?? 0);
        $signup['signed_up'] = (int)($signupRow['signed_up'] ?? 0);
        $signup['confirmed'] = (int)($signupRow['confirmed'] ?? 0);
    }

    $funnel = array_fill_keys(bakery_sales_leads_stages(), 0);
    $stageRows = $db->query('SELECT stage, COUNT(*) AS n FROM leads GROUP BY stage')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($stageRows as $stageRow) {
        $stage = (string)($stageRow['stage'] ?? '');
        if (array_key_exists($stage, $funnel)) {
            $funnel[$stage] = (int)$stageRow['n'];
        }
    }

    $lastTouches = bakery_sales_board_last_touches($db);
    $staleBefore = $monthWindow['start'];
    $candidates = $db->query(
        "SELECT id, external_id, customer_name, priority, stage, phone, contact_channel
         FROM leads
         WHERE UPPER(priority) IN ('A', 'B')
           AND (stage IS NULL OR stage NOT IN ('Won', 'Lost'))
         ORDER BY CASE UPPER(priority) WHEN 'A' THEN 1 ELSE 2 END, customer_name ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $callNext = [];
    foreach ($candidates as $candidate) {
        $leadId = (int)($candidate['id'] ?? 0);
        $touch = $lastTouches[$leadId] ?? '';
        if ($touch !== '' && $touch >= $staleBefore) {
            continue;
        }
        $callNext[] = [
            'id' => $leadId,
            'external_id' => trim((string)($candidate['external_id'] ?? '')),
            'name' => (string)($candidate['customer_name'] ?? ''),
            'priority' => strtoupper(trim((string)($candidate['priority'] ?? ''))),
            'last_touch' => $touch,
            'phone' => trim((string)($candidate['phone'] ?? '')),
        ];
    }
    usort($callNext, static function (array $left, array $right): int {
        $priority = (($left['priority'] ?? '') === 'A' ? 0 : 1) <=> (($right['priority'] ?? '') === 'A' ? 0 : 1);
        if ($priority !== 0) {
            return $priority;
        }
        $leftTouch = (string)($left['last_touch'] ?? '');
        $rightTouch = (string)($right['last_touch'] ?? '');
        if ($leftTouch === '' && $rightTouch !== '') {
            return -1;
        }
        if ($rightTouch === '' && $leftTouch !== '') {
            return 1;
        }
        $touchOrder = strcmp($leftTouch, $rightTouch);
        if ($touchOrder !== 0) {
            return $touchOrder;
        }
        return ((int)($left['id'] ?? 0)) <=> ((int)($right['id'] ?? 0));
    });
    $callNext = array_slice($callNext, 0, 10);

    return [
        'today' => $today,
        'has_kind' => $hasKind,
        'reps' => array_values($reps),
        'stage_moves_7' => $stageMoves7,
        'stage_moves_30' => $stageMoves30,
        'signup' => $signup,
        'wins_month' => $wins,
        'funnel' => $funnel,
        'call_next' => $callNext,
        'last_touches' => $lastTouches,
        'activity_7' => $activity7,
    ];
}

/**
 * Count activity rows in the 7-day window. Used by the board test.
 */
function bakery_sales_board_activity_count(PDO $db, string $today, int $days): int
{
    $window = bakery_sales_board_window($today, $days);
    if ($window['start'] === '' || !bakery_sales_leads_ready($db)) {
        return 0;
    }
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM lead_activity WHERE activity_date >= ? AND activity_date <= ?'
    );
    $stmt->execute([$window['start'], $window['end']]);
    return (int)$stmt->fetchColumn();
}

/**
 * @param array<string, mixed> $board
 */
function bakery_sales_board_html(array $board): string
{
    $h = static function ($value): string {
        return bakery_sales_leads_h((string)$value);
    };
    $t = static function (string $key, array $params = []): string {
        return bakery_t($key, $params);
    };
    $html = '<section class="sales-board" data-sales-board="1">';
    $html .= '<h2>' . $h($t('sales_board.title')) . '</h2>';
    $html .= '<p class="sales-board-help">' . $h($t('sales_board.help')) . '</p>';

    $html .= '<h3>' . $h($t('sales_board.activity')) . '</h3>';
    $reps = isset($board['reps']) && is_array($board['reps']) ? $board['reps'] : [];
    if ($reps === []) {
        $html .= '<p>' . $h($t('sales_board.no_reps')) . '</p>';
    } else {
        $html .= '<div class="sales-leads-table-wrap"><table class="sales-leads-table"><thead><tr>';
        $html .= '<th>' . $h($t('sales_board.rep')) . '</th>';
        $html .= '<th>' . $h($t('sales_board.days7')) . '</th>';
        $html .= '<th>' . $h($t('sales_board.days30')) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($reps as $rep) {
            $kinds7 = isset($rep['kinds7']) && is_array($rep['kinds7']) ? $rep['kinds7'] : [];
            $kinds30 = isset($rep['kinds30']) && is_array($rep['kinds30']) ? $rep['kinds30'] : [];
            $html .= '<tr data-sales-board-rep-7="' . (int)($rep['days7'] ?? 0) . '">';
            $html .= '<td>' . $h((string)($rep['name'] ?? '')) . '</td>';
            $html .= '<td>' . (int)($rep['days7'] ?? 0) . bakery_sales_board_kind_note($kinds7, !empty($board['has_kind'])) . '</td>';
            $html .= '<td>' . (int)($rep['days30'] ?? 0) . bakery_sales_board_kind_note($kinds30, !empty($board['has_kind'])) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';
    }

    $html .= '<p>' . $h($t('sales_board.stage_moves', [
        'week' => (string)(int)($board['stage_moves_7'] ?? 0),
        'month' => (string)(int)($board['stage_moves_30'] ?? 0),
    ])) . '</p>';

    $signup = isset($board['signup']) && is_array($board['signup']) ? $board['signup'] : [];
    if (!empty($signup['ready'])) {
        $html .= '<p data-sales-board-signup="1">' . $h($t('sales_board.signup_funnel', [
            'made' => (string)(int)($signup['made'] ?? 0),
            'opened' => (string)(int)($signup['opened'] ?? 0),
            'signed' => (string)(int)($signup['signed_up'] ?? 0),
            'confirmed' => (string)(int)($signup['confirmed'] ?? 0),
        ])) . '</p>';
    } else {
        $html .= '<p>' . $h($t('sales_board.signup_unavailable')) . '</p>';
    }

    $html .= '<p data-sales-board-wins="' . (int)($board['wins_month'] ?? 0) . '">' . $h($t('sales_board.wins', [
        'count' => (string)(int)($board['wins_month'] ?? 0),
    ])) . '</p>';

    $html .= '<h3>' . $h($t('sales_board.funnel')) . '</h3>';
    $html .= '<ul class="sales-board-funnel">';
    $funnel = isset($board['funnel']) && is_array($board['funnel']) ? $board['funnel'] : [];
    foreach (bakery_sales_leads_stages() as $stage) {
        $html .= '<li><a href="' . $h(BASE_URL . 'leads.php?stage=' . rawurlencode($stage) . ($stage === 'Lost' ? '&show_lost=1' : '')) . '">';
        $html .= $h($t('leads.stage.' . $stage)) . '</a> ' . (int)($funnel[$stage] ?? 0) . '</li>';
    }
    $html .= '</ul>';

    $html .= '<h3>' . $h($t('sales_board.call_next')) . '</h3>';
    $html .= '<p class="sales-board-help">' . $h($t('sales_board.call_next_help')) . '</p>';
    $callNext = isset($board['call_next']) && is_array($board['call_next']) ? $board['call_next'] : [];
    if ($callNext === []) {
        $html .= '<p>' . $h($t('sales_board.call_next_empty')) . '</p>';
    } else {
        $html .= '<ol class="sales-board-call">';
        foreach ($callNext as $item) {
            $key = trim((string)($item['external_id'] ?? ''));
            if ($key === '') {
                $key = (string)(int)($item['id'] ?? 0);
            }
            $href = BASE_URL . 'leads.php?lead=' . rawurlencode($key);
            $touch = trim((string)($item['last_touch'] ?? ''));
            $touchLabel = $touch === '' ? $t('sales_board.never_touched') : $touch;
            $html .= '<li><a href="' . $h($href) . '">' . $h((string)($item['name'] ?? '')) . '</a>';
            $html .= ' · ' . $h((string)($item['priority'] ?? ''));
            $html .= ' · ' . $h($touchLabel) . '</li>';
        }
        $html .= '</ol>';
    }

    $html .= '<p><a class="btn btn-secondary sales-board-cleanup" href="' . $h(BASE_URL . 'leads.php?cleanup=1') . '">' . $h($t('sales_board.open_cleanup')) . '</a></p>';
    $html .= '</section>';
    return $html;
}

/**
 * @param array<string, int> $kinds
 */
function bakery_sales_board_kind_note(array $kinds, bool $hasKind): string
{
    if ($kinds === []) {
        return '';
    }
    if (!$hasKind) {
        return ' <span class="sales-board-kinds">' . bakery_sales_leads_h(bakery_t('sales_board.touches')) . '</span>';
    }
    $bits = [];
    foreach ($kinds as $kind => $count) {
        $bits[] = (string)$kind . ' ' . (int)$count;
    }
    return ' <span class="sales-board-kinds">' . bakery_sales_leads_h(implode(', ', $bits)) . '</span>';
}
