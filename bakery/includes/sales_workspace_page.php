<?php
/**
 * Sales-only lead workspace. Managers and administrators stay on leads.php.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/sales_touch.php';
require_once __DIR__ . '/sales_queue.php';
require_once __DIR__ . '/ui.php';

$salesToday = date('Y-m-d');
$salesPublicId = static function (array $row): string {
    $external = trim((string)($row['external_id'] ?? ''));
    return $external !== '' ? $external : (string)(int)($row['id'] ?? 0);
};
$salesText = static function (string $value): string {
    return bakery_sales_leads_h($value);
};
$salesPosted = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $error !== '');
// Where Back goes (Sales Home or the filtered pipeline); kept on form posts.
$salesBackParams = bakery_sales_leads_back_params($_GET);
$salesBackSuffix = bakery_sales_leads_back_suffix($salesBackParams);
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/sales_touch.css'); ?>">
<?php echo bakery_ui_script_tag(); ?>
<div class="sales-home" data-sales-workspace="1">
<?php if (!$ready): ?>
    <p class="sales-home__empty" role="alert"><?php echo $salesText(bakery_t('leads.schema_missing')); ?></p>
<?php elseif ($editing): ?>
    <?php
    $detail = is_array($lead) ? $lead : [];
    $phoneValue = trim((string)($detail['phone'] ?? ''));
    if ($phoneValue === '') {
        $parsedPhone = bakery_sales_leads_parse_phone((string)($detail['contact_channel'] ?? ''));
        $phoneValue = $parsedPhone !== null ? $parsedPhone : '';
    }
    $emailValue = trim((string)($detail['email'] ?? ''));
    if ($emailValue === '') {
        $parsedEmail = bakery_sales_leads_parse_email((string)($detail['contact_channel'] ?? ''));
        $emailValue = $parsedEmail !== null ? $parsedEmail : '';
    }
    $detailName = (string)($detail['customer_name'] ?? '');
    $detailContact = trim((string)($detail['contact_name'] ?? ''));
    if ($detailContact !== '' && strcasecmp($detailContact, $detailName) === 0) {
        $detailContact = '';
    }
    $detailChannel = trim((string)($detail['contact_channel'] ?? ''));
    $detailAddress = trim((string)($detail['address'] ?? ''));
    $detailNeighborhood = trim((string)($detail['neighborhood'] ?? ''));
    $detailZone = (string)($detail['zone_id'] ?? '');
    $detailStage = (string)($detail['stage'] ?? 'New');
    if (!in_array($detailStage, bakery_sales_leads_stages(), true)) {
        $detailStage = 'New';
    }
    $detailNext = trim((string)($detail['next_action'] ?? ''));
    $detailNextDate = substr((string)($detail['next_action_date'] ?? ''), 0, 10);
    if (!is_array($lead)) {
        // A new lead starts with a follow-up tomorrow so it shows in Today's plan; it can be cleared.
        $detailNextDate = bakery_sales_queue_shift($salesToday, 1);
    }
    $detailNotes = (string)($detail['notes'] ?? '');
    $detailCuisine = trim((string)($detail['cuisine'] ?? ''));
    $detailWebsite = trim((string)($detail['website'] ?? ''));
    $touchKind = 'visit';
    $touchNote = '';
    $touchDate = $salesToday;
    $touchFollow = 'tomorrow';
    $touchPick = '';
    $touchStage = $detailStage;
    if ($salesPosted) {
        $postedAction = (string)($_POST['action'] ?? '');
        if ($postedAction === 'save' || $postedAction === '') {
            $detailName = (string)($_POST['name'] ?? $detailName);
            $detailContact = (string)($_POST['contact_name'] ?? $detailContact);
            $phoneValue = (string)($_POST['phone'] ?? $phoneValue);
            $emailValue = (string)($_POST['email'] ?? $emailValue);
            $detailChannel = (string)($_POST['contact_channel'] ?? $detailChannel);
            $detailAddress = (string)($_POST['address'] ?? $detailAddress);
            $detailNeighborhood = (string)($_POST['neighborhood'] ?? $detailNeighborhood);
            $detailZone = (string)($_POST['zone_id'] ?? $detailZone);
            $detailStage = (string)($_POST['stage'] ?? $detailStage);
            $detailNext = (string)($_POST['next_action'] ?? $detailNext);
            $detailNextDate = (string)($_POST['next_action_date'] ?? $detailNextDate);
            $detailNotes = (string)($_POST['notes'] ?? $detailNotes);
        }
        if ($postedAction === 'log_touch') {
            $touchKind = (string)($_POST['kind'] ?? $touchKind);
            $touchNote = (string)($_POST['note'] ?? '');
            $touchDate = (string)($_POST['activity_date'] ?? $touchDate);
            $touchFollow = (string)($_POST['followup'] ?? $touchFollow);
            $touchPick = (string)($_POST['next_action_date'] ?? '');
            $touchStage = (string)($_POST['stage'] ?? $touchStage);
        }
    }
    $linkedWon = is_array($lead) && !empty($lead['customer_id']) && ((string)($lead['stage'] ?? '') === 'Won');
    if ($linkedWon && $touchKind === 'not_interested') {
        $touchKind = 'visit';
    }
    $phoneDigits = is_array($lead) ? bakery_sales_touch_phone_digits(array_merge($lead, ['phone' => $phoneValue])) : '';
    // Import placeholders like "unverified" must not become a Maps destination.
    $mapsQuery = bakery_sales_queue_address_usable($detailAddress) ? $detailAddress : '';
    $backHref = bakery_sales_leads_back_href($salesBackParams);
    $oldestTouch = date('Y-m-d', strtotime($salesToday . ' -7 days'));
    ?>
    <div data-sales-detail="1">
        <p><a class="sales-home__back" href="<?php echo $salesText($backHref); ?>"><?php echo $salesText(bakery_t('leads.back')); ?></a></p>
        <h1><?php echo $salesText($detailName !== '' ? $detailName : bakery_t('leads.new_title')); ?></h1>
        <?php if ($detailContact !== ''): ?>
            <p class="sales-home__meta"><?php echo $salesText(bakery_t('sales_detail.contact_person')); ?>: <?php echo $salesText($detailContact); ?></p>
        <?php endif; ?>
        <?php if ($notice !== ''): ?>
            <p class="sales-home__banner" role="status"><?php echo $salesText($notice); ?></p>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <p class="sales-home__empty" role="alert"><?php echo $salesText($error); ?></p>
        <?php endif; ?>
        <?php if ($duplicateOthers !== []): ?>
            <p class="sales-leads-duplicate" role="status"><?php echo $salesText(bakery_t('leads.duplicate_flag')); ?></p>
            <div class="sales-dup-links">
                <?php foreach ($duplicateOthers as $other): ?>
                    <?php
                    $otherKey = trim((string)($other['external_id'] ?? ''));
                    if ($otherKey === '') {
                        $otherKey = (string)(int)($other['id'] ?? 0);
                    }
                    $otherName = trim((string)($other['customer_name'] ?? ''));
                    $otherHref = BASE_URL . 'leads.php?lead=' . rawurlencode($otherKey);
                    ?>
                    <a href="<?php echo $salesText($otherHref); ?>"><?php echo $salesText($otherName !== '' ? $otherName : bakery_t('sales_touch.open_duplicate')); ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php
        $signupCard = is_array($lead) ? bakery_lead_signup_card_html($db, $lead, ['lead_key' => $leadKey, 'can_confirm' => false]) : '';
        if (is_array($lead) && !empty($lead['customer_id']) && strpos($signupCard, 'customer_record.php?customer_id=') === false):
        ?>
            <p><a class="sales-customer-link" href="<?php echo $salesText(BASE_URL . 'customer_record.php?customer_id=' . (int)$lead['customer_id']); ?>"><?php echo $salesText(bakery_t('sales_touch.open_customer')); ?></a></p>
        <?php endif; ?>
        <?php if (is_array($lead)): ?>
            <section class="sales-contact-links" data-sales-contact-links="1">
                <h2><?php echo $salesText(bakery_t('sales_touch.reach')); ?></h2>
                <div class="sales-contact-links__row">
                    <?php if ($phoneDigits !== ''): ?>
                        <?php $telHref = strlen($phoneDigits) === 10 ? 'tel:+1' . $phoneDigits : 'tel:' . $phoneDigits; ?>
                        <?php $smsHref = strlen($phoneDigits) === 10 ? 'sms:+1' . $phoneDigits : 'sms:' . $phoneDigits; ?>
                        <a href="<?php echo $salesText($telHref); ?>"><?php echo $salesText(bakery_t('sales_touch.call')); ?></a>
                        <a href="<?php echo $salesText($smsHref); ?>"><?php echo $salesText(bakery_t('sales_touch.text')); ?></a>
                    <?php else: ?>
                        <p class="sales-contact-links__missing"><?php echo $salesText(bakery_t('sales_touch.add_phone')); ?></p>
                    <?php endif; ?>
                    <?php if ($mapsQuery !== ''): ?>
                        <a href="<?php echo $salesText('https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($mapsQuery)); ?>"><?php echo $salesText(bakery_t('sales_touch.directions')); ?></a>
                    <?php else: ?>
                        <p class="sales-contact-links__missing"><?php echo $salesText(bakery_t('sales_touch.add_address')); ?></p>
                    <?php endif; ?>
                </div>
            </section>
            <form class="sales-home__form sales-touch" method="post" action="<?php echo $salesText(BASE_URL . 'leads.php?lead=' . rawurlencode($leadKey) . $salesBackSuffix); ?>" data-sales-touch="1">
                <?php echo bakery_csrf_field(); ?>
                <input type="hidden" name="action" value="log_touch">
                <input type="hidden" name="internal_id" value="<?php echo (int)$lead['id']; ?>">
                <h2><?php echo $salesText(bakery_t('sales_touch.title')); ?></h2>
                <div class="sales-touch__kinds" role="radiogroup" aria-label="<?php echo $salesText(bakery_t('sales_touch.title')); ?>">
                    <?php foreach (bakery_sales_touch_kinds() as $kind): ?>
                        <?php if ($linkedWon && $kind === 'not_interested') { continue; } ?>
                        <label>
                            <input type="radio" name="kind" value="<?php echo $salesText($kind); ?>" <?php echo $touchKind === $kind ? 'checked' : ''; ?> required>
                            <span><?php echo $salesText(bakery_sales_touch_kind_label($kind)); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label><span data-note-label data-optional="<?php echo $salesText(bakery_t('sales_touch.note')); ?>" data-required="<?php echo $salesText(bakery_t('sales_touch.note_required')); ?>"><?php echo $salesText(bakery_t($touchKind === 'not_interested' ? 'sales_touch.note_required' : 'sales_touch.note')); ?></span>
                    <textarea name="note" rows="3"><?php echo $salesText($touchNote); ?></textarea>
                </label>
                <label><?php echo $salesText(bakery_t('sales_touch.when')); ?>
                    <input type="date" name="activity_date" value="<?php echo $salesText($touchDate); ?>" min="<?php echo $salesText($oldestTouch); ?>" max="<?php echo $salesText($salesToday); ?>">
                </label>
                <p class="sales-home__meta"><?php echo $salesText(bakery_t('sales_touch.followup')); ?></p>
                <div class="sales-touch__follow" role="radiogroup" aria-label="<?php echo $salesText(bakery_t('sales_touch.followup')); ?>">
                    <?php
                    $followChips = [
                        'tomorrow' => 'sales_touch.follow_tomorrow',
                        'plus3' => 'sales_touch.follow_plus3',
                        'next_week' => 'sales_touch.follow_next_week',
                        'plus2w' => 'sales_touch.follow_plus2w',
                        'pick' => 'sales_touch.follow_pick',
                    ];
                    foreach ($followChips as $chip => $chipKey):
                    ?>
                        <label>
                            <input type="radio" name="followup" value="<?php echo $salesText($chip); ?>" <?php echo $touchFollow === $chip ? 'checked' : ''; ?>>
                            <span><?php echo $salesText(bakery_t($chipKey)); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="sales-touch__pick" data-sales-touch-pick <?php echo $touchFollow === 'pick' ? '' : 'hidden'; ?>><?php echo $salesText(bakery_t('leads.field_next_action_date')); ?>
                    <input type="date" name="next_action_date" value="<?php echo $salesText($touchPick); ?>">
                </label>
                <label><?php echo $salesText(bakery_t('sales_touch.stage_optional')); ?>
                    <select name="stage" <?php echo $linkedWon ? 'disabled' : ''; ?>>
                        <option value=""><?php echo $salesText(bakery_t('sales_touch.stage_keep')); ?></option>
                        <?php foreach (bakery_sales_leads_stages() as $stage): ?>
                            <option value="<?php echo $salesText($stage); ?>" <?php echo $touchStage === $stage ? 'selected' : ''; ?>><?php echo $salesText(bakery_t('leads.stage.' . $stage)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if ($linkedWon): ?>
                    <input type="hidden" name="stage" value="Won">
                    <p class="sales-home__meta"><?php echo $salesText(bakery_t('sales_touch.linked_won')); ?></p>
                <?php endif; ?>
                <button type="submit"><?php echo $salesText(bakery_t('sales_touch.save')); ?></button>
            </form>
            <?php echo $signupCard; ?>
        <?php endif; ?>
        <?php if (is_array($lead)): ?>
            <h2 class="sales-home__form-title"><?php echo $salesText(bakery_t('sales_detail.edit_heading')); ?></h2>
        <?php endif; ?>
        <form class="sales-home__form" method="post" action="<?php echo $salesText(BASE_URL . 'leads.php?lead=' . rawurlencode($leadKey !== '' ? $leadKey : 'new') . $salesBackSuffix); ?>" data-sales-save="1">
            <?php echo bakery_csrf_field(); ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="internal_id" value="<?php echo (int)($detail['id'] ?? 0); ?>">
            <label><?php echo $salesText(bakery_t('leads.field_name')); ?>
                <input type="text" name="name" required maxlength="255" value="<?php echo $salesText($detailName); ?>">
            </label>
            <label><?php echo $salesText(bakery_t('sales_detail.contact_person')); ?>
                <input type="text" name="contact_name" maxlength="255" value="<?php echo $salesText($detailContact); ?>" autocomplete="name">
            </label>
            <label><?php echo $salesText(bakery_t('sales_detail.phone')); ?>
                <input type="tel" name="phone" maxlength="20" value="<?php echo $salesText($phoneValue); ?>" autocomplete="tel">
            </label>
            <label><?php echo $salesText(bakery_t('sales_detail.email')); ?>
                <input type="email" name="email" value="<?php echo $salesText($emailValue); ?>" autocomplete="email">
            </label>
            <label><?php echo $salesText(bakery_t('leads.field_contact_channel')); ?>
                <input type="text" name="contact_channel" maxlength="255" value="<?php echo $salesText($detailChannel); ?>">
            </label>
            <label><?php echo $salesText(bakery_t('leads.field_address')); ?>
                <input type="text" name="address" value="<?php echo $salesText($detailAddress); ?>" placeholder="<?php echo $salesText(bakery_t('leads.field_empty_hint')); ?>">
            </label>
            <label><?php echo $salesText(bakery_t('leads.field_neighborhood')); ?>
                <input type="text" name="neighborhood" maxlength="120" value="<?php echo $salesText($detailNeighborhood); ?>">
            </label>
            <label><?php echo $salesText(bakery_t('leads.field_zone')); ?>
                <select name="zone_id">
                    <option value=""><?php echo $salesText(bakery_t('leads.zone_none')); ?></option>
                    <?php foreach ($zones as $zone): ?>
                        <option value="<?php echo (int)$zone['id']; ?>" <?php echo (string)$detailZone === (string)$zone['id'] ? 'selected' : ''; ?>><?php echo $salesText((string)$zone['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?php echo $salesText(bakery_t('leads.field_stage')); ?>
                <select name="stage" <?php echo $linkedWon ? 'disabled' : ''; ?>>
                    <?php foreach (bakery_sales_leads_stages() as $stage): ?>
                        <option value="<?php echo $salesText($stage); ?>" <?php echo $detailStage === $stage ? 'selected' : ''; ?>><?php echo $salesText(bakery_t('leads.stage.' . $stage)); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($linkedWon): ?>
                <input type="hidden" name="stage" value="Won">
            <?php endif; ?>
            <label><?php echo $salesText(bakery_t('leads.field_next_action')); ?>
                <input type="text" name="next_action" maxlength="255" value="<?php echo $salesText($detailNext); ?>">
            </label>
            <label><?php echo $salesText(bakery_t('leads.field_next_action_date')); ?>
                <input type="date" name="next_action_date" value="<?php echo $salesText($detailNextDate); ?>">
            </label>
            <label><?php echo $salesText(bakery_t('leads.field_notes')); ?>
                <textarea name="notes" rows="4" placeholder="<?php echo $salesText(bakery_t('leads.field_empty_hint')); ?>"><?php echo $salesText($detailNotes); ?></textarea>
            </label>
            <?php if ($detailCuisine !== ''): ?>
                <p class="sales-home__meta"><?php echo $salesText(bakery_t('leads.field_cuisine')); ?>: <?php echo $salesText($detailCuisine); ?></p>
            <?php endif; ?>
            <?php if ($detailWebsite !== ''): ?>
                <p class="sales-home__meta"><?php echo $salesText(bakery_t('leads.field_website')); ?>: <?php echo $salesText($detailWebsite); ?></p>
            <?php endif; ?>
            <button type="submit"><?php echo $salesText(bakery_t('sales_detail.save')); ?></button>
        </form>
        <?php if (is_array($lead)): ?>
            <?php $activity = bakery_sales_leads_activity($db, (int)$lead['id']); ?>
            <?php if ($activity !== []): ?>
                <h2><?php echo $salesText(bakery_t('leads.activity_title')); ?></h2>
                <ul class="sales-home__hits">
                    <?php foreach ($activity as $entry): ?>
                        <?php
                        $noteText = bakery_sales_leads_localize_note((string)($entry['note'] ?? ''));
                        $kindText = trim((string)($entry['kind'] ?? ''));
                        $stageTo = trim((string)($entry['stage_to'] ?? ''));
                        $stageLabel = $stageTo !== '' && in_array($stageTo, bakery_sales_leads_stages(), true)
                            ? bakery_t('leads.stage.' . $stageTo)
                            : $stageTo;
                        $line = $noteText;
                        if ($kindText !== '') {
                            $kindLabel = bakery_sales_touch_kind_label($kindText);
                            $line = $line !== '' ? $kindLabel . ' · ' . $line : $kindLabel;
                        }
                        if ($line === '' && $stageLabel === '') {
                            continue;
                        }
                        ?>
                        <li>
                            <span><?php echo $salesText((string)($entry['activity_date'] ?? '')); ?></span>
                            <?php echo $salesText($line !== '' ? $line : $stageLabel); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php $contacts = bakery_sales_leads_contacts($db, (int)$lead['id']); ?>
            <?php if ($contacts !== []): ?>
                <h2><?php echo $salesText(bakery_t('leads.earlier_contacts')); ?></h2>
                <ul class="sales-home__hits">
                    <?php foreach ($contacts as $contact): ?>
                        <li>
                            <span><?php echo $salesText((string)($contact['contact_date'] ?? '')); ?></span>
                            <?php echo $salesText(trim((string)($contact['contact_mode'] ?? '') . ' ' . (string)($contact['comment'] ?? ''))); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <script>
    (function () {
      var touch = document.querySelector('[data-sales-touch]');
      if (touch) {
        var pick = touch.querySelector('[data-sales-touch-pick]');
        touch.addEventListener('change', function (event) {
          var target = event.target;
          if (!target || target.name !== 'followup' || !pick) return;
          pick.hidden = target.value !== 'pick';
        });
        var notInterested = function () {
          var chosen = touch.querySelector('input[name="kind"]:checked');
          var note = touch.querySelector('textarea[name="note"]');
          var label = touch.querySelector('[data-note-label]');
          var needed = !!(chosen && chosen.value === 'not_interested');
          if (note) note.required = needed;
          if (label) label.textContent = label.getAttribute(needed ? 'data-required' : 'data-optional') || label.textContent;
        };
        touch.addEventListener('change', notInterested);
        notInterested();
      }
      document.querySelectorAll('[data-sales-touch], [data-sales-save]').forEach(function (form) {
        form.addEventListener('submit', function () {
          var button = form.querySelector('button[type="submit"]');
          if (button) {
            window.setTimeout(function () { button.disabled = true; }, 0);
          }
        });
      });
    }());
    </script>
<?php else: ?>
    <?php
    $pipelineFilters = bakery_sales_pipeline_query_filters($_GET);
    $pipelineRows = bakery_sales_pipeline_list($db, $pipelineFilters, $salesToday);
    $pipelineCounts = bakery_sales_home_counts($db);
    $activeStage = (string)($pipelineFilters['stage'] ?? '');
    $activeDue = (string)($_GET['due'] ?? '') === '1';
    $activeFocus = (string)($_GET['focus'] ?? '');
    $activeZone = (string)($pipelineFilters['zone'] ?? '');
    $queryText = trim((string)($_GET['q'] ?? ''));
    ?>
    <?php if ($error !== ''): ?>
        <p class="sales-home__empty" role="alert"><?php echo $salesText($error); ?></p>
    <?php endif; ?>
    <?php
    require __DIR__ . '/sales_pipeline_board.php';
    ?>
<?php endif; ?>
</div>
