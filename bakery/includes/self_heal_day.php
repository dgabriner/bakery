<?php
/**
 * Light helpers for the staff-page self-heal beacon day.
 *
 * The header needs the sell day, the 3:00 AM window, and "now" in Pacific
 * time without loading daily_order_generation.php and the files it pulls in.
 * cron_run.php and daily_order_generation.php keep thin wrappers so every
 * existing caller still works.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

if (!function_exists('bakery_cron_timezone')) {
    function bakery_cron_timezone(): DateTimeZone
    {
        return new DateTimeZone('America/Los_Angeles');
    }
}

if (!function_exists('bakery_cron_now')) {
    function bakery_cron_now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', bakery_cron_timezone());
    }
}

if (!function_exists('bakery_demand_self_heal_sell_day')) {
    function bakery_demand_self_heal_sell_day(DateTimeImmutable $now): string
    {
        return $now->setTimezone(bakery_cron_timezone())->format('Y-m-d');
    }
}

if (!function_exists('bakery_demand_self_heal_window_open')) {
    /**
     * 3:00 AM America/Los_Angeles is the first moment a missed 2:30 AM build may run.
     */
    function bakery_demand_self_heal_window_open(DateTimeImmutable $now): bool
    {
        $pt = $now->setTimezone(bakery_cron_timezone());
        return $pt >= $pt->setTime(3, 0, 0);
    }
}
