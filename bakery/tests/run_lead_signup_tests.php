<?php
/**
 * Lead sign-up link (#229).
 *
 * Sales makes a link on a lead, the prospect sees the catalog and sets up
 * their own account, and a manager confirms deliveries. bakerysf_test only.
 *
 * Usage: php tests/run_lead_signup_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/tests/isolate_test_db.php';
$db = require $root . '/tests/harness.php';
require_once $root . '/includes/sales_leads.php';
require_once $root . '/includes/hosted_migration_runtime.php';

$dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
assert_eq('bakerysf_test', $dbName, 'tests use bakerysf_test');

if (!table_exists($db, 'lead_signups') || !bakery_sales_leads_ready($db)) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/scripts/run_migrations.php');
    passthru($cmd, $migrateCode);
    assert_eq(0, $migrateCode, 'migrations apply on bakerysf_test');
    bakery_forget_table_exists('lead_signups');
    bakery_forget_table_exists('lead_activity');
    foreach (['external_id', 'stage', 'sample_daily_order_id', 'zone_id', 'last_updated'] as $column) {
        bakery_forget_column_exists('leads', $column);
    }
}

require_once $root . '/includes/lead_signup_card.php';
require_once $root . '/includes/staff_alerts.php';

function signup_session(string $role, int $userId): void
{
    $_SESSION = [];
    $_SESSION['user_id'] = $userId;
    $_SESSION['user_email'] = 'signup-test@example.test';
    $_SESSION['user_display_name'] = 'Signup Test';
    $_SESSION['user_role_slug'] = $role;
    $_SESSION['locale'] = 'en';
    bakery_locale(true);
}

function signup_guest(): void
{
    $_SESSION = ['locale' => 'en'];
    bakery_locale(true);
}

function signup_user(PDO $db, string $roleSlug): int
{
    $role = $db->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
    $role->execute([$roleSlug]);
    $roleId = (int)$role->fetchColumn();
    $stmt = $db->prepare(
        'INSERT INTO users (email, password_hash, display_name, role_id, is_active) VALUES (?, ?, ?, ?, 1)'
    );
    $stmt->execute([
        'signup-test-' . $roleSlug . '-' . bin2hex(random_bytes(3)) . '@example.test',
        password_hash('x', PASSWORD_DEFAULT),
        'Signup Test ' . $roleSlug,
        $roleId,
    ]);
    return (int)$db->lastInsertId();
}

function signup_lead(PDO $db, string $name, ?int $zoneId, string $phone = ''): int
{
    $stmt = $db->prepare(
        "INSERT INTO leads (customer_name, contact_name, phone, email, address, notes, status, stage, zone_id, neighborhood)
         VALUES (?, 'Rosa Test', ?, 'signup-lead@example.test', '1 Test Way, Testville', 'met at the market', 'contacted', 'Contacted', ?, 'Mission')"
    );
    $stmt->execute([$name, $phone, $zoneId]);
    return (int)$db->lastInsertId();
}

function signup_free_phone(PDO $db): string
{
    for ($i = 0; $i < 200; $i++) {
        $candidate = '415555' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        if (bakery_portal_find_by_phone($db, $candidate) === null) {
            return $candidate;
        }
    }
    throw new RuntimeException('No free test phone number.');
}

function signup_free_code(PDO $db): string
{
    for ($candidate = 7300; $candidate <= 7999; $candidate++) {
        $stmt = $db->prepare('SELECT COUNT(*) FROM customers WHERE portal_code = ?');
        $stmt->execute([(string)$candidate]);
        if ((int)$stmt->fetchColumn() === 0) {
            return (string)$candidate;
        }
    }
    throw new RuntimeException('No free test code.');
}

function signup_count(PDO $db, string $sql, array $params = []): int
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function signup_cleanup(PDO $db, array $userIds, array $created): void
{
    $customerIds = $db->query("SELECT id FROM customers WHERE name LIKE 'SignupTest %'")->fetchAll(PDO::FETCH_COLUMN);
    if ($customerIds !== []) {
        $in = implode(',', array_map('intval', $customerIds));
        $db->exec("DELETE FROM standing_orders WHERE customer_id IN ({$in})");
        $db->exec("UPDATE leads SET customer_id = NULL WHERE customer_id IN ({$in})");
        $db->exec("DELETE FROM lead_signups WHERE customer_id IN ({$in})");
        $db->exec("DELETE FROM customers WHERE id IN ({$in})");
    }
    $signupLeadIds = $db->query("SELECT id FROM leads WHERE customer_name LIKE 'SignupTest %'")->fetchAll(PDO::FETCH_COLUMN);
    if ($signupLeadIds !== []) {
        $in = implode(',', array_map('intval', $signupLeadIds));
        $db->exec("DELETE FROM lead_activity WHERE lead_id IN ({$in})");
        $db->exec("DELETE FROM lead_signups WHERE lead_id IN ({$in})");
    }
    $db->exec("DELETE FROM leads WHERE customer_name LIKE 'SignupTest %'");
    if (!empty($created['product_ids'])) {
        $in = implode(',', array_map('intval', $created['product_ids']));
        $db->exec("DELETE FROM product_images WHERE product_id IN ({$in})");
        $db->exec("DELETE FROM products WHERE id IN ({$in})");
    }
    if (!empty($created['dough_type_id'])) {
        $db->prepare('DELETE FROM dough_types WHERE id = ?')->execute([(int)$created['dough_type_id']]);
    }
    if (!empty($created['line_id'])) {
        $db->prepare('DELETE FROM product_lines WHERE id = ?')->execute([(int)$created['line_id']]);
    }
    if (!empty($created['zone_id'])) {
        $db->prepare('DELETE FROM zones WHERE id = ?')->execute([(int)$created['zone_id']]);
    }
    if ($userIds !== []) {
        $in = implode(',', array_map('intval', $userIds));
        $db->exec("UPDATE lead_activity SET user_id = NULL WHERE user_id IN ({$in})");
        $db->exec("DELETE FROM users WHERE id IN ({$in})");
    }
}

$userIds = [];
$created = [];
signup_cleanup($db, [], []);

try {
    echo "\n=== Schema ===\n";
    assert_true(table_exists($db, 'lead_signups'), 'lead_signups table exists');
    $sql = (string)file_get_contents($root . '/database/schema/129_lead_signups.sql');
    [$safe, $why] = bakery_hosted_migration_sql_safe($sql);
    assert_true($safe, 'migration 129 passes the hosted additive policy (' . $why . ')');
    assert_true(stripos($sql, 'IF NOT EXISTS') !== false && stripos($sql, 'ADD COLUMN IF') === false, 'migration uses syntax MySQL accepts');
    assert_true(in_array('129_lead_signups', include $root . '/includes/schema_git_ids.php', true), 'migration 129 is in the shipped id list');

    $salesId = signup_user($db, 'sales');
    $managerId = signup_user($db, 'manager');
    $driverId = signup_user($db, 'driver');
    $userIds = [$salesId, $managerId, $driverId];

    $db->prepare("INSERT INTO zones (name, description, color) VALUES ('SignupTest Zone', 'test', '#123456')")->execute();
    $zoneId = (int)$db->lastInsertId();
    $created['zone_id'] = $zoneId;

    // A shelf item and a no-line item: neither belongs in a prospect catalog.
    $retailLine = $db->query("SELECT id FROM product_lines WHERE name = 'Retail' LIMIT 1")->fetchColumn();
    if ($retailLine === false) {
        $db->exec("INSERT INTO product_lines (name, description, sort_order) VALUES ('Retail', 'test shelf', 900)");
        $retailLine = (int)$db->lastInsertId();
        $created['line_id'] = $retailLine;
    }
    $db->prepare('INSERT INTO dough_types (name, description, product_line_id) VALUES (?, ?, ?)')
        ->execute(['SignupTest Shelf Dough', 'test', (int)$retailLine]);
    $created['dough_type_id'] = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO products (name, dough_type_id, price) VALUES (?, ?, 3.75)')
        ->execute(['SignupTest Shelf Cake', $created['dough_type_id']]);
    $shelfId = (int)$db->lastInsertId();
    $db->exec("INSERT INTO products (name, dough_type_id, price) VALUES ('SignupTest Store Credit', NULL, 0)");
    $creditId = (int)$db->lastInsertId();
    $created['product_ids'] = [$shelfId, $creditId];

    echo "\n=== Catalog ===\n";
    signup_guest();
    $catalog = bakery_lead_signup_catalog($db);
    $catalogIds = [];
    $panDulce = null;
    $priced = null;
    foreach ($catalog as $line) {
        assert_true($line['name'] !== 'Retail', 'catalog leaves out the Retail shelf line: ' . $line['name']);
        foreach ($line['products'] as $product) {
            $catalogIds[(int)$product['id']] = $product;
            if ($line['name'] === 'Pan Dulce' && $panDulce === null) {
                $panDulce = $product;
            }
            if ($priced === null && (float)$product['price'] > 0) {
                $priced = $product;
            }
        }
    }
    assert_true(count($catalogIds) > 0, 'catalog has products');
    assert_true(!isset($catalogIds[$shelfId]), 'a Retail shelf product is not offered');
    assert_true(!isset($catalogIds[$creditId]), 'a product with no line (store credit) is not offered');
    if ($panDulce !== null) {
        assert_eq('piece', (string)$panDulce['unit'], 'Pan Dulce is priced per piece');
        $stmt = $db->prepare('SELECT price FROM products WHERE id = ?');
        $stmt->execute([(int)$panDulce['id']]);
        assert_eq(round((float)$stmt->fetchColumn(), 2), (float)$panDulce['price'], 'Pan Dulce shows the standard catalog price');
    }
    assert_true($priced !== null, 'at least one product has a price');
    $productIds = array_keys($catalogIds);
    $firstProduct = (int)$productIds[0];
    $secondProduct = (int)($productIds[1] ?? $productIds[0]);
    assert_eq('Ask us', bakery_lead_signup_price_label(['price' => 0, 'unit' => 'each']), 'a $0 product reads Ask us');
    assert_eq('$0.69 per piece', bakery_lead_signup_price_label(['price' => 0.69, 'unit' => 'piece']), 'piece price label');
    assert_eq('$5.00 each', bakery_lead_signup_price_label(['price' => 5, 'unit' => 'each']), 'each price label');

    echo "\n=== Request cleaning ===\n";
    $cleaned = bakery_lead_signup_request_from_input($db, [
        'days' => ['2', '5', '9', '0', '5'],
        'qty' => [$firstProduct => '24', $secondProduct => '0', $shelfId => '10', $creditId => '3', 999999 => '4'],
        'deliver_after' => '06:00',
        'deliver_by' => '09:30',
        'notes' => '  back door  ',
    ]);
    assert_true(!empty($cleaned['ok']), 'a good request cleans');
    assert_eq([2, 5], $cleaned['request']['days'], 'days keep 1 to 7, sorted, once each');
    $requested = [];
    foreach ($cleaned['request']['items'] as $item) {
        $requested[(int)$item['product_id']] = (int)$item['quantity'];
    }
    assert_eq([$firstProduct => 24], $requested, 'only catalog products with a count above 0 stay');
    assert_eq('back door', $cleaned['request']['notes'], 'notes are trimmed');
    $big = bakery_lead_signup_request_from_input($db, ['days' => ['1'], 'qty' => [$firstProduct => '50000']]);
    assert_eq(999, (int)$big['request']['items'][0]['quantity'], 'a huge count is capped at 999');
    $noDays = bakery_lead_signup_request_from_input($db, ['qty' => [$firstProduct => '3']]);
    assert_eq('days_required', (string)($noDays['error'] ?? ''), 'items without a day are refused');
    $badWindow = bakery_lead_signup_request_from_input($db, ['deliver_after' => '10:00', 'deliver_by' => '09:00']);
    assert_eq('bad_window', (string)($badWindow['error'] ?? ''), 'a backwards delivery window is refused');
    $mixProduct = $firstProduct;
    $oldStandard = $db->prepare('SELECT standard_quantity FROM pan_dulce_product_quantity_standards WHERE product_id = ?');
    $oldStandard->execute([$mixProduct]);
    $oldStandardQty = $oldStandard->fetchColumn();
    $db->prepare('INSERT INTO pan_dulce_product_quantity_standards (product_id, standard_quantity) VALUES (?, 7) ON DUPLICATE KEY UPDATE standard_quantity = 7')->execute([$mixProduct]);
    $mix = bakery_lead_signup_standard_mix($db);
    assert_eq(7, (int)($mix[$mixProduct] ?? 0), 'the standard mix reads Pan Dulce Standards');
    $withMix = bakery_lead_signup_request_from_input($db, ['days' => ['2'], 'standard_mix' => '1']);
    $mixItems = array_column($withMix['request']['items'], 'quantity', 'product_id');
    assert_eq(7, (int)($mixItems[$mixProduct] ?? 0), 'choosing the standard mix fills its counts');
    assert_true(!empty($withMix['request']['standard_mix']), 'the request remembers the standard mix');
    $mixKept = bakery_lead_signup_request_from_input($db, ['days' => ['2'], 'standard_mix' => '1', 'qty' => [$mixProduct => '40']]);
    assert_eq(40, (int)(array_column($mixKept['request']['items'], 'quantity', 'product_id')[$mixProduct] ?? 0), 'a count the prospect typed beats the mix');
    if ($oldStandardQty === false) {
        $db->prepare('DELETE FROM pan_dulce_product_quantity_standards WHERE product_id = ?')->execute([$mixProduct]);
    } else {
        $db->prepare('UPDATE pan_dulce_product_quantity_standards SET standard_quantity = ? WHERE product_id = ?')->execute([(int)$oldStandardQty, $mixProduct]);
    }
    $nothing = bakery_lead_signup_request_from_input($db, []);
    assert_true(!empty($nothing['ok']) && $nothing['request']['items'] === [], 'an empty request is allowed');

    echo "\n=== Who can make a link ===\n";
    $leadId = signup_lead($db, 'SignupTest Panaderia Uno', $zoneId);
    signup_guest();
    assert_eq('forbidden', (string)(bakery_lead_signup_create_link($db, $leadId, 0)['error'] ?? ''), 'a guest cannot make a link');
    signup_session('driver', $driverId);
    assert_eq('forbidden', (string)(bakery_lead_signup_create_link($db, $leadId, $driverId)['error'] ?? ''), 'a driver cannot make a link');
    signup_session('sales', $salesId);
    assert_true(!bakery_sales_leads_sales_write_blocked($db, ['action' => 'signup_link'], ''), 'sales may post signup_link on leads.php');
    assert_true(bakery_sales_leads_sales_write_blocked($db, ['action' => 'signup_confirm'], ''), 'sales may not post signup_confirm');
    assert_true(bakery_sales_leads_sales_write_blocked($db, ['action' => 'convert_create'], ''), 'sales still may not convert');
    assert_eq('not_found', (string)(bakery_lead_signup_create_link($db, 99999999, $salesId)['error'] ?? ''), 'an unknown lead has no link');

    echo "\n=== Link ===\n";
    $made = bakery_lead_signup_create_link($db, $leadId, $salesId);
    assert_true(!empty($made['ok']), 'sales makes a link');
    $token = (string)($made['token'] ?? '');
    assert_true((bool)preg_match('/^[a-f0-9]{48}$/', $token), 'the link token is 48 random hex characters');
    assert_true(strpos((string)$made['url'], 'customer_qr_login.php?signup=' . $token) !== false, 'the link opens the customer QR page in sign-up mode');
    $followLead = signup_lead($db, 'SignupTest Follow Later', $zoneId);
    $db->prepare('UPDATE leads SET next_action_date = ? WHERE id = ?')->execute([date('Y-m-d', strtotime('+10 days')), $followLead]);
    $followMade = bakery_lead_signup_create_link($db, $followLead, $salesId, 'es');
    assert_true(!empty($followMade['ok']), 'sales makes a link on a lead with a later follow-up');
    assert_true(strpos((string)$followMade['url'], 'lang=es') !== false, 'a Spanish link carries lang=es');
    $followDate = substr((string)$db->query('SELECT next_action_date FROM leads WHERE id = ' . $followLead)->fetchColumn(), 0, 10);
    assert_eq(date('Y-m-d', strtotime('+3 days')), $followDate, 'making a sign-up link sets a follow-up 3 days out');
    $soonLead = signup_lead($db, 'SignupTest Follow Soon', $zoneId);
    $soonDate = date('Y-m-d', strtotime('+1 day'));
    $db->prepare('UPDATE leads SET next_action = ?, next_action_date = ? WHERE id = ?')->execute(['Call', $soonDate, $soonLead]);
    $soonMade = bakery_lead_signup_create_link($db, $soonLead, $salesId, 'en');
    assert_true(!empty($soonMade['ok']), 'sales makes a link when a sooner follow-up exists');
    assert_eq($soonDate, substr((string)$db->query('SELECT next_action_date FROM leads WHERE id = ' . $soonLead)->fetchColumn(), 0, 10), 'a sooner follow-up stays put');
    assert_eq('Call', (string)$db->query('SELECT next_action FROM leads WHERE id = ' . $soonLead)->fetchColumn(), 'a sooner follow-up keeps its next action');
    $overdueLead = signup_lead($db, 'SignupTest Follow Overdue', $zoneId);
    $db->prepare('UPDATE leads SET next_action = ?, next_action_date = ? WHERE id = ?')->execute(['Visit', date('Y-m-d', strtotime('-2 days')), $overdueLead]);
    $overdueMade = bakery_lead_signup_create_link($db, $overdueLead, $salesId, 'en');
    assert_true(!empty($overdueMade['ok']), 'sales makes a link on a lead whose follow-up is already overdue');
    assert_eq(date('Y-m-d', strtotime('+3 days')), substr((string)$db->query('SELECT next_action_date FROM leads WHERE id = ' . $overdueLead)->fetchColumn(), 0, 10), 'an overdue follow-up is replaced by the 3-day sign-up check');
    assert_eq('Check sign-up', (string)$db->query('SELECT next_action FROM leads WHERE id = ' . $overdueLead)->fetchColumn(), 'the overdue follow-up label is Check sign-up, not the raw key');
    $stored = $db->prepare('SELECT token_hash, created_by_user_id, expires_at > NOW() + INTERVAL 13 DAY AS lasts FROM lead_signups WHERE id = ?');
    $stored->execute([(int)$made['signup_id']]);
    $storedRow = $stored->fetch(PDO::FETCH_ASSOC);
    assert_eq(hash('sha256', $token), (string)$storedRow['token_hash'], 'only the token digest is stored');
    assert_eq($salesId, (int)$storedRow['created_by_user_id'], 'the link records who made it');
    assert_eq(1, (int)$storedRow['lasts'], 'the link lasts about two weeks');
    $second = bakery_lead_signup_create_link($db, $leadId, $salesId);
    assert_true(!empty($second['ok']) && $second['token'] !== $token, 'a second tap makes a fresh link');
    assert_true(bakery_lead_signup_find($db, $token) !== null, 'the first link still works after a new one');
    assert_eq(1, signup_count($db, 'SELECT COUNT(*) FROM lead_activity WHERE lead_id = ? AND note = ?', [$leadId, bakery_t('signup.activity_link')]), 'two taps write one activity line');
    $status = bakery_lead_signup_status_for_lead($db, $leadId);
    assert_eq('sent', $status['state'], 'the lead shows the link as sent');
    assert_eq(null, bakery_lead_signup_find($db, 'nothex'), 'a malformed token finds nothing');
    assert_eq(null, bakery_lead_signup_find($db, str_repeat('a', 48)), 'an unknown token finds nothing');

    $found = bakery_lead_signup_find($db, $token);
    $prefill = bakery_lead_signup_prefill($found);
    assert_eq('SignupTest Panaderia Uno', $prefill['business_name'], 'the form starts with the lead name');
    assert_eq('Rosa Test', $prefill['contact_name'], 'the form starts with the lead contact');
    assert_eq('', bakery_lead_signup_contact_name(['customer_name' => 'Cafe Uno', 'contact_name' => 'cafe uno']), 'a contact that repeats the business name is left blank');
    bakery_lead_signup_mark_opened($db, (int)$found['signup_id']);
    assert_eq('opened', bakery_lead_signup_status_for_lead($db, $leadId)['state'], 'opening the link shows on the lead');

    $expiredLead = signup_lead($db, 'SignupTest Expired', null);
    $expiredLink = bakery_lead_signup_create_link($db, $expiredLead, $salesId);
    $db->prepare('UPDATE lead_signups SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?')->execute([(int)$expiredLink['signup_id']]);
    assert_eq(null, bakery_lead_signup_find($db, (string)$expiredLink['token']), 'an expired link finds nothing');
    assert_eq('expired', bakery_lead_signup_status_for_lead($db, $expiredLead)['state'], 'the lead shows the link expired');

    echo "\n=== Sign-up checks ===\n";
    signup_guest();
    $phone = signup_free_phone($db);
    $code = signup_free_code($db);
    $good = [
        'business_name' => 'SignupTest Panaderia Uno',
        'contact_name' => 'Rosa Test',
        'phone' => '(' . substr($phone, 0, 3) . ') ' . substr($phone, 3, 3) . '-' . substr($phone, 6),
        'email' => 'rosa@example.test',
        'address' => '1 Test Way, Testville',
        'days' => ['2', '5'],
        'qty' => [$firstProduct => '24'],
        'deliver_after' => '06:00',
        'deliver_by' => '09:00',
        'notes' => 'Use the side door',
        'code' => $code,
        'code_confirmation' => $code,
    ];
    $checks = [
        'name_required' => ['business_name' => '  '],
        'phone_required' => ['phone' => '12'],
        'email_bad' => ['email' => 'not-an-email'],
        'address_required' => ['address' => ''],
        'code_digits' => ['code' => '12a'],
        'code_mismatch' => ['code_confirmation' => '0000'],
        'days_required' => ['days' => []],
    ];
    foreach ($checks as $expected => $override) {
        $result = bakery_lead_signup_complete($db, $token, array_merge($good, $override));
        assert_eq($expected, (string)($result['error'] ?? ''), 'sign-up refuses: ' . $expected);
    }
    $existingName = (string)$db->query('SELECT name FROM customers ORDER BY id LIMIT 1')->fetchColumn();
    assert_eq('name_taken', (string)(bakery_lead_signup_complete($db, $token, array_merge($good, ['business_name' => $existingName]))['error'] ?? ''), 'a name already on file is refused');
    // A customer already on file with a phone and a code, so both checks run on fixtures too.
    $ownerPhone = signup_free_phone($db);
    $ownerCode = signup_free_code($db);
    $db->prepare(
        "INSERT INTO customers (name, phone, portal_phone, portal_phone_key, portal_code, portal_enabled, is_active)
         VALUES ('SignupTest Phone Owner', ?, ?, ?, ?, 1, 1)"
    )->execute(['(' . substr($ownerPhone, 0, 3) . ') ' . substr($ownerPhone, 3, 3) . '-' . substr($ownerPhone, 6), '+1' . $ownerPhone, $ownerPhone, $ownerCode]);
    assert_eq('phone_on_file', (string)(bakery_lead_signup_complete($db, $token, array_merge($good, ['phone' => $ownerPhone]))['error'] ?? ''), 'a phone already on file is refused');
    assert_eq('code_taken', (string)(bakery_lead_signup_complete($db, $token, array_merge($good, ['code' => $ownerCode, 'code_confirmation' => $ownerCode]))['error'] ?? ''), 'a code in use is refused');
    $db->exec("DELETE FROM customers WHERE name = 'SignupTest Phone Owner'");
    assert_eq('link_expired', (string)(bakery_lead_signup_complete($db, (string)$expiredLink['token'], $good)['error'] ?? ''), 'an expired link cannot sign up');
    assert_eq(0, signup_count($db, "SELECT COUNT(*) FROM customers WHERE name LIKE 'SignupTest %'"), 'refused sign-ups make no customer');

    echo "\n=== Sign-up ===\n";
    $standingBefore = signup_count($db, 'SELECT COUNT(*) FROM standing_orders');
    $routesBefore = signup_count($db, 'SELECT COUNT(*) FROM standing_routes');
    $done = bakery_lead_signup_complete($db, $token, $good);
    assert_true(!empty($done['ok']), 'a prospect signs up');
    $customerId = (int)($done['customer_id'] ?? 0);
    $customerStmt = $db->prepare('SELECT * FROM customers WHERE id = ?');
    $customerStmt->execute([$customerId]);
    $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
    assert_true(is_array($customer), 'the customer exists');
    assert_eq('SignupTest Panaderia Uno', (string)$customer['name'], 'the customer has the business name');
    assert_eq(1, (int)$customer['is_active'], 'the customer is active');
    assert_eq(1, (int)$customer['portal_enabled'], 'the portal is on');
    assert_eq($code, (string)$customer['portal_code'], 'the portal code is the one they chose');
    assert_true(password_verify($code, (string)$customer['portal_code_hash']), 'the code hash verifies');
    assert_eq($phone, (string)$customer['portal_phone_key'], 'the phone key is set');
    assert_eq('+1' . $phone, (string)$customer['phone'], 'the phone is stored with +1');
    assert_eq($zoneId, (int)$customer['zone_id'], 'the zone comes from the lead');
    assert_eq('retail', (string)$customer['pricing_tier'], 'a new account starts on the standard tier');
    assert_eq(null, $customer['default_pan_dulce_price'], 'no store Pan Dulce price yet');
    assert_eq('06:00:00', (string)$customer['deliver_after'], 'deliver after is kept');
    assert_eq('09:00:00', (string)$customer['deliver_by'], 'deliver by is kept');
    if (array_key_exists('ordering_contact_name', $customer)) {
        assert_eq('Rosa Test', (string)$customer['ordering_contact_name'], 'the ordering contact is kept');
    }
    if (array_key_exists('neighborhood', $customer)) {
        assert_eq('Mission', (string)$customer['neighborhood'], 'the neighborhood comes from the lead');
    }
    assert_eq(0, signup_count($db, 'SELECT COUNT(*) FROM standing_orders WHERE customer_id = ?', [$customerId]), 'nothing reaches standing orders before a manager confirms');
    assert_eq($standingBefore, signup_count($db, 'SELECT COUNT(*) FROM standing_orders'), 'sign-up adds no standing order anywhere');
    assert_eq($routesBefore, signup_count($db, 'SELECT COUNT(*) FROM standing_routes'), 'sign-up adds no route');
    assert_eq(0, signup_count($db, 'SELECT COUNT(*) FROM daily_orders WHERE customer_id = ?', [$customerId]), 'sign-up adds no dated order');

    $leadRow = bakery_sales_leads_find($db, (string)$leadId);
    assert_eq($customerId, (int)$leadRow['customer_id'], 'the lead is linked to the customer');
    assert_eq('Won', (string)$leadRow['stage'], 'the lead moves to Won');
    assert_eq('converted', (string)$leadRow['status'], 'the lead status says converted');
    $signupRow = $db->prepare('SELECT completed_at, customer_id, request_json FROM lead_signups WHERE token_hash = ?');
    $signupRow->execute([hash('sha256', $token)]);
    $signupData = $signupRow->fetch(PDO::FETCH_ASSOC);
    assert_true(!empty($signupData['completed_at']), 'the link is marked complete');
    $request = json_decode((string)$signupData['request_json'], true);
    assert_eq([2, 5], $request['days'] ?? null, 'the request keeps the days');
    assert_eq('Use the side door', $request['notes'] ?? null, 'the request keeps the notes');
    $activity = $db->prepare('SELECT note, stage_from, stage_to, user_id FROM lead_activity WHERE lead_id = ? AND stage_to = ? ORDER BY id DESC LIMIT 1');
    $activity->execute([$leadId, 'Won']);
    $activityRow = $activity->fetch(PDO::FETCH_ASSOC);
    assert_eq('Contacted', (string)($activityRow['stage_from'] ?? ''), 'the activity log shows the stage change from Contacted');
    assert_true(
        is_array($activityRow) && array_key_exists('user_id', $activityRow) && $activityRow['user_id'] === null,
        'the sign-up is logged as the system, not a staff member'
    );

    $again = bakery_lead_signup_complete($db, $token, $good);
    assert_eq('already_done', (string)($again['error'] ?? ''), 'the same link cannot sign up twice');
    $otherLink = bakery_lead_signup_find($db, (string)$second['token']);
    assert_true(is_array($otherLink) && !empty($otherLink['done']), 'every other link for the lead now says done');
    assert_eq('already_done', (string)(bakery_lead_signup_complete($db, (string)$second['token'], array_merge($good, ['business_name' => 'SignupTest Second Try']))['error'] ?? ''), 'another link for the same lead cannot make a second customer');
    signup_session('sales', $salesId);
    assert_eq('already_customer', (string)(bakery_lead_signup_create_link($db, $leadId, $salesId)['error'] ?? ''), 'no new link once the lead is a customer');

    echo "\n=== Their own area ===\n";
    require_once $root . '/includes/portal_command_center.php';
    $_SESSION['portal_customer_id'] = $customerId;
    $portalCustomer = bakery_portal_customer($db);
    assert_true(is_array($portalCustomer), 'the new customer can open the portal');
    assert_eq('1 Test Way, Testville', (string)($portalCustomer['address'] ?? ''), 'the portal reads the address they typed');
    $attentionMessages = array_column(bakery_portal_cmd_attention_items($db, $portalCustomer, null), 'message');
    assert_true(!in_array(bakery_t('portal.attention_missing_address'), $attentionMessages, true), 'the portal does not say their address is missing');
    unset($_SESSION['portal_customer_id']);

    echo "\n=== Waiting for a manager ===\n";
    $welcome = bakery_lead_signup_waiting_for_customer($db, $customerId);
    assert_true(is_array($welcome), 'the portal can show the welcome card');
    assert_eq($firstProduct, (int)($welcome['items'][0]['product_id'] ?? 0), 'the welcome card lists what they asked for');
    assert_eq('6:00 AM to 9:00 AM', bakery_lead_signup_window_label($welcome['deliver_after'], $welcome['deliver_by']), 'the window reads in plain words');
    $status = bakery_lead_signup_status_for_lead($db, $leadId);
    assert_eq('signed_up', $status['state'], 'the lead shows signed up');
    $waiting = array_map(static function ($row) { return (int)$row['lead_id']; }, bakery_lead_signup_waiting($db));
    assert_true(in_array($leadId, $waiting, true), 'the sign-up is on the waiting list');
    $alerts = bakery_staff_alerts_signups_waiting($db, date('Y-m-d'));
    $alertFound = null;
    foreach ($alerts as $alert) {
        if (strpos((string)$alert['title'], 'SignupTest Panaderia Uno') !== false) {
            $alertFound = $alert;
        }
    }
    assert_true($alertFound !== null, 'managers get a bell alert for the sign-up');
    assert_true($alertFound !== null && strpos((string)$alertFound['href'], 'leads.php?lead=') !== false, 'the alert opens the lead');
    assert_eq('warning', (string)($alertFound['severity'] ?? ''), 'the alert is a warning');

    echo "\n=== Card ===\n";
    signup_session('sales', $salesId);
    $cardLead = signup_lead($db, 'SignupTest Card Shop', $zoneId, '(415) 555-0100');
    $cardLink = bakery_lead_signup_create_link($db, $cardLead, $salesId);
    bakery_lead_signup_flash_store($cardLead, (string)$cardLink['token']);
    $cardHtml = bakery_lead_signup_card_html($db, bakery_sales_leads_find($db, (string)$cardLead), ['lead_key' => (string)$cardLead]);
    assert_true(strpos($cardHtml, 'data-signup-qr') !== false, 'the card draws a QR right after a link is made');
    assert_true(strpos($cardHtml, 'customer_qr_login.php?signup=' . $cardLink['token']) !== false, 'the card carries the new link');
    assert_true(strpos($cardHtml, 'sms:+14155550100') !== false, 'Text it goes to the lead phone');
    assert_true(strpos($cardHtml, 'qrcode.min.js') !== false, 'the card loads the QR script only with a fresh link');
    assert_true(strpos($cardHtml, 'name="action" value="signup_link"') !== false, 'the card can make another link');
    assert_true(strpos($cardHtml, 'name="signup_lang"') !== false, 'the card lets sales pick English or Spanish');
    assert_true(strpos($cardHtml, 'signup.chip_sent') === false, 'the card does not print the raw signup.chip_sent key');
    assert_true(strpos($cardHtml, 'Send again') !== false || strpos($cardHtml, 'Enviar de nuevo') !== false, 'the card shows Send again from the catalog or the fallback');
    $signupSrc = (string)file_get_contents($root . '/includes/lead_signup.php');
    assert_true(strpos($signupSrc, "'juan'") === false, 'route suggestions do not hard-code a driver name');
    assert_true(substr_count($signupSrc, 'static $memo') >= 1, 'the prospect catalog is built once per request');
    assert_true(strpos($cardHtml, 'signup_confirm') === false, 'sales never sees the confirm form');
    unset($_SESSION[BAKERY_LEAD_SIGNUP_FLASH]);
    $plainCard = bakery_lead_signup_card_html($db, bakery_sales_leads_find($db, (string)$cardLead), ['lead_key' => (string)$cardLead]);
    assert_true(strpos($plainCard, 'qrcode.min.js') === false, 'without a fresh link the card loads no QR script');
    $signedCard = bakery_lead_signup_card_html($db, bakery_sales_leads_find($db, (string)$leadId), ['lead_key' => (string)$leadId]);
    assert_true(strpos($signedCard, 'customer_record.php?customer_id=' . $customerId) !== false, 'a signed-up lead links to the customer');
    assert_true(strpos($signedCard, 'value="signup_link"') === false, 'a signed-up lead offers no new link');

    echo "\n=== Prospect page ===\n";
    signup_guest();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['signup' => (string)$cardLink['token']];
    $_POST = [];
    ob_start();
    require $root . '/includes/lead_signup_page.php';
    $pageHtml = (string)ob_get_clean();
    assert_true(strpos($pageHtml, 'SignupTest Card Shop') !== false, 'the page greets the business by name');
    assert_true(strpos($pageHtml, 'name="qty[' . $firstProduct . ']"') !== false, 'the page shows the catalog with counts');
    assert_true(strpos($pageHtml, 'name="qty[' . $shelfId . ']"') === false, 'the page does not offer shelf items');
    assert_true(strpos($pageHtml, 'name="code_confirmation"') !== false, 'the page asks for the code twice');
    assert_true(strpos($pageHtml, 'signup-card__desc') === false, 'the page shows no product descriptions (some are kitchen notes)');
    assert_true(strpos($pageHtml, 'googletagmanager') === false && strpos($pageHtml, 'gtag(') === false, 'the page loads no analytics tag with the token in the address');
    assert_true(strpos($pageHtml, 'name="referrer" content="no-referrer"') !== false, 'the page sends no referrer');
    assert_eq('opened', bakery_lead_signup_status_for_lead($db, $cardLead)['state'], 'a prospect opening the page marks it opened');

    $_GET = ['signup' => str_repeat('b', 48)];
    ob_start();
    require $root . '/includes/lead_signup_page.php';
    $expiredHtml = (string)ob_get_clean();
    assert_true(strpos($expiredHtml, bakery_t('signup.expired_title')) !== false, 'an unknown link says it is no longer active');

    // The salesperson's phone: the account is made, no portal session starts.
    $staffLead = signup_lead($db, 'SignupTest Staff Phone', $zoneId);
    signup_session('sales', $salesId);
    $staffLink = bakery_lead_signup_create_link($db, $staffLead, $salesId);
    $_GET = ['signup' => (string)$staffLink['token']];
    ob_start();
    require $root . '/includes/lead_signup_page.php';
    ob_end_clean();
    assert_eq('sent', bakery_lead_signup_status_for_lead($db, $staffLead)['state'], 'staff opening the link does not count as the prospect opening it');
    $staffPhone = signup_free_phone($db);
    $staffCode = signup_free_code($db);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['csrf_token'] = 'signup-test-token';
    $_POST = [
        'csrf_token' => 'signup-test-token',
        'signup' => (string)$staffLink['token'],
        'business_name' => 'SignupTest Staff Phone',
        'phone' => $staffPhone,
        'address' => '2 Test Way',
        'days' => ['3'],
        'qty' => [$firstProduct => '6'],
        'code' => $staffCode,
        'code_confirmation' => $staffCode,
    ];
    ob_start();
    require $root . '/includes/lead_signup_page.php';
    $staffHtml = (string)ob_get_clean();
    assert_true(strpos($staffHtml, bakery_t('signup.success_title', ['name' => 'SignupTest Staff Phone'])) !== false, 'on a staff phone the page says the account is ready');
    assert_true(empty($_SESSION['portal_customer_id']), 'on a staff phone no portal session starts');
    assert_eq(1, signup_count($db, "SELECT COUNT(*) FROM customers WHERE name = 'SignupTest Staff Phone'"), 'the account was made on the staff phone');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    $_GET = [];

    echo "\n=== Manager confirm ===\n";
    $signupId = (int)$status['signup']['id'];
    signup_session('sales', $salesId);
    assert_eq('forbidden', (string)(bakery_lead_signup_confirm($db, $signupId, $salesId, ['zone_id' => (string)$zoneId])['error'] ?? ''), 'sales cannot confirm');
    signup_session('manager', $managerId);
    assert_eq('zone_required', (string)(bakery_lead_signup_confirm($db, $signupId, $managerId, ['zone_id' => ''])['error'] ?? ''), 'a zone is required');
    assert_eq('bad_price', (string)(bakery_lead_signup_confirm($db, $signupId, $managerId, ['zone_id' => (string)$zoneId, 'pan_dulce_price' => '120'])['error'] ?? ''), 'a silly price is refused');
    assert_eq('days_required', (string)(bakery_lead_signup_confirm($db, $signupId, $managerId, ['zone_id' => (string)$zoneId, 'qty' => [$firstProduct => '10']])['error'] ?? ''), 'counts without days are refused');
    assert_eq(0, signup_count($db, 'SELECT COUNT(*) FROM standing_orders WHERE customer_id = ?', [$customerId]), 'refused confirms write nothing');
    $confirmCard = bakery_lead_signup_card_html($db, bakery_sales_leads_find($db, (string)$leadId), [
        'lead_key' => (string)$leadId,
        'zones' => bakery_sales_leads_zones($db),
        'can_confirm' => true,
    ]);
    assert_true(strpos($confirmCard, 'value="signup_confirm"') !== false, 'a manager sees the confirm form');
    assert_true(strpos($confirmCard, 'name="qty[' . $firstProduct . ']"') !== false && strpos($confirmCard, 'value="24"') !== false, 'the confirm form starts with what they asked for');
    $routeDriver = (int)(array_key_first(bakery_lead_signup_driver_names($db)) ?? 0);
    $confirmed = bakery_lead_signup_confirm($db, $signupId, $managerId, [
        'zone_id' => (string)$zoneId,
        'pan_dulce_price' => '0.75',
        'days' => ['2', '5', '6'],
        'qty' => [$firstProduct => '20', $shelfId => '9'],
        'driver' => [2 => (string)$routeDriver, 5 => '0', 6 => '99999999', 3 => (string)$routeDriver],
    ]);
    assert_true(!empty($confirmed['ok']), 'a manager confirms');
    assert_eq(3, (int)($confirmed['lines'] ?? 0), 'three days of one item make three standing lines');
    assert_eq(20, (int)standing_qty($db, $customerId, $firstProduct, 2), 'Tuesday gets the confirmed count');
    assert_eq(20, (int)standing_qty($db, $customerId, $firstProduct, 6), 'a day the manager added is written');
    assert_eq(null, standing_qty($db, $customerId, $shelfId, 2), 'an item they did not ask for is not written');
    $customerStmt->execute([$customerId]);
    $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
    assert_eq('0.75', (string)$customer['default_pan_dulce_price'], 'the store Pan Dulce price is set');
    assert_eq($zoneId, (int)$customer['zone_id'], 'the zone is set');
    assert_eq('SignupTest Zone', (string)$customer['zone'], 'the zone name is set');
    assert_eq('confirmed', bakery_lead_signup_status_for_lead($db, $leadId)['state'], 'the lead shows confirmed');
    assert_eq(null, bakery_lead_signup_waiting_for_customer($db, $customerId), 'the welcome card goes away');
    $waiting = array_map(static function ($row) { return (int)$row['lead_id']; }, bakery_lead_signup_waiting($db));
    assert_true(!in_array($leadId, $waiting, true), 'the sign-up leaves the waiting list');
    $alertTitles = array_map(static function ($alert) { return (string)$alert['title']; }, bakery_staff_alerts_signups_waiting($db, date('Y-m-d')));
    assert_true(!in_array(bakery_t('signup.alert_title', ['name' => 'SignupTest Panaderia Uno']), $alertTitles, true), 'the bell alert clears');
    assert_eq('already_confirmed', (string)(bakery_lead_signup_confirm($db, $signupId, $managerId, ['zone_id' => (string)$zoneId])['error'] ?? ''), 'a sign-up confirms once');

    echo "\n=== Routes on confirm ===\n";
    if ($routeDriver > 0) {
        assert_eq(1, (int)($confirmed['routes'] ?? -1), 'only a confirmed day with a real driver gets a route');
        $routeRows = $db->prepare('SELECT day_of_week, driver_id FROM standing_routes WHERE customer_id = ? ORDER BY day_of_week');
        $routeRows->execute([$customerId]);
        $routes = $routeRows->fetchAll(PDO::FETCH_ASSOC);
        assert_eq(1, count($routes), 'one standing route row');
        assert_eq(2, (int)($routes[0]['day_of_week'] ?? 0), 'the route is on Tuesday');
        assert_eq($routeDriver, (int)($routes[0]['driver_id'] ?? 0), 'with the chosen driver');
        $offRoute = [];
        foreach (bakery_staff_alerts_new_customers_off_route($db, date('Y-m-d')) as $alert) {
            if ($alert['key'] === 'new_customer_off_route:' . $customerId) {
                $offRoute = $alert;
            }
        }
        assert_true($offRoute !== [], 'the bell flags the new customer for days with orders and no driver');
        assert_true(strpos((string)($offRoute['detail'] ?? ''), 'Fri') !== false && strpos((string)($offRoute['detail'] ?? ''), 'Tue') === false, 'the alert names Friday, not Tuesday');
        foreach ([5, 6] as $day) {
            bakery_standing_route_save($db, $customerId, $routeDriver, $day);
        }
        $still = array_filter(bakery_staff_alerts_new_customers_off_route($db, date('Y-m-d')), static function ($a) use ($customerId) { return $a['key'] === 'new_customer_off_route:' . $customerId; });
        assert_true($still === [], 'the alert clears once every order day has a driver');
        $card = bakery_lead_signup_card_html($db, bakery_sales_leads_find($db, (string)$leadId), ['lead_key' => (string)$leadId, 'zones' => bakery_sales_leads_zones($db), 'can_confirm' => true]);
        assert_true(strpos($card, 'signup_confirm') === false, 'a confirmed sign-up shows no confirm form');
    }

    echo "\n=== Portal offers ===\n";
    $offered = bakery_portal_orderable_product_ids($db, 0);
    assert_true(!isset($offered[$shelfId]), 'the portal does not offer shelf items');
    assert_true(!isset($offered[$creditId]), 'the portal does not offer store credit');
    assert_true(isset($offered[$firstProduct]), 'the portal offers catalog products');
    standing_save($db, $customerId, $shelfId, 3, 2);
    assert_true(isset(bakery_portal_orderable_product_ids($db, $customerId)[$shelfId]), 'a product already on the regular order stays offered to that customer');
    $portalRows = bakery_portal_catalog_products($db, ['id' => $customerId, 'pricing_tier' => 'retail', 'default_pan_dulce_price' => null]);
    $descriptions = array_filter(array_column($portalRows, 'description'));
    assert_eq([], $descriptions, 'the portal catalog sends no product descriptions');
    assert_true(!in_array($creditId, array_column($portalRows, 'id'), true), 'the portal catalog leaves out store credit');

    echo "\n=== Notes read in either language ===\n";
    $_SESSION['locale'] = 'es';
    bakery_locale(true);
    $spanishNote = bakery_t('signup.activity_signed_up', ['id' => '42']);
    $_SESSION['locale'] = 'en';
    bakery_locale(true);
    assert_eq('Signed up through the sign-up link as customer #42', bakery_sales_leads_localize_note($spanishNote), 'a sign-up note written in Spanish reads in English');
    assert_eq('Deliveries confirmed: 3 standing order lines', bakery_sales_leads_localize_note('Entregas confirmadas: 3 líneas de pedido recurrente'), 'a confirm note written in Spanish reads in English');
} catch (Throwable $e) {
    assert_true(false, 'unexpected error: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $_SESSION = [];
    signup_cleanup($db, $userIds, $created);
}

echo "\n{$GLOBALS['TEST_PASS']} passed, {$GLOBALS['TEST_FAIL']} failed\n";
exit($GLOBALS['TEST_FAIL'] > 0 ? 1 : 0);
