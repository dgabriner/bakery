<?php
/**
 * Prospect catalog and sign-up (#229). Served by customer_qr_login.php when
 * the address carries ?signup=TOKEN, so no new public page is added.
 *
 * GET shows our catalog at standard prices and a short form. POST makes the
 * customer through bakery_lead_signup_complete() and opens their portal.
 * When a staff member is signed in on this phone (the salesperson handed it
 * over), the account is made but no portal session starts; the page says
 * where the customer signs in instead.
 *
 * The token is in the address, so this page loads no analytics tag and
 * sends no referrer.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/lead_signup.php';

$signupToken = strtolower(trim((string)($_POST['signup'] ?? $_GET['signup'] ?? '')));
$staffUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
$langChoice = (string)($_GET['lang'] ?? '');
if (in_array($langChoice, ['en', 'es'], true) && function_exists('bakery_set_locale')) {
    if ($staffUser) {
        // A salesperson showing this page in Spanish keeps their own staff
        // language: the choice lasts for this request only.
        $staffLocale = $_SESSION['locale'] ?? null;
        bakery_set_locale($langChoice, false);
        register_shutdown_function(static function () use ($staffLocale): void {
            if ($staffLocale === null) {
                unset($_SESSION['locale']);
            } else {
                $_SESSION['locale'] = $staffLocale;
            }
        });
    } else {
        bakery_set_locale($langChoice, true);
    }
}
$signupLocale = function_exists('bakery_locale') ? bakery_locale() : 'en';
$link = bakery_lead_signup_find($db, $signupToken);
$signupError = '';
$signupSuccess = null;

$prefill = $link ? bakery_lead_signup_prefill($link) : [
    'business_name' => '', 'contact_name' => '', 'phone' => '', 'email' => '', 'address' => '',
];
$form = $prefill + ['days' => [], 'qty' => [], 'deliver_after' => '', 'deliver_by' => '', 'notes' => ''];

if ($link && empty($link['done']) && !$staffUser && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    bakery_lead_signup_mark_opened($db, (int)$link['signup_id']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    foreach (['business_name', 'contact_name', 'phone', 'email', 'address', 'deliver_after', 'deliver_by', 'notes'] as $field) {
        $form[$field] = trim((string)($_POST[$field] ?? ''));
    }
    $form['days'] = bakery_lead_signup_days($_POST['days'] ?? []);
    $form['qty'] = [];
    foreach ((array)($_POST['qty'] ?? []) as $productId => $qty) {
        $qtyText = trim((string)$qty);
        if ((int)$productId > 0 && $qtyText !== '' && ctype_digit($qtyText)) {
            $form['qty'][(int)$productId] = min((int)$qtyText, BAKERY_LEAD_SIGNUP_MAX_QTY);
        }
    }

    if (!bakery_verify_csrf()) {
        $signupError = bakery_t('common.error_csrf');
    } elseif (!$link) {
        $signupError = bakery_lead_signup_error_text('link_expired');
    } elseif (!empty($link['done'])) {
        $signupError = bakery_lead_signup_error_text('already_done');
    } elseif (!function_exists('bakery_login_attempt_allowed') || !bakery_login_attempt_allowed($db, 'customer')) {
        $signupError = bakery_lead_signup_error_text('wait');
    } else {
        $result = bakery_lead_signup_complete($db, $signupToken, $_POST);
        if (!empty($result['ok'])) {
            if ($staffUser) {
                $signupSuccess = $result;
            } else {
                bakery_portal_start_session(
                    ['id' => (int)$result['customer_id'], 'name' => (string)$result['customer_name']],
                    (string)$result['code'],
                    ['started_by' => 'lead_signup']
                );
                header('Location: ' . BASE_URL . 'customer_portal.php?welcome=1');
                exit;
            }
        } else {
            $code = (string)($result['error'] ?? 'save_failed');
            $signupError = bakery_lead_signup_error_text($code);
            // A taken code counts toward the same throttle as a failed sign-in.
            if ($code === 'code_taken' && function_exists('bakery_login_audit_record_failure')) {
                bakery_login_audit_record_failure($db, 'customer', 'Lead sign-up', (string)($_POST['code'] ?? ''));
            }
            usleep(200000);
        }
        $link = bakery_lead_signup_find($db, $signupToken);
    }
}

$h = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};
$catalog = ($link && empty($link['done']) && $signupSuccess === null) ? bakery_lead_signup_catalog($db) : [];
$standardMix = $catalog !== [] ? bakery_lead_signup_standard_mix($db) : [];
$dayNames = bakery_day_names();
$otherLocale = $signupLocale === 'es' ? 'en' : 'es';
$langHref = '?' . http_build_query(['signup' => $signupToken, 'lang' => $otherLocale]);
$businessName = trim((string)($prefill['business_name'] ?? ''));
$pickedCount = count($form['qty']);
?>
<!DOCTYPE html>
<html lang="<?php echo $h($signupLocale); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="robots" content="noindex, nofollow">
  <meta name="referrer" content="no-referrer">
  <meta name="csrf-token" content="<?php echo $h(bakery_csrf_token()); ?>">
  <?php require __DIR__ . '/client_refresh.php'; ?>
  <title><?php echo $h(bakery_t('signup.page_title')); ?></title>
  <link rel="stylesheet" href="<?php echo bakery_asset_href('css/lead_signup.css'); ?>">
</head>
<body class="signup-body">
  <main class="signup-wrap" data-lead-signup="1">
    <div class="signup-top">
      <?php echo bakery_sour_flour_logo_img('signup-logo'); ?>
      <?php if ($link && $signupSuccess === null): ?>
        <a class="signup-lang" href="<?php echo $h($langHref); ?>" hreflang="<?php echo $h($otherLocale); ?>" lang="<?php echo $h($otherLocale); ?>"><?php echo $h(bakery_t('signup.other_language')); ?></a>
      <?php endif; ?>
    </div>

    <?php if ($signupSuccess !== null): ?>
      <section class="signup-panel" role="status">
        <h1><?php echo $h(bakery_t('signup.success_title', ['name' => (string)$signupSuccess['customer_name']])); ?></h1>
        <p><?php echo $h(bakery_t('signup.success_staff', ['url' => BASE_URL . 'customer_login.php'])); ?></p>
        <p><a class="signup-button" href="<?php echo $h(BASE_URL . 'leads.php?lead=' . (int)($link['lead_id'] ?? 0)); ?>"><?php echo $h(bakery_t('signup.back_to_lead')); ?></a></p>
      </section>
    <?php elseif (!$link): ?>
      <section class="signup-panel">
        <h1><?php echo $h(bakery_t('signup.expired_title')); ?></h1>
        <p><?php echo $h(bakery_t('signup.expired_body')); ?></p>
      </section>
    <?php elseif (!empty($link['done'])): ?>
      <section class="signup-panel">
        <h1><?php echo $h(bakery_t('signup.done_title')); ?></h1>
        <p><?php echo $h(bakery_t('signup.done_body')); ?></p>
        <p><a class="signup-button" href="<?php echo $h(BASE_URL . 'customer_login.php'); ?>"><?php echo $h(bakery_t('signup.sign_in')); ?></a></p>
      </section>
    <?php else: ?>
      <header class="signup-hero">
        <h1><?php echo $h($businessName !== '' ? bakery_t('signup.hello', ['name' => $businessName]) : bakery_t('signup.hello_generic')); ?></h1>
        <p><?php echo $h(bakery_t('signup.intro')); ?></p>
        <p class="signup-note"><?php echo $h(bakery_t('signup.prices_note')); ?></p>
      </header>

      <?php if ($signupError !== ''): ?>
        <p class="signup-alert" role="alert" id="signupError"><?php echo $h($signupError); ?></p>
      <?php endif; ?>

      <form method="post" action="<?php echo $h(BASE_URL . 'customer_qr_login.php?' . http_build_query(['signup' => $signupToken, 'lang' => $signupLocale])); ?>" class="signup-form" data-signup-form="1">
        <?php echo bakery_csrf_field(); ?>
        <input type="hidden" name="signup" value="<?php echo $h($signupToken); ?>">

        <section class="signup-step" aria-labelledby="signupCatalogTitle">
          <h2 id="signupCatalogTitle"><span class="signup-step__n" aria-hidden="true">1</span><?php echo $h(bakery_t('signup.step_catalog')); ?></h2>
          <p class="signup-step__help"><?php echo $h(bakery_t('signup.step_catalog_help')); ?></p>
          <?php if ($standardMix !== []): ?>
            <label class="signup-mix">
              <input type="checkbox" name="standard_mix" value="1" data-standard-mix<?php echo !empty($_POST['standard_mix']) ? ' checked' : ''; ?>>
              <span>
                <strong><?php echo $h(bakery_t('signup.mix_title')); ?></strong>
                <?php echo $h(bakery_t('signup.mix_body', ['kinds' => count($standardMix), 'pieces' => array_sum($standardMix)])); ?>
              </span>
            </label>
          <?php endif; ?>
          <p class="signup-picked" data-signup-picked aria-live="polite"><?php echo $h(bakery_t('signup.picked_count', ['count' => $pickedCount])); ?></p>
          <?php foreach ($catalog as $line): ?>
            <div class="signup-line">
              <h3><?php echo $h($line['name']); ?></h3>
              <?php if ($line['description'] !== ''): ?>
                <p class="signup-line__desc"><?php echo $h($line['description']); ?></p>
              <?php endif; ?>
              <div class="signup-grid">
                <?php foreach ($line['products'] as $product): ?>
                  <?php
                  $productId = (int)$product['id'];
                  $qtyValue = $form['qty'][$productId] ?? '';
                  $inputId = 'signupQty' . $productId;
                  ?>
                  <article class="signup-card<?php echo $qtyValue !== '' && (int)$qtyValue > 0 ? ' is-picked' : ''; ?>" data-signup-card>
                    <?php if (!empty($product['image_url'])): ?>
                      <img class="signup-card__photo" src="<?php echo $h($product['image_url']); ?>" alt="" loading="lazy" decoding="async" width="320" height="240">
                    <?php else: ?>
                      <div class="signup-card__nophoto"><?php echo $h(bakery_t('signup.no_photo')); ?></div>
                    <?php endif; ?>
                    <div class="signup-card__body">
                      <span class="signup-card__name"><?php echo $h($product['name']); ?></span>
                      <span class="signup-card__price"><?php echo $h(bakery_lead_signup_price_label($product)); ?></span>
                      <div class="signup-qty">
                        <button type="button" data-step="-1" aria-controls="<?php echo $h($inputId); ?>" aria-label="<?php echo $h(bakery_t('signup.qty_less', ['product' => $product['name']])); ?>" hidden>&minus;</button>
                        <input type="number" id="<?php echo $h($inputId); ?>" name="qty[<?php echo $productId; ?>]"<?php echo isset($standardMix[$productId]) ? ' data-mix="' . (int)$standardMix[$productId] . '"' : ''; ?> min="0" max="<?php echo BAKERY_LEAD_SIGNUP_MAX_QTY; ?>" step="1" inputmode="numeric" placeholder="0" value="<?php echo $h($qtyValue); ?>" aria-label="<?php echo $h(bakery_t('signup.qty_label', ['product' => $product['name']])); ?>">
                        <button type="button" data-step="1" aria-controls="<?php echo $h($inputId); ?>" aria-label="<?php echo $h(bakery_t('signup.qty_more', ['product' => $product['name']])); ?>" hidden>+</button>
                      </div>
                    </div>
                  </article>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </section>

        <section class="signup-step" aria-labelledby="signupDaysTitle">
          <h2 id="signupDaysTitle"><span class="signup-step__n" aria-hidden="true">2</span><?php echo $h(bakery_t('signup.step_days')); ?></h2>
          <p class="signup-step__help"><?php echo $h(bakery_t('signup.step_days_help')); ?></p>
          <div class="signup-days" role="group" aria-labelledby="signupDaysTitle">
            <?php foreach ($dayNames as $dayNumber => $dayName): ?>
              <label class="signup-day">
                <input type="checkbox" name="days[]" value="<?php echo (int)$dayNumber; ?>" <?php echo in_array((int)$dayNumber, $form['days'], true) ? 'checked' : ''; ?>>
                <span><?php echo $h($dayName); ?></span>
              </label>
            <?php endforeach; ?>
          </div>
          <div class="signup-fields signup-window">
            <label><?php echo $h(bakery_t('signup.window_after')); ?>
              <input type="time" name="deliver_after" value="<?php echo $h($form['deliver_after']); ?>">
            </label>
            <label><?php echo $h(bakery_t('signup.window_by')); ?>
              <input type="time" name="deliver_by" value="<?php echo $h($form['deliver_by']); ?>">
            </label>
          </div>
          <p class="signup-step__help"><?php echo $h(bakery_t('signup.window_help')); ?></p>
        </section>

        <section class="signup-step" aria-labelledby="signupDetailsTitle">
          <h2 id="signupDetailsTitle"><span class="signup-step__n" aria-hidden="true">3</span><?php echo $h(bakery_t('signup.step_details')); ?></h2>
          <div class="signup-fields">
            <label><?php echo $h(bakery_t('signup.field_business')); ?>
              <input type="text" name="business_name" maxlength="100" required autocomplete="organization" value="<?php echo $h($form['business_name']); ?>">
            </label>
            <label><?php echo $h(bakery_t('signup.field_contact')); ?>
              <input type="text" name="contact_name" maxlength="100" autocomplete="name" value="<?php echo $h($form['contact_name']); ?>">
            </label>
            <label><?php echo $h(bakery_t('signup.field_phone')); ?>
              <input type="tel" name="phone" required inputmode="tel" autocomplete="tel-national" placeholder="(555) 555-5555" value="<?php echo $h($form['phone']); ?>">
            </label>
            <label><?php echo $h(bakery_t('signup.field_email')); ?>
              <input type="email" name="email" maxlength="100" autocomplete="email" value="<?php echo $h($form['email']); ?>">
            </label>
            <label><?php echo $h(bakery_t('signup.field_address')); ?>
              <textarea name="address" rows="2" maxlength="500" required autocomplete="street-address"><?php echo $h($form['address']); ?></textarea>
            </label>
            <label><?php echo $h(bakery_t('signup.field_notes')); ?>
              <textarea name="notes" rows="3" maxlength="<?php echo BAKERY_LEAD_SIGNUP_NOTES_MAX; ?>"><?php echo $h($form['notes']); ?></textarea>
            </label>
          </div>
        </section>

        <section class="signup-step" aria-labelledby="signupCodeTitle">
          <h2 id="signupCodeTitle"><span class="signup-step__n" aria-hidden="true">4</span><?php echo $h(bakery_t('signup.step_code')); ?></h2>
          <p class="signup-step__help"><?php echo $h(bakery_t('signup.step_code_help')); ?></p>
          <div class="signup-fields signup-code">
            <label><?php echo $h(bakery_t('signup.field_code')); ?>
              <input type="tel" name="code" required inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" aria-describedby="signupCodeHint">
            </label>
            <label><?php echo $h(bakery_t('signup.field_code_again')); ?>
              <input type="tel" name="code_confirmation" required inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" aria-describedby="signupCodeHint">
            </label>
          </div>
          <p class="signup-step__help" id="signupCodeHint"><?php echo $h(bakery_t('signup.code_hint')); ?></p>
        </section>

        <button type="submit" class="signup-submit" data-signup-submit><?php echo $h(bakery_t('signup.submit')); ?></button>
        <p class="signup-privacy"><?php echo $h(bakery_t('signup.privacy')); ?></p>
      </form>
    <?php endif; ?>
  </main>
  <?php if ($catalog !== []): ?>
  <script>
  (function () {
    var form = document.querySelector('[data-signup-form]');
    if (!form) return;
    var noPhoto = <?php echo json_encode(bakery_t('signup.no_photo'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    function swapBrokenPhoto(img) {
      var tile = document.createElement('div');
      tile.className = 'signup-card__nophoto';
      tile.textContent = noPhoto;
      if (img.parentNode) img.parentNode.replaceChild(tile, img);
    }
    form.querySelectorAll('.signup-card__photo').forEach(function (img) {
      if (img.complete && img.naturalWidth === 0) {
        swapBrokenPhoto(img);
      } else {
        img.addEventListener('error', function () { swapBrokenPhoto(img); });
      }
    });
    var picked = document.querySelector('[data-signup-picked]');
    var pickedTemplate = <?php echo json_encode(bakery_t('signup.picked_count', ['count' => '__N__']), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    function clamp(value) {
      var n = parseInt(String(value).replace(/\D/g, ''), 10);
      if (isNaN(n) || n < 0) return 0;
      return Math.min(n, <?php echo BAKERY_LEAD_SIGNUP_MAX_QTY; ?>);
    }
    function refresh() {
      var count = 0;
      form.querySelectorAll('[data-signup-card]').forEach(function (card) {
        var input = card.querySelector('input[type="number"]');
        var on = input && clamp(input.value) > 0;
        card.classList.toggle('is-picked', !!on);
        if (on) count++;
      });
      if (picked) picked.textContent = pickedTemplate.replace('__N__', String(count));
    }
    form.querySelectorAll('.signup-qty button[data-step]').forEach(function (button) {
      button.hidden = false;
      button.addEventListener('click', function () {
        var input = document.getElementById(button.getAttribute('aria-controls'));
        if (!input) return;
        var next = clamp(input.value) + parseInt(button.getAttribute('data-step'), 10);
        input.value = next > 0 ? String(clamp(next)) : '';
        refresh();
      });
    });
    var mixBox = form.querySelector('[data-standard-mix]');
    if (mixBox) mixBox.addEventListener('change', function () {
      form.querySelectorAll('input[data-mix]').forEach(function (input) {
        var mix = input.getAttribute('data-mix');
        if (mixBox.checked && input.value === '') input.value = mix;
        if (!mixBox.checked && input.value === mix) input.value = '';
      });
      refresh();
    });
    form.addEventListener('input', function (event) {
      var target = event.target;
      if (target && target.name && (target.name === 'code' || target.name === 'code_confirmation')) {
        target.value = target.value.replace(/\D/g, '').slice(0, 4);
      }
      if (target && target.type === 'number') refresh();
    });
    form.addEventListener('submit', function () {
      var submit = form.querySelector('[data-signup-submit]');
      if (submit) {
        window.setTimeout(function () { submit.disabled = true; }, 0);
      }
    });
    var error = document.getElementById('signupError');
    if (error && error.scrollIntoView) error.scrollIntoView({ block: 'center' });
  }());
  </script>
  <?php endif; ?>
</body>
</html>
