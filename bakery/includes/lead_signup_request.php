<?php
/**
 * Lead sign-up request reading (#229): what a prospect asked for, in the
 * viewer's language. Kept apart from includes/lead_signup.php so the customer
 * portal home can show the welcome card without loading the sales library.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

/** HH:MM from a time input, or null. */
function bakery_lead_signup_time($value): ?string
{
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $value, $match)) {
        return null;
    }
    return $match[1] . ':' . $match[2];
}

/**
 * Days are 1 (Monday) to 7 (Sunday).
 *
 * @return list<int>
 */
function bakery_lead_signup_days($raw): array
{
    $days = [];
    foreach ((array)$raw as $day) {
        $day = (int)$day;
        if ($day >= 1 && $day <= 7) {
            $days[$day] = $day;
        }
    }
    ksort($days);
    return array_values($days);
}

/**
 * Decode a stored request and attach product names. Unknown products drop out.
 *
 * @return array{days:list<int>,items:list<array{product_id:int,name:string,quantity:int}>,deliver_after:?string,deliver_by:?string,notes:string,contact_name:string}
 */
function bakery_lead_signup_decode_request(PDO $db, ?string $json): array
{
    $data = json_decode((string)$json, true);
    $data = is_array($data) ? $data : [];
    $items = [];
    $ids = [];
    foreach ((array)($data['items'] ?? []) as $item) {
        $productId = (int)($item['product_id'] ?? 0);
        $qty = (int)($item['quantity'] ?? 0);
        if ($productId > 0 && $qty > 0) {
            $items[$productId] = $qty;
            $ids[] = $productId;
        }
    }
    $names = [];
    if ($ids !== []) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("SELECT id, name FROM products WHERE id IN ({$marks})");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(int)$row['id']] = (string)$row['name'];
        }
    }
    $list = [];
    foreach ($items as $productId => $qty) {
        if (isset($names[$productId])) {
            $list[] = ['product_id' => $productId, 'name' => $names[$productId], 'quantity' => $qty];
        }
    }
    return [
        'days' => bakery_lead_signup_days($data['days'] ?? []),
        'items' => $list,
        'deliver_after' => bakery_lead_signup_time($data['deliver_after'] ?? ''),
        'deliver_by' => bakery_lead_signup_time($data['deliver_by'] ?? ''),
        'notes' => trim((string)($data['notes'] ?? '')),
        'contact_name' => trim((string)($data['contact_name'] ?? '')),
    ];
}

/** "6:00 AM" from "06:00" in the viewer's language. */
function bakery_lead_signup_time_label(string $time): string
{
    return function_exists('bakery_locale_time') ? bakery_locale_time('2000-01-01 ' . $time . ':00') : $time;
}

/** "6:00 AM to 9:00 AM", "after 6:00 AM", "by 9:00 AM", or ''. */
function bakery_lead_signup_window_label(?string $after, ?string $by): string
{
    if ($after !== null && $by !== null) {
        return bakery_t('signup.window_between', [
            'after' => bakery_lead_signup_time_label($after),
            'by' => bakery_lead_signup_time_label($by),
        ]);
    }
    if ($after !== null) {
        return bakery_t('signup.window_after_only', ['time' => bakery_lead_signup_time_label($after)]);
    }
    if ($by !== null) {
        return bakery_t('signup.window_by_only', ['time' => bakery_lead_signup_time_label($by)]);
    }
    return '';
}

/** "Dec 21" in the viewer's language, from a date or datetime. */
function bakery_lead_signup_date_label(?string $when): string
{
    $when = trim((string)$when);
    if ($when === '') {
        return '';
    }
    try {
        $date = new DateTimeImmutable($when);
    } catch (Throwable $e) {
        return $when;
    }
    return function_exists('bakery_localized_compact_date') ? bakery_localized_compact_date($date) : $date->format('M j');
}

/** "Tue, Fri" in the viewer's language. */
function bakery_lead_signup_days_label(array $days): string
{
    $labels = bakery_standing_day_labels();
    $out = [];
    foreach ($days as $day) {
        $out[] = $labels[(int)$day] ?? (string)$day;
    }
    return implode(', ', $out);
}

/**
 * The sign-up waiting on a manager for this customer, for the portal welcome.
 *
 * @return array<string, mixed>|null
 */
function bakery_lead_signup_waiting_for_customer(PDO $db, int $customerId): ?array
{
    if ($customerId <= 0 || !function_exists('table_exists') || !table_exists($db, 'lead_signups')) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT id, request_json, completed_at FROM lead_signups
         WHERE customer_id = ? AND completed_at IS NOT NULL AND confirmed_at IS NULL
         ORDER BY completed_at DESC, id DESC LIMIT 1'
    );
    $stmt->execute([$customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    $request = bakery_lead_signup_decode_request($db, $row['request_json'] ?? null);
    $request['signup_id'] = (int)$row['id'];
    $request['completed_at'] = (string)$row['completed_at'];
    return $request;
}
