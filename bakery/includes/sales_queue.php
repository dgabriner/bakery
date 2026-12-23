<?php
/**
 * Today's plan for Sales Home.
 *
 * Four groups replace the old unlimited "needs a follow-up" list:
 * Today, Overdue (up to 14 days), Long overdue (count until asked),
 * and Next 7 days. Rows group by zone, then neighbourhood.
 *
 * Thresholds live in the constant block below so they are easy to change.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/sales_leads.php';
require_once __DIR__ . '/ui.php';

const BAKERY_SALES_QUEUE_OVERDUE_DAYS = 14;
const BAKERY_SALES_QUEUE_NEXT_DAYS = 7;
const BAKERY_SALES_QUEUE_ROUTE_STOPS = 9;
const BAKERY_SALES_QUEUE_SNOOZE_DAYS = 7;

/**
 * Sales Home statement count on main, measured 2026-12-22 on bakerysf_test
 * with four fixture follow-ups (today, 3 days ago, 30 days ago, in 5 days).
 * The page request ran 12 statements, including session, schema checks,
 * sign-ups, stage counts, the unlimited due list, last notes, and the
 * request log. After this loop the same request must stay under that.
 */
const BAKERY_SALES_HOME_STATEMENTS_BEFORE = 12;

/**
 * @return array{overdue_days:int,next_days:int,route_stops:int,snooze_days:int}
 */
function bakery_sales_queue_thresholds(): array
{
    return [
        'overdue_days' => BAKERY_SALES_QUEUE_OVERDUE_DAYS,
        'next_days' => BAKERY_SALES_QUEUE_NEXT_DAYS,
        'route_stops' => BAKERY_SALES_QUEUE_ROUTE_STOPS,
        'snooze_days' => BAKERY_SALES_QUEUE_SNOOZE_DAYS,
    ];
}

function bakery_sales_queue_date_ok(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $date;
}

function bakery_sales_queue_shift(string $date, int $days): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Sales queue date must be YYYY-MM-DD');
    }
    $shifted = $days >= 0
        ? $parsed->add(new DateInterval('P' . $days . 'D'))
        : $parsed->sub(new DateInterval('P' . abs($days) . 'D'));
    return $shifted->format('Y-m-d');
}

/**
 * today | overdue | long | next | ''
 */
function bakery_sales_queue_bucket(array $row, string $today): string
{
    $date = substr((string)($row['next_action_date'] ?? ''), 0, 10);
    if (!bakery_sales_queue_date_ok($date) || !bakery_sales_queue_date_ok($today)) {
        return '';
    }
    if ($date === $today) {
        return 'today';
    }
    if ($date > $today) {
        $limit = bakery_sales_queue_shift($today, BAKERY_SALES_QUEUE_NEXT_DAYS);
        return $date <= $limit ? 'next' : '';
    }
    $oldestRecent = bakery_sales_queue_shift($today, -BAKERY_SALES_QUEUE_OVERDUE_DAYS);
    return $date >= $oldestRecent ? 'overdue' : 'long';
}

function bakery_sales_queue_phone(array $row): string
{
    $phone = trim((string)($row['phone'] ?? ''));
    if ($phone !== '') {
        return $phone;
    }
    $parsed = bakery_sales_leads_parse_phone((string)($row['contact_channel'] ?? ''));
    return $parsed !== null ? $parsed : '';
}

function bakery_sales_queue_tel(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    return $digits !== '' ? 'tel:' . $digits : '';
}

function bakery_sales_queue_address(array $row): string
{
    return trim((string)($row['address'] ?? ''));
}

function bakery_sales_queue_maps_search_url(string $address): string
{
    $address = trim($address);
    if ($address === '') {
        return '';
    }
    return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($address) . '&travelmode=driving';
}

/**
 * Plain Google Maps directions URL. No API key and no geocoding.
 * Stops stay in the listed order, capped at BAKERY_SALES_QUEUE_ROUTE_STOPS.
 *
 * @param list<string> $addresses
 */
function bakery_sales_queue_route_url(array $addresses): string
{
    $stops = [];
    foreach ($addresses as $address) {
        $address = trim((string)$address);
        if ($address === '') {
            continue;
        }
        $stops[] = $address;
        if (count($stops) >= BAKERY_SALES_QUEUE_ROUTE_STOPS) {
            break;
        }
    }
    if ($stops === []) {
        return '';
    }
    if (count($stops) === 1) {
        return bakery_sales_queue_maps_search_url($stops[0]);
    }
    $encoded = [];
    foreach ($stops as $stop) {
        $encoded[] = rawurlencode($stop);
    }
    return 'https://www.google.com/maps/dir/' . implode('/', $encoded);
}

function bakery_sales_queue_group_label(array $row): string
{
    $zone = trim((string)($row['zone_name'] ?? ''));
    if ($zone !== '') {
        return $zone;
    }
    $neighborhood = trim((string)($row['neighborhood'] ?? ''));
    if ($neighborhood !== '') {
        return $neighborhood;
    }
    return '';
}

function bakery_sales_queue_touch_age(?string $lastTouch, string $today): ?int
{
    $lastTouch = substr(trim((string)$lastTouch), 0, 10);
    if (!bakery_sales_queue_date_ok($lastTouch) || !bakery_sales_queue_date_ok($today)) {
        return null;
    }
    $from = DateTimeImmutable::createFromFormat('!Y-m-d', $lastTouch);
    $to = DateTimeImmutable::createFromFormat('!Y-m-d', $today);
    if (!$from || !$to) {
        return null;
    }
    return (int)$from->diff($to)->format('%r%a');
}

function bakery_sales_queue_touch_label(?string $lastTouch, string $today): string
{
    $age = bakery_sales_queue_touch_age($lastTouch, $today);
    if ($age === null) {
        return bakery_t('sales_home.touch_never');
    }
    if ($age <= 0) {
        return bakery_t('sales_home.touch_today');
    }
    if ($age === 1) {
        return bakery_t('sales_home.touch_yesterday');
    }
    return bakery_t('sales_home.touch_days', ['days' => (string)$age]);
}

/**
 * True when loop 06's kind column is installed. One SHOW COLUMNS per request.
 */
function bakery_sales_queue_activity_has_kind(PDO $db): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $cols = $db->query('SHOW COLUMNS FROM lead_activity')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $ready = in_array('kind', $cols, true);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * SQL that is true for a contact touch on lead_activity alias $alias.
 *
 * A touch is a call, visit, text, email, or a loop 06 one-tap kind, logged
 * by any signed-in person. Creation rows, import rows, snooze rows, and
 * clean-up rows do not count. This is the fallback until
 * bakery_sales_touch_where_sql() from loop 08 is on the branch.
 */
function bakery_sales_queue_touch_sql(PDO $db, string $alias = 'a'): string
{
    if ($alias !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
        throw new InvalidArgumentException('Invalid activity alias');
    }
    $col = static function (string $name) use ($alias): string {
        return ($alias !== '' ? $alias . '.' : '') . $name;
    };
    $system = [
        $col('note') . " LIKE 'Merged lead %'",
        $col('note') . " LIKE 'Se unió el lead %'",
        $col('note') . " LIKE 'Converted to customer %'",
        $col('note') . " LIKE 'Convertido al cliente %'",
        $col('note') . " LIKE 'Sample drop order %'",
        $col('note') . " LIKE 'Pedido de muestra %'",
        $col('note') . " LIKE 'Sign-up link made%'",
        $col('note') . " LIKE 'Enlace de registro creado%'",
        $col('note') . " LIKE 'Signed up through %'",
        $col('note') . " LIKE 'Se registró con el enlace %'",
        $col('note') . " LIKE 'Deliveries confirmed:%'",
        $col('note') . " LIKE 'Entregas confirmadas:%'",
        $col('note') . " LIKE 'Snoozed %'",
        $col('note') . " LIKE 'Pospuesto %'",
        $col('note') . " LIKE 'sales_home.snooze_note%'",
        $col('note') . " LIKE 'Zone set to %'",
        $col('note') . " LIKE 'Zona puesta %'",
        $col('note') . " LIKE 'Linked to customer %'",
        $col('note') . " LIKE 'Ligado al cliente %'",
        $col('note') . " LIKE 'Marked lost:%'",
        $col('note') . " LIKE 'Marcado perdido:%'",
        $col('note') . " LIKE 'Archived%'",
    ];
    $notSystem = 'NOT (' . implode(' OR ', $system) . ')';
    $signedIn = $col('user_id') . ' IS NOT NULL';
    $humanNote = $col('note') . " IS NOT NULL AND " . $col('note') . " <> '' AND " . $notSystem;
    if (bakery_sales_queue_activity_has_kind($db)) {
        $kinds = "'visit','call','text','email','sample','no_answer','not_interested'";
        return '(' . $signedIn . ' AND ('
            . $col('kind') . ' IN (' . $kinds . ')'
            . ' OR ((' . $col('kind') . " IS NULL OR " . $col('kind') . " = '') AND " . $humanNote . ')'
            . '))';
    }
    return '(' . $signedIn . ' AND ' . $humanNote . ')';
}

/**
 * One leads query, with last touch taken from the newest contact row
 * in the same statement. No per-row queries.
 *
 * @return list<array<string, mixed>>
 */
function bakery_sales_queue_rows(PDO $db, string $today): array
{
    if (!bakery_sales_queue_date_ok($today)
        || !function_exists('table_exists')
        || !table_exists($db, 'leads')
        || !table_exists($db, 'lead_activity')
    ) {
        return [];
    }
    $horizon = bakery_sales_queue_shift($today, BAKERY_SALES_QUEUE_NEXT_DAYS);
    $joinZone = function_exists('table_exists') && table_exists($db, 'zones');
    // Loop 08 owns bakery_sales_touch_where_sql(). Until that lands, use the
    // same contact rule inline. Claude removes this fallback at merge.
    $touchSql = function_exists('bakery_sales_touch_where_sql')
        ? bakery_sales_touch_where_sql('a')
        : bakery_sales_queue_touch_sql($db, 'a');
    $sql = 'SELECT l.id, l.external_id, l.customer_name, l.phone, l.contact_channel, l.address,
                   l.neighborhood, l.stage, l.next_action, l.next_action_date, l.zone_id, l.notes'
        . ($joinZone ? ', z.name AS zone_name' : ', NULL AS zone_name')
        . ', (SELECT MAX(a.activity_date) FROM lead_activity a WHERE a.lead_id = l.id AND ' . $touchSql . ') AS last_touch'
        . ', (SELECT a2.note FROM lead_activity a2
              WHERE a2.lead_id = l.id AND a2.note IS NOT NULL AND a2.note <> \'\'
              ORDER BY a2.activity_date DESC, a2.id DESC LIMIT 1) AS last_note
            FROM leads l';
    if ($joinZone) {
        $sql .= ' LEFT JOIN zones z ON z.id = l.zone_id';
    }
    $sql .= ' WHERE l.next_action_date IS NOT NULL
                AND l.next_action_date <= ?
                AND (l.stage IS NULL OR l.stage <> \'Lost\')
              ORDER BY l.next_action_date ASC, l.customer_name ASC, l.id ASC';
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute([$horizon]);
    } catch (Throwable $e) {
        error_log('sales queue: ' . $e->getMessage());
        return [];
    }
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $bucket = bakery_sales_queue_bucket($row, $today);
        if ($bucket === '') {
            continue;
        }
        $note = trim((string)($row['last_note'] ?? ''));
        if ($note === '') {
            $note = trim((string)($row['notes'] ?? ''));
        }
        $row['bucket'] = $bucket;
        $row['last_note'] = $note;
        $row['phone_display'] = bakery_sales_queue_phone($row);
        $row['address_display'] = bakery_sales_queue_address($row);
        $row['group_label'] = bakery_sales_queue_group_label($row);
        $row['touch_label'] = bakery_sales_queue_touch_label(
            isset($row['last_touch']) ? (string)$row['last_touch'] : null,
            $today
        );
        $rows[] = $row;
    }
    return $rows;
}

/**
 * @param list<array<string, mixed>> $rows
 * @return array<string, list<array<string, mixed>>>
 */
function bakery_sales_queue_group(array $rows): array
{
    $groups = [];
    foreach ($rows as $row) {
        $label = (string)($row['group_label'] ?? '');
        $groups[$label][] = $row;
    }
    uksort($groups, static function (string $left, string $right): int {
        if ($left === '' && $right !== '') {
            return 1;
        }
        if ($right === '' && $left !== '') {
            return -1;
        }
        return strcasecmp($left, $right);
    });
    return $groups;
}

/**
 * @return array{
 *   today: array<string, list<array<string, mixed>>>,
 *   overdue: array<string, list<array<string, mixed>>>,
 *   long: array<string, list<array<string, mixed>>>,
 *   next: array<string, list<array<string, mixed>>>,
 *   long_count: int,
 *   show_long: bool
 * }
 */
function bakery_sales_queue_plan(PDO $db, string $today, bool $showLong = false): array
{
    $buckets = [
        'today' => [],
        'overdue' => [],
        'long' => [],
        'next' => [],
    ];
    foreach (bakery_sales_queue_rows($db, $today) as $row) {
        $bucket = (string)$row['bucket'];
        if (isset($buckets[$bucket])) {
            $buckets[$bucket][] = $row;
        }
    }
    $longCount = count($buckets['long']);
    return [
        'today' => bakery_sales_queue_group($buckets['today']),
        'overdue' => bakery_sales_queue_group($buckets['overdue']),
        'long' => $showLong ? bakery_sales_queue_group($buckets['long']) : [],
        'next' => bakery_sales_queue_group($buckets['next']),
        'long_count' => $longCount,
        'show_long' => $showLong,
    ];
}

/**
 * Next date after a snooze: 7 days after the later of today and the
 * lead's current next date. An overdue lead moves to today + 7.
 */
function bakery_sales_queue_snooze_date(?string $current, string $today): string
{
    $base = $today;
    if ($current !== null && bakery_sales_queue_date_ok($current) && $current > $today) {
        $base = $current;
    }
    return bakery_sales_queue_shift($base, BAKERY_SALES_QUEUE_SNOOZE_DAYS);
}

/**
 * Move one lead's next action out by the snooze window and write one activity row.
 * Updates only next_action_date and last_updated. Never updates a batch of leads.
 *
 * @return array{ok:bool,error?:string,next_action_date?:string}
 */
function bakery_sales_queue_snooze(PDO $db, int $leadId, int $userId, string $today): array
{
    if ($leadId <= 0) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    if (!bakery_sales_queue_date_ok($today)) {
        return ['ok' => false, 'error' => 'bad_date'];
    }
    $lead = bakery_sales_leads_find($db, (string)$leadId);
    if (!is_array($lead)) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $stage = (string)($lead['stage'] ?? '');
    if ($stage === 'Lost') {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $current = bakery_sales_leads_date_only($lead['next_action_date'] ?? null);
    $next = bakery_sales_queue_snooze_date($current, $today);
    $note = bakery_t('sales_home.snooze_note', [
        'days' => (string)BAKERY_SALES_QUEUE_SNOOZE_DAYS,
        'date' => $next,
    ]);
    $started = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $started = true;
    }
    try {
        $lock = $db->prepare('SELECT id, stage FROM leads WHERE id = ? FOR UPDATE');
        $lock->execute([$leadId]);
        $locked = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$locked || (string)($locked['stage'] ?? '') === 'Lost') {
            if ($started && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'error' => 'not_found'];
        }
        $upd = $db->prepare('UPDATE leads SET next_action_date = ?, last_updated = ? WHERE id = ?');
        $upd->execute([$next, $today, $leadId]);
        bakery_sales_leads_log($db, $leadId, $userId, $note, null, null, $today);
        if ($started) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('sales queue snooze: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'save_failed'];
    }
    return ['ok' => true, 'next_action_date' => $next];
}

/**
 * Shared search form and results for Sales Home and the pipeline board.
 *
 * @param array{leads?:list<array<string,mixed>>,customers?:list<array<string,mixed>>} $searchHits
 * @param array<string, string> $hidden
 */
function bakery_sales_search_render(
    string $action,
    string $queryText,
    array $searchHits,
    string $inputId,
    array $hidden = []
): void {
    $h = static function (string $value): string {
        return bakery_ui_h($value);
    };
    $publicId = static function (array $row): string {
        $external = trim((string)($row['external_id'] ?? ''));
        return $external !== '' ? $external : (string)(int)($row['id'] ?? 0);
    };
    echo '<form class="sales-home__search" method="get" action="' . $h($action) . '">';
    foreach ($hidden as $name => $value) {
        echo '<input type="hidden" name="' . $h((string)$name) . '" value="' . $h((string)$value) . '">';
    }
    echo '<label for="' . $h($inputId) . '">' . $h(bakery_t('sales_home.search')) . '</label>';
    echo '<input id="' . $h($inputId) . '" type="search" name="q" value="' . $h($queryText) . '" autocomplete="off" enterkeyhint="search">';
    echo '<button type="submit">' . $h(bakery_t('sales_home.search_button')) . '</button>';
    echo '</form>';
    if ($queryText === '') {
        return;
    }
    $leads = isset($searchHits['leads']) && is_array($searchHits['leads']) ? $searchHits['leads'] : [];
    $customers = isset($searchHits['customers']) && is_array($searchHits['customers']) ? $searchHits['customers'] : [];
    echo '<section class="sales-home__results">';
    echo '<h2>' . $h(bakery_t('sales_home.lead_results')) . '</h2>';
    if ($leads === []) {
        echo '<p class="sales-home__empty">' . $h(bakery_t('sales_home.empty')) . '</p>';
    } else {
        echo '<ul class="sales-home__hits">';
        foreach ($leads as $hit) {
            echo '<li><a href="' . $h(BASE_URL . 'leads.php?lead=' . rawurlencode($publicId($hit))) . '">';
            echo $h((string)($hit['customer_name'] ?? ''));
            echo '<span>' . $h(bakery_t('leads.stage.' . (string)($hit['stage'] ?? ''))) . '</span>';
            echo '</a></li>';
        }
        echo '</ul>';
    }
    echo '<h2>' . $h(bakery_t('sales_home.customer_results')) . '</h2>';
    if ($customers === []) {
        echo '<p class="sales-home__empty">' . $h(bakery_t('sales_home.empty')) . '</p>';
    } else {
        echo '<ul class="sales-home__hits">';
        foreach ($customers as $hit) {
            echo '<li><a href="' . $h(BASE_URL . 'customer_record.php?customer_id=' . (int)($hit['id'] ?? 0)) . '">';
            echo $h((string)($hit['name'] ?? ''));
            echo '</a></li>';
        }
        echo '</ul>';
    }
    echo '</section>';
}

/**
 * @param array<string, list<array<string, mixed>>> $groups
 */
function bakery_sales_queue_render_groups(array $groups, string $today, string $csrfField): void
{
    $h = static function (string $value): string {
        return bakery_ui_h($value);
    };
    foreach ($groups as $label => $rows) {
        $heading = $label !== '' ? $label : bakery_t('sales_home.no_zone');
        echo '<div class="sales-queue__zone">';
        echo '<h3>' . $h($heading) . '</h3>';
        $addresses = [];
        foreach ($rows as $row) {
            $address = (string)($row['address_display'] ?? '');
            if ($address !== '') {
                $addresses[] = $address;
            }
        }
        $route = bakery_sales_queue_route_url($addresses);
        if ($route !== '') {
            echo '<p class="sales-queue__route"><a href="' . $h($route) . '" target="_blank" rel="noopener">'
                . $h(bakery_t('sales_home.route_maps')) . '</a></p>';
        }
        echo '<ul class="sales-queue__list">';
        foreach ($rows as $row) {
            bakery_sales_queue_render_row($row, $today, $csrfField);
        }
        echo '</ul></div>';
    }
}

/**
 * @param array<string, mixed> $row
 */
function bakery_sales_queue_render_row(array $row, string $today, string $csrfField): void
{
    unset($today);
    $h = static function (string $value): string {
        return bakery_ui_h($value);
    };
    $external = trim((string)($row['external_id'] ?? ''));
    $publicId = $external !== '' ? $external : (string)(int)($row['id'] ?? 0);
    $href = BASE_URL . 'leads.php?lead=' . rawurlencode($publicId);
    $stage = (string)($row['stage'] ?? '');
    $phone = (string)($row['phone_display'] ?? '');
    $address = (string)($row['address_display'] ?? '');
    $tel = bakery_sales_queue_tel($phone);
    $maps = bakery_sales_queue_maps_search_url($address);
    $note = bakery_sales_leads_localize_note((string)($row['last_note'] ?? ''));
    echo '<li class="sales-queue__row">';
    echo '<a class="sales-queue__name" href="' . $h($href) . '"><strong>' . $h((string)($row['customer_name'] ?? '')) . '</strong></a>';
    echo '<p class="sales-queue__meta">';
    echo '<span>' . $h($stage !== '' ? bakery_t('leads.stage.' . $stage) : '') . '</span>';
    echo '<span>' . $h((string)($row['touch_label'] ?? '')) . '</span>';
    if ($phone === '') {
        echo '<span class="sales-queue__chip">' . $h(bakery_t('sales_home.no_phone')) . '</span>';
    }
    if ($address === '') {
        echo '<span class="sales-queue__chip">' . $h(bakery_t('sales_home.no_address')) . '</span>';
    }
    echo '</p>';
    if ($note !== '') {
        echo '<p class="sales-queue__note">' . $h($note) . '</p>';
    }
    echo '<div class="sales-queue__actions">';
    if ($tel !== '') {
        echo '<a class="sales-queue__btn sales-queue__btn--call" href="' . $h($tel) . '">' . $h(bakery_t('sales_home.call')) . '</a>';
    }
    if ($maps !== '') {
        echo '<a class="sales-queue__btn sales-queue__btn--maps" href="' . $h($maps) . '" target="_blank" rel="noopener">'
            . $h(bakery_t('sales_home.maps')) . '</a>';
    }
    echo '<form class="sales-queue__snooze" method="post" action="' . $h(BASE_URL . 'sales_home.php') . '">';
    echo $csrfField;
    echo '<input type="hidden" name="action" value="snooze">';
    echo '<input type="hidden" name="lead_id" value="' . (int)($row['id'] ?? 0) . '">';
    echo '<button type="submit">' . $h(bakery_t('sales_home.snooze')) . '</button>';
    echo '</form>';
    echo '</div></li>';
}

/**
 * @param array{
 *   today: array<string, list<array<string, mixed>>>,
 *   overdue: array<string, list<array<string, mixed>>>,
 *   long: array<string, list<array<string, mixed>>>,
 *   next: array<string, list<array<string, mixed>>>,
 *   long_count: int,
 *   show_long: bool
 * } $plan
 */
function bakery_sales_queue_render(array $plan, string $today, string $csrfField): void
{
    $h = static function (string $value): string {
        return bakery_ui_h($value);
    };
    echo '<section class="sales-queue" data-sales-queue="1">';
    echo '<h2>' . $h(bakery_t('sales_home.plan_title')) . '</h2>';

    $sections = [
        'today' => 'sales_home.group_today',
        'overdue' => 'sales_home.group_overdue',
        'next' => 'sales_home.group_next',
    ];
    foreach ($sections as $key => $labelKey) {
        echo '<div class="sales-queue__group" data-sales-group="' . $h($key) . '">';
        echo '<h2>' . $h(bakery_t($labelKey)) . '</h2>';
        $groups = $plan[$key] ?? [];
        if ($groups === []) {
            echo '<p class="sales-home__empty">' . $h(bakery_t('sales_home.group_empty')) . '</p>';
        } else {
            bakery_sales_queue_render_groups($groups, $today, $csrfField);
        }
        echo '</div>';
    }

    $longCount = (int)($plan['long_count'] ?? 0);
    echo '<div class="sales-queue__group" data-sales-group="long">';
    echo '<h2>' . $h(bakery_t('sales_home.group_long')) . '</h2>';
    if ($longCount <= 0) {
        echo '<p class="sales-home__empty">' . $h(bakery_t('sales_home.group_empty')) . '</p>';
    } elseif (empty($plan['show_long'])) {
        echo '<p class="sales-queue__long-count" data-sales-long-count="' . $longCount . '">'
            . $h(bakery_t('sales_home.long_count', ['count' => (string)$longCount])) . '</p>';
        echo '<p class="sales-home__more"><a href="' . $h(BASE_URL . 'sales_home.php?long=1') . '">'
            . $h(bakery_t('sales_home.long_show')) . '</a></p>';
    } else {
        echo '<p class="sales-queue__long-count" data-sales-long-count="' . $longCount . '">'
            . $h(bakery_t('sales_home.long_count', ['count' => (string)$longCount])) . '</p>';
        bakery_sales_queue_render_groups($plan['long'] ?? [], $today, $csrfField);
        echo '<p class="sales-home__more"><a href="' . $h(BASE_URL . 'sales_home.php') . '">'
            . $h(bakery_t('sales_home.long_hide')) . '</a></p>';
    }
    echo '</div></section>';
}
