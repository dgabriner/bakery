<?php
/**
 * Bakery Watcher rules (claim #304), one file per area.
 *
 * A rule is an array:
 *   domain    orders | production | delivery | money | customers | people | system | cross
 *   kind      risk | question | idea | improvement | tip | activity
 *   cadence   live (5 min) | hourly | daily (after 5 AM) | weekly
 *   severity  1 note, 2 worth a look, 3 urgent (a hit may override)
 *   version   bump when the rule's logic or wording changes; set 'changed'
 *   since     date the rule was added; changed: one line on the last change
 *   requires  tables that must exist, or the rule is skipped
 *   sql       one read-only SELECT. Named date parameters (:today, :yesterday,
 *             :tomorrow, :d7ago ... :d90ago, :d7ahead) are bound from PHP in
 *             bakery time. The pass pins the connection to Pacific time, so
 *             NOW() and DATE(timestamp) also read in bakery time.
 *   hit       fn(array $row, array $ctx): ?array  ->  subject, params, severity, link, score
 *             params are scalars. Name a date param *_day and give Y-m-d; it
 *             is written out in the reader's language. Format money and counts
 *             with bakery_watcher_money() / bakery_watcher_num() before storing.
 *   run       fn(PDO $db, array $ctx): array  (instead of sql, to reuse PHP)
 *   limit     most open notes this rule keeps (default 12)
 *
 * Text lives in lang/en.php and lang/es.php as watcher.r.<id>.name / title /
 * why / do, filled from the hit's params (:name placeholders).
 */

if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

const BAKERY_WATCHER_RULE_AREAS = ['orders', 'production', 'delivery', 'money', 'customers', 'people', 'system', 'cross'];

foreach (BAKERY_WATCHER_RULE_AREAS as $bakeryWatcherArea) {
    if (is_file(__DIR__ . '/bakery_watcher_rules_' . $bakeryWatcherArea . '.php')) {
        require_once __DIR__ . '/bakery_watcher_rules_' . $bakeryWatcherArea . '.php';
    }
}
unset($bakeryWatcherArea);

/** @return array<string, array<string, mixed>> */
function bakery_watcher_rule_definitions(): array
{
    $all = [];
    foreach (BAKERY_WATCHER_RULE_AREAS as $area) {
        $fn = 'bakery_watcher_rules_' . $area;
        if (!function_exists($fn)) {
            continue;
        }
        foreach ($fn() as $id => $rule) {
            $rule['domain'] = $rule['domain'] ?? $area;
            $all[$id] = $rule;
        }
    }
    return $all;
}

/** Money as the Watcher writes it in a sentence: $1,234 or $12.50. */
function bakery_watcher_money($amount): string
{
    $amount = (float)$amount;
    return '$' . (abs($amount - round($amount)) < 0.005 ? number_format($amount) : number_format($amount, 2));
}

/** A whole number with thousands separators. */
function bakery_watcher_num($n): string
{
    return number_format((float)$n);
}

/** A percentage, whole: 37%. */
function bakery_watcher_pct($ratio): string
{
    return (string)round((float)$ratio * 100) . '%';
}

/**
 * A short bakery-time date for sentences: Tue Dec 24 (mar 24 dic). Rules
 * store dates as Y-m-d under a param key ending in _day; the screen calls
 * this when it renders, in the reader's language.
 */
function bakery_watcher_day(?string $ymd): string
{
    if ($ymd === null || $ymd === '') {
        return '';
    }
    try {
        $d = new DateTimeImmutable(substr($ymd, 0, 10), bakery_watcher_timezone());
    } catch (Throwable $e) {
        return (string)$ymd;
    }
    if (function_exists('bakery_locale') && bakery_locale() === 'es') {
        $days = [1 => 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
        $months = [1 => 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        return $days[(int)$d->format('N')] . ' ' . (int)$d->format('j') . ' ' . $months[(int)$d->format('n')];
    }
    return $d->format('D M j');
}
