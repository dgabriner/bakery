<?php
/**
 * Driver photo workflow contract checks.
 *
 * These protect the mobile/iPhone recovery paths that are easy to break with
 * markup or responsive-CSS changes, without requiring a camera in CI.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$root = dirname(__DIR__);
$failures = 0;

function driver_photo_assert(string $label, bool $condition): void
{
    global $failures;
    if (!$condition) {
        echo "FAIL  {$label}\n";
        $failures++;
        return;
    }
    echo "PASS  {$label}\n";
}

function driver_photo_section(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    if ($startAt === false) {
        return '';
    }
    $endAt = strpos($source, $end, $startAt + strlen($start));
    if ($endAt === false) {
        return substr($source, $startAt);
    }
    return substr($source, $startAt, $endAt - $startAt);
}

$page = (string)file_get_contents($root . '/driver.php')
    . (string)file_get_contents($root . '/includes/driver_route.js');
$script = (string)file_get_contents($root . '/includes/driver_delivery.js');
$styles = (string)file_get_contents($root . '/css/driver.css');
$header = (string)file_get_contents($root . '/includes/header.php');
$handler = (string)file_get_contents($root . '/includes/photo_handler.php');
$ping = (string)file_get_contents($root . '/driver_session_ping.php');
$csrfScript = (string)file_get_contents($root . '/includes/csrf.js');
$config = (string)file_get_contents($root . '/includes/config.php');
$english = require $root . '/lang/en.php';
$spanish = require $root . '/lang/es.php';

driver_photo_assert(
    'sticky dock uses the same coordinates helper as the rest of the route',
    strpos($page, 'bakery_driver_stop_coords') === false
        && strpos($page, '$dockCoords = bakery_driver_valid_latlng') !== false
);
driver_photo_assert(
    'phone camera input requests the rear camera',
    strpos($page, 'id="deliveryFileInput" accept="image/*" capture="environment"') !== false
);
driver_photo_assert(
    'photo library remains a separate recovery choice',
    strpos($page, 'id="deliveryGalleryInput" accept="image/*"') !== false
        && strpos($page, 'id="deliveryGalleryPickerBtn"') !== false
);
driver_photo_assert(
    'camera screen has a visible mobile status region',
    strpos($page, 'id="deliveryCameraStatus" aria-live="polite"') !== false
);
driver_photo_assert(
    'safe-area CSS is enabled by the viewport meta tag',
    strpos($header, 'viewport-fit=cover') !== false
);
driver_photo_assert(
    'compact layouts choose the native phone camera flow',
    strpos($script, 'function usesCompactCapture()') !== false
        && strpos($script, "window.matchMedia('(max-width: 768px), (pointer: coarse)')") !== false
        && strpos($script, 'function useNativeCamera()') !== false
);
driver_photo_assert(
    'stop open shows Take / Library / Skip without auto-launching the camera',
    strpos($script, 'function openNativeCameraPicker()') !== false
        && strpos($script, 'autoOpenCamera: false') !== false
        && strpos($script, "opts.autoOpenCamera && startStep === 'photo'") !== false
        && strpos($script, 'input.click();') !== false
        && strpos($page, 'openStopDeliveryFromEl(stop, { autoOpenCamera: false })') !== false
        && strpos($script, "setStatus(i18n('native_camera_hint'), '');") !== false
);
driver_photo_assert(
    'Take photo still opens the native picker synchronously on tap',
    strpos($script, "\$('deliveryFilePickerBtn').addEventListener('click'") !== false
        && strpos(driver_photo_section($script, "\$('deliveryFilePickerBtn').addEventListener('click'", "\$('deliveryGalleryPickerBtn').addEventListener('click'"), 'openNativeCameraPicker()') !== false
);
driver_photo_assert(
    'mobile photo actions stay in document flow so Library cannot clip off-screen',
    strpos($styles, 'In-flow action stack') !== false
        && strpos($styles, '#deliveryPhotoModal.delivery-step-photo .delivery-camera-controls') !== false
        && strpos($styles, 'position: static') !== false
        && strpos($styles, '#deliveryPhotoModal.delivery-step-photo .delivery-camera-controls .delivery-gallery-btn') !== false
        && strpos($styles, 'overflow-y: auto') !== false
        && strpos($styles, 'touch-action: pan-y') !== false
);
driver_photo_assert(
    'viewport height re-syncs after OS camera returns',
    strpos($script, 'function syncPhotoModalViewportHeight()') !== false
        && strpos($script, "visualViewport.addEventListener('resize', syncPhotoModalViewportHeight)") !== false
);
driver_photo_assert(
    'driver session refresh returns and applies the current CSRF token',
    strpos($ping, "'csrf_token' => bakery_csrf_token()") !== false
        && strpos($csrfScript, 'window.bakerySetCsrfToken = setToken;') !== false
        && strpos($script, 'async function refreshRouteSession(') !== false
        && strpos($script, 'applyCsrfToken(data.csrf_token);') !== false
);
driver_photo_assert(
    'photo upload and delivery confirmation refresh CSRF immediately before saving',
    substr_count($script, 'await refreshRouteSession();') >= 2
        && substr_count($script, 'refreshRouteSession()') >= 5
        && preg_match_all('/Promise\.all\(\[\s*getCoords\([^)]*\),\s*refreshRouteSession\(\)(\s*\]\)|\.catch\()/', $script) >= 2
        && substr_count($script, 'pingErr.isNetworkError') >= 2
        && substr_count($script, 'throw pingErr;') >= 2
);
driver_photo_assert(
    'a recent session ping is reused so photo and Delivered do not each pay a round trip',
    strpos($script, 'var SESSION_FRESH_MS = 90 * 1000;') !== false
        && strpos($script, 'options && options.force') !== false
        && strpos($script, 'return { ok: true, cached: true };') !== false
);
driver_photo_assert(
    'capture announcements never throw when CustomEvent is missing',
    strpos($script, 'function announceCapture(name)') !== false
        && strpos($script, "typeof CustomEvent === 'function'") !== false
        && strpos($script, "document.dispatchEvent(new CustomEvent('driver:capture") === false
);
driver_photo_assert(
    'returning from the native camera immediately refreshes the route session',
    strpos($script, "window.addEventListener('focus', keepRouteSessionAlive);") !== false
        && strpos($script, "window.addEventListener('pageshow', keepRouteSessionAlive);") !== false
);
driver_photo_assert(
    'periodic session rotation preserves concurrent camera-return requests',
    strpos($config, 'session_regenerate_id(false);') !== false
        && strpos($config, 'sibling request using the prior cookie') !== false
);
driver_photo_assert(
    'PHP session storage and its cookie survive the app session window',
    strpos($config, "ini_set('session.gc_maxlifetime', (string)\$sessionLifetime);") !== false
        && strpos($config, "ini_set('session.cookie_lifetime', (string)\$sessionLifetime);") !== false
        && strpos($config, "'lifetime' => \$sessionLifetime") !== false
);
driver_photo_assert(
    'large mobile photos are normalized to a bounded JPEG',
    strpos($script, '{ maxDimension: 1280, quality: 0.72 }') !== false
        && strpos($script, '{ maxDimension: 1024, quality: 0.65 }') !== false
        && strpos($script, "canvas.toBlob") !== false
        && strpos($script, "'image/jpeg'") !== false
);
driver_photo_assert(
    'mobile images with a missing browser MIME type still reach server validation',
    strpos($script, 'function looksLikeImageFile(file)') !== false
        && strpos($script, 'jpe?g|png|webp|gif|heic|heif') !== false
);

$uploadSection = driver_photo_section($script, 'async function uploadBlob', 'function getEffectivePricePerPiece');
driver_photo_assert(
    'photo upload is not blocked by a GPS request',
    $uploadSection !== '' && strpos($uploadSection, 'await getCoords') === false
);
driver_photo_assert(
    'photo uploads keep same-origin authentication',
    strpos($uploadSection, "credentials: 'same-origin'") !== false
);

$retakeSection = driver_photo_section($script, 'function retakePhotoFlow', 'function maybeEnableGpsTracking');
driver_photo_assert(
    'retake keeps the old proof until replacement upload succeeds',
    $retakeSection !== '' && strpos($retakeSection, 'deletePhoto(') === false
        && strpos($uploadSection, 'await deletePhoto(replacedPhotoId') !== false
);
driver_photo_assert(
    'modal cannot close during prepare, upload, or confirmation',
    strpos($script, 'if (state.uploading || state.preparing || state.submitting) return;') !== false
);
driver_photo_assert(
    'mobile modal locks viewport height to stop toolbar jitter',
    strpos($styles, '--photo-modal-locked-height') !== false
        && strpos($styles, '100svh') !== false
        && strpos($script, 'function lockPhotoModalViewport()') !== false
        && strpos($script, 'function smallViewportCap()') !== false
        && strpos($script, "visualViewport.addEventListener('scroll'") === false
);
driver_photo_assert(
    'phone invoice shell cannot grow past the small viewport',
    strpos($styles, 'min(var(--photo-modal-locked-height, 100svh), 100svh)') !== false
);
$confirmSection = driver_photo_section($script, 'async function confirmDelivery', 'function finishDeliveryUi');
driver_photo_assert(
    'confirm offers save-anyway on every step when the delivered count differs',
    $confirmSection !== ''
        && strpos($confirmSection, "state.currentStep === 'invoice'") === false
        && strpos($confirmSection, "i18n('variance_ack_needed')") === false
        && strpos($confirmSection, 'showVarianceConfirm(pieces') !== false
        && strpos($confirmSection, 'confirmDelivery(true)') !== false
);
driver_photo_assert(
    'Save waits for the order instead of saving a count the driver could not see',
    strpos($confirmSection, 'if (state.summaryLoading)') !== false
        && strpos($confirmSection, "setStatus(i18n('loading_order'), 'loading')") !== false
);

// ---- Weak signal: the count is locked only while the order is on its way ----
$summarySection = driver_photo_section($script, 'async function loadDeliverySummary', 'async function confirmDelivery');
driver_photo_assert(
    'counts are locked while the order loads and unlocked when the wait ends',
    strpos($script, 'function syncCountLock()') !== false
        && strpos($script, 'function beginSummaryWait()') !== false
        && strpos($script, 'function endSummaryWait(') !== false
        && strpos($script, 'SUMMARY_WAIT_LIMIT_MS') !== false
        && strpos($script, 'SUMMARY_FETCH_TIMEOUT_MS') !== false
);
driver_photo_assert(
    'a dropped connection gets our words, a retry button and an automatic retry',
    strpos($page, 'id="deliveryLoadState"') !== false
        && strpos($page, 'id="deliveryLoadRetryBtn"') !== false
        && strpos($page, "bakery_t('driver.order_load_failed')") !== false
        && strpos($summarySection, "isConnectionError(err) ? ''") !== false
        && strpos($script, "window.addEventListener('online'") !== false
        && strpos($script, 'function retryDeliverySummary()') !== false
);
driver_photo_assert(
    'an order that arrives late does not overwrite what the driver typed',
    strpos($summarySection, 'var keepTyped = state.countTouched === true;') !== false
        && strpos($summarySection, 'if (!keepTyped) {') !== false
);
driver_photo_assert(
    'no "differs from the order" or "well over" warning before the order is known',
    strpos($script, 'var orderKnown = state.summaryReady === true;') !== false
        && strpos($script, 'var wellOver = orderKnown && !orderEmpty') !== false
);
$openSection = driver_photo_section($script, 'function openArrivalPhoto', 'function closeModal');
driver_photo_assert(
    'opening a stop clears the count left by the previous stop',
    strpos($openSection, 'beginSummaryWait()') !== false
        && strpos($openSection, "openPieces.value = '';") !== false
);
driver_photo_assert(
    'tapping a count selects it so typing replaces the number',
    strpos($script, "['deliveryPiecesInput', 'deliveryCreditsInput'].forEach") !== false
        && strpos($script, 'countField.select()') !== false
        && strpos($script, 'rowInput.select()') !== false
);

// ---- The count is on the screen when the stop opens -------------------------
driver_photo_assert(
    'the piece count comes before the ordered line and the price breakdown',
    strpos($page, 'id="deliveryPiecesInput"') !== false
        && strpos($page, 'id="deliveryPiecesInput"') < strpos($page, 'id="deliveryOrderedRef"')
        && strpos($page, 'id="deliveryPiecesInput"') < strpos($page, 'id="deliveryConfirmationBreakdown"')
);
driver_photo_assert(
    'the stop column keeps its parts at full height so the last fields can be scrolled to',
    preg_match('/#deliveryPhotoModal\.delivery-step-delivery \.photo-modal-body > \* \{\s*flex-shrink: 0;/', $styles) === 1
);
driver_photo_assert(
    'the phone action bar is two rows, not three, and an empty status line takes no room',
    strpos($styles, '#deliveryPhotoModal .photo-upload-status:empty') !== false
        && strpos($styles, 'flex: 1 1 calc(50% - 4px);') !== false
);
driver_photo_assert(
    'the camera step lays out as a column so the step tabs keep their height',
    preg_match('/#deliveryPhotoModal:not\(\.is-inline\) \.delivery-photo-modal-content \{\s*display: flex;\s*flex-direction: column;/', $styles) === 1
);
driver_photo_assert(
    'a count that cannot be changed looks disabled',
    strpos($styles, '#deliveryPhotoModal .quantity-stepper-btn:disabled') !== false
        && strpos($script, '(target.disabled || target.readOnly)') !== false
);
$varianceUiSection = driver_photo_section($script, 'function updateVarianceUi', 'function codCashBlocked');
driver_photo_assert(
    'the last stop\'s "this order is empty" is cleared when the next stop opens, with or without a signal',
    strpos($script, 'function syncEmptyOrderUi()') !== false
        && strpos($varianceUiSection, 'syncEmptyOrderUi()') !== false
        && strpos($varianceUiSection, 'syncEmptyOrderUi()') < strpos($varianceUiSection, "piecesParsed.state !== 'ok'")
        && strpos($openSection, 'updateVarianceUi();') !== false
);
driver_photo_assert(
    'every stop opens at the top of the sheet, not where the last stop was left',
    strpos($openSection, "var scrollBody = modal.querySelector('.photo-modal-body');") !== false
        && strpos($openSection, 'scrollBody.scrollTop = 0;') !== false
);
driver_photo_assert(
    'the last stop\'s cash and per-product rows are taken away when the next stop opens',
    strpos($openSection, "openCash.value = '';") !== false
        && strpos($openSection, "openCash.dataset.userEdited = '';") !== false
        && strpos($openSection, 'updatePaymentCollectionUi();') !== false
        && strpos($openSection, 'renderProductCounts();') !== false
        && strpos($openSection, 'renderSpecialCounts();') !== false
        && strpos($openSection, 'state.invoiceItems = [];') < strpos($openSection, 'renderProductCounts();')
);
driver_photo_assert(
    'a count typed before the order arrived still gets this order\'s product rows',
    strpos($script, "if (!keepTyped || countRowsMissing('deliveryProductCountList')) {") !== false
        && strpos($script, 'renderProductCounts(savedCounts);') !== false
        && strpos($script, "if (!keepTyped || countRowsMissing('deliverySpecialCountList')) renderSpecialCounts();") !== false
);
$closeSection = driver_photo_section($script, 'function closeModal', 'async function onFileChosen');
driver_photo_assert(
    'a closing stop keeps its own step on screen until it has faded out',
    strpos($script, 'function resetClosedSheet()') !== false
        && preg_match('/state\.closeTimer = setTimeout\(function \(\) \{\s*modal\.style\.display = \'none\';[^}]*resetClosedSheet\(\);/', $closeSection) === 1
        && strpos($closeSection, 'STEPS.forEach') === false
);
driver_photo_assert(
    'a message shows once when the camera frame holds only its hint',
    preg_match('/#deliveryPhotoModal\.delivery-step-photo \.delivery-camera-frame\.is-camera-idle \.delivery-camera-status \{\s*display: none;/', $styles) === 1
);
driver_photo_assert(
    'the button for the first photo calls it the arrival photo, like the heading and the messages',
    strpos($script, "primaryBtn.textContent = i18n('take_arrival_photo');") !== false
        && strpos($script, "primaryBtn.textContent = i18n(isFinalShot() ? 'take_photo' : 'take_arrival_photo');") !== false
);
driver_photo_assert(
    'the differs and well-over warnings sit below the count, so tapping - or + does not move the buttons',
    strpos($page, 'id="deliveryVarianceAlert"') > strpos($page, 'id="deliveryCreditsInput"')
        && strpos($page, 'id="deliveryWellOverWarning"') > strpos($page, 'id="deliveryCreditsInput"')
        && strpos($page, 'id="deliveryEmptyOrderNotice"') < strpos($page, 'id="deliveryPiecesInput"')
);
driver_photo_assert(
    'the differs warning shows once while the action bar asks to save anyway',
    strpos($script, "modal.classList.add('has-variance-confirm')") !== false
        && strpos($script, "modal.classList.remove('has-variance-confirm')") !== false
        && strpos($styles, '#deliveryPhotoModal.has-variance-confirm #deliveryVarianceAlert') !== false
);
$countChangeSection = driver_photo_section($script, 'function onDriverCountChange', 'function showEmptyPiecesConfirm');
driver_photo_assert(
    'a new count takes down a save-anyway question that no longer matches',
    strpos($countChangeSection, 'hideVarianceConfirm();') !== false
        && strpos($countChangeSection, 'state.countTouched = true;') !== false
        && strpos($script, "$('deliveryPiecesInput').addEventListener('input', onDriverPiecesChange)") !== false
        && strpos(driver_photo_section($script, 'function onDriverPiecesChange', 'function onDriverCountChange'), 'onDriverCountChange();') !== false
);
$keepCountSection = driver_photo_section($script, 'function keepCountAboveQuestion', 'function hideVarianceConfirm');
$askVarianceSection = driver_photo_section($script, 'function showVarianceConfirm', 'function keepCountAboveQuestion');
$askEmptySection = driver_photo_section($script, 'function showEmptyPiecesConfirm', 'function showNoPhotoReasons');
driver_photo_assert(
    'the save-anyway question scrolls the count it asks about clear of the taller action bar',
    strpos($askVarianceSection, 'keepCountAboveQuestion();') !== false
        && strpos($askEmptySection, 'keepCountAboveQuestion();') !== false
        && strpos($askVarianceSection, 'keepCountAboveQuestion();') > strpos($askVarianceSection, 'panel.hidden = false;')
        && strpos($keepCountSection, "pieces.closest('.quantity-stepper')") !== false
        && strpos($keepCountSection, "row.closest('.photo-modal-body')") !== false
        && strpos($keepCountSection, 'rowBox.bottom - bodyBox.bottom') !== false
        && strpos($keepCountSection, 'body.scrollTop += Math.max(0, Math.min(Math.ceil(overBar) + 8, room));') !== false
);
driver_photo_assert(
    'an empty order says what to do and offers to add products',
    strpos($page, 'id="deliveryEmptyAddBtn"') !== false
        && strpos($page, 'id="deliveryPiecesDerivedHint"') !== false
        && strpos($script, "var emptyKey = hasCountRows ? 'empty_order_type_each'") !== false
        && strpos($script, "(canAddProducts ? 'qty_empty_order' : 'empty_order_call_office')") !== false
        && strpos($script, 'addBtn.hidden = !canAddProducts;') !== false
        && strpos($script, 'window.DriverRoute.openStopQuantities(') !== false
);
driver_photo_assert(
    'narrow delivery actions use a non-overflowing grid',
    strpos($styles, '#deliveryPhotoModal .delivery-wizard-actions') !== false
        && strpos($styles, 'grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);') !== false
);
driver_photo_assert(
    'iPhone HEIC and HEIF uploads remain server-compatible',
    strpos($handler, "'image/heic', 'image/heif'") !== false
);

foreach (['driver.choose_photo', 'driver.camera_off', 'driver.native_camera_hint', 'driver.saving_photo', 'driver.preparing_photo', 'driver.skip_departure_photo', 'driver.save_and_leave_photo', 'driver.adjust_delivery', 'driver.next', 'driver.confirm_delivery_hint'] as $key) {
    driver_photo_assert(
        "photo workflow translation exists in English and Spanish: {$key}",
        isset($english[$key], $spanish[$key])
            && trim((string)$english[$key]) !== ''
            && trim((string)$spanish[$key]) !== ''
    );
}

$deliveryHandler = (string)file_get_contents($root . '/complete_delivery.php');
$assignments = (string)file_get_contents($root . '/includes/driver_assignments.php');
driver_photo_assert(
    'My Route has compact adjust controls',
    strpos($page, 'id="routeAdjustToggle"') !== false
        && strpos($page, 'class="stop-go-next"') !== false
        && strpos($page, 'id="routeAdjustDock"') !== false
        && strpos($page, 'class="change-next-btn"') !== false
        && strpos($page, 'route-btn--adjust change-next-btn') !== false
);
driver_photo_assert(
    'adjust mode intercepts stop taps and skips the camera',
    strpos($page, 'tapStopForAdjust(stop)') !== false
        && strpos($page, 'function openStopDeliveryFromEl') !== false
        && strpos($page, "if (document.body.classList.contains('route-adjust-open'))") !== false
);
driver_photo_assert(
    'route reorder writes remaining dated stops only',
    strpos($assignments, 'function bakery_driver_reorder_remaining_stops') !== false
        && strpos($deliveryHandler, "case 'reorder_route':") !== false
);
foreach (['driver.adjust_route', 'driver.go_next', 'driver.adjust_hint', 'driver.save_route_order', 'driver.change_next'] as $key) {
    driver_photo_assert(
        "route adjust translation exists in English and Spanish: {$key}",
        isset($english[$key], $spanish[$key])
            && trim((string)$english[$key]) !== ''
            && trim((string)$spanish[$key]) !== ''
    );
}

driver_photo_assert(
    'My Route has a compact remaining-stop map',
    strpos($page, 'id="driverRouteMap"') !== false
        && strpos($page, 'data-map-mode="view"') !== false
        && strpos($page, 'id="routeMapCanvas"') !== false
        && strpos($page, 'includes/driver_route_map.js') !== false
        && strpos($page, 'bakeryInitDriverRouteMap') !== false
        && strpos($page, 'c.latitude, c.longitude') !== false
);
$routeMapScript = (string)file_get_contents($root . '/includes/driver_route_map.js');
driver_photo_assert(
    'route map follows dated order and does not optimize waypoints',
    strpos($routeMapScript, 'optimizeWaypoints: false') !== false
        && strpos($routeMapScript, 'window.DriverRouteMap') !== false
        && strpos($routeMapScript, 'reorder_route') === false
        && strpos($routeMapScript, 'watchPosition') !== false
);
driver_photo_assert(
    'route map gives tiny screens next, nearby, and full-day map scopes with explicit zoom',
    strpos($page, 'id="routeMapNext"') !== false
        && strpos($page, 'id="routeMapNearby"') !== false
        && strpos($page, 'id="routeMapDay"') !== false
        && strpos($page, 'id="routeMapZoomOut"') !== false
        && strpos($page, 'id="routeMapZoomIn"') !== false
        && strpos($routeMapScript, 'function visibleStops(stops)') !== false
        && strpos($routeMapScript, "remaining.slice(0, 3)") !== false
        && strpos($routeMapScript, 'function changeZoom(delta)') !== false
);
driver_photo_assert(
    'route map adds driving intelligence, delivery-window context, horizon planning, and remembered scope',
    strpos($page, 'id="routeMapDrive"') !== false
        && strpos($page, 'id="routeMapWindow"') !== false
        && strpos($page, 'id="routeMapHorizon"') !== false
        && strpos($page, 'data-deliver-after=') !== false
        && strpos($page, 'data-deliver-by=') !== false
        && strpos($routeMapScript, 'function applyDirectionsMetrics') !== false
        && strpos($routeMapScript, 'function windowStatus') !== false
        && strpos($routeMapScript, 'function renderHorizon') !== false
        && strpos($routeMapScript, 'bakery-route-map-scope:') !== false
);
driver_photo_assert(
    'route map shows the next 1, 3, or 5 stops or all of them, and the Next up strip follows the choice',
    strpos($page, 'id="routeMapFive" data-map-scope="five"') !== false
        && strpos($page, "bakery_te('driver.map_all')") !== false
        && strpos($routeMapScript, "var SCOPES = ['next', 'nearby', 'five', 'day'];") !== false
        && strpos($routeMapScript, 'remaining.slice(0, 5)') !== false
        && strpos(driver_photo_section($routeMapScript, 'function renderHorizon', 'function hideSheet'), 'visibleStops(stops)') !== false
        && strpos($routeMapScript, 'function scopeCovering(remainingIndex)') !== false
);
driver_photo_assert(
    'route map can put done stops back on the map without changing the drawn route',
    strpos($page, 'id="routeMapHistory" hidden') !== false
        && strpos($page, 'id="routeMapShowDone"') !== false
        && strpos($routeMapScript, 'function markerStops(stops)') !== false
        && strpos($routeMapScript, 'function setShowDone(on)') !== false
        && strpos($routeMapScript, "'bakeryRouteMapShowDone'") !== false
        && strpos(driver_photo_section($routeMapScript, 'function drawPath(stops)', 'function applyDirectionsMetrics'), 'mapped(visibleStops(stops))') !== false
        && strpos(driver_photo_section($routeMapScript, 'function syncMarkers(stops)', 'function drawFallbackPath'), 'markerStops(stops)') !== false
);
$routePrepScript = (string)file_get_contents($root . '/includes/driver_route_prep.js');
driver_photo_assert(
    'Go next on the prep map moves the stop to the top of the prep list and saves it there',
    strpos($page, "\$routePrepMode ? 'driver.prep_make_first' : 'driver.go_next'") !== false
        && strpos($routeMapScript, "if (prep && typeof prep.moveToFront === 'function') move = prep.moveToFront(id);") !== false
        && substr_count($routePrepScript, 'window.DriverRoutePrep = ') === 1
        && strpos($routePrepScript, 'window.DriverRoutePrep = { listChanged: prepListChanged, moveToFront: moveToFront };') !== false
        && strpos(driver_photo_section($routePrepScript, 'async function moveToFront', 'async function removeStop'), 'saveCurrentOrder()') !== false
        && strpos(driver_photo_section($routePrepScript, 'async function moveToFront', 'async function removeStop'), 'restoreOrder(list, before)') !== false
);
driver_photo_assert(
    'prep reorder and remove treat success: false as a failure and put the list back',
    strpos(driver_photo_section($routePrepScript, 'async function saveCurrentOrder', 'function restoreOrder'), 'data.success === false') !== false
        && strpos(driver_photo_section($routePrepScript, 'async function removeStop', 'function openSheet'), 'data.success === false') !== false
        && strpos(driver_photo_section($routePrepScript, 'async function moveStop', 'async function moveToFront'), 'restoreOrder(list, before)') !== false
);
foreach ([
    'driver.route_map',
    'driver.map_me',
    'driver.map_follow',
    'driver.map_fit',
    'driver.map_next',
    'driver.map_nearby',
    'driver.map_day',
    'driver.map_scope_aria',
    'driver.map_scope_next',
    'driver.map_scope_nearby',
    'driver.map_scope_day',
    'driver.map_five',
    'driver.map_all',
    'driver.map_scope_five',
    'driver.map_show_done',
    'driver.prep_make_first',
    'driver.map_zoom_in',
    'driver.map_zoom_out',
    'driver.map_horizon',
    'driver.map_horizon_aria',
    'driver.map_drive',
    'driver.map_day_drive',
    'driver.map_duration_distance',
    'driver.map_window_opens',
    'driver.map_window_due',
    'driver.map_window_late',
    'driver.map_window_by',
    'driver.map_window_range',
    'driver.map_minutes_short',
    'driver.map_hour_minutes_short',
    'driver.map_expand',
    'driver.map_navigate',
    'driver.map_next_distance',
] as $key) {
    driver_photo_assert(
        "route map translation exists in English and Spanish: {$key}",
        isset($english[$key], $spanish[$key])
            && trim((string)$english[$key]) !== ''
            && trim((string)$spanish[$key]) !== ''
    );
}

foreach ([
    'driver.prep_title',
    'driver.prep_add',
    'driver.prep_remove',
    'driver.prep_other_routes',
    'driver.prep_take',
    'driver.prep_added_standard',
    'driver.prep_edit_route',
    'driver.prep_tomorrow_cta',
    'nav.tomorrow_route',
    'nav.more',
    'driver.more_actions',
    'driver.save_delivery',
    'driver.variance_ack',
    'driver.saved_leaving_later',
    'exception_desk.call_hq',
    'exception_desk.hq_message',
] as $key) {
    driver_photo_assert(
        "route prep translation exists in English and Spanish: {$key}",
        isset($english[$key], $spanish[$key])
            && trim((string)$english[$key]) !== ''
            && trim((string)$spanish[$key]) !== ''
    );
}

$prepToolbarCss = driver_photo_section($styles, '.route-prep-toolbar {', '.route-prep-list-section');
$prepScript = (string)file_get_contents($root . '/includes/driver_route_prep.js');
driver_photo_assert(
    'My Route has a night-before prep workspace',
    strpos($page, 'id="routePrepRoot"') !== false
        && strpos($page, 'id="routePrepAddBtn"') !== false
        && strpos($page, 'id="routePrepAddListBtn"') !== false
        && strpos($page, 'id="routePrepAddDockBtn"') !== false
        && strpos($page, 'js-route-prep-add') !== false
        && strpos($page, 'function bakery_render_driver_prep_stop') !== false
        && strpos($page, "\$routeView === 'prep'") !== false
);
driver_photo_assert(
    'Add a stop stays in the prep options instead of hiding behind the driver nav',
    strpos($prepToolbarCss, 'display: none') === false
        && strpos($prepToolbarCss, 'display: grid') !== false
        && strpos($styles, 'bottom: calc(118px') !== false
        && strpos($prepScript, '.js-route-prep-add') !== false
);

$prepHelpers = (string)file_get_contents($root . '/includes/driver_assignments.php');
$prepSearch = (string)file_get_contents($root . '/includes/driver_route_prep.php');
$mutations = (string)file_get_contents($root . '/includes/customer_order_mutations.php');
driver_photo_assert(
    'drivers can add and unassign dated stops without rewriting standing',
    strpos($prepHelpers, 'function bakery_driver_plan_add_stop') !== false
        && strpos($prepHelpers, 'function bakery_driver_assert_route_plan_edit') !== false
        && strpos($prepHelpers, "'driver', 'driver_assistant'") !== false
        && strpos($prepSearch, 'function bakery_driver_plan_search') !== false
        && strpos($prepSearch, 'function bakery_driver_plan_other_routes') !== false
        && strpos($prepHelpers, 'function bakery_driver_plan_take_policy') !== false
        && strpos($prepHelpers, 'function bakery_driver_plan_take_is_approved') !== false
        && strpos($prepScript, 'route-prep-other-routes') !== false
        && strpos($prepScript, 'take_needs_approval') !== false
        && strpos($mutations, 'function bakery_customer_fill_empty_dated_order_from_standard') !== false
        && strpos($deliveryHandler, "case 'plan_add_stop':") !== false
        && strpos($deliveryHandler, "case 'plan_remove_stop':") !== false
        && strpos($prepScript, 'plan_add_stop') !== false
        && strpos($prepScript, 'plan_remove_stop') !== false
);

driver_photo_assert(
    'My Route puts the next stop above the map on phones',
    strpos($styles, '.route-dashboard:not(.route-dashboard--prep) .route-primary-column') !== false
        && strpos($styles, 'display: contents;') !== false
        && strpos($styles, '.route-section-next,') !== false
        && strpos($page, 'route-btn route-btn--photo photo-complete-btn') !== false
        && strpos($page, 'route-btn route-btn--problem stop-problem-btn') !== false
        && strpos($page, 'class="next-stop-more"') !== false
        && strpos($page, 'route-prep-tomorrow-cta') === false
);
driver_photo_assert(
    'a chosen photo leaves the camera before the resize finishes',
    strpos($script, 'function onFileChosen') !== false
        && strpos(driver_photo_section($script, 'async function onFileChosen', 'function onGalleryClick'), "goToStep('delivery')") !== false
        && strpos(driver_photo_section($script, 'async function onFileChosen', 'function onGalleryClick'), 'await preparePhotoForUpload') !== false
);
$chosenSection = driver_photo_section($script, 'async function onFileChosen', 'function onGalleryClick');
driver_photo_assert(
    'the amounts step is shown before photo preparation awaits',
    $chosenSection !== '' && strpos($chosenSection, "goToStep('delivery')") < strpos($chosenSection, 'await preparePhotoForUpload')
);
driver_photo_assert(
    'the phone Take photo button opens the native camera on the tap',
    strpos($script, 'function takePhotoNow()') !== false
        && strpos(driver_photo_section($script, 'function takePhotoNow()', 'function goToStep'), 'openNativeCameraPicker()') !== false
        && strpos($page, 'data-step="arrive"') !== false
        && strpos($page, 'data-step="leave"') !== false
);
driver_photo_assert(
    'happy-path confirm saves quantities with one Delivered tap after the arrival photo',
    strpos($page, 'id="deliveryWizardReviewBtn"') !== false
        && strpos($page, 'id="deliveryVarianceAck"') !== false
        && strpos($page, 'id="deliveryAdjustDetails"') !== false
        && strpos($script, "primaryBtn.textContent = i18n('delivered')") !== false
        && strpos($script, 'function resumeAfterSavedArrival()') !== false
        && strpos($script, 'stopHasProofPhoto()') !== false
);
driver_photo_assert(
    'confirm step collapses quantity edits under Adjust and keeps billable = pieces - credits',
    strpos($page, 'id="deliveryAdjustDetails"') !== false
        && strpos($script, 'var billable = Math.max(0, pieces - credits)') !== false
        && strpos($script, "action=confirm_delivery") !== false
        && strpos($script, 'delivered_pieces=') !== false
        && strpos($script, 'credits_taken_back=') !== false
);
$tracking = (string)file_get_contents($root . '/includes/global_tracking.js');
driver_photo_assert(
    'GPS tracking starts when today\'s dated route view loads',
    strpos($tracking, 'function localToday') !== false
        && strpos($tracking, "routeDate === localToday()") !== false
        && strpos($tracking, 'bakeryEnableGpsTracking(driverId, routeDate)') !== false
);
$outbox = (string)file_get_contents($root . '/includes/driver_offline_outbox.js');
driver_photo_assert(
    'offline outbox queues photo and confirm with client_request_id',
    strpos($page, 'driver_offline_outbox.js') !== false
        && strpos($outbox, 'indexedDB') !== false
        && strpos($outbox, 'enqueuePhoto') !== false
        && strpos($outbox, 'enqueueConfirm') !== false
        && strpos($outbox, 'client_request_id') !== false
        && strpos($script, 'BakeryDriverOutbox') !== false
        && strpos($script, 'client_request_id') !== false
        && strpos($page, 'id="driverOutboxChip"') !== false
);
driver_photo_assert(
    'offline outbox reopens a lost IndexedDB connection and does not reject flush',
    strpos($outbox, 'onclose') !== false
        && strpos($outbox, 'onversionchange') !== false
        && strpos($outbox, 'Indexed Database server lost') !== false
        && strpos($outbox, 'attempt < 1') !== false
        && strpos($outbox, 'preventDefault') !== false
        && strpos($outbox, 'visibilitychange') !== false
        && strpos($outbox, 'memoryJobs') !== false
        && strpos($outbox, 'function safeFlush') !== false
);
driver_photo_assert(
    'failed stops update live and include HQ contact links',
    strpos($page, 'id="failStopHqLinks"') !== false
        && strpos($page, 'id="failStopWaLink"') !== false
        && strpos($page, 'function updateFailHqLinks()') !== false
        && strpos($page, "setTimeout(function () { window.location.reload(); }, 700);") === false
);

$shell = (string)file_get_contents($root . '/includes/shell.js');
$clientErrorApi = (string)file_get_contents($root . '/client_error_api.php');
$clientErrorsHelper = (string)file_get_contents($root . '/includes/client_errors.php');
driver_photo_assert(
    'shell listens for unhandledrejection and error and beacons client_error_api',
    strpos($shell, "addEventListener('unhandledrejection'") !== false
        && strpos($shell, "addEventListener('error'") !== false
        && strpos($shell, 'sendBeacon') !== false
        && strpos($shell, 'client_error_api.php') !== false
        && strpos($shell, 'something_failed') !== false
);
driver_photo_assert(
    'photo delete await fetch is inside try/catch and returns {ok,error}',
    strpos($script, 'async function deletePhoto') !== false
        && strpos(driver_photo_section($script, 'async function deletePhoto', 'function openViewer'), 'try {') !== false
        && strpos(driver_photo_section($script, 'async function deletePhoto', 'function openViewer'), "return { ok: false, error:") !== false
        && strpos(driver_photo_section($script, 'async function deletePhoto', 'function openViewer'), 'credentials: \'same-origin\'') !== false
);
driver_photo_assert(
    'route prep post() catches fetch failures and returns {ok,error}',
    strpos($prepScript, 'async function post(') !== false
        && strpos(driver_photo_section($prepScript, 'async function post(', 'function movableStops'), 'try {') !== false
        && strpos(driver_photo_section($prepScript, 'async function post(', 'function movableStops'), 'ok: false') !== false
);
driver_photo_assert(
    'client_error_api is login-gated, CSRF-exempt, and rate-limited',
    strpos($clientErrorApi, "BAKERY_SKIP_REQUEST_SECURITY', true)") !== false
        || strpos($clientErrorApi, 'BAKERY_SKIP_REQUEST_SECURITY') !== false
);
driver_photo_assert(
    'client_error_api requires a session and rate-limits beacons',
    strpos($clientErrorApi, 'bakery_current_user()') !== false
        && strpos($clientErrorApi, 'bakery_client_error_rate_limit') !== false
        && strpos($clientErrorsHelper, 'function bakery_client_error_rate_limit') !== false
        && strpos($clientErrorsHelper, 'function bakery_client_error_record') !== false
);
driver_photo_assert(
    'EN/ES something_failed strings exist for the shell toast',
    isset($english['error.something_failed'])
        && isset($spanish['error.something_failed'])
        && $english['error.something_failed'] !== ''
        && $spanish['error.something_failed'] !== ''
);

$uploadPhoto = (string)file_get_contents($root . '/upload_driver_photo.php');
$loginHistory = (string)file_get_contents($root . '/login_history.php');
driver_photo_assert(
    'take-over marks the route dirty before the prep page reloads',
    strpos($prepScript, 'bakeryRouteDirtyAt') !== false
        && strpos($prepScript, 'function markRouteDirty()') !== false
        && strpos($prepScript, 'event.persisted') !== false
        && strpos(driver_photo_section($prepScript, 'toast(data.message || t(\'prep_added\'', 'function bind()'), 'markRouteDirty();') !== false
);
driver_photo_assert(
    'arrival photo failures name Skip photo and a reference',
    strpos($script, 'function reportArrivalPhotoFailure') !== false
        && strpos($script, 'function revealSkipPhotoPath') !== false
        && strpos($script, 'arrival_photo_failed') !== false
        && strpos($page, "'arrival_photo_failed' => bakery_t('driver.arrival_photo_failed')") !== false
        && isset($english['driver.arrival_photo_failed'], $spanish['driver.arrival_photo_failed'])
        && strpos((string)$english['driver.arrival_photo_failed'], 'Skip photo') !== false
        && strpos((string)$spanish['driver.arrival_photo_failed'], 'Omitir foto') !== false
        && strpos((string)$english['driver.arrival_photo_failed'], "\u{2013}") === false
        && strpos((string)$english['driver.arrival_photo_failed'], "\u{2014}") === false
);
driver_photo_assert(
    'photo upload returns JSON for Throwable',
    strpos($uploadPhoto, 'catch (Throwable $e)') !== false
        && strpos($uploadPhoto, "header('Content-Type: application/json; charset=utf-8')") !== false
);
driver_photo_assert(
    'client errors view is a read-only tab and keeps the reference',
    strpos($loginHistory, "'client_errors'") !== false
        && strpos($loginHistory, 'name="page_path"') !== false
        && strpos($loginHistory, 'reference_code') !== false
        && strpos($clientErrorsHelper, 'function bakery_client_errors_search') !== false
        && strpos($clientErrorsHelper, 'function bakery_client_error_reference_code') !== false
        && strpos($shell, 'window.bakeryReportClientError') !== false
);

$quickPhp = (string)file_get_contents($root . '/includes/store_photo_quick.php');
$quickJs = (string)file_get_contents($root . '/includes/store_photo_quick.js');
$quickCss = (string)file_get_contents($root . '/css/store_photo_quick.css');
$navPhp = (string)file_get_contents($root . '/includes/nav.php');

driver_photo_assert(
    'universal store photo launcher is wired across staff screens',
    strpos($navPhp, "require __DIR__ . '/store_photo_quick.php';") !== false
        && strpos($quickPhp, 'id="sfQuickPhotoFab"') !== false
        && strpos($quickPhp, 'id="sfQuickCameraInput" accept="image/*" capture="environment"') !== false
        && strpos($quickJs, 'openNativeCameraSync()') !== false
        && strpos($quickJs, "form.append('store_visit', '1');") !== false
        && strpos($quickCss, '.sf-quick-photo-fab') !== false
);
driver_photo_assert(
    'Route view does not mount capture inside hidden nowCaptureHost on phones',
    strpos($script, "currentRouteView === 'now'") !== false
);
driver_photo_assert(
    'phones default to the native rear camera unless switched to in-app camera',
    strpos($script, "if (pref === 'inapp') return false;") !== false
        && strpos($script, 'return usesCompactCapture();') !== false
);
driver_photo_assert(
    'every stop row and confirm step exposes a direct 1-tap photo button',
    strpos($page, 'stop-photo-btn photo-complete-btn') !== false
        && strpos($page, 'id="deliveryInlineTakePhotoBtn"') !== false
        && strpos($page, 'contact-link--photo') !== false
);
driver_photo_assert(
    'store photoupload accepts store visits without a daily_order_assignments row',
    strpos($uploadPhoto, 'function bakery_resolve_store_photo_driver_id') !== false
        && strpos($uploadPhoto, '$storeVisit') !== false
);

$nodeScript = $root . '/tests/driver_takeover_arrival_photo.js';
$nodeOut = [];
$nodeCode = 1;
exec('node ' . escapeshellarg($nodeScript) . ' 2>&1', $nodeOut, $nodeCode);
$nodeText = implode("\n", $nodeOut);
echo $nodeText . ($nodeText === '' ? '' : "\n");
driver_photo_assert(
    'take-over then arrival photo runs with no drive reload',
    $nodeCode === 0 && strpos($nodeText, 'FAIL') === false
);

exit($failures > 0 ? 1 : 0);
