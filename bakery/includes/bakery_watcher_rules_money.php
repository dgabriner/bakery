<?php
/**
 * Bakery Watcher rules: money (claim #304).
 *
 * Money lives on the delivery itself: a stop becomes a bill (the frozen
 * daily_orders.delivery_order_total snapshot) and, at cash stores, a COD
 * amount only when the driver confirms it. There is no invoice or payment
 * ledger. These rules read daily_orders, daily_order_items (booked
 * unit_price / line_total, never today's catalog), assignments, customers and
 * the Square / export side tables.
 *
 * House rules kept here:
 * - Booked value on an unconfirmed stop is an upper bound: confirmed stops
 *   bill about two-thirds of booked (stores take ~80% of the pieces and door
 *   credits come off).
 * - Who pays cash follows bakery_payment_terms_pan_dulce_collection_sql():
 *   invoice/check terms sign, any Pan Dulce line means COD, else
 *   payment_collection. Square-invoiced stops are never cash.
 * - Square invoice ids are compared as bytes: the two tables use different
 *   collations, and a cast works whatever the server's defaults are.
 * - Stops with no driver are a planning question, not unbilled bread.
 * - COD turn-ins and "mark invoiced" are steps the floor stopped recording
 *   (bakery_operating_floor_untracked_types), so nothing here asks for them.
 * - Synthetic customers (sfb_origin) never count.
 *
 * Every date parameter appears once per statement (native prepares), so
 * each query starts from a one-row CTE `p` that holds the dates it needs.
 * Text: watcher.r.<id>.* in lang/en.php and lang/es.php.
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** Money with a sign for differences: +$74.90 or -$5.61. */
function bakery_watcher_money_signed($amount): string
{
    $amount = round((float)$amount, 2);
    return ($amount < 0 ? '-' : '+') . bakery_watcher_money(abs($amount));
}

/** Clock time H:MM from a DATETIME string, or a dash. */
function bakery_watcher_money_time($ts): string
{
    if ($ts === null || $ts === '') {
        return '—';
    }
    $t = strtotime((string)$ts);
    return $t === false ? '—' : date('G:i', $t);
}

/** @return array<string, array<string, mixed>> */
function bakery_watcher_rules_money(): array
{
    return [

        /*
         * Per bill-paying (invoice / signature) store: routed stops since its
         * last confirmed stop that were never confirmed, so the app has no
         * bill for them. Cash stores belong to money_cod_stops_unrecorded, so
         * a store is never counted twice. Confirmation is same-day or never,
         * so a streak does not fix itself. Carried-forward, removed and
         * skipped stops are left out.
         */
        'money_unconfirmed_past_stops' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'customers', 'drivers',
                'products', 'dough_types', 'product_lines', 'driver_photos', 'dated_route_removals',
                'customer_delivery_skips', 'route_carry_forwards'],
            'limit' => 8,
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t, CAST(:d28ago AS DATE) AS f, CAST(:d90ago AS DATE) AS h),
                lc AS (
                    SELECT o.customer_id, MAX(o.order_date) AS last_confirmed
                    FROM daily_orders o CROSS JOIN p
                    WHERE o.order_date >= p.h AND o.order_date < p.t AND o.delivery_confirmed_at IS NOT NULL
                    GROUP BY o.customer_id
                ),
                x AS (
                    SELECT i.daily_order_id,
                           SUM(CASE WHEN i.is_no_charge = 1 OR i.is_store_credit = 1 THEN 0
                                    ELSE COALESCE(i.unit_price, 0) * i.quantity END) AS booked
                    FROM daily_order_items i
                    JOIN daily_orders d0 ON d0.id = i.daily_order_id
                    CROSS JOIN p
                    WHERE d0.order_date >= p.f AND d0.order_date < p.t AND d0.delivery_confirmed_at IS NULL
                    GROUP BY i.daily_order_id
                    HAVING SUM(CASE WHEN i.is_store_credit = 0 THEN i.quantity ELSE 0 END) > 0
                ),
                ph AS (
                    SELECT DISTINCT dp.customer_id, dp.delivery_date
                    FROM driver_photos dp CROSS JOIN p
                    WHERE dp.delivery_date >= p.f AND dp.delivery_date < p.t
                ),
                s AS (
                    SELECT do.customer_id, do.order_date, x.booked, lc.last_confirmed,
                           COALESCE(a.driver_id, do.driver_id) AS driver_id,
                           ph.customer_id IS NOT NULL AS has_photo
                    FROM daily_orders do
                    CROSS JOIN p
                    JOIN x ON x.daily_order_id = do.id
                    JOIN customers cs ON cs.id = do.customer_id
                    LEFT JOIN daily_order_assignments a ON a.daily_order_id = do.id
                    LEFT JOIN lc ON lc.customer_id = do.customer_id
                    LEFT JOIN ph ON ph.customer_id = do.customer_id AND ph.delivery_date = do.order_date
                    WHERE do.order_date >= p.f AND do.order_date < p.t
                      AND do.delivery_confirmed_at IS NULL
                      AND do.status NOT IN ('delivered', 'invoiced')
                      AND COALESCE(a.driver_id, do.driver_id) IS NOT NULL
                      AND COALESCE(a.delivery_status, '') NOT IN ('failed', 'cancelled')
                      AND do.order_date > COALESCE(lc.last_confirmed, '1900-01-01')
                      AND (cs.payment_terms IN ('invoice', 'check')
                           OR (COALESCE(cs.payment_collection, 'cod') <> 'cod'
                               AND NOT EXISTS (SELECT 1 FROM daily_order_items pi
                                               JOIN products pp ON pp.id = pi.product_id
                                               JOIN dough_types pdt ON pdt.id = pp.dough_type_id
                                               JOIN product_lines ppl ON ppl.id = pdt.product_line_id
                                               WHERE pi.daily_order_id = do.id AND ppl.name = 'Pan Dulce')))
                      AND NOT EXISTS (SELECT 1 FROM dated_route_removals rm
                                      WHERE rm.customer_id = do.customer_id AND rm.delivery_date = do.order_date)
                      AND NOT EXISTS (SELECT 1 FROM customer_delivery_skips sk
                                      WHERE sk.customer_id = do.customer_id AND sk.skip_date = do.order_date)
                      AND NOT EXISTS (SELECT 1 FROM route_carry_forwards rcf
                                      WHERE rcf.customer_id = do.customer_id AND rcf.source_date = do.order_date
                                        AND rcf.status = 'active')
                ),
                g AS (
                    SELECT s.customer_id, MAX(s.last_confirmed) AS last_confirmed, COUNT(*) AS stops,
                           MIN(s.order_date) AS first_open, MAX(s.order_date) AS last_open,
                           ROUND(SUM(s.booked)) AS booked, SUM(s.has_photo) AS photo_stops,
                           CAST(SUBSTRING_INDEX(GROUP_CONCAT(s.driver_id ORDER BY s.order_date DESC), ',', 1) AS UNSIGNED) AS driver_id
                    FROM s
                    GROUP BY s.customer_id
                    HAVING COUNT(*) >= 5 AND SUM(s.booked) >= 100
                )
                SELECT g.*, c.name AS store, d.name AS driver
                FROM g
                JOIN customers c ON c.id = g.customer_id
                LEFT JOIN drivers d ON d.id = g.driver_id
                WHERE c.is_active = 1 AND c.archived_at IS NULL AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                ORDER BY g.booked DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $booked = (float)$r['booked'];
                $stops = (int)$r['stops'];
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'stops_n' => bakery_watcher_num($stops),
                        'first_day' => (string)$r['first_open'],
                        'booked' => bakery_watcher_money(round($booked)),
                        'photo_n' => bakery_watcher_num($r['photo_stops']),
                        'driver' => trim((string)($r['driver'] ?? '')) !== '' ? strtok(trim((string)$r['driver']), ' ') : '#' . (int)$r['driver_id'],
                    ],
                    // Never urgent here: the same stops already raise the driver's
                    // open-stops note in the delivery area, and the owner may bill
                    // invoice stores on paper (see money_invoice_accounts_unbilled).
                    'severity' => 2,
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => $booked,
                ];
            },
        ],

        /*
         * A cash stop whose cash differs from the bill by more than $1, or a
         * signing (invoice) store with cash recorded. One question per store;
         * a new order only updates its numbers. Before #220, pieces left above
         * the order sat on no priced line and drivers collected cash for them
         * (one store, Oct-Dec): cash that matches bill + those pieces at
         * the stop's own piece price is not a mismatch.
         */
        'money_cash_vs_billed_mismatch' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'customers', 'drivers',
                'products', 'dough_types', 'product_lines'],
            'limit' => 8,
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t, CAST(:d28ago AS DATE) AS f),
                px AS (
                    SELECT i.daily_order_id,
                           SUM(i.quantity * i.unit_price) / NULLIF(SUM(i.quantity), 0) AS piece_px
                    FROM daily_order_items i
                    JOIN daily_orders d0 ON d0.id = i.daily_order_id
                    CROSS JOIN p
                    LEFT JOIN products pr ON pr.id = i.product_id
                    WHERE d0.order_date >= p.f AND d0.order_date < p.t
                      AND d0.delivery_confirmed_at IS NOT NULL AND d0.unallocated_delivered_pieces > 0
                      AND i.is_no_charge = 0 AND i.is_store_credit = 0 AND i.quantity > 0
                      AND COALESCE(pr.counted_separately, 0) = 0
                    GROUP BY i.daily_order_id
                ),
                s AS (
                    SELECT do.id, do.order_date, do.customer_id, COALESCE(a.driver_id, do.driver_id) AS driver_id,
                           CASE WHEN c.payment_terms IN ('invoice', 'check') THEN 'signature'
                                WHEN EXISTS (SELECT 1 FROM daily_order_items pi
                                             JOIN products pp ON pp.id = pi.product_id
                                             JOIN dough_types pdt ON pdt.id = pp.dough_type_id
                                             JOIN product_lines ppl ON ppl.id = pdt.product_line_id
                                             WHERE pi.daily_order_id = do.id AND ppl.name = 'Pan Dulce') THEN 'cod'
                                ELSE COALESCE(c.payment_collection, 'cod') END AS how,
                           COALESCE(do.delivery_order_total, 0) AS billed, COALESCE(do.amount_collected, 0) AS cash,
                           COALESCE(do.delivery_order_total, 0)
                             + COALESCE(do.unallocated_delivered_pieces, 0) * COALESCE(px.piece_px, 0) AS expected
                    FROM daily_orders do
                    CROSS JOIN p
                    JOIN customers c ON c.id = do.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    LEFT JOIN daily_order_assignments a ON a.daily_order_id = do.id
                    LEFT JOIN px ON px.daily_order_id = do.id
                    WHERE do.order_date >= p.f AND do.order_date < p.t
                      AND do.delivery_confirmed_at IS NOT NULL
                      AND COALESCE(do.square_invoice_id, '') = ''
                      AND do.cod_square_override_reason IS NULL
                      AND COALESCE(a.delivery_status, '') NOT IN ('failed', 'cancelled')
                ),
                m AS (
                    SELECT * FROM s
                    WHERE (s.how = 'cod' AND ABS(s.cash - s.billed) > 1 AND ABS(s.cash - s.expected) > 1)
                       OR (s.how <> 'cod' AND s.cash > 0)
                ),
                g AS (
                    SELECT m.customer_id, COUNT(*) AS stops, MIN(m.order_date) AS first_day, MAX(m.order_date) AS last_day,
                           ROUND(SUM(m.cash - m.billed), 2) AS diff_total,
                           CAST(SUBSTRING_INDEX(GROUP_CONCAT(m.id ORDER BY m.order_date DESC), ',', 1) AS UNSIGNED) AS last_order_id
                    FROM m GROUP BY m.customer_id
                )
                SELECT g.*, c.name AS store, m.billed AS last_billed, m.cash AS last_cash, d.name AS driver, m.driver_id
                FROM g
                JOIN m ON m.id = g.last_order_id
                JOIN customers c ON c.id = g.customer_id
                LEFT JOIN drivers d ON d.id = m.driver_id
                ORDER BY ABS(g.diff_total) DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $driver = trim((string)($r['driver'] ?? ''));
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'stops_n' => bakery_watcher_num($r['stops']),
                        'first_day' => (string)$r['first_day'],
                        'last_day' => (string)$r['last_day'],
                        'bill' => bakery_watcher_money($r['last_billed']),
                        'cash' => bakery_watcher_money($r['last_cash']),
                        'diff_total' => bakery_watcher_money_signed($r['diff_total']),
                        'driver' => $driver !== '' ? strtok($driver, ' ') : '—',
                    ],
                    'link' => 'billing_center.php?panel=cod&cod_date=' . rawurlencode((string)$r['last_day']),
                    'score' => abs((float)$r['diff_total']),
                ];
            },
        ],

        /*
         * Per driver, weekly: cash stops in the last 2 weeks where no cash was
         * ever recorded (stop never confirmed, or confirmed at $0 on a bill).
         * Not about turn-ins, which the team stopped recording.
         */
        'money_cod_stops_unrecorded' => [
            'kind' => 'risk',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'customers', 'drivers',
                'products', 'dough_types', 'product_lines', 'dated_route_removals', 'customer_delivery_skips',
                'route_carry_forwards'],
            'limit' => 6,
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t, CAST(:d14ago AS DATE) AS f),
                x AS (
                    SELECT i.daily_order_id,
                           SUM(CASE WHEN i.is_no_charge = 1 OR i.is_store_credit = 1 THEN 0
                                    ELSE COALESCE(i.unit_price, 0) * i.quantity END) AS booked,
                           MAX(pl.name = 'Pan Dulce') AS has_pan
                    FROM daily_order_items i
                    JOIN daily_orders d0 ON d0.id = i.daily_order_id
                    CROSS JOIN p
                    LEFT JOIN products pr ON pr.id = i.product_id
                    LEFT JOIN dough_types dt ON dt.id = pr.dough_type_id
                    LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
                    WHERE d0.order_date >= p.f AND d0.order_date < p.t
                    GROUP BY i.daily_order_id
                    HAVING SUM(CASE WHEN i.is_store_credit = 0 THEN i.quantity ELSE 0 END) > 0
                ),
                s AS (
                    SELECT COALESCE(a.driver_id, do.driver_id) AS driver_id, do.customer_id, do.order_date, x.booked,
                           (do.delivery_confirmed_at IS NULL
                            OR (COALESCE(do.amount_collected, 0) = 0 AND COALESCE(do.delivery_order_total, 0) > 0)) AS no_cash
                    FROM daily_orders do
                    CROSS JOIN p
                    JOIN x ON x.daily_order_id = do.id
                    JOIN customers c ON c.id = do.customer_id
                    LEFT JOIN daily_order_assignments a ON a.daily_order_id = do.id
                    WHERE do.order_date >= p.f AND do.order_date < p.t
                      AND c.archived_at IS NULL AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                      AND c.payment_terms NOT IN ('invoice', 'check')
                      AND (x.has_pan = 1 OR COALESCE(c.payment_collection, 'cod') = 'cod')
                      AND COALESCE(do.square_invoice_id, '') = ''
                      AND do.cod_square_override_reason IS NULL
                      AND COALESCE(a.driver_id, do.driver_id) IS NOT NULL
                      AND COALESCE(a.delivery_status, '') NOT IN ('failed', 'cancelled')
                      AND NOT EXISTS (SELECT 1 FROM dated_route_removals rm
                                      WHERE rm.customer_id = do.customer_id AND rm.delivery_date = do.order_date)
                      AND NOT EXISTS (SELECT 1 FROM customer_delivery_skips sk
                                      WHERE sk.customer_id = do.customer_id AND sk.skip_date = do.order_date)
                      AND NOT EXISTS (SELECT 1 FROM route_carry_forwards rcf
                                      WHERE rcf.customer_id = do.customer_id AND rcf.source_date = do.order_date
                                        AND rcf.status = 'active')
                )
                SELECT s.driver_id, d.name AS driver, SUM(s.no_cash) AS no_cash_stops, SUM(1 - s.no_cash) AS cash_stops,
                       COUNT(DISTINCT CASE WHEN s.no_cash = 1 THEN s.customer_id END) AS stores,
                       ROUND(SUM(CASE WHEN s.no_cash = 1 THEN s.booked ELSE 0 END)) AS booked,
                       MAX(CASE WHEN s.no_cash = 1 THEN s.order_date END) AS last_day
                FROM s
                LEFT JOIN drivers d ON d.id = s.driver_id
                GROUP BY s.driver_id, d.name
                HAVING SUM(s.no_cash) >= 3 AND SUM(CASE WHEN s.no_cash = 1 THEN s.booked ELSE 0 END) >= 100
                ORDER BY booked DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $driver = trim((string)($r['driver'] ?? ''));
                return [
                    'subject' => 'driver:' . (int)$r['driver_id'],
                    'params' => [
                        'driver' => $driver !== '' ? strtok($driver, ' ') : '#' . (int)$r['driver_id'],
                        'stops_n' => bakery_watcher_num($r['no_cash_stops']),
                        'stores_n' => bakery_watcher_num($r['stores']),
                        'booked' => bakery_watcher_money($r['booked']),
                        'recorded_n' => bakery_watcher_num($r['cash_stops']),
                    ],
                    'link' => 'route_summary.php?date=' . rawurlencode((string)$r['last_day']) . '&driver_id=' . (int)$r['driver_id'],
                    'score' => (float)$r['booked'],
                ];
            },
        ],

        /*
         * One standing question: invoice-store deliveries that were never
         * exported, emailed or sent through Square from the app. The export
         * was an August trial and "mark invoiced" was never used, so the real
         * question is where invoice stores are billed. Also counts Square
         * invoices made in the Square dashboard (no delivery linked), which
         * used to be a separate tip.
         */
        'money_invoice_accounts_unbilled' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'customers', 'billing_exports', 'billing_export_invoices', 'square_webhook_events'],
            'limit' => 1,
            'sql' => "WITH p0 AS (SELECT CAST(:today AS DATE) AS t),
                p AS (SELECT t - INTERVAL WEEKDAY(t) DAY AS mon FROM p0),
                be AS (SELECT MAX(created_at) AS last_export_at FROM billing_exports),
                sq AS (
                    SELECT COUNT(DISTINCT e.square_invoice_id) AS square_n
                    FROM square_webhook_events e
                    WHERE e.event_type = 'invoice.created'
                      AND e.processed_at >= NOW() - INTERVAL 90 DAY
                      AND e.daily_order_id IS NULL
                      AND COALESCE(e.square_invoice_id, '') <> ''
                      AND NOT EXISTS (
                          SELECT 1 FROM daily_orders o
                          WHERE o.square_invoice_id IS NOT NULL
                            AND CAST(o.square_invoice_id AS BINARY) = CAST(e.square_invoice_id AS BINARY)
                      )
                )
                SELECT SUM(do.order_date >= p.mon - INTERVAL 7 DAY) AS week_n,
                       ROUND(SUM(CASE WHEN do.order_date >= p.mon - INTERVAL 7 DAY THEN do.delivery_order_total ELSE 0 END)) AS week_amt,
                       COUNT(*) AS total_n, COUNT(DISTINCT do.customer_id) AS stores,
                       ROUND(SUM(do.delivery_order_total)) AS total_amt, MIN(do.order_date) AS oldest,
                       DATE(MAX(be.last_export_at)) AS last_export_day, MAX(sq.square_n) AS square_n
                FROM daily_orders do
                CROSS JOIN p
                CROSS JOIN be
                CROSS JOIN sq
                JOIN customers c ON c.id = do.customer_id AND c.payment_terms IN ('invoice', 'check')
                    AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                WHERE do.delivery_confirmed_at IS NOT NULL
                  AND do.delivery_confirmed_at > COALESCE(be.last_export_at, '1970-01-01')
                  AND do.order_date < p.mon
                  AND COALESCE(do.delivery_order_total, 0) > 0
                  AND COALESCE(do.square_invoice_id, '') = ''
                  AND do.invoice_sent_at IS NULL
                  AND do.status <> 'invoiced'
                  AND NOT EXISTS (SELECT 1 FROM billing_export_invoices e WHERE e.daily_order_id = do.id)
                HAVING COUNT(*) > 0 AND SUM(do.delivery_order_total) >= 500",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'invoice_billing',
                    'params' => [
                        'total_amt' => bakery_watcher_money($r['total_amt']),
                        'total_n' => bakery_watcher_num($r['total_n']),
                        'stores_n' => bakery_watcher_num($r['stores']),
                        'since_day' => (string)($r['last_export_day'] ?? $r['oldest']),
                        'week_n' => bakery_watcher_num($r['week_n']),
                        'week_amt' => bakery_watcher_money($r['week_amt']),
                        'square_n' => bakery_watcher_num($r['square_n'] ?? 0),
                    ],
                    'link' => 'billing_center.php?panel=export',
                    'score' => (float)$r['total_amt'],
                ];
            },
        ],

        /*
         * One-time owner decision: pieces delivered above the order from
         * 10-14 to 12-18 went on no priced line (fixed by #220). Valued at
         * each stop's own booked piece price, never the catalog. Stops where
         * the driver already collected cash above the bill (one store)
         * were paid for those pieces and are left out.
         */
        'money_overorder_gap_history' => [
            'kind' => 'question',
            'cadence' => 'weekly',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products'],
            'limit' => 1,
            'sql' => "WITH s AS (
                    SELECT do.id, do.customer_id, do.order_date, do.unallocated_delivered_pieces AS unalloc,
                           SUM(CASE WHEN i.is_no_charge = 0 AND i.is_store_credit = 0 AND COALESCE(pr.counted_separately, 0) = 0
                                    THEN i.quantity ELSE 0 END) AS ordered,
                           SUM(CASE WHEN i.is_no_charge = 0 AND i.is_store_credit = 0 AND COALESCE(pr.counted_separately, 0) = 0
                                    THEN i.quantity * i.unit_price ELSE 0 END)
                             / NULLIF(SUM(CASE WHEN i.is_no_charge = 0 AND i.is_store_credit = 0 AND COALESCE(pr.counted_separately, 0) = 0
                                    THEN i.quantity ELSE 0 END), 0) AS avg_px
                    FROM daily_orders do
                    JOIN customers c ON c.id = do.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    JOIN daily_order_items i ON i.daily_order_id = do.id
                    LEFT JOIN products pr ON pr.id = i.product_id
                    WHERE do.delivery_confirmed_at IS NOT NULL AND do.unallocated_delivered_pieces > 0
                      AND COALESCE(do.amount_collected, 0) <= COALESCE(do.delivery_order_total, 0) + 1
                    GROUP BY do.id, do.customer_id, do.order_date, do.unallocated_delivered_pieces
                ),
                st AS (
                    SELECT s.customer_id, SUM(s.unalloc * COALESCE(s.avg_px, 0)) AS v FROM s GROUP BY s.customer_id
                ),
                top3 AS (
                    SELECT GROUP_CONCAT(t.name ORDER BY t.v DESC SEPARATOR ', ') AS names
                    FROM (SELECT c.name, st.v FROM st JOIN customers c ON c.id = st.customer_id ORDER BY st.v DESC LIMIT 3) t
                )
                SELECT COUNT(*) AS stops, COUNT(DISTINCT s.customer_id) AS stores, SUM(s.unalloc) AS pieces,
                       ROUND(SUM(s.unalloc * COALESCE(s.avg_px, 0))) AS value, SUM(s.unalloc >= 0.5 * s.ordered) AS big,
                       MIN(s.order_date) AS first_day, MAX(s.order_date) AS last_day, MAX(top3.names) AS top_stores
                FROM s CROSS JOIN top3
                HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'overorder_gap',
                    'params' => [
                        'stops_n' => bakery_watcher_num($r['stops']),
                        'stores_n' => bakery_watcher_num($r['stores']),
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'value' => bakery_watcher_money($r['value']),
                        'big_n' => bakery_watcher_num($r['big']),
                        'first_day' => (string)$r['first_day'],
                        'last_day' => (string)$r['last_day'],
                        'top_stores' => (string)$r['top_stores'],
                    ],
                    'link' => 'billing_center.php?panel=customer',
                    'score' => (float)$r['value'],
                ];
            },
        ],

        /*
         * Regression guard for #220 and the header fix: a stop confirmed in
         * the last 7 days (and after the fix reached Live on 2026-12-21) whose
         * bill differs from its chargeable lines, or whose delivered pieces
         * are not all on priced lines. Should never fire.
         */
        'money_invoice_integrity_guard' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 3,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products'],
            'limit' => 6,
            'sql' => "WITH p AS (SELECT CAST(:d7ago AS DATE) AS f),
                x AS (
                    SELECT i.daily_order_id,
                           ROUND(SUM(CASE WHEN i.is_no_charge = 1 THEN 0
                                          WHEN i.is_store_credit = 1 THEN COALESCE(i.line_total, 0)
                                          WHEN i.delivered_quantity IS NOT NULL THEN ROUND(COALESCE(i.unit_price, 0) * i.delivered_quantity, 2)
                                          ELSE COALESCE(i.line_total, 0) END), 2) AS line_amt,
                           SUM(CASE WHEN COALESCE(pr.counted_separately, 0) = 0 AND i.is_store_credit = 0 AND i.is_no_charge = 0
                                    THEN COALESCE(i.delivered_quantity, 0) ELSE 0 END) AS line_pcs
                    FROM daily_order_items i
                    JOIN daily_orders d0 ON d0.id = i.daily_order_id
                    CROSS JOIN p
                    LEFT JOIN products pr ON pr.id = i.product_id
                    WHERE d0.order_date >= p.f AND d0.delivery_confirmed_at >= '2026-12-22 00:00:00'
                    GROUP BY i.daily_order_id
                )
                SELECT do.id AS order_id, do.order_date, do.customer_id, c.name AS store,
                       COALESCE(do.delivery_order_total, 0) AS stored_total, x.line_amt,
                       COALESCE(do.delivered_pieces, 0) AS delivered_pieces, x.line_pcs, do.unallocated_delivered_pieces AS unalloc
                FROM daily_orders do
                JOIN x ON x.daily_order_id = do.id
                JOIN customers c ON c.id = do.customer_id
                WHERE COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                  AND (ABS(COALESCE(do.delivery_order_total, 0) - x.line_amt) >= 0.01
                       OR do.unallocated_delivered_pieces > 0
                       OR (do.delivered_pieces IS NOT NULL AND x.line_pcs + do.unallocated_delivered_pieces <> do.delivered_pieces))
                ORDER BY do.order_date DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $off = (int)$r['delivered_pieces'] - (int)$r['line_pcs'];
                return [
                    'subject' => 'order:' . (int)$r['order_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'order_day' => (string)$r['order_date'],
                        'order_ref' => '#' . (int)$r['order_id'],
                        'bill_total' => bakery_watcher_money($r['stored_total']),
                        'lines_amt' => bakery_watcher_money($r['line_amt']),
                        'delivered_n' => bakery_watcher_num($r['delivered_pieces']),
                        'unpriced_n' => bakery_watcher_num(max(0, $off)),
                    ],
                    'link' => 'billing_center.php?panel=mismatch',
                    'score' => abs((float)$r['stored_total'] - (float)$r['line_amt']) + abs($off),
                ];
            },
        ],

        /*
         * Barras / bolillos (counted apart) ordered but mostly not recorded on
         * confirmed stops, worth $20 or more per store over 2 weeks. Estimated
         * pre-#220 splits are left out.
         */
        'money_counted_apart_short' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'customers', 'drivers', 'products'],
            'limit' => 6,
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t, CAST(:d14ago AS DATE) AS f),
                l AS (
                    SELECT do.id AS order_id, do.order_date, do.customer_id, COALESCE(a.driver_id, do.driver_id) AS driver_id,
                           pr.name AS product, i.quantity AS ordered, COALESCE(i.delivered_quantity, 0) AS delivered,
                           i.unit_price, (i.quantity - COALESCE(i.delivered_quantity, 0)) * i.unit_price AS not_billed
                    FROM daily_order_items i
                    JOIN daily_orders do ON do.id = i.daily_order_id
                    CROSS JOIN p
                    JOIN products pr ON pr.id = i.product_id AND pr.counted_separately = 1
                    LEFT JOIN daily_order_assignments a ON a.daily_order_id = do.id
                    WHERE do.order_date >= p.f AND do.order_date < p.t
                      AND do.delivery_confirmed_at IS NOT NULL
                      AND i.delivered_quantity_estimated = 0
                      AND i.quantity > 0 AND i.is_no_charge = 0 AND i.is_store_credit = 0
                      AND COALESCE(i.delivered_quantity, 0) < i.quantity * 0.5
                ),
                main AS (
                    SELECT i.daily_order_id, SUM(i.quantity) AS main_ordered
                    FROM daily_order_items i
                    JOIN (SELECT DISTINCT order_id FROM l) lo ON lo.order_id = i.daily_order_id
                    JOIN products pr ON pr.id = i.product_id
                    WHERE COALESCE(pr.counted_separately, 0) = 0 AND i.is_store_credit = 0 AND i.is_no_charge = 0
                    GROUP BY i.daily_order_id
                ),
                o AS (
                    SELECT DISTINCT l.order_id, COALESCE(m.main_ordered, 0) AS main_ordered, COALESCE(do.delivered_pieces, 0) AS main_left
                    FROM l JOIN daily_orders do ON do.id = l.order_id LEFT JOIN main m ON m.daily_order_id = l.order_id
                ),
                g AS (
                    SELECT l.customer_id, COUNT(DISTINCT l.order_id) AS stops, SUM(l.ordered) AS ordered, SUM(l.delivered) AS delivered,
                           ROUND(SUM(l.not_billed), 2) AS not_billed, MAX(l.unit_price) AS price,
                           MIN(l.order_date) AS first_day, MAX(l.order_date) AS last_day,
                           GROUP_CONCAT(DISTINCT l.product ORDER BY l.product SEPARATOR ', ') AS products,
                           CAST(SUBSTRING_INDEX(GROUP_CONCAT(l.driver_id ORDER BY l.order_date DESC), ',', 1) AS UNSIGNED) AS driver_id
                    FROM l GROUP BY l.customer_id
                    HAVING SUM(l.not_billed) >= 20
                ),
                om AS (
                    SELECT l2.customer_id, SUM(o.main_ordered) AS main_ordered, SUM(o.main_left) AS main_left
                    FROM (SELECT DISTINCT customer_id, order_id FROM l) l2 JOIN o ON o.order_id = l2.order_id
                    GROUP BY l2.customer_id
                )
                SELECT g.*, om.main_ordered, om.main_left, c.name AS store, d.name AS driver
                FROM g
                JOIN om ON om.customer_id = g.customer_id
                JOIN customers c ON c.id = g.customer_id
                LEFT JOIN drivers d ON d.id = g.driver_id
                WHERE COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                ORDER BY g.not_billed DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $driver = trim((string)($r['driver'] ?? ''));
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'product' => (string)$r['products'],
                        'ordered_n' => bakery_watcher_num($r['ordered']),
                        'recorded_n' => bakery_watcher_num($r['delivered']),
                        'stops_n' => bakery_watcher_num($r['stops']),
                        'first_day' => (string)$r['first_day'],
                        'not_billed' => bakery_watcher_money($r['not_billed']),
                        'price' => bakery_watcher_money($r['price']),
                        'main_left' => bakery_watcher_num($r['main_left']),
                        'main_ordered' => bakery_watcher_num($r['main_ordered']),
                        'driver' => $driver !== '' ? strtok($driver, ' ') : '—',
                    ],
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$r['not_billed'],
                ];
            },
        ],

        /*
         * Products sitting on orders at $0 that are not marked No charge or a
         * store credit, last 4 weeks through next week. One question per
         * product; it stays quiet until the lines change.
         */
        'money_unpriced_lines' => [
            'kind' => 'question',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products'],
            'limit' => 8,
            'sql' => "WITH p AS (SELECT CAST(:d28ago AS DATE) AS f, CAST(:today AS DATE) AS t, CAST(:d7ahead AS DATE) AS e),
                l AS (
                    SELECT i.product_id, o.customer_id, o.order_date, i.quantity,
                           (o.order_date >= p.t AND o.delivery_confirmed_at IS NULL AND o.status NOT IN ('delivered', 'invoiced')) AS upcoming
                    FROM daily_orders o
                    CROSS JOIN p
                    JOIN daily_order_items i ON i.daily_order_id = o.id
                    WHERE o.order_date >= p.f AND o.order_date <= p.e
                      AND i.quantity > 0 AND COALESCE(i.unit_price, 0) = 0
                      AND i.is_no_charge = 0 AND i.is_store_credit = 0
                )
                SELECT l.product_id, pr.name AS product, COUNT(*) AS lines_n, COUNT(DISTINCT l.customer_id) AS stores,
                       SUM(l.quantity) AS pieces, MIN(l.order_date) AS first_day, SUM(l.upcoming) AS upcoming_n,
                       SUBSTRING_INDEX(GROUP_CONCAT(DISTINCT cu.name ORDER BY cu.name SEPARATOR ', '), ', ', 4) AS store_list
                FROM l
                JOIN customers cu ON cu.id = l.customer_id
                JOIN products pr ON pr.id = l.product_id
                WHERE cu.is_active = 1 AND cu.archived_at IS NULL AND COALESCE(cu.sfb_origin, 'human') <> 'synthetic'
                GROUP BY l.product_id, pr.name
                ORDER BY pieces DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $upcoming = (int)$r['upcoming_n'];
                return [
                    'subject' => 'product:' . (int)$r['product_id'],
                    'params' => [
                        'product' => (string)$r['product'],
                        'lines_n' => bakery_watcher_num($r['lines_n']),
                        'stores_n' => bakery_watcher_num($r['stores']),
                        'pieces' => bakery_watcher_num($r['pieces']),
                        'first_day' => (string)$r['first_day'],
                        'upcoming_n' => bakery_watcher_num($upcoming),
                        'store_list' => (string)$r['store_list'],
                    ],
                    'severity' => $upcoming > 0 ? 2 : 1,
                    'link' => 'products.php',
                    'score' => (float)$r['pieces'],
                ];
            },
        ],

        /*
         * Stores whose booked piece price sits below the most common booked
         * price for the same products (from booked lines, never the catalog),
         * shown as a yearly dollar effect. Rounded so the note only changes
         * when the deal really moves.
         */
        'money_below_typical_price' => [
            'kind' => 'idea',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers'],
            'limit' => 5,
            'sql' => "WITH p AS (SELECT CAST(:d28ago AS DATE) AS f, CAST(:today AS DATE) AS t),
                l AS (
                    SELECT do.customer_id, i.product_id, i.unit_price, COALESCE(i.delivered_quantity, i.quantity) AS q
                    FROM daily_order_items i
                    JOIN daily_orders do ON do.id = i.daily_order_id
                    CROSS JOIN p
                    JOIN customers c ON c.id = do.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                        AND COALESCE(c.pricing_tier, 'retail') <> 'wholesale'
                    WHERE do.delivery_confirmed_at IS NOT NULL AND do.order_date >= p.f AND do.order_date < p.t
                      AND i.is_no_charge = 0 AND i.is_store_credit = 0 AND i.unit_price > 0
                ),
                pm AS (
                    SELECT product_id, unit_price,
                           ROW_NUMBER() OVER (PARTITION BY product_id ORDER BY SUM(q) DESC, unit_price DESC) AS rn
                    FROM l GROUP BY product_id, unit_price
                ),
                typ AS (SELECT product_id, unit_price AS typical FROM pm WHERE rn = 1)
                SELECT l.customer_id, c.name AS store, SUM(l.q) AS pieces,
                       ROUND(SUM(l.q * l.unit_price) / SUM(l.q), 2) AS avg_paid,
                       ROUND(SUM(l.q * t.typical) / SUM(l.q), 2) AS avg_typical,
                       ROUND(SUM(l.q * (t.typical - l.unit_price)), 2) AS gap
                FROM l
                JOIN typ t ON t.product_id = l.product_id
                JOIN customers c ON c.id = l.customer_id
                WHERE l.unit_price < t.typical - 0.005 AND c.is_active = 1 AND c.archived_at IS NULL
                GROUP BY l.customer_id, c.name
                HAVING SUM(l.q * (t.typical - l.unit_price)) >= 25
                ORDER BY gap DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $gap = (float)$r['gap'];
                $yearly = round($gap * 365 / 28, -1);
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'paid' => bakery_watcher_money($r['avg_paid']),
                        'typical' => bakery_watcher_money($r['avg_typical']),
                        'yearly' => bakery_watcher_money(round($yearly, -1)),
                        'gap4w' => bakery_watcher_money(round($gap, -1)),
                        'pieces' => bakery_watcher_num(round((float)$r['pieces'], -2)),
                    ],
                    'link' => 'pan_dulce_pricing.php',
                    'score' => $yearly,
                ];
            },
        ],

        /*
         * A store's agreed Pan Dulce price (customers.default_pan_dulce_price)
         * that its open orders for the coming week do not carry, because the
         * orders were priced before the change. Follows the price resolver:
         * store product prices and the wholesale tier win, counted-apart
         * items are excluded.
         */
        'money_store_price_not_on_open_orders' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers', 'products', 'dough_types', 'product_lines',
                'customer_product_prices'],
            'limit' => 8,
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t, CAST(:d7ahead AS DATE) AS e)
                SELECT d.customer_id, c.name AS store, c.default_pan_dulce_price AS store_price,
                       ROUND(SUM(i.quantity * i.unit_price) / SUM(i.quantity), 2) AS line_price,
                       COUNT(DISTINCT d.id) AS orders_n, SUM(i.quantity) AS pieces,
                       ROUND(SUM(i.quantity * (i.unit_price - c.default_pan_dulce_price)), 2) AS diff,
                       MIN(d.order_date) AS first_day, MAX(d.order_date) AS last_day
                FROM daily_orders d
                CROSS JOIN p
                JOIN daily_order_items i ON i.daily_order_id = d.id AND i.is_store_credit = 0 AND i.is_no_charge = 0
                JOIN customers c ON c.id = d.customer_id
                JOIN products pr ON pr.id = i.product_id
                JOIN dough_types dt ON dt.id = pr.dough_type_id
                JOIN product_lines pl ON pl.id = dt.product_line_id AND pl.name = 'Pan Dulce'
                LEFT JOIN customer_product_prices cpp ON cpp.customer_id = d.customer_id AND cpp.product_id = i.product_id
                WHERE d.order_date >= p.t AND d.order_date <= p.e
                  AND d.delivery_confirmed_at IS NULL AND d.status NOT IN ('delivered', 'invoiced')
                  AND c.is_active = 1 AND c.archived_at IS NULL AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                  AND c.default_pan_dulce_price > 0 AND c.pricing_tier <> 'wholesale'
                  AND cpp.product_id IS NULL
                  AND COALESCE(pr.counted_separately, 0) = 0
                  AND i.quantity > 0
                  AND ABS(i.unit_price - c.default_pan_dulce_price) > 0.005
                GROUP BY d.customer_id, c.name, c.default_pan_dulce_price
                HAVING ABS(SUM(i.quantity * (i.unit_price - c.default_pan_dulce_price))) >= 5
                ORDER BY ABS(SUM(i.quantity * (i.unit_price - c.default_pan_dulce_price))) DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'agreed_price' => bakery_watcher_money($r['store_price']),
                        'line_price' => bakery_watcher_money($r['line_price']),
                        'orders_n' => bakery_watcher_num($r['orders_n']),
                        'first_day' => (string)$r['first_day'],
                        'last_day' => (string)$r['last_day'],
                        'diff' => bakery_watcher_money_signed($r['diff']),
                        'pieces' => bakery_watcher_num($r['pieces']),
                    ],
                    'link' => 'daily_orders.php?date=' . rawurlencode((string)$r['first_day']),
                    'score' => abs((float)$r['diff']),
                ];
            },
        ],

        /*
         * Integrity guard: a door-credit line that adds money to the bill, or
         * whose pieces do not match the pieces taken back.
         */
        'money_credit_line_charged' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers'],
            'limit' => 6,
            'sql' => "WITH p AS (SELECT CAST(:d90ago AS DATE) AS f)
                SELECT do.id AS order_id, do.customer_id, c.name AS store, do.order_date,
                       do.delivery_confirmed_at IS NOT NULL AS confirmed, COALESCE(do.credits_taken_back, 0) AS taken_back,
                       i.quantity AS credit_qty, i.unit_price, i.line_total
                FROM daily_orders do
                CROSS JOIN p
                JOIN daily_order_items i ON i.daily_order_id = do.id AND i.is_store_credit = 1
                JOIN customers c ON c.id = do.customer_id
                WHERE do.order_date >= p.f
                  AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                  AND (i.line_total >= 0 OR i.quantity <= 0 OR i.quantity <> COALESCE(do.credits_taken_back, 0))
                ORDER BY do.order_date DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                $expected = -abs((int)$r['taken_back'] * (float)$r['unit_price']);
                $error = abs((float)$r['line_total'] - $expected);
                $charged = (float)$r['line_total'] >= 0;
                return [
                    'subject' => 'order:' . (int)$r['order_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'order_day' => (string)$r['order_date'],
                        'credit_n' => bakery_watcher_num($r['credit_qty']),
                        'line_total' => bakery_watcher_money_signed($r['line_total']),
                        'back_n' => bakery_watcher_num($r['taken_back']),
                        'error' => bakery_watcher_money($error),
                    ],
                    // Urgent only while the bill is fresh enough to fix before it is paid.
                    'severity' => ($charged && (int)$r['confirmed'] === 1
                        && (string)$r['order_date'] >= (string)$ctx['params']['d14ago']) ? 3 : 2,
                    'link' => 'billing_center.php?panel=customer&customer_id=' . (int)$r['customer_id']
                        . '&start_date=' . rawurlencode((string)$r['order_date']) . '&end_date=' . rawurlencode((string)$r['order_date']),
                    'score' => $error,
                ];
            },
        ],

        /*
         * Door credits bigger than everything left on the store's two
         * previous visits with bread (confirmed pieces, or the order when the
         * stop was not confirmed). Empty dated rows are skipped, so a weekly
         * store is compared with its real last deliveries.
         */
        'money_credits_exceed_drops' => [
            'kind' => 'risk',
            'cadence' => 'daily',
            'severity' => 2,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'customers'],
            'limit' => 6,
            'sql' => "WITH p AS (SELECT CAST(:d56ago AS DATE) AS f, CAST(:d28ago AS DATE) AS g, CAST(:today AS DATE) AS t),
                it AS (
                    SELECT i.daily_order_id,
                           SUM(CASE WHEN i.is_store_credit = 0 THEN i.quantity ELSE 0 END) AS ordered_pcs,
                           -SUM(CASE WHEN i.is_store_credit = 1 THEN i.line_total ELSE 0 END) AS credit_usd
                    FROM daily_order_items i
                    JOIN daily_orders d0 ON d0.id = i.daily_order_id
                    CROSS JOIN p
                    WHERE d0.order_date >= p.f AND d0.order_date < p.t
                    GROUP BY i.daily_order_id
                ),
                o AS (
                    SELECT do.id, do.customer_id, do.order_date, do.delivery_confirmed_at,
                           COALESCE(do.credits_taken_back, 0) AS ctb, COALESCE(it.credit_usd, 0) AS credit_usd,
                           CASE WHEN do.delivery_confirmed_at IS NOT NULL THEN COALESCE(do.delivered_pieces, 0)
                                ELSE COALESCE(it.ordered_pcs, 0) END AS left_or_ordered
                    FROM daily_orders do
                    CROSS JOIN p
                    JOIN customers c ON c.id = do.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    LEFT JOIN it ON it.daily_order_id = do.id
                    WHERE do.order_date >= p.f AND do.order_date < p.t
                      AND (do.delivery_confirmed_at IS NOT NULL OR COALESCE(it.ordered_pcs, 0) > 0)
                ),
                v AS (
                    SELECT o.*, LAG(o.order_date, 2) OVER w AS prev2_date,
                           COALESCE(LAG(o.left_or_ordered, 1) OVER w, 0) + COALESCE(LAG(o.left_or_ordered, 2) OVER w, 0) AS prev2_left
                    FROM o
                    WINDOW w AS (PARTITION BY o.customer_id ORDER BY o.order_date, o.id)
                )
                SELECT v.customer_id, c.name AS store, COUNT(*) AS stops, SUM(v.ctb) AS credits, SUM(v.prev2_left) AS prev2_left,
                       ROUND(SUM(v.credit_usd), 2) AS usd, MIN(v.order_date) AS first_day, MAX(v.order_date) AS last_day
                FROM v
                CROSS JOIN p
                JOIN customers c ON c.id = v.customer_id
                WHERE v.order_date >= p.g AND v.delivery_confirmed_at IS NOT NULL AND v.prev2_date IS NOT NULL
                  AND v.ctb >= 10 AND v.ctb > v.prev2_left
                GROUP BY v.customer_id, c.name
                ORDER BY credits DESC",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'customer:' . (int)$r['customer_id'],
                    'params' => [
                        'store' => (string)$r['store'],
                        'credits_n' => bakery_watcher_num($r['credits']),
                        'stops_n' => bakery_watcher_num($r['stops']),
                        'first_day' => (string)$r['first_day'],
                        'prev_n' => bakery_watcher_num($r['prev2_left']),
                        'money_back' => bakery_watcher_money($r['usd']),
                    ],
                    'link' => 'customer_record.php?customer_id=' . (int)$r['customer_id'],
                    'score' => (float)$r['credits'],
                ];
            },
        ],

        /*
         * Square's payment messages refused by the app in the last 24 hours
         * (403 bad signature, 503 not set up). Silence is normal here: the
         * shop often goes days without Square activity.
         */
        'money_square_webhook_health' => [
            'kind' => 'risk',
            'cadence' => 'hourly',
            'severity' => 3,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['request_log'],
            'limit' => 1,
            'sql' => "SELECT COUNT(*) AS calls, SUM(r.status >= 400) AS failed, SUM(r.status = 403) AS bad_signature,
                       SUM(r.status = 503) AS not_configured, MAX(CASE WHEN r.status >= 400 THEN r.occurred_at END) AS last_failed_at
                FROM request_log r
                WHERE r.page = 'square_webhook' AND r.occurred_at >= NOW() - INTERVAL 24 HOUR
                HAVING SUM(r.status >= 400) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                return [
                    'subject' => 'square_webhook',
                    'params' => [
                        'failed_n' => bakery_watcher_num($r['failed']),
                        'calls_n' => bakery_watcher_num($r['calls']),
                        'sig_n' => bakery_watcher_num($r['bad_signature']),
                        'off_n' => bakery_watcher_num($r['not_configured']),
                        'last_time' => bakery_watcher_money_time($r['last_failed_at']),
                    ],
                    'score' => (float)$r['failed'],
                ];
            },
        ],

        /*
         * Activity, weekly: last full week (Mon-Sun) billed against the four
         * weeks before, with the routed confirmation rate. Snapshot bills
         * only; the value of open routed stops is estimated at the usual
         * bill-to-booked fill, never from the catalog.
         */
        'money_weekly_revenue' => [
            'kind' => 'activity',
            'cadence' => 'weekly',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'customers'],
            'limit' => 1,
            'sql' => "WITH p0 AS (SELECT CAST(:today AS DATE) AS t),
                p AS (SELECT t - INTERVAL WEEKDAY(t) DAY AS mon FROM p0),
                x AS (
                    SELECT i.daily_order_id,
                           SUM(CASE WHEN i.is_no_charge = 1 OR i.is_store_credit = 1 THEN 0
                                    ELSE COALESCE(i.unit_price, 0) * i.quantity END) AS booked
                    FROM daily_order_items i
                    JOIN daily_orders d0 ON d0.id = i.daily_order_id
                    CROSS JOIN p
                    WHERE d0.order_date >= p.mon - INTERVAL 35 DAY AND d0.order_date < p.mon
                    GROUP BY i.daily_order_id
                    HAVING SUM(CASE WHEN i.is_store_credit = 0 THEN i.quantity ELSE 0 END) > 0
                ),
                s AS (
                    SELECT FLOOR(DATEDIFF(p.mon - INTERVAL 1 DAY, do.order_date) / 7) AS wk,
                           COALESCE(a.driver_id, do.driver_id) IS NOT NULL AS routed,
                           do.delivery_confirmed_at IS NOT NULL AS confirmed,
                           CASE WHEN do.delivery_confirmed_at IS NOT NULL THEN COALESCE(do.delivery_order_total, 0) ELSE 0 END AS billed,
                           CASE WHEN do.delivery_confirmed_at IS NOT NULL THEN x.booked ELSE 0 END AS booked_conf,
                           CASE WHEN do.delivery_confirmed_at IS NULL AND COALESCE(a.driver_id, do.driver_id) IS NOT NULL
                                THEN x.booked ELSE 0 END AS open_booked,
                           CASE WHEN do.delivery_confirmed_at IS NOT NULL THEN COALESCE(do.amount_collected, 0) ELSE 0 END AS cash
                    FROM daily_orders do
                    CROSS JOIN p
                    JOIN x ON x.daily_order_id = do.id
                    JOIN customers c ON c.id = do.customer_id AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    LEFT JOIN daily_order_assignments a ON a.daily_order_id = do.id
                    WHERE do.order_date >= p.mon - INTERVAL 35 DAY AND do.order_date < p.mon
                      AND COALESCE(a.delivery_status, '') NOT IN ('failed', 'cancelled')
                )
                SELECT MAX(p.mon) - INTERVAL 7 DAY AS week_start,
                       SUM(CASE WHEN s.wk = 0 THEN s.routed ELSE 0 END) AS routed,
                       SUM(CASE WHEN s.wk = 0 THEN s.confirmed ELSE 0 END) AS confirmed,
                       ROUND(SUM(CASE WHEN s.wk = 0 THEN s.billed ELSE 0 END)) AS billed,
                       ROUND(SUM(CASE WHEN s.wk = 0 THEN s.open_booked ELSE 0 END)) AS open_booked,
                       ROUND(SUM(CASE WHEN s.wk = 0 THEN s.cash ELSE 0 END)) AS cash,
                       ROUND(SUM(CASE WHEN s.wk BETWEEN 1 AND 4 THEN s.billed ELSE 0 END) / 4) AS prior_billed,
                       SUM(CASE WHEN s.wk BETWEEN 1 AND 4 THEN s.confirmed ELSE 0 END)
                         / NULLIF(SUM(CASE WHEN s.wk BETWEEN 1 AND 4 THEN s.routed ELSE 0 END), 0) AS prior_rate,
                       SUM(s.billed) / NULLIF(SUM(s.booked_conf), 0) AS fill
                FROM s CROSS JOIN p
                HAVING SUM(CASE WHEN s.wk = 0 THEN s.routed ELSE 0 END) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                $routed = (int)$r['routed'];
                $rate = $routed > 0 ? (int)$r['confirmed'] / $routed : 0.0;
                $priorRate = $r['prior_rate'] === null ? null : (float)$r['prior_rate'];
                $fill = $r['fill'] === null ? 0.65 : max(0.0, min(1.0, (float)$r['fill']));
                $billed = (float)$r['billed'];
                $priorBilled = (float)$r['prior_billed'];
                $flag = ($priorBilled > 0 && $billed < 0.75 * $priorBilled)
                    || ($priorRate !== null && $rate < $priorRate - 0.15);
                $week = (string)$r['week_start'];
                return [
                    'subject' => 'week:' . $week,
                    'params' => [
                        'week_day' => $week,
                        'billed' => bakery_watcher_money($billed),
                        'confirmed_n' => bakery_watcher_num($r['confirmed']),
                        'routed_n' => bakery_watcher_num($routed),
                        'rate' => bakery_watcher_pct($rate),
                        'prior_billed' => bakery_watcher_money($priorBilled),
                        'prior_rate' => $priorRate === null ? '—' : bakery_watcher_pct($priorRate),
                        'open_value' => bakery_watcher_money(round((float)$r['open_booked'] * $fill, -2)),
                        'fill' => bakery_watcher_pct($fill),
                        'cash' => bakery_watcher_money($r['cash']),
                    ],
                    'severity' => $flag ? 2 : 1,
                    'link' => 'billing_center.php?panel=invoices&range=custom&start_date=' . rawurlencode($week)
                        . '&end_date=' . rawurlencode(date('Y-m-d', strtotime($week . ' +6 days'))),
                    'score' => $billed,
                ];
            },
        ],

        /*
         * Activity, live: today's money so far, from snapshot bills and the
         * cash drivers recorded, plus what the open routed stops are booked
         * at. Always FYI: a driver who has confirmed nothing is raised per
         * driver by delivery_today_progress, so this note does not repeat it.
         */
        'money_today' => [
            'kind' => 'activity',
            'cadence' => 'live',
            'severity' => 1,
            'version' => 1,
            'since' => '2026-12-25',
            'requires' => ['daily_orders', 'daily_order_items', 'daily_order_assignments', 'customers'],
            'limit' => 1,
            'sql' => "WITH p AS (SELECT CAST(:today AS DATE) AS t),
                x AS (
                    SELECT i.daily_order_id,
                           SUM(CASE WHEN i.is_no_charge = 1 OR i.is_store_credit = 1 THEN 0
                                    ELSE COALESCE(i.unit_price, 0) * i.quantity END) AS booked
                    FROM daily_order_items i
                    JOIN daily_orders d0 ON d0.id = i.daily_order_id
                    CROSS JOIN p
                    WHERE d0.order_date = p.t
                    GROUP BY i.daily_order_id
                    HAVING SUM(CASE WHEN i.is_store_credit = 0 AND i.quantity > 0 THEN i.quantity ELSE 0 END) > 0
                ),
                s AS (
                    SELECT do.id, COALESCE(a.driver_id, do.driver_id) AS driver_id, do.delivery_confirmed_at,
                           a.delivery_status, do.delivery_order_total, do.amount_collected, x.booked
                    FROM daily_orders do
                    CROSS JOIN p
                    JOIN x ON x.daily_order_id = do.id
                    JOIN customers c ON c.id = do.customer_id AND c.archived_at IS NULL
                        AND COALESCE(c.sfb_origin, 'human') <> 'synthetic'
                    LEFT JOIN daily_order_assignments a ON a.daily_order_id = do.id
                    WHERE do.order_date = p.t
                )
                SELECT COUNT(*) AS stops,
                       SUM(s.driver_id IS NOT NULL) AS routed,
                       SUM(s.delivery_confirmed_at IS NOT NULL) AS confirmed,
                       SUM(s.delivery_confirmed_at IS NULL AND s.driver_id IS NOT NULL
                           AND COALESCE(s.delivery_status, '') NOT IN ('failed', 'cancelled')) AS routed_open,
                       ROUND(SUM(CASE WHEN s.delivery_confirmed_at IS NULL AND s.driver_id IS NOT NULL
                           AND COALESCE(s.delivery_status, '') NOT IN ('failed', 'cancelled') THEN s.booked ELSE 0 END)) AS open_booked,
                       SUM(s.driver_id IS NULL) AS unrouted,
                       ROUND(SUM(CASE WHEN s.delivery_confirmed_at IS NOT NULL THEN COALESCE(s.delivery_order_total, 0) ELSE 0 END), 2) AS billed,
                       ROUND(SUM(CASE WHEN s.delivery_confirmed_at IS NOT NULL THEN COALESCE(s.amount_collected, 0) ELSE 0 END), 2) AS cash,
                       MAX(s.delivery_confirmed_at) AS last_confirm_at
                FROM s
                HAVING COUNT(*) > 0",
            'hit' => static function (array $r, array $ctx): ?array {
                $routed = (int)$r['routed'];
                $confirmed = (int)$r['confirmed'];
                if ($routed === 0 && $confirmed === 0) {
                    return null;
                }
                $today = (string)$ctx['params']['today'];
                return [
                    'subject' => 'day:' . $today,
                    'params' => [
                        'confirmed_n' => bakery_watcher_num($confirmed),
                        'routed_n' => bakery_watcher_num($routed),
                        'billed' => bakery_watcher_money($r['billed']),
                        'cash' => bakery_watcher_money($r['cash']),
                        'last_time' => bakery_watcher_money_time($r['last_confirm_at']),
                        'open_n' => bakery_watcher_num($r['routed_open']),
                        'open_value' => bakery_watcher_money($r['open_booked']),
                        'unrouted_n' => bakery_watcher_num($r['unrouted']),
                    ],
                    'severity' => 1,
                    'link' => 'route_manager.php?date=' . rawurlencode($today),
                    'score' => (float)$confirmed,
                ];
            },
        ],
    ];
}
