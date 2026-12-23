<?php
/**
 * Planning Console: one read-only week board of customers by zone and driver,
 * standing and dated orders, past deliveries and the week ahead.
 *
 * Contract (docs/PLANNING_CONSOLE.md):
 *  - GET never writes. No generation, horizon fill, ensure or DDL from here.
 *    That is why drivers, delivery state and the store-credit product are read
 *    with local SELECTs instead of bakery_get_drivers and friends.
 *  - Dated beats standing per customer and date, never all-or-nothing per date.
 *  - Money is the stored line price or the confirmed delivery total. Never the
 *    live catalog price.
 *  - "Not recorded" is never 0 and never green.
 *  - Carry-forward targets are shown apart and left out of every total.
 *  - In-page writes go only through daily_orders_api.php, the standing orders
 *    manager save_order action and standing_routes.php save_route. This file
 *    only builds their payloads.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/ui.php';

require_once __DIR__ . '/demand_review.php';
require_once __DIR__ . '/standing_route_analysis.php';
require_once __DIR__ . '/zones_catalog.php';
require_once __DIR__ . '/route_summary.php';
require_once __DIR__ . '/photo_handler.php';
require_once __DIR__ . '/route_load.php';
require_once __DIR__ . '/daily_order_generation.php';
require_once __DIR__ . '/daily_order_skip.php';
require_once __DIR__ . '/operational_exceptions.php';
require_once __DIR__ . '/customer_record.php';
require_once __DIR__ . '/production_cadence.php';
if (!function_exists('bakery_sfb_ops_origin_clause')) {
    require_once __DIR__ . '/sfb_origin.php';
}
if (!function_exists('bakery_customer_zone_join_sql')) {
    require_once __DIR__ . '/common_functions.php';
}

// The console's functions live in these parts, in section order
// (docs/PLANNING_CONSOLE.md). Each part only defines functions.
require_once __DIR__ . '/planning_console_config.php';
require_once __DIR__ . '/planning_console_links.php';
require_once __DIR__ . '/planning_console_loaders.php';
require_once __DIR__ . '/planning_console_derive.php';
require_once __DIR__ . '/planning_console_lens_derive.php';
require_once __DIR__ . '/planning_console_cells.php';
require_once __DIR__ . '/planning_console_rows.php';
require_once __DIR__ . '/planning_console_insights.php';
require_once __DIR__ . '/planning_console_build.php';
require_once __DIR__ . '/planning_console_gaps.php';
require_once __DIR__ . '/planning_console_render.php';
require_once __DIR__ . '/planning_console_render_page.php';
require_once __DIR__ . '/planning_console_lens_today.php';
require_once __DIR__ . '/planning_console_lens_plan.php';
require_once __DIR__ . '/planning_console_lens_kitchen.php';
require_once __DIR__ . '/planning_console_lens_results.php';
