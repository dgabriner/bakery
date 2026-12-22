<?php
/**
 * Route Summary contracts: photo-first assembly, snapshot amounts, i18n, nav.
 *
 * Usage: php tests/run_route_summary_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
if (!defined('BASE_URL')) {
    define('BASE_URL', '/');
}

$root = dirname(__DIR__);
require_once $root . '/includes/route_manager_cash.php';
require_once $root . '/includes/route_manager.php';
require_once $root . '/includes/route_summary.php';

$failed = 0;

function route_summary_assert(string $label, bool $ok): void
{
    global $failed;
    if ($ok) {
        echo "PASS  {$label}\n";
        return;
    }
    echo "FAIL  {$label}\n";
    $failed++;
}

route_summary_assert(
    'invalid dates fall back to today',
    route_manager_parse_date('nope', '2026-08-18') === '2026-08-18'
        && route_manager_parse_date('2026-08-18') === '2026-08-18'
);

route_summary_assert(
    'hero photo prefers After over Before and Receipt',
    (bakery_route_summary_choose_hero_photo([
        ['photo_type' => 'Before', 'url' => 'before.jpg'],
        ['photo_type' => 'Receipt', 'url' => 'receipt.jpg'],
        ['photo_type' => 'After', 'url' => 'after.jpg'],
    ])['url'] ?? '') === 'after.jpg'
);

route_summary_assert(
    'hero photo falls back to the first image when types are unknown',
    (bakery_route_summary_choose_hero_photo([
        ['photo_type' => 'Shelf', 'url' => 'shelf.jpg'],
    ])['url'] ?? '') === 'shelf.jpg'
);

$delivered = [
    'payment_collection' => 'cod',
    'delivery_status' => 'delivered',
    'amount_collected' => 12.5,
    'delivery_order_total' => 40,
    'total_amount' => 99,
    'order_total_estimate' => 88,
    'delivered_pieces' => 6,
    'item_count' => 10,
];
route_summary_assert(
    'sold amount uses recorded COD cash, not a live catalog price',
    bakery_route_summary_sold_amount($delivered) === 12.5
);
route_summary_assert(
    'delivered pieces prefer the confirmation snapshot',
    bakery_route_summary_pieces($delivered) === 6
);

$attached = route_manager_attach_pickup_manifests(
    [7 => ['id' => 7, 'name' => 'Mina', 'deliveries' => []]],
    [7 => [['name' => 'Concha', 'loaded_quantity' => 40], ['name' => 'Bolillo', 'loaded_quantity' => 12]]]
);
route_summary_assert(
    'pickup manifest counts saved load pieces, not live catalog prices',
    ($attached[7]['pickup_sku_count'] ?? 0) === 2
        && ($attached[7]['pickup_piece_count'] ?? 0) === 52
        && ($attached[7]['pickup_manifest'][0]['name'] ?? '') === 'Concha'
);
route_summary_assert(
    'drivers without a saved load still get an empty pickup manifest',
    ($attached[7]['pickup_manifest'] ?? null) !== null
        && route_manager_attach_pickup_manifests([3 => ['deliveries' => []]], [])[3]['pickup_sku_count'] === 0
);

$snapshotOnly = [
    'delivery_status' => 'delivered',
    'payment_collection' => 'signature',
    'delivery_order_total' => 41.25,
    'total_amount' => 99,
    'item_count' => 4,
];
route_summary_assert(
    'signature sold amount uses the delivery snapshot total',
    bakery_route_summary_sold_amount($snapshotOnly) === 41.25
);

$driversData = [
    7 => [
        'id' => 7,
        'name' => 'Ana',
        'deliveries' => [
            [
                'daily_order_id' => 11,
                'customer_id' => 21,
                'customer_name' => 'Cafe Luna',
                'delivery_status' => 'delivered',
                'payment_collection' => 'cod',
                'amount_collected' => 20,
                'delivery_order_total' => 20,
                'total_amount' => 20,
                'item_count' => 8,
                'route_order' => 1,
                'scheduled_delivery_time' => '08:00:00',
            ],
            [
                'daily_order_id' => 12,
                'customer_id' => 22,
                'customer_name' => 'Market',
                'delivery_status' => 'pending',
                'payment_collection' => 'cod',
                'delivery_order_total' => 15,
                'total_amount' => 15,
                'item_count' => 3,
                'route_order' => 2,
            ],
            [
                'daily_order_id' => 13,
                'customer_id' => 23,
                'customer_name' => 'Closed Shop',
                'delivery_status' => 'cancelled',
                'payment_collection' => 'cod',
                'total_amount' => 50,
                'item_count' => 9,
                'route_order' => 3,
            ],
        ],
    ],
];
$photos = [
    '7:21' => [
        ['photo_type' => 'Before', 'url' => 'b.jpg'],
        ['photo_type' => 'After', 'url' => 'a.jpg'],
    ],
];
$day = bakery_route_summary_build_day($driversData, $photos, 'all');
route_summary_assert('day counts every assigned stop', (int)$day['stats']['stops'] === 3);
route_summary_assert('cancelled stops are excluded from amount sold', (float)$day['stats']['sold'] === 35.0);
route_summary_assert('missing-photo count skips cancelled stops', (int)$day['stats']['missing_photos'] === 1);
route_summary_assert('hero photo is attached to the delivered stop', ($day['drivers'][0]['stops'][0]['hero_photo']['url'] ?? '') === 'a.jpg');

$missing = bakery_route_summary_build_day($driversData, $photos, 'missing');
route_summary_assert(
    'missing-photo filter hides stops that already have photos',
    count($missing['drivers'][0]['stops'] ?? []) === 1
        && ($missing['drivers'][0]['stops'][0]['customer_name'] ?? '') === 'Market'
);

$coverageDrivers = [
    4 => [
        'id' => 4,
        'name' => 'Marcos',
        'deliveries' => [
            [
                'daily_order_id' => 41,
                'customer_id' => 401,
                'customer_name' => 'Arrival Only',
                'delivery_status' => 'delivered',
                'payment_collection' => 'cod',
                'amount_collected' => 10,
                'item_count' => 2,
                'route_order' => 1,
            ],
            [
                'daily_order_id' => 42,
                'customer_id' => 402,
                'customer_name' => 'Proof After',
                'delivery_status' => 'delivered',
                'payment_collection' => 'cod',
                'amount_collected' => 10,
                'item_count' => 2,
                'route_order' => 2,
            ],
            [
                'daily_order_id' => 43,
                'customer_id' => 403,
                'customer_name' => 'Proof Receipt',
                'delivery_status' => 'delivered',
                'payment_collection' => 'signature',
                'delivery_order_total' => 8,
                'item_count' => 1,
                'route_order' => 3,
            ],
            [
                'daily_order_id' => 44,
                'customer_id' => 404,
                'customer_name' => 'No Photo',
                'delivery_status' => 'delivered',
                'payment_collection' => 'cod',
                'amount_collected' => 4,
                'item_count' => 1,
                'route_order' => 4,
            ],
            [
                'daily_order_id' => 45,
                'customer_id' => 405,
                'customer_name' => 'Pending Arrival',
                'delivery_status' => 'pending',
                'payment_collection' => 'cod',
                'total_amount' => 6,
                'item_count' => 1,
                'route_order' => 5,
            ],
        ],
    ],
];
$coveragePhotos = [
    '4:401' => [['photo_type' => 'Before', 'url' => 'arrive.jpg']],
    '4:402' => [['photo_type' => 'After', 'url' => 'leave.jpg'], ['photo_type' => 'Before', 'url' => 'arrive-too.jpg']],
    '4:403' => [['photo_type' => 'Receipt', 'url' => 'receipt.jpg']],
    '4:405' => [['photo_type' => 'Before', 'url' => 'pending-arrive.jpg']],
];
$coverage = bakery_route_summary_build_day($coverageDrivers, $coveragePhotos, 'all');
$coverageStops = [];
foreach ($coverage['drivers'][0]['stops'] ?? [] as $stop) {
    $coverageStops[(string)$stop['customer_name']] = $stop;
}
route_summary_assert(
    'con foto counts only a real After photo',
    (int)$coverage['stats']['with_photos'] === 1
        && (int)($coverage['stats']['proof_counts']['after'] ?? -1) === 1
        && (int)($coverage['stats']['proof_counts']['arrival_only'] ?? -1) === 1
);
route_summary_assert(
    'arrival and proof photos are counted separately',
    (int)$coverage['stats']['arrival_photo_count'] === 3
        && (int)$coverage['stats']['pod_photo_count'] === 2
);
route_summary_assert(
    'arrival-only stops are noted but count as proof; only the stop with no photo is missing',
    (int)$coverage['stats']['arrival_only'] === 1
        && (int)$coverage['stats']['missing_photos'] === 1
        && !empty($coverageStops['Arrival Only']['arrival_only'])
        && empty($coverageStops['Arrival Only']['has_pod_photo'])
        && !empty($coverageStops['Arrival Only']['has_arrival_photo'])
        && empty($coverageStops['Proof After']['arrival_only'])
        && !empty($coverageStops['Proof After']['has_pod_photo'])
        && empty($coverageStops['Proof Receipt']['has_pod_photo'])
        && (($coverageStops['Proof Receipt']['proof_class'] ?? '') === 'receipt_only')
        && empty($coverageStops['Pending Arrival']['arrival_only'])
        && ($coverageStops['Pending Arrival']['visit_state'] ?? '') === 'arrived_not_closed'
        && ($coverageStops['Arrival Only']['visit_state'] ?? '') === 'delivered'
);
$coverageMissing = bakery_route_summary_build_day($coverageDrivers, $coveragePhotos, 'missing');
$coverageMissingNames = array_map(static function ($stop) {
    return (string)$stop['customer_name'];
}, $coverageMissing['drivers'][0]['stops'] ?? []);
sort($coverageMissingNames);
route_summary_assert(
    'missing-photo filter lists only stops with no photo at all',
    $coverageMissingNames === ['No Photo']
);
$coverageWith = bakery_route_summary_build_day($coverageDrivers, $coveragePhotos, 'photos');
$coverageWithNames = array_map(static function ($stop) {
    return (string)$stop['customer_name'];
}, $coverageWith['drivers'][0]['stops'] ?? []);
sort($coverageWithNames);
route_summary_assert(
    'with-photo filter keeps arrival and leaving photos',
    $coverageWithNames === ['Arrival Only', 'Pending Arrival', 'Proof After', 'Proof Receipt']
);

// Delivery order, drive time and time in store.
$clock = bakery_route_summary_stop_clock([
    ['photo_type' => 'Before', 'created_at' => '2026-12-15 09:03:35'],
    ['photo_type' => 'After', 'created_at' => '2026-12-15 09:31:58'],
], '2026-12-15 09:33:04');
route_summary_assert(
    'arrival is the arrival photo and delivered is the departure photo when it came first',
    $clock['arrived_at'] === '2026-12-15 09:03:35'
        && $clock['left_at'] === '2026-12-15 09:31:58'
        && $clock['left_source'] === 'photo'
        && $clock['store_minutes'] === 28
);
$lateClose = bakery_route_summary_stop_clock([
    ['photo_type' => 'Before', 'created_at' => '2026-12-15 16:23:08'],
    ['photo_type' => 'After', 'created_at' => '2026-12-15 16:23:33'],
], '2026-12-15 16:30:23');
route_summary_assert('a closeout made later does not move the delivered time', $lateClose['left_at'] === '2026-12-15 16:23:33');
$latePhoto = bakery_route_summary_stop_clock([
    ['photo_type' => 'Before', 'created_at' => '2026-11-27 11:36:20'],
    ['photo_type' => 'After', 'created_at' => '2026-11-27 21:13:00'],
], '2026-11-27 11:36:41');
route_summary_assert(
    'a departure photo sent hours later does not move the delivered time',
    $latePhoto['left_at'] === '2026-11-27 11:36:41' && $latePhoto['left_source'] === 'closeout' && $latePhoto['store_minutes'] === 0
);
$noDeparture = bakery_route_summary_stop_clock([['photo_type' => 'Before', 'created_at' => '2026-12-15 15:07:55']], '2026-12-15 16:35:58');
route_summary_assert(
    'with no departure photo the closeout ends the store time',
    $noDeparture['left_source'] === 'closeout' && $noDeparture['store_minutes'] === 88
);
$receiptOnly = bakery_route_summary_stop_clock([['photo_type' => 'Receipt', 'created_at' => '2026-12-15 10:00:00']], null);
route_summary_assert(
    'a receipt photo alone gives a delivered time but no store time',
    $receiptOnly['arrived_at'] === null && $receiptOnly['left_at'] === '2026-12-15 10:00:00' && $receiptOnly['store_minutes'] === null
);
route_summary_assert(
    'filename type wins over the photo_type column',
    bakery_route_summary_stop_clock([
        ['photo_type' => 'After', 'filename' => 'driver2_customer70_Before_20261215_132046_aa.jpg', 'created_at' => '2026-12-15 13:20:46'],
    ], null)['arrived_at'] === '2026-12-15 13:20:46'
);
route_summary_assert(
    'a closeout saved as a bare time takes the delivery date',
    bakery_route_summary_closeout_at(['actual_delivery_time' => '09:33:04'], '2026-12-15') === '2026-12-15 09:33:04'
        && bakery_route_summary_closeout_at(['delivery_confirmed_at' => '2026-12-15 09:33:05', 'actual_delivery_time' => '09:33:04'], '2026-12-15') === '2026-12-15 09:33:05'
        && bakery_route_summary_closeout_at(['actual_delivery_time' => '09:33:04'], '') === null
        && bakery_route_summary_closeout_at([], '2026-12-15') === null
);
route_summary_assert(
    'minutes between two clocks refuse a backwards pair',
    bakery_route_summary_minutes_between('2026-12-15 10:00:00', '2026-12-15 10:30:59') === 30
        && bakery_route_summary_minutes_between('2026-12-15 10:30:00', '2026-12-15 10:00:00') === null
        && bakery_route_summary_minutes_between(null, '2026-12-15 10:00:00') === null
);
route_summary_assert(
    'durations read as minutes, hours and minutes, or under a minute',
    bakery_route_summary_duration_label(0) !== ''
        && bakery_route_summary_duration_label(45) !== bakery_route_summary_duration_label(105)
        && strpos(bakery_route_summary_duration_label(105), '45') !== false
        && bakery_route_summary_duration_label(null) === ''
);

$timelineDrivers = [
    2 => [
        'id' => 2,
        'name' => 'Laura',
        'deliveries' => [
            ['daily_order_id' => 201, 'customer_id' => 70, 'customer_name' => 'Casa latina', 'delivery_status' => 'delivered', 'payment_collection' => 'signature', 'delivery_order_total' => 20, 'item_count' => 5, 'route_order' => 1, 'delivery_confirmed_at' => '2026-12-15 14:43:45'],
            ['daily_order_id' => 202, 'customer_id' => 71, 'customer_name' => 'Casa Lucas', 'delivery_status' => 'delivered', 'payment_collection' => 'signature', 'delivery_order_total' => 20, 'item_count' => 5, 'route_order' => 2, 'delivery_confirmed_at' => '2026-12-15 11:41:11'],
            ['daily_order_id' => 203, 'customer_id' => 69, 'customer_name' => 'Casa Guadalupe', 'delivery_status' => 'pending', 'payment_collection' => 'cod', 'total_amount' => 9, 'item_count' => 5, 'route_order' => 3],
            ['daily_order_id' => 204, 'customer_id' => 83, 'customer_name' => 'Golden Gate', 'delivery_status' => 'delivered', 'payment_collection' => 'signature', 'delivery_order_total' => 20, 'item_count' => 5, 'route_order' => 4, 'actual_delivery_time' => '09:33:04'],
            ['daily_order_id' => 205, 'customer_id' => 99, 'customer_name' => 'Closed Today', 'delivery_status' => 'cancelled', 'payment_collection' => 'cod', 'total_amount' => 9, 'item_count' => 5, 'route_order' => 0],
            ['daily_order_id' => 206, 'customer_id' => 201, 'customer_name' => 'Mini Mart', 'delivery_status' => 'delivered', 'payment_collection' => 'cod', 'amount_collected' => 10, 'item_count' => 5, 'route_order' => 5, 'delivery_confirmed_at' => '2026-12-15 16:35:58'],
            ['daily_order_id' => 207, 'customer_id' => 85, 'customer_name' => 'Lucky Pork', 'delivery_status' => 'pending', 'payment_collection' => 'cod', 'total_amount' => 9, 'item_count' => 5, 'route_order' => 6],
        ],
    ],
];
$timelinePhotos = [
    '2:70' => [['photo_type' => 'Before', 'created_at' => '2026-12-15 13:20:46'], ['photo_type' => 'After', 'created_at' => '2026-12-15 14:43:17']],
    '2:71' => [['photo_type' => 'Before', 'created_at' => '2026-12-15 11:06:56'], ['photo_type' => 'After', 'created_at' => '2026-12-15 11:41:07']],
    '2:83' => [['photo_type' => 'Before', 'created_at' => '2026-12-15 09:03:35']],
];
$timeline = bakery_route_summary_build_day($timelineDrivers, $timelinePhotos, 'all', '2026-12-15');
$timelineStops = $timeline['drivers'][0]['stops'] ?? [];
$timelineNames = array_map(static function ($stop) {
    return (string)$stop['customer_name'];
}, $timelineStops);
route_summary_assert(
    'stops come in delivered order, then unvisited stops by route, then cancelled',
    $timelineNames === ['Golden Gate', 'Casa Lucas', 'Casa latina', 'Mini Mart', 'Casa Guadalupe', 'Lucky Pork', 'Closed Today']
);
route_summary_assert(
    'visited stops are numbered in delivered order and the rest are not',
    array_map(static function ($stop) {
        return $stop['visit_number'];
    }, $timelineStops) === [1, 2, 3, 4, null, null, null]
);
route_summary_assert(
    'the first stop has no gap and later stops drive from the stop before',
    $timelineStops[0]['gap_kind'] === null
        && $timelineStops[1]['gap_kind'] === 'drive'
        && $timelineStops[1]['gap_minutes'] === 93
        && $timelineStops[1]['gap_from'] === 'Golden Gate'
        && $timelineStops[2]['gap_minutes'] === 99
        && $timelineStops[2]['gap_from'] === 'Casa Lucas'
);
route_summary_assert(
    'a stop with no arrival photo shows the time since the last stop, not a drive',
    $timelineStops[3]['gap_kind'] === 'since'
        && $timelineStops[3]['gap_minutes'] === 112
        && strpos(bakery_route_summary_gap_label($timelineStops[3]), 'Casa latina') !== false
        && bakery_route_summary_gap_label($timelineStops[0]) === ''
);
route_summary_assert(
    'a bare closeout time still places the stop on the day',
    $timelineStops[0]['left_at'] === '2026-12-15 09:33:04' && $timelineStops[0]['store_minutes'] === 29
);
$timelineClock = $timeline['drivers'][0]['clock'] ?? [];
route_summary_assert(
    'the driver day adds up store and drive time from the visited stops',
    ($timelineClock['first_at'] ?? '') === '2026-12-15 09:03:35'
        && ($timelineClock['last_at'] ?? '') === '2026-12-15 16:35:58'
        && (int)($timelineClock['store_minutes'] ?? -1) === 29 + 34 + 82
        && (int)($timelineClock['store_stops'] ?? -1) === 3
        && (int)($timelineClock['drive_minutes'] ?? -1) === 93 + 99
        && (int)($timelineClock['drives'] ?? -1) === 2
);
$timelinePending = bakery_route_summary_build_day($timelineDrivers, $timelinePhotos, 'pending', '2026-12-15');
route_summary_assert(
    'a filter keeps route order for unvisited stops',
    array_map(static function ($stop) {
        return (string)$stop['customer_name'];
    }, $timelinePending['drivers'][0]['stops'] ?? []) === ['Casa Guadalupe', 'Lucky Pork']
);
$timelineDelivered = bakery_route_summary_build_day($timelineDrivers, $timelinePhotos, 'delivered', '2026-12-15');
route_summary_assert(
    'a filtered view keeps the drive measured from the real stop before',
    ($timelineDelivered['drivers'][0]['stops'][2]['gap_from'] ?? '') === 'Casa Lucas'
        && (int)($timelineDelivered['drivers'][0]['clock']['drives'] ?? -1) === 2
);
$overlap = bakery_route_summary_order_by_delivery([
    ['customer_name' => 'B', 'route_order' => 2, 'delivery_status' => 'delivered', 'arrived_at' => '2026-12-15 10:00:00', 'left_at' => '2026-12-15 10:20:00', 'order_at' => '2026-12-15 10:20:00'],
    ['customer_name' => 'A', 'route_order' => 1, 'delivery_status' => 'delivered', 'arrived_at' => '2026-12-15 10:05:00', 'left_at' => '2026-12-15 10:25:00', 'order_at' => '2026-12-15 10:25:00'],
]);
route_summary_assert(
    'overlapping visits show no drive rather than a negative one',
    ($overlap[1]['customer_name'] ?? '') === 'A' && $overlap[1]['gap_kind'] === null && $overlap[1]['gap_minutes'] === null
);
$page = (string)file_get_contents($root . '/route_summary.php');
$css = (string)file_get_contents($root . '/css/route_summary.css');
$js = (string)file_get_contents($root . '/includes/route_summary.js');
$managerPage = (string)file_get_contents($root . '/route_manager.php');
$managerJs = (string)file_get_contents($root . '/includes/route_manager.js');
$managerAll = $managerPage . "\n" . $managerJs;
$english = require $root . '/lang/en.php';
$spanish = require $root . '/lang/es.php';

route_summary_assert('page is a timeline in delivery order with a photo on each stop', strpos($page, 'rs-timeline') !== false && strpos($page, 'rs-card__photo') !== false && strpos($css, '.rs-card__photo') !== false && strpos($css, '.rs-gap') !== false);
route_summary_assert('cards show sold amount, and each driver heads their own stops', strpos($page, 'rs-card__sold') !== false && strpos($page, '$driver[\'name\']') !== false);
route_summary_assert(
    'cards show arrival, delivered and store time, with the drive between stops',
    strpos($page, 'route_summary.time_arrived') !== false
        && strpos($page, 'route_summary.time_delivered') !== false
        && strpos($page, 'route_summary.in_store') !== false
        && strpos($page, 'bakery_route_summary_gap_label(') !== false
        && strpos($page, 'route_summary.not_visited') !== false
        && strpos($page, 'rs-driver__clock') !== false
);
route_summary_assert('the sticky driver name sits below the staff top bar', strpos($js, '--rs-sticky-top') !== false && strpos($css, 'var(--rs-sticky-top') !== false);
route_summary_assert('page links back to the Route Manager board', strpos($page, 'route_manager.php?date=') !== false);
route_summary_assert('lightbox script is present', strpos($js, 'rsLightbox') !== false);
route_summary_assert('Route Manager links to Route Summary', strpos($managerPage, 'route_summary.php?date=') !== false);
route_summary_assert('Route Manager uses the shared include', strpos($managerPage, "require_once 'includes/route_manager.php'") !== false);
route_summary_assert('Route Manager reorders through the canonical helper', strpos($managerPage, 'bakery_driver_reorder_remaining_stops') !== false);
route_summary_assert('Route Manager no longer rewrites route_order directly', strpos($managerPage, 'SET route_order = ?') === false);
route_summary_assert('Route Manager ignores stale async responses', strpos($managerAll, 'deliveriesRequestSeq') !== false && strpos($managerAll, 'trackingRequestSeq') !== false);
route_summary_assert('Route Manager background refreshes delivery state', strpos($managerAll, 'loadDeliveries({ background: true })') !== false);

$requiredKeys = [
    'page.route_summary',
    'nav.item.route_summary',
    'nav.item_desc.route_summary',
    'route_summary.subtitle',
    'route_summary.stat_sold',
    'route_summary.filter_missing',
    'route_summary.no_photo',
    'route_summary.arrival_only',
    'route_summary.status_arrived_not_closed',
    'route_summary.arrival_only_help',
    'route_summary.stops_with_proof',
    'closeout.stops_heading',
    'closeout.photo_pod',
    'closeout.photo_arrival_only',
    'closeout.photo_arrival',
    'closeout.photo_none',
    'closeout.no_stops',
    'route_manager.pickup_manifest',
    'route_manager.pickup_summary',
    'route_manager.no_pickup',
    'route_manager.edit_pickup_loads',
    'route_manager.unit_trays',
    'route_manager.col_per_box',
    'route_summary.subtitle_timeline',
    'route_summary.time_help',
    'route_summary.timeline_label',
    'route_summary.not_visited',
    'route_summary.route_number',
    'route_summary.time_arrived',
    'route_summary.time_delivered',
    'route_summary.time_left',
    'route_summary.in_store',
    'route_summary.gap_drive',
    'route_summary.gap_since',
    'route_summary.day_span',
    'route_summary.day_store',
    'route_summary.day_drive',
    'route_summary.minutes',
    'route_summary.hours_minutes',
    'route_summary.under_one_minute',
];
foreach ($requiredKeys as $key) {
    route_summary_assert("en has {$key}", isset($english[$key]) && $english[$key] !== '');
    route_summary_assert("es has {$key}", isset($spanish[$key]) && $spanish[$key] !== '');
}

$catalog = (string)file_get_contents($root . '/includes/navigation_catalog.php');
route_summary_assert('Delivery nav includes Route Summary', strpos($catalog, "'href' => 'route_summary.php'") !== false);

require_once $root . '/includes/photo_handler.php';
route_summary_assert(
    'Live delivery photo URL keeps the /bake/ base',
    bakery_upload_display_url('driver_photos', '2026/10/proof.jpg', '/bake/') === '/bake/uploads/driver_photos/2026/10/proof.jpg'
);
route_summary_assert(
    'Staging delivery photo URL stays at the site root',
    bakery_upload_display_url('driver_photos', '2026/10/proof.jpg', '/') === '/uploads/driver_photos/2026/10/proof.jpg'
);
route_summary_assert(
    'A stored /uploads path is rewritten onto the app base',
    bakery_upload_display_url('driver_photos', '/uploads/driver_photos/2026/10/proof.jpg', '/bake/') === '/bake/uploads/driver_photos/2026/10/proof.jpg'
);
route_summary_assert(
    'A legacy host /uploads URL is rewritten onto the app base',
    bakery_upload_display_url('driver_photos', 'https://bakery.sourflour.org/uploads/driver_photos/2026/10/proof.jpg', '/bake/') === '/bake/uploads/driver_photos/2026/10/proof.jpg'
);
route_summary_assert(
    'Shop photos use the same base-path helper',
    bakery_upload_display_url('shop_photos', '2026/10/window.jpg', '/') === '/uploads/shop_photos/2026/10/window.jpg'
);
$photoHandlerSrc = (string)file_get_contents($root . '/includes/photo_handler.php');
$shopPhotoSrc = (string)file_get_contents($root . '/includes/shop_photo_handler.php');
route_summary_assert(
    'Driver photo URLs go through the login handler',
    strpos($photoHandlerSrc, 'https://bakery.sourflour.org/uploads/driver_photos/') === false
        && strpos($photoHandlerSrc, 'driver_photo.php?file=') !== false
);
route_summary_assert(
    'Shop photo URLs are not hard-coded to the site-root host',
    strpos($shopPhotoSrc, 'https://bakery.sourflour.org/uploads/shop_photos/') === false
        && strpos($shopPhotoSrc, 'bakery_upload_display_url(') !== false
);
route_summary_assert('Route summary thumbnails come from photo URL fields', strpos((string)file_get_contents($root . '/route_summary.php'), "\$hero['url']") !== false);
route_summary_assert(
    'Route Summary flags a delivered stop that only has an arrival photo',
    strpos($page, 'is-arrival-only') !== false && strpos($page, 'route_summary.arrival_only') !== false
);
$closeoutPage = (string)file_get_contents($root . '/route_closeout.php');
route_summary_assert(
    'closeout page lists each stop with its photo status',
    strpos($closeoutPage, 'bakery_route_closeout_stops') !== false
        && strpos($closeoutPage, 'closeout-stops') !== false
        && strpos($closeoutPage, 'closeout.photo_arrival_only') !== false
);
foreach (['route_summary.arrival_only', 'route_summary.arrival_only_help', 'closeout.photo_pod', 'closeout.photo_arrival_only', 'closeout.stops_heading', 'route_summary.subtitle_timeline', 'route_summary.time_help', 'route_summary.gap_drive', 'route_summary.gap_since', 'route_summary.day_span', 'route_summary.in_store'] as $plainKey) {
    $enValue = (string)($english[$plainKey] ?? '');
    $esValue = (string)($spanish[$plainKey] ?? '');
    route_summary_assert(
        "{$plainKey} has no dash punctuation",
        $enValue !== '' && $esValue !== '' && $enValue !== $esValue
            && strpos($enValue, "\u{2014}") === false && strpos($enValue, "\u{2013}") === false
            && strpos($esValue, "\u{2014}") === false && strpos($esValue, "\u{2013}") === false
    );
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} Route Summary checks failed\n");
    exit(1);
}

echo "All Route Summary checks passed\n";
exit(0);
