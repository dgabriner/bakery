<?php
/**
 * Staff time clock: one open punch, today's board, cashier home, driver return.
 * Usage: php tests/run_time_clock_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
putenv('USE_PROD_DB=false');
$_ENV['USE_PROD_DB'] = 'false';
$_SERVER['USE_PROD_DB'] = 'false';
putenv('DB_NAME=bakerysf_test');
$_ENV['DB_NAME'] = 'bakerysf_test';
$_SERVER['DB_NAME'] = 'bakerysf_test';
putenv('APP_ENV=local');
$_ENV['APP_ENV'] = 'local';
$_SERVER['APP_ENV'] = 'local';

define('ACCESS_ALLOWED', true);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/time_clock.php';
require_once $root . '/includes/schema_sql.php';
require_once $root . '/includes/hosted_migration_runtime.php';

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$passed = 0;
$failed = 0;

function tc_assert($ok, $message) {
    global $passed, $failed;
    if ($ok) {
        echo "PASS  $message\n";
        $passed++;
        return;
    }
    fwrite(STDERR, "FAIL  $message\n");
    $failed++;
}

function tc_apply_sql_file(PDO $db, $path) {
    $sql = (string)file_get_contents($path);
    $lines = preg_split("/\r\n|\n|\r/", $sql);
    $buf = '';
    foreach ($lines as $line) {
        if (strpos(ltrim($line), '--') === 0) {
            continue;
        }
        $buf .= $line . "\n";
    }
    foreach (array_filter(array_map('trim', explode(';', $buf))) as $statement) {
        if ($statement === '') {
            continue;
        }
        try {
            $db->exec($statement);
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'Duplicate') === false
                && stripos($e->getMessage(), 'already exists') === false) {
                throw $e;
            }
        }
    }
}

$db->exec(
    "CREATE TABLE IF NOT EXISTS drivers (
        id INT NOT NULL AUTO_INCREMENT,
        name VARCHAR(100) NOT NULL,
        PRIMARY KEY (id)
     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
tc_apply_sql_file($db, $root . '/database/schema/002_auth.sql');
tc_apply_sql_file($db, $root . '/database/schema/007_baker_role.sql');
tc_apply_sql_file($db, $root . '/database/schema/074_cashier_shop_photos.sql');
tc_apply_sql_file($db, $root . '/database/schema/091_time_clock_punches.sql');
tc_apply_sql_file($db, $root . '/database/schema/092_time_clock_overrides.sql');

function tc_user(PDO $db, string $email, string $name, string $roleSlug, string $code): int {
    $roleId = (int)$db->query("SELECT id FROM roles WHERE slug = " . $db->quote($roleSlug) . " LIMIT 1")->fetchColumn();
    tc_assert($roleId > 0, "role {$roleSlug} exists");
    $existing = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $existing->execute([$email]);
    $id = (int)$existing->fetchColumn();
    if ($id > 0) {
        $db->prepare('UPDATE users SET display_name = ?, role_id = ?, login_code = ?, is_active = 1 WHERE id = ?')
            ->execute([$name, $roleId, $code, $id]);
        return $id;
    }
    $db->prepare(
        'INSERT INTO users (email, password_hash, login_code, display_name, role_id, is_active)
         VALUES (?, ?, ?, ?, ?, 1)'
    )->execute([$email, password_hash('unused', PASSWORD_DEFAULT), $code, $name, $roleId]);
    return (int)$db->lastInsertId();
}

$cashierId = tc_user($db, 'clock-cashier@sourflour.local', 'Clock Cashier', 'cashier', '6161');
$managerId = tc_user($db, 'clock-manager@sourflour.local', 'Clock Manager', 'manager', '6162');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$cashierId, $managerId]);

tc_assert(bakery_time_clock_ready($db), 'time clock table is ready');
tc_assert(bakery_time_clock_open_punch($db, $cashierId) === null, 'cashier starts with no open punch');

$in = bakery_time_clock_in($db, $cashierId);
tc_assert(!empty($in['ok']), 'cashier clocks in');
$open = bakery_time_clock_open_punch($db, $cashierId);
tc_assert(is_array($open) && (int)$open['user_id'] === $cashierId, 'open punch belongs to the cashier');
tc_assert(!empty($open['clock_in_at']) && empty($open['clock_out_at']), 'open punch has an in time and no out time');

$again = bakery_time_clock_in($db, $cashierId);
tc_assert(empty($again['ok']) && ($again['error'] ?? '') === 'already_in', 'second clock in is refused');
$count = $db->prepare('SELECT COUNT(*) FROM time_clock_punches WHERE user_id = ? AND clock_out_at IS NULL');
$count->execute([$cashierId]);
tc_assert((int)$count->fetchColumn() === 1, 'only one open punch per person');

$out = bakery_time_clock_out($db, $cashierId);
tc_assert(!empty($out['ok']), 'cashier clocks out');
tc_assert(bakery_time_clock_open_punch($db, $cashierId) === null, 'clock out closes the punch');
$closed = $db->prepare('SELECT clock_out_at FROM time_clock_punches WHERE user_id = ? ORDER BY id DESC LIMIT 1');
$closed->execute([$cashierId]);
tc_assert((string)$closed->fetchColumn() !== '', 'closed punch stores clock out');

$missing = bakery_time_clock_out($db, $cashierId);
tc_assert(empty($missing['ok']) && ($missing['error'] ?? '') === 'not_in', 'clock out with no open punch is refused');

$other = bakery_time_clock_in($db, $managerId);
tc_assert(!empty($other['ok']), 'manager clocks in independently');
tc_assert(bakery_time_clock_open_punch($db, $cashierId) === null, 'manager punch does not open the cashier');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$cashierId]);
$yesterday = date('Y-m-d H:i:s', strtotime('-1 day'));
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at) VALUES (?, ?)')->execute([$cashierId, $yesterday]);
$who = bakery_time_clock_who_is_in($db);
$whoById = [];
foreach ($who as $row) {
    $whoById[(int)$row['user_id']] = $row;
}
tc_assert(($whoById[$cashierId]['role_slug'] ?? '') === 'cashier', 'who is in includes the cashier role');
$whoIds = array_map(static function ($row) {
    return (int)$row['user_id'];
}, $who);
tc_assert(in_array($cashierId, $whoIds, true) && in_array($managerId, $whoIds, true), 'who is in lists every open punch');
$names = [];
foreach ($who as $row) {
    $names[(int)$row['user_id']] = (string)$row['display_name'];
}
tc_assert(($names[$cashierId] ?? '') === 'Clock Cashier', 'who is in includes the display name');

$todayRows = bakery_time_clock_punches_for_day($db, date('Y-m-d'));
$todayUsers = array_map(static function ($row) {
    return (int)$row['user_id'];
}, $todayRows);
tc_assert(in_array($managerId, $todayUsers, true), 'today includes punches that started today');
tc_assert(!in_array($cashierId, $todayUsers, true), 'today omits a punch that started yesterday');
$nightBakerId = tc_user($db, 'clock-night@sourflour.local', 'Clock Night', 'baker', '6166');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$nightBakerId]);
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at) VALUES (?, ?)')->execute([$nightBakerId, '2098-03-17 22:00:00']);
$nightMorning = strtotime('2098-03-18 02:00:00');
tc_assert(bakery_time_clock_board_day($nightMorning) === '2098-03-18', 'at 2 AM the board day is still this morning');
$operatingNight = bakery_time_clock_punches_for_operating_day($db, '2098-03-18');
$operatingNightUsers = array_map(static function ($row) {
    return (int)$row['user_id'];
}, $operatingNight);
$calendarNight = bakery_time_clock_punches_for_day($db, '2098-03-18');
$calendarNightUsers = array_map(static function ($row) {
    return (int)$row['user_id'];
}, $calendarNight);
tc_assert(in_array($nightBakerId, $operatingNightUsers, true), 'operating-day today includes a 10 PM clock-in from last night');
tc_assert(!in_array($nightBakerId, $calendarNightUsers, true), 'calendar today omits that 10 PM clock-in');
tc_assert(
    !bakery_time_clock_is_earlier_open(['clock_in_at' => '2098-03-17 22:00:00'], $nightMorning),
    'that night baker is not told to clock out at 2 AM'
);
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$nightBakerId]);

$leaveYesterday = date('Y-m-d H:i:s', strtotime($yesterday . ' +8 hours'));
bakery_time_clock_out($db, $cashierId, $leaveYesterday);
$still = bakery_time_clock_who_is_in($db);
$stillIds = array_map(static function ($row) {
    return (int)$row['user_id'];
}, $still);
tc_assert(!in_array($cashierId, $stillIds, true) && in_array($managerId, $stillIds, true), 'clock out drops only that person from who is in');

$badDay = bakery_time_clock_punches_for_day($db, 'not-a-date');
tc_assert($badDay === [], 'invalid day returns no punches');

tc_assert(bakery_role_home('cashier') === 'time_clock.php', 'cashier home is the time clock');
tc_assert(bakery_role_home('driver') === 'driver.php', 'driver home stays the route');
tc_assert(bakery_role_home('driver_assistant') === 'driver.php', 'driver assistant home stays the route');
tc_assert(bakery_ops_index_bypass_home('cashier') === 'time_clock.php', 'cashiers hitting the ops dashboard land on the time clock');
tc_assert(in_array('time_clock.php', bakery_cashier_scripts(), true), 'time clock is a cashier script');
tc_assert(in_array('time_clock.php', bakery_driver_scripts(), true), 'time clock is a driver script');
tc_assert(in_array('time_clock.php', bakery_navigation_scripts_for_role('driver_assistant'), true), 'driver assistant may open the time clock');
tc_assert(in_array('cashier', bakery_navigation_roles_for_script('time_clock.php'), true), 'cashier role may open the time clock');
tc_assert(in_array('manager', bakery_navigation_roles_for_script('time_clock.php'), true), 'manager role may open the time clock');
tc_assert(in_array('driver', bakery_navigation_roles_for_script('time_clock.php'), true), 'driver role may open the time clock');
tc_assert(in_array('driver_assistant', bakery_navigation_roles_for_script('time_clock.php'), true), 'driver assistant role may open the time clock');

$driverId = tc_user($db, 'clock-driver@sourflour.test', 'Clock Driver', 'driver', '6163');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$driverId]);
$driverIn = bakery_time_clock_in($db, $driverId);
tc_assert(!empty($driverIn['ok']), 'driver can clock in');
$whoRoles = [];
foreach (bakery_time_clock_who_is_in($db) as $row) {
    $whoRoles[(int)$row['user_id']] = (string)($row['role_slug'] ?? '');
}
tc_assert(($whoRoles[$driverId] ?? '') === 'driver', 'who is in includes the driver role');
bakery_time_clock_out($db, $driverId);

$_SESSION['user_id'] = $driverId;
$_SESSION['user_role_slug'] = 'driver';
tc_assert(bakery_time_clock_safe_return('/driver.php?date=2026-09-21') === '/driver.php?date=2026-09-21', 'driver may return to the dated route');
tc_assert(bakery_time_clock_safe_return('/bake/driver.php?date=2026-09-21&stop=4') === '/bake/driver.php?date=2026-09-21&stop=4', 'driver may return under the app prefix');
tc_assert(bakery_time_clock_safe_return('https://evil.example/driver.php') === '', 'external return is rejected');
tc_assert(bakery_time_clock_safe_return('//evil.example/driver.php') === '', 'protocol-relative return is rejected');
tc_assert(bakery_time_clock_safe_return('/users.php') === '', 'driver cannot return to user management');
tc_assert(bakery_time_clock_safe_return("/driver.php\nLocation: https://evil.example") === '', 'return header injection is rejected');
$_SESSION['user_role_slug'] = 'cashier';
tc_assert(bakery_time_clock_safe_return('/driver.php') === '', 'cashier cannot return to the driver route');
$_SESSION = [];

tc_assert(bakery_time_clock_week_monday('2026-10-07') === '2026-10-05', 'a Wednesday snaps to that Monday');
tc_assert(bakery_time_clock_overrides_ready($db), 'override columns are ready');
require_once $root . '/includes/hosted_migration_runtime.php';
[$overrideSqlSafe] = bakery_hosted_migration_sql_safe((string)file_get_contents($root . '/database/schema/092_time_clock_overrides.sql'));
tc_assert($overrideSqlSafe, 'override migration is hosted-gate safe');

$monday = bakery_time_clock_week_monday('2026-10-07');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$cashierId]);
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$cashierId, $monday . ' 08:00:00', $monday . ' 16:00:00']);
$longIn = $monday . ' 06:00:00';
$longOut = date('Y-m-d H:i:s', strtotime($longIn . ' +13 hours'));
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$managerId, $longIn, $longOut]);
$earlier = date('Y-m-d H:i:s', strtotime($monday . ' -2 days 09:00:00'));
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at) VALUES (?, ?)')
    ->execute([$driverId, $earlier]);
$week = bakery_time_clock_week($db, $monday, strtotime($monday . ' 18:00:00'));
$byUser = [];
foreach ($week['people'] as $person) {
    $byUser[(int)$person['user_id']] = $person;
}
tc_assert(($byUser[$cashierId]['days'][$monday] ?? 0) === 480, 'an 8 hour day counts on the clock-in day');
tc_assert(($byUser[$cashierId]['minutes'] ?? 0) === 480, 'weekly total adds that day');
tc_assert(($byUser[$cashierId]['other'] ?? []) !== [], 'a normal day stays out of the flag list');
tc_assert(($byUser[$managerId]['flagged'][0]['flags'] ?? []) === ['long'], 'a 13 hour punch is flagged as long');
tc_assert((int)($byUser[$managerId]['minutes'] ?? -1) === 0, 'a 13 hour punch is not added to the payroll total');
tc_assert(!empty($byUser[$managerId]['needs_review']), 'a 13 hour punch needs review');
tc_assert(!empty($byUser[$managerId]['days_review'][$monday]), 'the 13 hour day is marked needs review');
tc_assert(($byUser[$driverId]['minutes'] ?? 0) === 0, 'an open punch from before the week is not added to this week');
tc_assert(($byUser[$driverId]['earlier'][0]['flags'][0] ?? '') === 'no_out', 'an old open punch is flagged as missing a clock out');
$nightSundayIn = date('Y-m-d', strtotime($monday . ' -1 day')) . ' 22:00:00';
$nightSundayOut = $monday . ' 04:00:00';
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$nightBakerId, $nightSundayIn, $nightSundayOut]);
$nightWeek = bakery_time_clock_week($db, $monday, strtotime($monday . ' 18:00:00'));
$nightPerson = null;
foreach ($nightWeek['people'] as $person) {
    if ((int)$person['user_id'] === $nightBakerId) {
        $nightPerson = $person;
    }
}
$nightPunchDays = [];
foreach (array_merge($nightPerson['flagged'] ?? [], $nightPerson['other'] ?? []) as $punch) {
    $inTs = strtotime((string)($punch['clock_in_at'] ?? ''));
    if ($inTs !== false) {
        $nightPunchDays[] = bakery_time_clock_operating_day($inTs);
    }
}
tc_assert(is_array($nightPerson) && in_array($monday, $nightPunchDays, true), 'a Sunday 10 PM punch lands on Monday of the operating week');
tc_assert(($nightPerson['earlier'] ?? []) === [], 'that Sunday night punch is not left on the previous week');
tc_assert(!empty($nightPerson['days_review'][$monday]), 'the Sunday night punch is reviewed on Monday, not Sunday');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$nightBakerId]);
$overnightIn = date('Y-m-d H:i:s', strtotime($monday . ' +1 day 20:00:00'));
$overnightOut = date('Y-m-d H:i:s', strtotime($monday . ' +2 days 04:00:00'));
tc_assert(bakery_time_clock_flags(['clock_in_at' => $overnightIn, 'clock_out_at' => $overnightOut]) === ['next_day'], 'a next-day clock out is flagged');

$openId = (int)$byUser[$driverId]['earlier'][0]['id'];
$refused = bakery_time_clock_override($db, $cashierId, 'cashier', $openId, $monday . 'T09:00', $monday . 'T17:00', 'forgot');
tc_assert(empty($refused['ok']) && ($refused['error'] ?? '') === 'forbidden', 'a cashier cannot override a punch');
$blank = bakery_time_clock_override($db, $managerId, 'manager', $openId, $monday . 'T09:00', $monday . 'T17:00', '  ');
tc_assert(($blank['error'] ?? '') === 'note_required', 'a correction needs a note');
$backwards = bakery_time_clock_override($db, $managerId, 'manager', $openId, $monday . 'T17:00', $monday . 'T09:00', 'swapped');
tc_assert(($backwards['error'] ?? '') === 'out_before_in', 'clock out before clock in is refused');
$fixed = bakery_time_clock_override($db, $managerId, 'manager', $openId, date('Y-m-d\TH:i', strtotime($earlier)), $monday . 'T17:00', 'Forgot to clock out');
tc_assert(!empty($fixed['ok']), 'a manager can set the missing clock out');
$saved = $db->prepare('SELECT clock_out_at, original_clock_in_at, original_clock_out_at, override_note FROM time_clock_punches WHERE id = ?');
$saved->execute([$openId]);
$savedRow = $saved->fetch(PDO::FETCH_ASSOC);
tc_assert(is_array($savedRow) && $savedRow['clock_out_at'] !== null && $savedRow['original_clock_out_at'] === null, 'the original missing clock out is kept');
tc_assert(($savedRow['original_clock_in_at'] ?? '') === $earlier, 'the original clock in is kept');
tc_assert(bakery_time_clock_open_punch($db, $driverId) === null, 'the override closes the open punch');
$again = bakery_time_clock_in($db, $driverId);
tc_assert(!empty($again['ok']), 'the driver can clock in after the correction');
$second = bakery_time_clock_override($db, $managerId, 'manager', $openId, date('Y-m-d\TH:i', strtotime($earlier)), $monday . 'T16:30', 'Adjusted the out');
tc_assert(!empty($second['ok']), 'a second correction saves');
$saved->execute([$openId]);
$savedAgain = $saved->fetch(PDO::FETCH_ASSOC);
tc_assert(($savedAgain['original_clock_in_at'] ?? '') === $earlier, 'a second correction does not replace the original time');

$page = (string)file_get_contents($root . '/time_clock.php');
tc_assert(strpos($page, 'bakery_require_role') !== false, 'time clock page enforces role');
tc_assert(strpos($page, "'driver'") !== false && strpos($page, "'driver_assistant'") !== false, 'time clock page allows drivers');
tc_assert(strpos($page, 'bakery_require_csrf') !== false, 'time clock page checks CSRF');
tc_assert(strpos($page, 'bakery_time_clock_in') !== false && strpos($page, 'bakery_time_clock_out') !== false, 'page punches through the shared helpers');
tc_assert(strpos($page, 'bakery_time_clock_safe_return') !== false, 'successful punches can return to the working page');
tc_assert(strpos($page, 'bakery_navigation_role_label') !== false, 'board shows the role label');
tc_assert(strpos($page, 'time-clock-week') !== false, 'managers get a weekly view');
tc_assert(strpos($page, "value=\"override\"") !== false, 'managers can post a punch correction');
tc_assert(strpos($page, '!$canSeeBoard') !== false, 'a non-manager override is refused on the page');
tc_assert(strpos($page, "['administrator', 'manager']") !== false || strpos($page, "['manager', 'administrator']") !== false, 'manager board is role gated');
tc_assert(strpos($page, '$_POST[\'user_id\']') === false && strpos($page, '$_POST["user_id"]') === false, 'page does not accept a posted user id');

$nav = (string)file_get_contents($root . '/includes/nav.php');
tc_assert(strpos($nav, 'time_clock.php') !== false, 'navigation links the time clock');
tc_assert(strpos($nav, 'bakery-nav__clock') !== false, 'driver bar includes the clock control');
tc_assert(strpos($nav, 'name="return"') !== false, 'driver punch posts a return path');
tc_assert(strpos($nav, 'isset($db) && $db instanceof PDO') !== false, 'driver clock query is skipped when navigation renders without a database');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?, ?)')->execute([$cashierId, $managerId, $driverId]);

$punchesSql = (string)file_get_contents($root . '/database/schema/091_time_clock_punches.sql');
$overridesSql = (string)file_get_contents($root . '/database/schema/092_time_clock_overrides.sql');
[$punchesSafe] = bakery_hosted_migration_sql_safe($punchesSql);
[$overridesSafe] = bakery_hosted_migration_sql_safe($overridesSql);
tc_assert($punchesSafe, '091 stays on the hosted additive allow-list');
tc_assert($overridesSafe, '092 stays on the hosted additive allow-list');
tc_assert(substr_count($overridesSql, 'ADD COLUMN') === 5, '092 adds each correction column in its own statement');
tc_assert(substr_count($overridesSql, 'ADD KEY') === 1, '092 adds the correction key in its own statement');
tc_assert(strpos($punchesSql, 'CREATE TABLE IF NOT EXISTS time_clock_punches') !== false, '091 is a no-op when the punch table already exists');

try {
    foreach (bakery_parse_sql_file($root . '/database/schema/091_time_clock_punches.sql') as $statement) {
        bakery_hosted_migration_exec_statement($db, $statement);
    }
    tc_assert(true, '091 applies again without error when time_clock_punches exists');
} catch (Throwable $e) {
    tc_assert(false, '091 applies again without error when time_clock_punches exists');
}

$db->exec('ALTER TABLE time_clock_punches DROP INDEX idx_time_clock_overridden_by');
foreach ([
    'overridden_at',
    'overridden_by_user_id',
    'override_note',
    'original_clock_out_at',
    'original_clock_in_at',
] as $column) {
    $db->exec('ALTER TABLE time_clock_punches DROP COLUMN ' . $column);
}
$db->exec('ALTER TABLE time_clock_punches ADD COLUMN original_clock_in_at DATETIME NULL DEFAULT NULL');
try {
    foreach (bakery_parse_sql_file($root . '/database/schema/092_time_clock_overrides.sql') as $statement) {
        bakery_hosted_migration_exec_statement($db, $statement);
    }
    tc_assert(true, '092 resumes after the first correction column already exists');
} catch (Throwable $e) {
    tc_assert(false, '092 resumes after the first correction column already exists (' . $e->getMessage() . ')');
}
$overrideColumns = $db->query("SHOW COLUMNS FROM time_clock_punches")->fetchAll(PDO::FETCH_COLUMN);
foreach (['original_clock_in_at', 'original_clock_out_at', 'override_note', 'overridden_by_user_id', 'overridden_at'] as $column) {
    tc_assert(in_array($column, $overrideColumns, true), "092 leaves {$column} in place");
}
$index = $db->query("SHOW INDEX FROM time_clock_punches WHERE Key_name = 'idx_time_clock_overridden_by'")->fetch(PDO::FETCH_ASSOC);
tc_assert(is_array($index), '092 leaves the correction key in place');
try {
    foreach (bakery_parse_sql_file($root . '/database/schema/092_time_clock_overrides.sql') as $statement) {
        bakery_hosted_migration_exec_statement($db, $statement);
    }
    tc_assert(true, '092 applies again when every correction column already exists');
} catch (Throwable $e) {
    tc_assert(false, '092 applies again when every correction column already exists (' . $e->getMessage() . ')');
}

// Open punches from an earlier day are split out of "Clocked in now".
$splitNow = strtotime('2098-03-18 09:30:00'); // a Tuesday; 03-17 is its Monday, 03-16 the Sunday before
$splitRows = [
    ['id' => 1, 'user_id' => 11, 'clock_in_at' => '2098-03-18 05:00:00', 'display_name' => 'Early', 'role_slug' => 'cashier'],
    ['id' => 2, 'user_id' => 12, 'clock_in_at' => '2098-03-17 14:10:00', 'display_name' => 'Forgot', 'role_slug' => 'driver'],
    ['id' => 3, 'user_id' => 13, 'clock_in_at' => '2098-03-16 22:00:00', 'display_name' => 'Monday night', 'role_slug' => 'baker'],
    ['id' => 4, 'user_id' => 14, 'clock_in_at' => '2098-03-18 00:00:00', 'display_name' => 'Midnight', 'role_slug' => 'baker'],
];
$split = bakery_time_clock_split_open($splitRows, $splitNow);
tc_assert(
    array_column($split['now'], 'user_id') === [11, 14],
    'split: punches that started today stay in Clocked in now (midnight counts as today)'
);
tc_assert(
    array_column($split['earlier'], 'user_id') === [12, 13],
    'split: punches from an earlier operating day move to Open from an earlier day'
);
tc_assert(
    ($split['earlier'][0]['week_monday'] ?? '') === '2098-03-17' && ($split['earlier'][1]['week_monday'] ?? '') === '2098-03-17',
    'split: earlier punches carry the Monday of their operating day for the correction link'
);
$nightSplit = bakery_time_clock_split_open([
    ['id' => 5, 'user_id' => 15, 'clock_in_at' => '2098-03-17 22:00:00', 'display_name' => 'Night', 'role_slug' => 'baker'],
], strtotime('2098-03-18 02:00:00'));
tc_assert(
    array_column($nightSplit['now'], 'user_id') === [15] && $nightSplit['earlier'] === [],
    'split: a 10 PM punch is still Clocked in now at 2 AM'
);
tc_assert(
    bakery_time_clock_split_open([], $splitNow) === ['now' => [], 'earlier' => []],
    'split: no open punches gives two empty groups'
);
$flagsForEarlier = bakery_time_clock_flags($splitRows[1] + ['clock_out_at' => null], $splitNow);
tc_assert(in_array('no_out', $flagsForEarlier, true), 'split uses the same earlier-day rule as the weekly no clock out flag');

$tcPage = (string)file_get_contents($root . '/time_clock.php');
tc_assert(
    strpos($tcPage, 'bakery_time_clock_split_open(') !== false
        && strpos($tcPage, 'time_clock.earlier_open_title') !== false
        && strpos($tcPage, "'time_clock.php?week='") !== false,
    'time clock page shows the earlier-day group and links to that week correction form'
);
$tcEn = require $root . '/lang/en.php';
$tcEs = require $root . '/lang/es.php';
foreach (['time_clock.earlier_open_title', 'time_clock.earlier_open_help', 'time_clock.earlier_open_fix', 'time_clock.still_open'] as $tcKey) {
    tc_assert(isset($tcEn[$tcKey], $tcEs[$tcKey]) && $tcEn[$tcKey] !== $tcEs[$tcKey], "i18n {$tcKey} exists in en and es");
}
$_SESSION['locale'] = 'en';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}
$earlierWhen = strtotime('2098-03-18 09:30:00');
$stillOpen = bakery_time_clock_open_label(
    ['clock_in_at' => '2098-03-17 14:10:00'],
    $earlierWhen
);
tc_assert(
    $stillOpen === 'Clock-in from 3/17 still open, clock out to fix',
    'an open punch from an earlier day is one sentence, not Clocked in since'
);
tc_assert(
    bakery_time_clock_nav_label(['clock_in_at' => '2098-03-17 14:10:00'], $earlierWhen) === $stillOpen,
    'More uses the same earlier-day sentence'
);
tc_assert(
    strpos(bakery_time_clock_open_label(['clock_in_at' => '2098-03-17 22:16:00'], $earlierWhen), 'Clocked in since') === 0,
    'a 10 PM punch is still clocked in the next morning, not told to clock out to fix'
);
tc_assert(
    strpos(bakery_time_clock_open_label(['clock_in_at' => '2098-03-18 08:05:00'], $earlierWhen), 'Clocked in since') === 0,
    'a punch from today still says clocked in since'
);
tc_assert(
    strpos(bakery_time_clock_open_label(['clock_in_at' => '2098-03-17 22:00:00'], strtotime('2098-03-18 02:00:00')), 'Clocked in since') === 0,
    'a clock-in at 22:00 shows no clock out to fix prompt at 02:00'
);
tc_assert(strpos($tcPage, 'bakery_time_clock_open_label') !== false, 'the time clock page uses the shared open-punch sentence');
tc_assert(strpos($tcEs['time_clock.status_in'], ':time.') === false, 'Spanish status does not add a second period after p. m.');

echo "\n=== Auto-close stale punches ===\n";

$systemNote = 'system: Auto-closed: no clock out';
$autoUser = tc_user($db, 'clock-auto@sourflour.test', 'Clock Auto', 'driver', '6164');
$autoOther = tc_user($db, 'clock-auto-other@sourflour.test', 'Clock Auto Other', 'cashier', '6165');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);

$nullEditor = $db->query("SHOW COLUMNS FROM time_clock_punches LIKE 'overridden_by_user_id'")->fetch(PDO::FETCH_ASSOC);
tc_assert(is_array($nullEditor) && strtoupper((string)$nullEditor['Null']) === 'YES', 'a system close can leave the editor empty');

$insertOpen = static function (int $userId, string $inAt) use ($db): int {
    $db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at) VALUES (?, ?)')->execute([$userId, $inAt]);
    return (int)$db->lastInsertId();
};
$loadPunch = static function (int $id) use ($db): array {
    $stmt = $db->prepare(
        'SELECT clock_in_at, clock_out_at, original_clock_in_at, original_clock_out_at, override_note,
                overridden_by_user_id IS NULL AS system_editor, overridden_at
         FROM time_clock_punches WHERE id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};

$yesterdayNow = strtotime('2026-11-17 10:00:00');
$yesterdayId = $insertOpen($autoUser, '2026-11-16 09:00:00');
$firstClose = bakery_time_clock_autoclose_stale($db, $yesterdayNow, false);
$yesterdayRow = $loadPunch($yesterdayId);
tc_assert(
    ($yesterdayRow['clock_out_at'] ?? null) !== null && ($yesterdayRow['clock_out_at'] ?? '') !== '',
    'an open punch from yesterday gets a clock out'
);
tc_assert(($yesterdayRow['original_clock_in_at'] ?? '') === '2026-11-16 09:00:00', 'the original clock in is preserved');
tc_assert(($yesterdayRow['original_clock_out_at'] ?? null) === null, 'the original missing clock out stays empty');
tc_assert(($yesterdayRow['override_note'] ?? '') === $systemNote, 'the note reads Auto-closed: no clock out and carries system');
tc_assert((int)($yesterdayRow['system_editor'] ?? 0) === 1, 'the system close has no editor user');
$closedIds = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, $firstClose['closed'] ?? []);
tc_assert(in_array($yesterdayId, $closedIds, true), 'the close is reported in the result');
$againClose = bakery_time_clock_autoclose_stale($db, $yesterdayNow, false);
$againIds = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, $againClose['closed'] ?? []);
$yesterdayAgain = $loadPunch($yesterdayId);
tc_assert(!in_array($yesterdayId, $againIds, true), 'a second run does not close the punch again');
tc_assert($yesterdayAgain === $yesterdayRow, 'a second run changes nothing');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);
$sameDayNow = strtotime('2026-11-17 16:00:00');
$thirteenId = $insertOpen($autoUser, '2026-11-17 03:00:00');
$fifteenId = $insertOpen($autoOther, '2026-11-17 01:00:00');
$sameDay = bakery_time_clock_autoclose_stale($db, $sameDayNow, false);
$thirteen = $loadPunch($thirteenId);
$fifteen = $loadPunch($fifteenId);
tc_assert(($thirteen['clock_out_at'] ?? null) === null, 'an open punch of 13 hours today is untouched');
tc_assert(($fifteen['clock_out_at'] ?? '') === '2026-11-17 09:00:00', 'an open punch of 15 hours with no activity closes at clock in plus 8 hours');
$sameDayClosed = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, $sameDay['closed'] ?? []);
tc_assert(!in_array($thirteenId, $sameDayClosed, true) && in_array($fifteenId, $sameDayClosed, true), 'only the 15 hour punch is closed');
$capWeek = bakery_time_clock_week($db, '2026-11-16', $sameDayNow);
$capPerson = null;
foreach ($capWeek['people'] as $person) {
    if ((int)$person['user_id'] === $autoOther) {
        $capPerson = $person;
    }
}
tc_assert(is_array($capPerson) && (int)$capPerson['minutes'] === 0, 'week totals wait until a manager keeps the auto-close');
tc_assert(($capPerson['days']['2026-11-17'] ?? 0) === 0, 'the estimated hours stay off the clock-in day until Keep');
tc_assert(!empty($capPerson['needs_review']), 'an auto-closed punch needs review');
$capFlags = $capPerson['flagged'][0]['flags'] ?? [];
tc_assert($capFlags === ['auto_closed'], 'the correction card says review instead of missing');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);
$driverRow = $db->prepare('INSERT INTO drivers (name) VALUES (?)');
$driverRow->execute(['Clock Auto Driver']);
$linkedDriverId = (int)$db->lastInsertId();
$db->prepare('UPDATE users SET driver_id = ? WHERE id = ?')->execute([$linkedDriverId, $autoUser]);
$activityNow = strtotime('2026-11-17 18:00:00');
$activityId = $insertOpen($autoUser, '2026-11-16 08:00:00');
$db->prepare(
    'INSERT INTO driver_photos (driver_id, delivery_date, filename, original_filename, file_path, file_size, mime_type, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([$linkedDriverId, '2026-11-16', 'auto-close.jpg', 'auto-close.jpg', 'uploads/auto-close.jpg', 12, 'image/jpeg', '2026-11-16 16:47:00']);
bakery_time_clock_autoclose_stale($db, $activityNow, false);
$activity = $loadPunch($activityId);
tc_assert(($activity['clock_out_at'] ?? '') === '2026-11-16 17:02:00', 'driver activity at 4:47 PM closes the punch at 5:02 PM');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoOther]);
$quietId = $insertOpen($autoOther, '2026-11-16 22:00:00');
bakery_time_clock_autoclose_stale($db, strtotime('2026-11-17 02:00:00'), false);
$overnight = $loadPunch($quietId);
tc_assert(($overnight['clock_out_at'] ?? null) === null, 'a 10 PM punch is still open at 2 AM: midnight does not close a night shift');
$tooSoon = bakery_time_clock_review_close($db, $managerId, 'manager', $quietId, strtotime('2026-11-17 02:00:00'));
tc_assert(($tooSoon['error'] ?? '') === 'not_stale', 'review close will not end a night shift that is only a few hours old');
tc_assert(($loadPunch($quietId)['clock_out_at'] ?? null) === null, 'the refused close leaves the night shift open');
tc_assert(bakery_time_clock_flags($loadPunch($quietId), strtotime('2026-11-17 02:00:00')) === [], 'a 10 PM punch still open at 2 AM is not flagged as missing a clock out');
$twoAmReview = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, bakery_time_clock_review($db, strtotime('2026-11-17 02:00:00')));
tc_assert(!in_array($quietId, $twoAmReview, true), 'the punch review does not offer an edit for a night shift a few hours old');
tc_assert(
    bakery_time_clock_flags(['clock_in_at' => '2026-11-16 22:00:00', 'clock_out_at' => null], strtotime('2026-11-17 10:30:00')) === ['no_out'],
    'a 10 PM punch still open after 12 hours is flagged'
);
tc_assert(
    bakery_time_clock_flags(['clock_in_at' => '2026-11-16 15:00:00', 'clock_out_at' => null], strtotime('2026-11-17 02:00:00')) === ['no_out'],
    'a 3 PM punch still open after midnight is from an earlier working day and is flagged'
);
bakery_time_clock_autoclose_stale($db, strtotime('2026-11-17 08:00:00'), false);
$overnight = $loadPunch($quietId);
tc_assert(($overnight['clock_out_at'] ?? null) === null, 'a night shift open 10 hours is not stale yet');
bakery_time_clock_autoclose_stale($db, strtotime('2026-11-17 13:00:00'), false);
$quiet = $loadPunch($quietId);
tc_assert(($quiet['clock_out_at'] ?? '') === '2026-11-17 06:00:00', 'with no activity the punch closes at clock-in plus 8 hours');
$quietFlags = bakery_time_clock_flags($quiet, strtotime('2026-11-17 13:00:00'));
tc_assert($quietFlags === ['next_day', 'auto_closed'], 'a 10 PM auto-close that lands at 6 AM is the estimate, still next morning');
$quietWeek = bakery_time_clock_week($db, '2026-11-16', strtotime('2026-11-17 13:00:00'));
$quietPerson = null;
foreach ($quietWeek['people'] as $person) {
    if ((int)$person['user_id'] === $autoOther) {
        $quietPerson = $person;
    }
}
tc_assert(is_array($quietPerson) && (int)$quietPerson['minutes'] === 0, 'the auto-close estimate of 8 hours stays out of the payroll total');
tc_assert(!empty($quietPerson['needs_review']), 'the capped auto-close is held out of payroll until Keep');
$quietReviewIds = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, bakery_time_clock_review($db, strtotime('2026-11-17 13:00:00')));
tc_assert(in_array($quietId, $quietReviewIds, true), 'the review still lists the 6 AM auto-close so a manager can replace the estimate');
tc_assert(bakery_time_clock_autoclose_out_ts(1000, 1000 + 13 * 3600, 1000 + 15 * 3600) === 1000 + 12 * 3600, 'late activity is capped at clock in plus 12 hours');
tc_assert(bakery_time_clock_autoclose_out_ts(1000, null, 1000 + 6 * 3600) === 1000 + 6 * 3600, 'a clock out is never later than now');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoUser]);
// Two days back keeps the punch past 14 hours and inside the 7-day window on any run date.
$blockedDay = date('Y-m-d', strtotime('-2 days'));
$blockedIn = $blockedDay . ' 09:30:00';
$blockedId = $insertOpen($autoUser, $blockedIn);
$stillOpen = bakery_time_clock_who_is_in($db);
$stillOpenIds = array_map(static function ($row) {
    return (int)$row['user_id'];
}, $stillOpen);
tc_assert(in_array($autoUser, $stillOpenIds, true), 'reading who is in does not close a stale punch');
$clockIn = bakery_time_clock_in($db, $autoUser);
tc_assert(!empty($clockIn['ok']) && ($clockIn['error'] ?? '') !== 'already_in', 'clock in closes the stale punch and creates the new punch');
$blocked = $loadPunch($blockedId);
tc_assert(($blocked['override_note'] ?? '') === $systemNote && ($blocked['clock_out_at'] ?? '') !== '', 'the punch closed by clock in carries the system note');
tc_assert(bakery_time_clock_open_punch($db, $autoUser) !== null, 'the new punch is open');

$managerFix = bakery_time_clock_override(
    $db,
    $managerId,
    'manager',
    $blockedId,
    $blockedDay . 'T09:30',
    $blockedDay . 'T15:00',
    'Real out was 3'
);
tc_assert(!empty($managerFix['ok']), 'a manager override after an auto-close still works');
$afterManager = $loadPunch($blockedId);
tc_assert(($afterManager['original_clock_in_at'] ?? '') === $blockedIn, 'the manager override keeps the first original clock in');
tc_assert(($afterManager['original_clock_out_at'] ?? null) === null, 'the manager override keeps the first original missing clock out');
tc_assert(($afterManager['clock_out_at'] ?? '') === $blockedDay . ' 15:00:00', 'the manager out replaces the estimated out');
tc_assert(($afterManager['override_note'] ?? '') === 'Real out was 3', 'the manager note replaces the system note');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoOther]);
$ancientNow = strtotime('2026-11-17 12:00:00');
$ancientId = $insertOpen($autoOther, date('Y-m-d H:i:s', $ancientNow - 8 * 86400));
$held = bakery_time_clock_autoclose_stale($db, $ancientNow, false);
$heldIds = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, $held['reported'] ?? []);
$ancient = $loadPunch($ancientId);
tc_assert(($ancient['clock_out_at'] ?? null) === null, 'without backfill a punch older than 7 days is not closed');
tc_assert(in_array($ancientId, $heldIds, true), 'without backfill a punch older than 7 days is reported');
$filled = bakery_time_clock_autoclose_stale($db, $ancientNow, true);
$filledIds = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, $filled['closed'] ?? []);
$ancientClosed = $loadPunch($ancientId);
tc_assert(in_array($ancientId, $filledIds, true) && ($ancientClosed['override_note'] ?? '') === $systemNote, 'backfill closes the old punch with the system note');

$deliveryCustomer = $db->prepare('INSERT INTO customers (name) VALUES (?)');
$deliveryCustomer->execute(['Clock Auto Store']);
$deliveryCustomerId = (int)$db->lastInsertId();
$deliveryOrder = $db->prepare('INSERT INTO daily_orders (customer_id, order_date, status) VALUES (?, ?, ?)');
$deliveryOrder->execute([$deliveryCustomerId, '2026-11-15', 'pending']);
$deliveryOrderId = (int)$db->lastInsertId();
$db->prepare(
    'INSERT INTO daily_order_assignments (daily_order_id, driver_id, delivery_date, route_order, actual_delivery_time, delivery_status)
     VALUES (?, ?, ?, ?, ?, ?)'
)->execute([$deliveryOrderId, $linkedDriverId, '2026-11-15', 77, '15:10:00', 'delivered']);
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoUser]);
$deliveryPunch = $insertOpen($autoUser, '2026-11-15 08:00:00');
bakery_time_clock_autoclose_stale($db, strtotime('2026-11-16 12:00:00'), false);
$deliveryClosed = $loadPunch($deliveryPunch);
tc_assert(($deliveryClosed['clock_out_at'] ?? '') === '2026-11-15 15:25:00', 'a delivery time closes the punch 15 minutes later');
$db->prepare('DELETE FROM daily_order_assignments WHERE daily_order_id = ?')->execute([$deliveryOrderId]);
$db->prepare('DELETE FROM daily_orders WHERE id = ?')->execute([$deliveryOrderId]);
$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$deliveryCustomerId]);
$db->prepare('DELETE FROM driver_photos WHERE driver_id = ? AND filename = ?')->execute([$linkedDriverId, 'auto-close.jpg']);
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);
$db->prepare('UPDATE users SET driver_id = NULL WHERE id = ?')->execute([$autoUser]);
$db->prepare('DELETE FROM drivers WHERE id = ?')->execute([$linkedDriverId]);

$scheduler = (string)file_get_contents($root . '/scripts/demand_scheduler.php');
tc_assert(strpos($scheduler, "in_array('--backfill', \$argv, true)") !== false, 'the nightly script keeps backfill off unless asked');
tc_assert(strpos($scheduler, 'bakery_time_clock_autoclose_stale($db, null, $backfill)') !== false, 'the nightly script closes stale punches');
$generation = (string)file_get_contents($root . '/includes/daily_order_generation.php');
$stalePos = strpos($generation, 'function bakery_demand_self_heal_if_stale');
$dispatchPos = strpos($generation, 'function bakery_demand_self_heal_dispatch');
$beaconPos = strpos($generation, 'function bakery_demand_self_heal_render_beacon');
$staleBody = substr($generation, $stalePos, $dispatchPos - $stalePos);
$beaconBody = substr($generation, $beaconPos);
tc_assert(strpos($staleBody, 'bakery_time_clock_autoclose_stale(') !== false, 'the demand self-heal closes stale punches');
tc_assert(strpos($beaconBody, 'bakery_time_clock_autoclose_stale') === false, 'the page beacon does not close punches');
tc_assert(strpos($tcPage, 'bakery_time_clock_autoclose_stale') === false, 'the time clock page does not close punches on render');
tc_assert(strpos($tcPage, "case 'auto_closed':") !== false, 'the weekly card has a review flag');
tc_assert(strpos($tcPage, 'time_clock.system_note') !== false, 'the weekly card shows the system note');
tc_assert(($tcEn['time_clock.flag_auto_closed'] ?? '') === 'review', 'English review label');
tc_assert(($tcEs['time_clock.flag_auto_closed'] ?? '') === 'revisar', 'Spanish review label');
tc_assert(($tcEn['time_clock.system_note'] ?? '') === 'system', 'English system note');
tc_assert(($tcEs['time_clock.system_note'] ?? '') === 'sistema', 'Spanish system note');
tc_assert(strpos((string)file_get_contents($root . '/lang/en.php'), "\u{2013}") === false, 'English copy has no en dash');
tc_assert(strpos((string)file_get_contents($root . '/lang/es.php'), "\u{2014}") === false, 'Spanish copy has no em dash');

echo "\n=== Week label on the Pacific boundary ===\n";

$zoneBefore = date_default_timezone_get();
date_default_timezone_set('UTC');
$_SESSION['locale'] = 'en';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}
$sundayNight = (new DateTimeImmutable('2026-12-13 23:30:00', new DateTimeZone('America/Los_Angeles')))->getTimestamp();
tc_assert(date('Y-m-d', $sundayNight) === '2026-12-14', 'that instant is already Monday on a UTC server clock');
tc_assert(bakery_time_clock_week_monday(null, $sundayNight) === '2026-12-07', 'Sunday 11:30 PM Pacific is still the week of Dec 7');
tc_assert(bakery_time_clock_week_kind('2026-12-07', $sundayNight) === 'this', 'the current Pacific week is this week');
tc_assert(bakery_time_clock_week_label('2026-12-07', $sundayNight) === 'This week', 'the current week is labelled This week');
tc_assert(bakery_time_clock_week_kind('2026-11-30', $sundayNight) === 'previous', 'the week just before is previous week');
tc_assert(bakery_time_clock_week_label('2026-11-30', $sundayNight) === 'Previous week', 'that week is labelled Previous week');
tc_assert(bakery_time_clock_week_kind('2026-11-23', $sundayNight) === 'range', 'an older week is the date range');
tc_assert(bakery_time_clock_week_label('2026-11-23', $sundayNight) === '11/23 to 11/29', 'an older week shows its dates');
$mondayMorning = (new DateTimeImmutable('2026-12-14 00:05:00', new DateTimeZone('America/Los_Angeles')))->getTimestamp();
tc_assert(bakery_time_clock_week_monday(null, $mondayMorning) === '2026-12-14', 'Monday 12:05 AM Pacific starts the new week');
tc_assert(bakery_time_clock_week_label('2026-12-14', $mondayMorning) === 'This week', 'the new week is labelled This week');
tc_assert(bakery_time_clock_week_label('2026-12-07', $mondayMorning) === 'Previous week', 'the week that just ended is labelled Previous week');
date_default_timezone_set($zoneBefore);

echo "\n=== Live payroll cases ===\n";

$reviewIds = static function (PDO $db, int $now): array {
    return array_map(static function ($row) {
        return (int)($row['id'] ?? 0);
    }, bakery_time_clock_review($db, $now));
};
$personInWeek = static function (PDO $db, string $monday, int $userId, int $now): ?array {
    $week = bakery_time_clock_week($db, $monday, $now);
    foreach ($week['people'] as $person) {
        if ((int)$person['user_id'] === $userId) {
            return $person;
        }
    }
    return null;
};
$punchAudit = static function (PDO $db, int $id): array {
    $stmt = $db->prepare(
        'SELECT clock_in_at, clock_out_at, original_clock_in_at, original_clock_out_at, override_note, overridden_by_user_id
         FROM time_clock_punches WHERE id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};

$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);
$brendaNow = strtotime('2026-12-11 18:00:00');
$brendaIn = '2026-09-21 08:15:00';
$brendaId = $insertOpen($autoUser, $brendaIn);
$brendaHeld = bakery_time_clock_autoclose_stale($db, $brendaNow, false);
$brendaHeldIds = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, $brendaHeld['reported'] ?? []);
$brendaOpen = $loadPunch($brendaId);
tc_assert(($brendaOpen['clock_out_at'] ?? null) === null, 'a shift open since 21 Sep is not auto-closed without backfill');
tc_assert(in_array($brendaId, $brendaHeldIds, true), 'a shift open since 21 Sep is reported, not closed');
tc_assert(in_array($brendaId, $reviewIds($db, $brendaNow), true), 'the review lists the shift open since 21 Sep');
$brendaWeek = $personInWeek($db, '2026-09-21', $autoUser, $brendaNow);
$openMinutes = bakery_time_clock_minutes($brendaIn, null, $brendaNow);
tc_assert($openMinutes > 12 * 60, 'counting that open shift through December would be far more than 12 hours');
tc_assert(is_array($brendaWeek) && (int)$brendaWeek['minutes'] === 0, 'payroll does not count the September punch as weeks of hours');
tc_assert(!empty($brendaWeek['needs_review']) && !empty($brendaWeek['days_review']['2026-09-21']), 'that Monday says needs review');
$cashierClose = bakery_time_clock_review_close($db, $cashierId, 'cashier', $brendaId, $brendaNow);
tc_assert(empty($cashierClose['ok']) && ($cashierClose['error'] ?? '') === 'forbidden', 'a cashier cannot close a shift from the review');
$brendaClose = bakery_time_clock_review_close($db, $managerId, 'manager', $brendaId, $brendaNow);
tc_assert(!empty($brendaClose['ok']), 'a manager can close the September shift from the review');
$brendaSaved = $punchAudit($db, $brendaId);
tc_assert(($brendaSaved['clock_out_at'] ?? '') === '2026-09-21 16:15:00', 'review close uses clock in plus 8 hours, not now');
tc_assert(($brendaSaved['original_clock_in_at'] ?? '') === $brendaIn, 'review close keeps the original clock in');
tc_assert(($brendaSaved['original_clock_out_at'] ?? null) === null, 'review close keeps the original missing clock out');
tc_assert((int)($brendaSaved['overridden_by_user_id'] ?? 0) === $managerId, 'review close records the manager');
tc_assert(($brendaSaved['override_note'] ?? '') === bakery_time_clock_review_note(), 'review close records the review note');
tc_assert(!in_array($brendaId, $reviewIds($db, $brendaNow), true), 'the closed September shift leaves the review');
$brendaAfter = $personInWeek($db, '2026-09-21', $autoUser, $brendaNow);
tc_assert(is_array($brendaAfter) && (int)$brendaAfter['minutes'] === 480, 'after the manager close, payroll counts 8 hours');
$againReviewClose = bakery_time_clock_review_close($db, $managerId, 'manager', $brendaId, $brendaNow);
tc_assert(($againReviewClose['error'] ?? '') === 'not_open', 'closing an already closed shift is refused');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoOther]);
$saritaNow = strtotime('2026-12-11 10:00:00');
$saritaIn = '2026-12-10 05:09:00';
$saritaId = $insertOpen($autoOther, $saritaIn);
tc_assert(in_array($saritaId, $reviewIds($db, $saritaNow), true), 'the review lists a shift open since yesterday at 5:09 AM');
$saritaBefore = $personInWeek($db, '2026-12-07', $autoOther, $saritaNow);
$saritaRaw = bakery_time_clock_minutes($saritaIn, null, $saritaNow);
tc_assert($saritaRaw > 24 * 60, 'leaving yesterday 5:09 AM open until mid-morning is more than 24 hours');
tc_assert(is_array($saritaBefore) && (int)$saritaBefore['minutes'] === 0, 'payroll does not count that open shift as a day and a night');
tc_assert(!empty($saritaBefore['days_review']['2026-12-10']), 'Thursday says needs review while the punch is open');
$saritaAuto = bakery_time_clock_autoclose_stale($db, $saritaNow, false);
$saritaAutoIds = array_map(static function ($row) {
    return (int)($row['id'] ?? 0);
}, $saritaAuto['closed'] ?? []);
$saritaSaved = $loadPunch($saritaId);
tc_assert(in_array($saritaId, $saritaAutoIds, true), 'auto-close does close a shift open since yesterday 5:09 AM');
tc_assert(($saritaSaved['clock_out_at'] ?? '') === '2026-12-10 13:09:00', 'yesterday 5:09 AM with no activity closes at 1:09 PM, 8 hours');
tc_assert(($saritaSaved['override_note'] ?? '') === $systemNote, 'that close is the system estimate, not a manager');
$saritaAfter = $personInWeek($db, '2026-12-07', $autoOther, $saritaNow);
tc_assert(is_array($saritaAfter) && (int)$saritaAfter['minutes'] === 0, 'after auto-close, payroll still waits for Keep');
tc_assert(!empty($saritaAfter['days_review']['2026-12-10']), 'the auto-closed Thursday stays needs review until Keep');
tc_assert(in_array($saritaId, $reviewIds($db, $saritaNow), true), 'a same-day 8 hour auto-close stays on the review until Keep');
$saritaKeep = bakery_time_clock_review_keep($db, $managerId, 'manager', $saritaId);
tc_assert(!empty($saritaKeep['ok']), 'a manager can keep the auto-close estimate');
$saritaKept = $personInWeek($db, '2026-12-07', $autoOther, $saritaNow);
tc_assert(is_array($saritaKept) && (int)$saritaKept['minutes'] === 480, 'after Keep, payroll counts 8 hours on Thursday');
tc_assert(!in_array($saritaId, $reviewIds($db, $saritaNow), true), 'after Keep the auto-close leaves the review');

$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoUser]);
$rosaNow = strtotime('2026-12-11 10:00:00');
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$autoUser, '2026-12-07 06:00:00', '2026-12-08 06:00:00']);
$rosaLongId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$autoUser, '2026-12-09 22:00:00', '2026-12-10 06:00:00']);
$rosaNightId = (int)$db->lastInsertId();
bakery_time_clock_autoclose_stale($db, $rosaNow, false);
$rosaLong = $loadPunch($rosaLongId);
$rosaNight = $loadPunch($rosaNightId);
tc_assert(($rosaLong['clock_out_at'] ?? '') === '2026-12-08 06:00:00', 'auto-close does not change a shift already clocked out at 6 AM');
tc_assert(($rosaNight['clock_out_at'] ?? '') === '2026-12-10 06:00:00', 'auto-close does not change an 8 hour shift clocked out at 6 AM');
tc_assert(bakery_time_clock_flags($rosaLong, $rosaNow) === ['long', 'next_day'], 'a Monday 6 AM to Tuesday 6 AM punch is long and next morning');
tc_assert(bakery_time_clock_flags($rosaNight, $rosaNow) === ['next_day'], 'a 10 PM to 6 AM punch is next morning and not marked long');
tc_assert(in_array($rosaLongId, $reviewIds($db, $rosaNow), true) && in_array($rosaNightId, $reviewIds($db, $rosaNow), true), 'the review lists both next-morning clock-outs');
$rosaWeek = $personInWeek($db, '2026-12-07', $autoUser, $rosaNow);
tc_assert(bakery_time_clock_minutes('2026-12-07 06:00:00', '2026-12-08 06:00:00') === 1440, 'the raw Monday punch is 24 hours');
tc_assert(is_array($rosaWeek) && (int)$rosaWeek['minutes'] === 0, 'payroll does not total those next-morning punches');
tc_assert(!empty($rosaWeek['days_review']['2026-12-07']), 'Monday says needs review instead of 24 hours');
tc_assert((int)($rosaWeek['days']['2026-12-08'] ?? 0) === 0 && empty($rosaWeek['days_review']['2026-12-08']), 'Tuesday does not also show that 24 hours');
tc_assert(!empty($rosaWeek['days_review']['2026-12-10']), 'the 10 PM to 6 AM shift waits for a manager on Thursday morning');
tc_assert(empty($rosaWeek['days_review']['2026-12-09']), 'that night shift is not reviewed on Wednesday');
$rosaFix = bakery_time_clock_override(
    $db,
    $managerId,
    'manager',
    $rosaLongId,
    '2026-12-07T06:00',
    '2026-12-07T14:00',
    'Real out was 2 PM'
);
tc_assert(!empty($rosaFix['ok']), 'the manager can correct the 24 hour punch from the review');
$rosaFixed = $punchAudit($db, $rosaLongId);
tc_assert(($rosaFixed['original_clock_out_at'] ?? '') === '2026-12-08 06:00:00', 'the correction keeps the original 6 AM clock out');
tc_assert((int)($rosaFixed['overridden_by_user_id'] ?? 0) === $managerId, 'the correction records the manager');
$rosaMid = $personInWeek($db, '2026-12-07', $autoUser, $rosaNow);
tc_assert(is_array($rosaMid) && (int)$rosaMid['minutes'] === 480, 'Monday counts 8 hours after the manager saves 2 PM');
tc_assert(empty($rosaMid['days_review']['2026-12-07']), 'Monday no longer needs review');
tc_assert(!empty($rosaMid['needs_review']), 'the other next-morning shift still needs review');
tc_assert(!in_array($rosaLongId, $reviewIds($db, $rosaNow), true), 'the corrected 24 hour punch leaves the review');
tc_assert(in_array($rosaNightId, $reviewIds($db, $rosaNow), true), 'the 10 PM to 6 AM shift stays until that row is saved');
$rosaNightFix = bakery_time_clock_override(
    $db,
    $managerId,
    'manager',
    $rosaNightId,
    '2026-12-09T22:00',
    '2026-12-10T06:00',
    'Night shift'
);
tc_assert(!empty($rosaNightFix['ok']), 'the manager can keep the 10 PM to 6 AM times');
$rosaDone = $personInWeek($db, '2026-12-07', $autoUser, $rosaNow);
tc_assert(is_array($rosaDone) && (int)$rosaDone['minutes'] === 960, 'after both rows are saved, payroll counts 8 hours plus 8 hours');
tc_assert(empty($rosaDone['needs_review']), 'a saved next-morning shift is the manager decision and counts');
tc_assert(!in_array($rosaNightId, $reviewIds($db, $rosaNow), true), 'the saved night shift leaves the review');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);

echo "\n=== Manager edit while the shift is open ===\n";

$fullPunch = static function (PDO $db, int $id): array {
    $stmt = $db->prepare('SELECT * FROM time_clock_punches WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};
$rosaShape = [
    'clock_in_at' => '2026-12-07 06:05:00',
    'clock_out_at' => '2026-12-08 06:00:00',
    'original_clock_in_at' => '2026-12-07 06:00:00',
    'original_clock_out_at' => null,
    'override_note' => 'Clock in was 5 minutes late',
    'overridden_by_user_id' => $managerId,
    'overridden_at' => '2026-12-07 07:30:00',
];
tc_assert(!bakery_time_clock_manager_decided($rosaShape), 'a clock-in fix made while Rosa is on shift does not decide her 6 AM clock out the next day');
tc_assert(!bakery_time_clock_counts_for_payroll($rosaShape, $rosaNow), 'payroll does not count her 24 hours because of that earlier fix');
tc_assert(bakery_time_clock_review_includes($rosaShape, $rosaNow), 'her next-morning punch stays on the review');
tc_assert(bakery_time_clock_manager_decided(['overridden_at' => '2026-12-08 09:00:00'] + $rosaShape), 'a manager save after the clock out does decide it');
tc_assert(!bakery_time_clock_manager_decided(['clock_out_at' => null] + $rosaShape), 'an open punch is never manager-decided');

$liveIn = date('Y-m-d H:i:00', time() - 24 * 3600);
$liveId = $insertOpen($autoUser, $liveIn);
$liveFix = bakery_time_clock_override(
    $db,
    $managerId,
    'manager',
    $liveId,
    date('Y-m-d\TH:i', strtotime($liveIn) + 5 * 60),
    '',
    'Clock in was 5 minutes late'
);
tc_assert(!empty($liveFix['ok']), 'a manager can fix the clock in while the shift is open');
// The fixture moves the save back to one hour into the shift, when the manager made it.
$db->prepare('UPDATE time_clock_punches SET overridden_at = ? WHERE id = ?')
    ->execute([date('Y-m-d H:i:s', strtotime($liveIn) + 3600), $liveId]);
$liveLeave = date('Y-m-d H:i:s', strtotime($liveIn) + 24 * 3600);
$liveOut = bakery_time_clock_out($db, $autoUser, $liveLeave);
tc_assert(!empty($liveOut['ok']), 'Rosa clocks out the next morning with the leave time she typed');
$liveRow = $fullPunch($db, $liveId);
$liveNow = time();
tc_assert(($liveRow['clock_out_at'] ?? null) !== null && in_array('long', bakery_time_clock_flags($liveRow, $liveNow), true), 'her shift is closed and flagged as long');
tc_assert(!bakery_time_clock_manager_decided($liveRow), 'the earlier clock-in fix does not decide her own clock out');
tc_assert(!bakery_time_clock_counts_for_payroll($liveRow, $liveNow), 'payroll does not count the 24 hours');
tc_assert(in_array($liveId, $reviewIds($db, $liveNow), true), 'the review lists her shift');
$livePerson = $personInWeek($db, bakery_time_clock_week_monday(date('Y-m-d', strtotime($liveIn))), $autoUser, $liveNow);
tc_assert(is_array($livePerson) && (int)$livePerson['minutes'] === 0 && !empty($livePerson['needs_review']), 'her week says needs review instead of 24 hours');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);

echo "\n=== Keep these times ===\n";

$keepNow = strtotime('2026-12-11 10:00:00');
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$autoUser, '2026-12-09 22:00:17', '2026-12-10 06:00:43']);
$keepId = (int)$db->lastInsertId();
tc_assert(in_array($keepId, $reviewIds($db, $keepNow), true), 'a 10 PM to 6 AM shift is on the review before Keep');
$keepCashier = bakery_time_clock_review_keep($db, $cashierId, 'cashier', $keepId);
tc_assert(empty($keepCashier['ok']) && ($keepCashier['error'] ?? '') === 'forbidden', 'a cashier cannot keep the times');
tc_assert(($fullPunch($db, $keepId)['overridden_by_user_id'] ?? null) === null, 'the refused keep changes nothing');
$kept = bakery_time_clock_review_keep($db, $managerId, 'manager', $keepId);
tc_assert(!empty($kept['ok']), 'a manager can keep the times with one tap');
$keptRow = $fullPunch($db, $keepId);
tc_assert(($keptRow['clock_in_at'] ?? '') === '2026-12-09 22:00:17' && ($keptRow['clock_out_at'] ?? '') === '2026-12-10 06:00:43', 'Keep does not change the times, seconds included');
tc_assert(($keptRow['original_clock_in_at'] ?? '') === '2026-12-09 22:00:17' && ($keptRow['original_clock_out_at'] ?? '') === '2026-12-10 06:00:43', 'Keep records the original times');
tc_assert(($keptRow['override_note'] ?? '') === 'Kept as recorded', 'Keep records the fixed note');
tc_assert((int)($keptRow['overridden_by_user_id'] ?? 0) === $managerId && (string)($keptRow['overridden_at'] ?? '') !== '', 'Keep records who and when');
tc_assert(!in_array($keepId, $reviewIds($db, $keepNow), true), 'the kept shift leaves the review');
$keptPerson = $personInWeek($db, '2026-12-07', $autoUser, $keepNow);
tc_assert(is_array($keptPerson) && (int)$keptPerson['minutes'] === 480 && empty($keptPerson['needs_review']), 'payroll counts the kept 8 hours');
$keepOpenId = $insertOpen($autoOther, '2026-12-10 05:09:00');
$keepOpen = bakery_time_clock_review_keep($db, $managerId, 'manager', $keepOpenId);
tc_assert(($keepOpen['error'] ?? '') === 'not_open' && ($fullPunch($db, $keepOpenId)['clock_out_at'] ?? null) === null, 'Keep is refused on an open punch');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);

echo "\n=== Overlapping shifts ===\n";

$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$autoUser, '2026-12-08 08:00:00', '2026-12-08 16:00:00']);
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$autoUser, '2026-12-09 08:00:00', '2026-12-09 16:00:00']);
$overlapB = (int)$db->lastInsertId();
$overlapped = bakery_time_clock_override($db, $managerId, 'manager', $overlapB, '2026-12-08T15:00', '2026-12-09T16:00', 'Moved');
tc_assert(empty($overlapped['ok']) && ($overlapped['error'] ?? '') === 'overlap', 'a save that overlaps another shift for the same person is refused');
$overlapRow = $fullPunch($db, $overlapB);
tc_assert(($overlapRow['clock_in_at'] ?? '') === '2026-12-09 08:00:00' && ($overlapRow['overridden_by_user_id'] ?? null) === null, 'the refused save changes nothing');
$touching = bakery_time_clock_override($db, $managerId, 'manager', $overlapB, '2026-12-08T16:00', '2026-12-08T20:00', 'Evening shift');
tc_assert(!empty($touching['ok']), 'a shift that starts when the other ends is not an overlap');
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$autoOther, '2026-12-09 22:00:00', '2026-12-10 05:00:00']);
$beforeOpen = (int)$db->lastInsertId();
$insertOpen($autoOther, '2026-12-10 06:00:00');
$intoOpen = bakery_time_clock_override($db, $managerId, 'manager', $beforeOpen, '2026-12-09T22:00', '2026-12-10T07:00', 'Late out');
tc_assert(($intoOpen['error'] ?? '') === 'overlap', 'a clock out moved into the open shift is refused');
$meetsNext = bakery_time_clock_override($db, $managerId, 'manager', $beforeOpen, '2026-12-09T22:00', '2026-12-10T06:00', 'Out at 6');
tc_assert(!empty($meetsNext['ok']), 'a clock out that meets the next clock in saves');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);

echo "\n=== Close shift keeps seconds and never replaces a real clock out ===\n";

$secondsId = $insertOpen($autoOther, '2026-12-01 05:09:37');
$secondsClose = bakery_time_clock_review_close($db, $managerId, 'manager', $secondsId, strtotime('2026-12-11 10:00:00'));
tc_assert(!empty($secondsClose['ok']), 'Close shift saves');
$secondsRow = $fullPunch($db, $secondsId);
tc_assert(($secondsRow['clock_in_at'] ?? '') === '2026-12-01 05:09:37', 'Close shift keeps the seconds of the clock in');
tc_assert(($secondsRow['clock_out_at'] ?? '') === '2026-12-01 13:09:37', 'Close shift sets clock in plus 8 hours to the second');
$racedIn = date('Y-m-d H:i:s', time() - 16 * 3600);
$racedId = $insertOpen($autoOther, $racedIn);
$racedLeave = date('Y-m-d H:i:s', strtotime($racedIn) + 8 * 3600);
$racedOut = bakery_time_clock_out($db, $autoOther, $racedLeave);
tc_assert(!empty($racedOut['ok']), 'the person clocks out first');
$racedBefore = $fullPunch($db, $racedId);
$raced = bakery_time_clock_save_punch(
    $db,
    $managerId,
    'manager',
    $racedId,
    (string)$racedBefore['clock_in_at'],
    date('Y-m-d H:i:s', strtotime((string)$racedBefore['clock_in_at']) + 8 * 3600),
    bakery_time_clock_review_note(),
    'close'
);
tc_assert(($raced['error'] ?? '') === 'not_open', 'the close write refuses a shift that is no longer open');
tc_assert(($fullPunch($db, $racedId)['clock_out_at'] ?? '') === ($racedBefore['clock_out_at'] ?? 'x'), 'the real clock out stays');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);

$clockPage = (string)file_get_contents($root . '/time_clock.php');
$clockSrc = (string)file_get_contents($root . '/includes/time_clock.php');
$boardAt = strpos($clockPage, 'if ($canSeeBoard)');
$punchAt = strpos($clockPage, 'time-clock__punch');
$reviewAt = strpos($clockPage, 'time_clock.review_title');
tc_assert($punchAt !== false && $boardAt !== false && $punchAt < $boardAt, 'the punch button stays above the manager review');
tc_assert($reviewAt !== false && $reviewAt > $boardAt, 'punch review is on the time clock page for managers');
tc_assert(strpos($clockPage, 'value="review_close"') !== false, 'an open punch can be closed from the review');
tc_assert(strpos($clockPage, 'value="review_keep"') !== false && strpos($clockPage, "bakery_t('time_clock.review_keep')") !== false, 'a closed review row has Keep these times');
tc_assert(strpos($clockPage, 'bakery_time_clock_review_keep(') !== false && strpos($clockPage, "\$action === 'review_keep'") !== false, 'Keep posts through the shared audited save');
tc_assert(strpos($clockPage, "'overlap' => 'time_clock.review_overlap'") !== false, 'an overlapping save shows its own message');
tc_assert(strpos($clockPage, 'time_clock.needs_review') !== false, 'payroll days can say needs review');
tc_assert(strpos($clockPage, 'bakery_time_clock_week_label') !== false, 'the week heading uses this week, previous week, or the dates');
tc_assert(strpos($clockPage, 'bakery_time_clock_autoclose_stale') === false, 'opening the time clock still does not auto-close punches');
$reviewFn = strpos($clockSrc, 'function bakery_time_clock_review(');
$closeFn = strpos($clockSrc, 'function bakery_time_clock_review_close(');
$reviewBody = ($reviewFn !== false && $closeFn !== false && $closeFn > $reviewFn)
    ? substr($clockSrc, $reviewFn, $closeFn - $reviewFn)
    : '';
tc_assert($reviewBody !== '' && strpos($reviewBody, 'bakery_time_clock_autoclose_stale') === false, 'building the review list does not auto-close punches');
$clockCss = (string)file_get_contents($root . '/css/time_clock.css');
tc_assert(strpos($clockCss, 'time-clock--manager') !== false, 'managers get a wide time clock layout');
tc_assert(strpos($clockCss, 'font-size: max(1rem, 1em)') !== false, 'time fields stay at least 16px');
tc_assert(strpos($clockCss, '.time-clock__punch') !== false, 'the punch button styles stay on the page');

echo "\n=== Leave time, payroll CSV, and 12 hour stale clock-out ===\n";

$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);
$leaveNow = strtotime('2026-12-16 16:00:00');
$leaveId = $insertOpen($autoUser, '2026-12-15 06:00:00');
$silentNow = bakery_time_clock_out($db, $autoUser, null, $leaveNow);
tc_assert(empty($silentNow['ok']) && ($silentNow['error'] ?? '') === 'leave_time_required', 'a punch open since yesterday 06:00 will not clock out at now');
tc_assert(($fullPunch($db, $leaveId)['clock_out_at'] ?? null) === null, 'the refused clock-out leaves the punch open');
$typedLeave = bakery_time_clock_out($db, $autoUser, '2026-12-15 14:30:00', $leaveNow);
tc_assert(!empty($typedLeave['ok']), 'clocking out with left at 14:30 saves');
$leaveRow = $fullPunch($db, $leaveId);
tc_assert(($leaveRow['clock_out_at'] ?? '') === '2026-12-15 14:30:00', 'left at 14:30 stores 14:30, not now');
tc_assert(($leaveRow['clock_out_at'] ?? '') !== '2026-12-16 16:00:00', 'the stale punch does not store the current time');
tc_assert(($leaveRow['override_note'] ?? '') === bakery_time_clock_staff_leave_note(), 'the leave time is marked needs review');
tc_assert(($leaveRow['overridden_by_user_id'] ?? null) === null, 'the staff leave time is not a manager decision');
$leaveFlags = bakery_time_clock_flags($leaveRow, $leaveNow);
tc_assert(in_array('estimated', $leaveFlags, true), 'the leave-time punch is flagged estimated');
tc_assert(!bakery_time_clock_counts_for_payroll($leaveRow, $leaveNow), 'the leave-time punch waits for a manager');
tc_assert(in_array($leaveId, $reviewIds($db, $leaveNow), true), 'the leave-time punch is on the review list');

$nightLabelNow = strtotime('2026-12-16 02:00:00');
tc_assert(
    !bakery_time_clock_needs_leave_time(['clock_in_at' => '2026-12-15 22:00:00', 'clock_out_at' => null], $nightLabelNow),
    'a 22:00 clock-in is not stale at 02:00'
);
tc_assert(
    !bakery_time_clock_is_earlier_open(['clock_in_at' => '2026-12-15 22:00:00'], $nightLabelNow),
    'a 22:00 clock-in is not an earlier operating day at 02:00'
);

$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoUser]);
$missingColsNow = strtotime('2026-12-16 16:00:00');
$missingColsId = $insertOpen($autoUser, '2026-12-15 06:00:00');
$db->exec('ALTER TABLE time_clock_punches DROP COLUMN override_note');
tc_assert(!bakery_time_clock_overrides_ready($db), 'the test can hide the review columns');
$missingColsOut = bakery_time_clock_out($db, $autoUser, '2026-12-15 14:30:00', $missingColsNow);
$missingColsStmt = $db->prepare('SELECT clock_out_at FROM time_clock_punches WHERE id = ?');
$missingColsStmt->execute([$missingColsId]);
$missingColsClockOut = $missingColsStmt->fetchColumn();
tc_assert(
    empty($missingColsOut['ok']) && ($missingColsOut['error'] ?? '') === 'not_ready',
    'a stale leave time returns not_ready when the review columns are missing'
);
tc_assert(
    $missingColsClockOut === null || $missingColsClockOut === false || $missingColsClockOut === '',
    'the punch stays open when a leave time cannot be marked for review'
);
foreach (bakery_parse_sql_file($root . '/database/schema/092_time_clock_overrides.sql') as $statement) {
    bakery_hosted_migration_exec_statement($db, $statement);
}
tc_assert(bakery_time_clock_overrides_ready($db), 'the review columns are restored after the missing-column check');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$autoUser]);

$csvUser = $autoOther;
$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?, ?, ?)')->execute([$autoUser, $csvUser, $driverId, $managerId]);
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$csvUser, '2026-12-14 08:00:00', '2026-12-14 16:00:00']);
$csvAutoId = $insertOpen($csvUser, '2026-12-15 06:00:00');
bakery_time_clock_autoclose_stale($db, strtotime('2026-12-16 10:00:00'), false);
$leaveId = $insertOpen($autoUser, '2026-12-16 06:00:00');
$leaveSave = bakery_time_clock_out($db, $autoUser, '2026-12-16 14:30:00', strtotime('2026-12-17 10:00:00'));
tc_assert(!empty($leaveSave['ok']), 'the fixture week includes a staff leave-time punch');
$db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at, clock_out_at) VALUES (?, ?, ?)')
    ->execute([$driverId, '2026-12-13 22:00:00', '2026-12-14 06:00:00']);
$csvOpenId = $insertOpen($managerId, '2026-12-16 08:00:00');
$csvNow = strtotime('2026-12-16 10:00:00');
$csvBefore = bakery_time_clock_payroll_csv($db, 'manager', '2026-12-14', $csvNow);
tc_assert((int)$csvBefore['status'] === 200, 'a manager can download the weekly payroll CSV');
$csvAuto = $fullPunch($db, $csvAutoId);
tc_assert(($csvAuto['clock_out_at'] ?? '') === '2026-12-15 14:00:00', 'the Tuesday punch auto-closes at 8 hours');
$csvRows = static function (string $body): array {
    $rows = [];
    foreach (preg_split("/\r\n|\n|\r/", $body) as $line) {
        if ($line === '') {
            continue;
        }
        $cols = str_getcsv($line);
        $first = (string)($cols[0] ?? '');
        if ($first === 'time_clock.csv_person' || $first === 'Person' || $first === 'Persona') {
            continue;
        }
        if ($first === 'time_clock.csv_total' || $first === 'Total hours' || $first === 'Horas totales') {
            continue;
        }
        if ($first === 'time_clock.csv_unreviewed' || $first === 'Unreviewed estimates' || $first === 'Estimados sin revisar') {
            continue;
        }
        $rows[] = $cols;
    }
    return $rows;
};
$csvFind = static function (array $rows, string $inAt): ?array {
    foreach ($rows as $row) {
        if (($row[3] ?? '') === $inAt) {
            return $row;
        }
    }
    return null;
};
$csvTotal = static function (string $body): string {
    foreach (preg_split("/\r\n|\n|\r/", $body) as $line) {
        if (str_starts_with($line, 'time_clock.csv_total,') || str_starts_with($line, 'Total hours,') || str_starts_with($line, 'Horas totales,')) {
            $cols = str_getcsv($line);
            return (string)($cols[5] ?? '');
        }
    }
    return '';
};
$csvUnreviewed = static function (string $body): string {
    foreach (preg_split("/\r\n|\n|\r/", $body) as $line) {
        if (str_starts_with($line, 'time_clock.csv_unreviewed,') || str_starts_with($line, 'Unreviewed estimates,') || str_starts_with($line, 'Estimados sin revisar,')) {
            $cols = str_getcsv($line);
            return (string)($cols[5] ?? '');
        }
    }
    return '';
};
$beforeRows = $csvRows($csvBefore['body']);
tc_assert(count($beforeRows) === 5, 'the fixture week CSV has 5 data rows, got ' . count($beforeRows));
$mondayRow = $csvFind($beforeRows, '2026-12-14 08:00:00');
tc_assert(is_array($mondayRow) && ($mondayRow[5] ?? '') === '8.00' && ($mondayRow[6] ?? '') === '', 'the Monday 08-16 row is 8.00 hours with no flags');
$tuesdayRow = $csvFind($beforeRows, '2026-12-15 06:00:00');
tc_assert(is_array($tuesdayRow) && ($tuesdayRow[5] ?? 'x') === '', 'the auto-closed Tuesday row has an empty Hours cell before Keep');
tc_assert(is_array($tuesdayRow) && str_contains((string)($tuesdayRow[6] ?? ''), bakery_t('time_clock.needs_review')) && (str_contains((string)($tuesdayRow[6] ?? ''), 'estimated') || str_contains((string)($tuesdayRow[6] ?? ''), 'estimado') || str_contains((string)($tuesdayRow[6] ?? ''), 'time_clock.flag_estimated')), 'the auto-closed Tuesday row is flagged Needs review and estimated before Keep');
$leaveRowCsv = $csvFind($beforeRows, '2026-12-16 06:00:00');
tc_assert(is_array($leaveRowCsv) && ($leaveRowCsv[4] ?? '') === '2026-12-16 14:30:00' && ($leaveRowCsv[5] ?? 'x') === '', 'the staff leave-time row stores 14:30 and is left out of hours');
tc_assert(is_array($leaveRowCsv) && str_contains((string)($leaveRowCsv[6] ?? ''), bakery_t('time_clock.needs_review')), 'the staff leave-time row is flagged');
$sundayRow = $csvFind($beforeRows, '2026-12-13 22:00:00');
tc_assert(is_array($sundayRow) && ($sundayRow[2] ?? '') === '2026-12-14', 'a Sunday 22:00 punch lands on Monday of the operating week');
$openRow = $csvFind($beforeRows, '2026-12-16 08:00:00');
tc_assert(is_array($openRow) && ($openRow[5] ?? 'x') === '' && str_contains((string)($openRow[6] ?? ''), bakery_t('time_clock.still_in')), 'an open punch has empty Hours and a still clocked in flag');
tc_assert($csvTotal($csvBefore['body']) === '8.00', 'before Keep the CSV total is 8.00 hours');
tc_assert($csvUnreviewed($csvBefore['body']) === '4', 'before Keep the CSV counts 4 punches left out of the total');
$csvKeep = bakery_time_clock_review_keep($db, $managerId, 'manager', $csvAutoId);
tc_assert(!empty($csvKeep['ok']), 'Keep accepts the auto-closed estimate');
$csvAfter = bakery_time_clock_payroll_csv($db, 'manager', '2026-12-14', $csvNow);
$afterRows = $csvRows($csvAfter['body']);
$tuesdayKept = $csvFind($afterRows, '2026-12-15 06:00:00');
tc_assert(is_array($tuesdayKept) && ($tuesdayKept[5] ?? '') === '8.00', 'after Keep the Tuesday row is 8.00 hours');
tc_assert(is_array($tuesdayKept) && str_contains((string)($tuesdayKept[6] ?? ''), 'Clock Manager'), 'after Keep the Tuesday row names the manager who kept it');
tc_assert($csvTotal($csvAfter['body']) === '16.00', 'after Keep the CSV total is 16.00 hours');
tc_assert($csvUnreviewed($csvAfter['body']) === '3', 'after Keep the unreviewed count is 3');
tc_assert(($fullPunch($db, $csvOpenId)['clock_out_at'] ?? null) === null, 'the open fixture punch stays open');
$db->prepare('DELETE FROM time_clock_punches WHERE user_id = ?')->execute([$managerId]);
$csvCashier = bakery_time_clock_payroll_csv($db, 'cashier', '2026-12-14');
tc_assert((int)$csvCashier['status'] === 403 && $csvCashier['body'] === '', 'a cashier cannot download the payroll CSV');
$csvBaker = bakery_time_clock_payroll_csv($db, 'baker', '2026-12-14');
tc_assert((int)$csvBaker['status'] === 403, 'a baker cannot download the payroll CSV');
tc_assert(strpos($clockPage, "export=csv") !== false, 'the manager week links the payroll CSV');
tc_assert(strpos($clockPage, 'http_response_code') !== false && strpos($clockPage, "=== 'csv'") !== false, 'the page returns 403 for a non-manager CSV request');

$httpGet = static function (string $url, string $cookie = '', string $body = ''): array {
    $headers = "Accept: */*\r\n";
    if ($cookie !== '') {
        $headers .= 'Cookie: ' . $cookie . "\r\n";
    }
    $method = $body !== '' ? 'POST' : 'GET';
    if ($body !== '') {
        $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => $headers,
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 8,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    $cookieOut = $cookie;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int)$m[1];
        }
        if (stripos($line, 'Set-Cookie:') === 0) {
            $pair = trim(explode(';', substr($line, 11), 2)[0]);
            $name = explode('=', $pair, 2)[0];
            $parts = [];
            foreach (array_filter(explode('; ', $cookieOut)) as $existing) {
                if (stripos($existing, $name . '=') !== 0) {
                    $parts[] = $existing;
                }
            }
            $parts[] = $pair;
            $cookieOut = implode('; ', $parts);
        }
    }
    return ['status' => $status, 'body' => is_string($raw) ? $raw : '', 'cookie' => $cookieOut];
};
$serverProc = proc_open(
    'exec "' . PHP_BINARY . '" -S 127.0.0.1:8127 -t ' . escapeshellarg($root),
    [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/bakery-clock-server-out.log', 'w'], 2 => ['file', sys_get_temp_dir() . '/bakery-clock-server-err.log', 'w']],
    $pipes,
    $root
);
$httpReady = false;
if (is_resource($serverProc)) {
    for ($i = 0; $i < 20; $i++) {
        $probe = $httpGet('http://127.0.0.1:8127/login.php');
        if ($probe['status'] > 0) {
            $httpReady = true;
            break;
        }
        usleep(100000);
    }
}
tc_assert($httpReady, 'the local time clock server starts for the CSV permission check');
if ($httpReady) {
    $loginPage = $httpGet('http://127.0.0.1:8127/login.php');
    $csrf = '';
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $loginPage['body'], $m)) {
        $csrf = $m[1];
    }
    $cashierLogin = $httpGet(
        'http://127.0.0.1:8127/login.php',
        $loginPage['cookie'],
        http_build_query(['csrf_token' => $csrf, 'code' => '6161', 'next' => '/time_clock.php'])
    );
    $cashierCsv = $httpGet('http://127.0.0.1:8127/time_clock.php?export=csv&week=2026-12-14', $cashierLogin['cookie']);
    tc_assert($cashierCsv['status'] === 403, 'a cashier GET of the payroll CSV is 403');
    $managerPage = $httpGet('http://127.0.0.1:8127/login.php');
    $managerCsrf = '';
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $managerPage['body'], $m)) {
        $managerCsrf = $m[1];
    }
    $managerLogin = $httpGet(
        'http://127.0.0.1:8127/login.php',
        $managerPage['cookie'],
        http_build_query(['csrf_token' => $managerCsrf, 'code' => '6162', 'next' => '/time_clock.php'])
    );
    $managerCsv = $httpGet('http://127.0.0.1:8127/time_clock.php?export=csv&week=2026-12-14', $managerLogin['cookie']);
    tc_assert($managerCsv['status'] === 200, 'a manager GET of the payroll CSV is 200');
    tc_assert(strpos($managerCsv['body'], 'time_clock.csv_total') !== false || strpos($managerCsv['body'], 'Total hours') !== false || strpos($managerCsv['body'], 'Horas totales') !== false, 'the manager CSV includes the hours total line');
}
if (is_resource($serverProc)) {
    $status = proc_get_status($serverProc);
    if (!empty($status['pid'])) {
        proc_terminate($serverProc);
    }
    proc_close($serverProc);
}
tc_assert(strpos($clockPage, 'name="leave_at"') !== false, 'a stale clock-out asks when they left');
tc_assert(strpos($clockSrc, 'leave_time_required') !== false, 'clock out refuses to record now for a stale punch');
tc_assert(strpos($clockPage, 'bakery_time_clock_punches_for_operating_day') !== false, 'today punches use the operating day');
tc_assert(strpos($clockPage, 'bakery_time_clock_board_day') !== false, 'the manager board asks for the operating day');
tc_assert(BAKERY_TIME_CLOCK_LONG_SHIFT_HOURS === 12, 'the long-shift constant is 12 hours');
require_once $root . '/includes/morning_brief.php';
tc_assert(BAKERY_MORNING_BRIEF_LONG_SHIFT_HOURS === BAKERY_TIME_CLOCK_LONG_SHIFT_HOURS, 'the morning brief uses the time clock long-shift constant');
tc_assert(!bakery_time_clock_shift_is_long(12 * 3600), 'an exactly 12 hour shift is not long');
tc_assert(bakery_time_clock_shift_is_long(12 * 3600 + 1), 'a shift one second past 12 hours is long');
tc_assert(!in_array('long', bakery_time_clock_flags(['clock_in_at' => '2026-12-14 06:00:00', 'clock_out_at' => '2026-12-14 18:00:00']), true), 'a closed 12 hour shift is not flagged long');
tc_assert(strpos($clockSrc, 'function bakery_time_clock_fallback_strings') !== false, 'the clock keeps the English and Spanish fallbacks');
tc_assert(strpos($clockSrc, 'function bakery_time_clock_t(') !== false, 'missing clock strings go through the fallback translator');
tc_assert(strpos($clockPage, "bakery_time_clock_t('time_clock.review_help_held')") !== false, 'the review help uses the new held-hours key');
tc_assert(strpos($clockPage, "bakery_t('time_clock.review_help')") === false, 'the page does not reuse the existing review_help key');
tc_assert(strpos($clockPage, "bakery_time_clock_t('time_clock.when_left')") !== false, 'the leave-time form uses the fallback translator');
tc_assert(strpos($clockSrc, "\$markReview && !bakery_time_clock_overrides_ready") !== false, 'a stale leave time is refused when the review columns are missing');
tc_assert(
    strpos($clockSrc, "if (\$markReview && !bakery_time_clock_overrides_ready(\$db)) {\n        return ['ok' => false, 'error' => 'not_ready'];") !== false,
    'missing review columns return not_ready before a stale punch is closed'
);
$_SESSION['locale'] = 'es';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}
tc_assert(bakery_time_clock_t('time_clock.when_left') === '¿A qué hora saliste?', 'Spanish leave-time label is a sentence, not the key');
tc_assert(bakery_time_clock_t('time_clock.leave_save') === 'Guardar hora de salida', 'Spanish save leave time is a sentence, not the key');
tc_assert(bakery_time_clock_t('time_clock.export_csv') === 'Descargar nómina de la semana', 'Spanish payroll CSV label is a sentence, not the key');
tc_assert(strpos(bakery_time_clock_t('time_clock.when_left'), 'time_clock.') === false, 'a missing clock key does not stay on screen as the key');
tc_assert(strpos(bakery_time_clock_t('time_clock.review_help_held'), 'time_clock.') === false, 'held review help is a sentence, not the key');
$_SESSION['locale'] = 'en';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}
tc_assert(bakery_time_clock_t('time_clock.when_left') === 'When did you leave?', 'English leave-time label is a sentence, not the key');
tc_assert(bakery_time_clock_t('time_clock.review_help_held') !== bakery_t('time_clock.review_help'), 'held review help is not the existing review_help sentence');
$fallbackPacks = bakery_time_clock_fallback_strings();
tc_assert(isset($fallbackPacks['en']['time_clock.review_help_held'], $fallbackPacks['es']['time_clock.review_help_held']), 'held review help has English and Spanish fallbacks');
foreach (['en', 'es'] as $fallbackLocale) {
    $_SESSION['locale'] = $fallbackLocale;
    if (function_exists('bakery_locale')) {
        bakery_locale(true);
    }
    foreach (array_keys($fallbackPacks[$fallbackLocale]) as $fallbackKey) {
        $shown = bakery_time_clock_t($fallbackKey);
        tc_assert(
            $shown !== $fallbackKey && strpos($shown, 'time_clock.') === false,
            $fallbackLocale . ' fallback for ' . $fallbackKey . ' is a sentence, not the key'
        );
        tc_assert(
            bakery_t($fallbackKey) === $fallbackKey,
            $fallbackKey . ' is still absent from the lang catalog'
        );
    }
}
$_SESSION['locale'] = 'en';
if (function_exists('bakery_locale')) {
    bakery_locale(true);
}

$db->prepare('DELETE FROM time_clock_punches WHERE user_id IN (?, ?)')->execute([$autoUser, $autoOther]);

echo $failed === 0
    ? "Time clock tests passed ({$passed})\n"
    : "Time clock tests finished with {$failed} failure(s), {$passed} pass(es)\n";
exit($failed === 0 ? 0 : 1);
