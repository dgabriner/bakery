/**
 * Driver stop Photos / Complete modal: gallery, camera capture, upload, delete, complete.
 */
(function () {
  'use strict';

  var state = {
    stream: null,
    cameraActive: false,
    blob: null,
    driverId: 0,
    driverName: '',
    customerId: 0,
    dailyOrderId: 0,
    customerName: '',
    address: '',
    date: '',
    uploading: false,
    preparing: false,
    previewUrl: '',
    photos: [],
    viewingPhotoId: null,
    retakePhotoId: null,
    photoMode: 'capture',
    orderedPieces: 0,
    orderTotal: 0,
    pricingLabel: '',
    pricingMissing: false,
    orderEmpty: false,
    pricePerPieceOverride: null,
    invoiceItems: [],
    specialItems: [],
    specialTotal: 0,
    averagePrice: 0,
    separateItems: [],
    separateAdded: {},
    splitOpen: false,
    splitTyped: false,
    savedTotal: 0,
    isSaved: false,
    paymentCollection: 'signature',
    amountCollected: null,
    summaryReady: false,
    summaryLoading: false,
    summaryFailed: false,
    summaryWatchdog: null,
    countTouched: false,
    invoiceReady: false,
    submitting: false,
    previousFocus: null,
    closeTimer: null,
    currentStep: 'photo',
    pendingVarianceConfirm: null,
    photoReturnStep: null,
    confirmationSaved: false,
    proofAccepted: false,
    explicitProofSkip: false,
    awaitingProof: false,
    completionMessage: '',
    stopFinished: false,
    sessionRefreshPromise: null,
    scrollLockY: 0,
    inline: false,
    uploadPromise: null,
    proofSkipReason: '',
    proofState: '',
    editingAmounts: false,
    secondPhoto: false,
    secondState: '',
    secondThumbUrl: '',
    reviewAddAfter: false,
    lastPingAt: 0
  };

  // A session ping that succeeded this recently is reused, so a photo and the
  // Delivered tap do not each pay a serial round trip on a slow connection.
  var SESSION_FRESH_MS = 90 * 1000;
  // On a weak signal the order can take this long before the driver is let
  // through to type the count by hand.
  var SUMMARY_FETCH_TIMEOUT_MS = 10 * 1000;
  var SUMMARY_WAIT_LIMIT_MS = 12 * 1000;
  // A one-bar link can hold a request open for minutes without failing, and
  // the sheet cannot close while a save is out. Past these limits a confirm
  // or photo goes to the outbox (same client_request_id, so never saved
  // twice) and anything else shows a retry message.
  var PING_FETCH_TIMEOUT_MS = 8 * 1000;
  var SAVE_FETCH_TIMEOUT_MS = 20 * 1000;
  var PHOTO_FETCH_TIMEOUT_MS = 60 * 1000;
  var CAMERA_PREF_KEY = 'bakeryDriverCameraPref';

  var CAMERA_DENIED_KEY = 'bakeryDriverCameraDenied';
  var CAMERA_TIP_KEY = 'bakeryDriverCameraTipSeen';
  var CAMERA_DENIED_TTL_MS = 7 * 24 * 60 * 60 * 1000;

  function storageGet(key) {
    try {
      return window.localStorage ? window.localStorage.getItem(key) : null;
    } catch (err) {
      return null;
    }
  }

  function storageSet(key, value) {
    try {
      if (!window.localStorage) return;
      if (value == null) window.localStorage.removeItem(key);
      else window.localStorage.setItem(key, String(value));
    } catch (err) {
      // Private mode can refuse storage; the camera still works without it.
    }
  }

  function dataSaverOn() {
    return !!(window.DriverDataSaver && window.DriverDataSaver.active);
  }

  function photoCaps() {
    return dataSaverOn() ? { maxDimension: 1024, quality: 0.65 } : { maxDimension: 1280, quality: 0.72 };
  }

  function isInAppWebview() {
    var ua = navigator.userAgent || '';
    return /FBAN|FBAV|Instagram|Line\/|WhatsApp|GSA\/|; wv\)/i.test(ua);
  }

  function isIosSafari() {
    var ua = navigator.userAgent || '';
    return /iPhone|iPad|iPod/i.test(ua) && !/CriOS|FxiOS|EdgiOS/i.test(ua);
  }

  function cameraDeniedRecently() {
    var at = parseInt(storageGet(CAMERA_DENIED_KEY) || '0', 10);
    return at > 0 && (Date.now() - at) < CAMERA_DENIED_TTL_MS;
  }

  function inlineCameraSupported() {
    return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia)
      && window.isSecureContext !== false
      && !isInAppWebview()
      && !cameraDeniedRecently();
  }

  // Phones default to the native rear camera (1-tap OS camera, no getUserMedia
  // prompt/stall) unless the user explicitly opted into the in-app viewfinder.
  function phoneCameraPreferred() {
    var pref = storageGet(CAMERA_PREF_KEY);
    if (pref === 'inapp') return false;
    if (pref === 'phone') return true;
    return usesCompactCapture();
  }

  function inlineCameraAvailable() {
    return inlineCameraSupported() && !phoneCameraPreferred();
  }

  function isPhoneLayout() {
    return window.matchMedia ? window.matchMedia('(max-width: 899px)').matches : window.innerWidth < 900;
  }

  function thumbUrl(photo) {
    if (photo && photo.thumb_url) return String(photo.thumb_url);
    var url = String((photo && photo.url) || '');
    if (url.indexOf('driver_photo.php') !== -1 && url.indexOf('size=thumb') === -1) {
      return url + (url.indexOf('?') === -1 ? '?' : '&') + 'size=thumb';
    }
    return url;
  }

  var STEPS = ['arrive', 'photo', 'delivery', 'leave', 'invoice'];

  function i18n(key, fallback) {
    var di = window.__DRIVER_PAGE_I18N__ || {};
    return di[key] || fallback || key;
  }

  /* bakery-count-parse:start */
  function bakeryParseDeliveryCount(raw) {
    var text = String(raw == null ? '' : raw).trim();
    if (text === '') {
      return { state: 'empty', value: null };
    }
    if (!/^(?:0|[1-9]\d*)$/.test(text)) {
      return { state: 'invalid', value: null };
    }
    return { state: 'ok', value: parseInt(text, 10) };
  }

  function bakeryCreditsBackSuffix(count, oneTemplate, manyTemplate) {
    var n = parseInt(count, 10);
    if (!Number.isInteger(n) || n <= 0) return '';
    var template = n === 1 ? oneTemplate : manyTemplate;
    return String(template == null ? '' : template).split(':credits').join(String(n));
  }
  /* bakery-count-parse:end */

  function readDeliveryCounts() {
    var piecesInput = $('deliveryPiecesInput');
    var creditsInput = $('deliveryCreditsInput');
    return {
      pieces: bakeryParseDeliveryCount(piecesInput ? piecesInput.value : ''),
      credits: bakeryParseDeliveryCount(creditsInput ? creditsInput.value : '')
    };
  }

  function deliveryQtyBlocksFinish(counts) {
    counts = counts || readDeliveryCounts();
    return counts.pieces.state === 'invalid' || counts.credits.state !== 'ok';
  }

  function setQtyError(message) {
    var el = $('deliveryQtyError');
    if (!el) return;
    el.textContent = message || '';
    el.hidden = !message;
  }

  // fetch() rejects with a TypeError when the phone has no signal, and with an
  // AbortError when the wait limit cut the request off.
  function isConnectionError(err) {
    return !!err && (err.isNetworkError === true || err.name === 'TypeError' || err.name === 'AbortError');
  }

  // The browser's own network text ("Failed to fetch") is English and tells
  // a driver nothing. Show the page's own sentence instead.
  function errorText(err, fallback) {
    if (isConnectionError(err)) {
      return i18n('connection_slow', fallback || i18n('request_failed'));
    }
    return (err && err.message) || fallback || i18n('request_failed');
  }

  /**
   * fetch() plus reading the body, both under one wait limit. readBody gets
   * the response and returns a promise (usually readJsonResponse). Old
   * WebViews without AbortController still stop waiting; their request is
   * left to finish on its own.
   */
  function fetchWithTimeout(url, options, ms, readBody) {
    options = options || {};
    var controller = typeof AbortController === 'function' ? new AbortController() : null;
    if (controller) options.signal = controller.signal;
    var timer = null;
    var work = fetch(url, options).then(function (response) {
      return readBody ? readBody(response) : response;
    });
    var startedAt = Date.now();
    var limit = new Promise(function (resolve, reject) {
      timer = setTimeout(function () {
        // A browser timer never fires early. One that does (a stubbed
        // setTimeout that runs at once) is not a real wait.
        if (Date.now() - startedAt < ms / 2) return;
        if (controller) {
          try { controller.abort(); } catch (abortErr) { /* already done */ }
        }
        var timeoutErr = new Error(i18n('connection_slow', i18n('request_failed')));
        timeoutErr.name = 'AbortError';
        timeoutErr.isNetworkError = true;
        reject(timeoutErr);
      }, ms);
    });
    return Promise.race([work, limit]).then(function (value) {
      clearTimeout(timer);
      return value;
    }, function (err) {
      clearTimeout(timer);
      throw err;
    });
  }

  // The count is not the driver's to edit while the order is still loading:
  // what they typed was replaced when the order arrived. Correcting a saved
  // stop needs the saved numbers, so it stays locked until they load.
  function countsLocked() {
    return state.summaryLoading === true || (state.editingAmounts && !state.summaryReady);
  }

  function syncCountLock() {
    var locked = countsLocked();
    var savedLock = state.photoMode === 'review' && state.isSaved && state.invoiceReady;
    ['deliveryPiecesInput', 'deliveryCreditsInput'].forEach(function (id) {
      var input = $(id);
      if (input) input.disabled = !!state.submitting || locked || savedLock;
    });
    document.querySelectorAll('#deliveryProductCountList input, #deliverySeparateCountList input, #deliverySeparateAdd button').forEach(function (input) {
      input.disabled = !!state.submitting || locked || savedLock;
    });
    document.querySelectorAll('.quantity-stepper-btn').forEach(function (btn) {
      var target = $(btn.getAttribute('data-quantity-target'));
      // A total that is added up from the product rows has no +/- of its own.
      btn.disabled = !!state.submitting || locked || !!(target && (target.disabled || target.readOnly));
    });
    var confirmation = $('deliveryConfirmation');
    if (confirmation) confirmation.classList.toggle('is-loading', state.summaryLoading === true);
  }

  function setLoadState(kind, message) {
    var box = $('deliveryLoadState');
    var text = $('deliveryLoadStateText');
    var retry = $('deliveryLoadRetryBtn');
    if (!box) return;
    box.hidden = !kind;
    box.setAttribute('data-load-state', kind || '');
    if (text) {
      if (kind === 'loading') {
        text.textContent = i18n('loading_order');
      } else if (kind === 'failed') {
        text.textContent = message || i18n(state.editingAmounts ? 'order_load_failed_saved' : 'order_load_failed');
      } else {
        text.textContent = '';
      }
    }
    if (retry) retry.hidden = kind !== 'failed';
  }

  function beginSummaryWait() {
    var orderId = state.dailyOrderId;
    state.summaryLoading = true;
    state.summaryFailed = false;
    if (state.summaryWatchdog) clearTimeout(state.summaryWatchdog);
    state.summaryWatchdog = setTimeout(function () {
      if (orderId !== state.dailyOrderId || !state.summaryLoading) return;
      endSummaryWait(true, '');
    }, SUMMARY_WAIT_LIMIT_MS);
    setLoadState('loading');
    syncCountLock();
  }

  function endSummaryWait(failed, message) {
    if (state.summaryWatchdog) {
      clearTimeout(state.summaryWatchdog);
      state.summaryWatchdog = null;
    }
    state.summaryLoading = false;
    state.summaryFailed = !!failed;
    setLoadState(failed ? 'failed' : '', message);
    syncCountLock();
    if (state.currentStep === 'delivery' && !state.submitting && state.photoMode !== 'review') {
      updateDeliveryPreview();
    }
  }

  function syncDeliveryQtyState() {
    var counts = readDeliveryCounts();
    var message = '';
    if (counts.pieces.state === 'invalid' || counts.credits.state === 'invalid' || counts.credits.state === 'empty') {
      message = i18n('qty_invalid');
    }
    setQtyError(message);
    var blocked = deliveryQtyBlocksFinish(counts);
    var primaryBtn = $('deliveryWizardPrimaryBtn');
    if (primaryBtn && state.currentStep === 'delivery' && !state.submitting) {
      if (state.photoMode === 'review') {
        primaryBtn.disabled = true;
      } else {
        syncWizardActions();
      }
    }
    var confirmBtn = $('deliveryInvoiceConfirmBtn');
    if (confirmBtn && !state.submitting) {
      confirmBtn.disabled = blocked || counts.pieces.state === 'empty';
    }
    return counts;
  }

  function $(id) {
    return document.getElementById(id);
  }

  function escapeHtml(str) {
    return window.BakeryUI.escapeHtml(str);
  }

  function setStatus(message, kind) {
    var el = $('deliveryPhotoStatus');
    var cameraEl = $('deliveryCameraStatus');
    if (el) {
      el.textContent = message || '';
      el.className = 'photo-upload-status' + (kind ? ' is-' + kind : '');
    }
    if (cameraEl) {
      cameraEl.textContent = message || '';
      cameraEl.className = 'delivery-camera-status' + (kind ? ' is-' + kind : '');
    }
  }

  function photoFailureReference() {
    var alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    var out = '';
    for (var i = 0; i < 6; i++) {
      out += alphabet.charAt(Math.floor(Math.random() * alphabet.length));
    }
    return out;
  }

  function revealSkipPhotoPath() {
    var modal = $('deliveryPhotoModal');
    if (modal) {
      modal.style.display = 'flex';
      modal.setAttribute('aria-hidden', 'false');
      modal.classList.add('is-open');
    }
    var actions = $('deliveryWizardActions');
    if (actions) actions.hidden = false;
    var skipBtn = $('deliveryWizardSkipBtn');
    if (skipBtn) {
      skipBtn.hidden = false;
      skipBtn.disabled = false;
    }
    var skipInline = $('deliverySkipPhotoInlineBtn');
    if (skipInline) {
      skipInline.hidden = false;
      skipInline.disabled = false;
    }
    state.submitting = false;
  }

  function reportArrivalPhotoFailure(err) {
    try {
      var ref = photoFailureReference();
      var message = i18n(
        'arrival_photo_failed',
        'Arrival photo could not start. Use Skip photo to continue. Ref :ref'
      );
      message = String(message).split(':ref').join(ref);
      revealSkipPhotoPath();
      setStatus(message, 'error');
      var toast = $('routeSuccessToast');
      if (toast) {
        toast.hidden = false;
        toast.textContent = message;
        toast.classList.add('is-visible');
      }
      var detail = (err && err.message) ? String(err.message) : 'arrival photo';
      var stack = (err && err.stack) ? String(err.stack) : '';
      if (typeof window.bakeryReportClientError === 'function') {
        window.bakeryReportClientError('error', detail, stack, ref);
      }
    } catch (ignore) {}
  }

  function revokePreviewUrl() {
    if (!state.previewUrl) return;
    try {
      URL.revokeObjectURL(state.previewUrl);
    } catch (err) {}
    state.previewUrl = '';
  }

  function resetOrderDetailsPanel() {
    var toggle = $('deliveryOrdersToggle');
    var panel = $('deliveryOrderDetails');
    var loading = panel && panel.querySelector('.order-details-loading');
    var content = panel && panel.querySelector('.order-details-content');
    if (toggle) toggle.setAttribute('aria-expanded', 'false');
    if (panel) panel.hidden = true;
    if (loading) loading.hidden = false;
    if (content) {
      content.hidden = true;
      content.innerHTML = '';
    }
  }

  function setOrderDetailsExpanded(expanded) {
    var toggle = $('deliveryOrdersToggle');
    var panel = $('deliveryOrderDetails');
    if (toggle) toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    if (panel) panel.hidden = !expanded;
  }

  async function loadModalOrderDetails() {
    var panel = $('deliveryOrderDetails');
    if (!panel || !state.dailyOrderId) return;
    var loading = panel.querySelector('.order-details-loading');
    var content = panel.querySelector('.order-details-content');
    setOrderDetailsExpanded(true);
    if (loading) loading.hidden = false;
    if (content) {
      content.hidden = true;
      content.innerHTML = '';
    }
    try {
      var data = await fetchWithTimeout('get_customer_order_details.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        credentials: 'same-origin',
        body: 'daily_order_id=' + encodeURIComponent(String(state.dailyOrderId))
      }, SAVE_FETCH_TIMEOUT_MS, function (response) {
        return readJsonResponse(response, i18n('order_details_load_error'));
      });
      if (loading) loading.hidden = true;
      if (!content) return;
      content.hidden = false;
      if (!data || !data.success) {
        content.innerHTML =
          '<div class="no-products">' +
          escapeHtml((data && (data.error || data.message)) || i18n('order_details_error')) +
          '</div>';
        return;
      }
      content.innerHTML = data.html ||
        ('<div class="no-products">' + escapeHtml(i18n('no_products_found')) + '</div>');
    } catch (err) {
      if (loading) loading.hidden = true;
      if (content) {
        content.hidden = false;
        content.innerHTML =
          '<div class="no-products">' +
          escapeHtml(isConnectionError(err) ? i18n('order_details_load_error') : ((err && err.message) || i18n('order_details_load_error'))) +
          '</div>';
      }
    }
  }

  function toggleModalOrderDetails() {
    var panel = $('deliveryOrderDetails');
    if (!panel) return;
    if (!panel.hidden) {
      setOrderDetailsExpanded(false);
      return;
    }
    loadModalOrderDetails();
  }

  function formatTime(value) {
    if (!value) return '';
    var d = new Date(value.replace(' ', 'T'));
    if (isNaN(d.getTime())) return value;
    return d.toLocaleString(window.__BAKERY_LOCALE__ === 'es' ? 'es-ES' : 'en-US', {
      month: 'short',
      day: 'numeric',
      hour: 'numeric',
      minute: '2-digit'
    });
  }

  async function readJsonResponse(response, fallbackMessage) {
    var raw = typeof response.bakeryRawText === 'string' ? response.bakeryRawText : await response.text();
    var data = null;
    try {
      data = raw ? JSON.parse(raw) : null;
    } catch (err) {
      var statusHint = response.status === 401 || response.status === 403
        ? i18n('session_expired')
        : i18n('photo_service_invalid');
      throw new Error(statusHint);
    }
    if (response.status === 401 || response.status === 403) {
      var authError = new Error(i18n('session_expired'));
      authError.isSessionError = true;
      throw authError;
    }
    if (!response.ok) {
      throw new Error((data && (data.error || data.message)) || fallbackMessage || i18n('request_failed'));
    }
    return data;
  }

  function applyCsrfToken(token) {
    if (!token) return false;
    if (typeof window.bakerySetCsrfToken === 'function') {
      return window.bakerySetCsrfToken(token);
    }
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (!meta) return false;
    meta.setAttribute('content', token);
    return true;
  }

  // The route page listens for these so phone Back closes the capture layer first.
  // A missing CustomEvent (old WebView) must never break opening or closing the camera.
  function announceCapture(name) {
    try {
      if (typeof CustomEvent === 'function') {
        document.dispatchEvent(new CustomEvent(name));
      }
    } catch (ignored) { /* the announcement is cosmetic */ }
  }

  async function refreshRouteSession(options) {
    if (state.sessionRefreshPromise) {
      return state.sessionRefreshPromise;
    }
    if (!(options && options.force) && state.lastPingAt && (Date.now() - state.lastPingAt) < SESSION_FRESH_MS) {
      return { ok: true, cached: true };
    }

    state.sessionRefreshPromise = (async function () {
      try {
        var response = await fetchWithTimeout('driver_session_ping.php', {
          cache: 'no-store',
          credentials: 'same-origin',
          headers: { Accept: 'application/json' }
        }, PING_FETCH_TIMEOUT_MS, function (pingResponse) {
          // Read the body inside the wait limit, then hand both on.
          return pingResponse.text().then(function (raw) {
            pingResponse.bakeryRawText = raw;
            return pingResponse;
          });
        });
        if (response.redirected && /login\.php(?:[?#]|$)/i.test(response.url || '')) {
          var redirectError = new Error(i18n('session_expired'));
          redirectError.isSessionError = true;
          throw redirectError;
        }
        var data = await readJsonResponse(response, i18n('session_expired'));
        if (!data || !data.success || !data.csrf_token) {
          var sessionError = new Error(i18n('session_expired'));
          sessionError.isSessionError = true;
          throw sessionError;
        }
        applyCsrfToken(data.csrf_token);
        state.lastPingAt = Date.now();
        return { ok: true };
      } catch (err) {
        state.lastPingAt = 0;
        if (err && err.isSessionError) {
          throw err;
        }
        var offlinePing = isConnectionError(err);
        var networkError = new Error(offlinePing ? errorText(err) : ((err && err.message) || i18n('session_expired')));
        networkError.isSessionError = true;
        networkError.isNetworkError = offlinePing;
        throw networkError;
      }
    })();

    try {
      return await state.sessionRefreshPromise;
    } finally {
      state.sessionRefreshPromise = null;
    }
  }

  function stopCamera() {
    if (state.stream) {
      state.stream.getTracks().forEach(function (track) {
        track.stop();
      });
      state.stream = null;
    }
    state.cameraActive = false;
    var video = $('deliveryCameraVideo');
    if (video) {
      video.srcObject = null;
    }
  }

  function showLivePreview() {
    var video = $('deliveryCameraVideo');
    var canvas = $('deliveryCameraCanvas');
    var preview = $('deliveryPhotoPreview');
    var frame = $('deliveryCameraFrame');
    if (video) video.style.display = 'block';
    if (canvas) canvas.style.display = 'none';
    if (preview) {
      preview.style.display = 'none';
      preview.removeAttribute('src');
    }
    revokePreviewUrl();
    if (frame) frame.classList.toggle('is-camera-idle', !state.cameraActive);
    var modal = $('deliveryPhotoModal');
    if (modal) modal.classList.remove('camera-unavailable');
    state.blob = null;
    var captureBtn = $('deliveryCaptureBtn');
    if (captureBtn) {
      captureBtn.classList.remove('hidden');
      captureBtn.textContent = state.cameraActive
        ? i18n(state.secondPhoto ? 'take_second_photo' : 'take_photo')
        : i18n('activate_camera');
    }
    var retakeBtn = $('deliveryRetakeBtn');
    if (retakeBtn) retakeBtn.classList.add('hidden');
  }

  function showCapturedPreview(objectUrl) {
    var video = $('deliveryCameraVideo');
    var canvas = $('deliveryCameraCanvas');
    var preview = $('deliveryPhotoPreview');
    var frame = $('deliveryCameraFrame');
    if (video) video.style.display = 'none';
    if (canvas) canvas.style.display = 'none';
    if (preview) {
      revokePreviewUrl();
      state.previewUrl = objectUrl || '';
      preview.src = objectUrl;
      preview.style.display = 'block';
    }
    if (frame) frame.classList.remove('is-camera-idle');
    $('deliveryCaptureBtn').classList.add('hidden');
    $('deliveryRetakeBtn').classList.remove('hidden');
  }

  function isLikelyMobile() {
    return /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent || '');
  }

  function usesCompactCapture() {
    if (isLikelyMobile()) return true;
    if (window.matchMedia) {
      return window.matchMedia('(max-width: 768px), (pointer: coarse)').matches;
    }
    return window.innerWidth <= 768;
  }

  function smallViewportCap() {
    var probe = document.getElementById('deliverySvhProbe');
    if (!probe) {
      probe = document.createElement('div');
      probe.id = 'deliverySvhProbe';
      probe.setAttribute('aria-hidden', 'true');
      probe.style.cssText = 'position:fixed;left:0;top:0;height:100svh;width:0;overflow:hidden;visibility:hidden;pointer-events:none;';
      document.documentElement.appendChild(probe);
    }
    var measured = Math.round(probe.getBoundingClientRect().height);
    return measured > 0 ? measured : 0;
  }

  function removeSmallViewportCap() {
    var probe = document.getElementById('deliverySvhProbe');
    if (probe && probe.parentNode) probe.parentNode.removeChild(probe);
  }

  function syncPhotoModalViewportHeight() {
    if (!usesCompactCapture() || state.inline) return;
    var modal = $('deliveryPhotoModal');
    if (!modal || !document.body.classList.contains('photo-mode-open')) return;
    var visible = window.innerHeight || 0;
    if (window.visualViewport && window.visualViewport.height > 0) {
      visible = Math.round(window.visualViewport.height);
    }
    var small = smallViewportCap();
    if (small > 0) visible = Math.min(visible, small);
    if (visible > 0) {
      modal.style.setProperty('--photo-modal-locked-height', Math.round(visible) + 'px');
    }
  }

  function lockPhotoModalViewport() {
    if (!usesCompactCapture() || state.inline) return;
    var modal = $('deliveryPhotoModal');
    if (!modal) return;
    if (!document.body.style.top) {
      state.scrollLockY = window.scrollY || document.documentElement.scrollTop || 0;
      document.body.style.top = '-' + state.scrollLockY + 'px';
    }
    syncPhotoModalViewportHeight();
  }

  function unlockPhotoModalViewport() {
    removeSmallViewportCap();
    var modal = $('deliveryPhotoModal');
    if (modal) {
      modal.style.removeProperty('--photo-modal-locked-height');
    }
    document.body.style.top = '';
    if (state.scrollLockY) {
      window.scrollTo(0, state.scrollLockY);
    }
    state.scrollLockY = 0;
  }

  function updateNativeCameraControls() {
    var pickerBtn = $('deliveryFilePickerBtn');
    var captureBtn = $('deliveryCaptureBtn');
    var skipBtn = $('deliverySkipPhotoInlineBtn');
    var inAppBtn = $('deliveryInAppCameraBtn');
    var isDeparture = state.photoReturnStep === 'complete';
    var modal = $('deliveryPhotoModal');
    var nativeMode = !!(modal && (modal.classList.contains('native-camera-mode') || modal.classList.contains('camera-unavailable')));
    if (pickerBtn) {
      // In the in-app viewfinder this is the "switch" option; in native mode it is the main button.
      pickerBtn.textContent = isDeparture
        ? i18n('take_departure_photo')
        : (nativeMode ? i18n('phone_camera') : i18n('use_phone_camera'));
    }
    if (captureBtn) {
      captureBtn.textContent = isDeparture
        ? i18n('take_departure_photo')
        : (state.cameraActive ? i18n(state.secondPhoto ? 'take_second_photo' : 'take_photo') : i18n('activate_camera'));
    }
    if (skipBtn) {
      // The second photo is optional, so its escape hatch is just "Back", with no reason chips.
      skipBtn.textContent = state.secondPhoto
        ? i18n('back')
        : (isDeparture ? i18n('skip_departure_photo') : i18n('skip_photo'));
    }
    if (inAppBtn) {
      inAppBtn.hidden = !(nativeMode && inlineCameraSupported());
    }
  }

  function setPhotoControlsBusy(isBusy) {
    ['deliveryCaptureBtn', 'deliveryRetakeBtn', 'deliveryFilePickerBtn', 'deliveryInAppCameraBtn', 'deliveryGalleryPickerBtn', 'deliverySkipPhotoInlineBtn']
      .forEach(function (id) {
        var button = $(id);
        if (button) button.disabled = isBusy;
      });
    var cameraInput = $('deliveryFileInput');
    var galleryInput = $('deliveryGalleryInput');
    if (cameraInput) cameraInput.disabled = isBusy;
    if (galleryInput) galleryInput.disabled = isBusy;
  }

  function useNativeCamera() {
    stopCamera();
    showLivePreview();
    var modal = $('deliveryPhotoModal');
    var frame = $('deliveryCameraFrame');
    var video = $('deliveryCameraVideo');
    if (modal) {
      modal.classList.add('native-camera-mode');
      modal.classList.remove('camera-unavailable');
    }
    if (frame) frame.classList.add('is-camera-idle');
    if (video) video.style.display = 'none';
    setStatus('', '');
    updateNativeCameraControls();
  }

  function openNativeCameraPicker() {
    var input = $('deliveryFileInput');
    if (!input || state.uploading || state.preparing) {
      return false;
    }
    input.disabled = false;

    // iPhone and Android only allow the native camera picker to open while the
    // original tap is still active. Keep this call synchronous: do not move it
    // behind requestAnimationFrame, a promise, or a network request.
    try {
      input.click();
      return true;
    } catch (err) {
      return false;
    }
  }

  function showCameraTipOnce() {
    var tip = $('deliveryCameraTip');
    if (!tip) return;
    tip.hidden = !(isIosSafari() && storageGet(CAMERA_TIP_KEY) !== '1');
  }

  function beginPhotoCapture() {
    try {
      if (!inlineCameraAvailable()) {
        useNativeCamera();
        return;
      }
      showCameraTipOnce();
      var cameraPromise = startCamera();
      if (cameraPromise && typeof cameraPromise.catch === 'function') {
        cameraPromise.catch(function (err) {
          reportArrivalPhotoFailure(err);
        });
      }
    } catch (err) {
      reportArrivalPhotoFailure(err);
    }
  }

  function hasPhotoType(type) {
    return state.photos.some(function (photo) {
      return String(photo.photo_type || '').toLowerCase() === String(type).toLowerCase();
    });
  }

  function resumeAfterSavedArrival() {
    if (!state.resumeIfPhotographed) return;
    state.resumeIfPhotographed = false;
    if ((state.currentStep !== 'photo' && state.currentStep !== 'arrive') || state.blob || state.uploading || state.preparing) return;
    var arrival = null;
    state.photos.forEach(function (photo) {
      if (!arrival && String(photo.photo_type || '').toLowerCase() === 'before') arrival = photo;
    });
    if (!arrival) return;
    stopCamera();
    setProofState('saved', thumbUrl(arrival));
    goToStep('delivery');
  }

  function stopHasProofPhoto() {
    return hasPhotoType('Before') || hasPhotoType('After') || hasPhotoType('Receipt');
  }

  function updatePhotoWorkflowUi(applySuggestedType) {
    var typeSelect = $('deliveryPhotoType');
    var heading = $('deliveryCameraHeading');
    var guidance = $('deliveryPhotoGuidance');
    if (!typeSelect) return;

    if (applySuggestedType && !state.retakePhotoId) {
      if (state.photoMode === 'review') {
        typeSelect.value = (state.reviewAddAfter || hasPhotoType('Before')) ? 'After' : 'Before';
      } else {
        typeSelect.value = (state.photoReturnStep === 'complete' || state.secondPhoto || state.currentStep === 'leave') ? 'After' : 'Before';
      }
    }

    var type = typeSelect.value || 'Before';
    if (heading) {
      heading.textContent = state.secondPhoto
        ? i18n('second_photo_title')
        : state.retakePhotoId
        ? i18n('retake_photo_type', type.toLowerCase())
        : type === 'Before'
          ? i18n('take_arrival_photo')
          : type === 'After'
            ? i18n('take_departure_photo')
            : i18n('take_receipt_photo');
    }
    if (guidance) {
      guidance.textContent = state.secondPhoto
        ? i18n('second_photo_hint')
        : type === 'Before'
        ? i18n('photo_guidance')
        : type === 'After'
          ? i18n('departure_guidance')
          : i18n('receipt_guidance');
    }
    updateNativeCameraControls();
  }

  function setPhotoMode(mode) {
    state.photoMode = mode === 'review' ? 'review' : 'capture';

    var isReview = state.photoMode === 'review';
    var cameraSection = $('deliveryCameraSection');
    var reviewActions = $('deliveryReviewActions');
    var gallery = $('deliveryPhotosGallerySection');
    var title = $('deliveryPhotoModalTitle');
    var eyebrow = $('deliveryModalEyebrow');
    var wizardSteps = $('deliveryWizardSteps');
    var wizardActions = $('deliveryWizardActions');
    var invoiceFooter = $('deliveryInvoiceFooterActions');

    if (cameraSection) cameraSection.hidden = isReview;
    if (reviewActions) reviewActions.hidden = !isReview;
    if (gallery) gallery.open = isReview;
    if (wizardSteps) wizardSteps.hidden = isReview;
    if (wizardActions) wizardActions.hidden = isReview;
    if (invoiceFooter) invoiceFooter.hidden = !isReview && state.currentStep !== 'invoice';
    if (title) title.textContent = isReview ? i18n('delivery_photos') : i18n('arrival_photo');
    if (eyebrow) eyebrow.textContent = isReview ? i18n('delivery_photos') : i18n('stop_workflow');
  }

  function deliveryStepIsDone(step, info) {
    info = info || {};
    if (step === 'photo') {
      if (info.proofState === 'skipped') return false;
      return info.proofState === 'saved' || info.proofState === 'queued' || info.hasProofPhoto === true;
    }
    if (step === 'delivery') {
      return info.confirmationSaved === true && info.visualStep === 'invoice';
    }
    return false;
  }

  function isFinalShot() {
    return state.currentStep === 'leave'
      || state.photoReturnStep === 'complete'
      || (!!state.secondPhoto && state.photoMode !== 'review');
  }

  function finalPhotoReady() {
    return state.secondState === 'uploading'
      || state.secondState === 'saved'
      || state.secondState === 'queued'
      || hasPhotoType('After');
  }

  // One full-width action plus one skip. Step tabs are how the driver jumps.
  function syncWizardActions() {
    var primaryBtn = $('deliveryWizardPrimaryBtn');
    var skipBtn = $('deliveryWizardSkipBtn');
    var backBtn = $('deliveryWizardBackBtn');
    var step = state.currentStep;
    if (backBtn) backBtn.hidden = true;
    if (!primaryBtn || !skipBtn || state.photoMode === 'review' || step === 'invoice') return;
    primaryBtn.hidden = false;
    primaryBtn.disabled = !!state.submitting;
    primaryBtn.classList.remove('has-saved-photo');
    skipBtn.disabled = !!state.submitting;
    skipBtn.hidden = false;
    // The heading and the messages call the first photo the arrival photo.
    // The button said "delivery photo" for the same picture.
    if (step === 'arrive') {
      primaryBtn.textContent = i18n('take_arrival_photo');
      primaryBtn.setAttribute('data-wizard-action', 'photo');
      skipBtn.textContent = i18n('skip_to_amounts');
      skipBtn.setAttribute('data-wizard-action', 'skip-photo');
    } else if (step === 'photo') {
      primaryBtn.textContent = i18n(isFinalShot() ? 'take_photo' : 'take_arrival_photo');
      primaryBtn.setAttribute('data-wizard-action', 'shutter');
      skipBtn.textContent = i18n('skip_photo');
      skipBtn.setAttribute('data-wizard-action', 'skip-photo');
    } else if (step === 'delivery') {
      primaryBtn.textContent = i18n('take_final_photo');
      primaryBtn.setAttribute('data-wizard-action', 'leave');
      skipBtn.textContent = i18n('finish_without_final');
      skipBtn.setAttribute('data-wizard-action', 'save');
    } else if (step === 'leave') {
      if (finalPhotoReady()) {
        primaryBtn.textContent = i18n('delivered');
        primaryBtn.setAttribute('data-wizard-action', 'save');
        skipBtn.hidden = true;
      } else {
        primaryBtn.textContent = i18n('take_final_photo');
        primaryBtn.setAttribute('data-wizard-action', 'shutter');
        skipBtn.textContent = i18n('finish_without_final');
        skipBtn.setAttribute('data-wizard-action', 'save');
      }
    }
    if (step === 'delivery') {
      if (state.editingAmounts) {
        // Correcting a delivered stop saves its amounts. There is no final photo.
        primaryBtn.textContent = i18n('save_amounts');
        primaryBtn.setAttribute('data-wizard-action', 'save');
        skipBtn.hidden = true;
      }
      if (deliveryQtyBlocksFinish()) {
        primaryBtn.disabled = true;
        skipBtn.disabled = true;
      }
    }
    if ((state.preparing || state.uploading) && (step === 'photo' || step === 'leave') && primaryBtn.getAttribute('data-wizard-action') === 'shutter') {
      primaryBtn.disabled = true;
      primaryBtn.textContent = i18n('saving_photo');
      primaryBtn.setAttribute('data-wizard-action', 'wait');
    }
  }

  function takePhotoNow() {
    if (state.submitting || state.uploading || state.preparing) return;
    if (state.cameraActive && state.stream && inlineCameraAvailable()) {
      captureFromVideo();
      return;
    }
    // Phones only open the native camera during the tap that asked for it.
    if (phoneCameraPreferred() || !inlineCameraAvailable()) {
      useNativeCamera();
      openNativeCameraPicker();
      return;
    }
    captureFromVideo();
  }

  function goToStep(step) {
    if (STEPS.indexOf(step) === -1) step = 'arrive';
    // The final photo is its own step. Leaving that step ends the Photo 2 detour.
    if (step !== 'photo' && step !== 'leave') state.secondPhoto = false;
    state.currentStep = step;
    if (window.bakeryUsageTrack) {
      window.bakeryUsageTrack({ action: 'delivery_step', outcome: 'started', choices: { step: step } });
    }
    state.invoiceReady = step === 'invoice';
    var cameraStep = step === 'photo' || step === 'leave';
    var visualStep = step === 'invoice' ? 'leave' : step;

    var photoSkipped = state.proofState === 'skipped';
    STEPS.forEach(function (s) {
      var panel = document.querySelector('[data-step-panel="' + s + '"]');
      var stepBtn = document.querySelector('.delivery-wizard-step[data-step="' + s + '"]');
      var isReview = state.photoMode === 'review';
      var showPanel = false;
      if (isReview) {
        showPanel = s === 'photo' || s === 'invoice';
      } else if (s === 'photo') {
        showPanel = cameraStep;
      } else {
        showPanel = s === step;
      }
      if (panel) {
        panel.hidden = !showPanel;
        panel.classList.toggle('is-active', showPanel);
      }
      if (stepBtn && !isReview) {
        stepBtn.classList.toggle('is-active', s === visualStep);
        // Main's step order marks a step done once the driver is past it. The
        // photo step is the exception: a skipped photo shows as skipped, not done.
        var markDone = s === 'photo'
          ? deliveryStepIsDone('photo', { proofState: state.proofState, hasProofPhoto: stopHasProofPhoto() })
          : (s !== 'invoice' && STEPS.indexOf(s) < STEPS.indexOf(visualStep));
        stepBtn.classList.toggle('is-done', markDone);
        stepBtn.classList.toggle('is-skipped', s === 'photo' && photoSkipped && visualStep !== 'photo');
        stepBtn.disabled = !!state.submitting;
      }
    });

    var modal = $('deliveryPhotoModal');
    if (modal) {
      modal.classList.toggle('delivery-step-arrive', step === 'arrive');
      modal.classList.toggle('delivery-step-invoice', step === 'invoice');
      modal.classList.toggle('delivery-step-delivery', step === 'delivery');
      modal.classList.toggle('delivery-step-photo', cameraStep);
      modal.classList.toggle('delivery-step-leave', step === 'leave');
      modal.classList.toggle('delivery-step-departure', step === 'leave');
      modal.classList.toggle('delivery-mode-review', state.photoMode === 'review');
    }

    if (state.photoMode === 'review') {
      var reviewFooter = $('deliveryInvoiceFooterActions');
      if (reviewFooter) reviewFooter.hidden = false;
      return;
    }

    var wizardActions = $('deliveryWizardActions');
    var invoiceFooter = $('deliveryInvoiceFooterActions');
    var title = $('deliveryPhotoModalTitle');
    var eyebrow = $('deliveryModalEyebrow');

    if (title && eyebrow) {
      if (step === 'arrive') {
        title.textContent = i18n('im_here');
        eyebrow.textContent = i18n('arrive');
      } else if (step === 'photo') {
        title.textContent = i18n('take_arrival_photo');
        eyebrow.textContent = i18n('photo');
      } else if (step === 'delivery') {
        title.textContent = i18n('step_amounts');
        eyebrow.textContent = i18n('confirm');
      } else if (step === 'leave') {
        title.textContent = finalPhotoReady() ? i18n('delivered') : i18n('take_final_photo');
        eyebrow.textContent = i18n('step_final');
      } else if (step === 'invoice') {
        title.textContent = i18n('delivery_invoice');
        eyebrow.textContent = i18n('confirm');
      }
    }

    if (step === 'delivery') {
      ensureAdjustOpenForRequiredFields();
    }

    updateNativeCameraControls();

    if (step === 'invoice') {
      if (wizardActions) wizardActions.hidden = true;
      if (invoiceFooter) invoiceFooter.hidden = false;
      stopCamera();
    } else {
      if (wizardActions) wizardActions.hidden = false;
      if (invoiceFooter) invoiceFooter.hidden = true;
      if (cameraStep) {
        var typeSelect = $('deliveryPhotoType');
        var leaveDone = step === 'leave' && finalPhotoReady();
        var cameraSection = $('deliveryCameraSection');
        if (cameraSection) cameraSection.hidden = leaveDone;
        if (typeSelect && !state.retakePhotoId && !leaveDone) {
          typeSelect.value = step === 'leave' ? 'After' : 'Before';
        }
        if (!leaveDone) {
          showLivePreview();
          // Do not start a camera here. A failed getUserMedia on entry covered
          // the buttons and consumed the tap that should open the phone camera.
          if (state.photoMode !== 'review' && (phoneCameraPreferred() || !inlineCameraAvailable())) {
            useNativeCamera();
          }
        } else {
          stopCamera();
        }
      } else if (step === 'delivery' || step === 'arrive') {
        stopCamera();
        syncInlineTakePhotoBtn();
      }
    }

    updateSecondPhotoUi();
    if (step === 'delivery') syncCaptureActionBar();
    syncWizardActions();
    var reviewBtn = $('deliveryWizardReviewBtn');
    if (reviewBtn) {
      reviewBtn.hidden = step !== 'delivery';
      reviewBtn.disabled = state.submitting;
    }

    if (step === 'invoice') {
      var scrollEl = $('deliveryStepInvoice');
      if (scrollEl) scrollEl.scrollTop = 0;
    }

    syncPhotoStepChrome();
    setStatus('');
    if (step === 'delivery') window.requestAnimationFrame(revealCountOnShortScreen);
  }

  // A phone held sideways leaves about 170px for the stop, so start at the
  // count. Portrait phones already show it, and a loading or failed order
  // keeps its message at the top.
  function revealCountOnShortScreen() {
    if (state.currentStep !== 'delivery' || window.innerHeight > 500) return;
    if (state.summaryLoading || state.summaryFailed || state.countTouched) return;
    var modal = $('deliveryPhotoModal');
    if (!modal || modal.classList.contains('is-inline')) return;
    var body = modal.querySelector('.photo-modal-body');
    var fields = modal.querySelector('#deliveryConfirmation .delivery-confirmation-fields');
    if (!body || !fields) return;
    var delta = fields.getBoundingClientRect().top - body.getBoundingClientRect().top - 8;
    if (delta > 0) body.scrollTop += delta;
  }

  function syncPhotoStepChrome() {
    var stepBtn = document.querySelector('.delivery-wizard-step[data-step="photo"]');
    var skipped = state.proofState === 'skipped';
    var showingPhoto = state.currentStep === 'photo';
    if (stepBtn) {
      stepBtn.classList.toggle('is-skipped', skipped && !showingPhoto);
      if (skipped && !showingPhoto) stepBtn.classList.remove('is-done');
      var label = stepBtn.querySelector('.delivery-wizard-step-label');
      if (label) {
        if (!label.getAttribute('data-default-label')) {
          label.setAttribute('data-default-label', label.textContent || '');
        }
        label.textContent = (skipped && !showingPhoto)
          ? i18n('photo_skipped', 'Skipped')
          : (label.getAttribute('data-default-label') || label.textContent);
      }
    }
    var retake = $('deliveryInlineRetake');
    if (retake) {
      retake.textContent = skipped ? i18n('take_photo_action', 'Take photo') : i18n('retake', 'Retake');
    }
  }

  function updateWizardPrimaryLabel() {
    var primaryBtn = $('deliveryWizardPrimaryBtn');
    if (!primaryBtn || state.currentStep !== 'photo') return;
    primaryBtn.classList.remove('has-saved-photo');
  }

  function openDeliveryAdjust() {
    var details = $('deliveryAdjustDetails');
    if (details) details.open = true;
  }

  function ensureAdjustOpenForRequiredFields() {
    var needsAdjust = false;
    if (state.pricingMissing && canEditPricing()) {
      needsAdjust = true;
    }
    if (state.paymentCollection === 'cod') {
      needsAdjust = true;
    }
    var pieces = parseInt($('deliveryPiecesInput') && $('deliveryPiecesInput').value, 10);
    if (state.orderedPieces > 0 && Number.isInteger(pieces) && pieces !== state.orderedPieces) {
      needsAdjust = true;
    }
    if (needsAdjust) {
      openDeliveryAdjust();
    }
  }

  function showReviewCameraControls() {
    var cameraSection = $('deliveryCameraSection');
    var reviewActions = $('deliveryReviewActions');
    if (cameraSection) cameraSection.hidden = false;
    if (reviewActions) reviewActions.hidden = true;
    showLivePreview();
  }

  async function startCamera() {
    try {
      await startCameraNow();
    } catch (err) {
      reportArrivalPhotoFailure(err);
    }
  }

  async function startCameraNow() {
    stopCamera();
    showLivePreview();
    updatePhotoWorkflowUi(false);
    var cameraModal = $('deliveryPhotoModal');
    if (cameraModal) cameraModal.classList.remove('native-camera-mode');
    updateNativeCameraControls();

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      var unsupportedModal = $('deliveryPhotoModal');
      if (unsupportedModal) unsupportedModal.classList.add('camera-unavailable');
      setStatus(i18n('camera_api_unavailable'), 'error');
      return;
    }

    setStatus(i18n('starting_camera'), 'loading');

    var constraints = {
      audio: false,
      video: {
        facingMode: { ideal: isLikelyMobile() ? 'environment' : 'user' },
        width: { ideal: 1280 },
        height: { ideal: 960 }
      }
    };

    try {
      state.stream = await navigator.mediaDevices.getUserMedia(constraints);
      state.cameraActive = true;
      var captureButton = $('deliveryCaptureBtn');
      if (captureButton) captureButton.textContent = i18n(state.secondPhoto ? 'take_second_photo' : 'take_photo');
    } catch (err) {
      try {
        state.stream = await navigator.mediaDevices.getUserMedia({
          audio: false,
          video: true
        });
        state.cameraActive = true;
      } catch (err2) {
        var msg = i18n('could_not_open_camera');
        if (err2 && err2.name === 'NotAllowedError') {
          storageSet(CAMERA_DENIED_KEY, String(Date.now()));
          useNativeCamera();
          setStatus(i18n('camera_permission_denied'), 'error');
          return;
        } else if (
          location.protocol === 'http:' &&
          location.hostname !== 'localhost' &&
          location.hostname !== '127.0.0.1'
        ) {
          msg = i18n('camera_https');
        }
        var unavailableModal = $('deliveryPhotoModal');
        if (unavailableModal) unavailableModal.classList.add('camera-unavailable');
        setStatus(msg, 'error');
        return;
      }
    }

    var video = $('deliveryCameraVideo');
    var frame = $('deliveryCameraFrame');
    var activeModal = $('deliveryPhotoModal');
    // Review mode shows the camera on its own panel (Add a photo, Retake) while the step stays 'invoice',
    // so only a guided stop that already moved past the photo step should drop the stream.
    var cameraStillWanted = state.currentStep === 'photo' || state.currentStep === 'leave' || state.photoMode === 'review';
    if ((activeModal && activeModal.getAttribute('aria-hidden') === 'true') || !cameraStillWanted) {
      stopCamera();
      return;
    }
    if (frame) frame.classList.remove('is-camera-idle');
    if (!video) {
      setStatus(i18n('could_not_open_camera'), 'error');
      return;
    }
    video.srcObject = state.stream;
    try {
      await video.play();
    } catch (playErr) {
      // Autoplay can fail; user can still tap capture after gesture.
    }
    setStatus(
      state.retakePhotoId
        ? i18n('camera_ready_replacement')
        : i18n('camera_ready'),
      'success'
    );
  }

  function captureFromVideo() {
    if (!state.stream) {
      startCamera();
      return;
    }
    var video = $('deliveryCameraVideo');
    var frame = $('deliveryCameraFrame');
    if (frame) frame.classList.remove('is-camera-idle');
    var canvas = $('deliveryCameraCanvas');
    if (!video || !canvas || !video.videoWidth) {
      setStatus(i18n('camera_not_ready'), 'error');
      return;
    }

    var caps = photoCaps();
    var largest = Math.max(video.videoWidth, video.videoHeight);
    var scale = largest > caps.maxDimension ? caps.maxDimension / largest : 1;
    canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
    canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
    stopCamera();
    storageSet(CAMERA_TIP_KEY, '1');
    var tip = $('deliveryCameraTip');
    if (tip) tip.hidden = true;

    canvas.toBlob(function (blob) {
      if (!blob) {
        setStatus(i18n('capture_failed'), 'error');
        return;
      }
      state.blob = blob;
      var objectUrl = URL.createObjectURL(blob);
      showCapturedPreview(objectUrl);
      startBackgroundUpload(blob, 'arrival-photo.jpg', objectUrl);
    }, 'image/jpeg', caps.quality);
  }

  /**
   * The arrival photo uploads while the driver checks the totals. Delivered
   * waits on state.uploadPromise, so the stop never saves ahead of its photo.
   */
  function startBackgroundUpload(blob, filename, objectUrl, forcedFinal) {
    var second = forcedFinal === true || isFinalShot();
    var guided = state.photoMode !== 'review' && !state.retakePhotoId && (state.currentStep === 'arrive' || state.currentStep === 'photo' || state.currentStep === 'delivery' || state.currentStep === 'leave');
    // Read the type now: the select is reset as soon as the amounts screen returns.
    var typeSelect = $('deliveryPhotoType');
    var photoType = second ? 'After' : ((typeSelect && typeSelect.value) || 'Before');
    if (second) {
      // The shared preview URL is revoked when the camera restarts; keep the Photo 2 thumb on its own.
      revokeSecondThumb();
      state.secondThumbUrl = URL.createObjectURL(blob);
      objectUrl = state.secondThumbUrl;
    }
    if (guided && second) {
      setSecondState('uploading', objectUrl);
      if (state.currentStep === 'photo' || state.currentStep === 'arrive' || state.currentStep === 'delivery') {
        goToStep('leave');
      } else {
        syncWizardActions();
      }
      setPhotoTypeForNextShot();
    } else if (guided) {
      setProofState('uploading', objectUrl);
      if (state.currentStep === 'photo' || state.currentStep === 'arrive') goToStep('delivery');
    } else {
      setStatus(i18n('photo_captured_saving'), 'loading');
    }
    state.uploadPromise = uploadBlob(blob, filename, { photoType: photoType, second: second }).finally(function () {
      state.uploadPromise = null;
    });
    return state.uploadPromise;
  }

  function revokeSecondThumb() {
    if (state.secondThumbUrl) {
      try {
        URL.revokeObjectURL(state.secondThumbUrl);
      } catch (err) {
        // Nothing to clean up.
      }
      state.secondThumbUrl = '';
    }
  }

  function setPhotoTypeForNextShot() {
    var typeSelect = $('deliveryPhotoType');
    if (typeSelect) typeSelect.value = 'Before';
    updatePhotoWorkflowUi(false);
  }

  /**
   * Photo 2 is optional and can be taken either right after the arrival photo
   * (from the charge screen, before Delivered) or from the toast after. It
   * uploads in the background like photo 1, so Delivered is never blocked on it.
   */
  function setSecondState(kind, objectUrl) {
    state.secondState = kind;
    var box = $('deliveryInlineProof2');
    var thumb = $('deliveryInlineThumb2');
    var label = $('deliveryInlineProofLabel2');
    if (box) {
      box.hidden = !kind;
      box.setAttribute('data-proof-state', kind || '');
    }
    if (thumb) {
      if (objectUrl) {
        thumb.src = objectUrl;
        thumb.hidden = false;
      } else if (!kind) {
        thumb.removeAttribute('src');
        thumb.hidden = true;
      }
    }
    if (label) {
      var text = '';
      if (kind === 'uploading') text = i18n('second_photo_saving');
      else if (kind === 'saved') text = i18n('second_photo_saved');
      else if (kind === 'queued') text = i18n('outbox_queued');
      label.textContent = text;
    }
    updateSecondPhotoUi();
    if (state.currentStep === 'leave') syncWizardActions();
  }

  function updateSecondPhotoUi() {
    var btn = $('deliverySecondPhotoBtn');
    var actions = $('deliveryWizardActions');
    var onCharge = false;
    // The final-photo step is Photo 2. It stays optional and never blocks Delivered.
    var show = onCharge && !state.secondState && !state.submitting;
    if (btn) btn.hidden = !show;
    if (actions) actions.classList.toggle('has-photo2', show);
  }

  function savedAfterPhoto() {
    var found = null;
    state.photos.forEach(function (photo) {
      if (String(photo.photo_type || '').toLowerCase() === 'after') found = photo;
    });
    return found;
  }

  function syncSecondPhotoFromList() {
    if (state.photoMode === 'review' || state.secondPhoto) return;
    var after = savedAfterPhoto();
    if (after && state.secondState !== 'uploading') {
      setSecondState('saved', thumbUrl(after));
    } else if (!after && state.secondState === 'saved') {
      setSecondState('');
    }
  }

  function startSecondPhoto(options) {
    options = options || {};
    if (state.submitting || state.uploading || state.preparing) return;
    if ((state.currentStep !== 'delivery' && state.currentStep !== 'leave') || state.photoMode === 'review') return;
    state.secondPhoto = true;
    state.blob = null;
    var existing = options.retake ? savedAfterPhoto() : null;
    state.retakePhotoId = existing ? Number(existing.id) : null;
    var typeSelect = $('deliveryPhotoType');
    if (typeSelect) typeSelect.value = 'After';
    updatePhotoWorkflowUi(false);
    goToStep('leave');
  }

  function cancelSecondPhoto() {
    if (state.uploading || state.preparing) return;
    state.secondPhoto = false;
    state.retakePhotoId = null;
    state.blob = null;
    stopCamera();
    setPhotoTypeForNextShot();
    goToStep('delivery');
  }

  function scrollCaptureFieldIntoView(field) {
    if (!field || typeof field.scrollIntoView !== 'function') return;
    var run = function () {
      syncCaptureActionBar();
      field.scrollIntoView({ block: 'center', inline: 'nearest' });
    };
    run();
    window.setTimeout(run, 280);
  }

  function syncCaptureActionBar() {
    var footer = document.querySelector('#deliveryPhotoModal.is-inline .photo-modal-footer');
    if (!footer) return;
    var height = Math.ceil(footer.getBoundingClientRect().height);
    if (height > 0) {
      document.body.style.setProperty('--driver-action-bar', height + 'px');
    }
  }

  function syncInlineTakePhotoBtn() {
    var btn = $('deliveryInlineTakePhotoBtn');
    if (!btn) return;
    var hasProof = state.proofState === 'uploading' || state.proofState === 'saved' || state.proofState === 'queued' || state.proofState === 'skipped' || stopHasProofPhoto();
    btn.hidden = hasProof || state.photoMode === 'review';
    btn.disabled = !!(state.uploading || state.preparing || state.submitting);
  }

  function setProofState(kind, objectUrl) {
    state.proofState = kind;
    syncInlineTakePhotoBtn();
    var box = $('deliveryInlineProof');
    var thumb = $('deliveryInlineThumb');
    var label = $('deliveryInlineProofLabel');
    if (!box) return;
    var hasShot = kind === 'uploading' || kind === 'saved' || kind === 'queued';
    var retake = box.querySelector('.delivery-inline-retake');
    if (retake) retake.hidden = !hasShot;
    // Before any photo, show Take photo. "No photo" + Retake is only for a shot that exists.
    box.hidden = !hasShot;
    box.setAttribute('data-proof-state', kind || '');
    if (thumb) {
      if (objectUrl) {
        thumb.src = objectUrl;
        thumb.hidden = false;
      } else if (kind === 'skipped' || !kind) {
        thumb.removeAttribute('src');
        thumb.hidden = true;
      }
    }
    updateSecondPhotoUi();
    if (label) {
      var text = '';
      if (kind === 'uploading') text = i18n('saving_photo');
      else if (kind === 'saved') text = i18n('first_photo_saved');
      else if (kind === 'queued') text = i18n('outbox_queued');
      else if (kind === 'skipped') text = i18n('photo_skipped', 'Skipped');
      label.textContent = text;
    }
    syncPhotoStepChrome();
  }

  function retakeCapture(options) {
    options = options || {};
    if (state.blob) {
      state.blob = null;
    }
    if (!inlineCameraAvailable()) {
      useNativeCamera();
      if (options.message) {
        setStatus(options.message, options.kind || '');
      }
      return;
    }
    showLivePreview();
    if (state.stream) {
      var video = $('deliveryCameraVideo');
      if (video) {
        video.srcObject = state.stream;
        video.play().catch(function () {});
      }
      setStatus(i18n('camera_ready'), 'success');
    } else {
      startCamera();
    }
  }

  function getCoords(options) {
    options = options || {};
    return new Promise(function (resolve) {
      if (!navigator.geolocation) {
        resolve({ latitude: '', longitude: '', accuracy_m: '', status: 'unavailable', client_at: '' });
        return;
      }
      var settled = false;
      var timeoutMs = options.timeout || 1500;
      var finish = function (payload) {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        resolve(payload);
      };
      var timer = setTimeout(function () {
        finish({ latitude: '', longitude: '', accuracy_m: '', status: 'timeout', client_at: '' });
      }, timeoutMs + 100);
      navigator.geolocation.getCurrentPosition(
        function (pos) {
          finish({
            latitude: String(pos.coords.latitude),
            longitude: String(pos.coords.longitude),
            accuracy_m: pos.coords.accuracy != null ? String(pos.coords.accuracy) : '',
            status: 'captured',
            client_at: pos.timestamp ? new Date(pos.timestamp).toISOString() : ''
          });
        },
        function (err) {
          var status = 'error';
          if (err && err.code === 1) {
            status = 'denied';
          }
          finish({ latitude: '', longitude: '', accuracy_m: '', status: status, client_at: '' });
        },
        {
          enableHighAccuracy: options.enableHighAccuracy === true,
          timeout: timeoutMs,
          maximumAge: options.maximumAge || 120000
        }
      );
    });
  }

  function appendGpsParams(body, coords) {
    coords = coords || {};
    return body
      + '&gps_latitude=' + encodeURIComponent(coords.latitude || '')
      + '&gps_longitude=' + encodeURIComponent(coords.longitude || '')
      + '&gps_accuracy_m=' + encodeURIComponent(coords.accuracy_m || '')
      + '&gps_status=' + encodeURIComponent(coords.status || 'unavailable')
      + '&gps_client_at=' + encodeURIComponent(coords.client_at || '');
  }

  function findPhoto(photoId) {
    return state.photos.find(function (p) {
      return Number(p.id) === Number(photoId);
    });
  }

  function renderPhotos() {
    var grid = $('deliveryPhotosGrid');
    var countEl = $('deliveryPhotoCount');
    if (!grid) return;

    if (countEl) {
      countEl.textContent = state.photos.length
        ? '(' + state.photos.length + ')'
        : '';
    }
    var modal = $('deliveryPhotoModal');
    if (modal) {
      modal.classList.toggle('has-saved-photo', state.photos.length > 0);
    }
    updateWizardPrimaryLabel();

    if (!state.photos.length) {
      grid.innerHTML = '<div class="no-photos">' + escapeHtml(i18n('no_photos')) + '</div>';
      return;
    }

    grid.innerHTML = state.photos
      .map(function (photo) {
        var type = escapeHtml(photo.photo_type || i18n('photo'));
        var time = escapeHtml(formatTime(photo.created_at));
        var url = escapeHtml(thumbUrl(photo));
        var fallback = escapeHtml(thumbUrl(photo) !== String(photo.url || '') ? (photo.url || '') : (photo.fallback_url || ''));
        var id = Number(photo.id);
        return (
          '<div class="existing-photo-item" data-photo-id="' +
          id +
          '">' +
          '<button type="button" class="delivery-photo-thumb-btn" data-action="view" data-photo-id="' +
          id +
          '" aria-label="' + escapeHtml(i18n('view_photo').replace(':type', type)) + ' ' +
          type +
          ' photo">' +
          '<img src="' +
          url +
          '" alt="' +
          type +
          '" loading="lazy" data-fallback="' +
          fallback +
          '">' +
          '</button>' +
          '<div class="photo-label">' +
          '<span class="photo-type-label">' +
          type +
          '</span>' +
          '<span class="photo-time">' +
          time +
          '</span>' +
          '</div>' +
          '<div class="delivery-photo-item-actions">' +
          '<button type="button" class="btn btn-outline btn-sm" data-action="view" data-photo-id="' +
          id +
          '">' + escapeHtml(i18n('view')) + '</button>' +
          '<button type="button" class="btn btn-outline btn-sm" data-action="retake" data-photo-id="' +
          id +
          '">' + escapeHtml(i18n('retake')) + '</button>' +
          '<button type="button" class="btn btn-danger btn-sm" data-action="remove" data-photo-id="' +
          id +
          '">' + escapeHtml(i18n('remove')) + '</button>' +
          '</div>' +
          '</div>'
        );
      })
      .join('');

    grid.querySelectorAll('img[data-fallback]').forEach(function (img) {
      img.addEventListener('error', function onErr() {
        var fb = img.getAttribute('data-fallback');
        if (fb && img.src !== fb) {
          img.src = fb;
        }
        img.removeEventListener('error', onErr);
      });
    });
  }

  function applyLoadedPhotos() {
    syncPhoto2Pending();
    renderPhotos();
    updatePhotoWorkflowUi(true);
    resumeAfterSavedArrival();
    syncSecondPhotoFromList();
    if (state.currentStep === 'delivery' && !state.proofState && state.photos.length > 0) {
      setProofState('saved', thumbUrl(state.photos[0]));
    }
    syncInlineTakePhotoBtn();
    if (state.photos.length > 0) {
      maybeEnableGpsTracking();
    }
    rememberStopPhotos();
  }

  function rememberStopPhotos() {
    var encoded = JSON.stringify(state.photos || []);
    var stop = document.querySelector('.stop-item[data-daily-order-id="' + String(state.dailyOrderId || 0) + '"]');
    if (stop) stop.setAttribute('data-photos', encoded);
  }

  function invalidateStopPhotos(dailyOrderId, customerId) {
    var orderId = String(dailyOrderId || '');
    var storeId = String(customerId || '');
    document.querySelectorAll('.stop-item').forEach(function (stop) {
      var sameOrder = orderId !== '' && orderId !== '0' && String(stop.getAttribute('data-daily-order-id') || '') === orderId;
      var sameStore = storeId !== '' && storeId !== '0' && String(stop.getAttribute('data-customer-id') || '') === storeId;
      if (sameOrder || sameStore) stop.removeAttribute('data-photos');
    });
  }

  window.invalidateStopPhotos = invalidateStopPhotos;

  function seedPhotosFromPage() {
    var stop = document.querySelector('.stop-item[data-daily-order-id="' + String(state.dailyOrderId || 0) + '"]');
    if (!stop || !stop.hasAttribute('data-photos')) return false;
    try {
      var photos = JSON.parse(stop.getAttribute('data-photos') || '[]');
      state.photos = Array.isArray(photos) ? photos : [];
    } catch (err) {
      return false;
    }
    applyLoadedPhotos();
    return true;
  }

  async function loadPhotos() {
    var grid = $('deliveryPhotosGrid');
    var requestCustomerId = state.customerId;
    var requestDate = state.date;
    if (grid) {
            grid.innerHTML = '<div class="loading-photos">' + i18n('loading_photos') + '</div>';
    }

    try {
      var body =
        'action=list' +
        '&driver_id=' +
        encodeURIComponent(String(state.driverId)) +
        '&customer_id=' +
        encodeURIComponent(String(requestCustomerId)) +
        '&date=' +
        encodeURIComponent(requestDate);

      var data = await fetchWithTimeout('upload_driver_photo.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
      }, SAVE_FETCH_TIMEOUT_MS, function (response) {
        return readJsonResponse(response, i18n('could_not_load_photos'));
      });
      if (!data || !data.success) {
        throw new Error((data && data.error) || i18n('could_not_load_photos'));
      }
      if (requestCustomerId !== state.customerId || requestDate !== state.date) return;
      state.photos = data.photos || [];
      applyLoadedPhotos();
    } catch (err) {
      if (requestCustomerId !== state.customerId || requestDate !== state.date) return;
      if (grid) {
        grid.innerHTML =
          '<div class="error-photos">' +
          escapeHtml(isConnectionError(err) ? i18n('could_not_load_photos') : (err.message || i18n('could_not_load_photos'))) +
          '</div>';
      }
    }
  }

  async function deletePhoto(photoId, options) {
    options = options || {};
    var body =
      'action=delete' +
      '&driver_id=' +
      encodeURIComponent(String(state.driverId)) +
      '&photo_id=' +
      encodeURIComponent(String(photoId));

    try {
      await refreshRouteSession();
      var data = await fetchWithTimeout('upload_driver_photo.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body,
        credentials: 'same-origin'
      }, SAVE_FETCH_TIMEOUT_MS, function (response) {
        return readJsonResponse(response, i18n('could_not_remove_photo'));
      });
      if (!data || !data.success) {
        throw new Error((data && data.error) || i18n('could_not_remove_photo'));
      }

      state.photos = state.photos.filter(function (p) {
        return Number(p.id) !== Number(photoId);
      });
      renderPhotos();
      updatePhotoWorkflowUi(true);
      rememberStopPhotos();

      if (!options.silent) {
        setStatus(i18n('photo_removed'), 'success');
      }
      return { ok: true };
    } catch (err) {
      var message = errorText(err, i18n('could_not_remove_photo'));
      if (!options.silent) {
        setStatus(message, 'error');
      }
      return { ok: false, error: message };
    }
  }

  function openViewer(photoId) {
    var photo = findPhoto(photoId);
    if (!photo) return;
    state.viewingPhotoId = Number(photoId);

    var viewer = $('deliveryPhotoViewer');
    var img = $('deliveryViewerImage');
    var title = $('deliveryViewerTitle');
    var meta = $('deliveryViewerMeta');
    if (img) {
      img.src = photo.url;
      img.onerror = function () {
        if (photo.fallback_url && img.src !== photo.fallback_url) {
          img.src = photo.fallback_url;
        }
      };
    }
    if (title) title.textContent = i18n('view_photo').replace(':type', photo.photo_type || i18n('photo'));
    if (meta) {
      var lines = [];
      if (photo.created_at) lines.push(formatTime(photo.created_at));
      if (photo.notes) lines.push(photo.notes);
      meta.textContent = lines.join('\n');
    }
    if (viewer) {
      viewer.style.display = 'flex';
      viewer.setAttribute('aria-hidden', 'false');
    }
  }

  function closeViewer() {
    state.viewingPhotoId = null;
    var viewer = $('deliveryPhotoViewer');
    var img = $('deliveryViewerImage');
    if (viewer) {
      viewer.style.display = 'none';
      viewer.setAttribute('aria-hidden', 'true');
    }
    if (img) img.removeAttribute('src');
  }

  async function removePhotoFlow(photoId) {
    var photo = findPhoto(photoId);
    var label = photo ? photo.photo_type || 'this' : 'this';
    if (!window.confirm(i18n('confirm_remove_photo').replace(':label', label))) {
      return;
    }
    var result = await deletePhoto(photoId);
    if (result && result.ok && state.viewingPhotoId === Number(photoId)) {
      closeViewer();
    }
  }

  function retakePhotoFlow(photoId) {
    var photo = findPhoto(photoId);
    var label = photo ? photo.photo_type || 'this' : 'this';
    if (
      !window.confirm(
        i18n('confirm_retake_photo').replace(':label', label)
      )
    ) {
      return;
    }

    closeViewer();

    // Keep the saved proof until its replacement uploads successfully. A camera
    // denial, interrupted picker, or weak connection must not destroy evidence.
    state.retakePhotoId = Number(photoId);
    showReviewCameraControls();
    if (photo && photo.photo_type && $('deliveryPhotoType')) {
      $('deliveryPhotoType').value = photo.photo_type;
    }
    updatePhotoWorkflowUi(false);
    var section = $('deliveryCameraFrame');
    if (section && section.scrollIntoView && !usesCompactCapture()) {
      section.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    if (!inlineCameraAvailable()) {
      useNativeCamera();
      openNativeCameraPicker();
    } else {
      startCamera();
    }
  }

  function maybeEnableGpsTracking() {
    if (typeof window.bakeryEnableGpsTracking !== 'function' || !state.driverId) {
      return;
    }
    window.bakeryEnableGpsTracking(state.driverId, state.date);
  }

  function loadPhotoImage(file) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file);
      var image = new Image();
      image.onload = function () {
        URL.revokeObjectURL(url);
        resolve(image);
      };
      image.onerror = function () {
        URL.revokeObjectURL(url);
        reject(new Error(i18n('choose_image')));
      };
      image.src = url;
    });
  }

  function looksLikeImageFile(file) {
    var type = String((file && file.type) || '').toLowerCase();
    if (type.indexOf('image/') === 0) return true;
    // Some iPhone/Android picker versions omit File.type even for a real
    // camera image. The server still performs authoritative MIME validation.
    return /\.(jpe?g|png|webp|gif|heic|heif)$/i.test(String((file && file.name) || ''));
  }

  function canvasToJpeg(canvas, quality) {
    return new Promise(function (resolve, reject) {
      canvas.toBlob(function (blob) {
        if (blob) resolve(blob);
        else reject(new Error(i18n('capture_failed')));
      }, 'image/jpeg', quality);
    });
  }

  async function preparePhotoForUpload(file) {
    var image;
    try {
      image = await loadPhotoImage(file);
    } catch (err) {
      // Some iPhone HEIC versions can upload a valid image that the browser
      // cannot decode into canvas. Let the server's MIME validation decide.
      return { blob: file, filename: file.name || 'delivery-photo' };
    }

    var width = image.naturalWidth || image.width || 0;
    var height = image.naturalHeight || image.height || 0;
    var caps = photoCaps();
    var maxDimension = caps.maxDimension;
    var largest = Math.max(width, height);
    var isSmallJpeg = /^image\/jpe?g$/i.test(file.type || '')
      && file.size <= 200 * 1024
      && largest > 0
      && largest <= maxDimension;
    if (isSmallJpeg) {
      return { blob: file, filename: file.name || 'delivery-photo.jpg' };
    }

    if (!width || !height) {
      return { blob: file, filename: file.name || 'delivery-photo' };
    }
    var scale = largest > maxDimension ? maxDimension / largest : 1;
    var canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width * scale));
    canvas.height = Math.max(1, Math.round(height * scale));
    var context = canvas.getContext('2d', { alpha: false });
    if (!context) {
      return { blob: file, filename: file.name || 'delivery-photo' };
    }
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(image, 0, 0, canvas.width, canvas.height);
    var blob = await canvasToJpeg(canvas, caps.quality);
    var baseName = (file.name || 'delivery-photo').replace(/\.[^.]+$/, '');
    return { blob: blob, filename: baseName + '.jpg' };
  }

  async function uploadBlob(blob, filename, uploadOptions) {
    uploadOptions = uploadOptions || {};
    var isSecond = !!uploadOptions.second;
    if (state.uploading) return;
    if (!blob) {
      setStatus(i18n('take_or_choose_photo'), 'error');
      return;
    }

    state.uploading = true;
    setPhotoControlsBusy(true);
    var uploadModal = $('deliveryPhotoModal');
    if (uploadModal) uploadModal.classList.add('is-photo-uploading');
    setStatus(i18n('uploading_photo'), 'loading');
    var progress = $('deliveryPhotoProgress');
    var fill = $('deliveryPhotoProgressFill');
    if (progress) progress.classList.add('is-active');
    if (fill) fill.style.width = '35%';

    try {
      var photoType = uploadOptions.photoType
        || ($('deliveryPhotoType') && $('deliveryPhotoType').value)
        || 'Before';
      // The upload must not wait on GPS: Delivered waits on this upload. A cached
      // fix is used when one exists, otherwise at most a short wait.
      var outbox = window.BakeryDriverOutbox;
      var canQueuePhoto = !!(outbox && typeof outbox.enqueuePhoto === 'function');
      var coordsAndSession = await Promise.all([
        getCoords({ timeout: 400, maximumAge: 300000 }),
        refreshRouteSession().catch(function (pingErr) {
          // No answer from the office is not a sign-out: the photo can wait in the outbox.
          if (pingErr && pingErr.isNetworkError && canQueuePhoto) return { ok: false, network: true };
          throw pingErr;
        })
      ]);
      var photoCoords = coordsAndSession[0] || {};
      var photoPingDown = !!(coordsAndSession[1] && coordsAndSession[1].network);
      var requestId = outbox && typeof outbox.newId === 'function' ? outbox.newId('photo') : '';
      var payload = {
        driver_id: String(state.driverId),
        customer_id: String(state.customerId),
        daily_order_id: String(state.dailyOrderId),
        date: state.date,
        photo_type: photoType,
        notes: ($('deliveryPhotoNotes') && $('deliveryPhotoNotes').value) || '',
        latitude: photoCoords.latitude || '',
        longitude: photoCoords.longitude || '',
        captured_at: new Date().toISOString(),
        capture_source: 'browser'
      };

      if (fill) fill.style.width = '70%';

      var data = null;
      var offline = (typeof navigator !== 'undefined' && navigator.onLine === false) || photoPingDown;
      if (offline && outbox && typeof outbox.enqueuePhoto === 'function') {
        await outbox.enqueuePhoto({
          id: requestId,
          dailyOrderId: state.dailyOrderId,
          payload: payload,
          photoBlob: blob,
          filename: filename || 'capture.jpg'
        });
        data = { success: true, queued: true, client_request_id: requestId };
      } else {
        var formData = new FormData();
        formData.append('action', 'upload');
        formData.append('photo', blob, filename || 'capture.jpg');
        Object.keys(payload).forEach(function (key) {
          formData.append(key, payload[key]);
        });
        if (requestId) formData.append('client_request_id', requestId);
        try {
          data = await fetchWithTimeout('upload_driver_photo.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
          }, PHOTO_FETCH_TIMEOUT_MS, function (response) {
            return readJsonResponse(response, i18n('photo_upload_failed'));
          });
        } catch (networkErr) {
          if (outbox && typeof outbox.enqueuePhoto === 'function') {
            await outbox.enqueuePhoto({
              id: requestId,
              dailyOrderId: state.dailyOrderId,
              payload: payload,
              photoBlob: blob,
              filename: filename || 'capture.jpg'
            });
            data = { success: true, queued: true, client_request_id: requestId };
          } else {
            throw networkErr;
          }
        }
      }
      if (fill) fill.style.width = '100%';

      if (!data || !data.success) {
        throw new Error((data && data.error) || i18n('upload_failed'));
      }

      var replacedPhotoId = state.retakePhotoId;
      state.retakePhotoId = null;
      if (replacedPhotoId && !data.queued) {
        try {
          await deletePhoto(replacedPhotoId, { silent: true });
        } catch (deleteErr) {
          // The new proof is safely stored. Leaving the older proof is safer
          // than treating a cleanup failure as a failed upload.
        }
      }
      maybeEnableGpsTracking();

      if ($('deliveryPhotoNotes')) $('deliveryPhotoNotes').value = '';
      stopCamera();
      if (!data.queued) {
        await loadPhotos();
      }
      state.proofAccepted = true;
      state.explicitProofSkip = false;
      state.proofSkipReason = '';
      if (isSecond) {
        state.secondPhoto = false;
        setSecondState(data.queued ? 'queued' : 'saved');
        setStatus(data.queued ? i18n('outbox_queued') : i18n('second_photo_added'), 'success');
        if (state.currentStep !== 'leave') goToStep('leave');
        else syncWizardActions();
        return;
      }
      if (state.proofState === 'uploading') {
        setProofState(data.queued ? 'queued' : 'saved');
      }
      if (state.photoMode === 'review') {
        state.photoReturnStep = null;
        setStatus(
          data.queued
            ? i18n('outbox_queued')
            : (photoType === 'Before' ? i18n('arrival_saved') : (photoType === 'After' ? i18n('second_photo_added') : i18n('departure_saved'))),
          'success'
        );
        goToStep('invoice');
      } else {
        // The arrival photo is the proof. The totals step is next, or already showing.
        state.awaitingProof = false;
        state.photoReturnStep = null;
        setStatus(data.queued ? i18n('outbox_queued') : (photoType === 'Before' ? i18n('arrival_saved') : i18n('departure_saved')), 'success');
        if (state.currentStep === 'photo' || state.currentStep === 'arrive') goToStep('delivery');
        else syncWizardActions();
      }
    } catch (err) {
      if (isSecond) {
        // Photo 2 is optional: a failed upload never blocks the stop or touches photo 1.
        state.secondPhoto = false;
        state.retakePhotoId = null;
        var keptAfter = savedAfterPhoto();
        setSecondState(keptAfter ? 'saved' : '', keptAfter ? thumbUrl(keptAfter) : '');
        if (state.currentStep !== 'leave') goToStep('leave');
        else syncWizardActions();
        setStatus(errorText(err, i18n('upload_failed')), 'error');
        return;
      }
      if (state.proofState === 'uploading') {
        setProofState('');
        state.proofAccepted = false;
        syncWizardActions();
        setStatus(errorText(err, i18n('upload_failed')), 'error');
        return;
      }
      retakeCapture({
        message: errorText(err, i18n('upload_failed')),
        kind: 'error'
      });
    } finally {
      state.uploading = false;
      state.preparing = false;
      setPhotoControlsBusy(false);
      syncWizardActions();
      if (uploadModal) uploadModal.classList.remove('is-photo-uploading');
      if (progress) {
        setTimeout(function () {
          progress.classList.remove('is-active');
          if (fill) fill.style.width = '0%';
        }, 400);
      }
    }
  }

  function emptyOrderPricedTotal() {
    var panel = $('deliveryProductCounts');
    if (!panel) return 0;
    var total = 0;
    panel.querySelectorAll('input[data-line-id]').forEach(function (input) {
      var raw = String(input.value || '').trim();
      var count = raw === '' ? 0 : parseInt(raw, 10);
      if (!Number.isInteger(count) || count <= 0) return;
      var id = String(input.getAttribute('data-line-id'));
      var item = (state.invoiceItems || []).find(function (row) { return String(row.id) === id; });
      if (!item || Number(item.is_no_charge) === 1) return;
      var price = Number(item.unit_price) || 0;
      if (price > 0) total += count * price;
    });
    return total;
  }

  function syncEmptyOrderPiecesFromLines() {
    var panel = $('deliveryProductCounts');
    var piecesInput = $('deliveryPiecesInput');
    if (!panel || !piecesInput) return 0;
    var sum = 0;
    panel.querySelectorAll('input[data-line-id]').forEach(function (input) {
      var raw = String(input.value || '').trim();
      var count = raw === '' ? 0 : parseInt(raw, 10);
      if (Number.isInteger(count) && count > 0) sum += count;
    });
    piecesInput.value = String(sum);
    return sum;
  }

  function getEffectivePricePerPiece() {
    if (state.pricingMissing) {
      var override = state.pricePerPieceOverride;
      if (Number.isFinite(override) && override > 0) {
        return override;
      }
      return 0;
    }
    if (state.orderEmpty) {
      var priced = emptyOrderPricedTotal();
      var pieces = Math.max(0, parseInt($('deliveryPiecesInput') && $('deliveryPiecesInput').value, 10) || 0);
      var credits = Math.max(0, parseInt($('deliveryCreditsInput') && $('deliveryCreditsInput').value, 10) || 0);
      var billable = Math.max(0, pieces - credits);
      if (billable > 0 && priced > 0) return priced / billable;
      return 0;
    }
    // The server's piece price is the average of this order's own pan dulce
    // lines. The saved total also carries credits, specials, barras and
    // bolillos, so it is not divided by the pieces.
    if (state.averagePrice > 0) return state.averagePrice;
    return state.orderedPieces > 0 ? state.orderTotal / state.orderedPieces : 0;
  }

  function readPricePerPieceInput() {
    var confirmInput = $('deliveryPricePerPieceInput');
    var invoiceInput = $('deliveryInvoicePriceInput');
    var source = (invoiceInput && !invoiceInput.hidden) ? invoiceInput : confirmInput;
    if (!source) return null;
    var value = parseFloat(source.value);
    return Number.isFinite(value) && value > 0 ? value : null;
  }

  function syncPricePerPieceInputs(value) {
    var formatted = value != null && Number.isFinite(value) && value > 0 ? value.toFixed(2) : '';
    var confirmInput = $('deliveryPricePerPieceInput');
    var invoiceInput = $('deliveryInvoicePriceInput');
    if (confirmInput && confirmInput.value !== formatted) confirmInput.value = formatted;
    if (invoiceInput && invoiceInput.value !== formatted) invoiceInput.value = formatted;
    state.pricePerPieceOverride = formatted ? parseFloat(formatted) : null;
  }

  function setInvoiceText(id, text) {
    var el = $(id);
    if (el) el.textContent = text;
  }

  function canEditPricing() {
    return state.pricingMissing && !(state.photoMode === 'review' && state.isSaved);
  }

  function updatePricingUi() {
    var pricingRow = $('deliveryPricingRow');
    var confirmInput = $('deliveryPricePerPieceInput');
    var invoicePrice = $('deliveryInvoicePrice');
    var invoiceInput = $('deliveryInvoicePriceInput');
    var editable = canEditPricing();
    if (pricingRow) pricingRow.hidden = !editable;
    if (confirmInput) confirmInput.disabled = state.submitting || (state.photoMode === 'review' && state.isSaved && state.invoiceReady);
    if (invoicePrice) invoicePrice.hidden = editable;
    if (invoiceInput) invoiceInput.hidden = !editable;
  }

  function setSubmitting(isSubmitting) {
    state.submitting = isSubmitting;
    var primaryBtn = $('deliveryWizardPrimaryBtn');
    var confirmBtn = $('deliveryInvoiceConfirmBtn');
    var backBtn = $('deliveryInvoiceBackBtn');
    var wizardBackBtn = $('deliveryWizardBackBtn');
    var skipBtn = $('deliveryWizardSkipBtn');
    var closeBtn = $('deliveryPhotoModalClose');
    if (primaryBtn) {
      primaryBtn.disabled = isSubmitting || (state.currentStep === 'delivery' && deliveryQtyBlocksFinish());
      primaryBtn.setAttribute('aria-busy', isSubmitting ? 'true' : 'false');
      if (isSubmitting) {
        primaryBtn.textContent = i18n('saving');
      } else {
        syncWizardActions();
      }
    }
    var reviewBtn = $('deliveryWizardReviewBtn');
    if (reviewBtn) reviewBtn.disabled = isSubmitting;
    if (confirmBtn) {
      confirmBtn.disabled = isSubmitting;
      confirmBtn.setAttribute('aria-busy', isSubmitting ? 'true' : 'false');
      confirmBtn.textContent = isSubmitting ? i18n('saving') : i18n('confirm_save');
    }
    if (backBtn) backBtn.disabled = isSubmitting;
    if (wizardBackBtn) wizardBackBtn.disabled = isSubmitting;
    if (skipBtn) skipBtn.disabled = isSubmitting;
    if (closeBtn) closeBtn.disabled = isSubmitting;
    document.querySelectorAll('.delivery-wizard-step').forEach(function (btn) {
      btn.disabled = isSubmitting;
    });
    syncCountLock();
    var priceInput = $('deliveryPricePerPieceInput');
    var invoicePriceInput = $('deliveryInvoicePriceInput');
    if (priceInput) priceInput.disabled = isSubmitting || (state.photoMode === 'review' && state.isSaved && state.invoiceReady);
    if (invoicePriceInput) invoicePriceInput.disabled = isSubmitting || (state.photoMode === 'review' && state.isSaved && state.invoiceReady);
    updatePricingUi();
  }

  function deliveryTotalIsWellOver(delivered, ordered) {
    if (delivered < 0) delivered = 0;
    if (ordered <= 0) return delivered > 0;
    return delivered > ordered && (delivered - ordered) * 2 >= ordered;
  }

  function countRowsMissing(listId) {
    var list = $(listId);
    return !!list && list.children.length === 0;
  }

  function pieceRows() {
    return (state.invoiceItems || []).filter(function (item) { return Number(item.id) > 0; });
  }

  // The order's mix scaled to a total: floor(ordered * total / ordered total)
  // each, the rest to the largest remainders, ties to the lower line id.
  // complete_delivery.php bakery_delivery_spread_quantities books the same.
  function estimateProductCounts(items, total) {
    var counts = {};
    var orderedTotal = 0;
    items.forEach(function (item) { orderedTotal += Math.max(0, Number(item.quantity) || 0); });
    total = Math.max(0, Number(total) || 0);
    if (orderedTotal <= 0 || total === orderedTotal) {
      items.forEach(function (item) { counts[Number(item.id)] = Math.max(0, Number(item.quantity) || 0); });
      return counts;
    }
    var allocated = 0;
    var remainders = [];
    items.forEach(function (item) {
      var id = Number(item.id);
      var ordered = Math.max(0, Number(item.quantity) || 0);
      if (ordered <= 0) {
        counts[id] = 0;
        return;
      }
      var scaled = ordered * total;
      var whole = Math.floor(scaled / orderedTotal);
      counts[id] = whole;
      allocated += whole;
      remainders.push({ id: id, rem: scaled % orderedTotal });
    });
    remainders.sort(function (a, b) { return (b.rem - a.rem) || (a.id - b.id); });
    for (var i = 0; i < total - allocated && i < remainders.length; i++) {
      counts[remainders[i].id] += 1;
    }
    return counts;
  }

  function splitEstimateTotal() {
    var parsed = bakeryParseDeliveryCount($('deliveryPiecesInput') && $('deliveryPiecesInput').value);
    return parsed.state === 'ok' ? parsed.value : state.orderedPieces;
  }

  // What each product gets for this total: the driver's typed counts, or the estimate.
  function currentSplitCounts(total) {
    var items = pieceRows();
    if (!state.splitTyped || state.orderEmpty) return estimateProductCounts(items, total);
    var counts = {};
    document.querySelectorAll('#deliveryProductCountList input[data-line-id]').forEach(function (input) {
      var parsed = bakeryParseDeliveryCount(input.value);
      counts[Number(input.getAttribute('data-line-id'))] = parsed.state === 'ok' ? parsed.value : 0;
    });
    return counts;
  }

  function renderProductCounts(typedCounts) {
    var list = $('deliveryProductCountList');
    if (!list) return;
    var items = pieceRows();
    var estimate = state.orderEmpty ? null : estimateProductCounts(items, splitEstimateTotal());
    var html = '';
    items.forEach(function (item) {
      var id = Number(item.id) || 0;
      var ordered = Number(item.quantity) || 0;
      var name = item.product_name || i18n('product');
      var value = '';
      if (!state.orderEmpty) {
        value = typedCounts && typedCounts[id] != null ? typedCounts[id] : estimate[id];
      }
      var estimated = !state.orderEmpty && !state.splitTyped;
      html += '<label class="delivery-product-count' + (estimated ? ' is-estimate' : '') + '">'
        + '<span><strong>' + escapeHtml(name) + '</strong>'
        + '<small>' + escapeHtml(i18n('product_count_ordered').replace(':count', String(ordered))) + '</small></span>'
        + '<input type="number" min="0" step="1" inputmode="numeric" pattern="[0-9]*" data-line-id="' + id + '"'
        + (value !== '' && value != null ? ' value="' + escapeHtml(String(value)) + '"' : '')
        + ' aria-label="' + escapeHtml(i18n('product_count_label').replace(':product', name)) + '">'
        + '</label>';
    });
    list.innerHTML = html;
    syncSplitUi();
  }

  // A new total re-estimates every product, unless the driver typed their own counts.
  function refreshSplitEstimate() {
    if (state.orderEmpty || state.splitTyped) {
      syncSplitUi();
      return;
    }
    var estimate = estimateProductCounts(pieceRows(), splitEstimateTotal());
    document.querySelectorAll('#deliveryProductCountList input[data-line-id]').forEach(function (input) {
      var id = Number(input.getAttribute('data-line-id'));
      input.value = String(estimate[id] != null ? estimate[id] : 0);
      var row = input.closest ? input.closest('.delivery-product-count') : null;
      if (row) row.classList.add('is-estimate');
    });
    syncSplitUi();
  }

  function syncSplitUi() {
    var toggle = $('deliveryProductCountsToggle');
    var panel = $('deliveryProductCounts');
    var prompt = $('deliveryProductCountsPrompt');
    var reset = $('deliveryProductCountsReset');
    if (state.orderEmpty) {
      if (toggle) toggle.hidden = true;
      if (reset) reset.hidden = true;
      return;
    }
    var canSplit = state.summaryReady === true && pieceRows().length > 1;
    var open = canSplit && state.splitOpen === true;
    if (toggle) {
      toggle.hidden = !canSplit;
      toggle.textContent = i18n(state.splitTyped ? 'split_toggle_typed' : 'split_toggle_estimate');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      toggle.classList.toggle('is-open', open);
    }
    if (panel) panel.hidden = !open;
    if (prompt) prompt.textContent = i18n(state.splitTyped ? 'split_typed_hint' : 'split_estimate_hint');
    if (reset) reset.hidden = !state.splitTyped;
  }

  // Pan dulce for these counts, as the confirm books it: each product's count
  // at its own line price, less door credits at the order's priced average.
  function piecesPanTotal(pieces, credits, perPiece) {
    var items = pieceRows();
    var billable = Math.max(0, pieces - credits);
    if (state.pricingMissing || state.orderEmpty || !items.length) return billable * perPiece;
    var counts = currentSplitCounts(pieces);
    var sum = 0;
    var pricedQty = 0;
    var pricedDollars = 0;
    items.forEach(function (item) {
      var price = Number(item.is_no_charge) === 1 ? 0 : (Number(item.unit_price) || 0);
      sum += Math.round((counts[Number(item.id)] || 0) * price * 100) / 100;
      var ordered = Number(item.quantity) || 0;
      if (ordered > 0 && price > 0) {
        pricedQty += ordered;
        pricedDollars += ordered * price;
      }
    });
    var creditPrice = pricedQty > 0 ? Math.round((pricedDollars / pricedQty) * 10000) / 10000 : perPiece;
    return Math.round((sum - Math.round(credits * creditPrice * 100) / 100) * 100) / 100;
  }

  // Barras and bolillos. Asked at a store that takes them; one tap adds one anywhere else.
  // Each row is a − / + stepper that starts at the ordered count, else 0. It is
  // never blank, so a store with a bolillo price but no bolillos today needs no
  // typing: Save books 0 and adds no line.
  function separateShownItems() {
    return (state.separateItems || []).filter(function (item) {
      return item.ask === true || state.separateAdded[String(item.product_id)] === true;
    });
  }

  function separateRowValue(item) {
    if ((state.isSaved || state.editingAmounts) && item.delivered_quantity != null) return String(item.delivered_quantity);
    if (Number(item.quantity) > 0) return String(Number(item.quantity));
    return '0';
  }

  function separateItemById(id) {
    return (state.separateItems || []).find(function (row) { return String(row.product_id) === String(id); }) || null;
  }

  function separateInput(id) {
    return document.querySelector('#deliverySeparateCountList input[data-separate-id="' + String(id) + '"]');
  }

  function renderSeparateCounts() {
    var panel = $('deliverySeparateCounts');
    var list = $('deliverySeparateCountList');
    var add = $('deliverySeparateAdd');
    if (!panel || !list) return;
    var typed = {};
    list.querySelectorAll('input[data-separate-id]').forEach(function (input) {
      typed[input.getAttribute('data-separate-id')] = input.value;
    });
    var shown = separateShownItems();
    var html = '';
    shown.forEach(function (item) {
      var id = String(item.product_id);
      var name = item.product_name || i18n('product');
      var price = Number(item.is_no_charge) === 1 ? 0 : (Number(item.unit_price) || 0);
      var ordered = Number(item.quantity) || 0;
      var value = Object.prototype.hasOwnProperty.call(typed, id) ? typed[id] : separateRowValue(item);
      var note = i18n('separate_each').replace(':price', '$' + price.toFixed(2));
      if (ordered > 0) note += ' · ' + i18n('product_count_ordered').replace(':count', String(ordered));
      var inputId = 'deliverySeparateInput' + id.replace(/[^0-9A-Za-z_-]/g, '');
      html += '<div class="delivery-separate-count">'
        + '<label for="' + escapeHtml(inputId) + '"><strong>' + escapeHtml(name) + '</strong>'
        + '<small>' + escapeHtml(note) + '</small></label>'
        + '<div class="quantity-stepper quantity-stepper--large">'
        + '<button type="button" class="quantity-stepper-btn" data-quantity-target="' + escapeHtml(inputId) + '"'
        + ' data-separate-step="-1" data-separate-target="' + escapeHtml(id) + '"'
        + ' aria-label="' + escapeHtml(i18n('separate_less').replace(':product', name)) + '">−</button>'
        + '<input type="number" id="' + escapeHtml(inputId) + '" min="0" step="1" inputmode="numeric" pattern="[0-9]*" data-separate-id="' + escapeHtml(id) + '"'
        + ' value="' + escapeHtml(String(value === '' ? '0' : value)) + '"'
        + ' aria-label="' + escapeHtml(i18n('separate_question').replace(':product', name)) + '">'
        + '<button type="button" class="quantity-stepper-btn" data-quantity-target="' + escapeHtml(inputId) + '"'
        + ' data-separate-step="1" data-separate-target="' + escapeHtml(id) + '"'
        + ' aria-label="' + escapeHtml(i18n('separate_more').replace(':product', name)) + '">+</button>'
        + '</div></div>';
    });
    list.innerHTML = html;
    var offer = (state.separateItems || []).filter(function (item) { return shown.indexOf(item) === -1; });
    if (add) {
      add.innerHTML = offer.map(function (item) {
        var price = Number(item.unit_price) || 0;
        return '<button type="button" class="delivery-separate-chip" data-separate-add="' + escapeHtml(String(item.product_id)) + '">'
          + escapeHtml(i18n('separate_add').replace(':product', item.product_name || i18n('product')))
          + ' <small>$' + price.toFixed(2) + '</small></button>';
      }).join('');
    }
    var locked = state.photoMode === 'review' && state.isSaved && !state.editingAmounts;
    panel.hidden = !(state.separateItems || []).length || (locked && !shown.length);
    if (add) add.hidden = locked || !offer.length;
    // New rows take the same lock as the other counts.
    syncCountLock();
  }

  // − / + on a barras or bolillos row, and "+ Bolillo" at a store that does
  // not usually take them (adds the row at 1).
  function stepSeparateCount(id, step) {
    var input = separateInput(id);
    if (!input || input.disabled || input.readOnly) return;
    var current = bakeryParseDeliveryCount(input.value);
    var base = current.state === 'ok' ? current.value : 0;
    input.value = String(Math.max(0, base + step));
    onSeparateCountChange();
  }

  function onSeparateCountChange() {
    updateDeliveryPreview();
    if (state.invoiceReady) populateInvoicePreview();
  }

  // "Barras: 12 · Bolillo: 5" for the line at the top of the sheet.
  function separateTotalsSuffix() {
    var parts = [];
    document.querySelectorAll('#deliverySeparateCountList input[data-separate-id]').forEach(function (input) {
      var parsed = bakeryParseDeliveryCount(input.value);
      if (parsed.state !== 'ok' || parsed.value <= 0) return;
      var item = separateItemById(input.getAttribute('data-separate-id'));
      parts.push(String(parsed.value) + ' ' + ((item && item.product_name) || i18n('product')));
    });
    return parts.length ? ' · ' + parts.join(' · ') : '';
  }

  function separateChargeTotal() {
    var sum = 0;
    document.querySelectorAll('#deliverySeparateCountList input[data-separate-id]').forEach(function (input) {
      var parsed = bakeryParseDeliveryCount(input.value);
      if (parsed.state !== 'ok') return;
      var id = String(input.getAttribute('data-separate-id'));
      var item = (state.separateItems || []).find(function (row) { return String(row.product_id) === id; });
      if (!item || Number(item.is_no_charge) === 1) return;
      sum += Math.round(parsed.value * (Number(item.unit_price) || 0) * 100) / 100;
    });
    return Math.round(sum * 100) / 100;
  }

  function separateChargeCount() {
    var count = 0;
    document.querySelectorAll('#deliverySeparateCountList input[data-separate-id]').forEach(function (input) {
      var parsed = bakeryParseDeliveryCount(input.value);
      if (parsed.state === 'ok') count += parsed.value;
    });
    return count;
  }

  // Every barras or bolillos row shown is sent. A box the driver emptied counts
  // as 0, the same as the stepper shows when it starts; only a non-number stops Save.
  function readSeparateCounts() {
    var body = '';
    var missing = null;
    document.querySelectorAll('#deliverySeparateCountList input[data-separate-id]').forEach(function (input) {
      var parsed = bakeryParseDeliveryCount(input.value);
      if (parsed.state === 'empty') {
        input.value = '0';
        parsed = { state: 'ok', value: 0 };
      }
      if (parsed.state !== 'ok') {
        if (!missing) missing = input;
        return;
      }
      body += '&separate_delivered[' + encodeURIComponent(input.getAttribute('data-separate-id')) + ']='
        + encodeURIComponent(String(parsed.value));
    });
    if (missing) {
      var id = String(missing.getAttribute('data-separate-id'));
      var item = (state.separateItems || []).find(function (row) { return String(row.product_id) === id; });
      return { ok: false, input: missing, name: item ? item.product_name : '' };
    }
    return { ok: true, body: body };
  }

  function specialLineQuantity(item) {
    var id = String(item.id || '');
    var input = document.querySelector('#deliverySpecialCountList input[data-special-id="' + id + '"]');
    if (input) {
      var raw = String(input.value || '').trim();
      if (raw !== '') {
        var typed = parseInt(raw, 10);
        if (Number.isInteger(typed) && typed >= 0) return typed;
      }
    }
    if (item.delivered_quantity != null && item.delivered_quantity !== '') {
      return Math.max(0, parseInt(item.delivered_quantity, 10) || 0);
    }
    return Math.max(0, Number(item.quantity) || 0);
  }

  function specialChargeTotal() {
    var sum = 0;
    (state.specialItems || []).forEach(function (item) {
      if (Number(item.is_no_charge) === 1) return;
      sum += specialLineQuantity(item) * (Number(item.unit_price) || 0);
    });
    return Math.round(sum * 100) / 100;
  }

  function displayDeliveryTotal(panTotal) {
    if (state.photoMode === 'review' && state.isSaved) return panTotal;
    return Math.round((panTotal + specialChargeTotal() + separateChargeTotal()) * 100) / 100;
  }

  function renderSpecialCounts() {
    var panel = $('deliverySpecialCounts');
    var list = $('deliverySpecialCountList');
    var label = $('deliverySpecialCountsLabel');
    if (!panel || !list) return;
    var items = state.specialItems || [];
    if (!items.length) {
      panel.hidden = true;
      list.innerHTML = '';
      return;
    }
    panel.hidden = false;
    if (label) label.textContent = i18n('special_order_heading', 'Special order');
    var html = '';
    items.forEach(function (item) {
      var id = Number(item.id) || 0;
      if (id <= 0) return;
      var ordered = Number(item.quantity) || 0;
      var name = item.description || item.product_name || i18n('product');
      var current = specialLineQuantity(item);
      var price = Number(item.is_no_charge) === 1 ? 0 : Number(item.unit_price) || 0;
      html += '<label class="delivery-product-count delivery-special-count">'
        + '<span><strong>' + escapeHtml(name) + '</strong>'
        + '<small>' + escapeHtml(i18n('special_order_ordered', 'Ordered :count').replace(':count', String(ordered)))
        + ' · $' + price.toFixed(2) + '</small></span>'
        + '<input type="number" min="0" step="1" inputmode="numeric" pattern="[0-9]*" data-special-id="' + id
        + '" value="' + current + '" aria-label="'
        + escapeHtml(i18n('special_order_qty', 'Special order quantity for :product').replace(':product', name)) + '">'
        + '</label>';
    });
    list.innerHTML = html;
  }

  function readSpecialCounts() {
    var inputs = document.querySelectorAll('#deliverySpecialCountList input[data-special-id]');
    if (!inputs.length) return { ok: true, body: '' };
    var body = '';
    var bad = false;
    inputs.forEach(function (input) {
      var raw = String(input.value || '').trim();
      var count = raw === '' ? 0 : parseInt(raw, 10);
      if (!Number.isInteger(count) || count < 0) bad = true;
      body += '&special_delivered[' + encodeURIComponent(input.getAttribute('data-special-id')) + ']='
        + encodeURIComponent(String(Number.isInteger(count) && count >= 0 ? count : 0));
    });
    return bad ? { ok: false, body: '' } : { ok: true, body: body };
  }

  function readProductCounts(pieces) {
    var panel = $('deliveryProductCounts');
    if (!panel) return { ok: true, body: '' };
    // An estimate is not sent: the server books the same split and marks it estimated.
    if (!state.orderEmpty && !state.splitTyped) return { ok: true, body: '' };
    var inputs = panel.querySelectorAll('input[data-line-id]');
    if (!inputs.length) return { ok: true, body: '' };
    var any = false;
    var sum = 0;
    var parts = [];
    var bad = false;
    inputs.forEach(function (input) {
      var raw = String(input.value || '').trim();
      if (raw !== '') any = true;
      var count = raw === '' ? null : parseInt(raw, 10);
      if (raw !== '' && (!Number.isInteger(count) || count < 0)) bad = true;
      if (count != null) sum += count;
      parts.push({ id: input.getAttribute('data-line-id'), count: count, filled: raw !== '' });
    });
    if (state.orderEmpty) {
      if (bad) return { ok: false, body: '' };
      var emptySum = 0;
      var emptyBody = '';
      parts.forEach(function (part) {
        var count = part.filled ? part.count : 0;
        if (!Number.isInteger(count) || count < 0) count = 0;
        emptySum += count;
        emptyBody += '&line_delivered[' + encodeURIComponent(part.id) + ']=' + encodeURIComponent(String(count));
      });
      if (emptySum !== pieces) return { ok: false, body: '' };
      return { ok: true, body: emptyBody };
    }
    if (!any) return { ok: true, body: '' };
    // The driver's own counts. A row left blank is 0, and the total is their sum.
    if (bad || sum !== pieces) {
      return { ok: false, body: '' };
    }
    var body = '';
    parts.forEach(function (part) {
      body += '&line_delivered[' + encodeURIComponent(part.id) + ']=' + encodeURIComponent(String(part.filled ? part.count : 0));
    });
    return { ok: true, body: body };
  }

  // The empty-order notice and its buttons follow the order, not the count.
  // A stop that has just opened, or one whose order could not load, has a
  // blank count, and must not keep the last stop's "this order is empty".
  function syncEmptyOrderUi() {
    var orderEmpty = state.orderEmpty === true;
    var hasCountRows = (state.invoiceItems || []).some(function (item) { return Number(item.id) > 0; });
    var piecesInput = $('deliveryPiecesInput');
    if (piecesInput) piecesInput.readOnly = orderEmpty;
    var route = window.DriverRoute;
    var canAddProducts = !!(orderEmpty && route && typeof route.canEditStopQuantities === 'function'
      && route.canEditStopQuantities(state.dailyOrderId));
    var emptyNotice = $('deliveryEmptyOrderNotice');
    if (emptyNotice) {
      emptyNotice.hidden = !orderEmpty;
      // Say what to do, not only that the order is empty: type each product
      // when the order lists them, add products when this driver can, and
      // only otherwise tell the office.
      var emptyKey = hasCountRows ? 'empty_order_type_each'
        : (canAddProducts ? 'qty_empty_order' : 'empty_order_call_office');
      emptyNotice.textContent = orderEmpty ? i18n(emptyKey, i18n('empty_order_call_office')) : '';
    }
    var flagBtn = $('deliveryFlagEmptyBtn');
    if (flagBtn) flagBtn.hidden = !orderEmpty;
    var addBtn = $('deliveryEmptyAddBtn');
    if (addBtn) {
      addBtn.hidden = !canAddProducts;
      // With product rows to type into, adding another product is the side door.
      addBtn.classList.toggle('btn-primary', !hasCountRows);
      addBtn.classList.toggle('btn-outline', hasCountRows);
    }
    var emptyActions = $('deliveryEmptyActions');
    if (emptyActions) emptyActions.hidden = !orderEmpty;
    var piecesLabel = $('deliveryPiecesLabel');
    if (piecesLabel) piecesLabel.classList.toggle('is-derived', orderEmpty);
    var derivedHint = $('deliveryPiecesDerivedHint');
    if (derivedHint) derivedHint.hidden = !(orderEmpty && hasCountRows);
    syncCountLock();
    return { orderEmpty: orderEmpty, hasCountRows: hasCountRows };
  }

  function updateVarianceUi() {
    var alertEl = $('deliveryVarianceAlert');
    var textEl = $('deliveryVarianceText');
    var orderedRef = $('deliveryOrderedRef');
    var piecesInput = $('deliveryPiecesInput');
    var creditsInput = $('deliveryCreditsInput');
    if (!alertEl || !piecesInput) return;

    var emptyUi = syncEmptyOrderUi();
    var orderEmpty = emptyUi.orderEmpty;
    var countsPanel = $('deliveryProductCounts');
    var wellOverEl = $('deliveryWellOverWarning');
    var piecesParsed = bakeryParseDeliveryCount(piecesInput.value);
    var creditsParsed = bakeryParseDeliveryCount(creditsInput && creditsInput.value);
    if (piecesParsed.state !== 'ok' || creditsParsed.state !== 'ok') {
      if (orderEmpty) {
        if (countsPanel) countsPanel.hidden = !emptyUi.hasCountRows;
      } else {
        syncSplitUi();
      }
      if (orderedRef) orderedRef.textContent = '';
      if (wellOverEl) {
        wellOverEl.hidden = true;
        wellOverEl.textContent = '';
      }
      alertEl.hidden = true;
      if (textEl) textEl.textContent = '';
      return;
    }
    var pieces = piecesParsed.value;
    var credits = creditsParsed.value;
    var ordered = state.orderedPieces;
    var diff = pieces - ordered;
    // Until the order has loaded, "ordered" is not known. Comparing against 0
    // warned the driver that a normal count was well over the order.
    var orderKnown = state.summaryReady === true;

    if (orderedRef) {
      var creditText = bakeryCreditsBackSuffix(credits, i18n('credits_suffix_one'), i18n('credits_suffix'));
      orderedRef.textContent = ordered > 0
        ? i18n('ordered_recording').replace(':ordered', ordered).replace(':pieces', pieces).replace(':credits', creditText)
        : '';
    }

    var countsPrompt = $('deliveryProductCountsPrompt');
    // A total above or below the order is split by the order's mix (an
    // estimate), so it no longer needs a count per product to be billed.
    if (orderEmpty) {
      if (countsPanel) countsPanel.hidden = !emptyUi.hasCountRows;
      var adjust = $('deliveryAdjustDetails');
      if (adjust) adjust.open = true;
      if (countsPrompt) countsPrompt.textContent = i18n('empty_order_enter_qty');
    } else {
      syncSplitUi();
    }
    var wellOver = orderKnown && !orderEmpty && deliveryTotalIsWellOver(pieces, ordered);
    if (wellOverEl) {
      wellOverEl.hidden = !wellOver;
      wellOverEl.textContent = wellOver
        ? i18n('well_over_ordered').replace(':delivered', String(pieces)).replace(':ordered', String(ordered))
        : '';
    }

    if (ordered > 0 && diff !== 0) {
      alertEl.hidden = false;
      if (textEl) {
        textEl.textContent = diff > 0
          ? i18n('delivering_more').replace(':count', diff).replace(':plural', diff === 1 ? '' : 's')
          : i18n('delivering_fewer').replace(':count', Math.abs(diff)).replace(':plural', Math.abs(diff) === 1 ? '' : 's');
      }
    } else {
      alertEl.hidden = true;
      if (textEl) textEl.textContent = '';
      var ack = $('deliveryVarianceAck');
      if (ack) ack.checked = false;
    }
  }

  function codCashBlocked() {
    return state.squarePrepaid === true && !state.codOverrideReason;
  }

  function updatePaymentCollectionUi() {
    var isCod = state.paymentCollection === 'cod';
    var blocked = isCod && codCashBlocked();
    var managerOverride = blocked && state.canCodOverride === true;
    var codRow = $('deliveryCodRow');
    var cashInput = $('deliveryCashCollectedInput');
    var hint = $('deliveryConfirmationHint');
    var cashRow = $('deliveryInvoiceCashRow');
    var prepaid = $('deliveryPrepaidNote');
    var overrideLabel = $('deliveryCodOverrideLabel');
    if (codRow) codRow.hidden = !isCod || (blocked && !managerOverride);
    if (cashRow) cashRow.hidden = !isCod || (blocked && !managerOverride);
    if (prepaid) {
      prepaid.hidden = !blocked;
      prepaid.textContent = i18n('prepaid_square', 'This stop is already prepaid in Square. Do not collect COD cash.');
    }
    if (overrideLabel) overrideLabel.hidden = !managerOverride;
    if (cashInput) cashInput.disabled = blocked && !managerOverride;
    if (hint) {
      hint.textContent = blocked
        ? i18n('prepaid_square', 'This stop is already prepaid in Square. Do not collect COD cash.')
        : (isCod ? i18n('enter_cod_details') : i18n('enter_delivery_details'));
    }
    if (isCod && !blocked && cashInput && !cashInput.dataset.userEdited) {
      syncCashCollectedToTotal();
    }
  }

  function syncCashCollectedToTotal() {
    var cashInput = $('deliveryCashCollectedInput');
    if (!cashInput || state.paymentCollection !== 'cod' || codCashBlocked()) return;
    var pieces = Math.max(0, parseInt($('deliveryPiecesInput') && $('deliveryPiecesInput').value, 10) || 0);
    var credits = Math.max(0, parseInt($('deliveryCreditsInput') && $('deliveryCreditsInput').value, 10) || 0);
    var billable = Math.max(0, pieces - credits);
    var perPiece = getEffectivePricePerPiece();
    var panTotal = state.photoMode === 'review' && state.isSaved ? state.savedTotal : billable * perPiece;
    var total = displayDeliveryTotal(panTotal);
    if (!cashInput.dataset.userEdited) {
      cashInput.value = total.toFixed(2);
    }
  }

  function creditAllocationPreview(credits) {
    var items = (state.invoiceItems || []).slice().sort(function (a, b) {
      return (Number(a.id) || 0) - (Number(b.id) || 0);
    });
    var mixed = items.length > 1;
    var remaining = Math.max(0, credits);
    var parts = [];
    items.forEach(function (item) {
      var delivered = item.delivered_quantity != null && item.delivered_quantity !== ''
        ? Math.max(0, parseInt(item.delivered_quantity, 10) || 0)
        : Math.max(0, parseInt(item.quantity, 10) || 0);
      var take = Math.min(remaining, delivered);
      if (take > 0) {
        parts.push((item.product_name || i18n('product')) + ' (' + take + ')');
        remaining -= take;
      }
    });
    return {
      mixed: mixed,
      detail: parts.join(', ')
    };
  }

  function updateCreditAllocationUi(credits) {
    var allocEl = $('deliveryCreditAllocNote');
    if (!allocEl) return;
    var items = state.invoiceItems || [];
    if (credits <= 0 || items.length <= 1) {
      allocEl.hidden = true;
      allocEl.textContent = '';
      return;
    }
    var preview = creditAllocationPreview(credits);
    var text = i18n('credits_allocation_rule');
    if (preview.detail) {
      text += ' ' + i18n('credits_allocation_preview').replace(':detail', preview.detail);
    }
    allocEl.textContent = text;
    allocEl.hidden = false;
  }

  function updateDeliveryPreview() {
    updateTotalsLine();
    var counts = syncDeliveryQtyState();
    var totalEl = $('deliveryConfirmationTotal');
    var breakdownEl = $('deliveryConfirmationBreakdown');
    if (counts.pieces.state !== 'ok' || counts.credits.state !== 'ok') {
      if (totalEl) totalEl.textContent = '—';
      if (breakdownEl) breakdownEl.textContent = '';
      var allocEl = $('deliveryCreditAllocNote');
      if (allocEl) {
        allocEl.hidden = true;
        allocEl.textContent = '';
      }
      updateVarianceUi();
      updatePricingUi();
      return;
    }
    var pieces = counts.pieces.value;
    var credits = counts.credits.value;
    if (!state.summaryReady) {
      // Prices come with the order. Showing $0.00 before it loads reads as a free delivery.
      if (totalEl) totalEl.textContent = '—';
      if (breakdownEl) breakdownEl.textContent = '';
      updateVarianceUi();
      updatePricingUi();
      return;
    }
    var billable = Math.max(0, pieces - credits);
    var perPiece = getEffectivePricePerPiece();
    var panTotal = state.photoMode === 'review' && state.isSaved ? state.savedTotal : piecesPanTotal(pieces, credits, perPiece);
    var total = displayDeliveryTotal(panTotal);
    if (totalEl) totalEl.textContent = '$' + total.toFixed(2);
    var breakdown = i18n('billable_pieces').replace(':count', billable) + ' · ' + (perPiece ? i18n('average_per_piece').replace(':price', '$' + perPiece.toFixed(2)) + ' · ' + state.pricingLabel : (state.pricingMissing ? i18n('enter_price_below') : i18n('no_priced_items')));
    if (state.paymentCollection === 'cod') {
      breakdown += ' · ' + i18n('collect_cash_cod');
    } else {
      breakdown += ' · ' + i18n('signature_receipt');
    }
    if (breakdownEl) breakdownEl.textContent = breakdown;
    updateCreditAllocationUi(credits);
    syncCashCollectedToTotal();
    updateVarianceUi();
    updatePricingUi();
  }

  function formatInvoiceDate(value) {
    if (!value) return '';
    var parts = String(value).split('-');
    if (parts.length !== 3) return value;
    var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
    return date.toLocaleDateString(window.__BAKERY_LOCALE__ === 'es' ? 'es-ES' : 'en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  }

  function setInvoiceStepOpen(isOpen) {
    if (isOpen) {
      goToStep('invoice');
    }
  }

  function validateDeliveryInputs() {
    var counts = syncDeliveryQtyState();
    if (counts.pieces.state !== 'ok' || counts.credits.state !== 'ok') {
      setStatus(counts.pieces.state === 'empty' && counts.credits.state === 'ok' ? i18n('pieces_empty_confirm') : i18n('qty_invalid'), 'error');
      return null;
    }
    var pieces = counts.pieces.value;
    var credits = counts.credits.value;
    if (credits > pieces) {
      setStatus(i18n('credits_exceed_pieces'), 'error');
      return null;
    }
    if (canEditPricing()) {
      var enteredPrice = readPricePerPieceInput();
      if (enteredPrice) syncPricePerPieceInputs(enteredPrice);
    }
    return { pieces: pieces, credits: credits };
  }

  function showVarianceConfirm(pieces, onConfirm) {
    var panel = $('deliveryVarianceConfirm');
    var textEl = $('deliveryVarianceConfirmText');
    if (!panel) {
      onConfirm();
      return;
    }
    var diff = pieces - state.orderedPieces;
    if (textEl) {
      textEl.textContent = diff > 0
        ? i18n('variance_more_confirm').replace(':count', diff).replace(':plural', diff === 1 ? '' : 's').replace(':ordered', state.orderedPieces)
        : i18n('variance_fewer_confirm').replace(':count', Math.abs(diff)).replace(':plural', Math.abs(diff) === 1 ? '' : 's').replace(':ordered', state.orderedPieces);
    }
    state.pendingVarianceConfirm = onConfirm;
    panel.hidden = false;
    // The question in the action bar says the same thing as the note by the count. Show it once.
    var modal = $('deliveryPhotoModal');
    if (modal) modal.classList.add('has-variance-confirm');
    keepCountAboveQuestion();
    var okBtn = $('deliveryVarianceOkBtn');
    if (okBtn && typeof okBtn.focus === 'function') {
      okBtn.focus({ preventScroll: false });
    }
  }

  // The question makes the action bar taller. On a short phone the bar then
  // covered the lower half of the count it asks about, and of its - and +.
  function keepCountAboveQuestion() {
    var pieces = $('deliveryPiecesInput');
    var row = pieces && pieces.closest ? pieces.closest('.quantity-stepper') : null;
    var body = row ? row.closest('.photo-modal-body') : null;
    if (!row || !body || !row.offsetParent) return;
    var rowBox = row.getBoundingClientRect();
    var bodyBox = body.getBoundingClientRect();
    var overBar = rowBox.bottom - bodyBox.bottom;
    if (overBar <= 0) return;
    // Never push the top of the count out of view to show its bottom.
    var room = Math.floor(rowBox.top - bodyBox.top);
    body.scrollTop += Math.max(0, Math.min(Math.ceil(overBar) + 8, room));
  }

  function hideVarianceConfirm() {
    var panel = $('deliveryVarianceConfirm');
    if (panel) panel.hidden = true;
    var modal = $('deliveryPhotoModal');
    if (modal) modal.classList.remove('has-variance-confirm');
    state.pendingVarianceConfirm = null;
  }

  // The driver typed the total. It re-estimates the products, even after
  // they were typed by hand: the last thing typed wins.
  function onDriverPiecesChange() {
    if (!state.orderEmpty) state.splitTyped = false;
    refreshSplitEstimate();
    onDriverCountChange();
  }

  // A new count makes the question in the action bar out of date. Finish asks again.
  function onDriverCountChange() {
    state.countTouched = true;
    hideVarianceConfirm();
    updateDeliveryPreview();
  }

  function showEmptyPiecesConfirm(onConfirm) {
    var panel = $('deliveryVarianceConfirm');
    var textEl = $('deliveryVarianceConfirmText');
    if (!panel) {
      onConfirm();
      return;
    }
    if (textEl) textEl.textContent = i18n('pieces_empty_confirm');
    state.pendingVarianceConfirm = onConfirm;
    panel.hidden = false;
    keepCountAboveQuestion();
    var okBtn = $('deliveryVarianceOkBtn');
    if (okBtn && typeof okBtn.focus === 'function') {
      okBtn.focus({ preventScroll: false });
    }
  }

  function showNoPhotoReasons(show) {
    var panel = $('deliveryNoPhotoReasons');
    if (panel) panel.hidden = !show;
  }

  function chooseNoPhotoReason(reason) {
    if (state.submitting) return;
    state.proofSkipReason = reason || 'other';
    state.explicitProofSkip = true;
    state.proofAccepted = false;
    state.awaitingProof = false;
    showNoPhotoReasons(false);
    stopCamera();
    setProofState('skipped');
    goToStep('delivery');
  }

  function updateTotalsLine() {
    var line = $('deliveryTotalsText');
    if (!line) return;
    var parsed = bakeryParseDeliveryCount($('deliveryPiecesInput') && $('deliveryPiecesInput').value);
    if (parsed.state !== 'ok') {
      line.textContent = '';
      return;
    }
    var count = parsed.value;
    var key = state.orderedPieces > 0 && count === state.orderedPieces ? 'totals_as_ordered' : 'totals_delivering';
    line.textContent = String(i18n(key, ':count pieces')).split(':count').join(String(count || 0))
      + separateTotalsSuffix();
  }

  function populateInvoicePreview() {
    if (state.submitting) return;
    if (!state.summaryReady) {
      setStatus(i18n('still_loading_pricing'), 'loading');
      loadDeliverySummary();
      return;
    }
    var validated = validateDeliveryInputs();
    if (!validated) return;
    var pieces = validated.pieces;
    var credits = validated.credits;
    var billable = Math.max(0, pieces - credits);
    var perPiece = getEffectivePricePerPiece();
    var panTotal = state.photoMode === 'review' && state.isSaved ? state.savedTotal : piecesPanTotal(pieces, credits, perPiece);
    var total = displayDeliveryTotal(panTotal);
    setInvoiceText('deliveryInvoiceDate', formatInvoiceDate(state.date));
 setInvoiceText('deliveryInvoiceCustomer', state.customerName || '-');
    setInvoiceText('deliveryInvoiceAddress', state.address || i18n('no_address_invoice'));
 setInvoiceText('deliveryInvoiceDriver', state.driverName || '-');
    setInvoiceText('deliveryInvoiceOrderedPieces', String(state.orderedPieces));
    setInvoiceText('deliveryInvoicePieces', String(pieces));
    setInvoiceText('deliveryInvoiceCredits', String(credits));
    updatePricingUi();
    if (canEditPricing()) {
      var invoicePriceInput = $('deliveryInvoicePriceInput');
      if (invoicePriceInput && state.pricePerPieceOverride != null) {
        invoicePriceInput.value = state.pricePerPieceOverride.toFixed(2);
      }
 setInvoiceText('deliveryInvoicePrice', '-');
    } else {
 setInvoiceText('deliveryInvoicePrice', perPiece > 0 ? '$' + perPiece.toFixed(2) : '-');
    }
    setInvoiceText('deliveryInvoiceTotal', '$' + total.toFixed(2));
    var cashRow = $('deliveryInvoiceCashRow');
    var cashEl = $('deliveryInvoiceCash');
    if (state.paymentCollection === 'cod') {
      if (cashRow) cashRow.hidden = false;
      var cashInput = $('deliveryCashCollectedInput');
      var cashAmount = cashInput ? parseFloat(cashInput.value) : total;
      if (!Number.isFinite(cashAmount)) cashAmount = total;
      if (cashEl) cashEl.textContent = '$' + cashAmount.toFixed(2);
    } else if (cashRow) {
      cashRow.hidden = true;
    }
    var pricingNote = state.pricingMissing && perPiece > 0 ? i18n('driver_entered_price') : state.pricingLabel;
    if (state.pricingMissing && perPiece <= 0 && canEditPricing()) {
      pricingNote = i18n('enter_price_below');
    }
    setInvoiceText('deliveryInvoicePricingNote', pricingNote + ' · ' + i18n('billable_pieces').replace(':count', billable));
    var noteEl = $('deliveryInvoicePricingNote');
    if (noteEl && state.orderedPieces > 0 && pieces !== state.orderedPieces) {
      noteEl.textContent += ' · ' + i18n('adjusted_from_ordered').replace(':count', state.orderedPieces);
    }
    if (noteEl && credits > 0) {
      noteEl.textContent += ' · ' + i18n('credits_return_stock');
    }
    var itemsEl = $('deliveryInvoiceItems');
    if (itemsEl) {
      var displayItems = state.invoiceItems;
      if (state.pricingMissing && perPiece > 0) {
        displayItems = state.invoiceItems.map(function (item) {
          var qty = Number(item.quantity || 0);
          return {
            product_name: item.product_name,
            quantity: qty,
            unit_price: perPiece,
            line_total: qty * perPiece
          };
        });
      }
      var specialRows = (state.specialItems || []).map(function (item) {
        var qty = specialLineQuantity(item);
        var price = Number(item.is_no_charge) === 1 ? 0 : Number(item.unit_price) || 0;
        return {
          product_name: item.product_name || item.description || i18n('special_order_heading', 'Special order'),
          quantity: qty,
          unit_price: price,
          line_total: Math.round(qty * price * 100) / 100,
          is_special: true
        };
      });
      var separateRows = [];
      document.querySelectorAll('#deliverySeparateCountList input[data-separate-id]').forEach(function (input) {
        var parsed = bakeryParseDeliveryCount(input.value);
        if (parsed.state !== 'ok' || parsed.value <= 0) return;
        var id = String(input.getAttribute('data-separate-id'));
        var item = (state.separateItems || []).find(function (row) { return String(row.product_id) === id; });
        if (!item) return;
        var price = Number(item.is_no_charge) === 1 ? 0 : (Number(item.unit_price) || 0);
        separateRows.push({
          product_name: item.product_name,
          quantity: parsed.value,
          unit_price: price,
          line_total: Math.round(parsed.value * price * 100) / 100,
          is_special: true
        });
      });
      var rows = displayItems.concat(separateRows, specialRows);
      itemsEl.innerHTML = rows.length
        ? '<div class="delivery-invoice-items-heading"><span>' + escapeHtml(i18n('order_pricing_basis')) + '</span><span>' + escapeHtml(i18n('amount')) + '</span></div>' + rows.map(function (item) {
            var rowClass = item.is_special ? 'delivery-invoice-item delivery-invoice-item--special' : 'delivery-invoice-item';
            return '<div class="' + rowClass + '"><span><strong>' + escapeHtml(item.product_name || i18n('product')) + '</strong><small>' + escapeHtml(String(item.quantity || 0)) + ' × $' + Number(item.unit_price || 0).toFixed(2) + '</small></span><strong>$' + Number(item.line_total || 0).toFixed(2) + '</strong></div>';
          }).join('')
        : '<p class="delivery-invoice-empty">' + escapeHtml(i18n('no_item_pricing')) + '</p>';
    }
    state.invoiceReady = true;
    goToStep('invoice');
  }

  function returnToDeliveryEdit() {
    state.invoiceReady = false;
    goToStep('delivery');
    updateDeliveryPreview();
  }

  // Per-product counts a saved stop was confirmed with, when the driver typed
  // them (none estimated). Null when the split was an estimate or not saved.
  function savedTypedSplit(data) {
    if (data.is_saved !== true || state.orderEmpty) return null;
    var rows = (Array.isArray(data.items) ? data.items : []).filter(function (item) { return Number(item.id) > 0; });
    if (rows.length < 2) return null;
    var counts = {};
    for (var i = 0; i < rows.length; i++) {
      var item = rows[i];
      if (item.delivered_quantity == null || item.delivered_quantity === '' || Number(item.delivered_quantity_estimated) === 1) {
        return null;
      }
      counts[Number(item.id)] = Math.max(0, parseInt(item.delivered_quantity, 10) || 0);
    }
    return counts;
  }

  async function loadDeliverySummary() {
    var piecesInput = $('deliveryPiecesInput');
    var creditsInput = $('deliveryCreditsInput');
    if (!piecesInput || !creditsInput) return;
    var requestOrderId = state.dailyOrderId;
    // A retry, or a load that starts after the wait limit already let the driver through.
    var lateLoad = !state.summaryLoading;
    if (lateLoad && !state.countTouched) beginSummaryWait();
    setSubmitting(false);
    var controller = typeof AbortController === 'function' ? new AbortController() : null;
    var abortTimer = controller ? setTimeout(function () { controller.abort(); }, SUMMARY_FETCH_TIMEOUT_MS) : null;
    var failed = false;
    var failMessage = '';
    try {
      var request = {
        method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=get_delivery_summary&daily_order_id=' + encodeURIComponent(String(requestOrderId))
      };
      if (controller) request.signal = controller.signal;
      var response = await fetch('complete_delivery.php', request);
      var data = await readJsonResponse(response, i18n('could_not_load_total'));
      if (!data || !data.success) throw new Error((data && data.error) || i18n('could_not_load_total'));
      if (requestOrderId !== state.dailyOrderId) return;
      state.orderedPieces = Number(data.ordered_pieces) || 0;
      state.orderTotal = Number(data.order_total) || 0;
      state.pricingLabel = data.pricing_label || i18n('order_pricing');
      state.pricingMissing = data.pricing_missing === true;
      state.orderEmpty = data.order_empty === true;
      state.pricePerPieceOverride = null;
      if (data.customer_name) {
        state.customerName = data.customer_name;
        var headerCustomer = $('deliveryModalCustomer');
        if (headerCustomer) headerCustomer.textContent = state.customerName;
      }
      if (data.customer_address) state.address = data.customer_address;
      if (data.order_date) state.date = data.order_date;
      if (data.driver_name) state.driverName = data.driver_name;
      state.invoiceItems = Array.isArray(data.items) ? data.items : [];
      state.specialItems = Array.isArray(data.special_items) ? data.special_items : [];
      state.specialTotal = Number(data.special_total) || 0;
      state.separateItems = Array.isArray(data.separate_items) ? data.separate_items : [];
      state.averagePrice = Number(data.average_price) || 0;
      // The driver was let through to type while the order was still out.
      // Keep what they typed: the order only fills in prices and warnings.
      var keepTyped = state.countTouched === true;
      // Rows that are not there yet were never typed into: the order had not
      // loaded when the driver started. Build them for this order.
      if (!keepTyped || countRowsMissing('deliveryProductCountList')) {
        // A saved stop the driver split by hand opens with those counts.
        var savedCounts = savedTypedSplit(data);
        state.splitTyped = savedCounts !== null;
        renderProductCounts(savedCounts);
      }
      if (!keepTyped || countRowsMissing('deliverySpecialCountList')) renderSpecialCounts();
      state.savedTotal = Number(data.saved_total) || 0;
      state.isSaved = data.is_saved === true;
      state.paymentCollection = data.payment_collection === 'cod' ? 'cod' : 'signature';
      state.amountCollected = data.amount_collected != null ? Number(data.amount_collected) : null;
      state.squarePrepaid = data.square_prepaid === true;
      state.codCashBlocked = data.cod_cash_blocked === true;
      state.codOverrideReason = data.cod_override_reason || '';
      state.canCodOverride = data.can_cod_override === true;
      state.summaryReady = true;
      renderSeparateCounts();
      if (!keepTyped) {
        piecesInput.value = Number(data.delivered_pieces) || 0;
        creditsInput.value = Number(data.credits_taken_back) || 0;
        refreshSplitEstimate();
      }
      var cashInput = $('deliveryCashCollectedInput');
      if (cashInput) {
        cashInput.dataset.userEdited = state.amountCollected != null ? '1' : '';
        cashInput.value = state.amountCollected != null
          ? state.amountCollected.toFixed(2)
          : '';
      }
      updatePaymentCollectionUi();
      updateDeliveryPreview();
      updatePricingUi();
    } catch (err) {
      if (requestOrderId !== state.dailyOrderId) return;
      state.summaryReady = false;
      failed = true;
      // The office's own answer (sign-in ended, not your stop) is worth
      // reading. "Failed to fetch" is not: a dropped connection gets our words.
      failMessage = isConnectionError(err) ? '' : ((err && err.message) || '');
    } finally {
      if (abortTimer) clearTimeout(abortTimer);
      if (requestOrderId === state.dailyOrderId) {
        endSummaryWait(failed, failMessage);
        if (!failed) revealCountOnShortScreen();
        var primaryBtn = $('deliveryWizardPrimaryBtn');
        if (primaryBtn && state.currentStep === 'delivery') {
          primaryBtn.disabled = state.photoMode === 'review' || state.submitting || deliveryQtyBlocksFinish();
        }
        if (state.photoMode === 'review' && state.summaryReady) {
          populateInvoicePreview();
          $('deliveryInvoiceActions').hidden = true;
          $('deliveryInvoiceEditSavedBtn').hidden = false;
          var wizardSteps = $('deliveryWizardSteps');
          var wizardActions = $('deliveryWizardActions');
          if (wizardSteps) wizardSteps.hidden = true;
          if (wizardActions) wizardActions.hidden = true;
          var invoiceFooter = $('deliveryInvoiceFooterActions');
          if (invoiceFooter) invoiceFooter.hidden = false;
          var photoPanel = $('deliveryStepPhoto');
          if (photoPanel) {
            photoPanel.hidden = false;
            photoPanel.classList.add('is-active');
          }
        }
      }
    }
  }

  async function confirmDelivery(skipVarianceCheck) {
    if (state.submitting) return;
    if (state.summaryLoading) {
      setStatus(i18n('loading_order'), 'loading');
      return;
    }
    if (state.editingAmounts && !state.summaryReady) {
      setStatus(i18n('still_loading_pricing'), 'loading');
      return;
    }
    var counts = syncDeliveryQtyState();
    if (counts.pieces.state === 'invalid' || counts.credits.state !== 'ok') {
      setStatus(i18n('qty_invalid'), 'error');
      return;
    }
    if (state.orderEmpty) {
      syncEmptyOrderPiecesFromLines();
      counts = syncDeliveryQtyState();
    }
    if (counts.pieces.state === 'empty' && !skipVarianceCheck) {
      if (state.orderedPieces > 0) {
        showVarianceConfirm(0, function () { confirmDelivery(true); });
      } else {
        showEmptyPiecesConfirm(function () { confirmDelivery(true); });
      }
      return;
    }
    var pieces = counts.pieces.state === 'empty' ? 0 : counts.pieces.value;
    var credits = counts.credits.value;
    if (!Number.isInteger(pieces) || pieces < 0 || !Number.isInteger(credits) || credits < 0) {
      setStatus(i18n('qty_invalid'), 'error');
      return;
    }
    if (credits > pieces) {
      setStatus(i18n('credits_exceed_pieces'), 'error');
      return;
    }
    if (state.orderEmpty) {
      syncEmptyOrderPiecesFromLines();
      pieces = parseInt($('deliveryPiecesInput') && $('deliveryPiecesInput').value, 10);
      if (!Number.isInteger(pieces) || pieces < 0) pieces = 0;
      // A stop with no pan dulce that took barras or bolillos is not empty.
      if (pieces <= 0 && separateChargeCount() <= 0) {
        openDeliveryAdjust();
        setStatus(i18n('empty_order_call_office'), 'error');
        return;
      }
    }
    var productCounts = readProductCounts(pieces);
    if (!productCounts.ok) {
      openDeliveryAdjust();
      setStatus(i18n('product_counts_mismatch'), 'error');
      return;
    }
    var specialCounts = readSpecialCounts();
    if (!specialCounts.ok) {
      setStatus(i18n('whole_numbers_required'), 'error');
      return;
    }
    var separateCounts = readSeparateCounts();
    if (!separateCounts.ok) {
      setStatus(i18n('separate_required').replace(':product', separateCounts.name || i18n('product')), 'error');
      if (separateCounts.input && typeof separateCounts.input.focus === 'function') separateCounts.input.focus();
      return;
    }

    if (!skipVarianceCheck && state.orderedPieces > 0 && pieces !== state.orderedPieces) {
      var ack = $('deliveryVarianceAck');
      if (!ack || !ack.checked) {
        // Ask once, with two large buttons, on whichever step Save was pressed.
        // The checkbox used to be the only way through, and on the final-photo
        // step it was not on the screen.
        showVarianceConfirm(pieces, function () {
          var ackBox = $('deliveryVarianceAck');
          if (ackBox) ackBox.checked = true;
          confirmDelivery(true);
        });
        return;
      }
    }
    hideVarianceConfirm();

    var overrideReason = '';
    if (state.paymentCollection === 'cod') {
      if (codCashBlocked() && state.canCodOverride === true) {
        var reasonInput = $('deliveryCodOverrideReason');
        overrideReason = reasonInput ? reasonInput.value.trim() : '';
        if (!overrideReason) {
          openDeliveryAdjust();
          setStatus(i18n('cod_override_needed', 'A manager must enter a reason before COD cash can be recorded.'), 'error');
          return;
        }
      }
      if (!(codCashBlocked() && state.canCodOverride !== true)) {
        var cashInput = $('deliveryCashCollectedInput');
        var cashAmount = cashInput ? parseFloat(cashInput.value) : NaN;
        if (!Number.isFinite(cashAmount) || cashAmount < 0) {
          openDeliveryAdjust();
          setStatus(i18n('cash_required'), 'error');
          return;
        }
      }
    }

    if (state.pricingMissing && canEditPricing()) {
      var pricePerPiece = readPricePerPieceInput();
      if (!pricePerPiece) {
        openDeliveryAdjust();
        setStatus(i18n('price_required'), 'error');
        return;
      }
      syncPricePerPieceInputs(pricePerPiece);
    }

    setSubmitting(true);
    if (state.uploadPromise) {
      setStatus(i18n('saving_photo'), 'loading');
      try {
        await state.uploadPromise;
      } catch (uploadErr) {
        // uploadBlob reports its own failure and returns the driver to the camera.
      }
    }
    if (!state.editingAmounts && !state.proofAccepted && !state.explicitProofSkip && !stopHasProofPhoto()) {
      setSubmitting(false);
      state.awaitingProof = true;
      if (window.bakeryUsageTrack) {
        window.bakeryUsageTrack({ action: 'delivery_completed', outcome: 'started', choices: { step: 'proof' } });
      }
      if (state.currentStep !== 'photo') goToStep('photo');
      showNoPhotoReasons(false);
      setStatus(i18n('proof_photo_required'), 'error');
      return;
    }

    setStatus(i18n('saving_delivery'), 'loading');

    try {
      // GPS and the session check run together; neither waits on the other, and a cached fix is fine.
      var outbox = window.BakeryDriverOutbox;
      var confirmContext = await Promise.all([
        getCoords({ timeout: 800, maximumAge: 300000 }),
        refreshRouteSession().catch(function (pingErr) {
          // No answer from the office is not a sign-out: the stop can wait in the outbox.
          if (pingErr && pingErr.isNetworkError && outbox && typeof outbox.enqueueConfirm === 'function') {
            return { ok: false, network: true };
          }
          throw pingErr;
        })
      ]);
      var coords = confirmContext[0];
      var confirmPingDown = !!(confirmContext[1] && confirmContext[1].network);
      var requestId = outbox && typeof outbox.newId === 'function' ? outbox.newId('confirm') : '';
      var body = 'action=confirm_delivery&daily_order_id=' + encodeURIComponent(String(state.dailyOrderId)) +
        '&delivered_pieces=' + encodeURIComponent(String(pieces)) +
        '&credits_taken_back=' + encodeURIComponent(String(credits)) +
        productCounts.body + specialCounts.body + separateCounts.body;
      if (state.pricingMissing && canEditPricing() && state.pricePerPieceOverride != null) {
        body += '&price_per_piece=' + encodeURIComponent(String(state.pricePerPieceOverride));
      }
      if (state.paymentCollection === 'cod' && !(codCashBlocked() && state.canCodOverride !== true)) {
        body += '&amount_collected=' + encodeURIComponent(String(parseFloat($('deliveryCashCollectedInput').value)));
        if (overrideReason) {
          body += '&cod_override_reason=' + encodeURIComponent(overrideReason);
        }
      }
      body = appendGpsParams(body, coords);
      if (requestId) {
        body += '&client_request_id=' + encodeURIComponent(requestId);
      }
      if (state.explicitProofSkip) {
        body += '&proof_skip=1&proof_skip_reason=' + encodeURIComponent(state.proofSkipReason || 'other');
      }
      if (state.editingAmounts) {
        body += '&edit_amounts=1';
      }

      var data = null;
      var offline = (typeof navigator !== 'undefined' && navigator.onLine === false) || confirmPingDown;
      var canQueueConfirm = !!(outbox && typeof outbox.enqueueConfirm === 'function');
      if (offline && !canQueueConfirm) {
        setSubmitting(false);
        setStatus(i18n('offline_finish_blocked', "You're offline. Finish is blocked until you reconnect."), 'error');
        return;
      }
      if (offline && canQueueConfirm) {
        if (window.bakeryUsageTrack) {
          window.bakeryUsageTrack({ action: 'delivery_completed', outcome: 'started', choices: { step: 'queued' } });
        }
        await outbox.enqueueConfirm({ id: requestId, dailyOrderId: state.dailyOrderId, body: body });
        data = {
          success: true,
          queued: true,
          message: i18n('outbox_queued'),
          total: state.orderTotal || 0,
          payment_collection: state.paymentCollection
        };
      } else {
        if (window.bakeryUsageTrack) {
          window.bakeryUsageTrack({ action: 'delivery_completed', outcome: 'started', choices: { step: 'confirm' } });
        }
        try {
          data = await fetchWithTimeout('complete_delivery.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body
          }, SAVE_FETCH_TIMEOUT_MS, function (response) {
            return readJsonResponse(response, i18n('could_not_complete_delivery'));
          });
        } catch (networkErr) {
          if (outbox && typeof outbox.enqueueConfirm === 'function') {
            await outbox.enqueueConfirm({ id: requestId, dailyOrderId: state.dailyOrderId, body: body });
            data = {
              success: true,
              queued: true,
              message: i18n('outbox_queued'),
              total: state.orderTotal || 0,
              payment_collection: state.paymentCollection
            };
          } else {
            throw networkErr;
          }
        }
      }
      if (!data || !data.success) {
        throw new Error((data && data.error) || i18n('could_not_complete_delivery'));
      }
      var successMessage = (data.message || i18n('delivery_confirmed')) + ' ' + i18n('total_prefix').replace(':total', Number(data.total || 0).toFixed(2));
      if (data.payment_collection === 'cod' && data.amount_collected != null) {
        successMessage += ' · ' + i18n('cash_collected_prefix').replace(':amount', Number(data.amount_collected).toFixed(2));
      }
      state.confirmationSaved = true;
      state.completionMessage = successMessage;
      state.savedTotal = Number(data.total || 0);
      state.isSaved = true;
      state.awaitingProof = false;
      state.photoReturnStep = null;
      setSubmitting(false);
      finishDeliveryUi(successMessage);
    } catch (err) {
      if (window.bakeryUsageTrack) {
        window.bakeryUsageTrack({ action: 'delivery_completed', outcome: 'errored', choices: { step: 'confirm' } });
      }
      if (err && err.isSessionError) {
        setStatus(err.message, 'error');
        setSubmitting(false);
        return;
      }
      var failReason = errorText(err, i18n('could_not_complete_delivery'));
      var failText = failReason + ', ' + i18n('nothing_saved_retry');
      setQtyError(isConnectionError(err) ? failReason : (err.message || i18n('qty_invalid')));
      setStatus(failText, 'error');
      setSubmitting(false);
    }
  }

  function syncPhoto2Pending() {
    if (!state.dailyOrderId) return;
    var stop = document.querySelector('.stop-item[data-daily-order-id="' + state.dailyOrderId + '"]');
    if (!stop) return;
    var hasAfter = state.photos.some(function (photo) {
      return String(photo.photo_type || '').toLowerCase() === 'after';
    });
    stop.setAttribute('data-has-after', hasAfter ? '1' : '0');
    if (hasAfter) {
      stop.querySelectorAll('[data-photo2-pending]').forEach(function (chip) {
        if (chip.parentNode) chip.parentNode.removeChild(chip);
      });
    }
    if (window.DriverRoute && typeof window.DriverRoute.refreshPhoto2Pending === 'function') {
      window.DriverRoute.refreshPhoto2Pending();
    }
  }

  function finishDeliveryUi(message) {
    syncPhoto2Pending();
    if (state.stopFinished) return;
    state.stopFinished = true;
    state.confirmationSaved = false;
    // After Delivered, Photo 2 is still one tap away from the toast (stocked shelf photos often come last).
    var canAddPhoto = state.photoMode !== 'review' && !state.secondState && state.proofState !== 'skipped';
    if (window.DriverRoute && typeof window.DriverRoute.afterDeliveryComplete === 'function') {
      window.DriverRoute.afterDeliveryComplete(state.dailyOrderId, message, { canAddPhoto: canAddPhoto });
    } else {
      var stop = document.querySelector('.stop-item[data-daily-order-id="' + state.dailyOrderId + '"]');
      if (stop) {
        stop.setAttribute('data-status', 'delivered');
        var badge = stop.querySelector('.status-badge');
        if (badge) { badge.textContent = i18n('status_delivered'); badge.className = 'status-badge status-badge--delivered'; }
      }
    }
    state.submitting = false;
    setTimeout(function () {
      // Opening another stop (for example Add photo 2 from the toast) resets stopFinished; leave that one open.
      if (!state.stopFinished) return;
      closeModal({ focusRoute: true, deliveryFinished: true });
    }, 650);
  }

  /**
   * Opens the saved-photos review of a delivered stop and goes straight to the
   * camera for an After photo, so the toast action is a single tap.
   */
  function openReviewAddPhoto(btn) {
    if (!btn || state.submitting || state.uploading || state.preparing) return;
    openModal({
      driverId: parseInt(btn.getAttribute('data-driver-id'), 10) || 0,
      driverName: btn.getAttribute('data-driver-name') || '',
      customerId: parseInt(btn.getAttribute('data-customer-id'), 10) || 0,
      dailyOrderId: parseInt(btn.getAttribute('data-daily-order-id'), 10) || 0,
      customerName: btn.getAttribute('data-customer-name') || '',
      address: btn.getAttribute('data-address') || '',
      date: btn.getAttribute('data-date') || '',
      assignmentId: parseInt(btn.getAttribute('data-assignment-id'), 10) || 0,
      photoMode: 'review',
      startStep: '',
      autoOpenCamera: false
    });
    state.reviewAddAfter = true;
    showReviewCameraControls();
    var typeSelect = $('deliveryPhotoType');
    if (typeSelect) typeSelect.value = 'After';
    updatePhotoWorkflowUi(false);
    if (!inlineCameraAvailable()) {
      useNativeCamera();
      openNativeCameraPicker();
    } else {
      startCamera();
    }
  }

  function openModal(opts) {
    try {
      openArrivalPhoto(opts);
    } catch (err) {
      reportArrivalPhotoFailure(err);
    }
  }

  function openArrivalPhoto(opts) {
    state.driverId = opts.driverId;
    state.driverName = opts.driverName || '';
    state.customerId = opts.customerId;
    state.dailyOrderId = opts.dailyOrderId;
    state.customerName = opts.customerName || '';
    state.address = opts.address || '';
    state.date = opts.date || '';
    var photoModal = document.getElementById('deliveryPhotoModal');
    if (photoModal) {
      photoModal.setAttribute('data-daily-order-id', String(state.dailyOrderId || 0));
      photoModal.setAttribute('data-customer-name', state.customerName || '');
      photoModal.setAttribute('data-assignment-id', String(opts.assignmentId || 0));
    }
    state.blob = null;
    state.preparing = false;
    revokePreviewUrl();
    state.photos = [];
    state.retakePhotoId = null;
    state.viewingPhotoId = null;
    state.orderedPieces = 0;
    state.orderTotal = 0;
    state.pricingMissing = false;
    state.pricePerPieceOverride = null;
    state.invoiceItems = [];
    state.specialItems = [];
    state.specialTotal = 0;
    state.averagePrice = 0;
    state.separateItems = [];
    state.separateAdded = {};
    state.splitOpen = false;
    state.splitTyped = false;
    state.orderEmpty = false;
    state.savedTotal = 0;
    state.isSaved = false;
    state.paymentCollection = 'signature';
    state.amountCollected = null;
    state.squarePrepaid = false;
    state.codCashBlocked = false;
    state.codOverrideReason = '';
    state.canCodOverride = false;
    state.summaryReady = false;
    state.summaryFailed = false;
    state.countTouched = false;
    state.invoiceReady = false;
    state.submitting = false;
    state.currentStep = 'photo';
    state.pendingVarianceConfirm = null;
    // The count fields are shared by every stop. Never show the last stop's numbers here.
    var openPieces = $('deliveryPiecesInput');
    var openCredits = $('deliveryCreditsInput');
    if (openPieces) {
      openPieces.value = '';
      openPieces.readOnly = false;
    }
    if (openCredits) openCredits.value = '0';
    // The per-product rows belong to one order. Take the last stop's away.
    renderProductCounts();
    renderSpecialCounts();
    renderSeparateCounts();
    // Same for cash: the last stop's "Cash collected" stays off the screen
    // until this stop's order says whether it is paid on delivery.
    var openCash = $('deliveryCashCollectedInput');
    if (openCash) {
      openCash.value = '';
      openCash.dataset.userEdited = '';
    }
    var openOverrideReason = $('deliveryCodOverrideReason');
    if (openOverrideReason) openOverrideReason.value = '';
    updatePaymentCollectionUi();
    var varianceAck = $('deliveryVarianceAck');
    if (varianceAck) varianceAck.checked = false;
    // Clears the last stop's warnings and "this order is empty" before this stop's order arrives.
    updateVarianceUi();
    state.confirmationSaved = false;
    state.proofAccepted = false;
    state.explicitProofSkip = false;
    state.awaitingProof = false;
    state.completionMessage = '';
    state.stopFinished = false;
    state.uploadPromise = null;
    state.proofSkipReason = '';
    state.editingAmounts = opts.editAmounts === true;
    if (state.editingAmounts) state.proofAccepted = true;
    beginSummaryWait();
    state.secondPhoto = false;
    state.reviewAddAfter = false;
    revokeSecondThumb();
    setProofState('');
    setSecondState('');
    showNoPhotoReasons(false);
    var adjustDetails = $('deliveryAdjustDetails');
    if (adjustDetails) adjustDetails.open = true;

    var modal = $('deliveryPhotoModal');
    var confirm = $('deliveryPhotoAssignment');
    if (state.closeTimer) {
      clearTimeout(state.closeTimer);
      state.closeTimer = null;
    }
    hideVarianceConfirm();
    setQtyError('');
    state.previousFocus = document.activeElement;
    if (confirm) {
      confirm.textContent = state.customerName;
    }
    var headerCustomer = $('deliveryModalCustomer');
    if (headerCustomer) headerCustomer.textContent = state.customerName;
    if ($('deliveryPhotoNotes')) $('deliveryPhotoNotes').value = '';
    if ($('deliveryPhotoType')) $('deliveryPhotoType').value = 'Before';
    setPhotoMode(opts.photoMode);
    state.photoReturnStep = null;
    var startStep = opts.startStep || (opts.photoMode === 'review' ? 'invoice' : 'arrive');
    state.resumeIfPhotographed = opts.photoMode !== 'review' && (!opts.startStep || opts.startStep === 'arrive' || opts.startStep === 'photo');
    if (opts.photoMode !== 'review' && opts.startStep === 'delivery') {
      startStep = 'delivery';
    }
    var editSavedBtn = $('deliveryInvoiceEditSavedBtn');
    if (editSavedBtn) editSavedBtn.hidden = true;
    var invoiceActions = $('deliveryInvoiceActions');
    if (invoiceActions) invoiceActions.hidden = opts.photoMode === 'review';
    var invoiceFooter = $('deliveryInvoiceFooterActions');
    if (invoiceFooter) invoiceFooter.hidden = true;
    setSubmitting(false);
    var varianceAlert = $('deliveryVarianceAlert');
    if (varianceAlert) varianceAlert.hidden = true;
    var pricingRow = $('deliveryPricingRow');
    if (pricingRow) pricingRow.hidden = true;
    syncPricePerPieceInputs(null);
    var orderedRef = $('deliveryOrderedRef');
    if (orderedRef) orderedRef.textContent = '';
    resetOrderDetailsPanel();
    var arriveOrders = $('deliveryArriveOrders');
    if (arriveOrders) arriveOrders.hidden = opts.photoMode === 'review';
    updatePhotoWorkflowUi(true);
    if (!modal) {
      throw new Error('delivery photo modal missing');
    }
    modal.classList.remove('is-closing', 'has-saved-photo', 'delivery-invoice-open', 'delivery-invoice-fullstep', 'native-camera-mode', 'camera-unavailable', 'is-photo-uploading');
    var inlineHost = $('nowCaptureHost');
    var routeRootForView = $('driverRouteRoot');
    var currentRouteView = routeRootForView ? (routeRootForView.getAttribute('data-route-view') || 'now') : 'now';
    state.inline = !!inlineHost && currentRouteView === 'now' && isPhoneLayout() && opts.photoMode !== 'review';
    if (state.inline) {
      inlineHost.appendChild(modal);
      inlineHost.hidden = false;
      modal.classList.add('is-inline');
      modal.setAttribute('aria-modal', 'false');
      document.body.classList.add('now-capture-open');
    } else {
      modal.classList.remove('is-inline');
      modal.setAttribute('aria-modal', 'true');
    }
    modal.style.display = 'flex';
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    // Every stop starts at the top: the store name, and the notice if the
    // order cannot load. The sheet used to open where the last stop was left.
    var scrollBody = modal.querySelector('.photo-modal-body');
    if (scrollBody) scrollBody.scrollTop = 0;
    var routeRoot = $('driverRouteRoot');
    if (state.inline) {
      if (inlineHost.scrollIntoView) inlineHost.scrollIntoView({ block: 'start' });
    } else {
      if (routeRoot) routeRoot.setAttribute('inert', '');
      document.body.classList.add('photo-mode-open');
      lockPhotoModalViewport();
    }
    announceCapture('driver:capture-open');
    requestAnimationFrame(function () {
      modal.classList.add('is-open');
      var closeButton = $('deliveryPhotoModalClose');
      if (closeButton) {
        closeButton.textContent = i18n('cancel');
        closeButton.setAttribute('aria-label', i18n('cancel_photo'));
      }
    });
    if (state.photoMode === 'review') {
      stopCamera();
      setStatus(i18n('review_saved_photos'), '');
      goToStep('invoice');
    } else {
      // goToStep('photo') starts the camera; other steps keep it off.
      goToStep(startStep);
      // Do not auto-open the native camera. Drivers need Take / Library / Skip
      // as peer choices; auto-launch hid Library on short screens and forced
      // cancel-or-shoot. Take still opens the picker synchronously on tap.
      if (opts.autoOpenCamera && startStep === 'photo' && usesCompactCapture()) {
        setStatus(i18n('native_camera_hint'), '');
      }
    }
    var openedOrderId = state.dailyOrderId;
    var seededPhotos = seedPhotosFromPage();
    refreshRouteSession().then(function () {
      if (openedOrderId !== state.dailyOrderId) return;
      if (opts.expandOrders) {
        loadModalOrderDetails();
      }
      if (!seededPhotos) {
        loadPhotos();
      }
      loadDeliverySummary();
    }).catch(function (err) {
      if (openedOrderId !== state.dailyOrderId) return;
      state.summaryReady = false;
      if (isConnectionError(err)) {
        endSummaryWait(true, '');
        return;
      }
      endSummaryWait(true, (err && err.message) || i18n('session_expired'));
      setStatus(err.message || i18n('session_expired'), 'error');
    });
  }

  // Runs once the closing sheet is off the screen. Done while it was still
  // fading, this flashed the camera step over the route for a moment.
  function resetClosedSheet() {
    STEPS.forEach(function (s) {
      var panel = document.querySelector('[data-step-panel="' + s + '"]');
      if (panel) {
        panel.hidden = s !== 'photo';
        panel.classList.toggle('is-active', s === 'photo');
      }
    });
    var modalEl = $('deliveryPhotoModal');
    if (modalEl) {
      modalEl.classList.remove('delivery-step-photo', 'delivery-step-delivery', 'delivery-step-invoice', 'delivery-step-departure', 'delivery-mode-review', 'native-camera-mode', 'camera-unavailable', 'is-photo-uploading');
    }
  }

  function closeModal(options) {
    options = options || {};
    if (state.uploading || state.preparing || state.submitting) return;
    closeViewer();
    stopCamera();
    resetOrderDetailsPanel();
    state.blob = null;
    revokePreviewUrl();
    state.retakePhotoId = null;
    state.secondPhoto = false;
    state.submitting = false;
    state.preparing = false;
    if (state.summaryWatchdog) {
      clearTimeout(state.summaryWatchdog);
      state.summaryWatchdog = null;
    }
    state.summaryLoading = false;
    state.summaryFailed = false;
    setLoadState('');
    setPhotoControlsBusy(false);
    setSubmitting(false);
    var modal = $('deliveryPhotoModal');
    var wasInline = state.inline;
    state.inline = false;
    if (modal) {
      modal.setAttribute('aria-hidden', 'true');
      modal.classList.remove('is-open');
      modal.classList.add('is-closing');
      state.closeTimer = setTimeout(function () {
        modal.style.display = 'none';
        modal.classList.remove('is-closing', 'has-saved-photo', 'is-inline');
        resetClosedSheet();
        if (wasInline) {
          document.body.appendChild(modal);
          var host = $('nowCaptureHost');
          if (host) host.hidden = true;
        }
        state.closeTimer = null;
      }, wasInline ? 0 : 240);
    }
    document.body.classList.remove('now-capture-open');
    announceCapture('driver:capture-close');
    var routeRoot = $('driverRouteRoot');
    if (routeRoot) routeRoot.removeAttribute('inert');
    document.body.classList.remove('photo-mode-open');
    unlockPhotoModalViewport();
    hideVarianceConfirm();
    state.currentStep = 'photo';
    state.photoReturnStep = null;
    if (!modal) resetClosedSheet();
    setStatus('');
    if (options.focusRoute) {
      setTimeout(function () {
        var next = $('nextStopCard');
        if (next && !next.hidden && next.scrollIntoView) {
          next.scrollIntoView({ behavior: 'smooth', block: 'start' });
          var mainAction = next.querySelector('.route-btn--navigate, .photo-complete-btn');
          if (mainAction) mainAction.focus({ preventScroll: true });
        }
      }, 280);
    } else if (state.previousFocus && typeof state.previousFocus.focus === 'function') {
      state.previousFocus.focus({ preventScroll: true });
    }
    state.previousFocus = null;
  }

  async function onFileChosen(event) {
    var file = event.target.files && event.target.files[0];
    event.target.value = '';
    if (!file) return;
    if (!looksLikeImageFile(file)) {
      setStatus(i18n('choose_image'), 'error');
      return;
    }
    var objectUrl = URL.createObjectURL(file);
    var finalShot = isFinalShot();
    var guided = state.photoMode !== 'review' && !state.retakePhotoId;
    state.blob = file;
    showCapturedPreview(objectUrl);
    // Leave the camera as soon as the phone returns a picture. Resizing can
    // take several seconds and must not trap the driver on this step.
    if (guided && finalShot) {
      setSecondState('uploading', objectUrl);
      if (state.currentStep !== 'leave') goToStep('leave');
      else {
        var cameraSection = $('deliveryCameraSection');
        if (cameraSection) cameraSection.hidden = true;
        stopCamera();
        var readyTitle = $('deliveryPhotoModalTitle');
        if (readyTitle) readyTitle.textContent = i18n('delivered');
        syncWizardActions();
      }
    } else if (guided) {
      setProofState('uploading', objectUrl);
      goToStep('delivery');
    }
    state.preparing = true;
    setPhotoControlsBusy(true);
    var modal = $('deliveryPhotoModal');
    if (modal) modal.classList.add('is-photo-uploading');
    setStatus(i18n('preparing_photo'), 'loading');
    state.uploadPromise = (async function () {
      try {
        var prepared = await preparePhotoForUpload(file);
        state.blob = prepared.blob;
        state.preparing = false;
        setPhotoControlsBusy(false);
        if (modal) modal.classList.remove('is-photo-uploading');
        setStatus(i18n('photo_selected_saving'), 'loading');
        await startBackgroundUpload(prepared.blob, prepared.filename || 'arrival-photo.jpg', objectUrl, finalShot);
      } catch (err) {
        state.preparing = false;
        setPhotoControlsBusy(false);
        if (modal) modal.classList.remove('is-photo-uploading');
        if (state.proofState === 'uploading') setProofState('');
        syncWizardActions();
        setStatus((err && err.message) || i18n('upload_failed'), 'error');
      }
    })();
    try {
      await state.uploadPromise;
    } finally {
      state.preparing = false;
      if (state.uploadPromise) {
        // uploadBlob replaces this promise while a save is still in flight.
      }
    }
  }

  function onGalleryClick(event) {
    var btn = event.target.closest('[data-action][data-photo-id]');
    if (!btn) return;
    var photoId = parseInt(btn.getAttribute('data-photo-id'), 10);
    var action = btn.getAttribute('data-action');
    if (!photoId) return;

    if (action === 'view') {
      openViewer(photoId);
    } else if (action === 'remove') {
      removePhotoFlow(photoId);
    } else if (action === 'retake') {
      retakePhotoFlow(photoId);
    }
  }

  function onPhotoButtonClick(e) {
    var btn = e.currentTarget;
    if (state.submitting) return;
    e.preventDefault();
    e.stopPropagation();
    try {
      openModal({
      driverId: parseInt(btn.getAttribute('data-driver-id'), 10) || 0,
      driverName: btn.getAttribute('data-driver-name') || '',
      customerId: parseInt(btn.getAttribute('data-customer-id'), 10) || 0,
      dailyOrderId: parseInt(btn.getAttribute('data-daily-order-id'), 10) || 0,
      customerName: btn.getAttribute('data-customer-name') || '',
      address: btn.getAttribute('data-address') || (btn.closest('.stop-item') && btn.closest('.stop-item').getAttribute('data-address')) || '',
      date: btn.getAttribute('data-date') || '',
      assignmentId: parseInt(btn.getAttribute('data-assignment-id'), 10) || 0,
      photoMode: btn.getAttribute('data-photo-mode') || 'capture',
      startStep: btn.getAttribute('data-start-step') || '',
      editAmounts: btn.getAttribute('data-edit-amounts') === '1',
      autoOpenCamera: false
      });
    } catch (err) {
      reportArrivalPhotoFailure(err);
    }
  }

  function bindPhotoButtons(root) {
    var scope = root || document;
    scope.querySelectorAll('.photo-complete-btn').forEach(function (btn) {
      if (btn.dataset.photoBound === '1') return;
      btn.dataset.photoBound = '1';
      btn.addEventListener('click', onPhotoButtonClick);
    });
  }

  function retryDeliverySummary() {
    if (!state.dailyOrderId) return;
    var orderId = state.dailyOrderId;
    setStatus('');
    // What the driver typed while the order was out stays: the lock is not put back on.
    if (!state.countTouched) beginSummaryWait();
    else setLoadState('loading');
    refreshRouteSession({ force: true }).then(function () {
      if (orderId !== state.dailyOrderId) return;
      loadDeliverySummary();
    }).catch(function (err) {
      if (orderId !== state.dailyOrderId) return;
      state.summaryReady = false;
      endSummaryWait(true, isConnectionError(err) ? '' : ((err && err.message) || ''));
    });
  }

  async function flagEmptyOrder() {
    if (state.submitting || !state.orderEmpty || !state.dailyOrderId) return;
    setSubmitting(true);
    setStatus(i18n('saving_delivery'), 'loading');
    try {
      await refreshRouteSession();
      var data = await fetchWithTimeout('complete_delivery.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=flag_empty_order&daily_order_id=' + encodeURIComponent(String(state.dailyOrderId))
      }, SAVE_FETCH_TIMEOUT_MS, function (response) {
        return readJsonResponse(response, i18n('could_not_complete_delivery'));
      });
      if (!data || !data.success || data.flagged !== true) {
        throw new Error((data && data.error) || i18n('could_not_complete_delivery'));
      }
      setSubmitting(false);
      var message = data.message || i18n('empty_order_flagged');
      if (window.DriverRoute && typeof window.DriverRoute.afterOfficeFlag === 'function') {
        window.DriverRoute.afterOfficeFlag(state.dailyOrderId, message);
      }
      closeModal();
    } catch (err) {
      setStatus(errorText(err, i18n('could_not_complete_delivery')), 'error');
      setSubmitting(false);
    }
  }

  function bind() {
    var modal = $('deliveryPhotoModal');
    if (!modal) return;

    bindPhotoButtons(document);

    $('deliveryPhotoModalClose').addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) {
      if (e.target === modal) closeModal();
    });
    var ordersToggle = $('deliveryOrdersToggle');
    if (ordersToggle) {
      ordersToggle.addEventListener('click', function (e) {
        e.preventDefault();
        toggleModalOrderDetails();
      });
    }
    $('deliveryCaptureBtn').addEventListener('click', function () {
      takePhotoNow();
    });
    $('deliveryRetakeBtn').addEventListener('click', retakeCapture);
    $('deliveryWizardPrimaryBtn').addEventListener('click', function () {
      if (state.submitting) return;
      var action = $('deliveryWizardPrimaryBtn').getAttribute('data-wizard-action') || '';
      if (action === 'save') {
        confirmDelivery(false);
      } else if (action === 'leave') {
        goToStep('leave');
        if (!state.preparing && !state.uploading) takePhotoNow();
      } else if (action === 'photo') {
        goToStep('photo');
        takePhotoNow();
      } else {
        takePhotoNow();
      }
    });
    var reviewBtn = $('deliveryWizardReviewBtn');
    if (reviewBtn) {
      reviewBtn.addEventListener('click', function () {
        if (state.submitting) return;
        openDeliveryAdjust();
        populateInvoicePreview();
      });
    }
    $('deliveryWizardBackBtn').addEventListener('click', function () {
      if (state.submitting) return;
      if (state.currentStep === 'invoice') returnToDeliveryEdit();
      else if (state.currentStep === 'leave') goToStep('delivery');
      else if (state.currentStep === 'delivery') goToStep('photo');
      else if (state.currentStep === 'photo') goToStep('arrive');
    });
    function skipPhotoStep() {
      if (state.submitting) return;
      var action = ($('deliveryWizardSkipBtn') && $('deliveryWizardSkipBtn').getAttribute('data-wizard-action')) || '';
      if (action === 'save' || state.currentStep === 'leave' || state.currentStep === 'delivery') {
        confirmDelivery(false);
        return;
      }
      if (state.secondPhoto && state.currentStep === 'photo') {
        cancelSecondPhoto();
        return;
      }
      chooseNoPhotoReason('other');
    }
    var secondPhotoBtn = $('deliverySecondPhotoBtn');
    if (secondPhotoBtn) secondPhotoBtn.addEventListener('click', function () { startSecondPhoto(); });
    var secondRetake = $('deliveryInlineRetake2');
    if (secondRetake) secondRetake.addEventListener('click', function () { startSecondPhoto({ retake: true }); });
    $('deliveryWizardSkipBtn').addEventListener('click', skipPhotoStep);
    var skipInlineBtn = $('deliverySkipPhotoInlineBtn');
    if (skipInlineBtn) skipInlineBtn.addEventListener('click', skipPhotoStep);
    var noPhotoPanel = $('deliveryNoPhotoReasons');
    if (noPhotoPanel) {
      noPhotoPanel.addEventListener('click', function (e) {
        var chip = e.target.closest('[data-proof-skip-reason]');
        if (chip) chooseNoPhotoReason(chip.getAttribute('data-proof-skip-reason'));
        if (e.target.closest('[data-no-photo-cancel]')) showNoPhotoReasons(false);
      });
    }
    var inlineRetake = $('deliveryInlineRetake');
    if (inlineRetake) {
      inlineRetake.addEventListener('click', function () {
        if (state.submitting || state.uploading) return;
        var saved = state.photos.filter(function (photo) {
          return String(photo.photo_type || '').toLowerCase() === 'before';
        });
        state.retakePhotoId = saved.length ? Number(saved[saved.length - 1].id) : null;
        state.explicitProofSkip = false;
        state.proofSkipReason = '';
        setProofState('');
        if ($('deliveryPhotoType')) $('deliveryPhotoType').value = 'Before';
        goToStep('photo');
      });
    }
    var totalsAdjust = $('deliveryTotalsAdjust');
    if (totalsAdjust) {
      totalsAdjust.addEventListener('click', function () {
        var details = $('deliveryAdjustDetails');
        if (!details) return;
        details.open = true;
        totalsAdjust.setAttribute('aria-expanded', 'true');
        var pieces = $('deliveryPiecesInput');
        if (!pieces) return;
        if (typeof pieces.focus === 'function') {
          try { pieces.focus({ preventScroll: true }); } catch (err) { pieces.focus(); }
        }
        scrollCaptureFieldIntoView(pieces);
      });
    }
    ['deliveryPiecesInput', 'deliveryCreditsInput', 'deliveryCashCollectedInput', 'deliveryPricePerPieceInput', 'deliveryCodOverrideReason'].forEach(function (id) {
      var field = $(id);
      if (!field) return;
      field.addEventListener('focus', function () {
        scrollCaptureFieldIntoView(field);
      });
    });
    var seeInvoice = $('deliverySeeInvoice');
    if (seeInvoice) {
      seeInvoice.addEventListener('click', function () {
        if (state.submitting || !state.summaryReady) return;
        if (!validateDeliveryInputs()) return;
        populateInvoicePreview();
      });
    }
    var cameraTip = $('deliveryCameraTip');
    if (cameraTip) {
      cameraTip.addEventListener('click', function (e) {
        if (!e.target.closest('[data-dismiss-tip]')) return;
        storageSet(CAMERA_TIP_KEY, '1');
        cameraTip.hidden = true;
      });
    }
    document.querySelectorAll('.delivery-wizard-step').forEach(function (stepBtn) {
      stepBtn.addEventListener('click', function () {
        if (state.submitting || state.photoMode === 'review') return;
        var target = stepBtn.getAttribute('data-step');
        if (!target || target === state.currentStep) return;
        goToStep(target);
      });
    });
    $('deliveryVarianceCancelBtn').addEventListener('click', hideVarianceConfirm);
    $('deliveryVarianceOkBtn').addEventListener('click', function () {
      if (typeof state.pendingVarianceConfirm === 'function') {
        state.pendingVarianceConfirm();
      }
    });
    $('deliveryInvoiceBackBtn').addEventListener('click', returnToDeliveryEdit);
    $('deliveryInvoiceConfirmBtn').addEventListener('click', function () {
      confirmDelivery(false);
    });
    $('deliveryInvoiceEditSavedBtn').addEventListener('click', function () {
      state.photoMode = 'capture';
      $('deliveryInvoiceEditSavedBtn').hidden = true;
      $('deliveryInvoiceActions').hidden = false;
      var wizardSteps = $('deliveryWizardSteps');
      var wizardActions = $('deliveryWizardActions');
      if (wizardSteps) wizardSteps.hidden = false;
      if (wizardActions) wizardActions.hidden = false;
      goToStep('delivery');
      updateDeliveryPreview();
    });
    $('deliveryPiecesInput').addEventListener('input', onDriverPiecesChange);
    var splitToggle = $('deliveryProductCountsToggle');
    if (splitToggle) {
      splitToggle.addEventListener('click', function () {
        state.splitOpen = !state.splitOpen;
        syncSplitUi();
      });
    }
    var splitReset = $('deliveryProductCountsReset');
    if (splitReset) {
      splitReset.addEventListener('click', function () {
        if (state.submitting) return;
        state.splitTyped = false;
        refreshSplitEstimate();
        updateDeliveryPreview();
        if (state.invoiceReady) populateInvoicePreview();
      });
    }
    var separatePanel = $('deliverySeparateCounts');
    if (separatePanel) {
      separatePanel.addEventListener('input', onSeparateCountChange);
      // A box left empty goes back to 0, so what the driver sees is what Save books.
      separatePanel.addEventListener('focusout', function (event) {
        var input = event.target;
        if (!input || !input.hasAttribute || !input.hasAttribute('data-separate-id')) return;
        if (String(input.value || '').trim() !== '') return;
        input.value = '0';
        onSeparateCountChange();
      });
      separatePanel.addEventListener('click', function (event) {
        var target = event.target && event.target.closest ? event.target : null;
        if (!target || state.submitting) return;
        var stepper = target.closest('[data-separate-step]');
        if (stepper) {
          if (stepper.disabled) return;
          stepSeparateCount(stepper.getAttribute('data-separate-target'), parseInt(stepper.getAttribute('data-separate-step'), 10) || 0);
          return;
        }
        var chip = target.closest('[data-separate-add]');
        if (!chip) return;
        // One tap adds one. The keyboard stays closed; − / + fix the count.
        var productId = String(chip.getAttribute('data-separate-add'));
        state.separateAdded[productId] = true;
        renderSeparateCounts();
        var field = separateInput(productId);
        if (field && bakeryParseDeliveryCount(field.value).value === 0) field.value = '1';
        onSeparateCountChange();
      });
    }
    var specialCountsPanel = $('deliverySpecialCounts');
    if (specialCountsPanel) {
      specialCountsPanel.addEventListener('input', function () {
        updateDeliveryPreview();
        if (state.invoiceReady) populateInvoicePreview();
      });
    }
    $('deliveryCreditsInput').addEventListener('input', onDriverCountChange);
    // A tap on a count selects the number in it, so typing replaces it
    // instead of turning 12 into 125.
    ['deliveryPiecesInput', 'deliveryCreditsInput'].forEach(function (id) {
      var countField = $(id);
      if (!countField) return;
      countField.addEventListener('focus', function () {
        if (countField.readOnly || countField.disabled) return;
        try { countField.select(); } catch (err) { /* ignore */ }
        // Again after the tap settles: iOS places the caret after the focus event.
        window.setTimeout(function () {
          try { countField.select(); } catch (err) { /* ignore */ }
        }, 0);
      });
    });
    var loadRetryBtn = $('deliveryLoadRetryBtn');
    if (loadRetryBtn) {
      loadRetryBtn.addEventListener('click', function () {
        if (state.submitting || state.summaryLoading) return;
        retryDeliverySummary();
      });
    }
    window.addEventListener('online', function () {
      if (state.summaryFailed && !state.submitting && deliveryModalIsOpen()) retryDeliverySummary();
    });
    var emptyAddBtn = $('deliveryEmptyAddBtn');
    if (emptyAddBtn) {
      emptyAddBtn.addEventListener('click', function () {
        if (state.submitting || state.uploading || state.preparing) return;
        var orderId = state.dailyOrderId;
        closeModal();
        // Closing takes this layer's Back entry off; open the sheet after that settles.
        window.setTimeout(function () {
          if (window.DriverRoute && typeof window.DriverRoute.openStopQuantities === 'function') {
            window.DriverRoute.openStopQuantities(orderId);
          }
        }, 120);
      });
    }
    function onPricePerPieceInput() {
      var value = readPricePerPieceInput();
      state.pricePerPieceOverride = value;
      syncPricePerPieceInputs(value);
      updateDeliveryPreview();
      if (state.invoiceReady) {
        populateInvoicePreview();
      }
    }
    var priceInput = $('deliveryPricePerPieceInput');
    if (priceInput) priceInput.addEventListener('input', onPricePerPieceInput);
    var invoicePriceInput = $('deliveryInvoicePriceInput');
    if (invoicePriceInput) invoicePriceInput.addEventListener('input', onPricePerPieceInput);
    var cashInput = $('deliveryCashCollectedInput');
    if (cashInput) {
      cashInput.addEventListener('input', function () {
        cashInput.dataset.userEdited = '1';
      });
    }
    var countList = $('deliveryProductCountList');
    if (countList) {
      countList.addEventListener('input', function (event) {
        state.countTouched = true;
        if (!state.orderEmpty) {
          // A product typed by hand: these are the driver's counts now, and the total follows them.
          state.splitTyped = true;
          countList.querySelectorAll('.delivery-product-count.is-estimate').forEach(function (row) {
            row.classList.remove('is-estimate');
          });
        }
        syncEmptyOrderPiecesFromLines();
        onDriverCountChange();
        syncSplitUi();
      });
      countList.addEventListener('focusin', function (event) {
        var rowInput = event.target;
        if (!rowInput || rowInput.tagName !== 'INPUT') return;
        window.setTimeout(function () {
          try { rowInput.select(); } catch (err) { /* ignore */ }
        }, 0);
      });
    }
    var flagEmptyBtn = $('deliveryFlagEmptyBtn');
    if (flagEmptyBtn) {
      flagEmptyBtn.addEventListener('click', function () {
        flagEmptyOrder();
      });
    }
    document.querySelectorAll('.quantity-stepper-btn').forEach(function (button) {
      button.addEventListener('click', function () {
        var input = $(button.getAttribute('data-quantity-target'));
        if (!input || input.disabled || input.readOnly) return;
        var next = Math.max(0, (parseInt(input.value, 10) || 0) + parseInt(button.getAttribute('data-quantity-step') || '0', 10));
        input.value = next;
        if (input.id === 'deliveryPiecesInput') {
          onDriverPiecesChange();
        } else {
          onDriverCountChange();
        }
      });
    });
    $('deliveryFileInput').addEventListener('change', onFileChosen);
    $('deliveryGalleryInput').addEventListener('change', onFileChosen);
    $('deliveryPhotoType').addEventListener('change', function () {
      updatePhotoWorkflowUi(false);
    });
    $('deliveryFilePickerBtn').addEventListener('click', function () {
      var pickerModal = $('deliveryPhotoModal');
      var alreadyNative = !!(pickerModal && (pickerModal.classList.contains('native-camera-mode') || pickerModal.classList.contains('camera-unavailable')));
      // Choosing the phone camera from the in-app viewfinder is remembered until switched back.
      if (!alreadyNative && inlineCameraSupported()) {
        storageSet(CAMERA_PREF_KEY, 'phone');
        useNativeCamera();
      }
      openNativeCameraPicker();
    });
    var inAppCameraBtn = $('deliveryInAppCameraBtn');
    if (inAppCameraBtn) {
      inAppCameraBtn.addEventListener('click', function () {
        storageSet(CAMERA_PREF_KEY, 'inapp');
        showLivePreview();
        beginPhotoCapture();
      });
    }
    var inlineTakePhotoBtn = $('deliveryInlineTakePhotoBtn');
    if (inlineTakePhotoBtn) {
      inlineTakePhotoBtn.addEventListener('click', function () {
        state.secondPhoto = false;
        state.retakePhotoId = null;
        var typeSelect = $('deliveryPhotoType');
        if (typeSelect) typeSelect.value = 'Before';
        if (phoneCameraPreferred() || !inlineCameraSupported()) {
          useNativeCamera();
          openNativeCameraPicker();
        } else {
          goToStep('photo');
        }
      });
    }
    $('deliveryGalleryPickerBtn').addEventListener('click', function () {
      $('deliveryGalleryInput').click();
    });
    $('deliveryReviewActivateCameraBtn').addEventListener('click', function () {
      showReviewCameraControls();
      var frame = $('deliveryCameraFrame');
      if (frame && frame.scrollIntoView && !usesCompactCapture()) {
        frame.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
      if (!inlineCameraAvailable()) {
        useNativeCamera();
        openNativeCameraPicker();
      } else {
        startCamera();
      }
    });

    var grid = $('deliveryPhotosGrid');
    if (grid) {
      grid.addEventListener('click', onGalleryClick);
    }

    var viewer = $('deliveryPhotoViewer');
    if (viewer) {
      $('deliveryPhotoViewerClose').addEventListener('click', closeViewer);
      viewer.addEventListener('click', function (e) {
        if (e.target === viewer) closeViewer();
      });
      $('deliveryViewerRemoveBtn').addEventListener('click', function () {
        if (state.viewingPhotoId) removePhotoFlow(state.viewingPhotoId);
      });
      $('deliveryViewerRetakeBtn').addEventListener('click', function () {
        if (state.viewingPhotoId) retakePhotoFlow(state.viewingPhotoId);
      });
    }

    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      if (viewer && viewer.style.display === 'flex') {
        closeViewer();
        return;
      }
      if (modal.style.display === 'flex') {
        closeModal();
      }
    });
  }

  // A route can be open for many hours between stops. Refresh the authenticated
  // session while the page is visible so a valid driver is not interrupted at
  // the moment they need to save a quantity.
  function keepRouteSessionAlive() {
    if (document.visibilityState && document.visibilityState !== 'visible') return;
    refreshRouteSession().catch(function () {});
  }

  function deliveryModalIsOpen() {
    var modal = $('deliveryPhotoModal');
    return !!modal && modal.getAttribute('aria-hidden') === 'false';
  }

  document.addEventListener('bakery:store-photo-saved', function (ev) {
    var detail = ev && ev.detail ? ev.detail : {};
    invalidateStopPhotos(detail.dailyOrderId, detail.customerId);
    if (state.customerId && String(detail.customerId || '') === String(state.customerId) && deliveryModalIsOpen()) {
      loadPhotos();
    }
  });
  window.addEventListener('bakery-outbox', function (event) {
    var detail = (event && event.detail) || {};
    if (detail.status !== 'synced' || detail.kind !== 'photo') return;
    invalidateStopPhotos(detail.dailyOrderId, detail.customerId);
    if (deliveryModalIsOpen() && state.dailyOrderId && String(detail.dailyOrderId || '') === String(state.dailyOrderId)) {
      loadPhotos();
    }
  });

  window.bakeryParseDeliveryCount = bakeryParseDeliveryCount;
  window.bakeryCreditsBackSuffix = bakeryCreditsBackSuffix;
  window.DriverDelivery = {
    bindPhotoButtons: bindPhotoButtons,
    openModal: openModal,
    openReviewAddPhoto: openReviewAddPhoto,
    closeModal: closeModal,
    isOpen: deliveryModalIsOpen,
    isBusy: function () {
      return !!(state.uploading || state.preparing || state.submitting);
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }
  setInterval(keepRouteSessionAlive, 4 * 60 * 1000);
  document.addEventListener('visibilitychange', keepRouteSessionAlive);
  // Native phone cameras background the browser on many devices. Refresh as soon
  // as it resumes, before the driver continues the photo-to-invoice workflow.
  window.addEventListener('focus', keepRouteSessionAlive);
  window.addEventListener('pageshow', keepRouteSessionAlive);
  // Returning from the OS camera or keyboard can shrink the visual viewport.
  // Re-sync locked height so Take / Library / Skip stay on-screen.
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', syncPhotoModalViewportHeight);
  }
  window.addEventListener('resize', syncPhotoModalViewportHeight);
})();
