<?php
/**
 * Manager lead clean-up. Nothing links, merges, or writes a zone until a
 * manager taps the action. Sales never sees this.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_sales_data_can_clean(): bool
{
    return function_exists('bakery_user_has_role')
        && bakery_user_has_role(['administrator', 'manager']);
}

function bakery_sales_data_phone_tail(?string $raw): string
{
    $digits = preg_replace('/\D/', '', (string)$raw) ?? '';
    if (strlen($digits) < 10) {
        return '';
    }
    return substr($digits, -10);
}

/**
 * @param array<string, mixed> $lead
 * @return list<string>
 */
function bakery_sales_data_lead_phones(array $lead): array
{
    $tails = [];
    foreach ([(string)($lead['phone'] ?? ''), (string)($lead['contact_channel'] ?? '')] as $raw) {
        $tail = bakery_sales_data_phone_tail($raw);
        if ($tail !== '') {
            $tails[$tail] = true;
        }
    }
    return array_map('strval', array_keys($tails));
}

/**
 * Best customer match for one lead. Phone beats name beats address.
 * Archived and inactive customers are included.
 *
 * @param array<string, mixed> $lead
 * @param list<array<string, mixed>> $customers
 * @return array{customer_id:int,name:string,reason:string,archived:bool}|null
 */
function bakery_sales_data_match_customer(array $lead, array $customers): ?array
{
    $leadName = bakery_sales_leads_normalize_match_text((string)($lead['customer_name'] ?? ''));
    $leadAddress = bakery_sales_leads_normalize_match_text((string)($lead['address'] ?? ''));
    $leadPhones = bakery_sales_data_lead_phones($lead);
    $best = null;
    $bestRank = 99;
    foreach ($customers as $customer) {
        $rank = 99;
        $reason = '';
        $customerPhones = [];
        $tail = bakery_sales_data_phone_tail((string)($customer['phone'] ?? ''));
        if ($tail !== '') {
            $customerPhones[] = $tail;
        }
        foreach ($leadPhones as $leadPhone) {
            if (in_array($leadPhone, $customerPhones, true)) {
                $rank = 1;
                $reason = 'phone';
                break;
            }
        }
        if ($rank > 2 && $leadName !== '') {
            $customerName = bakery_sales_leads_normalize_match_text((string)($customer['name'] ?? ''));
            if ($customerName !== '' && $customerName === $leadName) {
                $rank = 2;
                $reason = 'name';
            }
        }
        if ($rank > 3 && $leadAddress !== '') {
            $customerAddress = bakery_sales_leads_normalize_match_text((string)($customer['address'] ?? ''));
            if ($customerAddress !== '' && $customerAddress === $leadAddress) {
                $rank = 3;
                $reason = 'address';
            }
        }
        if ($rank >= 99) {
            continue;
        }
        $customerId = (int)($customer['id'] ?? 0);
        if ($best !== null && ($rank > $bestRank || ($rank === $bestRank && $customerId >= (int)$best['customer_id']))) {
            continue;
        }
        $bestRank = $rank;
        $best = [
            'customer_id' => $customerId,
            'name' => (string)($customer['name'] ?? ''),
            'reason' => $reason,
            'archived' => !empty($customer['archived_at']) || (isset($customer['is_active']) && (int)$customer['is_active'] === 0),
        ];
    }
    return $best;
}

/**
 * @return list<array<string, mixed>>
 */
function bakery_sales_data_customers(PDO $db): array
{
    $archived = function_exists('column_exists') && column_exists($db, 'customers', 'archived_at');
    $sql = 'SELECT id, name, phone, address, is_active' . ($archived ? ', archived_at' : '') . ' FROM customers';
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * @return array<int, array{customer_id:int,name:string,reason:string,archived:bool}>
 */
function bakery_sales_data_customer_matches(PDO $db): array
{
    $customers = bakery_sales_data_customers($db);
    $leads = $db->query(
        'SELECT id, customer_name, address, phone, contact_channel, customer_id, stage FROM leads'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $matches = [];
    foreach ($leads as $lead) {
        if (!empty($lead['customer_id'])) {
            continue;
        }
        if ((string)($lead['stage'] ?? '') === 'Lost') {
            continue;
        }
        $match = bakery_sales_data_match_customer($lead, $customers);
        if ($match !== null) {
            $matches[(int)$lead['id']] = $match;
        }
    }
    return $matches;
}

/**
 * @param array<int, string> $lastTouches
 * @return array{no_phone:int,no_address:int,no_zone:int,never_contacted:int}
 */
function bakery_sales_data_counts(PDO $db, array $lastTouches): array
{
    $counts = ['no_phone' => 0, 'no_address' => 0, 'no_zone' => 0, 'never_contacted' => 0];
    $rows = $db->query(
        "SELECT id, phone, contact_channel, address, zone_id, stage FROM leads
         WHERE stage IS NULL OR stage <> 'Lost'"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $row) {
        if (bakery_sales_data_lead_phones($row) === []) {
            $counts['no_phone']++;
        }
        if (trim((string)($row['address'] ?? '')) === '') {
            $counts['no_address']++;
        }
        if ($row['zone_id'] === null || $row['zone_id'] === '') {
            $counts['no_zone']++;
        }
        if (!isset($lastTouches[(int)$row['id']])) {
            $counts['never_contacted']++;
        }
    }
    return $counts;
}

/**
 * @param list<array{id:int,name:string}> $zones
 * @return list<array{lead_id:int,external_id:string,name:string,zone_id:int,zone_name:string,from:string}>
 */
function bakery_sales_data_zone_suggestions(PDO $db, array $zones): array
{
    $rows = $db->query(
        "SELECT id, external_id, customer_name, route_fit, neighborhood, address
         FROM leads
         WHERE zone_id IS NULL AND (stage IS NULL OR stage <> 'Lost')
         ORDER BY customer_name ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $suggestions = [];
    foreach ($rows as $row) {
        $from = '';
        $zoneId = null;
        foreach (['route_fit', 'neighborhood', 'address'] as $field) {
            $text = trim((string)($row[$field] ?? ''));
            if ($text === '') {
                continue;
            }
            $zoneId = bakery_sales_leads_match_zone_id($zones, $text);
            if ($zoneId !== null) {
                $from = $text;
                break;
            }
        }
        if ($zoneId === null) {
            continue;
        }
        $zoneName = '';
        foreach ($zones as $zone) {
            if ((int)$zone['id'] === $zoneId) {
                $zoneName = (string)$zone['name'];
                break;
            }
        }
        $suggestions[] = [
            'lead_id' => (int)$row['id'],
            'external_id' => trim((string)($row['external_id'] ?? '')),
            'name' => (string)($row['customer_name'] ?? ''),
            'zone_id' => $zoneId,
            'zone_name' => $zoneName,
            'from' => $from,
        ];
    }
    return $suggestions;
}

/**
 * @return array{ok:bool,error?:string}
 */
function bakery_sales_data_link_customer(PDO $db, int $leadId, int $customerId, int $userId): array
{
    if (!bakery_sales_data_can_clean()) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    if ($leadId <= 0 || $customerId <= 0) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $leadStmt = $db->prepare('SELECT * FROM leads WHERE id = ?');
    $leadStmt->execute([$leadId]);
    $lead = $leadStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($lead)) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    if (!empty($lead['customer_id'])) {
        return ['ok' => false, 'error' => 'already_converted'];
    }
    $match = bakery_sales_data_match_customer($lead, bakery_sales_data_customers($db));
    if ($match === null || (int)$match['customer_id'] !== $customerId) {
        return ['ok' => false, 'error' => 'link_mismatch'];
    }
    $db->beginTransaction();
    try {
        $updated = $db->prepare('UPDATE leads SET customer_id = ? WHERE id = ? AND customer_id IS NULL');
        $updated->execute([$customerId, $leadId]);
        if ($updated->rowCount() !== 1) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'already_converted'];
        }
        $note = function_exists('bakery_t')
            ? bakery_t('sales_cleanup.activity_linked', ['id' => (string)$customerId, 'name' => (string)$match['name']])
            : ('Linked to customer #' . $customerId);
        bakery_sales_leads_log($db, $leadId, $userId, $note, null, null, date('Y-m-d'));
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'error' => 'save_failed'];
    }
    return ['ok' => true];
}

/**
 * @return array{ok:bool,error?:string}
 */
function bakery_sales_data_mark_lost(PDO $db, int $leadId, string $reason, int $userId): array
{
    if (!bakery_sales_data_can_clean()) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    if (!in_array($reason, ['already_customer', 'duplicate'], true)) {
        return ['ok' => false, 'error' => 'save_failed'];
    }
    $stmt = $db->prepare('SELECT id, stage FROM leads WHERE id = ?');
    $stmt->execute([$leadId]);
    $lead = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($lead)) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    if ((string)($lead['stage'] ?? '') === 'Lost') {
        return ['ok' => false, 'error' => 'save_failed'];
    }
    $from = (string)($lead['stage'] ?? '');
    $noteKey = $reason === 'duplicate' ? 'sales_cleanup.activity_lost_duplicate' : 'sales_cleanup.activity_lost_customer';
    $note = function_exists('bakery_t') ? bakery_t($noteKey) : $reason;
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE leads SET stage = 'Lost', status = 'closed' WHERE id = ?")->execute([$leadId]);
        bakery_sales_leads_log($db, $leadId, $userId, $note, $from !== '' ? $from : null, 'Lost', date('Y-m-d'));
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'error' => 'save_failed'];
    }
    return ['ok' => true];
}

/**
 * Write suggested zones. Each change is logged. Nothing else is updated.
 *
 * @param list<array{id:int,name:string}> $zones
 * @return array{ok:bool,error?:string,applied:int}
 */
function bakery_sales_data_apply_zones(PDO $db, array $zones, int $userId): array
{
    if (!bakery_sales_data_can_clean()) {
        return ['ok' => false, 'error' => 'forbidden', 'applied' => 0];
    }
    $suggestions = bakery_sales_data_zone_suggestions($db, $zones);
    $applied = 0;
    $db->beginTransaction();
    try {
        $update = $db->prepare('UPDATE leads SET zone_id = ? WHERE id = ? AND zone_id IS NULL');
        foreach ($suggestions as $suggestion) {
            $update->execute([(int)$suggestion['zone_id'], (int)$suggestion['lead_id']]);
            if ($update->rowCount() !== 1) {
                continue;
            }
            $note = function_exists('bakery_t')
                ? bakery_t('sales_cleanup.activity_zone', ['zone' => (string)$suggestion['zone_name']])
                : ('Zone set to ' . (string)$suggestion['zone_name']);
            bakery_sales_leads_log($db, (int)$suggestion['lead_id'], $userId, $note, null, null, date('Y-m-d'));
            $applied++;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'error' => 'save_failed', 'applied' => 0];
    }
    return ['ok' => true, 'applied' => $applied];
}

/**
 * @param array<string, mixed> $lead
 */
function bakery_sales_data_missing(array $lead, string $missing, array $lastTouches): bool
{
    if ($missing === 'phone') {
        return bakery_sales_data_lead_phones($lead) === [];
    }
    if ($missing === 'address') {
        return trim((string)($lead['address'] ?? '')) === '';
    }
    if ($missing === 'zone') {
        return $lead['zone_id'] === null || $lead['zone_id'] === '';
    }
    if ($missing === 'never') {
        return !isset($lastTouches[(int)($lead['id'] ?? 0)]);
    }
    return true;
}
