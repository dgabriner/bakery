<?php
/**
 * Lead sign-up link (#229).
 *
 * Sales makes a link on a lead. The prospect opens it on their own phone (or
 * on the salesperson's, handed over), sees the catalog at standard prices,
 * and sets up their own customer account and 4-digit portal code.
 *
 * - The customer is made by bakery_customer_hub_create, the one insert path.
 * - The lead is linked through leads.customer_id and moves to Won, the same
 *   converted marker the manager Convert uses. Sales never creates a
 *   customer directly; the prospect does, from a link sales handed them.
 * - What the prospect asks for (days, items, delivery window, notes) waits in
 *   lead_signups.request_json. Nothing is written to standing_orders until a
 *   manager confirms, so production and routes never see an unchecked store.
 * - Only the SHA-256 digest of a link token is stored. Every tap makes a
 *   fresh link and earlier links keep working until they expire, so a link
 *   already texted is not broken by showing the QR again.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/sales_leads.php';
require_once __DIR__ . '/customer_portal.php';
require_once __DIR__ . '/customer_order_mutations.php';
require_once __DIR__ . '/lead_signup_request.php';
require_once __DIR__ . '/standing_route_analysis.php';

const BAKERY_LEAD_SIGNUP_TTL_DAYS = 14;
const BAKERY_LEAD_SIGNUP_MAX_QTY = 999;
const BAKERY_LEAD_SIGNUP_NOTES_MAX = 1000;

function bakery_lead_signup_ready(PDO $db): bool
{
    return bakery_sales_leads_ready($db)
        && function_exists('table_exists')
        && table_exists($db, 'lead_signups');
}

/** Administrators, managers, and sales may hand a prospect a link. */
function bakery_lead_signup_can_make(): bool
{
    return bakery_sales_leads_role_status() === 200;
}

/** Starting deliveries stays with managers and administrators. */
function bakery_lead_signup_can_confirm(): bool
{
    return bakery_user_has_role(['administrator', 'manager']);
}

function bakery_lead_signup_token_ok(string $token): bool
{
    return (bool)preg_match('/^[a-f0-9]{48}$/', $token);
}

/** Site-relative link. The page makes it absolute for the QR and Text. */
function bakery_lead_signup_url(string $token, string $locale = ''): string
{
    $query = ['signup' => $token];
    if (in_array($locale, ['en', 'es'], true)) {
        $query['lang'] = $locale;
    }
    return BASE_URL . 'customer_qr_login.php?' . http_build_query($query);
}

/**
 * Text for one catalog key in English or Spanish, without changing the
 * salesperson's own language.
 */
function bakery_lead_signup_text_in(string $locale, string $key, array $params = []): string
{
    $locale = $locale === 'es' ? 'es' : 'en';
    if (!function_exists('bakery_load_lang_catalog')) {
        return function_exists('bakery_t') ? bakery_t($key, $params) : $key;
    }
    $catalog = bakery_load_lang_catalog($locale);
    $text = (string)($catalog[$key] ?? '');
    if ($text === '' && $locale !== 'en') {
        $text = (string)(bakery_load_lang_catalog('en')[$key] ?? $key);
    }
    if ($text === '') {
        $text = $key;
    }
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token !== '') {
            $text = str_replace(':' . $token, (string)$value, $text);
        }
    }
    return $text;
}

/**
 * After a link is made, remind sales to check whether the prospect signed up.
 * A sooner follow-up already on the lead stays put.
 */
function bakery_lead_signup_set_check_followup(PDO $db, int $leadId): void
{
    $today = date('Y-m-d');
    $target = date('Y-m-d', strtotime($today . ' +3 days'));
    $stmt = $db->prepare('SELECT next_action_date FROM leads WHERE id = ? LIMIT 1');
    $stmt->execute([$leadId]);
    $current = substr((string)$stmt->fetchColumn(), 0, 10);
    // A past date is already overdue, so it does not count as a sooner follow-up.
    if ($current !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $current) === 1 && $current >= $today && $current < $target) {
        return;
    }
    $label = bakery_t('signup.check_followup');
    $db->prepare('UPDATE leads SET next_action = ?, next_action_date = ? WHERE id = ?')
        ->execute([$label, $target, $leadId]);
}

function bakery_lead_signup_error_text(string $code): string
{
    $key = 'signup.error.' . $code;
    $text = bakery_t($key);
    return $text === $key ? bakery_t('signup.error.save_failed') : $text;
}

/**
 * Make a sign-up link for one lead.
 *
 * @return array{ok:bool,error?:string,token?:string,url?:string,signup_id?:int,expires_days?:int}
 */
function bakery_lead_signup_create_link(PDO $db, int $leadId, int $userId, string $locale = ''): array
{
    if (!bakery_lead_signup_can_make()) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    if (!bakery_lead_signup_ready($db)) {
        return ['ok' => false, 'error' => 'schema_missing'];
    }
    $stmt = $db->prepare('SELECT id, customer_id FROM leads WHERE id = ? LIMIT 1');
    $stmt->execute([$leadId]);
    $lead = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($lead)) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    if (!empty($lead['customer_id'])) {
        return ['ok' => false, 'error' => 'already_customer'];
    }

    $live = $db->prepare(
        'SELECT COUNT(*) FROM lead_signups
         WHERE lead_id = ? AND completed_at IS NULL AND expires_at > NOW()'
    );
    $live->execute([$leadId]);
    $hadLiveLink = (int)$live->fetchColumn() > 0;

    $token = bin2hex(random_bytes(24));
    $insert = $db->prepare(
        'INSERT INTO lead_signups (lead_id, token_hash, created_by_user_id, expires_at)
         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))'
    );
    $insert->execute([
        $leadId,
        hash('sha256', $token),
        $userId > 0 ? $userId : null,
        BAKERY_LEAD_SIGNUP_TTL_DAYS,
    ]);
    $signupId = (int)$db->lastInsertId();

    // One activity line per round of links, not one per tap.
    if (!$hadLiveLink) {
        bakery_sales_leads_log($db, $leadId, $userId, bakery_t('signup.activity_link'), null, null, date('Y-m-d'));
    }
    bakery_lead_signup_set_check_followup($db, $leadId);
    $locale = in_array($locale, ['en', 'es'], true) ? $locale : '';

    return [
        'ok' => true,
        'token' => $token,
        'url' => bakery_lead_signup_url($token, $locale),
        'signup_id' => $signupId,
        'expires_days' => BAKERY_LEAD_SIGNUP_TTL_DAYS,
        'locale' => $locale,
    ];
}

/**
 * A live link and its lead, or null for an unknown, malformed, or expired
 * token. 'done' is true once the lead is a customer, so the page can say so
 * instead of offering a second account.
 *
 * @return array<string, mixed>|null
 */
function bakery_lead_signup_find(PDO $db, string $token): ?array
{
    if (!bakery_lead_signup_token_ok($token) || !bakery_lead_signup_ready($db)) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT s.id AS signup_id, s.lead_id, s.expires_at, s.opened_at, s.completed_at,
                l.customer_name, l.contact_name, l.phone, l.email, l.address,
                l.neighborhood, l.contact_channel, l.zone_id, l.customer_id
         FROM lead_signups s
         JOIN leads l ON l.id = s.lead_id
         WHERE s.token_hash = ? AND s.expires_at > NOW()
         LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    $row['done'] = !empty($row['customer_id']) || !empty($row['completed_at']);
    return $row;
}

/** First open only. The page skips this when a staff member is signed in. */
function bakery_lead_signup_mark_opened(PDO $db, int $signupId): void
{
    $db->prepare('UPDATE lead_signups SET opened_at = NOW() WHERE id = ? AND opened_at IS NULL')
        ->execute([$signupId]);
}

/**
 * The details the form starts with: what sales already typed on the lead.
 *
 * @param array<string, mixed> $link Row from bakery_lead_signup_find
 * @return array{business_name:string,contact_name:string,phone:string,email:string,address:string}
 */
function bakery_lead_signup_prefill(array $link): array
{
    $channel = (string)($link['contact_channel'] ?? '');
    $phone = trim((string)($link['phone'] ?? ''));
    if ($phone === '') {
        $phone = (string)(bakery_sales_leads_parse_phone($channel) ?? '');
    }
    $email = trim((string)($link['email'] ?? ''));
    if ($email === '') {
        $email = (string)(bakery_sales_leads_parse_email($channel) ?? '');
    }
    return [
        'business_name' => trim((string)($link['customer_name'] ?? '')),
        'contact_name' => bakery_lead_signup_contact_name($link),
        'phone' => $phone,
        'email' => $email,
        'address' => trim((string)($link['address'] ?? '')),
    ];
}

/**
 * The person's name on a lead, or '' when the contact column only repeats
 * the business name (imported leads fill it that way).
 *
 * @param array<string, mixed> $lead
 */
function bakery_lead_signup_contact_name(array $lead): string
{
    $contact = trim((string)($lead['contact_name'] ?? ''));
    $business = trim((string)($lead['customer_name'] ?? ''));
    if ($contact === '' || strcasecmp($contact, $business) === 0) {
        return '';
    }
    return $contact;
}

/**
 * Photo per product: the primary photo, else the first by sort order.
 *
 * @return array<int, string>
 */
function bakery_lead_signup_image_urls(PDO $db): array
{
    if (!table_exists($db, 'product_images')) {
        return [];
    }
    $urls = [];
    $rows = $db->query(
        'SELECT product_id, file_path FROM product_images
         ORDER BY product_id, is_primary DESC, sort_order, id'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $productId = (int)$row['product_id'];
        $path = trim((string)($row['file_path'] ?? ''));
        if ($path !== '' && !isset($urls[$productId])) {
            $urls[$productId] = BASE_URL . 'uploads/product_photos/' . ltrim($path, '/');
        }
    }
    return $urls;
}

/**
 * What a prospect sees: every product in a product line except the store
 * shelf (Retail) line, grouped by line, at the price a new account pays
 * before a manager sets a store price. A price of 0 reads "Ask us".
 * Product descriptions are not part of it: some hold kitchen notes (dough
 * weights, trays per batch) that are not for customers.
 *
 * @return list<array{id:int,name:string,description:string,products:list<array<string,mixed>>}>
 */
function bakery_lead_signup_catalog(PDO $db): array
{
    static $memo = [];
    $memoKey = spl_object_id($db);
    if (isset($memo[$memoKey])) {
        return $memo[$memoKey];
    }
    $rows = $db->query(
        "SELECT p.id, p.name, p.price, p.wholesale_price, p.weight_grams,
                pl.id AS product_line_id, pl.name AS product_line_name,
                pl.description AS product_line_description, pl.sort_order AS product_line_sort
         FROM products p
         JOIN dough_types dt ON dt.id = p.dough_type_id
         JOIN product_lines pl ON pl.id = dt.product_line_id
         WHERE pl.name <> 'Retail'
         ORDER BY pl.sort_order, pl.name, p.name"
    )->fetchAll(PDO::FETCH_ASSOC);

    $images = bakery_lead_signup_image_urls($db);
    // A brand-new account: retail tier, no store prices, no store Pan Dulce price.
    $newAccount = ['id' => 0, 'pricing_tier' => 'retail', 'default_pan_dulce_price' => null];
    $lines = [];
    foreach ($rows as $row) {
        $lineId = (int)$row['product_line_id'];
        if (!isset($lines[$lineId])) {
            $lines[$lineId] = [
                'id' => $lineId,
                'name' => (string)$row['product_line_name'],
                'description' => trim((string)($row['product_line_description'] ?? '')),
                'products' => [],
            ];
        }
        $price = (float)bakery_resolve_customer_price($db, $newAccount, $row);
        $lines[$lineId]['products'][] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'price' => $price > 0 ? round($price, 2) : 0.0,
            'unit' => bakery_portal_product_ordering_unit($row),
            'image_url' => $images[(int)$row['id']] ?? null,
        ];
    }
    $memo[$memoKey] = array_values($lines);
    return $memo[$memoKey];
}

/** @return array<int, string> product id to name, for the prospect catalog only */
function bakery_lead_signup_catalog_names(PDO $db): array
{
    $names = [];
    foreach (bakery_lead_signup_catalog($db) as $line) {
        foreach ($line['products'] as $product) {
            $names[(int)$product['id']] = (string)$product['name'];
        }
    }
    return $names;
}

/**
 * Counts per product id, keeping only products in $allowed and 1..999.
 *
 * @param array<int|string, mixed> $raw
 * @param array<int, string> $allowed
 * @return array<int, int>
 */
function bakery_lead_signup_quantities($raw, array $allowed): array
{
    $items = [];
    foreach ((array)$raw as $productId => $qty) {
        $productId = (int)$productId;
        $qtyText = trim((string)$qty);
        if ($productId <= 0 || !isset($allowed[$productId]) || $qtyText === '' || !ctype_digit($qtyText)) {
            continue;
        }
        $qty = (int)$qtyText;
        if ($qty >= 1) {
            $items[$productId] = min($qty, BAKERY_LEAD_SIGNUP_MAX_QTY);
        }
    }
    ksort($items);
    return $items;
}

/**
 * Clean what the prospect asked for.
 *
 * @param array<string, mixed> $input days[], qty[product_id], deliver_after, deliver_by, notes
 * @return array{ok:bool,error?:string,request?:array<string,mixed>}
 */
function bakery_lead_signup_request_from_input(PDO $db, array $input): array
{
    $days = bakery_lead_signup_days($input['days'] ?? []);
    $items = bakery_lead_signup_quantities($input['qty'] ?? [], bakery_lead_signup_catalog_names($db));
    // The standard Pan Dulce mix fills every mix item the prospect left blank.
    $standardMix = !empty($input['standard_mix']);
    if ($standardMix) {
        foreach (bakery_lead_signup_standard_mix($db) as $productId => $qty) {
            if (!isset($items[$productId])) {
                $items[$productId] = $qty;
            }
        }
        ksort($items);
    }
    if ($items !== [] && $days === []) {
        return ['ok' => false, 'error' => 'days_required'];
    }
    $after = bakery_lead_signup_time($input['deliver_after'] ?? '');
    $by = bakery_lead_signup_time($input['deliver_by'] ?? '');
    if ($after !== null && $by !== null && strcmp($after, $by) >= 0) {
        return ['ok' => false, 'error' => 'bad_window'];
    }
    $notes = trim((string)($input['notes'] ?? ''));
    if (function_exists('mb_substr')) {
        $notes = mb_substr($notes, 0, BAKERY_LEAD_SIGNUP_NOTES_MAX);
    } else {
        $notes = substr($notes, 0, BAKERY_LEAD_SIGNUP_NOTES_MAX);
    }
    $list = [];
    foreach ($items as $productId => $qty) {
        $list[] = ['product_id' => $productId, 'quantity' => $qty];
    }
    return [
        'ok' => true,
        'request' => [
            'days' => $days,
            'items' => $list,
            'deliver_after' => $after,
            'deliver_by' => $by,
            'notes' => $notes,
            'standard_mix' => $standardMix,
        ],
    ];
}

/**
 * The standard Pan Dulce mix: Pan Dulce Standards (pan_dulce_product_quantity_standards)
 * above 0, for products the prospect catalog offers. Product id to pieces.
 *
 * @return array<int, int>
 */
function bakery_lead_signup_standard_mix(PDO $db): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'pan_dulce_product_quantity_standards')) {
        return [];
    }
    $offered = bakery_lead_signup_catalog_names($db);
    $mix = [];
    $rows = $db->query('SELECT product_id, standard_quantity FROM pan_dulce_product_quantity_standards WHERE standard_quantity > 0')
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $id = (int)$row['product_id'];
        if (isset($offered[$id])) {
            $mix[$id] = min((int)$row['standard_quantity'], BAKERY_LEAD_SIGNUP_MAX_QTY);
        }
    }
    ksort($mix);
    return $mix;
}

function bakery_lead_signup_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

/**
 * The prospect's submit. Makes the customer, links the lead, and keeps the
 * request for the manager. It does not start a portal session: the page
 * does that, unless a staff member is signed in on this phone.
 *
 * @param array<string, mixed> $input
 * @return array{ok:bool,error?:string,customer_id?:int,customer_name?:string,code?:string}
 */
function bakery_lead_signup_complete(PDO $db, string $token, array $input): array
{
    if (!bakery_lead_signup_ready($db)) {
        return ['ok' => false, 'error' => 'schema_missing'];
    }
    if (!bakery_lead_signup_token_ok($token)) {
        return ['ok' => false, 'error' => 'link_expired'];
    }

    $name = trim((string)preg_replace('/\s+/u', ' ', (string)($input['business_name'] ?? '')));
    if ($name === '') {
        return ['ok' => false, 'error' => 'name_required'];
    }
    if (bakery_lead_signup_text_length($name) > 100) {
        return ['ok' => false, 'error' => 'name_too_long'];
    }
    $contact = trim((string)($input['contact_name'] ?? ''));
    if (bakery_lead_signup_text_length($contact) > 100) {
        return ['ok' => false, 'error' => 'contact_too_long'];
    }
    $phoneNorm = bakery_normalize_phone($input['phone'] ?? '');
    if ($phoneNorm === '') {
        return ['ok' => false, 'error' => 'phone_required'];
    }
    $email = trim((string)($input['email'] ?? ''));
    if ($email !== '' && (strlen($email) > 100 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
        return ['ok' => false, 'error' => 'email_bad'];
    }
    $address = trim((string)($input['address'] ?? ''));
    if ($address === '') {
        return ['ok' => false, 'error' => 'address_required'];
    }
    if (bakery_lead_signup_text_length($address) > 500) {
        return ['ok' => false, 'error' => 'address_too_long'];
    }
    $cleaned = bakery_lead_signup_request_from_input($db, $input);
    if (empty($cleaned['ok'])) {
        return ['ok' => false, 'error' => (string)$cleaned['error']];
    }
    $request = $cleaned['request'];
    $request['contact_name'] = $contact;
    $request['locale'] = function_exists('bakery_locale') ? bakery_locale() : 'en';

    $code = bakery_normalize_login_code($input['code'] ?? '');
    if ($code === '') {
        return ['ok' => false, 'error' => 'code_digits'];
    }
    $confirmation = bakery_normalize_login_code($input['code_confirmation'] ?? '');
    if ($confirmation === '' || !hash_equals($code, $confirmation)) {
        return ['ok' => false, 'error' => 'code_mismatch'];
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'SELECT id, lead_id, completed_at FROM lead_signups
             WHERE token_hash = ? AND expires_at > NOW()
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([hash('sha256', $token)]);
        $link = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'link_expired'];
        }
        $leadStmt = $db->prepare(
            'SELECT id, customer_id, stage, zone_id, neighborhood FROM leads WHERE id = ? FOR UPDATE'
        );
        $leadStmt->execute([(int)$link['lead_id']]);
        $lead = $leadStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lead)) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'link_expired'];
        }
        if (!empty($link['completed_at']) || !empty($lead['customer_id'])) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'already_done'];
        }
        if (bakery_sales_leads_customer_id_by_name($db, $name) > 0) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'name_taken'];
        }
        // A phone already on file never joins a new account to an old one.
        if (bakery_portal_find_by_phone($db, $phoneNorm, true) !== null) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'phone_on_file'];
        }
        if (!bakery_portal_code_available($db, $code)) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'code_taken'];
        }

        $phone = '+1' . $phoneNorm;
        $customerId = bakery_customer_hub_create($db, [
            'name' => $name,
            'email' => $email !== '' ? $email : null,
            'phone' => $phone,
            'address' => $address,
            'zone_id' => (string)(int)($lead['zone_id'] ?? 0),
            'deliver_after' => $request['deliver_after'],
            'deliver_by' => $request['deliver_by'],
            'portal_phone' => $phone,
            'portal_code' => $code,
            'portal_enabled' => 1,
            'pricing_tier' => 'retail',
            'neighborhood' => (string)($lead['neighborhood'] ?? ''),
        ]);

        $sets = ['portal_code_hash = ?', 'portal_phone_key = ?'];
        $params = [password_hash($code, PASSWORD_DEFAULT), $phoneNorm];
        $contactColumns = [
            'ordering_contact_name' => $contact !== '' ? $contact : null,
            'ordering_contact_phone' => $phone,
            'ordering_contact_email' => $email !== '' ? $email : null,
        ];
        foreach ($contactColumns as $column => $value) {
            if (column_exists($db, 'customers', $column)) {
                $sets[] = $column . ' = ?';
                $params[] = $value;
            }
        }
        $params[] = $customerId;
        $db->prepare('UPDATE customers SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);

        $stageFrom = (string)($lead['stage'] ?? '');
        $linked = $db->prepare(
            "UPDATE leads
             SET customer_id = ?, stage = 'Won', status = 'converted', last_updated = CURDATE()
             WHERE id = ? AND customer_id IS NULL"
        );
        $linked->execute([$customerId, (int)$lead['id']]);
        if ($linked->rowCount() !== 1) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'already_done'];
        }

        $db->prepare(
            'UPDATE lead_signups SET completed_at = NOW(), customer_id = ?, request_json = ? WHERE id = ?'
        )->execute([
            $customerId,
            json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            (int)$link['id'],
        ]);

        bakery_sales_leads_log(
            $db,
            (int)$lead['id'],
            0,
            bakery_t('signup.activity_signed_up', ['id' => (string)$customerId]),
            $stageFrom !== 'Won' ? ($stageFrom !== '' ? $stageFrom : null) : null,
            $stageFrom !== 'Won' ? 'Won' : null,
            date('Y-m-d')
        );
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Lead sign-up error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'save_failed'];
    }

    return ['ok' => true, 'customer_id' => $customerId, 'customer_name' => $name, 'code' => $code];
}

/** "$0.69 per piece", "$5.00 each", or "Ask us". */
function bakery_lead_signup_price_label(array $product): string
{
    $price = (float)($product['price'] ?? 0);
    if ($price <= 0) {
        return bakery_t('signup.ask_us');
    }
    $money = '$' . number_format($price, 2);
    return ($product['unit'] ?? 'each') === 'piece'
        ? bakery_t('signup.price_piece', ['price' => $money])
        : bakery_t('signup.price_each', ['price' => $money]);
}

/**
 * Where this lead's sign-up stands, for the lead page and Sales Home.
 * state is none, sent, opened, expired, signed_up, or confirmed.
 *
 * @return array<string, mixed>
 */
function bakery_lead_signup_status_for_lead(PDO $db, int $leadId): array
{
    $status = [
        'state' => 'none',
        'links' => 0,
        'last_link_at' => null,
        'opened_at' => null,
        'signup' => null,
    ];
    if ($leadId <= 0 || !function_exists('table_exists') || !table_exists($db, 'lead_signups')) {
        return $status;
    }
    $stmt = $db->prepare(
        'SELECT id, created_at, expires_at, opened_at, completed_at, customer_id, request_json,
                confirmed_at, confirmed_by_user_id, (expires_at > NOW()) AS is_live
         FROM lead_signups WHERE lead_id = ? ORDER BY id DESC'
    );
    $stmt->execute([$leadId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        return $status;
    }
    $status['links'] = count($rows);
    $status['last_link_at'] = (string)$rows[0]['created_at'];
    $anyLive = false;
    foreach ($rows as $row) {
        if (!empty($row['completed_at'])) {
            $signup = $row;
            $signup['request'] = bakery_lead_signup_decode_request($db, $row['request_json'] ?? null);
            $status['signup'] = $signup;
            $status['state'] = !empty($row['confirmed_at']) ? 'confirmed' : 'signed_up';
            return $status;
        }
        if (!empty($row['opened_at']) && ($status['opened_at'] === null || strcmp((string)$row['opened_at'], (string)$status['opened_at']) > 0)) {
            $status['opened_at'] = (string)$row['opened_at'];
        }
        if ((int)$row['is_live'] === 1) {
            $anyLive = true;
        }
    }
    if (!$anyLive) {
        $status['state'] = 'expired';
    } else {
        $status['state'] = $status['opened_at'] !== null ? 'opened' : 'sent';
    }
    return $status;
}

/**
 * Sign-ups that finished and wait for a manager, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function bakery_lead_signup_waiting(PDO $db): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'lead_signups')) {
        return [];
    }
    // An archived store is closed: its sign-up no longer waits for a confirm.
    $notArchived = (function_exists('column_exists') && column_exists($db, 'customers', 'archived_at'))
        ? ' AND (c.id IS NULL OR c.archived_at IS NULL)'
        : '';
    return $db->query(
        'SELECT s.id, s.lead_id, s.customer_id, s.completed_at, l.external_id,
                COALESCE(c.name, l.customer_name) AS name
         FROM lead_signups s
         JOIN leads l ON l.id = s.lead_id
         LEFT JOIN customers c ON c.id = s.customer_id
         WHERE s.completed_at IS NOT NULL AND s.confirmed_at IS NULL' . $notArchived . '
         ORDER BY s.completed_at, s.id'
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Manager OK. Sets the zone and, when given, the store's Pan Dulce piece
 * price; writes the standing order (every chosen day gets every item at its
 * count); and closes the sign-up. A count of 0 leaves that item out.
 *
 * @param array<string, mixed> $input zone_id, pan_dulce_price, days[], qty[product_id]
 * @return array{ok:bool,error?:string,customer_id?:int,lines?:int}
 */
function bakery_lead_signup_confirm(PDO $db, int $signupId, int $userId, array $input): array
{
    if (!bakery_lead_signup_can_confirm()) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    if (!bakery_lead_signup_ready($db)) {
        return ['ok' => false, 'error' => 'schema_missing'];
    }
    $zoneRaw = trim((string)($input['zone_id'] ?? ''));
    $zoneId = ctype_digit($zoneRaw) ? (int)$zoneRaw : 0;
    $zoneName = null;
    if ($zoneId > 0) {
        $zoneStmt = $db->prepare('SELECT name FROM zones WHERE id = ? LIMIT 1');
        $zoneStmt->execute([$zoneId]);
        $found = $zoneStmt->fetchColumn();
        $zoneName = $found === false ? null : (string)$found;
    }
    if ($zoneName === null) {
        return ['ok' => false, 'error' => 'zone_required'];
    }
    $priceRaw = trim((string)($input['pan_dulce_price'] ?? ''));
    $price = null;
    if ($priceRaw !== '') {
        if (!is_numeric($priceRaw) || (float)$priceRaw <= 0 || (float)$priceRaw > 99.99) {
            return ['ok' => false, 'error' => 'bad_price'];
        }
        $price = round((float)$priceRaw, 2);
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'SELECT s.id, s.lead_id, s.customer_id, s.request_json, s.completed_at, s.confirmed_at,
                    c.is_active
             FROM lead_signups s
             LEFT JOIN customers c ON c.id = s.customer_id
             WHERE s.id = ? FOR UPDATE'
        );
        $stmt->execute([$signupId]);
        $signup = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($signup) || empty($signup['completed_at'])) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'not_found'];
        }
        if (!empty($signup['confirmed_at'])) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'already_confirmed'];
        }
        $customerId = (int)($signup['customer_id'] ?? 0);
        if ($customerId <= 0 || (int)($signup['is_active'] ?? 0) !== 1) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'customer_inactive'];
        }

        $request = bakery_lead_signup_decode_request($db, $signup['request_json'] ?? null);
        $allowed = [];
        foreach ($request['items'] as $item) {
            $allowed[(int)$item['product_id']] = (string)$item['name'];
        }
        $days = bakery_lead_signup_days($input['days'] ?? []);
        $items = bakery_lead_signup_quantities($input['qty'] ?? [], $allowed);
        if ($items !== [] && $days === []) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'days_required'];
        }

        $db->prepare('UPDATE customers SET zone_id = ?, zone = ? WHERE id = ?')
            ->execute([$zoneId, $zoneName, $customerId]);
        if ($price !== null) {
            $db->prepare('UPDATE customers SET default_pan_dulce_price = ? WHERE id = ?')
                ->execute([$price, $customerId]);
        }
        $lines = 0;
        foreach ($days as $day) {
            foreach ($items as $productId => $qty) {
                bakery_standing_order_upsert($db, $customerId, (int)$productId, (int)$day, (int)$qty);
                $lines++;
            }
        }
        // Each delivery day may get its driver now, through the same writer
        // as Standing Routes, so the store is on a route from the next build.
        $routes = 0;
        $activeDrivers = bakery_lead_signup_driver_names($db);
        foreach ($days as $day) {
            $driverId = (int)(($input['driver'] ?? [])[$day] ?? 0);
            if ($driverId > 0 && isset($activeDrivers[$driverId])) {
                bakery_standing_route_save($db, $customerId, $driverId, (int)$day);
                $routes++;
            }
        }
        $closed = $db->prepare(
            'UPDATE lead_signups SET confirmed_at = NOW(), confirmed_by_user_id = ?
             WHERE id = ? AND confirmed_at IS NULL'
        );
        $closed->execute([$userId > 0 ? $userId : null, $signupId]);
        if ($closed->rowCount() !== 1) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'already_confirmed'];
        }
        bakery_sales_leads_log(
            $db,
            (int)$signup['lead_id'],
            $userId,
            $routes > 0
                ? bakery_t('signup.activity_confirmed_routes', ['count' => (string)$lines, 'routes' => (string)$routes])
                : bakery_t('signup.activity_confirmed', ['count' => (string)$lines]),
            null,
            null,
            date('Y-m-d')
        );
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Lead sign-up confirm error: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'save_failed'];
    }
    if (function_exists('bakery_customer_product_prices_forget')) {
        bakery_customer_product_prices_forget();
    }
    return ['ok' => true, 'customer_id' => $customerId, 'lines' => $lines, 'routes' => $routes];
}

/** @return array<int, string> active (not archived) drivers, id to name */
function bakery_lead_signup_driver_names(PDO $db): array
{
    $names = [];
    foreach (bakery_get_drivers($db) as $driver) {
        $names[(int)$driver['id']] = (string)$driver['name'];
    }
    return $names;
}

/**
 * Driver to suggest per zone and weekday, from the same zone rules Standing
 * Routes uses when a store has no delivery history yet. Unknown means no
 * suggestion (the manager picks).
 *
 * @param list<array{id:int,name:string}> $zones
 * @return array<int, array<int, int>> zone id to (day to driver id)
 */
function bakery_lead_signup_route_suggestions(PDO $db, array $zones): array
{
    $byName = [];
    foreach (bakery_lead_signup_driver_names($db) as $id => $name) {
        $byName[strtolower($name)] = $id;
    }
    $out = [];
    foreach ($zones as $zone) {
        $key = bakery_standing_zone_key((string)($zone['name'] ?? ''));
        for ($day = 1; $day <= 7; $day++) {
            if (bakery_standing_zone_is_fuzzy($day, $key)) {
                continue;
            }
            $name = bakery_standing_zone_fallback_name($day, $key);
            if ($name !== null && isset($byName[$name])) {
                $out[(int)$zone['id']][$day] = $byName[$name];
            }
        }
    }
    return $out;
}
