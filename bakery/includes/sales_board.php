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
    if (!function_exists('bakery_schema_table_columns')) {
        return function_exists('column_exists') && column_exists($db, 'lead_activity', 'kind');
    }
    $columns = bakery_schema_table_columns($db, 'lead_activity');
    return is_array($columns) && isset($columns['kind']);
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
    $map = [];
    foreach (bakery_sales_board_touch_rows($db) as $row) {
        $id = (int)($row['lead_id'] ?? 0);
        $day = substr((string)($row['activity_date'] ?? ''), 0, 10);
        if ($id <= 0 || $day === '') {
            continue;
        }
        if (!isset($map[$id]) || $day > $map[$id]) {
            $map[$id] = $day;
        }
    }
    return $map;
}

/**
 * Human contact rows, oldest first. One query for the request.
 *
 * @return list<array<string, mixed>>
 */
function bakery_sales_board_touch_rows(PDO $db): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    if (!function_exists('table_exists') || !table_exists($db, 'lead_activity')) {
        $cache = [];
        return $cache;
    }
    $hasKind = bakery_sales_board_has_kind($db);
    $kindSelect = $hasKind ? ', a.kind' : '';
    $cache = $db->query(
        'SELECT a.lead_id, a.user_id, a.activity_date, a.note, a.stage_from, a.stage_to' . $kindSelect . '
         FROM lead_activity a
         WHERE ' . bakery_sales_touch_where_sql('a', $db) . '
         ORDER BY a.activity_date ASC, a.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    return $cache;
}

/**
 * Apply the manager list filters to rows already loaded for the board.
 *
 * @param list<array<string, mixed>> $rows
 * @param array<string, mixed> $filters
 * @param list<array{id:int,name:string}> $zones
 * @return list<array<string, mixed>>
 */
function bakery_sales_board_filter_rows(array $rows, array $filters, array $zones): array
{
    $zoneNames = [];
    foreach ($zones as $zone) {
        $zoneNames[(int)$zone['id']] = (string)$zone['name'];
    }
    $stage = (string)($filters['stage'] ?? '');
    $stages = [];
    foreach ((array)($filters['stages'] ?? []) as $oneStage) {
        $oneStage = (string)$oneStage;
        if (in_array($oneStage, bakery_sales_leads_stages(), true) && !in_array($oneStage, $stages, true)) {
            $stages[] = $oneStage;
        }
    }
    $priority = strtoupper(trim((string)($filters['priority'] ?? '')));
    $zone = trim((string)($filters['zone'] ?? ''));
    $showLost = (string)($filters['show_lost'] ?? '') === '1';
    $followups = (string)($filters['followups'] ?? '') === '1';
    $kept = [];
    foreach ($rows as $row) {
        $rowStage = (string)($row['stage'] ?? '');
        if ($stage !== '' && $rowStage !== $stage) {
            continue;
        }
        if ($stage === '' && $stages !== [] && !in_array($rowStage, $stages, true)) {
            continue;
        }
        if ($stage === '' && $stages === [] && !$showLost && $rowStage === 'Lost') {
            continue;
        }
        if ($followups) {
            $nextDate = substr((string)($row['next_action_date'] ?? ''), 0, 10);
            if ($nextDate === '' || $rowStage === 'Lost') {
                continue;
            }
        }
        if ($priority !== '' && strtoupper(trim((string)($row['priority'] ?? ''))) !== $priority) {
            continue;
        }
        $zoneId = $row['zone_id'] ?? null;
        if ($zone === 'none' && $zoneId !== null && $zoneId !== '') {
            continue;
        }
        if ($zone !== '' && $zone !== 'none' && (string)$zoneId !== $zone) {
            continue;
        }
        $row['zone_name'] = ($zoneId !== null && $zoneId !== '' && isset($zoneNames[(int)$zoneId])) ? $zoneNames[(int)$zoneId] : '';
        $kept[] = $row;
    }
    usort($kept, static function (array $left, array $right): int {
        $leftDate = substr((string)($left['next_action_date'] ?? ''), 0, 10);
        $rightDate = substr((string)($right['next_action_date'] ?? ''), 0, 10);
        $leftMissing = $leftDate === '' ? 1 : 0;
        $rightMissing = $rightDate === '' ? 1 : 0;
        if ($leftMissing !== $rightMissing) {
            return $leftMissing <=> $rightMissing;
        }
        if ($leftDate !== $rightDate) {
            return strcmp($leftDate, $rightDate);
        }
        $rank = ['A' => 1, 'B' => 2, 'C' => 3];
        $leftRank = $rank[strtoupper((string)($left['priority'] ?? ''))] ?? 4;
        $rightRank = $rank[strtoupper((string)($right['priority'] ?? ''))] ?? 4;
        if ($leftRank !== $rightRank) {
            return $leftRank <=> $rightRank;
        }
        $name = strcasecmp((string)($left['customer_name'] ?? ''), (string)($right['customer_name'] ?? ''));
        if ($name !== 0) {
            return $name;
        }
        return ((int)($left['id'] ?? 0)) <=> ((int)($right['id'] ?? 0));
    });
    return $kept;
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
    $signupReady = function_exists('table_exists') && table_exists($db, 'lead_signups');
    $kindSelect = $hasKind ? ', a.kind' : ', NULL AS kind';
    $signupSql = $signupReady
        ? "SELECT 'signup' AS src, s.id AS id, COALESCE(c.name, l.customer_name) AS name,
                  s.lead_id AS n1, s.customer_id AS n2,
                  (s.opened_at IS NOT NULL) AS n3, (s.completed_at IS NOT NULL) AS n4,
                  s.completed_at AS d1, s.confirmed_at AS d2, s.opened_at AS d3, l.external_id AS d4,
                  NULL AS t1, NULL AS t2, NULL AS t3, NULL AS t4, NULL AS t5, NULL AS t6, NULL AS t7
           FROM lead_signups s
           JOIN leads l ON l.id = s.lead_id
           LEFT JOIN customers c ON c.id = s.customer_id"
        : "SELECT 'signup' AS src, NULL, NULL, NULL, NULL, 0, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL
           WHERE 0";
    $packed = $db->query(
        "SELECT 'rep' AS src, u.id AS id, u.display_name AS name, NULL AS n1, NULL AS n2, NULL AS n3, NULL AS n4,
                NULL AS d1, NULL AS d2, NULL AS d3, NULL AS d4, NULL AS t1, NULL AS t2, NULL AS t3, NULL AS t4, NULL AS t5, NULL AS t6, NULL AS t7
         FROM users u INNER JOIN roles r ON r.id = u.role_id
         WHERE r.slug = 'sales' AND u.is_active = 1
         UNION ALL
         SELECT 'act', a.lead_id, sr.slug, a.user_id, NULL, NULL, NULL,
                a.activity_date, a.stage_from, a.stage_to, a.note, a.note, NULL, NULL, NULL, NULL, NULL, " . ($hasKind ? 'a.kind' : 'NULL') . "
         FROM lead_activity a
         LEFT JOIN users su ON su.id = a.user_id
         LEFT JOIN roles sr ON sr.id = su.role_id
         UNION ALL
         " . $signupSql . "
         UNION ALL
         SELECT 'lead', l.id, l.customer_name, l.priority, l.stage, l.zone_id, l.fit_score,
                l.next_action_date, l.external_id, l.phone, l.contact_channel, l.route_fit, l.next_action, l.address, l.customer_id, NULL, NULL, NULL
         FROM leads l"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $activityRows = [];
    $leadRows = [];
    $signupRows = [];
    foreach ($packed as $packRow) {
        $src = (string)($packRow['src'] ?? '');
        if ($src === 'rep') {
            $user = ['id' => $packRow['id'], 'display_name' => $packRow['name']];
        } elseif ($src === 'act') {
            $activityRows[] = [
                'lead_id' => $packRow['id'],
                'user_id' => $packRow['n1'],
                'role_slug' => (string)($packRow['name'] ?? ''),
                'activity_date' => $packRow['d1'],
                'stage_from' => $packRow['d2'],
                'stage_to' => $packRow['d3'],
                'note' => $packRow['d4'],
                'kind' => $packRow['t7'],
            ];
            continue;
        } elseif ($src === 'signup') {
            if ((int)($packRow['id'] ?? 0) > 0) {
                $signupRows[] = $packRow;
            }
            continue;
        } elseif ($src === 'lead') {
            $leadRows[] = [
                'id' => $packRow['id'],
                'customer_name' => $packRow['name'],
                'priority' => $packRow['n1'],
                'stage' => $packRow['n2'],
                'zone_id' => $packRow['n3'],
                'fit_score' => $packRow['n4'],
                'next_action_date' => $packRow['d1'],
                'external_id' => $packRow['d2'],
                'phone' => $packRow['d3'],
                'contact_channel' => $packRow['d4'],
                'route_fit' => $packRow['t1'],
                'next_action' => $packRow['t2'],
                'address' => $packRow['t3'],
                'customer_id' => $packRow['t4'],
            ];
            continue;
        } else {
            continue;
        }
        $userStmtRow = $user;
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

    $stageMoves7 = 0;
    $stageMoves30 = 0;
    $wins = 0;
    $wonLeads = [];
    $activity7 = 0;
    $lastTouches = [];
    foreach ($activityRows as $row) {
        $day = substr((string)($row['activity_date'] ?? ''), 0, 10);
        $userId = (int)($row['user_id'] ?? 0);
        $kind = 'touch';
        if ($hasKind) {
            $rawKind = strtolower(trim((string)($row['kind'] ?? '')));
            $kind = $rawKind !== '' ? $rawKind : 'touch';
        }
        $inWeek = $day >= $week['start'] && $day <= $week['end'];
        $inMonthWindow = $day >= $monthWindow['start'] && $day <= $monthWindow['end'];
        $isTouch = bakery_sales_board_row_is_touch($row);
        $leadIdForTouch = (int)($row['lead_id'] ?? 0);
        if ($isTouch && $leadIdForTouch > 0 && (!isset($lastTouches[$leadIdForTouch]) || $day > $lastTouches[$leadIdForTouch])) {
            $lastTouches[$leadIdForTouch] = $day;
        }
        if ($day < $activityStart || $day > $monthWindow['end']) {
            continue;
        }
        if ($inWeek && $isTouch) {
            $activity7++;
        }
        if ($isTouch && $inMonthWindow && isset($reps[$userId])) {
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

    $signup = ['made' => 0, 'opened' => 0, 'signed_up' => 0, 'confirmed' => 0, 'ready' => $signupReady];
    $signupsWaiting = [];
    if ($signupReady) {
        foreach ($signupRows as $signupRow) {
            $signup['made']++;
            if (!empty($signupRow['n3'])) {
                $signup['opened']++;
            }
            if (!empty($signupRow['n4'])) {
                $signup['signed_up']++;
            }
            $confirmedAt = trim((string)($signupRow['d2'] ?? ''));
            if ($confirmedAt !== '') {
                $signup['confirmed']++;
            }
            $completedAt = trim((string)($signupRow['d1'] ?? ''));
            if ($completedAt !== '' && $confirmedAt === '') {
                $signupsWaiting[] = [
                    'id' => (int)($signupRow['id'] ?? 0),
                    'lead_id' => (int)($signupRow['n1'] ?? 0),
                    'customer_id' => (int)($signupRow['n2'] ?? 0),
                    'completed_at' => $completedAt,
                    'external_id' => trim((string)($signupRow['d4'] ?? '')),
                    'name' => (string)($signupRow['name'] ?? ''),
                ];
            }
        }
        usort($signupsWaiting, static function (array $left, array $right): int {
            $byDate = strcmp((string)($left['completed_at'] ?? ''), (string)($right['completed_at'] ?? ''));
            if ($byDate !== 0) {
                return $byDate;
            }
            return ((int)($left['id'] ?? 0)) <=> ((int)($right['id'] ?? 0));
        });
    }

    $funnel = array_fill_keys(bakery_sales_leads_stages(), 0);
    foreach ($leadRows as $stageRow) {
        $stage = (string)($stageRow['stage'] ?? '');
        if (array_key_exists($stage, $funnel)) {
            $funnel[$stage]++;
        }
    }

    $staleBefore = $monthWindow['start'];
    $callNext = [];
    foreach ($leadRows as $candidate) {
        $priority = strtoupper(trim((string)($candidate['priority'] ?? '')));
        $stage = (string)($candidate['stage'] ?? '');
        if (!in_array($priority, ['A', 'B'], true) || in_array($stage, ['Won', 'Lost'], true)) {
            continue;
        }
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
        'lead_rows' => $leadRows,
        'signups_waiting' => $signupsWaiting,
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
        'SELECT COUNT(*) FROM lead_activity a WHERE a.activity_date >= ? AND a.activity_date <= ? AND ' . bakery_sales_touch_where_sql('a', $db)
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
        $html .= '<p data-sales-board-signup="1">' . $h($t('sales_board.signup_all_time')) . ' ' . $h($t('sales_board.signup_funnel', [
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
        return ' <span class="sales-board-kinds">' . bakery_sales_leads_h(bakery_sales_board_label('sales_board.touches', 'touches', 'contactos')) . '</span>';
    }
    $bits = [];
    foreach ($kinds as $kind => $count) {
        $bits[] = bakery_sales_board_kind_label((string)$kind) . ' ' . (int)$count;
    }
    return ' <span class="sales-board-kinds">' . bakery_sales_leads_h(implode(', ', $bits)) . '</span>';
}

function bakery_sales_board_label(string $key, string $english, string $spanish): string
{
    $text = function_exists('bakery_t') ? bakery_t($key) : $key;
    if ($text !== $key) {
        return $text;
    }
    $locale = function_exists('bakery_locale') ? bakery_locale() : 'en';
    return $locale === 'es' ? $spanish : $english;
}

function bakery_sales_board_kind_label(string $kind): string
{
    $kind = strtolower(trim($kind));
    if ($kind === '' || $kind === 'touch') {
        return bakery_sales_board_label('sales_board.touches', 'touches', 'contactos');
    }
    $english = [
        'visit' => 'Visit',
        'call' => 'Call',
        'text' => 'Text',
        'email' => 'Email',
        'sample' => 'Sample',
        'no_answer' => 'No answer',
        'not_interested' => 'Not interested',
    ];
    $spanish = [
        'visit' => 'Visita',
        'call' => 'Llamada',
        'text' => 'Mensaje',
        'email' => 'Correo',
        'sample' => 'Muestra',
        'no_answer' => 'No contestó',
        'not_interested' => 'No le interesa',
    ];
    $fallbackEn = $english[$kind] ?? ucfirst(str_replace('_', ' ', $kind));
    $fallbackEs = $spanish[$kind] ?? str_replace('_', ' ', $kind);
    return bakery_sales_board_label('sales_touch.kind.' . $kind, $fallbackEn, $fallbackEs);
}

/**
 * @param array<string, mixed> $row
 */
function bakery_sales_board_row_is_touch(array $row): bool
{
    if ((int)($row['user_id'] ?? 0) <= 0) {
        return false;
    }
    if ((string)($row['role_slug'] ?? '') !== 'sales') {
        return false;
    }
    $note = $row['note'] ?? null;
    $from = $row['stage_from'] ?? null;
    $noteEmpty = $note === null || trim((string)$note) === '';
    $fromEmpty = $from === null || trim((string)$from) === '';
    return !($noteEmpty && $fromEmpty);
}
