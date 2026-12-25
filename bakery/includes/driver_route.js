(function () {
    var di = window.__DRIVER_PAGE_I18N__ || {};

    function bakerySweepConfirmBody(stop, requestId, proofReason) {
        var body = 'action=confirm_delivery'
            + '&daily_order_id=' + encodeURIComponent(String(stop.dailyOrderId))
            + '&delivered_pieces=' + encodeURIComponent(String(stop.pieces))
            + '&credits_taken_back=0';
        if (stop.sendCash) {
            body += '&amount_collected=' + encodeURIComponent(String(stop.total));
        }
        if (!stop.hasProof) {
            body += '&proof_skip=1&proof_skip_reason=' + encodeURIComponent(String(proofReason || ''));
        }
        if (requestId) {
            body += '&client_request_id=' + encodeURIComponent(String(requestId));
        }
        return body;
    }

    function bakerySweepFailBody(stop, reason, note, csrf) {
        var body = 'action=report_failed_stop'
            + '&daily_order_id=' + encodeURIComponent(String(stop.dailyOrderId))
            + '&assignment_id=' + encodeURIComponent(String(stop.assignmentId || ''))
            + '&reason_code=' + encodeURIComponent(String(reason || ''))
            + '&manager_note=' + encodeURIComponent(String(note || ''));
        if (csrf) {
            body += '&csrf_token=' + encodeURIComponent(String(csrf));
        }
        return body;
    }

    // One deliberate tap, one request. A missing reason posts nothing.
    function bakerySweepPlanTap(action, stop, reason, note) {
        if (!stop || !stop.dailyOrderId) return { posts: 0 };
        if (action === 'delivered') {
            if (!stop.hasProof && !reason) return { posts: 0, needs: 'proof' };
            return { posts: 1, body: bakerySweepConfirmBody(stop, 'req', reason) };
        }
        if (action === 'not_delivered') {
            if (!reason) return { posts: 0, needs: 'reason' };
            if (reason === 'other' && !String(note || '').trim()) return { posts: 0, needs: 'note' };
            var officeNote = String(note || '').trim();
            if (!officeNote) officeNote = String(stop.reasonLabel || reason);
            return { posts: 1, body: bakerySweepFailBody(stop, reason, officeNote, '') };
        }
        return { posts: 0 };
    }

    function bakerySweepReminderDue(routeDate, today, nowHour, reminderHour) {
        if (!routeDate || routeDate !== today) return false;
        return Number(nowHour) >= Number(reminderHour);
    }

    window.bakerySweepConfirmBody = bakerySweepConfirmBody;
    window.bakerySweepFailBody = bakerySweepFailBody;
    window.bakerySweepPlanTap = bakerySweepPlanTap;
    window.bakerySweepReminderDue = bakerySweepReminderDue;
    var boot = window.__DRIVER_ROUTE_BOOT__ || {};

    // A one-bar connection can hold a request open for minutes without
    // failing. The limit lets the driver try again instead of waiting on a
    // frozen button. Old WebViews without AbortController still stop waiting;
    // their request is left to finish on its own.
    var ROUTE_FETCH_TIMEOUT_MS = 20000;

    function routeFetchJson(url, options, ms) {
        return routeFetchTimed(url, options, function (response) {
            return response.json().then(function (data) {
                return { response: response, data: data };
            }, function () {
                return { response: response, data: null };
            });
        }, ms);
    }

    // The same wait limit for any request: read(response) reads the body, and
    // the limit covers the body as well as the headers.
    function routeFetchTimed(url, options, read, ms) {
        options = options || {};
        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        if (controller) options.signal = controller.signal;
        var timer = null;
        var work = fetch(url, options).then(function (response) {
            return read(response);
        });
        var waitMs = ms || ROUTE_FETCH_TIMEOUT_MS;
        var startedAt = Date.now();
        var limit = new Promise(function (resolve, reject) {
            timer = setTimeout(function () {
                // A browser timer never fires early. One that does (a stubbed
                // setTimeout that runs at once) is not a real wait.
                if (Date.now() - startedAt < waitMs / 2) return;
                if (controller) {
                    try { controller.abort(); } catch (abortErr) { /* already done */ }
                }
                var timeoutErr = new Error(di.connection_slow || di.request_failed || '');
                timeoutErr.name = 'AbortError';
                timeoutErr.isNetworkError = true;
                reject(timeoutErr);
            }, waitMs);
        });
        return Promise.race([work, limit]).then(function (result) {
            clearTimeout(timer);
            return result;
        }, function (err) {
            clearTimeout(timer);
            throw err;
        });
    }

    // fetch() rejects with a TypeError when the phone has no signal, and with
    // an AbortError when the wait limit cut the request off.
    function isRouteConnectionError(err) {
        if (!err) return false;
        if (err.isNetworkError === true || err.name === 'TypeError' || err.name === 'AbortError') return true;
        return /failed to fetch|load failed|networkerror|network request failed/i.test(String(err.message || ''));
    }

    // The browser's own network text ("Failed to fetch") is English and tells
    // a driver nothing. Show the page's own sentence instead.
    function routeErrorText(err, fallback) {
        if (isRouteConnectionError(err)) {
            return di.connection_slow || fallback || di.request_failed || '';
        }
        return (err && err.message) || fallback || di.request_failed || '';
    }

    var DRIVER_MONTHS_ES = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    var DRIVER_MONTHS_EN = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var DRIVER_MONTHS_SHORT_ES = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    var DRIVER_MONTHS_SHORT_EN = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DRIVER_WEEKDAYS_ES = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    function bakeryFormatDriverDate(iso, style) {
        var match = String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);
        if (!match) return '';
        var year = Number(match[1]);
        var month = Number(match[2]);
        var day = Number(match[3]);
        if (month < 1 || month > 12 || day < 1 || day > 31) return '';
        var locale = window.__BAKERY_LOCALE__ || boot.locale || 'en';
        var es = locale === 'es';
        var utc = new Date(Date.UTC(year, month - 1, day));
        if (es) {
            if (style === 'compact') return String(day) + ' ' + DRIVER_MONTHS_SHORT_ES[month];
            return DRIVER_WEEKDAYS_ES[utc.getUTCDay()] + ' ' + String(day) + ' de ' + DRIVER_MONTHS_ES[month];
        }
        if (style === 'compact') return DRIVER_MONTHS_SHORT_EN[month] + ' ' + String(day);
        return DRIVER_MONTHS_EN[month] + ' ' + String(day);
    }
    window.bakeryFormatDriverDate = bakeryFormatDriverDate;

    function cleanInvalidRouteParams() {
        if (!boot.invalidDate && !boot.missingStop) return;
        if (!window.history || typeof window.history.replaceState !== 'function') return;
        var params = new URLSearchParams(window.location.search);
        if (boot.invalidDate) params.delete('date');
        if (boot.missingStop) {
            params.delete('open_stop');
            params.delete('daily_order_id');
            params.delete('view_orders');
        }
        var qs = params.toString();
        window.history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : '') + window.location.hash);
    }

    function closeDriverSheetsForOrientation() {
        document.querySelectorAll('details[open]').forEach(function (el) {
            if (el.classList.contains('bakery-nav__more')
                || el.id === 'routeDateDisclosure'
                || el.classList.contains('pan-carry-menu')
                || el.classList.contains('next-stop-more')) {
                el.open = false;
            }
        });
        document.body.classList.remove('route-date-sheet-open');
        var failModal = document.getElementById('failStopModal');
        if (failModal && !failModal.hidden && typeof closeFailStopModal === 'function') closeFailStopModal();
        var skipModal = document.getElementById('skipStopModal');
        if (skipModal && !skipModal.hidden && typeof closeSkipStopModal === 'function') closeSkipStopModal();
        var delivery = window.DriverDelivery;
        if (delivery && typeof delivery.isBusy === 'function' && !delivery.isBusy() && typeof delivery.closeModal === 'function') {
            delivery.closeModal();
        }
    }

    function bindOrientationChrome() {
        var coarseShort = null;
        try {
            coarseShort = window.matchMedia('(pointer: coarse) and (max-height: 499px)');
        } catch (err) {
            coarseShort = null;
        }
        function syncCoarseShort() {
            var on = !!(coarseShort && coarseShort.matches);
            document.documentElement.classList.toggle('driver-coarse-short', on);
        }
        syncCoarseShort();
        if (coarseShort && typeof coarseShort.addEventListener === 'function') {
            coarseShort.addEventListener('change', syncCoarseShort);
        }
        window.addEventListener('orientationchange', function () {
            closeDriverSheetsForOrientation();
            syncCoarseShort();
        });
    }

    function applyDriverDates() {
        var iso = boot.routeDate || '';
        document.querySelectorAll('[data-driver-date]').forEach(function (el) {
            var elIso = el.getAttribute('data-driver-date-iso') || iso;
            var text = bakeryFormatDriverDate(elIso, el.getAttribute('data-driver-date') || 'weekday');
            if (text) el.textContent = text;
        });
        if (!iso) return;
        var header = document.querySelector('.route-day-nav-date');
        if (header) header.textContent = bakeryFormatDriverDate(iso, 'weekday');
        var chip = document.querySelector('.now-strip-date strong');
        if (chip) chip.textContent = bakeryFormatDriverDate(iso, 'compact');
    }
    function mapsDirectionsUrl(address, lat, lng) {
        var q = '';
        var nlat = Number(lat);
        var nlng = Number(lng);
        if (Number.isFinite(nlat) && Number.isFinite(nlng)
            && nlat >= -90 && nlat <= 90
            && nlng >= -180 && nlng <= 180
            && !(nlat === 0 && nlng === 0)) {
            q = encodeURIComponent(nlat + ',' + nlng);
        } else if (address) {
            q = encodeURIComponent(address);
        }
        if (!q) return '';
        if (preferredMapsApp() === 'apple') {
            return 'https://maps.apple.com/?daddr=' + q + '&dirflg=d';
        }
        return 'https://www.google.com/maps/dir/?api=1&destination=' + q + '&travelmode=driving';
    }

    function applyNavigateLinks(root) {
        (root || document).querySelectorAll('.js-navigate-link[data-address]').forEach(function (link) {
            var url = mapsDirectionsUrl(
                link.getAttribute('data-address') || '',
                link.getAttribute('data-lat'),
                link.getAttribute('data-lng')
            );
            if (url) link.setAttribute('href', url);
        });
    }

    function phoneHref(phone) {
        var digits = String(phone || '').replace(/\D+/g, '');
        return digits ? 'tel:' + digits : '';
    }

    function escapeHtml(str) {
        return window.BakeryUI.escapeHtml(str);
    }

    function actionIcon(name) {
        var common = ' class="route-action-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"';
        if (name === 'photo') {
            return '<svg' + common + '><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path><circle cx="12" cy="13" r="4" fill="none" stroke="currentColor" stroke-width="2"></circle></svg>';
        }
        if (name === 'navigate') {
            return '<svg' + common + '><path d="M12 2l7 19-7-4-7 4 7-19z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"></path></svg>';
        }
        if (name === 'amounts') {
            return '<svg' + common + '><path d="M4 6h16M4 12h16M4 18h10" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path></svg>';
        }
        return '<svg' + common + '><path d="M12 3l10 18H2L12 3z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"></path><path d="M12 9v5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path><circle cx="12" cy="17" r="1" fill="currentColor"></circle></svg>';
    }

    function actionLabel(icon, text) {
        return actionIcon(icon) + '<span class="route-action-label">' + escapeHtml(text) + '</span>';
    }

    function openStopDeliveryFromEl(stop, opts) {
        opts = opts || {};
        if (document.body.classList.contains('route-adjust-open')) {
            return false;
        }
        if (!stop || !window.DriverDelivery || typeof window.DriverDelivery.openModal !== 'function') {
            return false;
        }
        var status = stop.getAttribute('data-status') || '';
        if (status === 'cancelled') {
            return false;
        }
        var photoBtn = stop.querySelector('.photo-complete-btn');
        var root = document.getElementById('driverRouteRoot');
        var dailyOrderId = parseInt(stop.getAttribute('data-daily-order-id') || '0', 10);
        if (!dailyOrderId) {
            return false;
        }
        window.DriverDelivery.openModal({
            driverId: parseInt(
                (photoBtn && photoBtn.getAttribute('data-driver-id')) ||
                (root && root.getAttribute('data-driver-id')) ||
                '0',
                10
            ),
            driverName:
                (photoBtn && photoBtn.getAttribute('data-driver-name')) ||
                (root && root.getAttribute('data-driver-name')) ||
                '',
            customerId: parseInt(stop.getAttribute('data-customer-id') || '0', 10),
            dailyOrderId: dailyOrderId,
            customerName: stop.getAttribute('data-customer-name') || '',
            address: stop.getAttribute('data-address') || '',
            date:
                (photoBtn && photoBtn.getAttribute('data-date')) ||
                (root && root.getAttribute('data-date')) ||
                '',
            assignmentId: parseInt(
                (photoBtn && photoBtn.getAttribute('data-assignment-id')) ||
                stop.getAttribute('data-assignment-id') ||
                '0',
                10
            ) || 0,
            photoMode:
                (photoBtn && photoBtn.getAttribute('data-photo-mode')) ||
                (status === 'delivered' ? 'review' : 'capture'),
            expandOrders: !!opts.expandOrders,
            autoOpenCamera: !!opts.autoOpenCamera,
            startStep: opts.startStep || ''
        });
        return true;
    }

    function findStopByOrderId(orderId) {
        var selector = '[data-daily-order-id="' + String(orderId) + '"]';
        return document.querySelector('#stopList .stop-item' + selector)
            || document.querySelector('#pastStopsList .stop-item' + selector)
            || document.querySelector('#routePrepList .route-prep-stop' + selector);
    }

    function clearStopDeepLink(params) {
        params.delete('open_stop');
        params.delete('view_orders');
        params.delete('daily_order_id');
        var qs = params.toString();
        if (window.history && typeof window.history.replaceState === 'function') {
            window.history.replaceState(null, '', window.location.pathname + (qs ? '?' + qs : '') + window.location.hash);
        }
    }

    function openHeroOrders(dailyOrderId) {
        var wrap = document.getElementById('nextStopOrderDetails');
        var toggle = document.getElementById('nextStopDetailsToggle');
        if (!wrap) return;
        wrap.style.display = 'none';
        if (toggle) toggle.setAttribute('aria-expanded', 'true');
        loadOrderDetails(wrap, dailyOrderId);
    }

    function tryOpenStopFromUrl() {
        var params = new URLSearchParams(window.location.search);
        if (params.get('open_stop') !== '1') {
            return;
        }
        var orderId = parseInt(params.get('daily_order_id') || '0', 10);
        if (!orderId) {
            return;
        }
        var expandOrders = params.get('view_orders') === '1';
        var stop = findStopByOrderId(orderId);
        if (!stop || (stop.getAttribute('data-status') || '') === 'cancelled') {
            return;
        }
        var opened = false;
        if (stop.classList.contains('route-prep-stop')) {
            if (stop.scrollIntoView) stop.scrollIntoView({ block: 'center' });
            if (expandOrders) {
                var prepWrap = stop.querySelector('.order-details-container');
                if (prepWrap) loadOrderDetails(prepWrap, orderId);
            }
            opened = true;
        } else if (stop.closest('#stopList')) {
            renderNextStop(stop);
            setRouteView('now');
            if (expandOrders) openHeroOrders(orderId);
            var card = document.getElementById('nextStopCard');
            if (card && card.scrollIntoView) card.scrollIntoView({ block: 'start' });
            opened = true;
        } else if (openStopDeliveryFromEl(stop, { expandOrders: expandOrders, autoOpenCamera: false })) {
            opened = true;
        }
        if (opened) clearStopDeepLink(params);
    }

    function loadOrderDetails(container, dailyOrderId) {
        var loadingDiv = container.querySelector('.order-details-loading');
        var contentDiv = container.querySelector('.order-details-content');
        if (container.style.display === 'block') {
            container.style.display = 'none';
            return;
        }
        container.style.display = 'block';
        if (loadingDiv) loadingDiv.style.display = 'block';
        if (contentDiv) {
            contentDiv.style.display = 'none';
            contentDiv.innerHTML = '';
        }

        routeFetchJson('get_customer_order_details.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'daily_order_id=' + encodeURIComponent(String(dailyOrderId || 0))
        })
            .then(function (result) {
                var data = result.data;
                if (loadingDiv) loadingDiv.style.display = 'none';
                if (!contentDiv) return;
                contentDiv.style.display = 'block';
                if (!data || !data.success) {
                    var err = (data && (data.error || data.message)) || di.order_details_error;
                    contentDiv.innerHTML = '<div class="no-products">' + escapeHtml(err) + '</div>';
                    return;
                }
                if (data.html) {
                    contentDiv.innerHTML = data.html;
                    return;
                }
                displayInlineOrderDetails(contentDiv, data.products || []);
            })
            .catch(function () {
                if (loadingDiv) loadingDiv.style.display = 'none';
                if (contentDiv) {
                    contentDiv.style.display = 'block';
                    contentDiv.innerHTML = '<div class="no-products">' + escapeHtml(di.order_details_load_error) + '</div>';
                }
            });
    }

    function displayInlineOrderDetails(container, products) {
        if (!products || !products.length) {
            container.innerHTML = '<div class="no-products">' + escapeHtml(di.no_products_found) + '</div>';
            return;
        }
        var html = '<div class="product-groups">';
        products.forEach(function (product) {
            var totalPrice = product.line_total
                ? parseFloat(product.line_total).toFixed(2)
                : (product.quantity * product.unit_price).toFixed(2);
            html +=
                '<div class="product-item">' +
                '<div class="product-details">' +
                '<div class="product-name">' + escapeHtml(product.product_name || di.unknown_product) + '</div>' +
                '<div class="product-meta">' +
                escapeHtml(product.product_line || product.product_line_name || di.other) +
                ' · ' +
                escapeHtml(product.dough_type || product.dough_type_name || di.standard) +
                '</div></div>' +
                '<div class="product-info">' +
                '<span class="quantity">×' + escapeHtml(String(product.quantity || 0)) + '</span>' +
                '<span class="total-price">$' + totalPrice + '</span>' +
                '</div></div>';
        });
        html += '</div>';
        container.innerHTML = html;
    }

    function paintVisibleStopNumbers() {
        var n = 0;
        getActiveStops().forEach(function (el) {
            n += 1;
            el.setAttribute('data-visible-number', String(n));
            var badge = el.querySelector('.stop-item-order');
            if (badge) badge.textContent = '#' + n;
        });
    }

    function getActiveStops() {
        return Array.prototype.slice.call(document.querySelectorAll('#stopList .stop-item')).filter(function (el) {
            var status = el.getAttribute('data-status') || '';
            return status !== 'delivered' && status !== 'cancelled' && status !== 'failed' && status !== 'office_flag';
        });
    }

    function parseStopLines(stopEl) {
        try {
            var raw = JSON.parse(stopEl.getAttribute('data-lines') || '[]');
            return Array.isArray(raw) ? raw : [];
        } catch (err) {
            return [];
        }
    }

    function fillTemplate(template, vars) {
        var out = String(template || '');
        Object.keys(vars || {}).forEach(function (key) {
            out = out.split(':' + key).join(String(vars[key]));
            out = out.split('__' + key.toUpperCase() + '__').join(String(vars[key]));
        });
        return out;
    }

    function photoButtonAttrs(stopEl) {
        var root = document.getElementById('driverRouteRoot');
        return ' data-driver-id="' + escapeHtml(root ? root.getAttribute('data-driver-id') : '0') + '"' +
            ' data-driver-name="' + escapeHtml(root ? root.getAttribute('data-driver-name') || '' : '') + '"' +
            ' data-customer-id="' + escapeHtml(stopEl.getAttribute('data-customer-id') || '0') + '"' +
            ' data-daily-order-id="' + escapeHtml(stopEl.getAttribute('data-daily-order-id') || '0') + '"' +
            ' data-assignment-id="' + escapeHtml(stopEl.getAttribute('data-assignment-id') || '0') + '"' +
            ' data-customer-name="' + escapeHtml(stopEl.getAttribute('data-customer-name') || '') + '"' +
            ' data-address="' + escapeHtml(stopEl.getAttribute('data-address') || '') + '"' +
            ' data-date="' + escapeHtml(root ? root.getAttribute('data-date') || '' : '') + '"';
    }

    function problemButtonAttrs(stopEl) {
        return ' data-daily-order-id="' + escapeHtml(stopEl.getAttribute('data-daily-order-id') || '0') + '"' +
            ' data-assignment-id="' + escapeHtml(stopEl.getAttribute('data-assignment-id') || '0') + '"' +
            ' data-customer-name="' + escapeHtml(stopEl.getAttribute('data-customer-name') || '') + '"';
    }

    function navigateLink(className, stopEl, label) {
        var address = stopEl.getAttribute('data-address') || '';
        var lat = stopEl.getAttribute('data-lat') || '';
        var lng = stopEl.getAttribute('data-lng') || '';
        var maps = mapsDirectionsUrl(address, lat, lng);
        if (!maps) return '';
        return '<a class="' + className + ' js-navigate-link" href="' + escapeHtml(maps) +
            '" data-address="' + escapeHtml(address) +
            '" data-lat="' + escapeHtml(lat) +
            '" data-lng="' + escapeHtml(lng) +
            '" target="_blank" rel="noopener" aria-label="' + escapeHtml(label) + '">' + actionLabel('navigate', label) + '</a>';
    }

    var NOW_LINE_LIMIT = 6;
    var nowLinesExpandedFor = '';

    // totalText ("185 pieces ordered") rides on the "+N more" row when there
    // is one, so the Problem button stays above the dock at large text sizes.
    function renderNowLines(stopEl, totalText) {
        var totalP = totalText ? '<p class="now-lines-total">' + escapeHtml(totalText) + '</p>' : '';
        var lines = parseStopLines(stopEl);
        if (!lines.length) return totalP;
        var stopId = stopEl.getAttribute('data-daily-order-id') || '';
        var showAll = nowLinesExpandedFor === stopId;
        var shown = showAll ? lines : lines.slice(0, NOW_LINE_LIMIT);
        var html = '<ul class="now-lines">' + shown.map(function (line) {
            return '<li><span class="now-line-qty">' + escapeHtml(String(line[1])) + '</span><span class="now-line-name">' + escapeHtml(String(line[0])) + '</span></li>';
        }).join('');
        if (!showAll && lines.length > NOW_LINE_LIMIT) {
            html += '<li class="now-lines-more"><button type="button" class="now-lines-more-btn">' +
                escapeHtml(fillTemplate(di.lines_more || '+:count more', { count: lines.length - NOW_LINE_LIMIT })) +
                '</button>' +
                (totalText ? '<span class="now-lines-total">' + escapeHtml(totalText) + '</span>' : '') +
                '</li>';
            return html + '</ul>';
        }
        return html + '</ul>' + totalP;
    }

    function syncCloseoutBar(routeDone) {
        var bar = document.getElementById('driverCloseoutBar');
        if (!bar) return;
        var root = document.getElementById('driverRouteRoot');
        var total = root ? parseInt(root.getAttribute('data-total') || '0', 10) : 0;
        var show = routeDone && total > 0;
        bar.hidden = !show;
        document.body.classList.toggle('driver-closeout-ready', show);
    }

    function renderPhoto2Pending() {
        var list = document.getElementById('photo2PendingList');
        if (!list) return;
        var pending = document.querySelectorAll('.stop-item[data-status="delivered"][data-has-after="0"]');
        var html = '';
        Array.prototype.forEach.call(pending, function (stopEl) {
            var name = stopEl.getAttribute('data-customer-name') || '';
            html += '<li><button type="button" class="photo2-pending-chip photo-complete-btn" data-photo-mode="review" data-photo2-pending="1"' +
                photoButtonAttrs(stopEl) + '>' + escapeHtml(name) + ': ' + escapeHtml(di.photo2_pending || 'Photo 2 pending') + '</button></li>';
        });
        list.innerHTML = html;
        if (window.DriverDelivery && typeof window.DriverDelivery.bindPhotoButtons === 'function') {
            window.DriverDelivery.bindPhotoButtons(list);
        }
    }

    function renderNextStop(stopEl) {
        var card = document.getElementById('nextStopCard');
        var done = document.getElementById('routeDoneBanner');
        var stickyDock = document.getElementById('routeStickyDock');
        var stickyInner = document.getElementById('routeStickyDockInner');
        if (!card) return;

        if (!stopEl) {
            card.hidden = true;
            card.innerHTML = '';
            if (done) done.hidden = false;
            if (stickyDock) {
                stickyDock.hidden = true;
                stickyDock.setAttribute('aria-hidden', 'true');
            }
            if (stickyInner) stickyInner.innerHTML = '';
            document.body.classList.remove('route-has-sticky-dock');
            syncCloseoutBar(true);
            return;
        }
        syncCloseoutBar(false);
        if (done) done.hidden = true;
        card.hidden = false;

        var name = stopEl.getAttribute('data-customer-name') || '';
        var address = stopEl.getAttribute('data-address') || '';
        var phone = stopEl.getAttribute('data-phone') || '';
        var routeOrder = stopEl.getAttribute('data-visible-number') || '';
        if (!routeOrder) {
            var activeNow = getActiveStops();
            var visibleIndex = activeNow.indexOf(stopEl);
            if (visibleIndex >= 0) routeOrder = String(visibleIndex + 1);
        }
        var orderedPieces = parseInt(stopEl.getAttribute('data-ordered-pieces') || '0', 10);
        var stopNotes = stopEl.getAttribute('data-stop-notes') || '';
        var windowLabel = stopEl.getAttribute('data-receiving-hours') || stopEl.getAttribute('data-scheduled-time') || '';
        var status = stopEl.getAttribute('data-status') || 'pending';
        var tel = phoneHref(phone);
        var statusLabel = di['status_' + status] || status;
        var active = getActiveStops();
        var isFirst = active[0] === stopEl;

        card.setAttribute('data-daily-order-id', stopEl.getAttribute('data-daily-order-id') || '0');
        card.setAttribute('data-assignment-id', stopEl.getAttribute('data-assignment-id') || '0');
        card.setAttribute('data-customer-name', stopEl.getAttribute('data-customer-name') || '');
        card.innerHTML =
            '<div class="now-card-head">' +
            '<p class="next-stop-eyebrow"><span>' + escapeHtml(di.next_stop) +
            (routeOrder ? ' · #' + escapeHtml(routeOrder) : '') + '</span>' +
            (windowLabel ? '<span class="now-window-chip">' + escapeHtml(windowLabel) + '</span>' : '') +
            (status !== 'pending' ? '<span class="status-badge status-badge--' + escapeHtml(status) + '" id="nextStopStatus">' + escapeHtml(statusLabel) + '</span>' : '') +
            '</p>' +
            '<h2 class="next-stop-store">' + escapeHtml(name) + '</h2>' +
            '<p class="next-stop-address">' + escapeHtml(address || di.no_address) + '</p>' +
            (tel ? '<a class="next-stop-phone" href="' + tel + '">' + escapeHtml(di.call_store || phone) + '</a>' : '') +
            '</div>' +
            renderNowLines(stopEl, orderedPieces > 0 ? String(di.pieces_ordered || '').replace('__COUNT__', String(orderedPieces)) : '') +
            (stopNotes
                ? '<button type="button" class="next-stop-notes is-clamped" id="nextStopNotes" aria-expanded="false"><strong>' +
                  escapeHtml(di.delivery_notes) + '</strong> <span>' + escapeHtml(stopNotes) + '</span></button>'
                : '') +
            (!isFirst && active.length > 1
                ? '<p class="now-not-first"><button type="button" class="stop-go-next" data-daily-order-id="' +
                  escapeHtml(stopEl.getAttribute('data-daily-order-id') || '0') + '">' + escapeHtml(di.make_next) + '</button></p>'
                : '') +
            '<div class="next-stop-actions">' +
            '<button type="button" class="route-btn route-btn--photo photo-complete-btn" data-start-step="arrive" aria-label="' + escapeHtml(di.im_here || di.photo) + '"' + photoButtonAttrs(stopEl) + '>' + actionLabel('photo', di.im_here || di.photo || 'Photo') + '</button>' +
            navigateLink('route-btn route-btn--navigate', stopEl, di.navigate || di.directions || 'Navigate') +
            '<button type="button" class="route-btn route-btn--problem stop-problem-btn" aria-label="' + escapeHtml(di.problem || 'Problem') + '"' + problemButtonAttrs(stopEl) + '>' + actionLabel('problem', di.problem || 'Problem') + '</button>' +
            '</div>' +
            '<button type="button" class="next-stop-details-toggle" id="nextStopDetailsToggle" data-daily-order-id="' +
            escapeHtml(stopEl.getAttribute('data-daily-order-id') || '0') + '" aria-expanded="false" aria-controls="nextStopOrderDetails">' +
            escapeHtml(di.what_delivering || '') + '</button>' +
            '<div class="order-details-container next-stop-order-details" id="nextStopOrderDetails" style="display:none;">' +
            '<div class="order-details-loading">' + escapeHtml(di.loading_order || '') + '</div>' +
            '<div class="order-details-content" style="display:none;"></div></div>';

        applyNavigateLinks(card);
        bindProblemButtons(card);
        if (window.DriverDelivery && typeof window.DriverDelivery.bindPhotoButtons === 'function') {
            window.DriverDelivery.bindPhotoButtons(card);
        }

        if (stickyDock && stickyInner) {
            stickyDock.hidden = false;
            stickyDock.setAttribute('aria-hidden', 'false');
            stickyInner.innerHTML =
                navigateLink('route-sticky-btn route-sticky-btn--nav', stopEl, di.navigate || di.directions || 'Navigate') +
                '<button type="button" class="route-sticky-btn route-sticky-btn--finish photo-complete-btn" data-start-step="arrive" aria-label="' + escapeHtml(di.im_here || di.photo) + '"' + photoButtonAttrs(stopEl) + '>' + actionLabel('photo', di.im_here || di.photo || 'Photo') + '</button>';
            applyNavigateLinks(stickyInner);
            if (window.DriverDelivery && typeof window.DriverDelivery.bindPhotoButtons === 'function') {
                window.DriverDelivery.bindPhotoButtons(stickyInner);
            }
            document.body.classList.add('route-has-sticky-dock');
        }
    }

    function showSuccessToast(message, action) {
        var toast = document.getElementById('routeSuccessToast');
        if (!toast) return;
        toast.textContent = message || di.delivery_saved;
        toast.classList.toggle('has-action', !!action);
        if (action && action.label && typeof action.run === 'function') {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'route-toast-action';
            button.textContent = action.label;
            button.addEventListener('click', function () {
                clearTimeout(showSuccessToast._timer);
                toast.classList.remove('is-visible');
                toast.hidden = true;
                action.run();
            });
            toast.appendChild(button);
        }
        if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
            window.BakeryUI.enhanceToast(toast);
        }
        toast.hidden = false;
        toast.classList.add('is-visible');
        clearTimeout(showSuccessToast._timer);
        showSuccessToast._timer = setTimeout(function () {
            toast.classList.remove('is-visible');
            toast.hidden = true;
        }, action ? 9000 : 4200);
    }

    function routeOrderValue(stopEl) {
        var raw = stopEl ? stopEl.getAttribute('data-route-order') || '' : '';
        var num = parseInt(String(raw), 10);
        return isNaN(num) ? Number.MAX_SAFE_INTEGER : num;
    }

    function sortStopsByRouteOrder(listEl) {
        if (!listEl) return;
        var items = Array.prototype.slice.call(listEl.querySelectorAll('.stop-item'));
        items.sort(function (a, b) {
            return routeOrderValue(a) - routeOrderValue(b);
        });
        items.forEach(function (el) {
            listEl.appendChild(el);
        });
    }

    function findRouteStop(dailyOrderId) {
        var selector = '.stop-item[data-daily-order-id="' + String(dailyOrderId) + '"]';
        return document.querySelector('#pastStopsList ' + selector)
            || document.querySelector('#stopList ' + selector);
    }

    function syncNextStopLabel(stopEl, isNext) {
        if (!stopEl) return;
        var label = stopEl.querySelector('.stop-item-next-label');
        if (!isNext) {
            if (label && label.parentNode) label.parentNode.removeChild(label);
            return;
        }
        if (label) return;
        var heading = stopEl.querySelector('.stop-item-heading');
        if (!heading) return;
        label = document.createElement('span');
        label.className = 'stop-item-next-label';
        label.textContent = di.next_label || 'Next';
        heading.appendChild(label);
    }

    function moveStopToPastList(stopEl) {
        var pastList = document.getElementById('pastStopsList');
        if (!stopEl || !pastList) return;
        stopEl.classList.remove('stop-item--next', 'stop-item--upcoming');
        stopEl.classList.add('stop-item--past');
        syncNextStopLabel(stopEl, false);
        pastList.appendChild(stopEl);
        sortStopsByRouteOrder(pastList);
    }

    function moveStopToActiveList(stopEl) {
        var activeList = document.getElementById('stopList');
        if (!stopEl || !activeList) return;
        stopEl.classList.remove('stop-item--past', 'stop-item--skipped');
        activeList.appendChild(stopEl);
        sortStopsByRouteOrder(activeList);
    }

    function rowActionsHtml(stopEl) {
        var id = escapeHtml(stopEl.getAttribute('data-daily-order-id') || '0');
        var name = stopEl.getAttribute('data-customer-name') || '';
        return '<button type="button" class="stop-photo-btn photo-complete-btn" data-start-step="photo" aria-label="' + escapeHtml(di.photo_btn || di.photo || 'Photo') + '"' + photoButtonAttrs(stopEl) + '>' + actionLabel('photo', di.photo_btn || di.photo || 'Photo') + '</button>' +
            '<button type="button" class="stop-open-delivery photo-complete-btn" data-start-step="delivery" aria-label="' + escapeHtml(di.amounts || di.confirm || 'Amounts') + '"' + photoButtonAttrs(stopEl) + '>' + actionLabel('amounts', di.amounts || di.confirm || 'Amounts') + '</button>' +
            '<button type="button" class="stop-go-next" data-daily-order-id="' + id + '" data-customer-name="' + escapeHtml(name) + '">' + escapeHtml(di.make_next) + '</button>' +
            '<div class="stop-adjust-moves">' +
            '<button type="button" class="stop-move-up" data-daily-order-id="' + id + '" aria-label="' + escapeHtml(di.move_up) + '">&#9650;</button>' +
            '<button type="button" class="stop-move-down" data-daily-order-id="' + id + '" aria-label="' + escapeHtml(di.move_down) + '">&#9660;</button>' +
            '</div>' +
            driverControlButtonsHtml(id, name) +
            '<button type="button" class="stop-problem-btn"' + problemButtonAttrs(stopEl) +
            ' aria-label="' + escapeHtml(String(di.stop_problem_aria || '').replace(':name', name)) + '">' +
            '<span class="stop-problem-btn__dots" aria-hidden="true">&#8943;</span>' +
            '<span class="stop-problem-btn__label">' + escapeHtml(di.problem || 'Problem') + '</span></button>';
    }

    // A stop put back on the list (undo skip) keeps the driver's own controls.
    function driverControlButtonsHtml(id, name) {
        var config = window.__DRIVER_CONTROL__;
        if (!config || config.closed) return '';
        var labels = config.labels || {};
        var attrs = ' data-daily-order-id="' + id + '" data-customer-name="' + escapeHtml(name) + '"';
        return '<button type="button" class="stop-control-btn" data-control="move"' + attrs + '>' + escapeHtml(labels.move || '') + '</button>' +
            '<button type="button" class="stop-control-btn" data-control="qty"' + attrs + '>' + escapeHtml(labels.qty || '') + '</button>';
    }

    function rebuildStopContactActions(stopEl) {
        var actions = stopEl.querySelector('.contact-actions');
        if (!actions) return;
        var status = stopEl.getAttribute('data-status') || 'pending';
        var isDone = status === 'delivered' || status === 'cancelled' || status === 'failed' || status === 'office_flag';
        var rowActions = stopEl.querySelector('.stop-row-actions');
        var leg = stopEl.querySelector('[data-stop-leg]');

        if (!isDone) {
            if (!rowActions) {
                rowActions = document.createElement('div');
                rowActions.className = 'stop-row-actions';
                actions.parentNode.insertBefore(rowActions, actions);
            }
            rowActions.innerHTML = rowActionsHtml(stopEl);
            if (window.DriverDelivery && typeof window.DriverDelivery.bindPhotoButtons === 'function') {
                window.DriverDelivery.bindPhotoButtons(rowActions);
            }
            bindDriverControl();
            actions.innerHTML = '';
            actions.hidden = true;
            stopEl.classList.remove('stop-item--skipped');
            return;
        }

        if (rowActions) rowActions.parentNode.removeChild(rowActions);
        if (leg) leg.hidden = true;
        var name = stopEl.getAttribute('data-customer-name') || '';
        var dailyOrderId = stopEl.getAttribute('data-daily-order-id') || '0';
        var html = '';
        if (status === 'delivered' || status === 'failed' || status === 'office_flag') {
            html += '<button type="button" class="contact-link contact-link--photo" data-open-store-photo' +
                photoButtonAttrs(stopEl) + '>&#128247; ' + escapeHtml(di.add_store_photo || di.photo || 'Add photo') + '</button>';
        }
        if (status === 'delivered' && stopEl.getAttribute('data-has-after') !== '1') {
            html += '<button type="button" class="contact-link photo2-pending-chip photo-complete-btn" data-photo-mode="review" data-photo2-pending="1"' +
                photoButtonAttrs(stopEl) + '>' + escapeHtml(di.photo2_pending || 'Photo 2 pending') + '</button>';
        }
        if (status === 'delivered') {
            html += '<button type="button" class="contact-link photo-complete-btn" data-photo-mode="review"' +
                photoButtonAttrs(stopEl) + '>' + escapeHtml(di.view_invoice_photos) + '</button>';
            var routeRoot = document.getElementById('driverRouteRoot');
            var routeDate = routeRoot ? (routeRoot.getAttribute('data-date') || '') : '';
            var today = routeRoot ? (routeRoot.getAttribute('data-today') || '') : '';
            if (routeDate !== '' && routeDate === today) {
                html += '<button type="button" class="contact-link photo-complete-btn" data-start-step="delivery" data-edit-amounts="1"' +
                    photoButtonAttrs(stopEl) + '>' + escapeHtml(di.edit_amounts || 'Edit amounts') + '</button>';
            }
        }
        if (status === 'cancelled') {
            stopEl.classList.add('stop-item--skipped');
            html += '<button type="button" class="contact-link contact-link--unskip unskip-stop-btn"' +
                ' data-daily-order-id="' + escapeHtml(dailyOrderId) + '"' +
                ' data-customer-name="' + escapeHtml(name) + '">' +
                escapeHtml(di.unskip_stop) + '</button>';
        } else {
            stopEl.classList.remove('stop-item--skipped');
        }
        actions.innerHTML = html;
        actions.hidden = html === '';
        if (window.DriverDelivery && typeof window.DriverDelivery.bindPhotoButtons === 'function') {
            window.DriverDelivery.bindPhotoButtons(actions);
        }
        bindUnskipStopButtons(actions);
    }

    function updateStopStatusBadge(stopEl, status) {
        var badge = stopEl.querySelector('.status-badge');
        if (!badge) return;
        var statusLabel = status.replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
        if (status === 'cancelled' && di.status_cancelled) statusLabel = di.status_cancelled;
        if (status === 'delivered' && di.status_delivered) statusLabel = di.status_delivered;
        if (status === 'office_flag' && di.status_office_flag) statusLabel = di.status_office_flag;
        badge.textContent = statusLabel;
        badge.className = 'status-badge status-badge--' + status;
    }

    function getPastStops() {
        var pastList = document.getElementById('pastStopsList');
        if (!pastList) return [];
        return Array.prototype.slice.call(pastList.querySelectorAll('.stop-item'));
    }

    var routeAdjust = { open: false, picked: [], snapshot: [], saving: false };

    function formatDoneCount(done, total) {
        var template = di.done_count || ':done / :total done';
        return String(template).split(':done').join(String(done)).split(':total').join(String(total));
    }

    function refreshRouteUi() {
        var list = document.getElementById('stopList');
        if (!list) return;

        sortStopsByRouteOrder(list);
        var pastList = document.getElementById('pastStopsList');
        if (pastList) sortStopsByRouteOrder(pastList);

        var items = Array.prototype.slice.call(list.querySelectorAll('.stop-item'));
        var nextAssigned = false;
        items.forEach(function (el) {
            var status = el.getAttribute('data-status') || '';
            el.classList.remove('stop-item--next', 'stop-item--upcoming', 'stop-item--past');
            if (status === 'delivered' || status === 'cancelled' || status === 'failed' || status === 'office_flag') {
                moveStopToPastList(el);
                syncNextStopLabel(el, false);
                return;
            }
            if (!nextAssigned) {
                el.classList.add('stop-item--next');
                nextAssigned = true;
                syncNextStopLabel(el, true);
            } else {
                el.classList.add('stop-item--upcoming');
                syncNextStopLabel(el, false);
            }
        });
        getPastStops().forEach(function (el) {
            syncNextStopLabel(el, false);
        });

        var past = getPastStops();
        var active = getActiveStops();
        paintVisibleStopNumbers();
        renderNextStop(active[0] || null);
        renderPhoto2Pending();

        var root = document.getElementById('driverRouteRoot');
        var total = root ? parseInt(root.getAttribute('data-total') || '0', 10) : 0;
        var completed = past.length;
        var renderedTotal = active.length + past.length;
        if (renderedTotal > 0) {
            total = renderedTotal;
            if (root) root.setAttribute('data-total', String(total));
        }
        if (root) root.setAttribute('data-completed', String(completed));
        var text = document.getElementById('routeProgressText');
        var fill = document.getElementById('routeProgressFill');
        var doneLabel = formatDoneCount(completed, total);
        if (text) text.textContent = doneLabel;
        if (fill && total > 0) fill.style.width = Math.round((completed / total) * 100) + '%';
        var mobileText = document.getElementById('routeMobileProgressText');
        var mobileFill = document.getElementById('routeMobileProgressFill');
        if (mobileText) mobileText.textContent = doneLabel;
        if (mobileFill && total > 0) mobileFill.style.width = Math.round((completed / total) * 100) + '%';
        var progressPercent = document.getElementById('routeProgressPercent');
        var progressRing = document.querySelector('.route-progress-ring');
        var completedCount = document.getElementById('routeCompletedCount');
        var remainingCount = document.getElementById('routeRemainingCount');
        var totalCount = document.getElementById('routeTotalCount');
        var pastCount = document.getElementById('routePastCount');
        var queueCount = document.getElementById('queueCount');
        var percent = total > 0 ? Math.round((completed / total) * 100) : 0;
        if (progressPercent) progressPercent.textContent = percent + '%';
        if (progressRing) progressRing.style.setProperty('--route-progress', percent + '%');
        if (completedCount) completedCount.textContent = completed;
        if (remainingCount) remainingCount.textContent = active.length;
        if (totalCount) totalCount.textContent = total;
        if (pastCount) pastCount.textContent = past.length;
        if (queueCount) queueCount.textContent = active.length;
        paintVisibleStopNumbers();

        var pastDetails = document.getElementById('pastStopsDetails');
        var completedButton = document.getElementById('routeCompletedButton');
        if (pastDetails) {
            var summary = pastDetails.querySelector('summary');
            if (summary) summary.innerHTML = '<span>' + escapeHtml(di.past_stops) + '</span><span class="past-stops-summary-count">' + past.length + '</span>';
            pastDetails.hidden = past.length === 0;
        }
        if (completedButton) completedButton.disabled = past.length === 0;
        var pastButton = document.getElementById('routePastStopsButton');
        if (pastButton) pastButton.disabled = past.length === 0;
        var canAdjust = active.length > 1;
        var toggle = document.getElementById('routeAdjustToggle');
        if (toggle) toggle.hidden = !canAdjust;
        document.querySelectorAll('.stop-go-next, .change-next-btn').forEach(function (btn) {
            btn.hidden = !canAdjust;
        });
        if (!canAdjust && routeAdjust.open) {
            routeAdjust.open = false;
            routeAdjust.picked = [];
            routeAdjust.snapshot = [];
            setRouteAdjustOpen(false);
        }
        var suggestBtn = document.getElementById('routeSuggestBtn');
        if (suggestBtn) suggestBtn.hidden = active.length < 3 || !!(window.DriverDataSaver && window.DriverDataSaver.active);
        var stripProgress = document.getElementById('nowStripProgress');
        if (stripProgress) stripProgress.textContent = completed + '/' + total;
        paintStraightLineLegs(true);
        syncLoadVan();
        syncWakeLock();
        if (window.DriverRouteMap && typeof window.DriverRouteMap.refresh === 'function') {
            window.DriverRouteMap.refresh();
        }
    }

    function remainingAdjustIds() {
        var picked = routeAdjust.picked.slice();
        var rest = [];
        var source = routeAdjust.snapshot.length
            ? routeAdjust.snapshot
            : getActiveStops().map(function (el) {
                return { id: el.getAttribute('data-daily-order-id') || '' };
            });
        source.forEach(function (row) {
            var id = parseInt(String(row.id || 0), 10);
            if (id > 0 && picked.indexOf(id) === -1) {
                rest.push(id);
            }
        });
        return picked.concat(rest);
    }

    function paintAdjustOrder() {
        var list = document.getElementById('stopList');
        if (!list) return;
        var ids = remainingAdjustIds();
        ids.forEach(function (id) {
            var el = list.querySelector('.stop-item[data-daily-order-id="' + String(id) + '"]');
            if (el) list.appendChild(el);
        });
        ids.forEach(function (id, index) {
            var el = list.querySelector('.stop-item[data-daily-order-id="' + String(id) + '"]');
            if (!el) return;
            var pick = el.querySelector('.stop-item-pick');
            if (pick) pick.textContent = String(index + 1);
            el.classList.toggle('is-adjust-picked', routeAdjust.picked.indexOf(id) !== -1);
            el.classList.toggle('is-adjust-next', index === 0);
        });
        if (window.DriverRouteMap && typeof window.DriverRouteMap.refresh === 'function') {
            window.DriverRouteMap.refresh();
        }
    }

    function setRouteAdjustOpen(open) {
        routeAdjust.open = !!open;
        document.body.classList.toggle('route-adjust-open', routeAdjust.open);
        var dock = document.getElementById('routeAdjustDock');
        if (dock) dock.hidden = !routeAdjust.open;
        var toggle = document.getElementById('routeAdjustToggle');
        if (toggle) {
            toggle.setAttribute('aria-pressed', routeAdjust.open ? 'true' : 'false');
            toggle.textContent = routeAdjust.open ? (di.cancel || 'Cancel') : (di.reorder || di.adjust_route || 'Reorder');
        }
    }

    function openRouteAdjust() {
        var active = getActiveStops();
        if (active.length < 2) return;
        routeAdjust.picked = [];
        routeAdjust.tapCount = 0;
        routeAdjust.snapshot = active.map(function (el) {
            return {
                id: el.getAttribute('data-daily-order-id') || '',
                order: el.getAttribute('data-route-order') || ''
            };
        });
        setRouteAdjustOpen(true);
        pushLayer('adjust');
        paintAdjustOrder();
        var section = document.querySelector('.stop-list-section');
        if (section) section.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function reorderIsDirty() {
        if (!routeAdjust.open || !routeAdjust.snapshot.length) return false;
        var current = remainingAdjustIds();
        var original = routeAdjust.snapshot.map(function (row) {
            return parseInt(String(row.id || 0), 10);
        }).filter(function (id) { return id > 0; });
        if (current.length !== original.length) return true;
        for (var i = 0; i < current.length; i++) {
            if (current[i] !== original[i]) return true;
        }
        return false;
    }

    function closeRouteAdjust(restore, opts) {
        opts = opts || {};
        if (!routeAdjust.open && !restore) {
            setRouteAdjustOpen(false);
            return;
        }
        if (restore && routeAdjust.snapshot.length) {
            routeAdjust.snapshot.forEach(function (row) {
                var el = findRouteStop(row.id);
                if (!el) return;
                el.setAttribute('data-route-order', row.order);
            });
            routeAdjust.open = false;
            refreshRouteUi();
        }
        routeAdjust.picked = [];
        routeAdjust.snapshot = [];
        getActiveStops().forEach(function (el) {
            el.classList.remove('is-adjust-picked', 'is-adjust-next');
            var pick = el.querySelector('.stop-item-pick');
            if (pick) pick.textContent = '';
        });
        setRouteAdjustOpen(false);
        if (!opts.fromPop) popLayerIfOurs('adjust');
    }

    // Map taps in Reorder build the order: each tapped stop goes right after the last one tapped.
    function tapStopForAdjust(stopEl) {
        var id = parseInt(stopEl.getAttribute('data-daily-order-id') || '0', 10);
        var ids = remainingAdjustIds();
        var index = ids.indexOf(id);
        if (index === -1) return;
        ids.splice(index, 1);
        var position = Math.min(routeAdjust.tapCount || 0, ids.length);
        ids.splice(position, 0, id);
        routeAdjust.tapCount = position + 1;
        routeAdjust.picked = ids;
        paintAdjustOrder();
    }

    function moveStopInAdjust(dailyOrderId, where) {
        var id = parseInt(String(dailyOrderId || 0), 10);
        if (id <= 0) return;
        var ids = remainingAdjustIds();
        var index = ids.indexOf(id);
        if (index === -1) return;
        var target = where === 'up' ? index - 1 : index + 1;
        if (target < 0 || target >= ids.length) return;
        ids.splice(index, 1);
        ids.splice(target, 0, id);
        routeAdjust.picked = ids;
        paintAdjustOrder();
    }

    function readListOrderIntoAdjust() {
        var list = document.getElementById('stopList');
        if (!list) return;
        routeAdjust.picked = Array.prototype.slice.call(list.querySelectorAll('.stop-item')).filter(function (el) {
            return getActiveStops().indexOf(el) !== -1;
        }).map(function (el) {
            return parseInt(el.getAttribute('data-daily-order-id') || '0', 10);
        }).filter(function (id) { return id > 0; });
        paintAdjustOrder();
    }

    var LONG_PRESS_MS = 350;
    var dragState = { timer: 0, el: null, active: false, startY: 0, pointerId: null };

    function cancelDragPress() {
        window.clearTimeout(dragState.timer);
        dragState.timer = 0;
    }

    function endDrag() {
        cancelDragPress();
        if (dragState.el) dragState.el.classList.remove('is-dragging');
        var wasActive = dragState.active;
        dragState.el = null;
        dragState.active = false;
        dragState.pointerId = null;
        document.body.classList.remove('route-dragging');
        if (wasActive) readListOrderIntoAdjust();
    }

    function dragMoveTo(clientY) {
        var list = document.getElementById('stopList');
        if (!list || !dragState.el) return;
        var siblings = getActiveStops().filter(function (el) { return el !== dragState.el; });
        var before = null;
        for (var i = 0; i < siblings.length; i++) {
            var rect = siblings[i].getBoundingClientRect();
            if (clientY < rect.top + rect.height / 2) {
                before = siblings[i];
                break;
            }
        }
        if (before) list.insertBefore(dragState.el, before);
        else if (siblings.length) list.insertBefore(dragState.el, siblings[siblings.length - 1].nextSibling);
    }

    function bindReorderDrag() {
        var list = document.getElementById('stopList');
        if (!list) return;
        list.addEventListener('pointerdown', function (e) {
            if (!routeAdjust.open || e.button > 0) return;
            if (e.target.closest('button, a')) return;
            var stopEl = e.target.closest('.stop-item');
            if (!stopEl || getActiveStops().indexOf(stopEl) === -1) return;
            dragState.el = stopEl;
            dragState.startY = e.clientY;
            dragState.pointerId = e.pointerId;
            cancelDragPress();
            dragState.timer = window.setTimeout(function () {
                dragState.active = true;
                stopEl.classList.add('is-dragging');
                document.body.classList.add('route-dragging');
                if (navigator.vibrate) navigator.vibrate(15);
            }, LONG_PRESS_MS);
        });
        list.addEventListener('pointermove', function (e) {
            if (!dragState.el || e.pointerId !== dragState.pointerId) return;
            if (!dragState.active) {
                if (Math.abs(e.clientY - dragState.startY) > 8) {
                    cancelDragPress();
                    dragState.el = null;
                }
                return;
            }
            dragMoveTo(e.clientY);
        });
        // A long press must stop the page from scrolling under the finger.
        list.addEventListener('touchmove', function (e) {
            if (dragState.active) e.preventDefault();
        }, { passive: false });
        ['pointerup', 'pointercancel'].forEach(function (type) {
            list.addEventListener(type, function () {
                if (dragState.el) endDrag();
            });
        });
    }

    var suggestState = { orderIds: null, busy: false };

    function hideSuggestPreview() {
        suggestState.orderIds = null;
        var preview = document.getElementById('routeSuggestPreview');
        if (preview) {
            preview.hidden = true;
            preview.innerHTML = '';
        }
    }

    async function suggestRouteOrder() {
        var preview = document.getElementById('routeSuggestPreview');
        var map = window.DriverRouteMap;
        if (!preview || suggestState.busy) return;
        if (!map || typeof map.suggestOrder !== 'function' || (typeof map.isReady === 'function' && !map.isReady())) {
            preview.hidden = false;
            preview.innerHTML = '<p>' + escapeHtml(di.suggest_failed) + '</p>';
            return;
        }
        suggestState.busy = true;
        preview.hidden = false;
        preview.innerHTML = '<p>' + escapeHtml(di.loading || '') + '</p>';
        try {
            var result = await map.suggestOrder();
            if (!result || !result.moves) {
                preview.innerHTML = '<p>' + escapeHtml(di.suggest_no_gain) + '</p>' +
                    '<div class="route-suggest-actions"><button type="button" class="route-suggest-dismiss">' + escapeHtml(di.suggest_dismiss) + '</button></div>';
                return;
            }
            suggestState.orderIds = result.orderIds;
            var previewText = result.savedSeconds == null
                ? fillTemplate(di.suggest_preview_plain || di.suggest_preview, { moves: result.moves, minutes: '' })
                : fillTemplate(di.suggest_preview, { moves: result.moves, minutes: Math.round(result.savedSeconds / 60) });
            preview.innerHTML =
                '<p><strong>' + escapeHtml(previewText) + '</strong></p>' +
                (result.windowNames && result.windowNames.length
                    ? '<p class="route-suggest-warn">' + escapeHtml(fillTemplate(di.suggest_window_flag, { names: result.windowNames.join(', ') })) + '</p>'
                    : '') +
                '<div class="route-suggest-actions">' +
                '<button type="button" class="route-suggest-dismiss">' + escapeHtml(di.suggest_dismiss) + '</button>' +
                '<button type="button" class="route-suggest-accept">' + escapeHtml(di.suggest_accept) + '</button>' +
                '</div>';
        } catch (err) {
            preview.innerHTML = '<p>' + escapeHtml(di.suggest_failed) + '</p>' +
                '<div class="route-suggest-actions"><button type="button" class="route-suggest-dismiss">' + escapeHtml(di.suggest_dismiss) + '</button></div>';
        } finally {
            suggestState.busy = false;
        }
    }

    async function acceptSuggestedOrder() {
        if (!suggestState.orderIds) return;
        var ids = suggestState.orderIds.slice();
        hideSuggestPreview();
        try {
            await submitRouteOrder(ids);
        } catch (err) {
            showSuccessToast(routeErrorText(err, di.route_order_error));
        }
    }

    function applyRouteOrders(stops) {
        (stops || []).forEach(function (row) {
            var el = findRouteStop(row.daily_order_id);
            if (!el) return;
            el.setAttribute('data-route-order', String(row.route_order));
        });
    }

    async function submitRouteOrder(orderIds) {
        var root = document.getElementById('driverRouteRoot');
        if (!root) throw new Error(di.route_order_error);
        var body = 'action=reorder_route'
            + '&driver_id=' + encodeURIComponent(root.getAttribute('data-driver-id') || '0')
            + '&date=' + encodeURIComponent(root.getAttribute('data-date') || '')
            + '&order_ids=' + encodeURIComponent((orderIds || []).join(','));
        var result = await routeFetchJson('complete_delivery.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body
        });
        var response = result.response;
        var data = result.data;
        if (!response.ok || !data || !data.success) {
            throw new Error((data && (data.error || data.message)) || di.route_order_error);
        }
        applyRouteOrders(data.stops || []);
        refreshRouteUi();
        showSuccessToast(data.message || di.route_order_saved);
        return data;
    }

    // One reorder at a time: a second tap while the first is still out would
    // send the same order twice.
    var goNextInFlight = false;

    async function goNextNow(dailyOrderId) {
        var id = parseInt(String(dailyOrderId || 0), 10);
        if (id <= 0 || goNextInFlight) return;
        var rest = getActiveStops().map(function (el) {
            return parseInt(el.getAttribute('data-daily-order-id') || '0', 10);
        }).filter(function (item) { return item > 0 && item !== id; });
        rest.unshift(id);
        goNextInFlight = true;
        try {
            await submitRouteOrder(rest);
        } catch (err) {
            // The map sheet shows err.message as is; never let the browser's
            // English "Failed to fetch" reach the driver.
            throw new Error(routeErrorText(err, di.route_order_error));
        } finally {
            goNextInFlight = false;
        }
    }

    async function saveRouteAdjust() {
        if (routeAdjust.saving) return;
        routeAdjust.saving = true;
        var saveBtn = document.getElementById('routeAdjustSave');
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.setAttribute('aria-busy', 'true');
        }
        try {
            await submitRouteOrder(remainingAdjustIds());
            closeRouteAdjust(false);
        } catch (err) {
            showSuccessToast(routeErrorText(err, di.route_order_error));
        } finally {
            routeAdjust.saving = false;
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.removeAttribute('aria-busy');
            }
        }
    }

    window.DriverRoute = {
        mapsDirectionsUrl: mapsDirectionsUrl,
        showSuccessToast: showSuccessToast,
        goNext: goNextNow,
        isAdjustOpen: function () { return !!routeAdjust.open; },
        tapAdjustStop: function (dailyOrderId) {
            var stop = findRouteStop(dailyOrderId);
            if (stop) tapStopForAdjust(stop);
        },
        openStop: function (dailyOrderId, opts) {
            return openStopDeliveryFromEl(findRouteStop(dailyOrderId), opts || {});
        },
        // Only the driver on today's own route has the quantities sheet.
        canEditStopQuantities: function (dailyOrderId) {
            var stop = findRouteStop(dailyOrderId);
            return !!(stop && stop.querySelector('.stop-control-btn[data-control="qty"]'));
        },
        openStopQuantities: function (dailyOrderId) {
            var stop = findRouteStop(dailyOrderId);
            var qtyBtn = stop ? stop.querySelector('.stop-control-btn[data-control="qty"]') : null;
            if (!qtyBtn) return false;
            openDriverControl('qty', qtyBtn);
            return true;
        },
        afterOfficeFlag: function (dailyOrderId, message) {
            var stop = findRouteStop(dailyOrderId);
            if (stop) {
                stop.setAttribute('data-status', 'office_flag');
                updateStopStatusBadge(stop, 'office_flag');
                rebuildStopContactActions(stop);
                moveStopToPastList(stop);
            }
            refreshRouteUi();
            showSuccessToast(message || di.empty_order_flagged);
        },
        refreshPhoto2Pending: renderPhoto2Pending,
        afterDeliveryComplete: function (dailyOrderId, message, options) {
            var stop = findRouteStop(dailyOrderId);
            var photoAction = null;
            if (stop) {
                stop.setAttribute('data-status', 'delivered');
                updateStopStatusBadge(stop, 'delivered');
                rebuildStopContactActions(stop);
                moveStopToPastList(stop);
                var reviewBtn = stop.querySelector('.photo-complete-btn[data-photo-mode="review"]');
                if (options && options.canAddPhoto && reviewBtn && window.DriverDelivery && typeof window.DriverDelivery.openReviewAddPhoto === 'function') {
                    photoAction = {
                        label: di.second_photo_toast_action,
                        run: function () { window.DriverDelivery.openReviewAddPhoto(reviewBtn); }
                    };
                }
            }
            refreshRouteUi();
            markSweepStopDone(dailyOrderId);
            showSuccessToast(message || di.delivery_saved_next, photoAction);
        },
        afterStopSkipped: function (dailyOrderId, message) {
            if (document.getElementById('routePrepRoot')) {
                patchPrepStop(dailyOrderId, true);
                showSuccessToast(message || di.skip_success);
                return;
            }
            var stop = findRouteStop(dailyOrderId);
            var undoAction = null;
            if (stop) {
                stop.setAttribute('data-status', 'cancelled');
                updateStopStatusBadge(stop, 'cancelled');
                rebuildStopContactActions(stop);
                moveStopToPastList(stop);
                var undoName = stop.getAttribute('data-customer-name') || '';
                var undone = false;
                undoAction = {
                    label: di.undo || di.unskip_stop,
                    run: function () {
                        if (undone) return;
                        undone = true;
                        submitUnskipStop(dailyOrderId, undoName, { skipConfirm: true });
                    }
                };
            }
            refreshRouteUi();
            showSuccessToast(message || di.skip_success, undoAction);
        },
        afterStopUnskipped: function (dailyOrderId, message) {
            if (document.getElementById('routePrepRoot')) {
                patchPrepStop(dailyOrderId, false);
                showSuccessToast(message || di.unskip_success);
                return;
            }
            var stop = findRouteStop(dailyOrderId);
            if (!stop) {
                showSuccessToast(message || di.unskip_success);
                refreshRouteSnapshot();
                return;
            }
            stop.setAttribute('data-status', 'pending');
            updateStopStatusBadge(stop, 'pending');
            rebuildStopContactActions(stop);
            moveStopToActiveList(stop);
            refreshRouteUi();
            showSuccessToast(message || di.unskip_success);
            setTimeout(function () {
                stop.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }, 80);
        },
        afterStopFailed: function (dailyOrderId, message) {
            var stop = findRouteStop(dailyOrderId);
            if (stop) {
                stop.setAttribute('data-status', 'failed');
                updateStopStatusBadge(stop, 'failed');
                rebuildStopContactActions(stop);
                moveStopToPastList(stop);
            }
            refreshRouteUi();
            markSweepStopDone(dailyOrderId);
            showSuccessToast(message || di.fail_success);
        }
    };

    function markSweepStopDone(dailyOrderId) {
        var row = document.querySelector('[data-sweep-stop][data-order-id="' + String(dailyOrderId || '').replace(/"/g, '') + '"]');
        if (!row || row.getAttribute('data-sweep-done') === '1') return;
        row.setAttribute('data-sweep-done', '1');
        row.hidden = true;
        refreshSweepChrome();
    }

    var skipModalState = { dailyOrderId: 0, submitting: false };

    function openSkipStopModal(dailyOrderId, customerName) {
        var modal = document.getElementById('skipStopModal');
        var customerEl = document.getElementById('skipStopModalCustomer');
        var reasonInput = document.getElementById('skipStopReasonInput');
        var errorEl = document.getElementById('skipStopError');
        if (!modal) return;
        skipModalState.dailyOrderId = parseInt(String(dailyOrderId || 0), 10);
        skipModalState.submitting = false;
        if (customerEl) customerEl.textContent = customerName || '';
        if (reasonInput) {
            reasonInput.value = '';
            reasonInput.classList.remove('is-invalid');
        }
        if (errorEl) {
            errorEl.hidden = true;
            errorEl.textContent = '';
        }
        var confirmBtn = document.getElementById('skipStopConfirmBtn');
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.removeAttribute('aria-busy');
        }
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('skip-stop-modal-open');
        if (reasonInput) reasonInput.focus();
    }

    function closeSkipStopModal() {
        var modal = document.getElementById('skipStopModal');
        if (!modal) return;
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('skip-stop-modal-open');
        skipModalState.dailyOrderId = 0;
        skipModalState.submitting = false;
    }

    async function submitSkipStop() {
        if (skipModalState.submitting) return;
        var reasonInput = document.getElementById('skipStopReasonInput');
        var errorEl = document.getElementById('skipStopError');
        var confirmBtn = document.getElementById('skipStopConfirmBtn');
        var reason = reasonInput ? String(reasonInput.value || '').trim() : '';
        if (!reason) {
            if (reasonInput) reasonInput.classList.add('is-invalid');
            if (errorEl) {
                errorEl.textContent = di.skip_reason_required;
                errorEl.hidden = false;
            }
            if (reasonInput) reasonInput.focus();
            return;
        }
        skipModalState.submitting = true;
        if (confirmBtn) {
            confirmBtn.disabled = true;
            confirmBtn.setAttribute('aria-busy', 'true');
        }
        if (errorEl) errorEl.hidden = true;
        try {
            var body = 'action=skip_stop&daily_order_id=' + encodeURIComponent(String(skipModalState.dailyOrderId)) +
                '&reason=' + encodeURIComponent(reason);
            var skipResult = await routeFetchJson('complete_delivery.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body
            });
            var data = skipResult.data;
            if (!data || !data.success) {
                throw new Error((data && (data.error || data.message)) || di.skip_error);
            }
            var skippedOrderId = skipModalState.dailyOrderId;
            closeSkipStopModal();
            window.DriverRoute.afterStopSkipped(skippedOrderId, data.message);
        } catch (err) {
            skipModalState.submitting = false;
            if (confirmBtn) {
                confirmBtn.disabled = false;
                confirmBtn.removeAttribute('aria-busy');
            }
            if (errorEl) {
                errorEl.textContent = routeErrorText(err, di.skip_error);
                errorEl.hidden = false;
            }
        }
    }

    function syncDriverControlViewport() {
        var sheet = document.getElementById('driverControlSheet');
        if (!sheet || sheet.hidden) return;
        var vv = window.visualViewport;
        if (!vv || !(vv.height > 0)) {
            sheet.style.removeProperty('--driver-control-vh');
            sheet.style.removeProperty('--driver-control-kb');
            return;
        }
        // The keyboard covers the bottom of the page without resizing it, so
        // lift the sheet to keep Save above the keys.
        var keyboard = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
        sheet.style.setProperty('--driver-control-vh', Math.round(vv.height) + 'px');
        sheet.style.setProperty('--driver-control-kb', (keyboard > 80 ? keyboard : 0) + 'px');
    }

    function closeDriverControlSheet() {
        var sheet = document.getElementById('driverControlSheet');
        var backdrop = document.getElementById('driverControlBackdrop');
        if (sheet) sheet.hidden = true;
        if (backdrop) backdrop.hidden = true;
        document.body.classList.remove('driver-control-open');
    }

    function dismissDriverControlSheet() {
        if (layerStack.length && layerStack[layerStack.length - 1] === 'control') {
            window.history.back();
            return;
        }
        closeDriverControlSheet();
    }

    // A sheet opened from inside More takes over More's Back entry, so one
    // Back press closes the sheet and the menu does not stay open under it.
    function closeMoreMenuForLayer(name) {
        var moreMenu = document.querySelector('.bakery-nav--driver .bakery-nav__more');
        if (!moreMenu || !moreMenu.open) return;
        var state = window.history ? window.history.state : null;
        if (layerStack.length && layerStack[layerStack.length - 1] === 'more'
            && state && state.driverLayer === 'more'
            && typeof window.history.replaceState === 'function') {
            try {
                window.history.replaceState({ driverLayer: name }, '');
                layerStack[layerStack.length - 1] = name;
            } catch (err) { /* ignore */ }
        }
        moreMenu.open = false;
        document.body.classList.remove('bakery-nav-more-open');
    }

    // The open stop's usual products, so a product picked from them can be added.
    var driverControlUsual = [];

    function driverControlCountField(fieldName, line, isNew) {
        var id = String(line.product_id);
        var value = line.quantity == null ? '' : String(line.quantity);
        var name = String(line.name || '');
        var labels = (window.__DRIVER_CONTROL__ || {}).labels || {};
        return '<div class="driver-control-field driver-control-field--count' + (isNew ? ' is-new' : '') + '">' +
            '<label class="driver-control-field-name" for="driverControlCount' + escapeHtml(id) + '">' + escapeHtml(name) + '</label>' +
            '<div class="driver-control-stepper">' +
            '<button type="button" class="driver-control-step" data-control-step="-1" aria-label="' +
            escapeHtml((labels.stepDown || '').replace(':product', name)) + '">−</button>' +
            '<input id="driverControlCount' + escapeHtml(id) + '" name="' + fieldName + '[' + escapeHtml(id) + ']"' +
            ' type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" enterkeyhint="done" required value="' +
            escapeHtml(value) + '">' +
            '<button type="button" class="driver-control-step" data-control-step="1" aria-label="' +
            escapeHtml((labels.stepUp || '').replace(':product', name)) + '">+</button>' +
            '</div></div>';
    }

    function openDriverControl(mode, btn) {
        var sheet = document.getElementById('driverControlSheet');
        var backdrop = document.getElementById('driverControlBackdrop');
        var config = window.__DRIVER_CONTROL__ || {};
        var labels = config.labels || {};
        if (!sheet) return;
        var delivery = window.DriverDelivery;
        if (delivery && typeof delivery.isOpen === 'function' && delivery.isOpen()) {
            if (typeof delivery.isBusy === 'function' && delivery.isBusy()) return;
            if (typeof delivery.closeModal === 'function') delivery.closeModal();
        }
        var action = document.getElementById('driverControlAction');
        var order = document.getElementById('driverControlOrder');
        var returnView = document.getElementById('driverControlReturnView');
        if (returnView) returnView.value = currentRouteView();
        var body = document.getElementById('driverControlBody');
        var title = document.getElementById('driverControlTitle');
        var store = document.getElementById('driverControlStore');
        var submit = document.getElementById('driverControlSubmit');
        var storeName = btn ? (btn.getAttribute('data-customer-name') || '') : '';
        var canSave = true;
        if (order) order.value = btn ? (btn.getAttribute('data-daily-order-id') || '') : '';
        var html = '';
        if (mode === 'move') {
            if (action) action.value = 'driver_move_stop';
            if (title) title.textContent = labels.move || '';
            if (submit) submit.textContent = labels.moveSubmit || '';
            html = '<label class="driver-control-field">' + escapeHtml(labels.pick || '') +
                '<select name="to_driver_id" required>';
            (config.drivers || []).forEach(function (driver) {
                html += '<option value="' + String(driver.id) + '">' + escapeHtml(driver.name || '') + '</option>';
            });
            html += '</select></label>';
            canSave = (config.drivers || []).length > 0;
        } else if (mode === 'qty') {
            if (action) action.value = 'driver_save_qty';
            if (title) title.textContent = labels.qty || '';
            if (submit) submit.textContent = labels.qtySubmit || '';
            var lines = [];
            var usual = [];
            var stopEl = findRouteStop(order ? order.value : '');
            try { lines = JSON.parse((stopEl && stopEl.getAttribute('data-edit-lines')) || '[]'); } catch (err) { lines = []; }
            try { usual = JSON.parse((stopEl && stopEl.getAttribute('data-usual-products')) || '[]'); } catch (err) { usual = []; }
            if (!Array.isArray(lines)) lines = [];
            if (!Array.isArray(usual)) usual = [];
            driverControlUsual = usual;
            var onOrder = {};
            var rowsHtml = '';
            lines.forEach(function (line) {
                onOrder[String(line.product_id)] = true;
                rowsHtml += driverControlCountField('qty', line, false);
            });
            // An order with no lines still takes pieces: list what this store
            // usually takes at 0, so the driver types what was left and saves.
            var prefilled = 0;
            if (!lines.length) {
                usual.forEach(function (line) {
                    var id = String(line.product_id);
                    if (Number(line.product_id) <= 0 || onOrder[id]) return;
                    onOrder[id] = true;
                    prefilled++;
                    rowsHtml += driverControlCountField('qty', { product_id: line.product_id, name: line.name, quantity: 0 }, false);
                });
            }
            // Today's pickup load is what the driver has on the van, then the
            // store's usual products: either can be added at the door.
            var addable = [];
            (config.load || []).concat(usual).forEach(function (line) {
                var id = String(line.product_id);
                if (Number(line.product_id) <= 0 || onOrder[id]) return;
                onOrder[id] = true;
                addable.push(line);
            });
            if (!lines.length) {
                html += '<p class="driver-control-note">' +
                    escapeHtml((prefilled || addable.length) ? (labels.qtyEmpty || '') : (labels.qtyNoProducts || '')) + '</p>';
            }
            html += rowsHtml;
            if (addable.length) {
                html += '<label class="driver-control-field driver-control-field--add" id="driverControlAddField">' +
                    escapeHtml(labels.qtyAdd || '') +
                    '<select id="driverControlAddPick"><option value="">' + escapeHtml(labels.qtyAddPick || '') + '</option>';
                addable.forEach(function (line) {
                    html += '<option value="' + String(line.product_id) + '">' + escapeHtml(line.name || '') + '</option>';
                });
                html += '</select></label>';
            }
            canSave = lines.length > 0 || prefilled > 0;
        } else {
            if (action) action.value = 'driver_save_load';
            if (title) title.textContent = labels.load || '';
            if (submit) submit.textContent = labels.loadSubmit || '';
            (config.load || []).forEach(function (line) {
                html += driverControlCountField('loaded', line, false);
            });
            if (!(config.load || []).length) {
                html = '<p class="driver-control-note">' + escapeHtml(labels.loadNoProducts || '') + '</p>';
                canSave = false;
            }
        }
        if (store) {
            var showStore = mode !== 'load' && storeName !== '';
            store.textContent = showStore ? storeName : '';
            store.hidden = !showStore;
        }
        if (body) {
            body.innerHTML = html;
            body.scrollTop = 0;
        }
        if (submit) submit.disabled = !!config.preview || !canSave;
        closeMoreMenuForLayer('control');
        sheet.hidden = false;
        if (backdrop) backdrop.hidden = false;
        document.body.classList.add('driver-control-open');
        syncDriverControlViewport();
        if (!sheet.hasAttribute('tabindex')) sheet.setAttribute('tabindex', '-1');
        try { sheet.focus({ preventScroll: true }); } catch (focusErr) { /* ignore */ }
        pushLayer('control');
    }

    function addDriverControlProduct(select) {
        var config = window.__DRIVER_CONTROL__ || {};
        var productId = String(select.value || '');
        if (!productId) return;
        var line = null;
        (config.load || []).concat(driverControlUsual).forEach(function (row) {
            if (!line && String(row.product_id) === productId) line = row;
        });
        var option = select.querySelector('option[value="' + productId + '"]');
        var addField = document.getElementById('driverControlAddField');
        var submit = document.getElementById('driverControlSubmit');
        select.value = '';
        if (!line || !addField) return;
        if (option) option.remove();
        var holder = document.createElement('div');
        holder.innerHTML = driverControlCountField('qty', { product_id: line.product_id, name: line.name, quantity: '' }, true);
        var field = holder.firstChild;
        addField.parentNode.insertBefore(field, addField);
        var note = addField.parentNode.querySelector('.driver-control-note');
        if (note) note.hidden = true;
        if (select.options.length <= 1) addField.hidden = true;
        if (submit) submit.disabled = !!config.preview;
        var input = field.querySelector('input');
        if (input) input.focus();
    }

    function stepDriverControlCount(stepBtn) {
        var field = stepBtn.closest('.driver-control-field');
        var input = field ? field.querySelector('input') : null;
        if (!input) return;
        var step = parseInt(stepBtn.getAttribute('data-control-step') || '0', 10) || 0;
        var current = parseInt(String(input.value || '').trim(), 10);
        if (!Number.isInteger(current) || current < 0) current = 0;
        input.value = String(Math.max(0, current + step));
    }

    function bindDriverControl() {
        document.querySelectorAll('[data-control]').forEach(function (btn) {
            if (btn.getAttribute('data-control-bound') === '1') return;
            btn.setAttribute('data-control-bound', '1');
            btn.addEventListener('click', function (event) {
                event.preventDefault();
                openDriverControl(btn.getAttribute('data-control') || 'load', btn);
            });
        });
        var back = document.getElementById('driverControlBack');
        if (back && back.getAttribute('data-control-bound') !== '1') {
            back.setAttribute('data-control-bound', '1');
            back.addEventListener('click', dismissDriverControlSheet);
        }
        var backdrop = document.getElementById('driverControlBackdrop');
        if (backdrop && backdrop.getAttribute('data-control-bound') !== '1') {
            backdrop.setAttribute('data-control-bound', '1');
            backdrop.addEventListener('click', dismissDriverControlSheet);
        }
        var sheet = document.getElementById('driverControlSheet');
        if (sheet && sheet.getAttribute('data-control-bound') !== '1') {
            sheet.setAttribute('data-control-bound', '1');
            sheet.addEventListener('click', function (event) {
                var stepBtn = event.target && event.target.closest ? event.target.closest('[data-control-step]') : null;
                if (stepBtn) stepDriverControlCount(stepBtn);
            });
            sheet.addEventListener('change', function (event) {
                if (event.target && event.target.id === 'driverControlAddPick') addDriverControlProduct(event.target);
            });
            // Typing replaces the number that is there instead of adding digits to it.
            sheet.addEventListener('focusin', function (event) {
                var input = event.target;
                if (input && input.tagName === 'INPUT' && typeof input.select === 'function') {
                    window.setTimeout(function () {
                        try { input.select(); } catch (err) { /* ignore */ }
                    }, 0);
                }
            });
            sheet.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') dismissDriverControlSheet();
            });
            var form = document.getElementById('driverControlForm');
            if (form) {
                form.addEventListener('submit', function (event) {
                    if ((window.__DRIVER_CONTROL__ || {}).preview) event.preventDefault();
                });
            }
            if (window.visualViewport) {
                window.visualViewport.addEventListener('resize', syncDriverControlViewport);
                window.visualViewport.addEventListener('scroll', syncDriverControlViewport);
            }
        }
    }

    function bindUnskipStopButtons(root) {
        (root || document).querySelectorAll('.unskip-stop-btn').forEach(function (btn) {
            if (btn.getAttribute('data-unskip-bound') === '1') return;
            btn.setAttribute('data-unskip-bound', '1');
            btn.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                if (btn.getAttribute('data-preview') === '1') {
                    alert(((window.__DRIVER_CONTROL__ || {}).labels || {}).previewOnly || '');
                    return;
                }
                submitUnskipStop(
                    btn.getAttribute('data-daily-order-id'),
                    btn.getAttribute('data-customer-name') || ''
                );
            });
        });
    }

    async function submitUnskipStop(dailyOrderId, customerName, options) {
        options = options || {};
        var orderId = parseInt(String(dailyOrderId || 0), 10);
        if (!orderId) return;
        var label = customerName ? '"' + customerName + '"' : di.this_stop;
        // Undo from the skip toast is already the driver's second, deliberate tap.
        if (!options.skipConfirm && !confirm(di.confirm_restore.replace(':label', label))) return;

        try {
            var body = new URLSearchParams();
            body.set('action', 'unskip_stop');
            body.set('daily_order_id', String(orderId));
            var csrf = document.querySelector('meta[name="csrf-token"]');
            if (csrf && csrf.getAttribute('content')) body.set('csrf_token', csrf.getAttribute('content'));
            var result = await routeFetchJson('complete_delivery.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            });
            var response = result.response;
            var data = result.data;
            if (!response.ok || !data || !data.success) {
                throw new Error((data && (data.error || data.message)) || di.unskip_error);
            }
            window.DriverRoute.afterStopUnskipped(orderId, data.message);
        } catch (err) {
            showSuccessToast(routeErrorText(err, di.unskip_error));
        }
    }

    function bindProblemButtons(root) {
        (root || document).querySelectorAll('.stop-problem-btn').forEach(function (btn) {
            if (btn.getAttribute('data-problem-bound') === '1') return;
            btn.setAttribute('data-problem-bound', '1');
            btn.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                openFailStopModal(
                    btn.getAttribute('data-daily-order-id'),
                    btn.getAttribute('data-assignment-id') || '',
                    btn.getAttribute('data-customer-name') || ''
                );
            });
        });
    }

    function bindFailStopButtons(root) {
        (root || document).querySelectorAll('.fail-stop-btn').forEach(function (btn) {
            if (btn.getAttribute('data-fail-bound') === '1') return;
            btn.setAttribute('data-fail-bound', '1');
            btn.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                var orderId = btn.getAttribute('data-daily-order-id');
                var assignmentId = btn.getAttribute('data-assignment-id') || '';
                var customerName = btn.getAttribute('data-customer-name') || '';
                if (btn.id === 'deliveryWizardFailBtn') {
                    var modal = document.getElementById('deliveryPhotoModal');
                    if (modal) {
                        orderId = modal.getAttribute('data-daily-order-id') || orderId;
                        assignmentId = modal.getAttribute('data-assignment-id') || assignmentId;
                        customerName = modal.getAttribute('data-customer-name') || customerName;
                    }
                }
                openFailStopModal(orderId, assignmentId, customerName);
            });
        });
    }

    var failModalState = { dailyOrderId: 0, assignmentId: 0, customerName: '', submitting: false };
    var problemDraftNotes = {};

    function rememberProblemNote() {
        var id = String(failModalState.dailyOrderId || '');
        if (!id || id === '0') return;
        var noteInput = document.getElementById('failStopNote');
        problemDraftNotes[id] = noteInput ? noteInput.value : '';
    }

    function forgetProblemNote(id) {
        var key = String(id || failModalState.dailyOrderId || '');
        if (key) delete problemDraftNotes[key];
        var noteInput = document.getElementById('failStopNote');
        if (noteInput) noteInput.value = '';
    }

    function syncFailReportButton() {
        var form = document.getElementById('failStopForm');
        var confirmBtn = document.getElementById('failStopConfirmBtn');
        if (!confirmBtn) return;
        var checked = form ? form.querySelector('input[name="reason_code"]:checked') : null;
        confirmBtn.disabled = !checked;
    }

    function failHqReasonLabel() {
        var form = document.getElementById('failStopForm');
        var checked = form ? form.querySelector('input[name="reason_code"]:checked') : null;
        if (!checked) return '';
        var chip = checked.closest('label');
        var span = chip ? chip.querySelector('span') : null;
        return (span ? span.textContent : checked.value || '').trim();
    }

    function updateFailHqLinks() {
        var wrap = document.getElementById('failStopHqLinks');
        if (!wrap) return;
        var phone = wrap.getAttribute('data-hq-phone') || '+14155091210';
        var digits = phone.replace(/\D+/g, '');
        var store = failModalState.customerName || '';
        var orderId = String(failModalState.dailyOrderId || '');
        var reason = failHqReasonLabel();
        var message = (di.hq_message || "Can't deliver: :store, order #:id, :reason")
            .replace(':store', store)
            .replace(':id', orderId)
            .replace(':reason', reason);
        var encoded = encodeURIComponent(message);
        var callLink = document.getElementById('failStopCallLink');
        var smsLink = document.getElementById('failStopSmsLink');
        var waLink = document.getElementById('failStopWaLink');
        if (callLink) callLink.setAttribute('href', 'tel:' + phone);
        if (smsLink) smsLink.setAttribute('href', 'sms:' + phone + '?body=' + encoded);
        if (waLink) waLink.setAttribute('href', 'https://wa.me/' + digits + '?text=' + encoded);
    }

    function openFailStopModal(dailyOrderId, assignmentId, customerName) {
        var modal = document.getElementById('failStopModal');
        if (!modal) return;
        failModalState.dailyOrderId = parseInt(String(dailyOrderId || 0), 10);
        failModalState.assignmentId = parseInt(String(assignmentId || 0), 10);
        failModalState.customerName = customerName || '';
        failModalState.submitting = false;
        var customerEl = document.getElementById('failStopModalCustomer');
        var orderInput = document.getElementById('failStopOrderId');
        var assignmentInput = document.getElementById('failStopAssignmentId');
        var noteInput = document.getElementById('failStopNote');
        var errorEl = document.getElementById('failStopError');
        var form = document.getElementById('failStopForm');
        if (customerEl) customerEl.textContent = customerName || '';
        if (orderInput) orderInput.value = String(failModalState.dailyOrderId);
        if (assignmentInput) assignmentInput.value = String(failModalState.assignmentId);
        if (noteInput) {
            var draftNote = problemDraftNotes[String(failModalState.dailyOrderId)];
            noteInput.value = draftNote == null ? '' : draftNote;
        }
        if (form) {
            form.querySelectorAll('input[name="reason_code"]').forEach(function (input) {
                input.checked = false;
            });
        }
        syncFailReportButton();
        if (noteInput && noteInput.getAttribute('data-draft-bound') !== '1') {
            noteInput.setAttribute('data-draft-bound', '1');
            noteInput.addEventListener('input', rememberProblemNote);
            noteInput.addEventListener('focus', function () {
                if (noteInput.scrollIntoView) {
                    noteInput.scrollIntoView({ block: 'center', inline: 'nearest' });
                }
            });
        }
        if (errorEl) {
            errorEl.hidden = true;
            errorEl.textContent = '';
        }
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('fail-stop-modal-open');
        paintProblemChips();
        pushLayer('problem');
        updateFailHqLinks();
        if (form && form.getAttribute('data-hq-bound') !== '1') {
            form.setAttribute('data-hq-bound', '1');
            form.addEventListener('change', function (event) {
                if (event.target && event.target.name === 'reason_code') {
                    syncFailReportButton();
                    updateFailHqLinks();
                }
            });
        }
    }

    function closeFailStopModal(opts) {
        opts = opts || {};
        var modal = document.getElementById('failStopModal');
        if (!modal) return;
        if (opts.fromPop) rememberProblemNote();
        else forgetProblemNote();
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('fail-stop-modal-open');
        failModalState.submitting = false;
        disarmNotOnRouteChip();
        if (!opts.fromPop) popLayerIfOurs('problem');
    }

    async function submitFailStop() {
        if (failModalState.submitting) return;
        var form = document.getElementById('failStopForm');
        var errorEl = document.getElementById('failStopError');
        var confirmBtn = document.getElementById('failStopConfirmBtn');
        if (!form) return;
        var reason = '';
        var checked = form.querySelector('input[name="reason_code"]:checked');
        if (checked) reason = String(checked.value || '');
        if (!reason) {
            if (errorEl) {
                errorEl.textContent = di.problem_reason_required || di.fail_reason_required || 'Pick a reason first.';
                errorEl.hidden = false;
            }
            if (confirmBtn) confirmBtn.disabled = true;
            return;
        }
        var note = String((document.getElementById('failStopNote') || {}).value || '').trim();
        if (reason === 'other' && !note) {
            if (errorEl) {
                errorEl.textContent = di.fail_other_note;
                errorEl.hidden = false;
            }
            return;
        }
        failModalState.submitting = true;
        if (confirmBtn) confirmBtn.disabled = true;
        try {
            var body = new URLSearchParams();
            body.set('action', 'report_failed_stop');
            body.set('daily_order_id', String(failModalState.dailyOrderId));
            body.set('assignment_id', String(failModalState.assignmentId));
            body.set('reason_code', reason);
            body.set('manager_note', note);
            var csrf = document.querySelector('meta[name="csrf-token"]');
            if (csrf && csrf.getAttribute('content')) {
                body.set('csrf_token', csrf.getAttribute('content'));
            }
            var failResult = await routeFetchJson('complete_delivery.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            });
            var data = failResult.data;
            if (!data || !data.success) {
                throw new Error((data && (data.error || data.message)) || di.fail_error);
            }
            closeFailStopModal();
            if (window.DriverRoute && window.DriverRoute.afterStopFailed) {
                window.DriverRoute.afterStopFailed(failModalState.dailyOrderId, data.message);
            }
        } catch (err) {
            failModalState.submitting = false;
            if (confirmBtn) confirmBtn.disabled = false;
            if (errorEl) {
                errorEl.textContent = routeErrorText(err, di.fail_error);
                errorEl.hidden = false;
            }
        }
    }

    function bindSkipStopButtons(root) {
        (root || document).querySelectorAll('.skip-stop-btn').forEach(function (btn) {
            if (btn.getAttribute('data-skip-bound') === '1') return;
            btn.setAttribute('data-skip-bound', '1');
            btn.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                openSkipStopModal(
                    btn.getAttribute('data-daily-order-id'),
                    btn.getAttribute('data-customer-name')
                );
            });
        });
    }

    function patchPrepStop(dailyOrderId, skipped) {
        var el = document.querySelector('#routePrepList .route-prep-stop[data-daily-order-id="' + String(dailyOrderId) + '"]');
        if (!el) return false;
        var name = el.getAttribute('data-customer-name') || '';
        var id = escapeHtml(String(dailyOrderId));
        el.classList.toggle('route-prep-stop--skipped', skipped);
        el.setAttribute('data-status', skipped ? 'cancelled' : 'pending');
        var actions = el.querySelector('.route-prep-stop-actions');
        if (actions) {
            if (skipped) {
                el._prepActionsHtml = actions.innerHTML;
                actions.innerHTML = '<button type="button" class="route-prep-action unskip-stop-btn" data-daily-order-id="' + id +
                    '" data-customer-name="' + escapeHtml(name) + '">' + escapeHtml(di.unskip_stop) + '</button>';
            } else {
                actions.innerHTML = el._prepActionsHtml ||
                    ('<button type="button" class="route-prep-action skip-stop-btn" data-daily-order-id="' + id + '" data-customer-name="' + escapeHtml(name) + '">' + escapeHtml(di.skip_stop || '') + '</button>' +
                    '<button type="button" class="route-prep-action route-prep-action--danger route-prep-remove" data-daily-order-id="' + id + '" data-customer-name="' + escapeHtml(name) + '">' + escapeHtml(di.prep_remove || '') + '</button>');
                actions.querySelectorAll('[data-skip-bound], [data-unskip-bound]').forEach(function (btn) {
                    btn.removeAttribute('data-skip-bound');
                    btn.removeAttribute('data-unskip-bound');
                });
            }
            bindSkipStopButtons(actions);
            bindUnskipStopButtons(actions);
        }
        var move = el.querySelector('.route-prep-move');
        if (!move && !skipped) {
            var top = el.querySelector('.route-prep-stop-top');
            if (top) {
                move = document.createElement('div');
                move.className = 'route-prep-move';
                move.innerHTML = '<button type="button" class="route-prep-move-btn route-prep-move-up" aria-label="' + escapeHtml(di.prep_move_up || '') + '">&#9650;</button>' +
                    '<button type="button" class="route-prep-move-btn route-prep-move-down" aria-label="' + escapeHtml(di.prep_move_down || '') + '">&#9660;</button>';
                top.appendChild(move);
            }
        }
        if (move) move.hidden = skipped;
        if (window.DriverRoutePrep && typeof window.DriverRoutePrep.listChanged === 'function') {
            window.DriverRoutePrep.listChanged();
        }
        return true;
    }

    function routeRoot() {
        return document.getElementById('driverRouteRoot');
    }

    function currentRouteView() {
        var root = routeRoot();
        return root && root.getAttribute('data-route-view') === 'route' ? 'route' : 'now';
    }

    var historyState = { ignorePop: false };
    var layerStack = [];
    var layerGuard = { suppress: false };

    function pushLayer(name) {
        if (layerGuard.suppress) return;
        if (!window.history || typeof window.history.pushState !== 'function') return;
        var state = window.history.state;
        if (state && state.driverLayer === name) {
            if (!layerStack.length || layerStack[layerStack.length - 1] !== name) layerStack.push(name);
            return;
        }
        try {
            window.history.pushState({ driverLayer: name }, '');
            layerStack.push(name);
        } catch (err) { /* ignore */ }
    }

    function popLayerIfOurs(name) {
        if (layerGuard.suppress) return;
        if (layerStack.length && layerStack[layerStack.length - 1] === name) layerStack.pop();
        var state = window.history ? window.history.state : null;
        if (state && state.driverLayer === name) {
            historyState.ignorePop = true;
            window.history.back();
        }
    }

    function forceDriverSheetsClosed() {
        var dateDisclosure = document.getElementById('routeDateDisclosure');
        var moreMenu = document.querySelector('.bakery-nav--driver .bakery-nav__more');
        layerGuard.suppress = true;
        if (dateDisclosure && dateDisclosure.open) dateDisclosure.open = false;
        if (moreMenu && moreMenu.open) moreMenu.open = false;
        layerGuard.suppress = false;
    }

    function closeNamedLayer(name) {
        if (name === 'more') {
            var moreMenu = document.querySelector('.bakery-nav--driver .bakery-nav__more');
            if (moreMenu && moreMenu.open) {
                layerGuard.suppress = true;
                moreMenu.open = false;
                layerGuard.suppress = false;
            }
            return true;
        }
        if (name === 'date') {
            var dateDisclosure = document.getElementById('routeDateDisclosure');
            if (dateDisclosure && dateDisclosure.open) {
                layerGuard.suppress = true;
                dateDisclosure.open = false;
                layerGuard.suppress = false;
            }
            return true;
        }
        if (name === 'capture') {
            var delivery = window.DriverDelivery;
            if (delivery && typeof delivery.isOpen === 'function' && delivery.isOpen()) {
                if (typeof delivery.isBusy === 'function' && delivery.isBusy()) {
                    pushLayer('capture');
                    return true;
                }
                delivery.closeModal();
            }
            return true;
        }
        if (name === 'control') {
            closeDriverControlSheet();
            return true;
        }
        if (name === 'problem') {
            var failModal = document.getElementById('failStopModal');
            if (failModal && !failModal.hidden) closeFailStopModal({ fromPop: true });
            return true;
        }
        if (name === 'sweep') {
            closeDriverSweep({ fromPop: true });
            return true;
        }
        if (name === 'adjust') {
            if (routeAdjust.open && reorderIsDirty()) {
                var discard = window.confirm(di.discard_changes || 'Discard changes?');
                if (!discard) {
                    pushLayer('adjust');
                    return true;
                }
            }
            if (routeAdjust.open) closeRouteAdjust(true, { fromPop: true });
            return true;
        }
        if (name === 'view-route') {
            if (currentRouteView() === 'route') setRouteView('now', { fromPop: true });
            return true;
        }
        return false;
    }

    function setRouteView(view, opts) {
        opts = opts || {};
        var root = routeRoot();
        if (!root || boot.prepMode) return;
        view = view === 'route' ? 'route' : 'now';
        var previous = currentRouteView();
        if (view === 'route' && document.body.classList.contains('now-capture-open') && window.DriverDelivery && typeof window.DriverDelivery.closeModal === 'function' && !window.DriverDelivery.isBusy()) {
            window.DriverDelivery.closeModal();
        }
        root.setAttribute('data-route-view', view);
        document.body.setAttribute('data-route-view', view);
        document.querySelectorAll('[data-route-view-target]').forEach(function (btn) {
            var on = btn.getAttribute('data-route-view-target') === view;
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
            btn.classList.toggle('is-active', on);
            if (btn.classList.contains('bakery-nav__direct')) {
                btn.classList.toggle('bakery-nav__direct--active', on);
            }
        });
        if (view === 'now' && routeAdjust.open) closeRouteAdjust(true);
        if (view === 'now') hideSuggestPreview();
        if (window.DriverRouteMap && typeof window.DriverRouteMap.setViewMode === 'function') {
            window.DriverRouteMap.setViewMode(view === 'route' ? 'day' : 'next');
        }
        if (view !== previous) {
            if (opts.push && view === 'route') pushLayer('view-route');
            if (!opts.fromPop && view === 'now' && previous === 'route') popLayerIfOurs('view-route');
        }
        syncWakeLock();
    }

    function initRouteView() {
        var root = routeRoot();
        if (!root) return;
        forceDriverSheetsClosed();
        if (!root.getAttribute('data-route-view')) root.setAttribute('data-route-view', 'now');
        if (history.state && history.state.driverLayer && typeof history.replaceState === 'function') {
            try { history.replaceState(null, ''); } catch (e) {}
        }
        setRouteView(currentRouteView());
        var routeQuery = null;
        try { routeQuery = new URLSearchParams(window.location.search); } catch (e) { routeQuery = null; }
        if (routeQuery && routeQuery.get('view') === 'route') {
            setRouteView('route');
        }
        if (routeQuery && routeQuery.get('problem') === '1') {
            var problemNav = document.getElementById('driverNavProblem');
            if (problemNav) problemNav.click();
        }

        window.bakeryClientRefreshHold = function () {
            var delivery = window.DriverDelivery;
            if (delivery && typeof delivery.isOpen === 'function' && delivery.isOpen()) return true;
            var failModal = document.getElementById('failStopModal');
            if (failModal && !failModal.hidden) return true;
            var dateSheet = document.getElementById('routeDateDisclosure');
            if (dateSheet && dateSheet.open) return true;
            var moreMenu = document.querySelector('.bakery-nav--driver .bakery-nav__more');
            if (moreMenu && moreMenu.open) return true;
            var controlSheet = document.getElementById('driverControlSheet');
            if (controlSheet && !controlSheet.hidden) return true;
            var sweepPanel = document.getElementById('driverSweep');
            if (sweepPanel && !sweepPanel.hidden) return true;
            return !!routeAdjust.open || dragState.active;
        };

        document.addEventListener('driver:capture-open', function () { pushLayer('capture'); });
        document.addEventListener('driver:capture-close', function () { popLayerIfOurs('capture'); });

        window.addEventListener('popstate', function () {
            if (historyState.ignorePop) {
                historyState.ignorePop = false;
                return;
            }
            var top = layerStack.length ? layerStack.pop() : '';
            if (top && closeNamedLayer(top)) return;
            var moreMenu = document.querySelector('.bakery-nav--driver .bakery-nav__more');
            if (moreMenu && moreMenu.open) {
                closeNamedLayer('more');
                return;
            }
            var dateSheet = document.getElementById('routeDateDisclosure');
            if (dateSheet && dateSheet.open) {
                closeNamedLayer('date');
                return;
            }
            var delivery = window.DriverDelivery;
            if (delivery && typeof delivery.isOpen === 'function' && delivery.isOpen()) {
                closeNamedLayer('capture');
                return;
            }
            var failModal = document.getElementById('failStopModal');
            if (failModal && !failModal.hidden) {
                closeNamedLayer('problem');
                return;
            }
            if (routeAdjust.open) {
                closeNamedLayer('adjust');
                return;
            }
            if (currentRouteView() === 'route') {
                closeNamedLayer('view-route');
            }
        });
    }

    var wakeLock = { sentinel: null, pending: false };

    function wakeLockWanted() {
        return !!boot.isToday && !boot.prepMode
            && document.visibilityState === 'visible'
            && currentRouteView() === 'now'
            && getActiveStops().length > 0;
    }

    function syncWakeLock() {
        if (!('wakeLock' in navigator)) return;
        if (wakeLockWanted()) {
            if (wakeLock.sentinel || wakeLock.pending) return;
            wakeLock.pending = true;
            navigator.wakeLock.request('screen').then(function (sentinel) {
                wakeLock.sentinel = sentinel;
                sentinel.addEventListener('release', function () { wakeLock.sentinel = null; });
            }).catch(function () { /* battery saver or no permission */ }).then(function () {
                wakeLock.pending = false;
            });
        } else if (wakeLock.sentinel) {
            var sentinel = wakeLock.sentinel;
            wakeLock.sentinel = null;
            sentinel.release().catch(function () { /* ignore */ });
        }
    }

    function initWakeLock() {
        document.addEventListener('visibilitychange', syncWakeLock);
        syncWakeLock();
    }

    var MAPS_APP_KEY = 'bakeryDriverMapsApp';

    function storedMapsApp() {
        try {
            var value = window.localStorage.getItem(MAPS_APP_KEY);
            if (value === 'google' || value === 'apple') return value;
        } catch (err) { /* ignore */ }
        return '';
    }

    function preferredMapsApp() {
        return storedMapsApp() || (/iPhone|iPad|iPod/i.test(navigator.userAgent || '') ? 'apple' : 'google');
    }

    function paintMapsAppChoice() {
        var current = preferredMapsApp();
        document.querySelectorAll('[data-maps-app]').forEach(function (btn) {
            btn.setAttribute('aria-pressed', btn.getAttribute('data-maps-app') === current ? 'true' : 'false');
        });
    }

    function setMapsApp(value) {
        if (value !== 'google' && value !== 'apple') return;
        try {
            window.localStorage.setItem(MAPS_APP_KEY, value);
        } catch (err) { /* ignore */ }
        applyNavigateLinks(document);
        paintMapsAppChoice();
    }

    function initMapsAppChoice() {
        paintMapsAppChoice();
    }

    function initDataSaverChoice() {
        var saver = window.DriverDataSaver;
        if (!saver) return;
        document.querySelectorAll('[data-data-saver]').forEach(function (btn) {
            var mode = btn.getAttribute('data-data-saver');
            var on = (mode === 'on' && saver.active) || (mode === 'off' && !saver.active);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function problemContextLines() {
        var stop = findRouteStop(failModalState.dailyOrderId);
        return stop ? parseStopLines(stop) : [];
    }

    function setProblemError(message) {
        var errorEl = document.getElementById('problemSheetError');
        if (!errorEl) return;
        errorEl.textContent = message || '';
        errorEl.hidden = !message;
    }

    async function postStopAction(body, fallbackError) {
        var csrf = document.querySelector('meta[name="csrf-token"]');
        if (csrf && csrf.getAttribute('content')) body.set('csrf_token', csrf.getAttribute('content'));
        var result = await routeFetchJson('complete_delivery.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
            credentials: 'same-origin'
        });
        var response = result.response;
        var data = result.data;
        if (!response.ok || !data || !data.success) {
            throw new Error((data && (data.error || data.message)) || fallbackError);
        }
        return data;
    }

    // "No está en mi ruta hoy" takes the stop off the route and tells the
    // office, so it takes two taps: the first arms the chip, the second sends.
    // The chip disarms on its own after a few seconds or when the sheet shuts.
    var NOT_ON_ROUTE_ARM_MS = 5000;

    function disarmNotOnRouteChip() {
        var chip = document.querySelector('[data-problem-action="not_on_route"]');
        if (!chip) return;
        clearTimeout(disarmNotOnRouteChip._timer);
        if (chip.getAttribute('data-armed') !== '1') return;
        chip.removeAttribute('data-armed');
        chip.classList.remove('is-armed');
        var original = chip.getAttribute('data-label');
        if (original) chip.textContent = original;
    }

    function armNotOnRouteChip() {
        var chip = document.querySelector('[data-problem-action="not_on_route"]');
        if (!chip) return true;
        if (chip.getAttribute('data-armed') === '1') {
            disarmNotOnRouteChip();
            return true;
        }
        if (!chip.getAttribute('data-label')) chip.setAttribute('data-label', chip.textContent || '');
        chip.setAttribute('data-armed', '1');
        chip.classList.add('is-armed');
        chip.textContent = di.problem_not_on_route_confirm || di.skip_stop || chip.getAttribute('data-label');
        clearTimeout(disarmNotOnRouteChip._timer);
        disarmNotOnRouteChip._timer = setTimeout(disarmNotOnRouteChip, NOT_ON_ROUTE_ARM_MS);
        return false;
    }

    async function runProblemAction(action) {
        var orderId = failModalState.dailyOrderId;
        if (!orderId || failModalState.submitting) return;
        setProblemError('');
        if (action === 'different_amount') {
            closeFailStopModal();
            var stop = findRouteStop(orderId);
            if (stop && openStopDeliveryFromEl(stop, { startStep: 'delivery' })) {
                var adjust = document.getElementById('deliveryAdjustDetails');
                if (adjust) adjust.open = true;
            }
            return;
        }
        if (action === 'not_on_route') {
            if (!armNotOnRouteChip()) return;
        } else {
            disarmNotOnRouteChip();
        }
        failModalState.submitting = true;
        try {
            var body = new URLSearchParams();
            if (action === 'not_on_route') {
                var note = String((document.getElementById('failStopNote') || {}).value || '').trim();
                body.set('action', 'skip_stop');
                body.set('daily_order_id', String(orderId));
                body.set('reason', note ? di.not_on_route_reason + ': ' + note : di.not_on_route_reason);
                var skipped = await postStopAction(body, di.skip_error);
                closeFailStopModal();
                window.DriverRoute.afterStopSkipped(orderId, skipped.message);
            } else if (action === 'empty_order') {
                body.set('action', 'flag_empty_order');
                body.set('daily_order_id', String(orderId));
                var flagged = await postStopAction(body, di.fail_error);
                closeFailStopModal();
                window.DriverRoute.afterOfficeFlag(orderId, flagged.message);
            }
        } catch (err) {
            setProblemError(routeErrorText(err, action === 'not_on_route' ? di.skip_error : di.fail_error));
        } finally {
            failModalState.submitting = false;
        }
    }

    function paintProblemChips() {
        var lines = problemContextLines();
        var pieces = lines.reduce(function (sum, line) { return sum + (Number(line[1]) || 0); }, 0);
        var empty = document.querySelector('[data-problem-action="empty_order"]');
        if (empty) empty.hidden = pieces > 0;
        setProblemError('');
    }

    function vanLoadedKey() {
        var root = routeRoot();
        if (!root) return '';
        return 'bakeryVanLoaded:' + (root.getAttribute('data-driver-id') || '0') + ':' + (root.getAttribute('data-date') || '');
    }

    function vanLoaded() {
        try {
            return window.localStorage.getItem(vanLoadedKey()) === '1';
        } catch (err) {
            return false;
        }
    }

    function syncLoadVan() {
        var manifest = document.querySelector('.driver-pickup-manifest');
        var show = !!manifest && !!manifest.querySelector('li') && !boot.prepMode && !!boot.isToday
            && getPastStops().length === 0 && getActiveStops().length > 0 && !vanLoaded();
        document.body.classList.toggle('now-load-van', show);
        if (!manifest) return;
        var button = document.getElementById('vanLoadedBtn');
        if (show && !button) {
            var body = manifest.querySelector('.driver-pickup-manifest-body') || manifest;
            button = document.createElement('button');
            button.type = 'button';
            button.id = 'vanLoadedBtn';
            button.className = 'route-btn route-btn--primary van-loaded-btn';
            button.textContent = di.load_van_done || '';
            body.appendChild(button);
        }
        if (button) button.hidden = !show;
        if (show && 'open' in manifest) manifest.open = true;
    }

    function markVanLoaded() {
        try {
            window.localStorage.setItem(vanLoadedKey(), '1');
        } catch (err) { /* ignore */ }
        var manifest = document.querySelector('.driver-pickup-manifest');
        if (manifest && 'open' in manifest) manifest.open = false;
        syncLoadVan();
    }

    function haversineMeters(a, b) {
        var rad = Math.PI / 180;
        var dLat = (b.lat - a.lat) * rad;
        var dLng = (b.lng - a.lng) * rad;
        var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
            Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
        return 6371000 * 2 * Math.atan2(Math.sqrt(h), Math.sqrt(1 - h));
    }

    function stopPoint(stopEl) {
        var lat = parseFloat(stopEl.getAttribute('data-lat') || '');
        var lng = parseFloat(stopEl.getAttribute('data-lng') || '');
        if (!isFinite(lat) || !isFinite(lng) || (lat === 0 && lng === 0)) return null;
        return { lat: lat, lng: lng };
    }

    function straightLineLabel(meters) {
        var feet = meters * 3.28084;
        if (feet < 1000) {
            return String(di.feet_short || ':n ft').replace(':n', String(Math.max(50, Math.round(feet / 50) * 50)));
        }
        return String(di.miles_short || ':n mi').replace(':n', (meters / 1609.344).toFixed(1));
    }

    // Order changes make Directions legs stale; straight lines cover the gap until
    // the map paints real drive times again (and are all a data-saver phone gets).
    function paintStraightLineLegs(resetDirections) {
        var previous = null;
        getActiveStops().forEach(function (stopEl) {
            var badge = stopEl.querySelector('[data-stop-leg]');
            var here = stopPoint(stopEl);
            if (badge && (resetDirections || badge.getAttribute('data-leg-source') !== 'directions')) {
                if (previous && here) {
                    badge.textContent = straightLineLabel(haversineMeters(previous, here));
                    badge.setAttribute('data-leg-source', 'line');
                    badge.hidden = false;
                } else {
                    badge.textContent = '';
                    badge.removeAttribute('data-leg-source');
                    badge.hidden = true;
                }
            }
            if (here) previous = here;
        });
    }

    var SNAPSHOT_KEY = 'bakeryDriverRouteSnapshot';
    var snapshotState = { hash: String(boot.snapshotHash || ''), busy: false, lastAt: Date.now() };
    var SNAPSHOT_MIN_GAP_MS = 20000;

    function storeSnapshot(data) {
        var root = routeRoot();
        if (!root) return;
        try {
            window.localStorage.setItem(SNAPSHOT_KEY, JSON.stringify({
                driver: root.getAttribute('data-driver-id') || '',
                date: root.getAttribute('data-date') || '',
                hash: data.hash,
                stops: data.stops,
                at: Date.now()
            }));
        } catch (err) { /* ignore quota */ }
    }

    function applySnapshot(stops) {
        var changed = false;
        var missing = false;
        var seen = {};
        (stops || []).forEach(function (row) {
            var id = String(row.id);
            seen[id] = true;
            var el = findRouteStop(id);
            if (!el) {
                missing = true;
                return;
            }
            var order = String(row.order == null ? '' : row.order);
            if ((el.getAttribute('data-route-order') || '') !== order) {
                el.setAttribute('data-route-order', order);
                changed = true;
            }
            var status = String(row.status || 'pending');
            if ((el.getAttribute('data-status') || 'pending') !== status) {
                el.setAttribute('data-status', status);
                updateStopStatusBadge(el, status);
                rebuildStopContactActions(el);
                if (status === 'pending' || status === 'in_transit') moveStopToActiveList(el);
                else moveStopToPastList(el);
                changed = true;
            }
        });
        document.querySelectorAll('#stopList .stop-item, #pastStopsList .stop-item').forEach(function (el) {
            if (!seen[String(el.getAttribute('data-daily-order-id') || '')]) {
                el.parentNode.removeChild(el);
                changed = true;
            }
        });
        var root = routeRoot();
        if (root && changed && !missing) root.setAttribute('data-total', String(document.querySelectorAll('#stopList .stop-item, #pastStopsList .stop-item').length));
        if (changed) {
            refreshRouteUi();
            showSuccessToast(di.route_updated);
        }
        var refresh = document.getElementById('nowStripRefresh');
        if (refresh) refresh.hidden = !missing;
    }

    async function refreshRouteSnapshot(opts) {
        opts = opts || {};
        var root = routeRoot();
        if (!root || boot.prepMode || snapshotState.busy) return;
        if (!opts.force && Date.now() - snapshotState.lastAt < SNAPSHOT_MIN_GAP_MS) return;
        var delivery = window.DriverDelivery;
        if (delivery && typeof delivery.isOpen === 'function' && delivery.isOpen()) return;
        if (routeAdjust.open || dragState.active) return;
        snapshotState.busy = true;
        snapshotState.lastAt = Date.now();
        try {
            var body = new URLSearchParams();
            body.set('action', 'route_snapshot');
            body.set('driver_id', root.getAttribute('data-driver-id') || '0');
            body.set('date', root.getAttribute('data-date') || '');
            body.set('hash', snapshotState.hash);
            // Wait-limited, so a stalled poll cannot leave busy set and stop
            // every later check.
            var result = await routeFetchJson('complete_delivery.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
                credentials: 'same-origin'
            });
            var data = result ? result.data : null;
            if (!data || !data.success || data.unchanged) return;
            snapshotState.hash = String(data.hash || '');
            storeSnapshot(data);
            applySnapshot(data.stops || []);
        } catch (err) {
            /* offline: keep the page as it is */
        } finally {
            snapshotState.busy = false;
        }
    }

    function initSnapshotRefresh() {
        if (!routeRoot() || boot.prepMode) return;
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') refreshRouteSnapshot();
        });
        window.addEventListener('bakery-outbox', function (event) {
            if (event && event.detail && event.detail.status === 'synced') refreshRouteSnapshot({ force: true });
        });
        window.addEventListener('online', function () { refreshRouteSnapshot({ force: true }); });
        var refresh = document.getElementById('nowStripRefresh');
        if (refresh) {
            refresh.addEventListener('click', function () { window.location.reload(); });
        }
    }

    function sweepPanel() {
        return document.getElementById('driverSweep');
    }

    function openDriverSweep() {
        var panel = sweepPanel();
        if (!panel) return;
        panel.hidden = false;
        panel.setAttribute('aria-hidden', 'false');
        document.body.classList.add('driver-sweep-open');
        pushLayer('sweep');
        var back = document.getElementById('driverSweepBack');
        if (back && back.focus) {
            try { back.focus({ preventScroll: true }); } catch (err) { back.focus(); }
        }
    }

    function closeDriverSweep(opts) {
        opts = opts || {};
        var panel = sweepPanel();
        if (panel && !panel.hidden) {
            panel.hidden = true;
            panel.setAttribute('aria-hidden', 'true');
        }
        document.body.classList.remove('driver-sweep-open');
        if (panel) {
            Array.prototype.forEach.call(panel.querySelectorAll('[data-sweep-stop]'), function (row) {
                if (row.getAttribute('aria-busy') === 'true' || row.getAttribute('data-sweep-outcome')) return;
                var box = row.querySelector('[data-sweep-followup]');
                if (box) {
                    box.hidden = true;
                    box.textContent = '';
                }
                var error = row.querySelector('[data-sweep-error]');
                if (error) {
                    error.hidden = true;
                    error.textContent = '';
                }
            });
        }
        if (!opts.fromPop) popLayerIfOurs('sweep');
    }

    function sweepStopData(row) {
        return {
            dailyOrderId: parseInt(row.getAttribute('data-order-id') || '0', 10),
            assignmentId: parseInt(row.getAttribute('data-assignment-id') || '0', 10),
            pieces: parseInt(row.getAttribute('data-pieces') || '0', 10),
            total: row.getAttribute('data-total') || '0.00',
            sendCash: row.getAttribute('data-send-cash') === '1',
            hasProof: row.getAttribute('data-has-proof') === '1'
        };
    }

    function sweepLock(row, locked) {
        row.setAttribute('aria-busy', locked ? 'true' : 'false');
        Array.prototype.forEach.call(row.querySelectorAll('button'), function (btn) {
            btn.disabled = !!locked;
        });
    }

    function sweepError(row, message) {
        var el = row.querySelector('[data-sweep-error]');
        if (!el) return;
        el.hidden = !message;
        el.textContent = message || '';
    }

    function refreshSweepChrome() {
        var list = document.getElementById('driverSweepList');
        var left = list ? list.querySelectorAll('[data-sweep-stop]:not([data-sweep-done="1"])').length : 0;
        var countEl = document.getElementById('driverSweepCount');
        if (countEl) countEl.textContent = String(left);
        var unrecorded = left === 1
            ? (di.sweep_unrecorded_one || di.sweep_unrecorded || '')
            : (di.sweep_unrecorded || '');
        var titleLabel = document.getElementById('driverSweepUnrecorded');
        if (titleLabel && unrecorded) titleLabel.textContent = unrecorded;
        var banner = document.getElementById('driverSweepBanner');
        if (banner) {
            var strong = banner.querySelector('strong');
            if (strong) strong.textContent = String(left);
            var bannerLabel = banner.querySelector('span');
            if (bannerLabel && unrecorded) bannerLabel.textContent = unrecorded;
            banner.hidden = left === 0;
        }
        var launch = document.getElementById('driverSweepOpen');
        if (launch) launch.hidden = left === 0;
        var done = document.getElementById('driverSweepDone');
        if (done) done.hidden = left !== 0;
    }

    function finishSweepRow(row, outcome, message) {
        if (!row || row.getAttribute('data-sweep-done') === '1') return;
        row.setAttribute('data-sweep-done', '1');
        refreshSweepChrome();
        var id = row.getAttribute('data-order-id');
        if (outcome === 'failed' && window.DriverRoute && typeof window.DriverRoute.afterStopFailed === 'function') {
            window.DriverRoute.afterStopFailed(id, message);
        } else if (window.DriverRoute && typeof window.DriverRoute.afterDeliveryComplete === 'function') {
            window.DriverRoute.afterDeliveryComplete(id, message);
        }
        row.hidden = true;
    }

    function sweepClone(id) {
        var tpl = document.getElementById(id);
        if (!tpl) return null;
        if (tpl.content && tpl.content.cloneNode) return tpl.content.cloneNode(true);
        var wrap = document.createElement('div');
        wrap.innerHTML = tpl.innerHTML;
        var frag = document.createDocumentFragment();
        while (wrap.firstChild) frag.appendChild(wrap.firstChild);
        return frag;
    }

    function showSweepFollowup(row, which) {
        var box = row.querySelector('[data-sweep-followup]');
        if (!box) return;
        box.hidden = false;
        box.textContent = '';
        var clone = sweepClone(which === 'proof' ? 'driverSweepProofReasons' : 'driverSweepFailReasons');
        if (clone) box.appendChild(clone);
    }

    function sweepLooksLikeLoginPage(raw) {
        var text = String(raw || '');
        return /login\.php/i.test(text) || /id=["']code["']/.test(text) || /name=["']code["']/.test(text);
    }

    function sweepSessionLost(response, raw) {
        if (response && response.redirected && /login\.php(?:[?#]|$)/i.test(response.url || '')) {
            return true;
        }
        if (response && (response.status === 401 || response.status === 403)) {
            return true;
        }
        return sweepLooksLikeLoginPage(raw);
    }

    function readSweepJson(response) {
        return response.text().then(function (raw) {
            if (sweepSessionLost(response, raw)) {
                var sessionError = new Error(di.session_expired || '');
                sessionError.sweepSession = true;
                throw sessionError;
            }
            try {
                return raw ? JSON.parse(raw) : null;
            } catch (err) {
                var parseError = new Error(di.could_not_complete_delivery || '');
                parseError.sweepBadBody = true;
                throw parseError;
            }
        });
    }

    window.bakerySweepSessionLost = sweepSessionLost;
    window.bakerySweepReadJson = readSweepJson;
    window.bakeryRefreshSweepChrome = refreshSweepChrome;

    function postSweep(row, body, requestId, outcome) {
        var stopId = row.getAttribute('data-order-id');
        var outbox = window.BakeryDriverOutbox;
        var offline = typeof navigator !== 'undefined' && navigator.onLine === false;
        sweepLock(row, true);
        sweepError(row, '');
        row.setAttribute('data-sweep-outcome', outcome);
        if (requestId) {
            row.setAttribute('data-sweep-request-id', String(requestId));
        }

        function markQueued() {
            if (row.getAttribute('data-sweep-done') === '1') return;
            sweepError(row, di.outbox_queued || 'Queued');
        }

        function queue() {
            if (!outbox || typeof outbox.enqueueConfirm !== 'function') {
                sweepLock(row, false);
                sweepError(row, di.offline_finish_blocked || di.could_not_complete_delivery || '');
                return;
            }
            var id = requestId || (typeof outbox.newId === 'function' ? outbox.newId('confirm') : '');
            outbox.enqueueConfirm({
                id: id,
                dailyOrderId: parseInt(stopId || '0', 10),
                body: body
            }).then(function (result) {
                if (result && result.id) {
                    row.setAttribute('data-sweep-request-id', String(result.id));
                }
                if (result && result.duplicate) {
                    var adopt = function (jobs) {
                        var existing = null;
                        (jobs || []).forEach(function (job) {
                            if (job && String(job.id) === String(result.id)) existing = job;
                        });
                        var existingOutcome = existing && /(?:^|&)action=report_failed_stop(?:&|$)/.test(String(existing.body || ''))
                            ? 'failed'
                            : 'delivered';
                        if (existing) {
                            row.setAttribute('data-sweep-outcome', existingOutcome);
                        }
                        sweepLock(row, false);
                        if (existing && existingOutcome === outcome) {
                            markQueued();
                        }
                    };
                    if (typeof outbox.list === 'function') {
                        outbox.list().then(adopt).catch(function () {
                            sweepLock(row, false);
                        });
                    } else {
                        sweepLock(row, false);
                    }
                    return;
                }
                markQueued();
            }).catch(function () {
                sweepLock(row, false);
                sweepError(row, di.could_not_complete_delivery || '');
            });
        }

        if (offline) {
            queue();
            return;
        }

        // Wait-limited: on a stalled link the row is queued like an offline
        // tap instead of staying locked.
        routeFetchTimed('complete_delivery.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            credentials: 'same-origin',
            body: body
        }, readSweepJson).then(function (data) {
            if (!data || !data.success) {
                var serverError = new Error((data && (data.error || data.message)) || di.could_not_complete_delivery || '');
                serverError.sweepServer = true;
                throw serverError;
            }
            finishSweepRow(row, outcome, data.message || '');
        }).catch(function (err) {
            if (err && err.sweepSession) {
                sweepLock(row, false);
                sweepError(row, di.session_expired || err.message || '');
                return;
            }
            if (err && err.sweepBadBody) {
                sweepLock(row, false);
                sweepError(row, di.could_not_complete_delivery || err.message || '');
                return;
            }
            if (err && err.sweepServer) {
                sweepLock(row, false);
                sweepError(row, err.message || di.could_not_complete_delivery || '');
                return;
            }
            queue();
        });
    }

    window.bakeryPostSweep = postSweep;
    window.bakeryConfirmSweepDelivered = confirmSweepDelivered;

    function confirmSweepDelivered(row, proofReason) {
        if (row.getAttribute('data-needs-sheet') === '1') {
            var stopEl = findRouteStop(row.getAttribute('data-order-id'));
            if (stopEl) openStopDeliveryFromEl(stopEl, { startStep: 'delivery', autoOpenCamera: false });
            return;
        }
        var stop = sweepStopData(row);
        var plan = bakerySweepPlanTap('delivered', stop, proofReason, '');
        if (!plan.posts) {
            showSweepFollowup(row, 'proof');
            return;
        }
        var outbox = window.BakeryDriverOutbox;
        var requestId = outbox && typeof outbox.newId === 'function' ? outbox.newId('confirm') : '';
        postSweep(row, bakerySweepConfirmBody(stop, requestId, proofReason), requestId, 'delivered');
    }

    function confirmSweepMissed(row, reason, note, label) {
        var stop = sweepStopData(row);
        stop.reasonLabel = label || reason;
        var plan = bakerySweepPlanTap('not_delivered', stop, reason, note);
        if (!plan.posts) return false;
        var officeNote = String(note || '').trim() || stop.reasonLabel;
        var outbox = window.BakeryDriverOutbox;
        var requestId = outbox && typeof outbox.newId === 'function' ? outbox.newId('fail') : '';
        postSweep(row, bakerySweepFailBody(stop, reason, officeNote, ''), requestId, 'failed');
        return true;
    }

    function initDriverSweep() {
        var panel = sweepPanel();
        if (!panel || panel.getAttribute('data-sweep-bound') === '1') return;
        panel.setAttribute('data-sweep-bound', '1');

        var openBtn = document.getElementById('driverSweepOpen');
        if (openBtn) openBtn.addEventListener('click', function () { openDriverSweep(); });
        var banner = document.getElementById('driverSweepBanner');
        if (banner) banner.addEventListener('click', function () { openDriverSweep(); });
        var back = document.getElementById('driverSweepBack');
        if (back) back.addEventListener('click', function () { closeDriverSweep(); });

        panel.addEventListener('click', function (event) {
            var target = event.target;
            if (!target || !target.closest) return;
            var row = target.closest('[data-sweep-stop]');
            if (!row || row.getAttribute('aria-busy') === 'true' || row.getAttribute('data-sweep-done') === '1') return;
            if (target.closest('[data-sweep-action="delivered"]')) {
                event.preventDefault();
                confirmSweepDelivered(row, '');
                return;
            }
            if (target.closest('[data-sweep-action="not_delivered"]')) {
                event.preventDefault();
                showSweepFollowup(row, 'fail');
                return;
            }
            var proofBtn = target.closest('[data-proof-reason]');
            if (proofBtn) {
                event.preventDefault();
                confirmSweepDelivered(row, proofBtn.getAttribute('data-proof-reason') || '');
                return;
            }
            var failBtn = target.closest('[data-fail-reason]');
            if (failBtn) {
                event.preventDefault();
                var code = failBtn.getAttribute('data-fail-reason') || '';
                var box = row.querySelector('[data-sweep-followup]');
                if (code === 'other') {
                    var noteWrap = box && box.querySelector('[data-sweep-note]');
                    var save = box && box.querySelector('[data-sweep-save-fail]');
                    if (noteWrap) noteWrap.hidden = false;
                    if (save) {
                        save.hidden = false;
                        save.setAttribute('data-fail-code', code);
                        save.setAttribute('data-fail-label', (failBtn.textContent || code).trim());
                    }
                    sweepError(row, '');
                    return;
                }
                var label = (failBtn.textContent || '').trim();
                if (!confirmSweepMissed(row, code, label, label)) {
                    sweepError(row, di.problem_reason_required || '');
                }
                return;
            }
            var saveFail = target.closest('[data-sweep-save-fail]');
            if (saveFail) {
                event.preventDefault();
                var noteInput = row.querySelector('[data-sweep-note-input]');
                var typed = noteInput ? String(noteInput.value || '').trim() : '';
                if (!typed) {
                    sweepError(row, di.fail_other_note || di.problem_reason_required || '');
                    return;
                }
                confirmSweepMissed(row, saveFail.getAttribute('data-fail-code') || 'other', typed, saveFail.getAttribute('data-fail-label') || '');
            }
        });

        window.addEventListener('bakery-outbox', function (event) {
            var detail = (event && event.detail) || {};
            if (detail.status !== 'synced') return;
            var requestId = String(detail.id || '');
            if (!requestId) return;
            var row = panel.querySelector('[data-sweep-stop][data-sweep-request-id="' + requestId.replace(/"/g, '') + '"]');
            if (!row || row.getAttribute('data-sweep-done') === '1') return;
            if (row.getAttribute('data-sweep-outcome')) {
                finishSweepRow(row, row.getAttribute('data-sweep-outcome'), di.outbox_synced || '');
            }
        });

        if (panel.getAttribute('data-auto-open') === '1') {
            var seenKey = 'bakerySweepSeen:' + String((window.__DRIVER_ROUTE_BOOT__ || {}).routeDate || '') + ':' + String(panel.getAttribute('data-driver-id') || '');
            var seen = false;
            try { seen = window.localStorage.getItem(seenKey) === '1'; } catch (err) { seen = false; }
            if (!seen) {
                try { window.localStorage.setItem(seenKey, '1'); } catch (err2) {}
            }
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (window.__DRIVER_PAGE_I18N__) di = window.__DRIVER_PAGE_I18N__;
        boot = window.__DRIVER_ROUTE_BOOT__ || boot;
        cleanInvalidRouteParams();
        applyDriverDates();
        bindOrientationChrome();
        applyNavigateLinks(document);
        refreshRouteUi();
        bindSkipStopButtons(document);
        bindUnskipStopButtons(document);
        bindDriverControl();
        bindFailStopButtons(document);
        bindProblemButtons(document);
        tryOpenStopFromUrl();

        var skipCancelBtn = document.getElementById('skipStopCancelBtn');
        var skipConfirmBtn = document.getElementById('skipStopConfirmBtn');
        var skipBackdrop = document.getElementById('skipStopModalBackdrop');
        var skipReasonInput = document.getElementById('skipStopReasonInput');
        if (skipCancelBtn) skipCancelBtn.addEventListener('click', closeSkipStopModal);
        if (skipBackdrop) skipBackdrop.addEventListener('click', closeSkipStopModal);
        if (skipConfirmBtn) skipConfirmBtn.addEventListener('click', submitSkipStop);
        if (skipReasonInput) {
            skipReasonInput.addEventListener('input', function () {
                skipReasonInput.classList.remove('is-invalid');
                var errorEl = document.getElementById('skipStopError');
                if (errorEl) errorEl.hidden = true;
            });
        }
        var failCancelBtn = document.getElementById('failStopCancelBtn');
        var failBackdrop = document.getElementById('failStopModalBackdrop');
        var failForm = document.getElementById('failStopForm');
        if (failCancelBtn) failCancelBtn.addEventListener('click', closeFailStopModal);
        if (failBackdrop) failBackdrop.addEventListener('click', closeFailStopModal);
        if (failForm) failForm.addEventListener('submit', function (event) {
            event.preventDefault();
            submitFailStop();
        });
        document.addEventListener('keydown', function (event) {
            var skipModal = document.getElementById('skipStopModal');
            var failModal = document.getElementById('failStopModal');
            if (event.key === 'Escape' && skipModal && !skipModal.hidden) {
                closeSkipStopModal();
            }
            if (event.key === 'Escape' && failModal && !failModal.hidden) {
                closeFailStopModal();
            }
        });

        var dayStrip = document.querySelector('.route-day-strip');
        var selectedDay = dayStrip && dayStrip.querySelector('.route-day-chip.is-selected');
        if (selectedDay && selectedDay.scrollIntoView) {
            selectedDay.scrollIntoView({ behavior: 'auto', block: 'nearest', inline: 'center' });
        }

        var dateDisclosure = document.getElementById('routeDateDisclosure');
        var dateNavToggle = document.getElementById('routeDateNavToggle');
        var dateNavOpen = document.getElementById('routeDayNavOpen');
        var dateBackdrop = document.getElementById('routeDateBackdrop');

        function syncRouteDateChrome() {
            var isOpen = !!(dateDisclosure && dateDisclosure.open);
            document.body.classList.toggle('route-date-sheet-open', isOpen);
            if (dateNavToggle) {
                dateNavToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                dateNavToggle.classList.toggle('bakery-nav__direct--active', isOpen);
            }
            if (dateNavOpen) {
                dateNavOpen.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            }
            if (dateBackdrop) {
                dateBackdrop.hidden = !isOpen;
            }
            if (isOpen && selectedDay && selectedDay.scrollIntoView) {
                selectedDay.scrollIntoView({ behavior: 'auto', block: 'nearest', inline: 'center' });
            }
        }

        if (dateDisclosure) {
            forceDriverSheetsClosed();
            dateDisclosure.addEventListener('toggle', function () {
                syncRouteDateChrome();
                if (layerGuard.suppress) return;
                if (dateDisclosure.open) pushLayer('date');
                else popLayerIfOurs('date');
            });
            syncRouteDateChrome();
        }

        var moreMenu = document.querySelector('.bakery-nav--driver .bakery-nav__more');
        if (moreMenu) {
            forceDriverSheetsClosed();
            moreMenu.addEventListener('toggle', function () {
                if (layerGuard.suppress) return;
                if (moreMenu.open) pushLayer('more');
                else popLayerIfOurs('more');
            });
        }

        if (dateNavToggle && dateDisclosure) {
            dateNavToggle.addEventListener('click', function () {
                dateDisclosure.open = !dateDisclosure.open;
            });
        }
        if (dateNavOpen && dateDisclosure) {
            dateNavOpen.addEventListener('click', function () {
                dateDisclosure.open = !dateDisclosure.open;
            });
        }
        if (dateBackdrop && dateDisclosure) {
            dateBackdrop.addEventListener('click', function () {
                dateDisclosure.open = false;
            });
        }
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && dateDisclosure && dateDisclosure.open) {
                dateDisclosure.open = false;
            }
        });

        var dateInput = document.getElementById('routeDateInput');
        if (dateInput) {
            dateInput.addEventListener('change', function () {
                if (!dateInput.value) return;
                var chosen = dateInput.value;
                var latest = dateInput.getAttribute('data-latest') || '';
                if (latest && chosen > latest) chosen = latest;
                document.body.classList.add('route-day-loading');
                window.location.assign(
                    '?driver_id=' + encodeURIComponent(dateInput.getAttribute('data-driver-id') || '0') +
                    '&date=' + encodeURIComponent(chosen)
                );
            });
        }

        document.querySelectorAll('.js-day-link').forEach(function (link) {
            link.addEventListener('click', function (event) {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                var href = link.href;
                document.body.classList.add('route-day-loading');
                var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                setTimeout(function () { window.location.assign(href); }, reduceMotion ? 0 : 110);
            });
        });

        var touchStart = null;
        var routeSurface = document.getElementById('driverRouteRoot');
        if (routeSurface) {
            routeSurface.addEventListener('touchstart', function (event) {
                if (document.body.classList.contains('photo-mode-open')) return;
                if (event.target.closest('a, button, input, select, textarea, summary, .route-day-strip, .route-day-nav, .route-date-disclosure, .route-date-dock, .route-date-backdrop, .order-details-container')) return;
                var touch = event.changedTouches && event.changedTouches[0];
                if (touch) touchStart = { x: touch.clientX, y: touch.clientY };
            }, { passive: true });
            routeSurface.addEventListener('touchend', function (event) {
                if (!touchStart) return;
                if (document.body.classList.contains('route-adjust-open')) {
                    touchStart = null;
                    return;
                }
                var touch = event.changedTouches && event.changedTouches[0];
                if (!touch) return;
                var dx = touch.clientX - touchStart.x;
                var dy = touch.clientY - touchStart.y;
                touchStart = null;
                if (Math.abs(dx) < 90 || Math.abs(dx) < Math.abs(dy) * 1.4) return;
                var targetUrl = dx < 0 ? boot.nextDayUrl : boot.previousDayUrl;
                if (!targetUrl) return;
                document.body.classList.add('route-day-loading');
                window.location.assign(String(targetUrl));
            }, { passive: true });
        }

        var root = document.getElementById('driverRouteRoot');
        var selectedId = root && root.getAttribute('data-driver-id');
        if (selectedId && parseInt(selectedId, 10) > 0) {
            try {
                localStorage.setItem('tracking_driver_id', String(selectedId));
            } catch (err) { /* ignore */ }
        }

        var pastDetails = document.getElementById('pastStopsDetails');
        function openPastHistory(button) {
            if (!pastDetails || button.disabled) return;
            pastDetails.hidden = false;
            pastDetails.open = true;
            setTimeout(function () {
                var target = document.querySelector('#pastStopsList .stop-item') || pastDetails;
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }, 50);
        }
        var completedButton = document.getElementById('routeCompletedButton');
        var pastButton = document.getElementById('routePastStopsButton');
        if (completedButton) completedButton.addEventListener('click', function () { openPastHistory(completedButton); });
        if (pastButton) pastButton.addEventListener('click', function () { openPastHistory(pastButton); });

        var reorderToggleAt = 0;
        function toggleReorderFromTap(event) {
            event.preventDefault();
            var now = Date.now();
            // A touchend and the click it synthesizes both reach this handler.
            // The second one used to close the mode the first one had just opened.
            if (now - reorderToggleAt < 450) return;
            reorderToggleAt = now;
            if (routeAdjust.open) {
                closeRouteAdjust(true);
            } else {
                openRouteAdjust();
            }
        }

        var reorderBtn = document.getElementById('routeAdjustToggle');
        if (reorderBtn) {
            reorderBtn.addEventListener('pointerup', function (event) {
                if (event.pointerType === 'mouse' || event.button > 0) return;
                toggleReorderFromTap(event);
            });
        }

        function bindOneTapDetails(root) {
            (root || document).querySelectorAll('details.bakery-nav__more, details.next-stop-more').forEach(function (details) {
                var summary = details.querySelector('summary');
                if (!summary || summary.getAttribute('data-one-tap') === '1') return;
                summary.setAttribute('data-one-tap', '1');
                var last = 0;
                function toggleOnce(event) {
                    event.preventDefault();
                    var now = Date.now();
                    if (now - last < 450) return;
                    last = now;
                    details.open = !details.open;
                }
                summary.addEventListener('pointerup', function (event) {
                    if (event.pointerType === 'mouse' || event.button > 0) return;
                    toggleOnce(event);
                });
                summary.addEventListener('click', function (event) {
                    // Native summary toggles on click. preventDefault keeps that
                    // from undoing the pointerup toggle, and mouse clicks toggle once.
                    toggleOnce(event);
                });
            });
        }
        bindOneTapDetails(document);

        document.addEventListener('click', function (e) {
            var targetEl = e.target && e.target.nodeType === 1 ? e.target : (e.target && e.target.parentElement);
            if (!targetEl || !targetEl.closest) return;
            var adjustToggle = targetEl.closest('#routeAdjustToggle');
            if (adjustToggle) {
                toggleReorderFromTap(e);
                return;
            }
            var changeNext = targetEl.closest('.change-next-btn');
            if (changeNext) {
                e.preventDefault();
                openRouteAdjust();
                return;
            }
            var cancelAdjust = targetEl.closest('#routeAdjustCancel');
            if (cancelAdjust) {
                e.preventDefault();
                closeRouteAdjust(true);
                return;
            }
            var saveAdjust = targetEl.closest('#routeAdjustSave');
            if (saveAdjust) {
                e.preventDefault();
                saveRouteAdjust();
                return;
            }
            var goNextBtn = targetEl.closest('.stop-go-next');
            if (goNextBtn) {
                e.preventDefault();
                e.stopPropagation();
                if (goNextInFlight || goNextBtn.getAttribute('aria-busy') === 'true') return;
                goNextBtn.disabled = true;
                goNextBtn.setAttribute('aria-busy', 'true');
                goNextNow(goNextBtn.getAttribute('data-daily-order-id')).catch(function (err) {
                    showSuccessToast(routeErrorText(err, di.route_order_error));
                }).then(function () {
                    goNextBtn.disabled = false;
                    goNextBtn.removeAttribute('aria-busy');
                });
                return;
            }
            var moveUpBtn = targetEl.closest('.stop-move-up, .stop-move-down');
            if (moveUpBtn) {
                e.preventDefault();
                e.stopPropagation();
                if (!routeAdjust.open) openRouteAdjust();
                moveStopInAdjust(moveUpBtn.getAttribute('data-daily-order-id'), moveUpBtn.classList.contains('stop-move-up') ? 'up' : 'down');
                return;
            }
            var problemBtn = targetEl.closest('.stop-problem-btn');
            if (problemBtn && problemBtn.getAttribute('data-problem-bound') !== '1') {
                e.preventDefault();
                e.stopPropagation();
                openFailStopModal(
                    problemBtn.getAttribute('data-daily-order-id'),
                    problemBtn.getAttribute('data-assignment-id') || '',
                    problemBtn.getAttribute('data-customer-name') || ''
                );
                return;
            }
            var stepBtn = targetEl.closest('[data-start-step]');
            if (stepBtn && stepBtn.getAttribute('data-photo-bound') !== '1' && window.DriverDelivery && typeof window.DriverDelivery.openModal === 'function') {
                e.preventDefault();
                e.stopPropagation();
                window.DriverDelivery.openModal({
                    driverId: parseInt(stepBtn.getAttribute('data-driver-id'), 10) || parseInt((routeRoot() && routeRoot().getAttribute('data-driver-id')) || '0', 10) || 0,
                    driverName: stepBtn.getAttribute('data-driver-name') || (routeRoot() && routeRoot().getAttribute('data-driver-name')) || '',
                    customerId: parseInt(stepBtn.getAttribute('data-customer-id'), 10) || 0,
                    dailyOrderId: parseInt(stepBtn.getAttribute('data-daily-order-id'), 10) || 0,
                    customerName: stepBtn.getAttribute('data-customer-name') || '',
                    address: stepBtn.getAttribute('data-address') || '',
                    date: stepBtn.getAttribute('data-date') || (routeRoot() && routeRoot().getAttribute('data-date')) || '',
                    assignmentId: parseInt(stepBtn.getAttribute('data-assignment-id'), 10) || 0,
                    photoMode: stepBtn.getAttribute('data-photo-mode') || 'capture',
                    startStep: stepBtn.getAttribute('data-start-step') || '',
                    autoOpenCamera: false
                });
                return;
            }
            var problemChip = targetEl.closest('[data-problem-action]');
            if (problemChip) {
                e.preventDefault();
                runProblemAction(problemChip.getAttribute('data-problem-action'));
                return;
            }
            var viewTarget = targetEl.closest('[data-route-view-target]');
            if (viewTarget) {
                e.preventDefault();
                setRouteView(viewTarget.getAttribute('data-route-view-target'), { push: true });
                return;
            }
            if (targetEl.closest('#routeSuggestBtn')) {
                e.preventDefault();
                suggestRouteOrder();
                return;
            }
            if (targetEl.closest('.route-suggest-accept')) {
                e.preventDefault();
                acceptSuggestedOrder();
                return;
            }
            if (targetEl.closest('.route-suggest-dismiss')) {
                e.preventDefault();
                hideSuggestPreview();
                return;
            }
            var notesBtn = targetEl.closest('#nextStopNotes');
            if (notesBtn) {
                var clamped = notesBtn.classList.toggle('is-clamped');
                notesBtn.setAttribute('aria-expanded', clamped ? 'false' : 'true');
                return;
            }
            if (targetEl.closest('#vanLoadedBtn')) {
                e.preventDefault();
                markVanLoaded();
                return;
            }
            if (targetEl.closest('#nowStripDate')) {
                e.preventDefault();
                var disclosure = document.getElementById('routeDateDisclosure');
                if (disclosure) disclosure.open = !disclosure.open;
                return;
            }
            if (targetEl.closest('#driverNavProblem')) {
                e.preventDefault();
                var nextCard = document.getElementById('nextStopCard');
                var problemOrderId = nextCard && nextCard.getAttribute('data-daily-order-id');
                var problemAssignmentId = nextCard && nextCard.getAttribute('data-assignment-id');
                var problemCustomer = nextCard && nextCard.getAttribute('data-customer-name');
                if (!problemOrderId) {
                    var heroStop = getActiveStops()[0];
                    if (heroStop) {
                        problemOrderId = heroStop.getAttribute('data-daily-order-id');
                        problemAssignmentId = heroStop.getAttribute('data-assignment-id');
                        problemCustomer = heroStop.getAttribute('data-customer-name');
                    }
                }
                if (problemOrderId) openFailStopModal(problemOrderId, problemAssignmentId || '', problemCustomer || '');
                return;
            }
            var saverToggle = targetEl.closest('[data-data-saver]');
            if (saverToggle && window.DriverDataSaver) {
                e.preventDefault();
                window.DriverDataSaver.set(saverToggle.getAttribute('data-data-saver'));
                return;
            }
            var heroOrdersToggle = targetEl.closest('#nextStopDetailsToggle');
            if (heroOrdersToggle) {
                e.preventDefault();
                var heroOrders = document.getElementById('nextStopOrderDetails');
                if (heroOrders) loadOrderDetails(heroOrders, heroOrdersToggle.getAttribute('data-daily-order-id') || '0');
                heroOrdersToggle.setAttribute('aria-expanded', heroOrders && heroOrders.style.display === 'block' ? 'true' : 'false');
                return;
            }
            var prepOrdersBtn = targetEl.closest('.route-prep-stop .stop-orders-btn');
            if (prepOrdersBtn) {
                e.preventDefault();
                var prepStop = prepOrdersBtn.closest('.route-prep-stop');
                var prepWrap = prepStop && prepStop.querySelector('.order-details-container');
                if (prepWrap) loadOrderDetails(prepWrap, prepOrdersBtn.getAttribute('data-daily-order-id') || '0');
                return;
            }
            var mapsChoice = targetEl.closest('[data-maps-app]');
            if (mapsChoice) {
                e.preventDefault();
                setMapsApp(mapsChoice.getAttribute('data-maps-app'));
                return;
            }

            var moreLines = targetEl.closest('.now-lines-more-btn');
            if (moreLines) {
                e.preventDefault();
                var moreCard = document.getElementById('nextStopCard');
                var moreId = moreCard && moreCard.getAttribute('data-daily-order-id');
                var moreStop = moreId && document.querySelector('#stopList .stop-item[data-daily-order-id="' + moreId + '"]');
                if (moreStop) {
                    nowLinesExpandedFor = moreId;
                    renderNextStop(moreStop);
                }
                return;
            }

            var stop = targetEl.closest('.stop-item');
            if (!stop) return;
            if (targetEl.closest('.contact-actions, .stop-row-actions, a, button, input, select, textarea, label, summary')) {
                return;
            }
            if (document.body.classList.contains('route-adjust-open')) {
                return;
            }
            var status = stop.getAttribute('data-status') || '';
            if (status === 'cancelled') return;
            // Main's tap (kept over the train's "open the delivery"): an open
            // stop in the list becomes the Now card. Delivered and failed rows
            // still open their delivery below.
            if (stop.closest('#stopList') && status !== 'delivered' && status !== 'failed') {
                var delivery = window.DriverDelivery;
                var openModal = document.getElementById('deliveryPhotoModal');
                var openId = openModal ? (openModal.getAttribute('data-daily-order-id') || '') : '';
                var tappedId = stop.getAttribute('data-daily-order-id') || '';
                if (delivery && typeof delivery.isOpen === 'function' && delivery.isOpen() && openId !== tappedId) {
                    if (typeof delivery.isBusy === 'function' && delivery.isBusy()) return;
                    if (typeof delivery.closeModal === 'function') delivery.closeModal();
                }
                nowLinesExpandedFor = '';
                renderNextStop(stop);
                setRouteView('now', { push: true });
                var card = document.getElementById('nextStopCard');
                if (card && card.scrollIntoView) card.scrollIntoView({ block: 'start' });
                return;
            }
            openStopDeliveryFromEl(stop, { autoOpenCamera: false });
        });

        function syncDriverChrome() {
            var nav = document.querySelector('.bakery-nav--focused');
            var dock = document.getElementById('routeStickyDock');
            if (nav) {
                var navH = Math.ceil(nav.getBoundingClientRect().height);
                if (navH > 0) document.body.style.setProperty('--driver-nav-h', navH + 'px');
            }
            var dockVisible = dock && !dock.hidden && dock.getAttribute('aria-hidden') !== 'true';
            if (dockVisible) {
                var dockH = Math.ceil(dock.getBoundingClientRect().height);
                if (dockH > 0) document.body.style.setProperty('--driver-dock-h', dockH + 'px');
            }
        }
        syncDriverChrome();
        window.addEventListener('resize', syncDriverChrome);
        window.addEventListener('orientationchange', syncDriverChrome);
        // The bar and the dock change height without a window resize: a label
        // wraps, the language changes, the dock shows for the first stop.
        if (typeof window.ResizeObserver === 'function') {
            var chromeObserver = new window.ResizeObserver(syncDriverChrome);
            var chromeNav = document.querySelector('.bakery-nav--focused');
            var chromeDock = document.getElementById('routeStickyDock');
            if (chromeNav) chromeObserver.observe(chromeNav);
            if (chromeDock) chromeObserver.observe(chromeDock);
        }

        bindReorderDrag();
        initRouteView();
        initDriverSweep();
        initWakeLock();
        initMapsAppChoice();
        initDataSaverChoice();
        initSnapshotRefresh();
        syncLoadVan();
        paintStraightLineLegs();
    });
})();
