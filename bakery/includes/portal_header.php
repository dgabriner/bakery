<?php

if (!defined('ACCESS_ALLOWED')) {

    die('Direct access not permitted');

}

if (!function_exists('bakery_portal_phone_digits')) {
    function bakery_portal_phone_digits(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?: '';
    }
}

if (!function_exists('bakery_portal_phone_href')) {
    function bakery_portal_phone_href(string $phone): string
    {
        $digits = bakery_portal_phone_digits($phone);
        if (strlen($digits) < 10) {
            return '';
        }
        if (strlen($digits) === 10) {
            $digits = '1' . $digits;
        }
        return '+' . $digits;
    }
}

if (!function_exists('bakery_portal_read_phone_setting')) {
    function bakery_portal_read_phone_setting(string $overrideKey, string $constant, string $envName): string
    {
        if (array_key_exists($overrideKey, $GLOBALS)) {
            return trim((string)$GLOBALS[$overrideKey]);
        }
        if (defined($constant)) {
            return trim((string)constant($constant));
        }
        $raw = $_ENV[$envName] ?? getenv($envName);
        return is_string($raw) ? trim($raw) : '';
    }
}

/**
 * Staffed bakery line for Call. Empty when BAKERY_STAFF_PHONE is not set.
 * Tests may set $GLOBALS['bakery_portal_staff_phone_override'].
 */
if (!function_exists('bakery_portal_staff_phone')) {
    function bakery_portal_staff_phone(): string
    {
        $raw = bakery_portal_read_phone_setting(
            'bakery_portal_staff_phone_override',
            'BAKERY_STAFF_PHONE',
            'BAKERY_STAFF_PHONE'
        );
        return bakery_portal_phone_href($raw) !== '' ? $raw : '';
    }
}

/**
 * Texting number. Empty when Twilio has no from-number.
 * Tests may set $GLOBALS['bakery_portal_text_phone_override'].
 */
if (!function_exists('bakery_portal_text_phone')) {
    function bakery_portal_text_phone(): string
    {
        if (!defined('TWILIO_FROM_NUMBER') && !array_key_exists('bakery_portal_text_phone_override', $GLOBALS)) {
            $twilio = __DIR__ . '/twilio_config.php';
            if (is_readable($twilio)) {
                require_once $twilio;
            }
        }
        $raw = bakery_portal_read_phone_setting(
            'bakery_portal_text_phone_override',
            'TWILIO_FROM_NUMBER',
            'TWILIO_FROM_NUMBER'
        );
        return bakery_portal_phone_href($raw) !== '' ? $raw : '';
    }
}

/**
 * Kept for callers that still ask for one public number.
 * Prefers the staffed line, then the texting number.
 */
if (!function_exists('bakery_portal_public_phone')) {
    function bakery_portal_public_phone(): string
    {
        $staff = bakery_portal_staff_phone();
        return $staff !== '' ? $staff : bakery_portal_text_phone();
    }
}

if (!function_exists('bakery_portal_contact_label')) {
    function bakery_portal_contact_label(string $key, string $english, string $spanish): string
    {
        if (function_exists('bakery_t') && bakery_t($key) !== $key) {
            return bakery_t($key);
        }
        if (function_exists('bakery_locale') && bakery_locale() === 'es') {
            return $spanish;
        }
        return $english;
    }
}

/**
 * Call and text links for a failed delivery or any portal surface.
 * Call uses the staffed line. Text uses the Twilio number.
 * The server never sends a text.
 */
if (!function_exists('bakery_portal_contact_links_html')) {
    function bakery_portal_contact_links_html(bool $prominent = false): string
    {
        $callHref = bakery_portal_phone_href(bakery_portal_staff_phone());
        $textHref = bakery_portal_phone_href(bakery_portal_text_phone());
        if ($callHref === '' && $textHref === '') {
            return '';
        }
        $call = bakery_portal_contact_label('portal.contact_call', 'Call', 'Llamar');
        $text = bakery_portal_contact_label('portal.contact_text', 'Text', 'Mensaje');
        $class = 'portal-contact-links' . ($prominent ? ' portal-contact-links--prominent' : '');
        $esc = static function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div class="' . $class . '">';
        if ($callHref !== '') {
            $html .= '<a href="tel:' . $esc($callHref) . '">' . $esc($call) . '</a>';
        }
        if ($textHref !== '') {
            $html .= '<a href="sms:' . $esc($textHref) . '">' . $esc($text) . '</a>';
        }
        return $html . '</div>';
    }
}



$portalActivePage = $portalActivePage ?? 'home';

$portalCustomerName = $portalCustomerName ?? '';



/** Map sub-pages to primary tab for bottom nav highlighting. */

function bakery_portal_primary_tab($page) {

    $map = [

        'home' => 'home',

        'calendar' => 'deliveries',

        'deliveries' => 'deliveries',

        'delivery' => 'deliveries',

        'upcoming' => 'deliveries',

        'regular' => 'regular',

        'billing' => 'billing',

        'history' => 'more',

        'catalog' => 'more',

        'notifications' => 'more',

        'account' => 'more',

        'sfb' => 'more',

    ];

    return $map[$page] ?? 'home';

}



$portalPrimaryTab = bakery_portal_primary_tab($portalActivePage);

$portalMoreActive = in_array($portalActivePage, ['history', 'catalog', 'notifications', 'account'], true);



$portalUnreadCount = 0;

if (isset($db) && function_exists('bakery_portal_customer_id')) {

    $portalCustomerIdForNotify = bakery_portal_customer_id();

    if ($portalCustomerIdForNotify > 0) {

        require_once __DIR__ . '/customer_notifications.php';

        $portalUnreadCount = bakery_customer_notifications_unread_count($db, $portalCustomerIdForNotify);

    }

}

?>

<header class="portal-top">

  <a class="portal-top__brand" href="customer_portal.php" aria-label="Sour Flour">
    <?php echo bakery_sour_flour_logo_img('portal-top__brand-logo'); ?>
  </a>

  <a class="portal-top__notify" href="customer_portal_notifications.php" aria-label="<?php bakery_te('portal.notifications_link'); ?>">

    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>

    <?php if ($portalUnreadCount > 0): ?>

      <span class="portal-top__notify-badge"><?php echo $portalUnreadCount > 99 ? '99+' : (int)$portalUnreadCount; ?></span>

    <?php else: ?>

      <span class="portal-top__notify-badge" hidden>0</span>

    <?php endif; ?>

  </a>

  <h1 class="portal-top__name"><?php echo htmlspecialchars($portalCustomerName); ?></h1>

  <?php
    $portalCallHref = bakery_portal_phone_href(bakery_portal_staff_phone());
    $portalTextHref = bakery_portal_phone_href(bakery_portal_text_phone());
    if ($portalCallHref !== '' || $portalTextHref !== ''):
  ?>
  <span class="portal-top__contacts">
    <?php if ($portalCallHref !== ''): ?>
    <a class="portal-top__contact" href="tel:<?php echo htmlspecialchars($portalCallHref, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(bakery_portal_contact_label('portal.contact_call', 'Call', 'Llamar'), ENT_QUOTES, 'UTF-8'); ?></a>
    <?php endif; ?>
    <?php if ($portalTextHref !== ''): ?>
    <a class="portal-top__contact" href="sms:<?php echo htmlspecialchars($portalTextHref, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(bakery_portal_contact_label('portal.contact_text', 'Text', 'Mensaje'), ENT_QUOTES, 'UTF-8'); ?></a>
    <?php endif; ?>
  </span>
  <?php endif; ?>

  <button type="button" class="portal-top__more" id="portalMoreBtn" aria-expanded="false" aria-controls="portalMoreSheet" aria-label="<?php bakery_te('portal.nav_more'); ?>">

    <?php bakery_te('portal.nav_more'); ?>

  </button>

</header>

<?php
$sfbImpersonation = !empty($_SESSION['sfb_impersonator_user_id']) ? [
    'admin_name' => (string)($_SESSION['sfb_impersonator_name'] ?? 'SFAdmin'),
    'customer_name' => (string)($portalCustomerName !== '' ? $portalCustomerName : ($_SESSION['portal_customer_name'] ?? '')),
] : null;
if ($sfbImpersonation):
?>
<div class="portal-impersonation" role="status">
  <span><?php echo htmlspecialchars(bakery_t('sfb.admin_impersonation_banner', ['name' => $sfbImpersonation['customer_name']]), ENT_QUOTES, 'UTF-8'); ?></span>
  <form method="post" action="sfb_admin_impersonate.php">
    <?php echo bakery_csrf_field(); ?>
    <input type="hidden" name="action" value="stop">
    <button type="submit"><?php bakery_te('sfb.admin_stop_impersonation'); ?></button>
  </form>
</div>
<style>
  .portal-impersonation { align-items: center; background: #38251b; color: #fffaf6; display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between; padding: 10px 16px; }
  .portal-impersonation form { margin: 0; }
  .portal-impersonation button { background: #fffaf6; border: 0; border-radius: 8px; color: #38251b; cursor: pointer; font: inherit; font-size: .85rem; font-weight: 700; padding: 7px 12px; }
</style>
<?php endif; ?>

