<?php
/**
 * Baker Day — daily workspace for Bakers (Juan, Niko) and Danny's craft preview.
 * Drives Mix -> Shape/Bake (with 1-tap production confirmation) -> Pack (tied to customer stops).
 */
define('ACCESS_ALLOWED', true);

require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/baker_day.php';
require_once 'includes/ingredient_requirements.php';
require_once 'includes/kitchen_segments.php';
require_once 'includes/admin_workspace_mode.php';
require_once 'includes/login_usage.php';

$craftUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
$craftRole = (string)($craftUser['role_slug'] ?? '');
$isBaker = $craftRole === 'baker';
$isDanny = bakery_admin_craft_preview_allowed($craftUser);
if (!$isBaker && !$isDanny) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo function_exists('bakery_t') ? bakery_t('baker_day.forbidden') : "Forbidden\n";
    exit;
}
$openDelivery = bakery_baker_day_open_delivery();
$homeDate = $openDelivery['delivery_date'];
if ($isBaker && bakery_baker_classic_nav() && in_array(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)) {
    $classicDate = bakery_staff_selected_date($_GET['date'] ?? null, $homeDate);
    header('Location: ' . BASE_URL . 'production.php?date=' . rawurlencode($classicDate));
    exit;
}
if ($isDanny) {
    bakery_admin_craft_preview_set('baker');
}
$bakerLineIds = $isBaker ? bakery_baker_product_ids($db) : null;
$useDraftOverlay = !$isBaker;

$stage = (string)($_GET['stage'] ?? $_POST['stage'] ?? 'mix');
if (!in_array($stage, ['mix', 'shape', 'pack', 'inventory'], true)) {
    $stage = 'mix';
}
$packView = (string)($_GET['pack'] ?? $_POST['pack'] ?? 'product');
if (!in_array($packView, ['product', 'driver', 'customer'], true)) {
    $packView = 'product';
}
$selectedDate = bakery_staff_selected_date($_GET['date'] ?? ($_POST['date'] ?? null), $homeDate);
$noticeCode = (string)($_GET['notice'] ?? '');
$noticeUnits = max(0, (int)($_GET['units'] ?? 0));
$error = '';

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $wantsJson = function_exists('bakery_wants_json') && bakery_wants_json();
    $action = (string)($_POST['action'] ?? '');
    $postDate = bakery_staff_selected_date($_POST['date'] ?? null, $selectedDate);
    $postStage = (string)($_POST['stage'] ?? $stage);
    if (!in_array($postStage, ['mix', 'shape', 'pack', 'inventory'], true)) {
        $postStage = 'mix';
    }
    $postPack = (string)($_POST['pack'] ?? $packView);
    if (!in_array($postPack, ['product', 'driver', 'customer'], true)) {
        $postPack = 'product';
    }
    $userId = (int)($craftUser['id'] ?? 0);
    $userId = $userId > 0 ? $userId : null;

    try {
        if ($action === 'confirm_product') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $qty = filter_var($_POST['quantity'] ?? 0, FILTER_VALIDATE_INT);
            $waste = filter_var($_POST['waste'] ?? 0, FILTER_VALIDATE_INT);
            $expectedRaw = $_POST['expected_produced'] ?? null;
            $expected = ($expectedRaw !== null && $expectedRaw !== '')
                ? filter_var($expectedRaw, FILTER_VALIDATE_INT)
                : null;
            if ($qty === false || $waste === false) {
                throw new InvalidArgumentException(bakery_t('production.error_enter_units'));
            }
            $confirmed = bakery_baker_day_confirm_product(
                $db,
                $postDate,
                $productId,
                (int)$qty,
                $expected === false ? null : $expected,
                (int)$waste,
                $bakerLineIds
            );
            bakery_login_usage_record_current($db, 'baker_confirm_product', [
                'date' => $postDate,
                'stage' => $postStage,
                'status' => 'confirmed',
            ], 'finished');
            if ($wantsJson) {
                $fresh = bakery_baker_day_view($db, $postDate, $bakerLineIds, $useDraftOverlay);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'product_id' => $productId,
                    'produced_now' => $confirmed['produced_now'],
                    'saved_units' => $confirmed['saved_units'],
                    'saved_waste' => $confirmed['saved_waste'],
                    'progress' => $fresh['progress'],
                    'message' => bakery_t('baker_day.confirmed_units', ['count' => number_format((int)$confirmed['saved_units'])]),
                ]);
                exit;
            }
            $noticeCode = 'confirmed';
            $noticeUnits = (int)$confirmed['saved_units'];
        } elseif ($action === 'confirm_dough') {
            $doughId = (int)($_POST['dough_type_id'] ?? 0);
            $expectedMap = is_array($_POST['expected_produced'] ?? null) ? $_POST['expected_produced'] : [];
            $confirmed = bakery_baker_day_confirm_dough(
                $db,
                $postDate,
                $doughId,
                $expectedMap,
                $bakerLineIds,
                $useDraftOverlay
            );
            bakery_login_usage_record_current($db, 'baker_confirm_dough', [
                'date' => $postDate,
                'stage' => $postStage,
                'status' => 'confirmed',
            ], 'finished');
            $noticeCode = 'confirmed';
            $noticeUnits = (int)$confirmed['saved_units'];
        } elseif ($action === 'confirm_all_remaining') {
            $confirmed = bakery_baker_day_confirm_all_remaining(
                $db,
                $postDate,
                $bakerLineIds,
                $useDraftOverlay
            );
            bakery_login_usage_record_current($db, 'baker_confirm_all', [
                'date' => $postDate,
                'stage' => $postStage,
                'status' => 'confirmed',
            ], 'finished');
            $noticeCode = 'confirmed';
            $noticeUnits = (int)$confirmed['saved_units'];
        } elseif ($action === 'set_produced') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $actual = filter_var($_POST['actual_produced'] ?? -1, FILTER_VALIDATE_INT);
            $expectedRaw = $_POST['expected_produced'] ?? null;
            $expected = ($expectedRaw !== null && $expectedRaw !== '')
                ? filter_var($expectedRaw, FILTER_VALIDATE_INT)
                : null;
            if ($actual === false || $actual < 0) {
                throw new InvalidArgumentException(bakery_t('production.error_enter_units'));
            }
            $adjusted = bakery_baker_day_set_produced(
                $db,
                $postDate,
                $productId,
                (int)$actual,
                $expected === false ? null : $expected,
                $bakerLineIds
            );
            bakery_login_usage_record_current($db, 'baker_set_produced', [
                'date' => $postDate,
                'stage' => $postStage,
                'status' => 'adjusted',
            ], 'finished');
            $noticeCode = 'adjusted';
            $noticeUnits = (int)$adjusted['produced_now'];
        } elseif ($action === 'toggle_pack_check') {
            $lineKey = trim((string)($_POST['line_key'] ?? ''));
            if (!bakery_pack_line_key_valid($lineKey)) {
                throw new InvalidArgumentException(bakery_t('baker_day.error_invalid_pack_line'));
            }
            $checked = ((string)($_POST['checked'] ?? '0')) === '1';
            bakery_pack_set_checked($db, $postDate, $lineKey, $checked, $userId);
            bakery_login_usage_record_current($db, 'toggle_pack_check', [
                'date' => $postDate,
                'status' => $checked ? 'checked' : 'unchecked',
            ], 'finished');
            if ($wantsJson) {
                $fresh = bakery_baker_day_view($db, $postDate, $bakerLineIds, $useDraftOverlay);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'line_key' => $lineKey,
                    'checked' => $checked,
                    'pack_progress' => $fresh['pack_progress'],
                ]);
                exit;
            }
            $noticeCode = 'packed';
            $packView = $postPack;
        } elseif ($action === 'pack_pile') {
            $rawKeys = $_POST['line_keys'] ?? [];
            if (is_string($rawKeys)) {
                $rawKeys = array_filter(array_map('trim', explode(',', $rawKeys)));
            }
            $keys = is_array($rawKeys) ? array_values($rawKeys) : [];
            bakery_pack_mark_keys($db, $postDate, $keys, $userId);
            bakery_login_usage_record_current($db, 'pack_all', [
                'date' => $postDate,
                'view' => $postPack,
            ], 'finished');
            $noticeCode = 'packed';
            $packView = $postPack;
        } elseif ($action === 'set_batches') {
            if ($craftRole !== 'administrator') {
                throw new RuntimeException(bakery_baker_day_label('baker_day.plan_admin_only', [], 'Changing the bake stays with the admin.', 'Cambiar el horneado se queda con el admin.'));
            }
            $step = (string)($_POST['step'] ?? '');
            if ($step === '0.5' || $step === '-0.5') {
                $batches = bakery_baker_day_step_batches((float)($_POST['current_batches'] ?? 0), (float)$step);
            } else {
                $batches = bakery_baker_day_normalize_batches((float)($_POST['batches'] ?? 0));
            }
            bakery_baker_day_apply_batches($db, $postDate, (int)($_POST['dough_type_id'] ?? 0), $batches, $userId, $bakerLineIds);
            $noticeCode = 'saved';
        } elseif ($action === 'set_shape') {
            if ($craftRole !== 'administrator') {
                throw new RuntimeException(bakery_baker_day_label('baker_day.plan_admin_only', [], 'Changing the bake stays with the admin.', 'Cambiar el horneado se queda con el admin.'));
            }
            bakery_baker_day_apply_shape(
                $db,
                $postDate,
                (int)($_POST['product_id'] ?? 0),
                (int)($_POST['quantity'] ?? 0),
                $userId,
                $bakerLineIds
            );
            $noticeCode = 'saved';
        } elseif ($action === 'add_dough') {
            if ($craftRole !== 'administrator') {
                throw new RuntimeException(bakery_baker_day_label('baker_day.plan_admin_only', [], 'Changing the bake stays with the admin.', 'Cambiar el horneado se queda con el admin.'));
            }
            bakery_baker_day_add_dough($db, $postDate, (int)($_POST['dough_type_id'] ?? 0), $userId, $bakerLineIds);
            $noticeCode = 'saved';
        // inventory-tab: post
        } elseif (strncmp($action, 'ingredient_stock_', 17) === 0) {
            require_once __DIR__ . '/includes/baker_stock.php';
            bakery_baker_stock_handle_post($db, $craftUser, !empty($wantsJson));
        } elseif ($action === 'set_classic') {
            if ($craftRole !== 'administrator') {
                throw new RuntimeException(bakery_t('baker_day.forbidden'));
            }
            bakery_baker_classic_nav_set((string)($_POST['classic'] ?? '') === '1');
            $noticeCode = 'classic';
        } elseif ($action === 'publish') {
            if ($craftRole !== 'administrator') {
                throw new RuntimeException(bakery_t('baker_day.publish_baker'));
            }
            bakery_baker_day_publish($db, $postDate, $userId);
            $noticeCode = 'published';
        } else {
            $noticeCode = '';
        }

        if ($noticeCode !== '') {
            $returnQuery = [
                'date' => $postDate,
                'stage' => $postStage,
                'notice' => $noticeCode,
            ];
            if ($noticeUnits > 0) {
                $returnQuery['units'] = $noticeUnits;
            }
            if ($postStage === 'pack' && $packView !== 'product') {
                $returnQuery['pack'] = $packView;
            }
            header('Location: ' . BASE_URL . 'baker_day.php?' . http_build_query($returnQuery));
            exit;
        }
    } catch (Throwable $e) {
        $rawMsg = $e->getMessage();
        if (stripos($rawMsg, 'stale_production_count') !== false) {
            $error = bakery_t('production.error_stale_made');
        } elseif ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) {
            $error = $rawMsg;
        } else {
            $error = bakery_t('baker_day.error_save');
        }
        if ($wantsJson) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $error]);
            exit;
        }
        $selectedDate = $postDate;
        $stage = $postStage;
        $packView = $postPack;
        $noticeCode = '';
    }
}

$bakerDayMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (in_array($bakerDayMethod, ['GET', 'HEAD'], true)) {
    bakery_demand_review_memo_enable();
}
$view = bakery_baker_day_view($db, $selectedDate, $bakerLineIds, $useDraftOverlay);
$batches = $view['batches'];
$status = $view['status'];
$working = $view['working'];
$produced = $view['produced'];
$inventory = $view['inventory'];
$progress = $view['progress'];
$cycle = $view['cycle'];
$commitDiff = $view['commit_diff'];
$packProgress = $view['pack_progress'];
$bakeListMeta = $view['bake_list'];
$byWhen = is_array($view['by_when'] ?? null) ? $view['by_when'] : null;
$bakeHolidays = is_array($view['holidays'] ?? null) ? $view['holidays'] : [];
$inventoryReady = function_exists('bakery_inventory_ready') && bakery_inventory_ready($db);

$selectedDt = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate, bakery_baker_day_zone());
if (!$selectedDt instanceof DateTimeImmutable) {
    $selectedDt = new DateTimeImmutable($homeDate, bakery_baker_day_zone());
    $selectedDate = $selectedDt->format('Y-m-d');
}
$prevDate = $selectedDt->modify('-1 day')->format('Y-m-d');
$nextDate = $selectedDt->modify('+1 day')->format('Y-m-d');
$selectedDayName = bakery_baker_day_delivery_day_name($selectedDate);
$sheetFamilies = is_array($cycle['families'] ?? null) ? $cycle['families'] : [];
$sheetBakeNames = bakery_baker_day_bake_day_names($selectedDate, $sheetFamilies);
$sheetBakeDate = bakery_production_cadence_bake_date_for_delivery(
    BAKERY_PRODUCTION_CADENCE_DAILY,
    $selectedDate
);
$tomorrowBakeLabel = bakery_baker_day_tomorrow_bake_label(
    null,
    $sheetBakeDate,
    $sheetBakeNames !== [] ? implode(' / ', $sheetBakeNames) : null
);
// The header always names the viewed sheet's own bake day. Off the home date a
// separate "Volver a hoy" pill links back, so it never reads as this sheet's bake day.
// Delivery line in the reader's language: "viernes 25 de diciembre" / "Friday, Dec 25".
$selectedDeliveryHuman = bakery_locale() === 'es'
    ? bakery_localized_date_label($selectedDt, false, true)
    : ($selectedDayName . ', ' . $selectedDt->format('M j'));
$makeAheadByProduct = [];
foreach ($bakeListMeta['items'] ?? [] as $aheadItem) {
    $makeAheadByProduct[(int)($aheadItem['product_id'] ?? 0)] = $aheadItem;
}
$missingFormulas = bakery_ingredient_missing_formula_notices($batches);

$bdHref = static function (string $date, string $targetStage, ?string $targetPack = null) use ($packView): string {
    $q = ['date' => $date, 'stage' => $targetStage];
    $pv = $targetPack ?? $packView;
    if ($targetStage === 'pack' && $pv !== 'product') {
        $q['pack'] = $pv;
    }
    return 'baker_day.php?' . http_build_query($q);
};

// How-to line for the stage. It folds under the status box so phones reach the first card sooner.
$stageLeadKey = null;
if ($stage === 'mix') {
    $stageLeadKey = 'baker_day.mix_lead';
} elseif ($stage === 'shape') {
    $stageLeadKey = 'baker_day.shape_confirm_lead';
} elseif ($stage === 'pack') {
    $stageLeadKey = $packView === 'driver' ? 'baker_day.pack_driver_lead' : ($packView === 'customer' ? 'baker_day.pack_customer_lead' : 'baker_day.pack_lead');
}
// Secondary boxes start open; on a phone (480px or less) this closes them before
// they paint, so the first card shows above the bottom bar. Without JS they stay open.
$bdPhoneFold = static function (string $id): string {
    return '<script>(function(){var d=document.getElementById(' . json_encode($id) . ');'
        . 'var m=window.matchMedia?window.matchMedia("(max-width: 480px)"):null;if(!d||!m){return;}'
        . 'var touched=false;var s=d.querySelector("summary");'
        . 'if(s){s.addEventListener("click",function(){touched=true;});}'
        . 'function a(){if(touched){return;}if(m.matches){d.removeAttribute("open");}else{d.setAttribute("open","");}}'
        . 'a();if(m.addListener){m.addListener(a);}})();</script>';
};

$page_title = bakery_t('baker_day.title');

$publishLabel = (int)$status['delta'] === 0
    ? bakery_t('baker_day.publish')
    : bakery_t('baker_day.publish_delta', [
        'delta' => ((int)$status['delta'] > 0 ? '+' : '') . (int)$status['delta'],
    ]);
$canPublish = !($status['committed'] && $status['matches']);

$commitStamp = '';
if (!empty($bakeListMeta['committed']) && !empty($bakeListMeta['commit']['committed_at'])) {
    $commitTs = strtotime((string)$bakeListMeta['commit']['committed_at']);
    if ($commitTs) {
        $commitStamp = bakery_locale_time($commitTs);
    }
}
$ordersAboveBakeCount = 0;
$ordersAboveBakeUnits = 0;
foreach ($batches as $bCheck) {
    foreach ($bCheck['products'] as $pCheck) {
        $ordQ = (int)($pCheck['ordered_quantity'] ?? 0);
        $plnQ = (int)($pCheck['planned_quantity'] ?? 0);
        $aheadCheck = $makeAheadByProduct[(int)($pCheck['product_id'] ?? 0)] ?? [];
        if (bakery_baker_day_make_ahead_later($aheadCheck)) {
            continue;
        }
        if (!empty($aheadCheck['ahead_quantity']) && count($aheadCheck['ahead_cover_dates'] ?? []) > 1 && empty($aheadCheck['made_on'])) {
            $plnQ = max($plnQ, (int)$aheadCheck['ahead_quantity']);
        }
        if ($ordQ > $plnQ) {
            $ordersAboveBakeCount++;
            $ordersAboveBakeUnits += ($ordQ - $plnQ);
        }
    }
}

// Forced dark (Samsung Internet, Chrome auto-dark) made the amber active tab unreadable.
$pageColorScheme = 'only light';
require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo htmlspecialchars(function_exists('bakery_asset_href') ? bakery_asset_href('css/baker_day.css') : (BASE_URL . 'css/baker_day.css'), ENT_QUOTES, 'UTF-8'); ?>">

<div class="bd-screen" id="bakerDayRoot" data-date="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>" data-csrf="<?php echo htmlspecialchars(bakery_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <header class="bd-header">
        <div class="bd-header__top">
            <div>
                <h1 class="bd-title"><?php bakery_te('baker_day.title'); ?></h1>
                <p class="bd-lead"><?php bakery_te('baker_day.lead'); ?></p>
            </div>
            <?php if ($selectedDate !== $homeDate): ?>
                <a class="bd-home-pill" href="<?php echo htmlspecialchars($bdHref($homeDate, $stage), ENT_QUOTES, 'UTF-8'); ?>">
                    <span class="bd-home-pill__arrow" aria-hidden="true">&larr;</span><?php bakery_te('baker_day.back_to_today'); ?>
                </a>
            <?php endif; ?>
        </div>

        <form method="get" action="baker_day.php" class="bd-date">
            <input type="hidden" name="stage" value="<?php echo htmlspecialchars($stage, ENT_QUOTES, 'UTF-8'); ?>">
            <?php if ($stage === 'pack' && $packView !== 'product'): ?>
                <input type="hidden" name="pack" value="<?php echo htmlspecialchars($packView, ENT_QUOTES, 'UTF-8'); ?>">
            <?php endif; ?>
            <a class="bd-date__step" href="<?php echo htmlspecialchars($bdHref($prevDate, $stage), ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('ux.daily_orders.prev_day'); ?>">&larr;</a>
            <label class="bd-date__field" for="baker-day-date">
                <span class="bd-date__label"><?php bakery_te('baker_mix.bake_for_delivery'); ?></span>
                <input id="baker-day-date" type="date" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>" onchange="this.form.submit()">
            </label>
            <a class="bd-date__step" href="<?php echo htmlspecialchars($bdHref($nextDate, $stage), ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php bakery_te('ux.daily_orders.next_day'); ?>">&rarr;</a>
            <?php
            $cycleFold = count($cycle['days'] ?? []) > 1;
            ob_start();
            ?>
                <span class="bd-date__when"><?php echo htmlspecialchars($tomorrowBakeLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                <span class="bd-date__when"><?php echo htmlspecialchars(bakery_t('baker_day.delivery_on', ['date' => $selectedDeliveryHuman]), ENT_QUOTES, 'UTF-8'); ?></span>
                <?php // Holidays ride on the date line so phones do not spend a row on them. ?>
                <?php if ($bakeHolidays !== []): ?>
                    <span class="bd-holiday-row">
                        <?php foreach ($bakeHolidays as $holidayChip): ?>
                            <span class="bd-holiday-chip"><?php echo bakery_ui_h((string)$holidayChip['name']); ?></span>
                        <?php endforeach; ?>
                    </span>
                <?php endif; ?>
            <?php $bdHumanInner = (string)ob_get_clean(); ?>
            <?php if (!$cycleFold): ?>
                <strong class="bd-date__human"><?php echo $bdHumanInner; ?></strong>
            <?php endif; ?>
        </form>
        <?php if ($cycleFold): ?>
            <?php // Tapping the date line shows the other days of the cycle; on a phone it starts folded. ?>
            <details class="bd-cycle-fold" id="bdCycleFold" open>
                <summary class="bd-date__human"><?php echo $bdHumanInner; ?></summary>
                <nav class="bd-cycle" aria-label="<?php bakery_te('baker_day.cycle_aria'); ?>">
                    <span class="bd-cycle__kicker"><?php bakery_te('baker_day.cycle_label'); ?></span>
                    <div class="bd-cycle__pills">
                        <?php foreach ($cycle['days'] as $cDay): ?>
                            <?php
                            $cCls = 'bd-cycle__pill';
                            if (!empty($cDay['is_selected'])) {
                                $cCls .= ' is-active';
                            }
                            if (!empty($cDay['complete'])) {
                                $cCls .= ' is-done';
                            }
                            ?>
                            <a class="<?php echo $cCls; ?>" href="<?php echo htmlspecialchars($bdHref((string)$cDay['date'], $stage), ENT_QUOTES, 'UTF-8'); ?>"<?php echo !empty($cDay['is_selected']) ? ' aria-current="date"' : ''; ?>>
                                <span><?php echo htmlspecialchars((string)$cDay['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <small><?php echo number_format((int)$cDay['target_units']); ?><?php echo !empty($cDay['complete']) ? ' ✓' : ''; ?></small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </nav>
            </details>
            <?php echo $bdPhoneFold('bdCycleFold'); ?>
        <?php endif; ?>
        <?php if (is_array($byWhen) && (string)($byWhen['median_label'] ?? '') !== ''): ?>
            <p class="bd-by-when">
                <?php echo bakery_ui_h(bakery_baker_day_label('baker_day.drivers_usually_start', [
                    'time' => (string)$byWhen['median_label'],
                ], 'Drivers usually start about :time', 'Los conductores suelen empezar hacia las :time')); ?>
                <?php if ((string)($byWhen['route_start_label'] ?? '') !== ''): ?>
                    <span class="bd-by-when__route"><?php echo bakery_ui_h(bakery_baker_day_label('baker_day.route_start_set', [
                        'time' => (string)$byWhen['route_start_label'],
                    ], 'Route start :time', 'Salida de ruta :time')); ?></span>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <?php if ($missingFormulas !== []): ?>
            <div class="bd-alert" role="status">
                <ul class="bd-missing-formula" style="margin:0;padding-left:1.2rem">
                    <?php foreach ($missingFormulas as $notice): ?>
                        <li><?php echo htmlspecialchars(bakery_ingredient_missing_formula_text((int)$notice['pieces'], (string)$notice['product_name']), ENT_QUOTES, 'UTF-8'); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php // Pack has its own made/packed strip and Inventario has no bake work, so the bar shows on Mix and Shape only. ?>
        <?php if ((int)$progress['target_units'] > 0 && ($stage === 'mix' || $stage === 'shape')): ?>
            <div class="bd-progress<?php echo !empty($progress['all_complete']) ? ' is-complete' : ''; ?>" id="bdProgressBox" aria-live="polite">
                <div class="bd-progress__row">
                    <strong id="bdProgressLabel"><?php echo htmlspecialchars(bakery_t('baker_day.progress_made', [
                        'made' => number_format((int)$progress['made_units']),
                        'target' => number_format((int)$progress['target_units']),
                    ]), ENT_QUOTES, 'UTF-8'); ?></strong>
                    <span id="bdProgressLeft">
                        <?php if (!empty($progress['all_complete'])): ?>
                            <?php bakery_te('baker_day.progress_all_done'); ?>
                        <?php else: ?>
                            <?php echo htmlspecialchars(bakery_t('baker_day.progress_left', [
                                'left' => number_format((int)$progress['left_units']),
                            ]), ENT_QUOTES, 'UTF-8'); ?>
                        <?php endif; ?>
                    </span>
                </div>
                <div class="bd-progress__track" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo (int)$progress['target_units']; ?>" aria-valuenow="<?php echo (int)$progress['made_units']; ?>">
                    <span class="bd-progress__fill" id="bdProgressFill" style="width: <?php echo (int)$progress['percent']; ?>%;"></span>
                </div>
                <?php if (!empty($progress['all_complete']) && ($stage === 'mix' || $stage === 'shape')): ?>
                    <a class="bd-progress__cta" href="<?php echo htmlspecialchars($bdHref($selectedDate, 'pack'), ENT_QUOTES, 'UTF-8'); ?>">
                        <?php bakery_te('baker_day.next_pack_cta'); ?> &rarr;
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </header>

    <?php // Stage tabs sit outside the header so phones can keep them stuck to the top while scrolling. ?>
    <nav class="bd-stages" aria-label="<?php bakery_te('nav.baker_day_aria'); ?>">
        <?php
        $stageBadges = [
            'mix' => count($batches) > 0 ? (string)count($batches) : '',
            'shape' => (int)$progress['target_units'] > 0
                ? (!empty($progress['all_complete']) ? '✓' : number_format((int)$progress['left_units']))
                : '',
            'pack' => (int)$packProgress['total_lines'] > 0
                ? ((int)$packProgress['checked_count'] >= (int)$packProgress['total_lines']
                    ? '✓'
                    : ((int)$packProgress['checked_count'] . '/' . (int)$packProgress['total_lines']))
                : '',
        ];
        ?>
        <?php foreach (['mix' => 'baker_day.stage_mix', 'shape' => 'baker_day.stage_shape', 'pack' => 'baker_day.stage_pack'] as $key => $labelKey): ?>
            <?php $href = $bdHref($selectedDate, $key); ?>
            <a class="bd-stages__link<?php echo $stage === $key ? ' is-active' : ''; ?>" href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $stage === $key ? ' aria-current="page"' : ''; ?>>
                <span><?php bakery_te($labelKey); ?></span>
                <?php if ($stageBadges[$key] !== ''): ?>
                    <small class="bd-stages__badge" data-stage-badge="<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($stageBadges[$key], ENT_QUOTES, 'UTF-8'); ?></small>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
        <?php // inventory-tab: button
        require_once __DIR__ . '/includes/baker_stock.php'; bakery_baker_stock_render_tab_button($selectedDate); ?>
    </nav>

    <div id="bdToast" class="bd-note" role="status" hidden></div>

    <?php if ($error !== ''): ?>
        <p class="bd-alert" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php elseif ($noticeCode === 'confirmed'): ?>
        <p class="bd-note" role="status"><?php echo htmlspecialchars(bakery_t('baker_day.confirmed_units', ['count' => number_format($noticeUnits)]), ENT_QUOTES, 'UTF-8'); ?></p>
    <?php elseif ($noticeCode === 'adjusted'): ?>
        <p class="bd-note" role="status"><?php echo htmlspecialchars(bakery_t('baker_day.adjusted_units', ['count' => number_format($noticeUnits)]), ENT_QUOTES, 'UTF-8'); ?></p>
    <?php elseif ($noticeCode === 'packed'): ?>
        <p class="bd-note" role="status"><?php bakery_te('pack_list.packed_notice'); ?></p>
    <?php elseif ($noticeCode === 'published'): ?>
        <p class="bd-note" role="status"><?php bakery_te('baker_day.published'); ?></p>
    <?php elseif ($noticeCode === 'saved'): ?>
        <p class="bd-note" role="status"><?php bakery_te('baker_day.saved'); ?></p>
    <?php elseif ($noticeCode === 'classic'): ?>
        <p class="bd-note" role="status"><?php bakery_te(bakery_baker_classic_nav() ? 'baker_day.classic_on' : 'baker_day.classic_off'); ?></p>
    <?php endif; ?>

    <?php if ($stageLeadKey !== null): ?>
    <details class="bd-status bd-notes" id="bdNotes" open>
        <summary>
    <?php else: ?>
    <div class="bd-status">
    <?php endif; ?>
        <?php if ($isBaker): ?>
            <?php if (!empty($bakeListMeta['committed'])): ?>
                <strong><?php bakery_te('baker_day.status_baker_match'); ?></strong>
                <?php if ($commitStamp !== ''): ?>
                    <span> · <?php echo htmlspecialchars(bakery_t('production.baker_committed_stamp', ['time' => $commitStamp]), ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
            <?php else: ?>
                <strong><?php echo htmlspecialchars(bakery_t('baker_day.status_baker_open_orders', [
                    'count' => number_format((int)$progress['target_units']),
                ]), ENT_QUOTES, 'UTF-8'); ?></strong>
            <?php endif; ?>
        <?php elseif ($status['matches'] && $status['committed']): ?>
            <?php bakery_te('baker_day.status_match_committed'); ?>
        <?php elseif ($status['matches']): ?>
            <?php echo htmlspecialchars(bakery_t('baker_day.status_match_open', ['count' => number_format((int)$status['juan_pieces'])]), ENT_QUOTES, 'UTF-8'); ?>
        <?php else: ?>
            <?php echo htmlspecialchars(bakery_t('baker_day.status_draft', [
                'draft' => number_format((int)$status['draft_pieces']),
                'juan' => number_format((int)$status['juan_pieces']),
            ]), ENT_QUOTES, 'UTF-8'); ?>
        <?php endif; ?>
    <?php if ($stageLeadKey !== null): ?>
        </summary>
        <p class="bd-stage-lead"><?php bakery_te($stageLeadKey); ?></p>
    </details>
    <?php echo $bdPhoneFold('bdNotes'); ?>
    <?php else: ?>
    </div>
    <?php endif; ?>

    <?php if ($commitDiff !== []): ?>
        <details class="bd-order-banner" open>
            <summary><?php bakery_te('production_sheet.commit_diff_title'); ?></summary>
            <div class="bd-diff-chips">
                <?php foreach ($commitDiff as $diffRow): ?>
                    <span class="bd-diff-chip"><?php echo htmlspecialchars(
                        $diffRow['product_name'] . ': ' . bakery_t('production_sheet.commit_diff_chip', [
                            'from' => number_format((int)$diffRow['previous_quantity']),
                            'to' => number_format((int)$diffRow['new_quantity']),
                        ]),
                        ENT_QUOTES,
                        'UTF-8'
                    ); ?></span>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>

    <?php if ($ordersAboveBakeCount > 0): ?>
        <p class="bd-gap" role="status">
            <?php echo htmlspecialchars(bakery_t('baker_day.orders_above_bake_notice', [
                'units' => number_format($ordersAboveBakeUnits),
                'products' => number_format($ordersAboveBakeCount),
            ]), ENT_QUOTES, 'UTF-8'); ?>
        </p>
    <?php endif; ?>

    <?php if ($craftRole === 'administrator'): ?>
        <form method="post" action="baker_day.php" class="bd-classic">
            <?php echo bakery_csrf_field(); ?>
            <input type="hidden" name="action" value="set_classic">
            <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="stage" value="<?php echo htmlspecialchars($stage, ENT_QUOTES, 'UTF-8'); ?>">
            <?php if (bakery_baker_classic_nav()): ?>
                <input type="hidden" name="classic" value="0">
                <p><?php bakery_te('baker_day.classic_on'); ?></p>
                <button type="submit"><?php bakery_te('baker_day.use_new'); ?></button>
            <?php else: ?>
                <input type="hidden" name="classic" value="1">
                <p><?php bakery_te('baker_day.classic_off'); ?></p>
                <button type="submit"><?php bakery_te('baker_day.use_classic'); ?></button>
            <?php endif; ?>
        </form>
    <?php endif; ?>

    <?php if (!empty($view['make_ahead_notes'])): ?>
        <section class="bd-make-ahead" aria-label="<?php bakery_te('baker_day.make_ahead_aria'); ?>">
            <?php foreach ($view['make_ahead_notes'] as $aheadNote): ?>
                <p class="bd-make-ahead__line">
                    <strong><?php echo htmlspecialchars((string)($aheadNote['product_name'] !== '' ? $aheadNote['product_name'] : ('#' . (int)$aheadNote['product_id'])), ENT_QUOTES, 'UTF-8'); ?></strong>
                    <span><?php echo htmlspecialchars((string)$aheadNote['text'], ENT_QUOTES, 'UTF-8'); ?></span>
                </p>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($stage === 'mix'): ?>
        <?php if (!empty($view['starter_feedings']) || $view['pull'] !== []): ?>
            <?php
            $formulaDefaultUnit = bakery_formula_default_unit_mode(true);
            $formulaUnitModes = bakery_formula_unit_modes(true);
            ?>
            <div class="formula-unit-bar formula-unit-bar--baker" data-formula-units data-unit-mode="<?php echo htmlspecialchars($formulaDefaultUnit, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="formula-unit-switch" role="radiogroup" aria-label="<?php bakery_te('formula.show_mix_as'); ?>">
                    <?php foreach ($formulaUnitModes as $unitMode): ?>
                        <button type="button" class="formula-unit-btn<?php echo $unitMode === $formulaDefaultUnit ? ' is-active' : ''; ?>" data-unit="<?php echo htmlspecialchars($unitMode, ENT_QUOTES, 'UTF-8'); ?>" aria-checked="<?php echo $unitMode === $formulaDefaultUnit ? 'true' : 'false'; ?>">
                            <?php echo htmlspecialchars(bakery_t('formula.units.' . $unitMode), ENT_QUOTES, 'UTF-8'); ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($view['starter_feedings'])): ?>
            <details class="bd-card" id="bdStarterCard" open>
                <summary><?php bakery_te('baker_day.starter_title'); ?></summary>
                <p class="bd-card__lead"><?php bakery_te('baker_day.starter_lead'); ?></p>
                <?php $feedings = $view['starter_feedings']; ?>
                <div class="bd-feeds">
                    <?php if (isset($feedings['seed_starter'])): ?>
                        <section class="bd-feed">
                            <h2><?php bakery_te('production.total_seed'); ?></h2>
                            <ul>
                                <li><span><?php bakery_te('production.mother_starter'); ?></span><strong><?php echo number_format((float)$feedings['seed_starter']['mother_starter'], 0); ?>g</strong></li>
                                <li><span><?php bakery_te('production.flour'); ?></span><strong><?php echo number_format((float)$feedings['seed_starter']['flour'], 0); ?>g</strong></li>
                                <li><span><?php bakery_te('production.water'); ?></span><strong><?php echo number_format((float)$feedings['seed_starter']['water'], 0); ?>g</strong></li>
                            </ul>
                        </section>
                    <?php endif; ?>
                    <?php foreach (['starter' => 'production.total_starter', 'starter_liquido' => 'production.total_liquido'] as $feedKey => $titleKey): ?>
                        <?php if (!isset($feedings[$feedKey])) { continue; } ?>
                        <section class="bd-feed">
                            <h2><?php bakery_te($titleKey); ?></h2>
                            <ul>
                                <?php if (isset($feedings[$feedKey]['seed_starter'])): ?>
                                    <li><span><?php bakery_te('production.seed_starter'); ?></span><strong><?php echo number_format((float)$feedings[$feedKey]['seed_starter'], 0); ?>g</strong></li>
                                <?php endif; ?>
                                <li><span><?php bakery_te('production.flour'); ?></span><strong><?php echo number_format((float)$feedings[$feedKey]['flour'], 0); ?>g</strong></li>
                                <li><span><?php bakery_te('production.water'); ?></span><strong><?php echo number_format((float)$feedings[$feedKey]['water'], 0); ?>g</strong></li>
                                <li class="bd-feed__total"><span><?php bakery_te($titleKey); ?></span><strong><?php echo number_format((float)$feedings[$feedKey]['total_needed'], 0); ?>g</strong></li>
                            </ul>
                        </section>
                    <?php endforeach; ?>
                </div>
            </details>
            <?php echo $bdPhoneFold('bdStarterCard'); ?>
        <?php endif; ?>

        <details class="bd-card" id="bdPullCard" open>
            <summary><?php bakery_te('baker_day.pull_title'); ?></summary>
            <p class="bd-card__lead"><?php bakery_te('baker_day.pull_lead'); ?></p>
            <?php if ($view['pull'] === []): ?>
                <p class="bd-empty"><?php bakery_te('baker_day.pull_empty'); ?></p>
            <?php else: ?>
                <ul class="bm-formula" data-formula-units data-unit-mode="<?php echo htmlspecialchars(bakery_formula_default_unit_mode(true), ENT_QUOTES, 'UTF-8'); ?>">
                    <?php foreach ($view['pull'] as $row): ?>
                        <?php bakery_baker_mix_echo_amount_row($row['name'], $row['unit'], (float)$row['grams'], null); ?>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </details>
        <?php echo $bdPhoneFold('bdPullCard'); ?>

        <?php if ($batches === []): ?>
            <p class="bd-empty"><?php bakery_te('baker_day.empty'); ?></p>
        <?php endif; ?>
        <?php foreach ($batches as $batch): ?>
            <?php
            $doughId = (int)($batch['dough_type_id'] ?? 0);
            $batchCount = (float)($batch['displayed_batches'] ?? 0);
            $batchLabel = bakery_baker_day_format_batches($batchCount);
            $formId = 'bd-batch-' . $doughId;
            $doughState = (string)($batch['completion_state'] ?? 'pending');
            $shapeSummary = [];
            foreach ($batch['products'] as $bp) {
                if ((int)$bp['planned_quantity'] > 0) {
                    $shapeSummary[] = (string)$bp['product_name'] . ' × ' . number_format((int)$bp['planned_quantity']);
                }
            }
            ?>
            <article class="bd-batch bd-batch--<?php echo htmlspecialchars($doughState, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="bd-batch__head">
                    <div>
                        <div class="bd-batch__title-line">
                            <h2><?php echo htmlspecialchars((string)$batch['dough_type_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                            <span class="bd-pill bd-pill--<?php echo htmlspecialchars($doughState, ENT_QUOTES, 'UTF-8'); ?>">
                                <?php
                                if ($doughState === 'complete') {
                                    bakery_te('production.status_done');
                                } elseif ($doughState === 'partial') {
                                    echo htmlspecialchars(bakery_t('baker_day.made_of', [
                                        'made' => number_format((int)$batch['made_units']),
                                        'target' => number_format((int)$batch['planned_units']),
                                    ]), ENT_QUOTES, 'UTF-8');
                                } else {
                                    bakery_te('production.status_to_make');
                                }
                                ?>
                            </span>
                        </div>
                        <p class="bd-batch__meta"><?php echo htmlspecialchars(bakery_baker_day_row_meta_text(
                            (string)$batchLabel,
                            (int)$batch['planned_units']
                        ), ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php if (!empty($batch['pan_dulce_hint'])): ?>
                            <p class="bd-bench-hint">
                                <?php echo htmlspecialchars(bakery_t('production.batch_left_values', [
                                    'gallons' => rtrim(rtrim(number_format((float)$batch['pan_dulce_hint']['gallons'], 2), '0'), '.'),
                                    'trays' => rtrim(rtrim(number_format((float)$batch['pan_dulce_hint']['trays'], 1), '0'), '.'),
                                    'pieces' => number_format((int)$batch['pan_dulce_hint']['pieces']),
                                ]), ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                        <?php endif; ?>
                    </div>
                    <?php if ($craftRole === 'administrator' && $doughId > 0): ?>
                        <div class="bd-stepper">
                            <button class="bd-stepper__btn" type="submit" form="<?php echo htmlspecialchars($formId, ENT_QUOTES, 'UTF-8'); ?>" name="step" value="-0.5" aria-label="<?php bakery_te('baker_day.minus'); ?>">&minus;</button>
                            <form id="<?php echo htmlspecialchars($formId, ENT_QUOTES, 'UTF-8'); ?>" method="post" action="baker_day.php">
                                <?php echo bakery_csrf_field(); ?>
                                <input type="hidden" name="action" value="set_batches">
                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="stage" value="mix">
                                <input type="hidden" name="dough_type_id" value="<?php echo $doughId; ?>">
                                <input type="hidden" name="current_batches" value="<?php echo htmlspecialchars($batchLabel, ENT_QUOTES, 'UTF-8'); ?>">
                                <button class="bd-sr" type="submit" name="step" value="set"><?php bakery_te('baker_day.set'); ?></button>
                                <label class="bd-sr" for="<?php echo htmlspecialchars($formId, ENT_QUOTES, 'UTF-8'); ?>-n"><?php echo htmlspecialchars((string)$batch['dough_type_name'], ENT_QUOTES, 'UTF-8'); ?></label>
                                <input id="<?php echo htmlspecialchars($formId, ENT_QUOTES, 'UTF-8'); ?>-n" class="bd-stepper__input" type="number" name="batches" min="0" max="40" step="0.5" inputmode="decimal" value="<?php echo htmlspecialchars($batchLabel, ENT_QUOTES, 'UTF-8'); ?>">
                            </form>
                            <button class="bd-stepper__btn" type="submit" form="<?php echo htmlspecialchars($formId, ENT_QUOTES, 'UTF-8'); ?>" name="step" value="0.5" aria-label="<?php bakery_te('baker_day.plus'); ?>">+</button>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($shapeSummary !== []): ?>
                    <p class="bd-shape-summary"><?php echo htmlspecialchars(implode(' · ', $shapeSummary), ENT_QUOTES, 'UTF-8'); ?></p>
                <?php endif; ?>
                <ul class="bd-bake-splits">
                    <?php foreach ($batch['products'] as $splitProd): ?>
                        <?php if ((int)($splitProd['planned_quantity'] ?? 0) <= 0 && (string)($splitProd['bake_split_text'] ?? '') === '') { continue; } ?>
                        <li class="bd-bake-split<?php echo !empty($splitProd['short_flag']) ? ' is-short' : ''; ?>">
                            <strong><?php echo bakery_ui_h((string)$splitProd['product_name']); ?></strong>
                            <?php if ((string)($splitProd['bake_split_text'] ?? '') !== ''): ?>
                                <span><?php echo bakery_ui_h((string)$splitProd['bake_split_text']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($splitProd['short_flag'])): ?>
                                <span class="bd-short-flag"><?php echo bakery_ui_h(bakery_baker_day_label('baker_day.short_flag', [], 'Short?', '¿Falta?')); ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <details<?php echo $doughState !== 'complete' ? ' open' : ''; ?>>
                    <summary><?php bakery_te('baker_day.ingredients'); ?></summary>
                    <?php
                    $totalPct = (float)($batch['formula']['total_percentage'] ?? 0);
                    $totalWeight = (float)($batch['total_weight_grams'] ?? 0);
                    $hasFormula = !empty($batch['ingredients']) && $totalPct > 0 && $totalWeight > 0;
                    if ($hasFormula) {
                        bakery_baker_mix_echo_formula(
                            $batch['ingredients'],
                            (float)($batch['formula_dough_grams'] ?? $totalWeight) / ($totalPct / 100),
                            (float)($batch['formula_dough_grams'] ?? $totalWeight),
                            true,
                            $batch['formula_structure'] ?? null,
                            $batch['add_in_rows'] ?? []
                        );
                    } else {
                        echo '<p class="bd-empty">' . htmlspecialchars(bakery_t('baker_day.no_formula'), ENT_QUOTES, 'UTF-8') . '</p>';
                    }
                    ?>
                </details>
            </article>
        <?php endforeach; ?>
        <?php if ($batches !== []): ?>
            <p class="bd-stage-next">
                <a class="bd-btn bd-btn--primary" href="<?php echo htmlspecialchars($bdHref($selectedDate, 'shape'), ENT_QUOTES, 'UTF-8'); ?>">
                    <?php bakery_te('baker_day.go_to_shape'); ?> &rarr;
                </a>
            </p>
        <?php endif; ?>

    <?php elseif ($stage === 'shape'): ?>
        <?php if ($inventoryReady && (int)$progress['left_units'] > 0): ?>
        <div class="bd-stage-bar">
                <form method="post" action="baker_day.php" onsubmit="return confirm(<?php echo htmlspecialchars((string)json_encode(bakery_t('baker_day.confirm_all_prompt', ['count' => number_format((int)$progress['left_units'])]), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>);">
                    <?php echo bakery_csrf_field(); ?>
                    <input type="hidden" name="action" value="confirm_all_remaining">
                    <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="stage" value="shape">
                    <button type="submit" class="bd-btn bd-btn--outline" data-usage-action="confirm_all_remaining">
                        <?php echo htmlspecialchars(bakery_t('baker_day.confirm_all_remaining', ['count' => number_format((int)$progress['left_units'])]), ENT_QUOTES, 'UTF-8'); ?>
                    </button>
                </form>
        </div>
        <?php endif; ?>

        <?php if ($batches === []): ?>
            <p class="bd-empty"><?php bakery_te('baker_day.empty'); ?></p>
        <?php endif; ?>

        <?php foreach ($batches as $batch): ?>
            <?php
            $doughId = (int)($batch['dough_type_id'] ?? 0);
            $doughLeft = (int)($batch['left_units'] ?? 0);
            $doughMade = (int)($batch['made_units'] ?? 0);
            $doughTarget = (int)($batch['planned_units'] ?? 0);
            $doughState = (string)($batch['completion_state'] ?? 'pending');
            ?>
            <article class="bd-batch bd-batch--<?php echo htmlspecialchars($doughState, ENT_QUOTES, 'UTF-8'); ?>" data-dough-card="<?php echo $doughId; ?>">
                <div class="bd-batch__head">
                    <div>
                        <div class="bd-batch__title-line">
                            <h2><?php echo htmlspecialchars((string)$batch['dough_type_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                            <span class="bd-pill bd-pill--<?php echo htmlspecialchars($doughState, ENT_QUOTES, 'UTF-8'); ?>">
                                <?php
                                if ($doughState === 'complete') {
                                    echo '✓ ' . htmlspecialchars(bakery_t('production.status_done'), ENT_QUOTES, 'UTF-8');
                                } else {
                                    echo htmlspecialchars(bakery_t('baker_day.made_left', [
                                        'made' => number_format($doughMade),
                                        'left' => number_format($doughLeft),
                                    ]), ENT_QUOTES, 'UTF-8');
                                }
                                ?>
                            </span>
                        </div>
                        <p class="bd-batch__meta"><?php echo htmlspecialchars(bakery_baker_day_row_meta_text(
                            bakery_baker_day_format_batches((float)($batch['displayed_batches'] ?? 0)),
                            (int)$doughTarget
                        ), ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <?php if ($inventoryReady && $doughId > 0 && $doughLeft > 0): ?>
                        <form method="post" action="baker_day.php" class="bd-dough-done">
                            <?php echo bakery_csrf_field(); ?>
                            <input type="hidden" name="action" value="confirm_dough">
                            <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="stage" value="shape">
                            <input type="hidden" name="dough_type_id" value="<?php echo $doughId; ?>">
                            <?php foreach ($batch['products'] as $expProd): ?>
                                <input type="hidden" name="expected_produced[<?php echo (int)$expProd['product_id']; ?>]" value="<?php echo (int)$expProd['made_quantity']; ?>">
                            <?php endforeach; ?>
                            <button type="submit" class="bd-btn bd-btn--primary" data-usage-action="confirm_dough">
                                ✓ <?php echo htmlspecialchars(bakery_t('baker_day.confirm_dough_btn', ['count' => number_format($doughLeft)]), ENT_QUOTES, 'UTF-8'); ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>

                <details<?php echo $doughLeft > 0 || count($batches) <= 3 ? ' open' : ''; ?>>
                    <summary><?php bakery_te('baker_day.shapes'); ?> (<?php echo count($batch['products']); ?>)</summary>
                    <ul class="bd-shapes">
                        <?php foreach ($batch['products'] as $product): ?>
                            <?php
                            $productId = (int)$product['product_id'];
                            $planned = (int)$product['planned_quantity'];
                            $made = (int)($product['made_quantity'] ?? ($produced[$productId] ?? 0));
                            $left = max(0, $planned - $made);
                            $extraMade = max(0, $made - $planned);
                            $ordered = (int)($product['ordered_quantity'] ?? 0);
                            $stopsCount = (int)($product['stops_count'] ?? 0);
                            $pcsPerTray = (int)($product['pieces_per_tray'] ?? 0);
                            $trayHint = $product['tray_hint'] ?? null;
                            $prodState = (string)($product['completion_state'] ?? ($left === 0 ? 'complete' : 'pending'));
                            ?>
                            <li class="bd-prod bd-prod--<?php echo htmlspecialchars($prodState, ENT_QUOTES, 'UTF-8'); ?><?php echo !empty($product['short_flag']) ? ' bd-prod--short' : ''; ?>"
                                data-product-card="<?php echo $productId; ?>"
                                data-planned="<?php echo $planned; ?>"
                                data-made="<?php echo $made; ?>">
                                <div class="bd-prod__top">
                                    <div class="bd-prod__info">
                                        <h3 class="bd-prod__name"><?php echo htmlspecialchars((string)$product['product_name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                        <?php if (!empty($product['short_flag'])): ?>
                                            <p class="bd-short-flag"><?php echo bakery_ui_h(bakery_baker_day_label('baker_day.short_flag', [], 'Short?', '¿Falta?')); ?></p>
                                        <?php endif; ?>
                                        <?php if (!empty($product['bake_split_text'])): ?>
                                            <p class="bd-bake-split__text"><?php echo bakery_ui_h((string)$product['bake_split_text']); ?></p>
                                        <?php endif; ?>
                                        <?php if (!empty($product['make_ahead_text'])): ?>
                                            <p class="bd-make-ahead__line"><?php echo htmlspecialchars((string)$product['make_ahead_text'], ENT_QUOTES, 'UTF-8'); ?></p>
                                        <?php endif; ?>
                                        <p class="bd-prod__sub">
                                            <?php if (!empty($product['weight_grams'])): ?>
                                                <span><?php echo number_format((int)$product['weight_grams']); ?>g</span>
                                            <?php endif; ?>
                                            <?php if ($stopsCount > 0 || $ordered > 0): ?>
                                                <span><?php echo htmlspecialchars(bakery_baker_day_ordered_stops_text($ordered, $stopsCount), ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php endif; ?>
                                            <?php if ($ordered > $planned): ?>
                                                <strong class="bd-prod__short-tag"><?php echo htmlspecialchars(bakery_t('baker_day.orders_need_more', [
                                                    'short' => number_format($ordered - $planned),
                                                ]), ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <?php endif; ?>
                                        </p>
                                        <?php if (is_array($trayHint) && ((int)$trayHint['trays'] > 0 || (int)$trayHint['loose'] > 0)): ?>
                                            <p class="bd-bench-hint bd-bench-hint--sm">
                                                <?php echo htmlspecialchars(bakery_t('production.tray_hint', [
                                                    'trays' => number_format((int)$trayHint['trays']),
                                                    'loose' => number_format((int)$trayHint['loose']),
                                                    'per_tray' => number_format((int)$trayHint['pieces_per_tray']),
                                                ]), ENT_QUOTES, 'UTF-8'); ?>
                                            </p>
                                        <?php endif; ?>
                                    </div>

                                    <div class="bd-prod__counts">
                                        <div class="bd-count">
                                            <span><?php bakery_te('production.bake_target'); ?></span>
                                            <strong><?php echo number_format($planned); ?></strong>
                                        </div>
                                        <div class="bd-count bd-count--made">
                                            <span><?php bakery_te('production.made'); ?></span>
                                            <strong data-made-val><?php echo number_format($made); ?></strong>
                                        </div>
                                        <div class="bd-count <?php echo $left > 0 ? 'bd-count--left' : 'bd-count--done'; ?>">
                                            <span><?php bakery_te('production.left'); ?></span>
                                            <strong data-left-val><?php echo number_format($left); ?></strong>
                                        </div>
                                    </div>
                                </div>

                                <div class="bd-prod__actions">
                                    <?php if ($inventoryReady && $left > 0): ?>
                                        <form method="post" action="baker_day.php" class="bd-confirm-form" data-ajax-confirm>
                                            <?php echo bakery_csrf_field(); ?>
                                            <input type="hidden" name="action" value="confirm_product">
                                            <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="stage" value="shape">
                                            <input type="hidden" name="product_id" value="<?php echo $productId; ?>">
                                            <input type="hidden" name="quantity" value="<?php echo $left; ?>" data-confirm-qty>
                                            <input type="hidden" name="expected_produced" value="<?php echo $made; ?>" data-expected-made>
                                            <button type="submit" class="bd-btn bd-btn--done" data-usage-action="confirm_product">
                                                ✓ <?php echo htmlspecialchars(bakery_t('baker_day.done_add', ['count' => number_format($left)]), ENT_QUOTES, 'UTF-8'); ?>
                                            </button>
                                        </form>
                                        <?php if ($pcsPerTray > 1 && $left > $pcsPerTray): ?>
                                            <form method="post" action="baker_day.php" class="bd-confirm-form" data-ajax-confirm>
                                                <?php echo bakery_csrf_field(); ?>
                                                <input type="hidden" name="action" value="confirm_product">
                                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="stage" value="shape">
                                                <input type="hidden" name="product_id" value="<?php echo $productId; ?>">
                                                <input type="hidden" name="quantity" value="<?php echo $pcsPerTray; ?>">
                                                <input type="hidden" name="expected_produced" value="<?php echo $made; ?>" data-expected-made>
                                                <button type="submit" class="bd-btn bd-btn--tray" data-usage-action="confirm_tray">
                                                    <?php echo htmlspecialchars(bakery_t('baker_day.add_one_tray', ['count' => number_format($pcsPerTray)]), ENT_QUOTES, 'UTF-8'); ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="bd-done-pill" data-done-badge>
                                            ✓ <?php echo htmlspecialchars(bakery_t('baker_day.confirmed_total', ['count' => number_format($made)]), ENT_QUOTES, 'UTF-8'); ?>
                                            <?php if ($extraMade > 0): ?>
                                                (<?php echo '+' . number_format($extraMade); ?>)
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <details class="bd-prod__more">
                                    <summary><?php bakery_te('baker_day.more_adjust'); ?></summary>
                                    <div class="bd-prod__drawer">
                                        <?php if ($inventoryReady): ?>
                                            <form method="post" action="baker_day.php" class="bd-inline-form">
                                                <?php echo bakery_csrf_field(); ?>
                                                <input type="hidden" name="action" value="confirm_product">
                                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="stage" value="shape">
                                                <input type="hidden" name="product_id" value="<?php echo $productId; ?>">
                                                <input type="hidden" name="expected_produced" value="<?php echo $made; ?>" data-expected-made>
                                                <label>
                                                    <span><?php bakery_te('baker_day.partial_good'); ?></span>
                                                    <input type="number" name="quantity" min="0" step="1" inputmode="numeric" value="0">
                                                </label>
                                                <label>
                                                    <span><?php bakery_te('production.waste_now'); ?></span>
                                                    <input type="number" name="waste" min="0" step="1" inputmode="numeric" value="0">
                                                </label>
                                                <button type="submit" class="bd-btn bd-btn--primary"><?php bakery_te('baker_day.record_batch'); ?></button>
                                            </form>

                                            <form method="post" action="baker_day.php" class="bd-inline-form">
                                                <?php echo bakery_csrf_field(); ?>
                                                <input type="hidden" name="action" value="set_produced">
                                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="stage" value="shape">
                                                <input type="hidden" name="product_id" value="<?php echo $productId; ?>">
                                                <input type="hidden" name="expected_produced" value="<?php echo $made; ?>" data-expected-made>
                                                <label>
                                                    <span><?php bakery_te('baker_day.correct_made_label'); ?></span>
                                                    <input type="number" name="actual_produced" min="0" step="1" inputmode="numeric" value="<?php echo $made; ?>" data-actual-made-input>
                                                </label>
                                                <button type="submit" class="bd-btn bd-btn--outline"><?php bakery_te('baker_day.save_made'); ?></button>
                                            </form>
                                        <?php endif; ?>

                                        <?php if ($craftRole === 'administrator'): ?>
                                            <form method="post" action="baker_day.php" class="bd-shape">
                                                <?php echo bakery_csrf_field(); ?>
                                                <input type="hidden" name="action" value="set_shape">
                                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="stage" value="shape">
                                                <input type="hidden" name="product_id" value="<?php echo $productId; ?>">
                                                <label for="shape-<?php echo $productId; ?>"><?php bakery_te('baker_day.plan_target_label'); ?></label>
                                                <input id="shape-<?php echo $productId; ?>" type="number" name="quantity" min="0" step="1" inputmode="numeric" value="<?php echo $planned; ?>">
                                                <button type="submit"><?php bakery_te('baker_day.set'); ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </details>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            </article>
        <?php endforeach; ?>

    <?php elseif ($stage === 'pack'): ?>
        <?php
        $packById = [];
        $totalOrderedUnits = 0;
        foreach ($view['pack'] as $product) {
            $pid = (int)$product['product_id'];
            $packById[$pid] = $product;
            $totalOrderedUnits += (int)$product['ordered'];
        }
        $packIds = array_values(array_unique(array_merge(array_keys($packById), array_map('intval', array_keys($working)))));
        $packRows = [];
        $totalConfirmedForPack = 0;
        $unconfirmedOrderedUnits = 0;
        foreach ($packIds as $productId) {
            $productId = (int)$productId;
            $shaped = (int)($working[$productId] ?? 0);
            $packed = $packById[$productId] ?? null;
            $ordered = $packed ? (int)$packed['ordered'] : 0;
            $inv = $inventory[$productId] ?? ['produced' => 0, 'available' => 0, 'loaded' => 0];
            $made = (int)$inv['produced'];
            $covered = (int)$inv['available'] + (int)$inv['loaded'];
            $effectiveOutput = max($made, $covered);
            if ($shaped <= 0 && $ordered <= 0 && $effectiveOutput <= 0) {
                continue;
            }
            $aheadRow = $makeAheadByProduct[$productId] ?? [];
            $alreadyMade = bakery_baker_day_make_ahead_later($aheadRow);
            $totalConfirmedForPack += $made;
            if (!$alreadyMade && $ordered > $effectiveOutput) {
                $unconfirmedOrderedUnits += ($ordered - $effectiveOutput);
            }
            $name = $packed['product_name'] ?? '';
            if ($name === '') {
                foreach ($batches as $batch) {
                    foreach ($batch['products'] as $product) {
                        if ((int)$product['product_id'] === $productId) {
                            $name = (string)$product['product_name'];
                            break 2;
                        }
                    }
                }
            }
            $packRows[] = [
                'product_id' => $productId,
                'product_name' => $name !== '' ? $name : ('#' . $productId),
                'shaped' => $shaped,
                'ordered' => $ordered,
                'made' => $made,
                'covered' => $effectiveOutput,
                'short_output' => $alreadyMade ? 0 : max(0, $ordered - $effectiveOutput),
                'extra_output' => max(0, $effectiveOutput - $ordered),
                'piles' => $packed['piles'] ?? [],
                'already_made' => $alreadyMade,
            ];
        }
        usort($packRows, static function (array $a, array $b): int {
            return strcasecmp($a['product_name'], $b['product_name']);
        });
        $checkedMap = $packProgress['checked_map'] ?? [];
        $packProgressReady = !empty($packProgress['ready']);
        // Shortage is known per product, not per driver or customer line, so the
        // badge on each line says it is the product's total ("Faltan 14 en total").
        $shortByProductId = [];
        $bdShortTotalText = static function (int $short): string {
            return bakery_t($short === 1 ? 'baker_day.short_total_one' : 'baker_day.short_total_many', [
                'count' => number_format($short),
            ]);
        };
        foreach ($packRows as $pr) {
            if ((int)$pr['short_output'] > 0) {
                $shortByProductId[(int)$pr['product_id']] = (int)$pr['short_output'];
            }
        }
        ?>

        <section class="bd-output-strip" aria-label="<?php bakery_te('baker_day.output_strip_aria'); ?>">
            <div class="bd-output-metrics">
                <div>
                    <span><?php bakery_te('baker_day.output_made'); ?></span>
                    <strong><?php echo number_format($totalConfirmedForPack); ?></strong>
                </div>
                <div>
                    <span><?php bakery_te('baker_day.output_orders'); ?></span>
                    <strong><?php echo number_format($totalOrderedUnits); ?></strong>
                </div>
                <div>
                    <span><?php bakery_te('pack_list.packed_lines'); ?></span>
                    <strong id="bdPackCountLabel"><?php echo number_format((int)$packProgress['checked_count']) . '/' . number_format((int)$packProgress['total_lines']); ?></strong>
                </div>
            </div>
            <?php if ($inventoryReady && (int)$progress['left_units'] > 0): ?>
                <?php // The warning stays in view; on a phone its two buttons fold under it. ?>
                <details class="bd-output-warn" id="bdOutputWarn" open>
                    <summary><?php echo htmlspecialchars(bakery_t('baker_day.pack_unconfirmed_warn', [
                        'count' => number_format((int)$progress['left_units']),
                    ]), ENT_QUOTES, 'UTF-8'); ?></summary>
                    <div class="bd-output-warn__actions">
                        <a class="bd-btn bd-btn--outline" href="<?php echo htmlspecialchars($bdHref($selectedDate, 'shape'), ENT_QUOTES, 'UTF-8'); ?>">
                            <?php bakery_te('baker_day.open_shape_confirm'); ?>
                        </a>
                        <form method="post" action="baker_day.php" onsubmit="return confirm(<?php echo htmlspecialchars((string)json_encode(bakery_t('baker_day.confirm_all_prompt', ['count' => number_format((int)$progress['left_units'])]), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>);">
                            <?php echo bakery_csrf_field(); ?>
                            <input type="hidden" name="action" value="confirm_all_remaining">
                            <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="stage" value="pack">
                            <input type="hidden" name="pack" value="<?php echo htmlspecialchars($packView, ENT_QUOTES, 'UTF-8'); ?>">
                            <button type="submit" class="bd-btn bd-btn--primary" data-usage-action="confirm_all_remaining">
                                ✓ <?php bakery_te('baker_day.confirm_bake_now'); ?>
                            </button>
                        </form>
                    </div>
                </details>
                <?php echo $bdPhoneFold('bdOutputWarn'); ?>
            <?php endif; ?>
        </section>

        <nav class="bd-pack-view bd-pack-view--three" aria-label="<?php bakery_te('baker_day.pack_view_aria'); ?>">
            <?php foreach ([
                'product' => 'baker_day.pack_by_product',
                'driver' => 'baker_day.pack_by_driver',
                'customer' => 'baker_day.pack_by_customer',
            ] as $packKey => $packLabel): ?>
                <?php $packHref = $bdHref($selectedDate, 'pack', $packKey); ?>
                <a class="<?php echo $packView === $packKey ? 'is-active' : ''; ?>" href="<?php echo htmlspecialchars($packHref, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $packView === $packKey ? ' aria-current="page"' : ''; ?>><?php bakery_te($packLabel); ?></a>
            <?php endforeach; ?>
        </nav>

        <?php // An empty counter card moves below the products so phones see a product first. ?>
        <?php ob_start(); ?>
        <details class="bd-card"<?php echo $view['counter'] !== [] ? ' open' : ''; ?>>
            <summary><?php bakery_te('baker_day.capp_counter'); ?> (<?php echo count($view['counter']); ?>)</summary>
            <p class="bd-card__lead"><?php bakery_te('baker_day.capp_counter_lead'); ?></p>
            <?php if ($view['counter'] === []): ?>
                <p class="bd-empty"><?php bakery_te('baker_day.capp_counter_empty'); ?></p>
            <?php else: ?>
                <ul class="bd-counter">
                    <?php foreach ($view['counter'] as $slip): ?>
                        <li>
                            <strong><?php echo htmlspecialchars($slip['customer_name'] !== '' ? $slip['customer_name'] : bakery_t('baker_day.pile_capp'), ENT_QUOTES, 'UTF-8'); ?></strong>
                            <span><?php echo htmlspecialchars($slip['order_text'], ENT_QUOTES, 'UTF-8'); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </details>
        <?php
        $counterCardHtml = (string)ob_get_clean();
        $counterCardLast = $view['counter'] === [];
        if (!$counterCardLast) {
            echo $counterCardHtml;
        }
        ?>

        <?php if ($packView === 'driver'): ?>
            <?php $destinations = bakery_baker_day_pack_destinations($packRows); ?>
            <?php if ($destinations === []): ?>
                <p class="bd-empty"><?php bakery_te('baker_day.pack_summary_empty'); ?></p>
            <?php endif; ?>
            <?php foreach ($destinations as $group): ?>
                <?php
                $summaryParts = [];
                $groupKeys = [];
                $groupChecked = 0;
                foreach ($group['products'] as $product) {
                    $summaryParts[] = (string)$product['product_name'] . ' ' . number_format((int)$product['quantity']);
                    foreach ($product['stops'] as $st) {
                        $lk = (string)($st['line_key'] ?? '');
                        if ($lk !== '') {
                            $groupKeys[$lk] = true;
                            if (isset($checkedMap[$lk])) {
                                $groupChecked++;
                            }
                        }
                    }
                }
                $groupTotalLines = count($groupKeys);
                $groupAllPacked = $groupTotalLines > 0 && $groupChecked >= $groupTotalLines;
                $summary = $summaryParts !== [] ? implode(' · ', $summaryParts) : bakery_t('baker_day.pack_summary_empty');
                ?>
                <article class="bd-batch<?php echo $groupAllPacked ? ' bd-batch--complete' : ''; ?>">
                    <div class="bd-batch__head">
                        <div>
                            <div class="bd-batch__title-line">
                                <h2><?php echo htmlspecialchars(bakery_baker_day_pile_label($group), ENT_QUOTES, 'UTF-8'); ?></h2>
                                <?php if ($groupTotalLines > 0): ?>
                                    <span class="bd-pill <?php echo $groupAllPacked ? 'bd-pill--complete' : 'bd-pill--pending'; ?>">
                                        <?php echo $groupAllPacked ? '✓ ' . htmlspecialchars(bakery_t('pack_list.covered'), ENT_QUOTES, 'UTF-8') : ($groupChecked . '/' . $groupTotalLines); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <p class="bd-batch__meta"><?php echo htmlspecialchars(number_format((int)$group['quantity']) . ' · ' . $summary, ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                        <?php if ($packProgressReady && $groupTotalLines > 0 && !$groupAllPacked): ?>
                            <form method="post" action="baker_day.php">
                                <?php echo bakery_csrf_field(); ?>
                                <input type="hidden" name="action" value="pack_pile">
                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="stage" value="pack">
                                <input type="hidden" name="pack" value="driver">
                                <input type="hidden" name="line_keys" value="<?php echo htmlspecialchars(implode(',', array_keys($groupKeys)), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="bd-btn bd-btn--outline"><?php bakery_te('baker_day.pack_pile_btn'); ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <details<?php echo !$groupAllPacked ? ' open' : ''; ?>>
                        <summary><?php bakery_te('baker_day.products'); ?> (<?php echo count($group['products']); ?>)</summary>
                        <?php foreach ($group['products'] as $product): ?>
                            <?php $pShort = $shortByProductId[(int)$product['product_id']] ?? 0; ?>
                            <section class="bd-pile">
                                <h3>
                                    <?php echo htmlspecialchars((string)$product['product_name'] . ' · ' . number_format((int)$product['quantity']), ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if ($inventoryReady && $pShort > 0): ?>
                                        <span class="bd-short-inline"><?php echo htmlspecialchars($bdShortTotalText($pShort), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                </h3>
                                <ul>
                                    <?php foreach ($product['stops'] as $stop): ?>
                                        <?php
                                        $lk = (string)($stop['line_key'] ?? '');
                                        $isChk = $lk !== '' && isset($checkedMap[$lk]);
                                        ?>
                                        <li class="bd-pack-stop<?php echo $isChk ? ' is-checked' : ''; ?>" data-pack-line="<?php echo htmlspecialchars($lk, ENT_QUOTES, 'UTF-8'); ?>">
                                            <?php if ($packProgressReady && $lk !== ''): ?>
                                                <button type="button" class="bd-check<?php echo $isChk ? ' is-checked' : ''; ?>" data-toggle-pack="<?php echo htmlspecialchars($lk, ENT_QUOTES, 'UTF-8'); ?>" aria-pressed="<?php echo $isChk ? 'true' : 'false'; ?>" aria-label="<?php bakery_te('pack_list.mark_packed'); ?>"><?php echo $isChk ? '✓' : ''; ?></button>
                                            <?php endif; ?>
                                            <span class="bd-pack-stop__name"><?php echo htmlspecialchars((string)$stop['customer_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php if (!empty($stop['standing_fallback'])): ?>
                                                <span class="bd-no-stop"><?php echo bakery_ui_h(bakery_baker_day_label('baker_day.no_stop_yet', [], 'no stop yet', 'sin parada aún')); ?></span>
                                            <?php endif; ?>
                                            <?php if ((string)$group['kind'] !== 'driver' && trim((string)($stop['driver_name'] ?? '')) !== ''): ?>
                                                <em><?php echo htmlspecialchars(bakery_t('baker_day.carried_by', ['driver' => (string)$stop['driver_name']]), ENT_QUOTES, 'UTF-8'); ?></em>
                                            <?php endif; ?>
                                            <strong><?php echo number_format((int)$stop['quantity']); ?></strong>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </section>
                        <?php endforeach; ?>
                    </details>
                </article>
            <?php endforeach; ?>

        <?php elseif ($packView === 'customer'): ?>
            <?php $customersList = $view['pack_customers'] ?? []; ?>
            <?php if ($customersList === []): ?>
                <p class="bd-empty"><?php bakery_te('baker_day.pack_summary_empty'); ?></p>
            <?php endif; ?>
            <?php foreach ($customersList as $cust): ?>
                <?php
                $custKeys = [];
                $custChecked = 0;
                foreach ($cust['products'] as $cp) {
                    $lk = (string)($cp['line_key'] ?? '');
                    if ($lk !== '') {
                        $custKeys[$lk] = true;
                        if (isset($checkedMap[$lk])) {
                            $custChecked++;
                        }
                    }
                }
                $custTotal = count($custKeys);
                $custDone = $custTotal > 0 && $custChecked >= $custTotal;
                $destTag = $cust['pile_kind'] !== 'route'
                    ? bakery_baker_day_pile_label(['kind' => $cust['pile_kind']])
                    : ($cust['driver_name'] !== '' ? $cust['driver_name'] : bakery_t('baker_day.unassigned'));
                ?>
                <article class="bd-batch<?php echo $custDone ? ' bd-batch--complete' : ''; ?>">
                    <div class="bd-batch__head">
                        <div>
                            <div class="bd-batch__title-line">
                                <h2><?php echo htmlspecialchars((string)$cust['customer_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                                <span class="bd-pill <?php echo $custDone ? 'bd-pill--complete' : 'bd-pill--pending'; ?>">
                                    <?php echo $custDone ? '✓' : ($custChecked . '/' . $custTotal); ?>
                                </span>
                            </div>
                            <p class="bd-batch__meta"><?php echo htmlspecialchars(number_format((int)$cust['quantity']) . ' · ' . $destTag, ENT_QUOTES, 'UTF-8'); ?><?php if (!empty($cust['standing_fallback'])): ?> <span class="bd-no-stop"><?php echo bakery_ui_h(bakery_baker_day_label('baker_day.no_stop_yet', [], 'no stop yet', 'sin parada aún')); ?></span><?php endif; ?></p>
                        </div>
                        <?php if ($packProgressReady && $custTotal > 0 && !$custDone): ?>
                            <form method="post" action="baker_day.php">
                                <?php echo bakery_csrf_field(); ?>
                                <input type="hidden" name="action" value="pack_pile">
                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="stage" value="pack">
                                <input type="hidden" name="pack" value="customer">
                                <input type="hidden" name="line_keys" value="<?php echo htmlspecialchars(implode(',', array_keys($custKeys)), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="bd-btn bd-btn--outline"><?php bakery_te('baker_day.pack_pile_btn'); ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <section class="bd-pile">
                        <ul>
                            <?php foreach ($cust['products'] as $cp): ?>
                                <?php
                                $lk = (string)($cp['line_key'] ?? '');
                                $isChk = $lk !== '' && isset($checkedMap[$lk]);
                                $pShort = $shortByProductId[(int)$cp['product_id']] ?? 0;
                                ?>
                                <li class="bd-pack-stop<?php echo $isChk ? ' is-checked' : ''; ?>" data-pack-line="<?php echo htmlspecialchars($lk, ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php if ($packProgressReady && $lk !== ''): ?>
                                        <button type="button" class="bd-check<?php echo $isChk ? ' is-checked' : ''; ?>" data-toggle-pack="<?php echo htmlspecialchars($lk, ENT_QUOTES, 'UTF-8'); ?>" aria-pressed="<?php echo $isChk ? 'true' : 'false'; ?>" aria-label="<?php bakery_te('pack_list.mark_packed'); ?>"><?php echo $isChk ? '✓' : ''; ?></button>
                                    <?php endif; ?>
                                    <span class="bd-pack-stop__name">
                                        <?php echo htmlspecialchars((string)$cp['product_name'], ENT_QUOTES, 'UTF-8'); ?>
                                        <?php if ($inventoryReady && $pShort > 0): ?>
                                            <span class="bd-short-inline"><?php echo htmlspecialchars($bdShortTotalText($pShort), ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php endif; ?>
                                    </span>
                                    <strong><?php echo number_format((int)$cp['quantity']); ?></strong>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                </article>
            <?php endforeach; ?>

        <?php else: ?>
            <?php if ($packRows === []): ?>
                <p class="bd-empty"><?php bakery_te('baker_day.pack_summary_empty'); ?></p>
            <?php endif; ?>
            <?php foreach ($packRows as $row): ?>
                <?php
                $summaryParts = [];
                $rowKeys = [];
                $rowChecked = 0;
                foreach ($row['piles'] as $pile) {
                    $summaryParts[] = bakery_baker_day_pile_label($pile) . ' ' . number_format((int)$pile['quantity']);
                    foreach ($pile['stops'] as $st) {
                        $lk = (string)($st['line_key'] ?? '');
                        if ($lk !== '') {
                            $rowKeys[$lk] = true;
                            if (isset($checkedMap[$lk])) {
                                $rowChecked++;
                            }
                        }
                    }
                }
                $rowTotalLines = count($rowKeys);
                $rowAllPacked = $rowTotalLines > 0 && $rowChecked >= $rowTotalLines;
                $summary = $summaryParts !== [] ? implode(' · ', $summaryParts) : bakery_t('baker_day.pack_summary_empty');
                ?>
                <article class="bd-batch<?php echo $rowAllPacked ? ' bd-batch--complete' : ''; ?>">
                    <div class="bd-batch__head">
                        <div>
                            <div class="bd-batch__title-line">
                                <h2><?php echo htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                                <?php if ($inventoryReady): ?>
                                    <?php if ((int)$row['short_output'] > 0): ?>
                                        <span class="bd-pill bd-pill--warn">
                                            <?php echo htmlspecialchars(bakery_t('baker_day.made_vs_orders_short', [
                                                'made' => number_format((int)$row['covered']),
                                                'orders' => number_format((int)$row['ordered']),
                                                'short' => number_format((int)$row['short_output']),
                                            ]), ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="bd-pill bd-pill--complete">
                                            ✓ <?php echo htmlspecialchars(bakery_t('baker_day.made_vs_orders_ok', [
                                                'made' => number_format((int)$row['covered']),
                                                'orders' => number_format((int)$row['ordered']),
                                            ]), ENT_QUOTES, 'UTF-8'); ?>
                                            <?php if ((int)$row['extra_output'] > 0): ?>
                                                (+<?php echo number_format((int)$row['extra_output']); ?>)
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <p class="bd-batch__meta"><?php echo htmlspecialchars($summary, ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php
                            $aheadRow = $makeAheadByProduct[(int)$row['product_id']] ?? [];
                            $gapNeeded = !empty($aheadRow['ahead_quantity']) && count($aheadRow['ahead_cover_dates'] ?? []) > 1 && empty($aheadRow['made_on'])
                                ? (int)$aheadRow['ahead_quantity']
                                : (int)$row['ordered'];
                            ?>
                            <?php if (!empty($row['already_made'])): ?>
                                <p class="bd-gap"><?php bakery_te('baker_day.make_ahead_already_made'); ?></p>
                            <?php elseif (bakery_baker_day_pack_gap((int)$row['shaped'], (int)$row['ordered'], $aheadRow)): ?>
                                <p class="bd-gap"><?php echo htmlspecialchars(bakery_t('baker_day.gap', [
                                    'bake' => number_format((int)$row['shaped']),
                                    'orders' => number_format($gapNeeded),
                                ]), ENT_QUOTES, 'UTF-8'); ?></p>
                            <?php endif; ?>
                        </div>
                        <?php if ($packProgressReady && $rowTotalLines > 0 && !$rowAllPacked): ?>
                            <form method="post" action="baker_day.php">
                                <?php echo bakery_csrf_field(); ?>
                                <input type="hidden" name="action" value="pack_pile">
                                <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="stage" value="pack">
                                <input type="hidden" name="pack" value="product">
                                <input type="hidden" name="line_keys" value="<?php echo htmlspecialchars(implode(',', array_keys($rowKeys)), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="bd-btn bd-btn--outline"><?php bakery_te('baker_day.pack_pile_btn'); ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <details<?php echo !$rowAllPacked ? ' open' : ''; ?>>
                        <summary><?php bakery_te('baker_day.stops'); ?> (<?php echo $rowTotalLines; ?>)</summary>
                        <?php if ($row['piles'] === []): ?>
                            <p class="bd-empty"><?php bakery_te('baker_day.pack_summary_empty'); ?></p>
                        <?php else: ?>
                            <?php foreach ($row['piles'] as $pile): ?>
                                <section class="bd-pile">
                                    <h3><?php echo htmlspecialchars(bakery_baker_day_pile_label($pile) . ' · ' . number_format((int)$pile['quantity']), ENT_QUOTES, 'UTF-8'); ?></h3>
                                    <ul>
                                        <?php foreach ($pile['stops'] as $stop): ?>
                                            <?php
                                            $lk = (string)($stop['line_key'] ?? '');
                                            $isChk = $lk !== '' && isset($checkedMap[$lk]);
                                            ?>
                                            <li class="bd-pack-stop<?php echo $isChk ? ' is-checked' : ''; ?>" data-pack-line="<?php echo htmlspecialchars($lk, ENT_QUOTES, 'UTF-8'); ?>">
                                                <?php if ($packProgressReady && $lk !== ''): ?>
                                                    <button type="button" class="bd-check<?php echo $isChk ? ' is-checked' : ''; ?>" data-toggle-pack="<?php echo htmlspecialchars($lk, ENT_QUOTES, 'UTF-8'); ?>" aria-pressed="<?php echo $isChk ? 'true' : 'false'; ?>" aria-label="<?php bakery_te('pack_list.mark_packed'); ?>"><?php echo $isChk ? '✓' : ''; ?></button>
                                                <?php endif; ?>
                                                <span class="bd-pack-stop__name"><?php echo htmlspecialchars((string)$stop['customer_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                <?php if (!empty($stop['standing_fallback'])): ?>
                                                    <span class="bd-no-stop"><?php echo bakery_ui_h(bakery_baker_day_label('baker_day.no_stop_yet', [], 'no stop yet', 'sin parada aún')); ?></span>
                                                <?php endif; ?>
                                                <?php if ((string)($pile['kind'] ?? '') !== 'driver' && trim((string)($stop['driver_name'] ?? '')) !== ''): ?>
                                                    <em><?php echo htmlspecialchars(bakery_t('baker_day.carried_by', ['driver' => (string)$stop['driver_name']]), ENT_QUOTES, 'UTF-8'); ?></em>
                                                <?php endif; ?>
                                                <strong><?php echo number_format((int)$stop['quantity']); ?></strong>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </section>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </details>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($counterCardLast) { echo $counterCardHtml; } ?>
    <?php endif; ?>
    <?php // inventory-tab: panel
    require_once __DIR__ . '/includes/baker_stock.php'; bakery_baker_stock_render_panel($db, $craftUser, $bakerLineIds, $selectedDate); ?>

    <?php if ($craftRole === 'administrator' && ($stage === 'mix' || $stage === 'shape') && $view['addable'] !== []): ?>
        <form method="post" action="baker_day.php" class="bd-add">
            <?php echo bakery_csrf_field(); ?>
            <input type="hidden" name="action" value="add_dough">
            <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="stage" value="<?php echo htmlspecialchars($stage, ENT_QUOTES, 'UTF-8'); ?>">
            <label for="bd-add-dough"><?php bakery_te('baker_day.add_dough'); ?></label>
            <select id="bd-add-dough" name="dough_type_id" required>
                <?php foreach ($view['addable'] as $dough): ?>
                    <option value="<?php echo (int)$dough['id']; ?>"><?php echo htmlspecialchars($dough['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit"><?php bakery_te('baker_day.add'); ?></button>
        </form>
    <?php endif; ?>

    <?php if ($craftRole === 'administrator' && $stage !== 'inventory'): ?>
        <form method="post" action="baker_day.php" class="bd-publish">
            <?php echo bakery_csrf_field(); ?>
            <input type="hidden" name="action" value="publish">
            <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="stage" value="<?php echo htmlspecialchars($stage, ENT_QUOTES, 'UTF-8'); ?>">
            <?php if ($stage === 'pack' && $packView !== 'product'): ?>
                <input type="hidden" name="pack" value="<?php echo htmlspecialchars($packView, ENT_QUOTES, 'UTF-8'); ?>">
            <?php endif; ?>
            <button type="submit"<?php echo $canPublish ? '' : ' disabled'; ?>><?php echo htmlspecialchars($publishLabel, ENT_QUOTES, 'UTF-8'); ?></button>
        </form>
    <?php endif; ?>
</div>
<?php require_once 'includes/ui.php'; echo bakery_ui_script_tag(); ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var storageKey = 'bakery.formulaUnitMode';
    var modes = ['g', 'lb', 'gal'];
    function applyFormulaUnitMode(mode) {
        if (modes.indexOf(mode) === -1) mode = 'g';
        document.querySelectorAll('[data-formula-units]').forEach(function (el) {
            el.setAttribute('data-unit-mode', mode);
        });
        document.querySelectorAll('.formula-unit-btn').forEach(function (btn) {
            var on = btn.getAttribute('data-unit') === mode;
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-checked', on ? 'true' : 'false');
        });
        try { localStorage.setItem(storageKey, mode); } catch (err) {}
    }
    var saved = null;
    try { saved = localStorage.getItem(storageKey); } catch (err) {}
    if (saved) applyFormulaUnitMode(saved);
    document.querySelectorAll('.formula-unit-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            applyFormulaUnitMode(btn.getAttribute('data-unit'));
        });
    });

    var root = document.getElementById('bakerDayRoot');
    if (!root) return;
    var dateVal = root.getAttribute('data-date') || '';
    var csrf = root.getAttribute('data-csrf') || '';
    var toast = document.getElementById('bdToast');
    var copy = <?php echo json_encode([
        'progress_made' => bakery_t('baker_day.progress_made', ['made' => '__MADE__', 'target' => '__TARGET__']),
        'progress_left' => bakery_t('baker_day.progress_left', ['left' => '__LEFT__']),
        'progress_all_done' => bakery_t('baker_day.progress_all_done'),
        'confirmed_total' => bakery_t('baker_day.confirmed_total', ['count' => '__COUNT__']),
    ], JSON_UNESCAPED_UNICODE); ?>;

    function showToast(msg) {
        if (!toast || !msg) return;
        toast.textContent = msg;
        if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
            window.BakeryUI.enhanceToast(toast);
        }
        toast.hidden = false;
    }

    document.querySelectorAll('form[data-ajax-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            if (!window.fetch) return;
            ev.preventDefault();
            var btn = form.querySelector('button[type="submit"]');
            if (btn) btn.disabled = true;
            var body = new URLSearchParams(new FormData(form));
            fetch('baker_day.php', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-CSRF-TOKEN': csrf
                },
                body: body.toString(),
                credentials: 'same-origin'
            }).then(function (res) {
                return res.json().then(function (data) { return { ok: res.ok, data: data }; });
            }).then(function (result) {
                if (!result.ok || !result.data || !result.data.ok) {
                    form.submit();
                    return;
                }
                var d = result.data;
                var card = document.querySelector('[data-product-card="' + String(d.product_id) + '"]');
                if (card) {
                    var planned = parseInt(card.getAttribute('data-planned') || '0', 10) || 0;
                    var madeNow = parseInt(d.produced_now, 10) || 0;
                    var leftNow = Math.max(0, planned - madeNow);
                    card.setAttribute('data-made', String(madeNow));
                    var madeEl = card.querySelector('[data-made-val]');
                    var leftEl = card.querySelector('[data-left-val]');
                    if (madeEl) madeEl.textContent = madeNow.toLocaleString();
                    if (leftEl) leftEl.textContent = leftNow.toLocaleString();
                    card.querySelectorAll('[data-expected-made]').forEach(function (inp) {
                        inp.value = String(madeNow);
                    });
                    var actualInp = card.querySelector('[data-actual-made-input]');
                    if (actualInp) actualInp.value = String(madeNow);
                    if (leftNow === 0) {
                        card.classList.remove('bd-prod--pending', 'bd-prod--partial');
                        card.classList.add('bd-prod--complete');
                        var actWrap = card.querySelector('.bd-prod__actions');
                        if (actWrap) {
                            actWrap.innerHTML = '<span class="bd-done-pill">✓ ' +
                                copy.confirmed_total.replace('__COUNT__', madeNow.toLocaleString()) + '</span>';
                        }
                    } else {
                        var qtyInp = card.querySelector('[data-confirm-qty]');
                        if (qtyInp) qtyInp.value = String(leftNow);
                        if (btn) {
                            btn.disabled = false;
                            btn.textContent = btn.textContent.replace(/\+\d[\d,]*/, '+' + leftNow.toLocaleString());
                        }
                    }
                }
                if (d.progress) {
                    var p = d.progress;
                    var pLabel = document.getElementById('bdProgressLabel');
                    var pLeft = document.getElementById('bdProgressLeft');
                    var pFill = document.getElementById('bdProgressFill');
                    var pBox = document.getElementById('bdProgressBox');
                    if (pLabel) {
                        pLabel.textContent = copy.progress_made
                            .replace('__MADE__', Number(p.made_units).toLocaleString())
                            .replace('__TARGET__', Number(p.target_units).toLocaleString());
                    }
                    if (pLeft) {
                        pLeft.textContent = p.all_complete
                            ? copy.progress_all_done
                            : copy.progress_left.replace('__LEFT__', Number(p.left_units).toLocaleString());
                    }
                    if (pFill) pFill.style.width = String(p.percent) + '%';
                    if (pBox) pBox.classList.toggle('is-complete', !!p.all_complete);
                    var shapeBadge = document.querySelector('[data-stage-badge="shape"]');
                    if (shapeBadge) {
                        shapeBadge.textContent = p.all_complete ? '✓' : Number(p.left_units).toLocaleString();
                    }
                }
                showToast(d.message || '');
            }).catch(function () {
                form.submit();
            });
        });
    });

    var packPending = {};
    document.querySelectorAll('[data-toggle-pack]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-toggle-pack') || '';
            if (!key || packPending[key]) return;
            var nextChecked = btn.getAttribute('aria-pressed') !== 'true';
            var row = btn.closest('[data-pack-line]');
            function applyUi(state) {
                btn.classList.toggle('is-checked', state);
                btn.setAttribute('aria-pressed', state ? 'true' : 'false');
                btn.textContent = state ? '✓' : '';
                if (row) row.classList.toggle('is-checked', state);
            }
            applyUi(nextChecked);
            packPending[key] = true;
            var body = new URLSearchParams();
            body.set('action', 'toggle_pack_check');
            body.set('date', dateVal);
            body.set('stage', 'pack');
            body.set('line_key', key);
            body.set('checked', nextChecked ? '1' : '0');
            body.set('csrf_token', csrf);
            fetch('baker_day.php', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-CSRF-TOKEN': csrf
                },
                body: body.toString(),
                credentials: 'same-origin'
            }).then(function (res) { return res.json(); })
              .then(function (data) {
                  if (!data || !data.ok) {
                      applyUi(!nextChecked);
                      return;
                  }
                  if (data.pack_progress) {
                      var lbl = document.getElementById('bdPackCountLabel');
                      if (lbl) {
                          lbl.textContent = Number(data.pack_progress.checked_count).toLocaleString()
                              + '/' + Number(data.pack_progress.total_lines).toLocaleString();
                      }
                      var badge = document.querySelector('[data-stage-badge="pack"]');
                      if (badge) {
                          badge.textContent = data.pack_progress.checked_count >= data.pack_progress.total_lines
                              ? '✓'
                              : (data.pack_progress.checked_count + '/' + data.pack_progress.total_lines);
                      }
                  }
              })
              .catch(function () { applyUi(!nextChecked); })
              .finally(function () { delete packPending[key]; });
        });
    });
});
</script>
<?php require_once 'includes/footer.php'; ?>
