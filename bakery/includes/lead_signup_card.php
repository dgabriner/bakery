<?php
/**
 * "Sign them up" card on a lead (#229). Sales and managers see the same card:
 * where the sign-up stands, the QR and link right after one is made, and the
 * button that makes a new link. Managers also get the confirm form once the
 * prospect has signed up.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/lead_signup.php';

/** Session key for the link made a moment ago, so the page can show its QR. */
const BAKERY_LEAD_SIGNUP_FLASH = 'lead_signup_flash';

/** Keep the new link for this lead so the next page view can draw its QR. */
function bakery_lead_signup_flash_store(int $leadId, string $token, string $locale = ''): void
{
    $_SESSION[BAKERY_LEAD_SIGNUP_FLASH] = [
        'lead_id' => $leadId,
        'token' => $token,
        'at' => time(),
        'locale' => in_array($locale, ['en', 'es'], true) ? $locale : '',
    ];
}

/** The link made for this lead in the last two hours on this session, or ''. */
function bakery_lead_signup_flash_token(int $leadId): string
{
    $flash = $_SESSION[BAKERY_LEAD_SIGNUP_FLASH] ?? null;
    if (!is_array($flash) || (int)($flash['lead_id'] ?? 0) !== $leadId) {
        return '';
    }
    if ((int)($flash['at'] ?? 0) < time() - 7200) {
        unset($_SESSION[BAKERY_LEAD_SIGNUP_FLASH]);
        return '';
    }
    $token = (string)($flash['token'] ?? '');
    return bakery_lead_signup_token_ok($token) ? $token : '';
}

/** Language chosen when the fresh link was made, or ''. */
function bakery_lead_signup_flash_locale(int $leadId): string
{
    $flash = $_SESSION[BAKERY_LEAD_SIGNUP_FLASH] ?? null;
    if (!is_array($flash) || (int)($flash['lead_id'] ?? 0) !== $leadId) {
        return '';
    }
    $locale = (string)($flash['locale'] ?? '');
    return in_array($locale, ['en', 'es'], true) ? $locale : '';
}

/** One line that says where this lead's sign-up stands. */
function bakery_lead_signup_state_text(array $status): string
{
    switch ((string)($status['state'] ?? 'none')) {
        case 'sent':
            return bakery_t('signup.state_sent', ['date' => bakery_lead_signup_date_label($status['last_link_at'] ?? '')]);
        case 'opened':
            return bakery_t('signup.state_opened', ['date' => bakery_lead_signup_date_label($status['opened_at'] ?? '')]);
        case 'expired':
            return bakery_t('signup.state_expired');
        case 'signed_up':
            return bakery_t('signup.state_signed_up', ['date' => bakery_lead_signup_date_label($status['signup']['completed_at'] ?? '')]);
        case 'confirmed':
            return bakery_t('signup.state_confirmed', ['date' => bakery_lead_signup_date_label($status['signup']['confirmed_at'] ?? '')]);
        default:
            return bakery_t('signup.state_none');
    }
}

/**
 * The card's HTML. A lead already linked to a customer still gets a link to
 * that customer. Returns '' when the sign-up table is not installed yet.
 *
 * @param array<string, mixed> $lead Row from bakery_sales_leads_find
 * @param array{lead_key?:string,zones?:list<array{id:int,name:string}>,can_confirm?:bool,customer_href_base?:string} $options
 */
function bakery_lead_signup_card_html(PDO $db, array $lead, array $options = []): string
{
    $leadId = (int)($lead['id'] ?? 0);
    if ($leadId <= 0 || !bakery_lead_signup_ready($db)) {
        return '';
    }
    $status = bakery_lead_signup_status_for_lead($db, $leadId);
    $isCustomer = !empty($lead['customer_id']);
    if ($isCustomer && $status['signup'] === null) {
        $customerId = (int)$lead['customer_id'];
        $h = static function ($value): string {
            return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        };
        return '<section class="sales-signup" id="signup" data-lead-signup-card="1" data-signup-state="confirmed">'
            . '<h2>' . $h(bakery_t('signup.section_title')) . '</h2>'
            . '<p class="sales-signup__customer"><a href="' . $h(BASE_URL . 'customer_record.php?customer_id=' . $customerId) . '">'
            . $h(bakery_t('signup.view_customer', ['id' => (string)$customerId])) . '</a></p>'
            . '</section>';
    }
    $h = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    };
    $leadKey = (string)($options['lead_key'] ?? $leadId);
    $action = BASE_URL . 'leads.php?lead=' . rawurlencode($leadKey) . '#signup';
    $canConfirm = !empty($options['can_confirm']);
    $zones = (array)($options['zones'] ?? []);
    $state = (string)$status['state'];

    $html = '<section class="sales-signup" id="signup" data-lead-signup-card="1" data-signup-state="' . $h($state) . '">';
    $html .= '<h2>' . $h(bakery_t('signup.section_title')) . '</h2>';
    if (in_array($state, ['none', 'sent', 'opened', 'expired'], true)) {
        $html .= '<p class="sales-signup__help">' . $h(bakery_t('signup.section_help')) . '</p>';
    }
    $chipKey = [
        'sent' => 'signup.chip_sent',
        'opened' => 'signup.chip_opened',
        'signed_up' => 'signup.chip_signed_up',
        'expired' => 'signup.chip_expired',
        'confirmed' => 'signup.chip_signed_up',
    ];
    if (isset($chipKey[$state])) {
        $html .= '<p class="sales-signup__chip" data-signup-chip="' . $h($state) . '">' . $h(bakery_t($chipKey[$state])) . '</p>';
    }
    // F81: a signed-up store that was archived or set inactive can never be confirmed.
    // Sales and managers both get the archived notice instead of "waiting for a manager".
    $signupRow = is_array($status['signup'] ?? null) ? $status['signup'] : [];
    $signupCustomerId = (int)($signupRow['customer_id'] ?? 0);
    $signupClosed = $state === 'signed_up' && $signupCustomerId > 0
        && !bakery_lead_signup_customer_open($db, $signupCustomerId);
    if ($signupClosed) {
        $html .= '<p class="sales-signup__state" data-signup-state-text role="status">' . $h(bakery_t('signup.customer_archived')) . '</p>';
    } else {
        $html .= '<p class="sales-signup__state" data-signup-state-text>' . $h(bakery_lead_signup_state_text($status)) . '</p>';
    }

    $token = $isCustomer ? '' : bakery_lead_signup_flash_token($leadId);
    if ($token !== '') {
        $linkLocale = bakery_lead_signup_flash_locale($leadId);
        $path = bakery_lead_signup_url($token, $linkLocale);
        $phoneDigits = '';
        $phone = trim((string)($lead['phone'] ?? ''));
        if ($phone === '') {
            $phone = (string)(bakery_sales_leads_parse_phone((string)($lead['contact_channel'] ?? '')) ?? '');
        }
        $normalized = bakery_normalize_phone($phone);
        if ($normalized !== '') {
            $phoneDigits = '+1' . $normalized;
        }
        $contact = bakery_lead_signup_contact_name($lead);
        $smsLocale = $linkLocale !== '' ? $linkLocale : (function_exists('bakery_locale') ? bakery_locale() : 'en');
        $smsTemplate = $contact !== ''
            ? bakery_lead_signup_text_in($smsLocale, 'signup.sms_body', ['name' => $contact, 'url' => '__URL__'])
            : bakery_lead_signup_text_in($smsLocale, 'signup.sms_body_generic', ['url' => '__URL__']);
        $smsFallback = 'sms:' . $phoneDigits . '?&body=' . rawurlencode(str_replace('__URL__', $path, $smsTemplate));
        $html .= '<div class="sales-signup__qr" data-signup-qr data-signup-path="' . $h($path) . '"'
            . ' data-signup-phone="' . $h($phoneDigits) . '"'
            . ' data-signup-sms="' . $h($smsTemplate) . '"'
            . ' data-signup-copied="' . $h(bakery_t('signup.copied')) . '"'
            . ' data-signup-failed="' . $h(bakery_t('signup.qr_failed')) . '">';
        $html .= '<p class="sales-signup__qr-ready">' . $h(bakery_t('signup.qr_ready')) . '</p>';
        $html .= '<div class="sales-signup__qr-image" id="leadSignupQr" role="img" aria-label="' . $h(bakery_t('signup.qr_ready')) . '"></div>';
        $html .= '<p class="sales-signup__qr-msg" data-signup-qr-msg hidden></p>';
        $html .= '<p class="sales-signup__lasts">' . $h(bakery_t('signup.link_lasts', ['days' => BAKERY_LEAD_SIGNUP_TTL_DAYS])) . '</p>';
        $html .= '<div class="sales-signup__actions">';
        $html .= '<a class="sales-signup__btn sales-signup__btn--primary" data-signup-open href="' . $h($path) . '">' . $h(bakery_t('signup.show_here')) . '</a>';
        $html .= '<a class="sales-signup__btn" data-signup-text href="' . $h($smsFallback) . '">' . $h(bakery_t('signup.text_link')) . '</a>';
        $html .= '<button type="button" class="sales-signup__btn" data-signup-copy>' . $h(bakery_t('signup.copy_link')) . '</button>';
        $html .= '</div>';
        $html .= '<p class="sales-signup__copied" data-signup-copied-msg role="status" aria-live="polite"></p>';
        $html .= '</div>';
        $html .= bakery_lead_signup_card_script();
    }

    if (!$isCustomer) {
        $html .= '<form method="post" class="sales-signup__make" action="' . $h($action) . '">';
        $html .= bakery_csrf_field();
        $html .= '<input type="hidden" name="action" value="signup_link">';
        $html .= '<input type="hidden" name="internal_id" value="' . $leadId . '">';
        $html .= '<fieldset class="sales-signup__lang"><legend>' . $h(bakery_t('signup.link_language')) . '</legend>';
        $defaultLang = (function_exists('bakery_locale') && bakery_locale() === 'es') ? 'es' : 'en';
        $html .= '<label><input type="radio" name="signup_lang" value="en"' . ($defaultLang === 'en' ? ' checked' : '') . '> ' . $h(bakery_t('signup.lang_en')) . '</label>';
        $html .= '<label><input type="radio" name="signup_lang" value="es"' . ($defaultLang === 'es' ? ' checked' : '') . '> ' . $h(bakery_t('signup.lang_es')) . '</label>';
        $html .= '</fieldset>';
        $label = ($token !== '' || in_array($state, ['sent', 'opened', 'expired'], true))
            ? bakery_t('signup.send_again')
            : bakery_t('signup.make_link');
        $html .= '<button type="submit" class="sales-signup__make-btn' . ($token !== '' ? ' is-secondary' : '') . '">' . $h($label) . '</button>';
        $html .= '</form>';
    }

    $signup = $status['signup'];
    if (is_array($signup)) {
        $customerId = (int)($signup['customer_id'] ?? 0);
        if ($customerId > 0) {
            $html .= '<p class="sales-signup__customer"><a href="' . $h(BASE_URL . 'customer_record.php?customer_id=' . $customerId) . '">'
                . $h(bakery_t('signup.view_customer', ['id' => (string)$customerId])) . '</a></p>';
        }
        $request = (array)($signup['request'] ?? []);
        if ($signupClosed) {
            // F81: confirming an archived or inactive store can only fail (customer_inactive).
            // The notice is drawn above; the customer link is drawn just before this.
            $html .= bakery_lead_signup_request_summary_html($request);
        } elseif ($state === 'signed_up' && $canConfirm) {
            $html .= bakery_lead_signup_confirm_form_html($db, $signup, $request, $zones, $action, $lead);
        } elseif ($state === 'signed_up') {
            $html .= bakery_lead_signup_request_summary_html($request);
        }
    }

    $html .= '</section>';
    return $html;
}

/** True while the store can still be confirmed: active and not archived. */
function bakery_lead_signup_customer_open(PDO $db, int $customerId): bool
{
    if ($customerId <= 0) {
        return false;
    }
    try {
        $hasArchived = function_exists('column_exists') && column_exists($db, 'customers', 'archived_at');
        $stmt = $db->prepare('SELECT is_active' . ($hasArchived ? ', archived_at' : '') . ' FROM customers WHERE id = ? LIMIT 1');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return true;
    }
    if (!is_array($row)) {
        return false;
    }
    return (int)($row['is_active'] ?? 0) === 1 && empty($row['archived_at']);
}

/** What the prospect asked for, read only (sales view). */
function bakery_lead_signup_request_summary_html(array $request): string
{
    $h = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    };
    $html = '<div class="sales-signup__request">';
    $days = (array)($request['days'] ?? []);
    if ($days !== []) {
        $html .= '<p>' . $h(bakery_t('signup.welcome_days', ['days' => bakery_lead_signup_days_label($days)])) . '</p>';
    }
    $items = (array)($request['items'] ?? []);
    if ($items !== []) {
        $html .= '<ul class="sales-signup__items">';
        foreach ($items as $item) {
            $html .= '<li><span>' . $h($item['name'] ?? '') . '</span><strong>' . (int)($item['quantity'] ?? 0) . '</strong></li>';
        }
        $html .= '</ul>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Manager confirm form, prefilled from the request.
 *
 * @param array<string, mixed> $signup
 * @param array<string, mixed> $request
 * @param list<array{id:int,name:string}> $zones
 * @param array<string, mixed> $lead
 */
function bakery_lead_signup_confirm_form_html(PDO $db, array $signup, array $request, array $zones, string $action, array $lead): string
{
    $h = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    };
    $customerZone = 0;
    $customerId = (int)($signup['customer_id'] ?? 0);
    if ($customerId > 0) {
        $zoneStmt = $db->prepare('SELECT zone_id FROM customers WHERE id = ? LIMIT 1');
        $zoneStmt->execute([$customerId]);
        $customerZone = (int)$zoneStmt->fetchColumn();
    }
    if ($customerZone <= 0) {
        $customerZone = (int)($lead['zone_id'] ?? 0);
    }
    $days = (array)($request['days'] ?? []);
    $items = (array)($request['items'] ?? []);

    $html = '<form method="post" class="sales-signup__confirm" action="' . $h($action) . '" data-signup-confirm>';
    $html .= '<h3>' . $h(bakery_t('signup.confirm_title')) . '</h3>';
    $html .= '<p class="sales-signup__help">' . $h(bakery_t('signup.confirm_help')) . '</p>';
    $html .= bakery_csrf_field();
    $html .= '<input type="hidden" name="action" value="signup_confirm">';
    $html .= '<input type="hidden" name="signup_id" value="' . (int)$signup['id'] . '">';
    $html .= '<input type="hidden" name="internal_id" value="' . (int)($lead['id'] ?? 0) . '">';

    $facts = [];
    $contact = trim((string)($request['contact_name'] ?? ''));
    if ($contact !== '') {
        $facts[] = bakery_t('signup.confirm_contact', ['name' => $contact]);
    }
    $window = bakery_lead_signup_window_label($request['deliver_after'] ?? null, $request['deliver_by'] ?? null);
    if ($window !== '') {
        $facts[] = bakery_t('signup.confirm_window', ['window' => $window]);
    }
    $notes = trim((string)($request['notes'] ?? ''));
    if ($notes !== '') {
        $facts[] = bakery_t('signup.confirm_notes', ['notes' => $notes]);
    }
    foreach ($facts as $fact) {
        $html .= '<p class="sales-signup__fact">' . $h($fact) . '</p>';
    }

    $html .= '<label>' . $h(bakery_t('signup.confirm_zone')) . '<select name="zone_id" required>';
    $html .= '<option value="">' . $h(bakery_t('leads.zone_none')) . '</option>';
    foreach ($zones as $zone) {
        $zoneId = (int)($zone['id'] ?? 0);
        $html .= '<option value="' . $zoneId . '"' . ($zoneId === $customerZone ? ' selected' : '') . '>' . $h($zone['name'] ?? '') . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<label>' . $h(bakery_t('signup.confirm_price'))
        . '<input type="text" name="pan_dulce_price" inputmode="decimal" autocomplete="off" pattern="[0-9]{1,2}(\.[0-9]{1,2})?">'
        . '<span class="sales-signup__hint">' . $h(bakery_t('signup.confirm_price_help')) . '</span></label>';

    $html .= '<fieldset class="sales-signup__days"><legend>' . $h(bakery_t('signup.confirm_days')) . '</legend>';
    foreach (bakery_day_names(true) as $dayNumber => $dayName) {
        $html .= '<label><input type="checkbox" name="days[]" value="' . (int)$dayNumber . '"'
            . (in_array((int)$dayNumber, array_map('intval', $days), true) ? ' checked' : '') . '> ' . $h($dayName) . '</label>';
    }
    $html .= '</fieldset>';

    if ($items === []) {
        $html .= '<p class="sales-signup__hint">' . $h(bakery_t('signup.confirm_none_requested')) . '</p>';
    } else {
        $html .= '<fieldset class="sales-signup__qty"><legend>' . $h(bakery_t('signup.confirm_items')) . '</legend>';
        foreach ($items as $item) {
            $productId = (int)($item['product_id'] ?? 0);
            $html .= '<label><span>' . $h($item['name'] ?? '') . '</span>'
                . '<input type="number" name="qty[' . $productId . ']" min="0" max="' . BAKERY_LEAD_SIGNUP_MAX_QTY . '" step="1" inputmode="numeric" value="' . (int)($item['quantity'] ?? 0) . '"></label>';
        }
        $html .= '</fieldset>';
    }

    // Driver per delivery day, pre-picked from the zone; "decide later" leaves
    // the day off routes (the bell then flags it until a driver is set).
    $drivers = bakery_lead_signup_driver_names($db);
    $suggestions = bakery_lead_signup_route_suggestions($db, $zones);
    $suggested = $suggestions[$customerZone] ?? [];
    $html .= '<fieldset class="sales-signup__routes" data-signup-routes data-suggest="' . $h(json_encode($suggestions)) . '">'
        . '<legend>' . $h(bakery_t('signup.confirm_routes')) . '</legend>'
        . '<p class="sales-signup__hint">' . $h(bakery_t('signup.confirm_routes_help')) . '</p>';
    foreach (bakery_day_names() as $dayNumber => $dayName) {
        $on = in_array((int)$dayNumber, array_map('intval', $days), true);
        $html .= '<label data-route-day="' . (int)$dayNumber . '"' . ($on ? '' : ' hidden') . '><span>' . $h($dayName) . '</span>'
            . '<select name="driver[' . (int)$dayNumber . ']">'
            . '<option value="0">' . $h(bakery_t('signup.confirm_driver_later')) . '</option>';
        foreach ($drivers as $driverId => $driverName) {
            $html .= '<option value="' . (int)$driverId . '"' . (($suggested[$dayNumber] ?? 0) === $driverId ? ' selected' : '') . '>' . $h($driverName) . '</option>';
        }
        $html .= '</select></label>';
    }
    $html .= '</fieldset>';
    $html .= '<button type="submit" class="sales-signup__make-btn">' . $h(bakery_t('signup.confirm_submit')) . '</button>';
    $html .= '</form>';
    $html .= <<<'HTML'
<script>
(function () {
  var form = document.querySelector('[data-signup-confirm]');
  var routes = form && form.querySelector('[data-signup-routes]');
  if (!routes) return;
  var suggest = {};
  try { suggest = JSON.parse(routes.getAttribute('data-suggest') || '{}') || {}; } catch (e) {}
  form.addEventListener('change', function (e) {
    var el = e.target;
    if (el.name === 'days[]') {
      var row = routes.querySelector('[data-route-day="' + el.value + '"]');
      if (row) row.hidden = !el.checked;
    }
    if (el.name && el.name.indexOf('driver[') === 0) el.setAttribute('data-touched', '1');
    if (el.name === 'zone_id') {
      var byDay = suggest[el.value] || {};
      routes.querySelectorAll('select').forEach(function (select) {
        if (select.getAttribute('data-touched')) return;
        var day = select.name.replace(/\D/g, '');
        select.value = String(byDay[day] || 0);
      });
    }
  });
}());
</script>
HTML;
    return $html;
}

/** QR drawing, Copy, and Text for the card. The card adds it only with a fresh link. */
function bakery_lead_signup_card_script(): string
{
    $qrSrc = bakery_asset_href('assets/js/qrcode.min.js');
    return '<script src="' . $qrSrc . '" integrity="sha384-3zSEDfvllQohrq0PHL1fOXJuC/jSOO34H46t6UQfobFOmxE5BpjjaIJY5F2/bMnU"></script>'
        . <<<'HTML'
<script>
(function () {
  var box = document.querySelector('[data-signup-qr]');
  if (!box) return;
  var url = new URL(box.getAttribute('data-signup-path'), window.location.href).href;
  var holder = document.getElementById('leadSignupQr');
  var msg = box.querySelector('[data-signup-qr-msg]');
  if (holder && window.QRCode) {
    new QRCode(holder, { text: url, width: 232, height: 232, colorDark: '#183c38', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
  } else if (msg) {
    msg.textContent = box.getAttribute('data-signup-failed') || '';
    msg.hidden = false;
  }
  var open = box.querySelector('[data-signup-open]');
  if (open) open.href = url;
  var text = box.querySelector('[data-signup-text]');
  if (text) {
    var body = (box.getAttribute('data-signup-sms') || '').replace('__URL__', url);
    text.href = 'sms:' + (box.getAttribute('data-signup-phone') || '') + '?&body=' + encodeURIComponent(body);
  }
  var copy = box.querySelector('[data-signup-copy]');
  var copied = box.querySelector('[data-signup-copied-msg]');
  if (copy) copy.addEventListener('click', function () {
    var done = function () { if (copied) copied.textContent = box.getAttribute('data-signup-copied') || ''; };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(url).then(done, function () { if (copied) copied.textContent = url; });
    } else if (copied) {
      copied.textContent = url;
    }
  });
  if (box.scrollIntoView) box.scrollIntoView({ block: 'center' });
}());
</script>
HTML;
}
