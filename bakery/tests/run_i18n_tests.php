<?php
/**
 * Basic i18n smoke tests (CLI).
 */
define('ACCESS_ALLOWED', true);
define('BAKERY_SKIP_REQUEST_SECURITY', true);

$_SERVER['SCRIPT_NAME'] = '/login.php';
require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/i18n.php';

$failures = 0;

function i18n_assert($label, $condition) {
    global $failures;
    if (!$condition) {
        echo "FAIL: $label\n";
        $failures++;
        return;
    }
    echo "OK: $label\n";
}

// Staff login page defaults to Spanish before auth.
$_SESSION = [];
$_COOKIE = [];
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
i18n_assert('Spanish login title', bakery_t('login.title') === 'Código para entrar');

$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
i18n_assert('English login title', bakery_t('login.title') === 'Sign in code');

// Role defaults
i18n_assert('Baker default es', bakery_default_locale_for_role('baker', false) === 'es');
i18n_assert('Driver default es', bakery_default_locale_for_role('driver', false) === 'es');
i18n_assert('Manager default es', bakery_default_locale_for_role('manager', false) === 'es');
i18n_assert('Admin default en', bakery_default_locale_for_role('administrator', false) === 'en');
i18n_assert('Customer default en', bakery_default_locale_for_role(null, true) === 'en');

// Navigation translation
require_once dirname(__DIR__) . '/includes/navigation_catalog.php';
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
$groups = bakery_navigation_groups_for_role('manager');
i18n_assert('Nav groups returned', count($groups) > 0);
i18n_assert('Spanish nav group label', $groups[0]['label'] === 'Jornada');
i18n_assert('Spanish driver guides page', bakery_t('page.driver_guides') === 'Guías del repartidor');
i18n_assert('Spanish common view', bakery_t('common.view') === 'Ver');

$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
i18n_assert('English walkthroughs page', bakery_t('page.walkthroughs') === 'Walkthroughs');
i18n_assert('English common view', bakery_t('common.view') === 'View');

$root = dirname(__DIR__);
$en = include $root . '/lang/en.php';
$es = include $root . '/lang/es.php';
$uxKeys = [
    'ux.stage.demand',
    'ux.stage.production',
    'ux.stage.pack',
    'ux.stage.load',
    'ux.stage.delivery',
    'ux.stage.invoice',
    'ux.stage.confirm_demand',
    'ux.cc.daily_order_one',
    'ux.cc.daily_order_many',
    'ux.cc.customer_one',
    'ux.cc.short_one',
    'ux.cc.short_many',
    'ux.cc.pack_one',
    'ux.cc.nothing_to_invoice',
    'ux.daily_orders.next_sell',
    'ux.daily_orders.generate_standing',
    'ux.daily_orders.generate_week',
    'ux.daily_orders.change_date',
    'ux.daily_orders.clear_day',
    'ux.daily_orders.prev_day',
    'ux.daily_orders.next_day',
    'ux.pricing.mixed',
    'ux.pricing.store',
    'ux.pricing.standard',
    'ux.delivery_get.title',
    'ux.delivery_get.body',
    'ux.delivery_get.link',
];
$enKeys = array_keys($en);
$esKeys = array_keys($es);
$enUx = array_values(array_filter($enKeys, static fn(string $key): bool => strpos($key, 'ux.') === 0));
$esUx = array_values(array_filter($esKeys, static fn(string $key): bool => strpos($key, 'ux.') === 0));
i18n_assert('ux keys match in English and Spanish', $enUx !== [] && $enUx === $esUx);
foreach ($uxKeys as $key) {
    i18n_assert('ux key present ' . $key, isset($en[$key], $es[$key]) && $en[$key] !== '' && $es[$key] !== '');
    i18n_assert('ux key translated ' . $key, ($es[$key] ?? '') !== ($en[$key] ?? $key));
}
$contiguousPrefix = static function (array $keys, string $prefix): bool {
    $matched = array_values(array_filter($keys, static fn(string $key): bool => strpos($key, $prefix) === 0));
    if ($matched === []) {
        return false;
    }
    $first = array_search($matched[0], $keys, true);
    $last = array_search($matched[count($matched) - 1], $keys, true);
    if ($first === false || $last === false) {
        return false;
    }
    for ($i = (int)$first; $i <= (int)$last; $i++) {
        if (strpos((string)$keys[$i], $prefix) !== 0) {
            return false;
        }
    }
    return true;
};
i18n_assert('ux keys are one contiguous block', $contiguousPrefix($enKeys, 'ux.') && $contiguousPrefix($esKeys, 'ux.'));
$enToday = array_values(array_filter($enKeys, static fn(string $key): bool => strpos($key, 'today.') === 0));
$esToday = array_values(array_filter($esKeys, static fn(string $key): bool => strpos($key, 'today.') === 0));
i18n_assert('today keys match in English and Spanish', $enToday !== [] && $enToday === $esToday);
i18n_assert('today keys are one contiguous block', $contiguousPrefix($enKeys, 'today.') && $contiguousPrefix($esKeys, 'today.'));
$enGaps = array_values(array_filter($enKeys, static fn(string $key): bool => strpos($key, 'catalog_gaps.') === 0));
$esGaps = array_values(array_filter($esKeys, static fn(string $key): bool => strpos($key, 'catalog_gaps.') === 0));
i18n_assert('catalog gaps keys match in English and Spanish', $enGaps !== [] && $enGaps === $esGaps);
i18n_assert('catalog gaps keys are one contiguous block', $contiguousPrefix($enKeys, 'catalog_gaps.') && $contiguousPrefix($esKeys, 'catalog_gaps.'));
$uxLast = static function (array $keys): bool {
    $start = null;
    foreach ($keys as $i => $key) {
        if (strpos((string)$key, 'ux.') === 0) {
            $start = $i;
            break;
        }
    }
    if ($start === null) {
        return false;
    }
    foreach (array_slice($keys, $start) as $key) {
        if (strpos((string)$key, 'ux.') !== 0) {
            return false;
        }
    }
    return true;
};
i18n_assert('ux keys are one contiguous block at the end', $uxLast($enKeys) && $uxLast($esKeys));


i18n_assert(
    'English billing empty queue is guidance, not a 2099 fixture hunt',
    isset($en['billing.empty_queue'])
        && strpos($en['billing.empty_queue'], '2099') === false
        && stripos($en['billing.empty_queue'], 'fixture') === false
        && stripos($en['billing.empty_queue'], 'All in range') !== false
);
i18n_assert(
    'Spanish billing empty queue is guidance, not a 2099 fixture hunt',
    isset($es['billing.empty_queue'])
        && strpos($es['billing.empty_queue'], '2099') === false
        && stripos($es['billing.empty_queue'], 'fixture') === false
        && strpos($es['billing.empty_queue'], 'Todo el rango') !== false
);

$indexSrc = (string)file_get_contents($root . '/index.php');
i18n_assert('dashboard date uses bakery_localized_date_label', strpos($indexSrc, 'bakery_localized_date_label') !== false);
i18n_assert('dashboard date is not an English date() format', strpos($indexSrc, "date('l, F j, Y'") === false);

$ordersSrc = (string)file_get_contents($root . '/daily_orders.php');
i18n_assert('daily orders title is not a hardcoded English h1', strpos($ordersSrc, '<h1>Daily Orders</h1>') === false);
i18n_assert('daily orders defaults with bakery_next_sell_date', strpos($ordersSrc, 'bakery_next_sell_date') !== false);
i18n_assert('daily orders generate button is translated', strpos($ordersSrc, 'Generate from Standing Orders') === false);
i18n_assert('daily orders names the next sell day', strpos($ordersSrc, 'ux.daily_orders.next_sell') !== false);

$ccSrc = (string)file_get_contents($root . '/includes/dashboard_command_center.php');
i18n_assert('command center demand label is translated', strpos($ccSrc, "'label' => 'Demand'") === false);
i18n_assert('command center invoice empty state is translated', strpos($ccSrc, 'Nothing to invoice yet') === false);
i18n_assert('command center short summary is translated', strpos($ccSrc, ". ' short'") === false);

$runSrc = (string)file_get_contents($root . '/includes/daily_run.php');
i18n_assert('daily run confirm-demand label is translated', strpos($runSrc, "'label' => 'Confirm Demand'") === false);
i18n_assert('daily run commit button uses the catalog key', strpos($runSrc, "bakery_t('daily_run.commit_plan')") !== false);

$deliverySrc = (string)file_get_contents($root . '/complete_delivery.php');
i18n_assert('complete delivery has a browser GET plan', strpos($deliverySrc, 'function bakery_complete_delivery_browser_get_plan') !== false);
i18n_assert('mixed pan dulce pricing is not a raw English assignment', strpos($deliverySrc, "pricingLabel = 'Mixed Pan Dulce pricing'") === false);

require_once $root . '/includes/common_functions.php';
i18n_assert('next sell day helper exists', function_exists('bakery_next_sell_date'));
if (function_exists('bakery_next_sell_date')) {
    i18n_assert('Friday bake day next sell day is Saturday', bakery_next_sell_date('2026-10-09') === '2026-10-10');
    i18n_assert('Saturday next sell day is Sunday', bakery_next_sell_date('2026-10-10') === '2026-10-11');
}

$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
$oct9 = DateTime::createFromFormat('!Y-m-d', '2026-10-09');
i18n_assert(
    'Spanish date helper names octubre',
    $oct9 instanceof DateTimeInterface && bakery_localized_date_label($oct9, true) === '9 de octubre de 2026'
);
$nov24 = DateTimeImmutable::createFromFormat('!Y-m-d', '2026-11-24');
i18n_assert(
    'Spanish calendar date reads day de month',
    $nov24 instanceof DateTimeInterface && bakery_localized_date_label($nov24) === '24 de noviembre'
);
i18n_assert(
    'Spanish driver date reads weekday day de month',
    $nov24 instanceof DateTimeInterface && bakery_localized_date_label($nov24, false, true) === 'martes 24 de noviembre'
);
i18n_assert(
    'Spanish compact date keeps the day first',
    $nov24 instanceof DateTimeInterface && bakery_localized_compact_date($nov24) === '24 nov'
);
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
i18n_assert('English date stays November 24', bakery_localized_date_label($nov24) === 'November 24');
i18n_assert('English date with year stays November 24, 2026', bakery_localized_date_label($nov24, true) === 'November 24, 2026');
i18n_assert('English weekday flag does not change the date', bakery_localized_date_label($nov24, false, true) === 'November 24');
i18n_assert('English compact date stays Nov 24', bakery_localized_compact_date($nov24) === 'Nov 24');
i18n_assert(
    'English driver chrome dates stay month-day',
    bakery_driver_chrome_date($nov24, 'weekday') === 'November 24'
        && bakery_driver_chrome_date($nov24, 'compact') === 'Nov 24'
);
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
i18n_assert(
    'Spanish driver chrome header is martes 24 de noviembre',
    bakery_driver_chrome_date($nov24, 'weekday') === 'martes 24 de noviembre'
        && !preg_match('/^(enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre) \d/', bakery_driver_chrome_date($nov24, 'weekday'))
);
i18n_assert(
    'Spanish driver chrome chip is 24 nov',
    bakery_driver_chrome_date($nov24, 'compact') === '24 nov'
        && bakery_driver_chrome_date($nov24, 'compact') !== 'Nov 24'
);
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
i18n_assert('Spanish demand stage label', bakery_t('ux.stage.demand') === 'Demanda');
i18n_assert('Spanish one daily order', bakery_t('ux.cc.daily_order_one', ['count' => 1]) === '1 pedido del día');
i18n_assert('Spanish short count', bakery_t('ux.cc.short_many', ['count' => 2]) === '2 con falta');
i18n_assert('Spanish nothing to invoice', bakery_t('ux.cc.nothing_to_invoice') === 'Nada que facturar todavía');
i18n_assert('Spanish mixed pan dulce pricing', bakery_t('ux.pricing.mixed') === 'Precio mixto de pan dulce');

foreach (['en.php', 'es.php'] as $langFile) {
    $langRaw = (string)file_get_contents($root . '/lang/' . $langFile);
    i18n_assert($langFile . ' has no en dash U+2013', strpos($langRaw, "\u{2013}") === false);
    i18n_assert($langFile . ' has no em dash U+2014', strpos($langRaw, "\u{2014}") === false);
}

i18n_assert('shared locale clock exists', function_exists('bakery_locale_time'));
if (function_exists('bakery_locale_time')) {
    $GLOBALS['bakery_i18n_catalog'] = null;
    bakery_set_locale('en', false);
    i18n_assert('English clock is 8:12 AM', bakery_locale_time('2026-10-14 08:12:00') === '8:12 AM');
    i18n_assert('English noon is 12:00 PM', bakery_locale_time('2026-10-14 12:00:00') === '12:00 PM');
    i18n_assert('English midnight is 12:00 AM', bakery_locale_time('2026-10-14 00:00:00') === '12:00 AM');
    i18n_assert('English clock keeps seconds', bakery_locale_time('2026-10-14 08:12:05', true) === '8:12:05 AM');
    i18n_assert('English afternoon hour label', bakery_locale_hour_label(20) === '8 PM');

    $GLOBALS['bakery_i18n_catalog'] = null;
    bakery_set_locale('es', false);
    i18n_assert('Spanish clock is 8:12 a. m.', bakery_locale_time('2026-10-14 08:12:00') === '8:12 a. m.');
    i18n_assert('Spanish afternoon is 3:05 p. m.', bakery_locale_time('2026-10-14 15:05:00') === '3:05 p. m.');
    i18n_assert('Spanish noon is 12:00 p. m.', bakery_locale_time('2026-10-14 12:00:00') === '12:00 p. m.');
    i18n_assert('Spanish clock keeps seconds', bakery_locale_time('2026-10-14 08:12:05', true) === '8:12:05 a. m.');
    i18n_assert('Spanish morning hour label', bakery_locale_hour_label(8) === '8 a. m.');
}

require_once $root . '/includes/login_history_insights.php';
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
i18n_assert(
    'Login History English time is 8:12 AM',
    bakery_login_history_when('2026-10-14 08:12:05', 'time') === '8:12 AM'
);
i18n_assert(
    'Login History English stamp includes 8:12:05 AM',
    strpos(bakery_login_history_when('2026-10-14 08:12:05'), '8:12:05 AM') !== false
);
i18n_assert('Login History English peak hour', bakery_login_history_format_hour(8) === '8 AM');
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
i18n_assert(
    'Login History Spanish time is 8:12 a. m.',
    bakery_login_history_when('2026-10-14 08:12:05', 'time') === '8:12 a. m.'
);
i18n_assert(
    'Login History Spanish stamp includes 8:12:05 a. m.',
    strpos(bakery_login_history_when('2026-10-14 08:12:05'), '8:12:05 a. m.') !== false
);
i18n_assert('Login History Spanish peak hour', bakery_login_history_format_hour(8) === '8 a. m.');

$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
i18n_assert(
    'English environment banner has no dash glyphs',
    strpos(bakery_t('env.local'), "\u{2013}") === false && strpos(bakery_t('env.local'), "\u{2014}") === false
        && strpos(bakery_t('env.staging'), "\u{2014}") === false
);
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
i18n_assert(
    'Spanish environment banner has no dash glyphs',
    strpos(bakery_t('env.local'), "\u{2013}") === false && strpos(bakery_t('env.local'), "\u{2014}") === false
        && strpos(bakery_t('env.staging'), "\u{2014}") === false
);

// The language switch marks exactly one button as the current language.
$_SERVER['REQUEST_URI'] = '/manager.php';
foreach (['en', 'es'] as $switchLocale) {
    $GLOBALS['bakery_i18n_catalog'] = null;
    bakery_set_locale($switchLocale, false);
    $langSwitchVariant = 'nav';
    ob_start();
    include $root . '/includes/language_switch.php';
    $switchHtml = (string)ob_get_clean();
    i18n_assert("Language switch ($switchLocale) marks one current button", substr_count($switchHtml, 'aria-current=') === 1);
    i18n_assert("Language switch ($switchLocale) never writes aria-current=false", strpos($switchHtml, 'aria-current="false"') === false);
    i18n_assert(
        "Language switch ($switchLocale) marks the $switchLocale button",
        preg_match('/<a[^>]*\slang="' . $switchLocale . '"[^>]*aria-current="true"/', $switchHtml) === 1
    );
    i18n_assert(
        "Language switch ($switchLocale) styles one active button",
        substr_count($switchHtml, 'bakery-lang-switch__btn--active') === 1
    );
}
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);

// Customer record names the delivery date it opened on, in both languages.
$crEn = bakery_load_lang_catalog('en');
$crEs = bakery_load_lang_catalog('es');
foreach (['customer_record.date_hint', 'customer_record.date_hint_plain', 'leads.activity_merged'] as $crKey) {
    i18n_assert("Key $crKey exists in en and es", isset($crEn[$crKey], $crEs[$crKey]) && $crEn[$crKey] !== $crEs[$crKey]);
}
i18n_assert(
    'Customer record date hint keeps its :day and :when placeholders',
    strpos($crEn['customer_record.date_hint'], ':day') !== false && strpos($crEn['customer_record.date_hint'], ':when') !== false
        && strpos($crEs['customer_record.date_hint'], ':day') !== false && strpos($crEs['customer_record.date_hint'], ':when') !== false
);
$crSource = (string)file_get_contents($root . '/customer_record.php');
i18n_assert(
    'Customer record shows the date hint with Today and Tomorrow jumps',
    strpos($crSource, 'data-cr-date-hint="1"') !== false
        && strpos($crSource, "bakery_te('common.today')") !== false
        && strpos($crSource, "bakery_te('common.tomorrow')") !== false
);

// Prefix parity: driver, survey, portal, planning console, time clock, manager phone.
// Identical English/Spanish values are allowed only on this explicit list
// (shared words, placeholders, brand names, and owner-held Balance labels).
$prefixAllowIdentical = [
    'portal.catalog_add_preview', // ':from → :to', a quantity change arrow
    'driver.invoice_total',
    'driver.map_duration_distance',
    'driver.map_minutes_short',
    'driver.map_hour_minutes_short',
    'driver.miles_short',
    'driver.maps_app_google',
    'driver.maps_app_apple',
    'driver.total_prefix',
    'driver.order_details_error',
    'driver.closeout_balance',
    'survey.answer_no',
    'survey.hq_sms_added',
    'survey.hq_sms_dropped',
    'survey.hq_sms_single',
    'survey.hq_sms_head',
    'survey.hq_sms_driver',
    'portal.price_per_unit',
    'portal.regular',
    'portal.status_editable',
    'portal.confirm_qty_change',
    'planning_console.driver_load',
    'planning_console.strip_volume',
    'planning_console.lens_plan',
    'planning_console.today_photos_no',
    'planning_console.plan_approx',
    'planning_console.plan_driver_stops',
    'planning_console.plan_up_named_pcs',
    'planning_console.plan_up_named_driver',
    'planning_console.plan_next_copy',
    'planning_console.kitchen_run_title',
    'planning_console.kitchen_approx',
    'planning_console.kitchen_book_plus',
    'planning_console.kitchen_col_plan',
    'planning_console.kitchen_col_total',
    'planning_console.kitchen_unit_gal',
    'planning_console.kitchen_unit_barras',
    'planning_console.kitchen_unit_barras_one',
    'planning_console.results_pct',
    'planning_console.results_carry_cell',
    'planning_console.results_recent_item',
    'manager_phone.closeout_balance',
];
$prefixAllowLookup = array_fill_keys($prefixAllowIdentical, true);
foreach (['driver.', 'survey.', 'portal.', 'planning_console.', 'time_clock.', 'manager_phone.'] as $prefix) {
    $enPref = [];
    $esPref = [];
    foreach ($en as $key => $value) {
        if (strpos((string)$key, $prefix) === 0) {
            $enPref[$key] = $value;
        }
    }
    foreach ($es as $key => $value) {
        if (strpos((string)$key, $prefix) === 0) {
            $esPref[$key] = $value;
        }
    }
    $enPrefKeys = array_keys($enPref);
    $esPrefKeys = array_keys($esPref);
    sort($enPrefKeys);
    sort($esPrefKeys);
    i18n_assert($prefix . ' keys match in English and Spanish', $enPrefKeys !== [] && $enPrefKeys === $esPrefKeys);
    $unexpectedSame = [];
    foreach ($enPref as $key => $value) {
        if (!isset($esPref[$key])) {
            continue;
        }
        if ($esPref[$key] === $value && !isset($prefixAllowLookup[$key])) {
            $unexpectedSame[] = $key;
        }
    }
    i18n_assert(
        $prefix . ' Spanish is not an English copy' . ($unexpectedSame === [] ? '' : ' (' . implode(', ', $unexpectedSame) . ')'),
        $unexpectedSame === []
    );
}
foreach ($prefixAllowIdentical as $allowKey) {
    i18n_assert(
        'allow-listed identical key still present ' . $allowKey,
        isset($en[$allowKey], $es[$allowKey]) && $en[$allowKey] === $es[$allowKey]
    );
}

i18n_assert('standing visit button is Fijo in Spanish', ($es['daily_orders.visit_use_standing'] ?? '') === 'Fijo');
i18n_assert('standing visit column is Fijo in Spanish', ($es['daily_orders.visit_col_standing'] ?? '') === 'Fijo (:day)');
i18n_assert('distribution standing badge is Fijo in Spanish', ($es['distribution.source_badge_standing'] ?? '') === 'Fijo');
i18n_assert('distribution standing origin is Fijo in Spanish', ($es['distribution.origin_standing'] ?? '') === 'Fijo :count');
i18n_assert('route manager pickup standing is fijo in Spanish', ($es['route_manager.pickup_standing'] ?? '') === 'fijo :n');
i18n_assert('SF Baker formula category is Fórmula in Spanish', ($es['sfb.community_category_formula'] ?? '') === 'Fórmula');
i18n_assert(
    'closeout Balance labels stay unchanged pending the owner decision',
    ($en['driver.closeout_balance'] ?? '') === 'Balance'
        && ($es['driver.closeout_balance'] ?? '') === 'Balance'
        && ($en['manager_phone.closeout_balance'] ?? '') === 'Balance'
        && ($es['manager_phone.closeout_balance'] ?? '') === 'Balance'
);

$newDriverKeys = [
    'driver.order_not_found',
    'driver.price_greater_than_zero',
    'driver.daily_order_id_required',
    'driver.order_not_empty',
    'driver.stop_already_delivered',
    'driver.confirm_other_stop',
    'driver.whole_numbers_pieces_credits',
    'driver.credits_cannot_exceed_delivered',
    'driver.price_per_piece_for_customer',
    'driver.price_per_piece_invalid',
    'driver.cod_square_prepaid_blocked',
    'driver.cash_collected_required_cod',
    'driver.cash_amount_invalid',
    'driver.invoice_save_failed',
    'driver.action_required',
    'driver.delivery_counts_required',
    'driver.special_qty_whole_numbers',
    'driver.skip_reason_api_required',
    'driver.unknown_action',
    'driver.invalid_driver_id',
    'driver.delivery_already_confirmed',
    'driver.photo_post_required',
    'driver.photo_driver_required',
    'driver.photo_no_driver_profile',
    'driver.photo_driver_customer_required',
    'driver.photo_invalid_date',
    'driver.photo_customer_required',
    'driver.photo_id_required',
    'driver.photo_not_found',
    'driver.photo_driver_and_photo_required',
    'driver.photo_delete_failed',
    'driver.photo_driver_customer_order_required',
    'driver.photo_no_assignment',
    'driver.photo_store_not_found',
    'driver.photo_file_required',
    'driver.photo_save_failed',
];
foreach ($newDriverKeys as $key) {
    i18n_assert('new driver error key present ' . $key, isset($en[$key], $es[$key]) && $en[$key] !== '' && $es[$key] !== '');
    i18n_assert('new driver error key translated ' . $key, ($es[$key] ?? '') !== ($en[$key] ?? $key));
}
$enNewDriver = array_values(array_filter($enKeys, static fn(string $key): bool => in_array($key, $newDriverKeys, true)));
$esNewDriver = array_values(array_filter($esKeys, static fn(string $key): bool => in_array($key, $newDriverKeys, true)));
i18n_assert('new driver error keys stay in one block before ux', $enNewDriver === $newDriverKeys && $esNewDriver === $newDriverKeys);
$enUxStart = array_search('ux.stage.demand', $enKeys, true);
$esUxStart = array_search('ux.stage.demand', $esKeys, true);
$enLastNew = array_search('driver.photo_save_failed', $enKeys, true);
$esLastNew = array_search('driver.photo_save_failed', $esKeys, true);
i18n_assert(
    'new driver error keys sit just before the ux block',
    $enUxStart !== false && $esUxStart !== false && $enLastNew !== false && $esLastNew !== false
        && $enLastNew < $enUxStart && $esLastNew < $esUxStart
);

$deliverySrc = (string)file_get_contents($root . '/complete_delivery.php');
i18n_assert('complete delivery reuses the request database connection', substr_count($deliverySrc, '$GLOBALS[\'db\'] ?? check_mysql_connection()') === 2);
i18n_assert('complete delivery order-not-found error uses bakery_t', strpos($deliverySrc, "bakery_t('driver.order_not_found')") !== false);
i18n_assert('complete delivery no longer throws the old English order-not-found text', strpos($deliverySrc, "throw new Exception('Order not found')") === false);
i18n_assert('complete delivery price prompt uses bakery_t', strpos($deliverySrc, "bakery_t('driver.price_per_piece_for_customer')") !== false);

$photoSrc = (string)file_get_contents($root . '/upload_driver_photo.php');
i18n_assert('driver photo upload errors use bakery_t', strpos($photoSrc, "bakery_t('driver.photo_not_found')") !== false);
i18n_assert('driver photo upload no longer throws the old English photo-not-found text', strpos($photoSrc, "throw new Exception('Photo not found')") === false);
i18n_assert('driver photo removed message uses bakery_t', strpos($photoSrc, "bakery_t('driver.photo_removed')") !== false);

$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('es', false);
i18n_assert('Spanish order-not-found error', bakery_t('driver.order_not_found') === 'No se encontró el pedido');
i18n_assert('Spanish photo-not-found error', bakery_t('driver.photo_not_found') === 'No se encontró la foto');
i18n_assert(
    'Spanish price-per-piece prompt still names precio por pieza',
    strpos(bakery_t('driver.price_per_piece_for_customer'), 'precio por pieza') !== false
);
$GLOBALS['bakery_i18n_catalog'] = null;
bakery_set_locale('en', false);
i18n_assert('English order-not-found error stays Order not found', bakery_t('driver.order_not_found') === 'Order not found');
i18n_assert(
    'English price-per-piece prompt still names price per piece',
    strpos(bakery_t('driver.price_per_piece_for_customer'), 'price per piece') !== false
);

exit($failures > 0 ? 1 : 0);
