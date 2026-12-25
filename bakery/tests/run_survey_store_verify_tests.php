<?php
/**
 * Driver store-verify survey — next delivery day toggles, SMS body, log payload.
 * No bakerysf_test. Pure helpers + source/lang contracts.
 *
 * Usage: php tests/run_survey_store_verify_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);

$root = dirname(__DIR__);
require_once $root . '/includes/survey_store_verify.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    if ($ok) {
        echo "PASS  {$msg}\n";
        $pass++;
        return;
    }
    echo "FAIL  {$msg}\n";
    $fail++;
};

// ---- Next delivery date is sell/delivery day, not bake day -------------------
$assert(
    bakery_survey_next_delivery_date('2026-08-21', [1, 2, 3, 4, 5, 6]) === '2026-08-22',
    'Friday bake day → next delivery is Saturday (sell day), not Friday'
);
$assert(
    bakery_survey_next_delivery_date('2026-08-22', [1, 2, 3, 4, 5, 6, 7]) === '2026-08-23',
    'Saturday → next delivery is Sunday (sell day), not Monday'
);
$assert(
    bakery_survey_next_delivery_date('2026-08-29', [1, 2, 3, 4, 5, 6, 7]) === '2026-08-30',
    'Sat night 2026-08-29 → Sunday 2026-08-30 deliveries'
);
$assert(
    bakery_survey_next_delivery_date('2026-08-22') === '2026-08-23',
    'default weekdays include Sunday so Sat night is Sunday'
);
$assert(
    bakery_survey_next_delivery_date('2026-08-23', [1, 2, 3, 4, 5, 6]) === '2026-08-24',
    'Sunday (typical SF bake for Monday) → next delivery is Monday'
);
$assert(
    bakery_survey_current_sell_date('2026-11-24') === '2026-11-24',
    'a driver survey on a sell day stays on that day'
);
$assert(
    bakery_survey_next_sell_date('2026-11-24') === '2026-11-25',
    'HQ planning still starts on the next sell day'
);
$assert(
    bakery_survey_current_sell_date('2026-11-22', [1, 2, 3, 4, 5]) === '2026-11-23',
    'a closed Sunday moves the driver to the next sell day'
);
$assert(
    bakery_survey_current_sell_date('2026-11-22', [1, 2, 3, 4, 5], ['2026-11-22']) === '2026-11-22',
    'a dated order keeps Sunday as the driver sell day'
);
$assert(
    bakery_survey_next_delivery_date('2026-08-24', [1, 2, 3, 4, 5, 6]) === '2026-08-25',
    'Monday delivery day → next is Tuesday'
);
try {
    bakery_survey_next_delivery_date('not-a-date');
    $assert(false, 'invalid from-date rejected');
} catch (RuntimeException $e) {
    $assert(true, 'invalid from-date rejected');
}

// ---- HQ SMS destination -----------------------------------------------------
$assert(bakery_survey_hq_sms_number() === '+14155091210', 'HQ SMS number is +14155091210');

// ---- Partition + defaults ---------------------------------------------------
$stores = [
    ['id' => 10, 'name' => 'Tamalero'],
    ['id' => 11, 'name' => 'Bi-Rite'],
    ['id' => 12, 'name' => 'Rainbow'],
    ['id' => 99, 'name' => 'Other Cafe'],
];
$split = bakery_survey_store_verify_partition($stores, [10, 11, 12]);
$assert(count($split['assigned']) === 3 && count($split['other']) === 1, 'assigned stores listed before other');
$assert((int)$split['assigned'][0]['id'] === 10 && (int)$split['other'][0]['id'] === 99, 'partition keeps assigned vs other ids');

$defaults = bakery_survey_store_verify_default_on_ids($split['assigned'], $split['other']);
$assert($defaults === [10, 11, 12], 'assigned stores default ON; others default OFF');

$choice = bakery_survey_store_verify_collect([10, 12, 99], $split['assigned'], $split['other']);
$assert(
    array_column($choice['on'], 'id') === [10, 12, 99]
        && array_column($choice['off'], 'id') === [11]
        && (int)$choice['assigned_off_count'] === 1
        && array_column($choice['dropped'], 'id') === [11]
        && array_column($choice['added'], 'id') === [99],
    'posted toggles keep ON set and name assigned drops + other adds'
);

$zoned = [
    ['id' => 10, 'name' => 'Tamalero', 'zone' => 'Mission'],
    ['id' => 11, 'name' => 'Bi-Rite', 'zone' => 'Mission'],
    ['id' => 12, 'name' => 'Rainbow', 'zone' => 'Inner Sunset'],
    ['id' => 99, 'name' => 'Other Cafe', 'zone' => ''],
];
$byZone = bakery_survey_store_verify_group_by_zone($zoned, 'No zone');
$assert(
    array_keys($byZone) === ['Inner Sunset', 'Mission', 'No zone']
        && count($byZone['Mission']) === 2
        && (int)$byZone['No zone'][0]['id'] === 99,
    'stores group by zone with empty zone last'
);
$assert(
    bakery_survey_store_verify_zone_key(['zone' => 'Mission'], 'No zone') === 'Mission'
        && bakery_survey_store_verify_zone_key(['zone' => ''], 'Sin zona') === 'Sin zona',
    'zone key keeps named zones and maps empty to empty-label'
);
$assert(
    bakery_survey_store_verify_resolve_date('2026-08-31', null) === '2026-08-31',
    'resolve date keeps default when request empty'
);
$assert(
    bakery_survey_store_verify_resolve_date('2026-08-31', '2026-09-02') === '2026-09-02',
    'resolve date prefers explicit request'
);
try {
    bakery_survey_store_verify_resolve_date('2026-08-31', 'nope');
    $assert(false, 'resolve date rejects junk');
} catch (RuntimeException $e) {
    $assert(true, 'resolve date rejects junk');
}
$moved = bakery_survey_store_verify_apply_moves(
    [1 => [10, 11], 2 => [12]],
    [['store_id' => 10, 'to_driver_id' => 2]]
);
$assert(
    $moved[1] === [11] && $moved[2] === [12, 10],
    'move applies store onto target driver ON set only'
);

// ---- SMS is a short count summary, not the store list -----------------------
$surveyLink = 'https://bakery.sourflour.org/bake/survey.php?t=aabbccddeeff00112233445566778899&date=2026-08-25';
$sms = bakery_survey_store_verify_sms_body([
    'driver_name' => 'Maria',
    'delivery_date' => '2026-08-25',
    'on' => [
        ['id' => 10, 'name' => 'Tamalero'],
        ['id' => 12, 'name' => 'Rainbow'],
    ],
    'added' => [
        ['id' => 99, 'name' => 'Other Cafe'],
    ],
    'dropped' => [
        ['id' => 11, 'name' => 'Bi-Rite'],
    ],
    'assigned_off_count' => 1,
    'link' => $surveyLink,
]);
$smsInfo = bakery_sms_segment_info($sms);
$assert(
    strpos($sms, 'Maria') !== false
        && strpos($sms, '2026-08-25') !== false
        && strpos($sms, '2 on') !== false
        && strpos($sms, '+1') !== false
        && strpos($sms, '-1') !== false
        && strpos($sms, $surveyLink) !== false
        && strpos($sms, 'Tamalero') === false
        && strpos($sms, "ON:\n") === false,
    'SMS summarizes counts and links to the survey instead of listing stores'
);
$assert($smsInfo['encoding'] === 'GSM-7' && $smsInfo['segments'] <= 3, 'single-driver SMS stays within 3 GSM-7 segments');

$payload = bakery_survey_store_verify_log_payload([
    'driver_id' => 7,
    'driver_name' => 'Maria',
    'delivery_date' => '2026-08-25',
    'on' => [['id' => 10, 'name' => 'Tamalero']],
    'off' => [['id' => 11, 'name' => 'Bi-Rite']],
    'added' => [],
    'dropped' => [['id' => 11, 'name' => 'Bi-Rite']],
    'assigned_off_count' => 1,
    'created_at' => '2026-08-24 21:00:00',
]);
$assert(
    (int)$payload['driver_id'] === 7
        && $payload['delivery_date'] === '2026-08-25'
        && isset($payload['on'][0]['id'], $payload['off'][0]['name'], $payload['created_at'])
        && (int)$payload['assigned_off_count'] === 1
        && array_column($payload['dropped'], 'name') === ['Bi-Rite'],
    'log payload stores driver, date, timestamp, and on/off/changed store ids+names'
);

// ---- Token is the auth for open store_verify / route_review -----------------
$assert(
    bakery_survey_token_allows_public([
        'kind' => 'store_verify',
        'status' => 'open',
        'token' => 'aabbccddeeff00112233445566778899',
    ]) === true,
    'open store_verify token is public'
);
$assert(
    bakery_survey_token_allows_public([
        'kind' => 'route_review',
        'status' => 'open',
    ]) === true,
    'open route_review token is public'
);
$assert(
    bakery_survey_token_allows_public(['kind' => 'question', 'status' => 'open']) === false,
    'question survey still requires login'
);
$assert(
    bakery_survey_token_allows_public(['kind' => 'store_verify', 'status' => 'closed']) === false,
    'closed store_verify is not public'
);
$assert(bakery_survey_token_allows_public([]) === false, 'missing survey is not public');
$assert(function_exists('bakery_survey_token_is_expired'), 'survey tokens can expire');
$assert(function_exists('bakery_survey_bound_delivery_date'), 'survey tokens bind to one delivery date');
if (function_exists('bakery_survey_token_is_expired') && function_exists('bakery_survey_bound_delivery_date')) {
    $todayToken = [
        'kind' => 'store_verify',
        'status' => 'open',
        'delivery_date' => '2026-10-14',
        'token' => 'aabbccddeeff00112233445566778899',
    ];
    $assert(
        bakery_survey_token_is_expired($todayToken, '2026-10-14') === false,
        'a today token is usable on its delivery day'
    );
    $assert(
        bakery_survey_token_is_expired($todayToken, '2026-10-15') === true,
        'a today token expires the next day'
    );
    $assert(
        bakery_survey_token_is_expired([
            'kind' => 'store_verify',
            'status' => 'open',
            'delivery_date' => '2026-10-15',
        ], '2026-10-14') === false,
        'a tomorrow token stays usable the morning before'
    );
    $assert(
        bakery_survey_token_allows_public([
            'kind' => 'store_verify',
            'status' => 'open',
            'delivery_date' => '2020-01-01',
        ]) === false,
        'an expired delivery-date token is not public auth'
    );
    $assert(
        bakery_survey_bound_delivery_date($todayToken, '2026-10-15') === '2026-10-14',
        'a today token cannot be retargeted to another date'
    );
}
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-11-17', '2026-11-17', false) === '2026-11-17',
    'Today opens today when the open survey is tomorrow'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-12-01', '2026-11-17', false) === '2026-12-01',
    'another day in the next three weeks can be chosen'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-12-08', '2026-11-17', false) === '2026-12-08',
    'the far edge of the window is 21 days ahead'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-12-09', '2026-11-17', true) === '',
    'a day past three weeks stays on the open survey'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-11-18', '2026-11-17', true) === '',
    'choosing the day already open is not a switch'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-11-16', '2026-11-17', false) === '',
    'a public link cannot move onto a past day'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-11-03', '2026-11-17', true) === '2026-11-03',
    'signed-in staff can open a recent day'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', '2026-11-02', '2026-11-17', true) === '',
    'signed-in staff cannot open a day older than two weeks'
);
$assert(
    bakery_survey_requested_switch_date('2026-11-18', 'nope', '2026-11-17', true) === '',
    'a junk day stays on the open survey'
);
$chipToday = date('Y-m-d');
$chipTomorrow = (new DateTimeImmutable('today'))->modify('+1 day')->format('Y-m-d');
$daySwitchHtml = bakery_survey_day_switch_html('abc123', $chipTomorrow);
$assert(substr_count($daySwitchHtml, 'value="switch_day"') === 3, 'Today, Tomorrow, and the date field each choose a day');
$assert(strpos($daySwitchHtml, 'name="date" value="' . $chipToday . '"') !== false, 'Today chip posts today');
$assert(substr_count($daySwitchHtml, 'name="date" value="' . $chipTomorrow . '"') === 2, 'Tomorrow chip and the date field show the open day');
$assert(strpos($daySwitchHtml, 'survey-day-chip--active') !== false, 'the open day is marked active');
$assert(bakery_survey_page_needs_login('', []) === true, 'no token still requires login');
$assert(
    bakery_survey_page_needs_login('nope', []) === true,
    'invalid/missing token still requires login'
);
$assert(
    bakery_survey_page_needs_login('aabbccddeeff00112233445566778899', [
        'kind' => 'store_verify',
        'status' => 'open',
    ]) === false,
    'valid open store_verify token does not require login'
);
$assert(
    bakery_survey_page_needs_identity([
        'kind' => 'store_verify',
        'status' => 'open',
    ]) === false,
    'identity not required with a valid public token'
);
$assert(
    bakery_survey_page_needs_identity(['kind' => 'question', 'status' => 'open']) === true,
    'identity still required without a public token'
);

$hqGroups = [
    [
        'driver_id' => 1,
        'driver_name' => 'Maria',
        'assigned' => [['id' => 10, 'name' => 'Tamalero']],
        'other' => [['id' => 99, 'name' => 'Other Cafe']],
    ],
    [
        'driver_id' => 2,
        'driver_name' => 'Luis',
        'assigned' => [['id' => 11, 'name' => 'Bi-Rite']],
        'other' => [['id' => 99, 'name' => 'Other Cafe']],
    ],
];
$hq = bakery_survey_store_verify_collect_hq([
    1 => [10],
    2 => [11, 99],
], $hqGroups);
$assert(count($hq['drivers']) === 2, 'HQ combined groups by driver');
$assert(
    $hq['drivers'][0]['driver_name'] === 'Maria'
        && array_column($hq['drivers'][0]['on'], 'id') === [10]
        && (int)$hq['drivers'][0]['assigned_off_count'] === 0,
    'HQ Maria keeps assigned Tamalero ON'
);
$assert(
    $hq['drivers'][1]['driver_name'] === 'Luis'
        && array_column($hq['drivers'][1]['on'], 'id') === [11, 99]
        && (int)$hq['drivers'][1]['assigned_off_count'] === 0,
    'HQ Luis can turn an other store ON'
);
$hqLink = 'https://bakery.sourflour.org/bake/survey.php?t=aabbccddeeff00112233445566778899&date=2026-08-30';
$hqSms = bakery_survey_store_verify_sms_body($hq + [
    'delivery_date' => '2026-08-30',
    'driver_name' => 'HQ',
    'link' => $hqLink,
]);
$hqInfo = bakery_sms_segment_info($hqSms);
$assert(
    strpos($hqSms, 'HQ 2026-08-30') !== false
        && strpos($hqSms, 'Maria') !== false
        && strpos($hqSms, 'Luis') !== false
        && strpos($hqSms, $hqLink) !== false
        && strpos($hqSms, 'Bi-Rite') === false,
    'HQ SMS names each driver, the date, and the survey link'
);
$assert(
    strpos($hqSms, 'Maria: 1 on') !== false && strpos($hqSms, 'Luis: 2 on, +1') !== false,
    'HQ SMS counts Luis adds without listing store names'
);
$assert($hqInfo['segments'] <= 3, 'combined HQ SMS stays within 3 segments');

// ---- Segment math: GSM-7, extension chars, UCS-2, and the hard cap ---------
$gsmOne = bakery_sms_segment_info(str_repeat('a', 160));
$gsmTwo = bakery_sms_segment_info(str_repeat('a', 161));
$gsmConcat = bakery_sms_segment_info(str_repeat('a', 306));
$gsmThree = bakery_sms_segment_info(str_repeat('a', 307));
$assert($gsmOne['encoding'] === 'GSM-7' && $gsmOne['segments'] === 1 && $gsmOne['units'] === 160, '160 GSM-7 chars are 1 segment');
$assert($gsmTwo['encoding'] === 'GSM-7' && $gsmTwo['segments'] === 2, '161 GSM-7 chars are 2 segments');
$assert($gsmConcat['segments'] === 2 && $gsmThree['segments'] === 3, 'concatenated GSM-7 uses 153 septets per segment');
$caretInfo = bakery_sms_segment_info(str_repeat('^', 80));
$assert($caretInfo['encoding'] === 'GSM-7' && $caretInfo['units'] === 160 && $caretInfo['segments'] === 1, 'GSM-7 extension chars count as two septets');
$assert(bakery_sms_segment_info('Cafe n')['encoding'] === 'GSM-7', 'plain ASCII is GSM-7');
$assert(bakery_sms_gsm7_septets('Senor') !== null, 'ASCII letters are GSM-7');
$ene = bakery_sms_segment_info('Senor ' . "\u{00F1}");
$assert($ene['encoding'] === 'GSM-7', 'Spanish n with tilde stays GSM-7');
$acute = bakery_sms_segment_info('Jose ' . "\u{00E1}");
$assert($acute['encoding'] === 'UCS-2', 'Spanish a with acute forces UCS-2');
$ucsOne = bakery_sms_segment_info(str_repeat("\u{00E1}", 70));
$ucsTwo = bakery_sms_segment_info(str_repeat("\u{00E1}", 71));
$ucsThree = bakery_sms_segment_info(str_repeat("\u{00E1}", 135));
$assert($ucsOne['encoding'] === 'UCS-2' && $ucsOne['segments'] === 1 && $ucsOne['units'] === 70, '70 UCS-2 chars are 1 segment');
$assert($ucsTwo['segments'] === 2 && $ucsThree['segments'] === 3, 'concatenated UCS-2 uses 67 units per segment');
$emoji = bakery_sms_segment_info('OK ' . "\u{1F600}");
$assert($emoji['encoding'] === 'UCS-2' && $emoji['units'] === 5, 'emoji is UCS-2 and counts as two UTF-16 units');

$longLink = 'https://bakery.sourflour.org/bake/survey.php?t=aabbccddeeff00112233445566778899&date=2026-10-20';
$longGsm = '';
for ($i = 1; $i <= 80; $i++) {
    $longGsm .= 'Driver ' . $i . ': 20 on, +3 -1' . "\n";
}
$cappedGsm = bakery_sms_cap_body($longGsm, $longLink, 3);
$cappedGsmInfo = bakery_sms_segment_info($cappedGsm);
$assert($cappedGsmInfo['segments'] <= 3 && strpos($cappedGsm, $longLink) !== false, 'GSM cap trims the summary and keeps the full link');
$longUcs = '';
for ($i = 1; $i <= 40; $i++) {
    $longUcs .= 'Martin ' . "\u{00ED}" . ' ' . $i . ': 20 on, +3 -1' . "\n";
}
$cappedUcs = bakery_sms_cap_body($longUcs, $longLink, 3);
$cappedUcsInfo = bakery_sms_segment_info($cappedUcs);
$assert(
    $cappedUcsInfo['encoding'] === 'UCS-2' && $cappedUcsInfo['segments'] <= 3 && strpos($cappedUcs, $longLink) !== false,
    'UCS-2 cap trims the summary and keeps the full link'
);

$beforeLines = ['HQ 2026-10-20', 'Juan', 'ON:'];
for ($i = 1; $i <= 50; $i++) {
    $beforeLines[] = 'La Palma Market ' . $i;
}
$beforeLines[] = 'Changed:';
$beforeLines[] = '+ Extra Cafe';
$beforeLines[] = '- Old Cafe';
$beforeLines[] = 'Ana';
$beforeLines[] = 'ON:';
for ($i = 1; $i <= 40; $i++) {
    $beforeLines[] = 'Sunset Stop ' . $i;
}
$beforeBody = implode("\n", $beforeLines);
$beforeInfo = bakery_sms_segment_info($beforeBody);
$afterDrivers = [];
$juanOn = [];
for ($i = 1; $i <= 50; $i++) {
    $juanOn[] = ['id' => $i, 'name' => 'La Palma Market ' . $i];
}
$anaOn = [];
for ($i = 1; $i <= 40; $i++) {
    $anaOn[] = ['id' => 100 + $i, 'name' => 'Sunset Stop ' . $i];
}
$afterDrivers[] = [
    'driver_name' => 'Juan',
    'on' => $juanOn,
    'added' => [['id' => 900, 'name' => 'Extra Cafe']],
    'dropped' => [['id' => 901, 'name' => 'Old Cafe']],
];
$afterDrivers[] = [
    'driver_name' => 'Ana',
    'on' => $anaOn,
    'added' => [],
    'dropped' => [],
];
$afterBody = bakery_survey_store_verify_sms_body([
    'delivery_date' => '2026-10-20',
    'driver_name' => 'HQ',
    'drivers' => $afterDrivers,
    'link' => $longLink,
    'route_line' => 'Route updated: +1, -1',
]);
$afterInfo = bakery_sms_segment_info($afterBody);
$assert($beforeInfo['segments'] > 10, 'the old store-list shape exceeds the 10-segment carrier cap');
$assert($afterInfo['segments'] <= 3 && strpos($afterBody, $longLink) !== false && strpos($afterBody, 'La Palma') === false, 'the capped summary stays at or under 3 segments');
echo 'SAMPLE before ' . $beforeInfo['encoding'] . ' segments=' . $beforeInfo['segments'] . ' units=' . $beforeInfo['units'] . "\n";
echo 'SAMPLE after ' . $afterInfo['encoding'] . ' segments=' . $afterInfo['segments'] . ' units=' . $afterInfo['units'] . "\n";
echo "SAMPLE after body:\n" . $afterBody . "\n";

// ---- Route reconcile (dated assignments, not standing) ----------------------
$plan = bakery_survey_store_verify_route_reconcile(
    [10, 12, 99],
    [
        10 => ['customer_id' => 10, 'daily_order_id' => 100, 'delivery_status' => 'pending'],
        11 => ['customer_id' => 11, 'daily_order_id' => 101, 'delivery_status' => 'pending'],
        50 => ['customer_id' => 50, 'daily_order_id' => 150, 'delivery_status' => 'delivered'],
    ]
);
$assert($plan['assign'] === [12, 99], 'reconcile assigns missing desired stores');
$assert(
    count($plan['unassign']) === 1 && (int)$plan['unassign'][0]['customer_id'] === 11,
    'reconcile unassigns pending stores no longer ON'
);
$assert(
    count($plan['blocked']) === 1 && (int)$plan['blocked'][0]['customer_id'] === 50,
    'reconcile blocks delivered/in-transit from unassign'
);
$emptyPlan = bakery_survey_store_verify_route_reconcile([], []);
$assert($emptyPlan['assign'] === [] && $emptyPlan['unassign'] === [], 'empty reconcile is a no-op');
$routeLine = bakery_survey_store_verify_sms_route_line([
    'assigned' => 2,
    'moved' => 1,
    'removed' => 1,
    'errors' => [],
]);
$assert(strpos($routeLine, 'Route updated') !== false && strpos($routeLine, '+2') !== false, 'SMS route line summarizes apply');
$assert(
    bakery_survey_store_verify_sms_route_line(['skipped' => 'past_date']) === 'Route: not changed (past date)',
    'SMS route line explains past-date skip'
);
$helperSrc = (string)file_get_contents($root . '/includes/survey_store_verify.php');
$assert(strpos($helperSrc, 'bakery_survey_store_verify_apply_routes') !== false, 'submit path can apply dated routes');
$assert(strpos($helperSrc, 'bakery_survey_store_verify_preview_routes') !== false, 'preview helper exists for Apply to route');
$assert(strpos($helperSrc, 'bakery_survey_store_verify_confirm_apply') !== false, 'confirm apply requires confirm flag');
$assert(strpos($helperSrc, 'survey_store_verify_route_applied') !== false, 'apply records operational_events');
$assert(strpos($helperSrc, 'bakery_survey_store_verify_assign_customer') !== false, 'survey can assign a customer onto a dated route');
$assert(strpos($helperSrc, 'bakery_survey_store_verify_unassign_customer') !== false, 'survey can remove a pending dated stop');
$assert(strpos($helperSrc, 'standing_routes') === false || strpos($helperSrc, 'Does not rewrite standing_routes') !== false, 'apply docs that standing routes stay unchanged');

// ---- Page + helpers stay on the existing survey -----------------------------
$surveyPhp = (string)file_get_contents($root . '/survey.php');
$surveysInc = (string)file_get_contents($root . '/includes/surveys.php');
$assert(strpos($surveyPhp, "action') === 'verify_stores'") !== false
    || strpos($surveyPhp, 'action === \'verify_stores\'') !== false, 'survey.php accepts verify_stores submit');
$assert(strpos($surveyPhp, 'bakery_survey_store_verify') !== false, 'survey.php renders store-verify helpers');
$assert(strpos($surveysInc, 'survey_store_verify.php') !== false, 'surveys.php includes store-verify helpers');
$commsSrc = (string)file_get_contents($root . '/text_comms.php');
$assert(strpos($commsSrc, 'surveyComposerDate') !== false, 'Text Comms survey date defaults to next delivery day');
$assert(strpos($helperSrc, 'bakery_text_send') !== false, 'SMS still goes through bakery_text_send');
$assert(strpos($surveyPhp, 'store_verify_done_route') !== false, 'survey confirms when dated route was updated');
$assert(strpos($surveyPhp, 'apply_store_verify_routes') !== false, 'survey offers Apply to route for store-verify results');
$assert(strpos($surveyPhp, 'Apply to route') !== false || strpos($surveyPhp, 'apply_to_route') !== false, 'Apply to route label is wired');
$assert(strpos($surveyPhp, "\$surveyKind === 'question'") !== false, 'question form is gated off store-verify');
$assert(strpos($helperSrc, 'standing_routes') !== false && strpos($helperSrc, 'standing_orders') !== false, 'other stores require a delivery relationship');
$assert(strpos($surveyPhp, 'bakery_survey_store_verify_hq_data') !== false, 'HQ combined page loads every driver');
$assert(strpos($surveyPhp, 'store_on[') !== false, 'HQ checkboxes are namespaced by driver id');
$assert(strpos($surveyPhp, 'driver-block') !== false, 'HQ drivers are collapsible');
$assert(strpos($surveyPhp, 'bakery_survey_store_verify_group_by_zone') !== false, 'page groups stores by zone');
$assert(strpos($surveyPhp, 'optional move-stores mode is available') !== false || strpos($surveyPhp, 'moveModeBtn') !== false, 'optional move-stores mode is available');
$assert(substr_count($surveyPhp, 'id="moveModeBtn"') === 1, 'move mode exists once (HQ only)');
$assert(
    preg_match('/\$isHqStoreVerify[\s\S]{0,200}moveModeBtn[\s\S]{0,80}ensureZoneGroup/', $surveyPhp) === 1
        || (strpos($surveyPhp, 'if ($isHqStoreVerify):') !== false && strpos($surveyPhp, 'ensureZoneGroup') !== false),
    'move JS is gated to HQ manager survey only'
);
$assert(strpos($surveyPhp, 'ensureZoneGroup') !== false, 'move places stores into matching zone groups');
$assert(strpos($surveyPhp, 'zone-group') !== false, 'stores render inside zone-group containers');
$assert(strpos($surveyPhp, 'data-zone=') !== false, 'store cards carry data-zone for move placement');
$assert(strpos($surveyPhp, 'store_verify_driver_hint') !== false, 'driver survey explains add/drop only');
$assert(strpos($surveyPhp, 'store_verify_manager_hint') !== false, 'manager survey explains move plus on/off');
$assert(strpos($surveyPhp, 'name="date"') !== false, 'date control can change the delivery day');
$assert(strpos($surveyPhp, 'data-copy-url') !== false, 'HQ exposes copyable manager/driver links');
$assert(strpos($surveyPhp, 'bakery_survey_link_url') !== false, 'copy links use bakery_survey_link_url (BASE_URL-aware)');
$assert(strpos($surveyPhp, 'new URL(rel, window.location.href)') !== false, 'copy JS resolves URLs against the current page');
$assert(
    strpos($surveyPhp, "location.origin.replace(/\\/$/, '') + '/' + rel") === false,
    'copy JS must not strip Live /bake/ via origin+/+relative'
);
$assert(strpos($surveyPhp, 'language_switch.php') !== false, 'survey page offers EN/ES switch');
$i18nSrc = (string)file_get_contents($root . '/includes/i18n.php');
$assert(
    preg_match("/script === 'survey'/", $i18nSrc) === 1
        || preg_match("/\\\$script === 'survey'/", $i18nSrc) === 1,
    'survey.php defaults to Spanish like login'
);

// Runtime: anonymous survey visitors get Spanish until they pick English.
$_SESSION = [];
$_COOKIE = [];
$_SERVER['SCRIPT_NAME'] = '/survey.php';
require_once $root . '/includes/i18n.php';
bakery_locale(true);
$assert(bakery_locale() === 'es', 'anonymous survey locale resolves to Spanish');
$GLOBALS['bakery_i18n_catalog'] = null;
$assert(
    bakery_t('survey.store_verify_hq_title') === 'Todos los repartidores. Próximo día de entrega',
    'Spanish catalog is active for survey HQ title'
);
bakery_set_locale('en', false);
$GLOBALS['bakery_i18n_catalog'] = null;
$assert(
    bakery_t('survey.store_verify_hq_title') === 'All drivers. Next delivery day',
    'English switch works for survey strings'
);
$_SERVER['SCRIPT_NAME'] = '/cli.php';
bakery_locale(true);

$assert(strpos($surveysInc, 'driver_id IS NULL OR driver_id = 0') !== false, 'ensure reuses HQ store_verify for the date');
$assert(strpos($commsSrc, 'texts.survey_driver_all') !== false, 'Text Comms offers HQ all-drivers option');
$assert(strpos($commsSrc, 'bakery_survey_ensure_store_verify') !== false, 'composer reuses HQ survey via ensure');
$assert(strpos($commsSrc, 'survey_coverage') !== false || strpos($commsSrc, 'surveyCoverage') !== false, 'Survey Center shows coverage radar');
$assert(strpos($commsSrc, 'bakery_unassigned_for_date') !== false, 'coverage radar uses the shared unassigned-for-date query');
$assert(strpos($commsSrc, 'tc-unassigned-names') !== false, 'Survey Center lists every unassigned store name');
$assert(strpos($commsSrc, 'texts.survey_today_link') !== false, 'Survey Center offers a today survey link for morning texts');
$assignSrc = (string)file_get_contents($root . '/driver_assignment.php');
$assert(strpos($assignSrc, 'bakery_unassigned_for_date') !== false, 'driver assignment uses the shared unassigned-for-date query');
$assert(strpos($commsSrc, 'bakery_survey_store_verify_empty_drivers') !== false, 'coverage radar uses empty-driver helper');
$assert(strpos($commsSrc, 'page.survey_center') !== false, 'surveys view uses Survey Center page title');

$navCatalog = (string)file_get_contents($root . '/includes/navigation_catalog.php');
$assert(strpos($navCatalog, "nav_key' => 'survey_center'") !== false, 'navigation catalog declares Survey Center nav_key');
// The Workday copy was a duplicate menu row; Survey Center now lives once, under Delivery.
$assert(substr_count($navCatalog, "text_comms.php?view=surveys") === 1, 'Survey Center appears once in the menu (Delivery)');
$navSrc = (string)file_get_contents($root . '/includes/nav.php');
$assert(strpos($navSrc, 'text_comms.php?view=surveys') === false, 'manager navigation omits Survey Center');
$assert(strpos($navSrc, 'survey.php') !== false, 'driver and manager nav include survey.php');
$assert(preg_match("/currentPage === 'survey'/", $navSrc) === 1, 'primary nav lights Survey');
$assert(strpos($surveyPhp, 'survey-day-chip') !== false, 'survey hub and store-verify expose Today/Tomorrow day chips');
$assert(strpos($surveyPhp, 'bakery_survey_day_switch_html') !== false, 'store-verify day controls post the chosen day');
$assert(strpos($surveyPhp, 'bakery_survey_find_dated_kind') !== false, 'a survey link for another day looks that day up');
$assert(
    preg_match("/action === 'switch_day'[\\s\\S]{0,2200}bakery_survey_ensure_day_pair/", $surveyPhp) === 1,
    'choosing a day opens that day\'s survey'
);
$assert(strpos($surveyPhp, '$useHqHub ? 0') !== false, 'managers outside driver mode mint HQ all-drivers surveys');
$assert(strpos($surveyPhp, '$isManager && !$inDriverWorkspace') !== false, 'driver mode does not open the everyone hub');
$assert(strpos($surveyPhp, 'survey.hub_sub_driver') !== false, 'driver survey hub names step 1 and step 2');
$assert(strpos($surveyPhp, 'texts.survey_step1_title') !== false, 'driver survey hub labels step 1');
$assert(strpos($surveyPhp, 'texts.survey_step2_title') !== false, 'driver survey hub labels step 2');
$assert(strpos($surveyPhp, 'bakery_survey_hub_date_for_viewer') !== false, 'driver survey hub defaults to the current sell date');
$assert(strpos($surveyPhp, 'includes/header.php') !== false, 'logged-in survey hub uses app chrome');
$assert(strpos($surveyPhp, 'hub_title_manager') !== false, 'manager hub uses everyone title');

// ---- Coverage radar helpers -------------------------------------------------
$hqFixture = [
    [
        'driver_id' => 1,
        'driver_name' => 'Laura',
        'assigned' => [
            ['id' => 10, 'name' => 'Tamalero', 'zone' => 'Mission'],
            ['id' => 11, 'name' => 'Bi-Rite', 'zone' => 'Mission'],
        ],
        'other' => [
            ['id' => 20, 'name' => 'Orphan Cafe', 'zone' => 'Richmond'],
            ['id' => 12, 'name' => 'Rainbow', 'zone' => 'Inner Sunset'],
        ],
    ],
    [
        'driver_id' => 2,
        'driver_name' => 'Marcos',
        'assigned' => [
            ['id' => 12, 'name' => 'Rainbow', 'zone' => 'Inner Sunset'],
        ],
        'other' => [
            ['id' => 10, 'name' => 'Tamalero', 'zone' => 'Mission'],
            ['id' => 20, 'name' => 'Orphan Cafe', 'zone' => 'Richmond'],
        ],
    ],
    [
        'driver_id' => 3,
        'driver_name' => 'Sergio',
        'assigned' => [],
        'other' => [
            ['id' => 10, 'name' => 'Tamalero', 'zone' => 'Mission'],
            ['id' => 20, 'name' => 'Orphan Cafe', 'zone' => 'Richmond'],
        ],
    ],
];
$unassigned = bakery_survey_store_verify_unassigned_stores($hqFixture);
$assert(count($unassigned) === 1 && (int)$unassigned[0]['id'] === 20, 'unassigned stores are delivery-universe stores with no driver');
$emptyDrivers = bakery_survey_store_verify_empty_drivers($hqFixture);
$assert(count($emptyDrivers) === 1 && (int)$emptyDrivers[0]['driver_id'] === 3, 'empty drivers are active drivers with zero assigned stores');
$assert(bakery_survey_store_verify_unassigned_stores([]) === [], 'empty HQ snapshot has no unassigned stores');
$assert(bakery_survey_store_verify_empty_drivers([]) === [], 'empty HQ snapshot has no empty drivers');

$en = require $root . '/lang/en.php';
$es = require $root . '/lang/es.php';
$keys = [
    'survey.store_verify_title',
    'survey.store_verify_sub',
    'survey.store_verify_driver',
    'survey.store_verify_assigned',
    'survey.store_verify_other',
    'survey.store_verify_on',
    'survey.store_verify_off',
    'survey.store_verify_submit',
    'survey.store_verify_done',
    'survey.store_verify_done_route',
    'survey.store_verify_done_route_partial',
    'survey.store_verify_sms_failed',
    'survey.store_verify_sms_already',
    'survey.store_verify_sms_already_route',
    'survey.hq_sms_on',
    'survey.hq_sms_added',
    'survey.hq_sms_dropped',
    'survey.hq_sms_single',
    'survey.hq_sms_head',
    'survey.hq_sms_driver',
    'survey.hq_sms_more',
    'survey.hq_sms_stops',
    'survey.hq_sms_stop',
    'survey.route_order_sms_already',
    'survey.store_verify_no_stores',
    'survey.action_store_verify',
    'survey.msg_store_verify_link',
    'texts.survey_kind_stores',
    'survey.store_verify_hq_title',
    'survey.store_verify_all_drivers',
    'texts.survey_driver_all',
    'survey.store_verify_no_zone',
    'survey.store_verify_date',
    'survey.store_verify_date_go',
    'survey.store_verify_links',
    'survey.store_verify_link_manager',
    'survey.store_verify_copy_link',
    'survey.store_verify_move_mode',
    'survey.store_verify_move_help',
    'survey.store_verify_move_to',
    'survey.store_verify_move_pick',
    'survey.store_verify_manager_hint',
    'survey.store_verify_driver_hint',
    'page.survey_center',
    'nav.item.survey_center',
    'nav.item_desc.survey_center',
    'nav.survey_tomorrow',
    'nav.survey_route',
    'common.tomorrow',
    'survey.hub_title_manager',
    'survey.hub_day_aria',
    'survey.day_switch_rejected',
    'texts.survey_step1_help_hq',
    'texts.survey_step2_help_hq',
    'texts.view_surveys',
    'texts.survey_coverage_title',
    'texts.survey_coverage_help',
    'texts.survey_coverage_open_hq',
    'texts.survey_coverage_copy_hq',
    'texts.survey_step1_title',
    'texts.survey_step2_title',
    'texts.survey_coverage_open_hq_verify',
    'texts.survey_coverage_open_hq_order',
    'texts.survey_open_verify',
    'texts.survey_open_order',
    'survey.sibling_to_order',
    'survey.sibling_to_verify',
    'survey.hub_title',
    'survey.hub_empty',
    'survey.hub_open',
    'texts.survey_coverage_empty_drivers',
    'texts.survey_coverage_unassigned',
    'texts.survey_coverage_all_clear',
    'texts.survey_coverage_assigned',
];
$tcSrc = (string)file_get_contents($root . '/text_comms.php');
$assert(strpos($tcSrc, 'survey_step1_title') !== false, 'Survey Center shows step 1 lock-stores card');
$assert(strpos($tcSrc, 'survey_step2_title') !== false, 'Survey Center shows step 2 set-order card');
$assert(strpos($tcSrc, 'bakery_survey_dual_hub_existing') !== false, 'coverage board reads hub links without creating them');
$assert(strpos($tcSrc, "=== 'create_today_link'") !== false, 'today link is created by an explicit POST');
$assert(strpos($surveyPhp, 'sibling_to_order') !== false, 'store-verify page links forward to order');
$routeOrderRender = (string)file_get_contents($root . '/includes/survey_route_order_render.php');
$assert(strpos($routeOrderRender, 'sibling_to_verify') !== false, 'order page links back to lock-stores');
$assert(strpos($routeOrderRender, 'bakery_survey_day_switch_html') !== false, 'order page uses the same day switch');
$assert(strpos($routeOrderRender, 'bakery_survey_ensure_') === false, 'route-order render does not create surveys');
$authSrc = (string)file_get_contents($root . '/includes/auth.php');
$assert(strpos($authSrc, "'survey.php'") !== false, 'survey.php is in the public-script door so enforce_request_security does not 302');
$assert(
    preg_match('/bakery_survey_page_needs_login[\s\S]{0,400}bakery_require_role/', $surveyPhp) === 1,
    'token path decides before bakery_require_role'
);
$assert(
    preg_match('/bakery_survey_page_needs_identity[\s\S]{0,250}bakery_assert_driver_identity/', $surveyPhp) === 1,
    'identity check is gated by the public token helper'
);
foreach ($keys as $key) {
    $assert(isset($en[$key]) && trim((string)$en[$key]) !== '', "en has {$key}");
    $assert(isset($es[$key]) && trim((string)$es[$key]) !== '', "es has {$key}");
}

echo "\nStore-verify: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
