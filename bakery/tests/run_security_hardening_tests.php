<?php
/**
 * Hardening checks from the December 2026 private review (claim #285).
 * Details of what was found went to the owner, not into this public repo.
 *
 * Run: php tests/run_security_hardening_tests.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/test_target_guard.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/customer_portal.php';

if (!IS_LOCAL) {
    fwrite(STDERR, "Refusing: tests must run with APP_ENV=local\n");
    exit(1);
}

$db = check_mysql_connection();
bakery_assert_local_test_target($db);

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $msg) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $msg . "\n";
    $ok ? $pass++ : $fail++;
};
$src = static fn (string $rel): string => (string)file_get_contents($root . '/' . $rel);

// 1. No staff code lives in this repository's runtime code or docs.
$savedEnv = getenv('SFB_AGENT_ADMIN_CODE');
putenv('SFB_AGENT_ADMIN_CODE');
unset($_ENV['SFB_AGENT_ADMIN_CODE']);
require_once $root . '/includes/sfb_agent.php';
$assert(!defined('BAKERY_SFB_AGENT_CODE_DEFAULT'), 'the SF Baker agent admin has no built-in code');
$assert(bakery_sfb_agent_preferred_code() === '', 'with SFB_AGENT_ADMIN_CODE unset there is no preferred admin code');
$picked = bakery_sfb_agent_allocate_staff_code($db, '', 'nobody@example.invalid');
$assert(preg_match('/^\d{4}$/', $picked) === 1, 'an admin code is picked at random when none is configured');
if ($savedEnv !== false) {
    putenv('SFB_AGENT_ADMIN_CODE=' . $savedEnv);
}
$codeInDocs = [];
foreach (array_merge(glob($root . '/docs/*.md') ?: [], glob($root . '/docs/*/*.md') ?: []) as $doc) {
    foreach (preg_split("/\r\n|\n|\r/", (string)file_get_contents($doc)) ?: [] as $i => $line) {
        if (preg_match('/SFAdmin[^\n]{0,80}\bcode\W{0,3}\d{4}\b/i', $line)) {
            $codeInDocs[] = basename($doc) . ':' . ($i + 1);
        }
    }
}
$assert($codeInDocs === [], 'no doc prints the agent admin code (' . implode(', ', $codeInDocs) . ')');

// 2. Portal sign-in needs the phone as well as the code.
$assert(!function_exists('bakery_portal_login_by_code'), 'there is no code-only portal sign-in');
$login = $src('customer_login.php');
$assert(strpos($login, 'bakery_portal_login($db, $phone, $code)') !== false, 'the sign-in page signs in with phone and code');
$assert(strpos($login, '<input type="tel" id="phone" name="phone" required') !== false, 'the phone field is shown and required for sign-in');

// 3. Pages keyed by a sequential purchase id show it only to its buyer.
$assert(strpos($src('sfb_offerings.php'), 'WHERE purchase_id = ? AND buyer_customer_id = ?') !== false, 'a gift certificate code is shown only to its buyer');
$assert(strpos($src('starter.php'), "(\$customerId <= 0 || (int)\$orderSummary['customer_id'] !== \$customerId)") !== false, 'a starter-jar order summary needs its signed-in buyer');

// 4. Database text never reaches a browser; words meant for people still do.
$plain = bakery_error_message_for_display(new Exception('Photo is too large.'), 'hardening test');
$assert($plain === 'Photo is too large.', 'a plain validation message is shown as written');
$sql = bakery_error_message_for_display(new PDOException('SQLSTATE[42S22]: Unknown column x'), 'hardening test');
$assert(strpos($sql, 'error_id') !== false, 'a database error is logged and answered with an error id');
foreach (['upload_driver_photo.php', 'upload_product_photo.php', 'upload_shop_photo.php'] as $page) {
    $assert(strpos($src($page), "'error' => \$e->getMessage()") === false, "$page does not send raw exception text");
}
$api = $src('customer_portal_api.php');
$assert(strpos($api, '!($e instanceof PDOException)') !== false, 'the portal API never shows a PDOException message');

// 5. A driver's closeout scope comes from the account, never from a cookie.
$closeout = $src('route_closeout.php');
$assert(strpos($closeout, 'bakery_get_selected_driver_id') === false, 'route closeout ignores the remembered-driver cookie');
$assert(strpos($closeout, "if (\$isDriverOnly) {\n    // A driver sees only their own route") !== false
    || strpos($closeout, "if (\$isDriverOnly) {\r\n    // A driver sees only their own route") !== false, 'a driver with no linked route sees no other routes');

// 6. Sessions: a replaced record works for a grace window, then never again.
$now = time();
$assert(!bakery_session_record_is_stale([], $now), 'a current session record is not stale');
$assert(!bakery_session_record_is_stale(['bakery_replaced_at' => $now - 60], $now), 'a record replaced a minute ago still serves requests in flight');
$assert(bakery_session_record_is_stale(['bakery_replaced_at' => $now - bakery_session_replaced_grace() - 1], $now), 'a record replaced longer ago than the grace window is stale');
$config = $src('includes/config.php');
$assert(strpos($config, "\$_SESSION['bakery_replaced_at'] = time();") !== false && strpos($config, 'session_regenerate_id(false);') > strpos($config, "\$_SESSION['bakery_replaced_at'] = time();"), 'rotation stamps the old record before the new id takes over');
$assert(strpos($config, 'Strict-Transport-Security: max-age=31536000') !== false, 'HTTPS responses send HSTS outside local mode');

// 7. Sign-in throttle: IPv6 counts by /64.
$assert(bakery_login_throttle_bucket('2001:db8:1:2:aaaa::1') === bakery_login_throttle_bucket('2001:db8:1:2:ffff:1:2:3'), 'two addresses in one IPv6 /64 share a throttle bucket');
$assert(bakery_login_throttle_bucket('2001:db8:1:3::1') !== bakery_login_throttle_bucket('2001:db8:1:2::1'), 'another /64 is another bucket');
$assert(bakery_login_throttle_bucket('203.0.113.7') === '203.0.113.7', 'IPv4 is throttled per address as before');

// 8. Host surface.
$ht = $src('.htaccess');
$assert(strpos($ht, '<FilesMatch "^\.">') !== false, 'dotfiles are never served');
$assert(strpos($ht, 'oauth_tokens\.json') !== false, 'the OAuth token file is never served');
$assert(strpos($ht, 'RewriteRule ^(scripts|tests|docs|database|tools)(/|$) - [F,L]') !== false, 'tooling folders are not web paths');
$assert(strpos($ht, 'health_local') !== false, 'the local health page is denied on hosts');
$loginSrc = $src('login.php');
$assert(strpos($loginSrc, "bakery_t('env.staging_db'") !== false && strpos($loginSrc, "'host' =>") === false, 'the signed-out Staging banner names the database but never its host');
$smokeSrc = $src('scripts/ci_stage_deploy.py');
$assert(strpos($smokeSrc, '"bakerysoftware"') !== false, 'the deploy smoke check still finds the Staging database name on the login page');
$assert(strpos($src('includes/schema_inventory.php'), 'bakery_schema_inventory_cache_read($forceRefresh ? 20 : 900)') !== false, 'a public forced schema refresh builds at most every 20 seconds');

// 9. Inbound text media: credentials go only to Twilio over HTTPS; ids stay file-safe.
require_once $root . '/includes/text_comms_media.php';
unset($GLOBALS['bakery_twilio_media_fetch']);
$assert(bakery_text_media_fetch('http://api.twilio.com/2010-04-01/x') === null, 'plain-HTTP media URLs are refused before any request');
$assert(bakery_text_media_fetch('https://evil.example/media/1') === null, 'non-Twilio media URLs are refused before any request');
$stored = bakery_text_media_store('../../MMsafe1', 0, 'https://api.twilio.com/m/1', ['x', 'image/jpeg']);
$assert(is_array($stored) && strpos((string)$stored['path'], '..') === false && strpos((string)$stored['path'], 'MMsafe1-0-') !== false, 'a message id is reduced to letters and digits before it names a file');
if (is_array($stored) && !empty($stored['path'])) {
    @unlink($root . '/' . $stored['path']);
}

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
