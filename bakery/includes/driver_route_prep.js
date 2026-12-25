/**
 * Night-before route prep: add, remove, and auto-save reorder on a phone.
 */
(function () {
  'use strict';

  // The drive document stays in the back-forward cache while Add / remove stops
  // is open. A take-over reloads only this prep document, so the restored route
  // view still has the pre-take stop list until pageshow reloads it.
  var routeDocumentLoadedAt = Date.now();

  function markRouteDirty() {
    try {
      window.sessionStorage.setItem('bakeryRouteDirtyAt', String(Date.now()));
    } catch (err) {}
  }

  window.addEventListener('pageshow', function (event) {
    if (!event || !event.persisted) return;
    if (document.body && document.body.classList.contains('driver-route-prep')) return;
    var dirtyAt = 0;
    try {
      dirtyAt = Number(window.sessionStorage.getItem('bakeryRouteDirtyAt') || 0);
    } catch (err) {
      return;
    }
    if (dirtyAt > routeDocumentLoadedAt) {
      window.location.reload();
    }
  });

  function t(key, fallback, params) {
    var di = window.__DRIVER_PAGE_I18N__ || {};
    var value = di[key];
    var text = value == null || value === '' ? (fallback || key) : String(value);
    if (params) {
      Object.keys(params).forEach(function (name) {
        text = text.split(':' + name).join(String(params[name]));
        text = text.split('__' + name.toUpperCase() + '__').join(String(params[name]));
      });
    }
    return text;
  }

  function root() {
    return document.getElementById('routePrepRoot');
  }

  function toast(message) {
    var el = document.getElementById('routeSuccessToast');
    if (!el || !message) return;
    el.textContent = message;
    if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
      window.BakeryUI.enhanceToast(el);
    }
    el.hidden = false;
    el.classList.add('is-visible');
    window.setTimeout(function () {
      el.classList.remove('is-visible');
    }, 2200);
  }

  async function post(action, extra) {
    var node = root();
    if (!node) {
      return { ok: false, error: t('route_order_error', 'Could not update the route.') };
    }
    var body = 'action=' + encodeURIComponent(action)
      + '&driver_id=' + encodeURIComponent(node.getAttribute('data-driver-id') || '0')
      + '&date=' + encodeURIComponent(node.getAttribute('data-date') || '');
    Object.keys(extra || {}).forEach(function (key) {
      body += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(extra[key]);
    });
    try {
      var response = await fetch('complete_delivery.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body,
        credentials: 'same-origin'
      });
      var data = null;
      try {
        data = await response.json();
      } catch (ignore) {
        return { ok: false, error: t('route_order_error', 'Could not update the route.') };
      }
      if (!response.ok || !data) {
        return {
          ok: false,
          error: (data && (data.error || data.message)) || t('route_order_error', 'Could not update the route.')
        };
      }
      data.ok = true;
      return data;
    } catch (err) {
      return {
        ok: false,
        error: (err && err.message) || t('route_order_error', 'Could not update the route.')
      };
    }
  }

  function movableStops() {
    return Array.prototype.slice.call(document.querySelectorAll('#routePrepList .route-prep-stop:not(.route-prep-stop--locked):not(.route-prep-stop--skipped)'));
  }

  function paintMoveButtons() {
    var stops = movableStops();
    stops.forEach(function (el, index) {
      var up = el.querySelector('.route-prep-move-up');
      var down = el.querySelector('.route-prep-move-down');
      if (up) up.disabled = index === 0;
      if (down) down.disabled = index === stops.length - 1;
    });
    // Number the stops 1, 2, 3 in list order, like driver.php and My stops
    // (F68). Done stops carry data-visible-number="0" and keep their check
    // mark or dash; data-route-order stays as data only.
    var all = document.querySelectorAll('#routePrepList .route-prep-stop');
    var n = 0;
    for (var i = 0; i < all.length; i++) {
      var num = all[i].querySelector('.route-prep-stop-num');
      if (!num) continue;
      if (num.getAttribute('data-visible-number') === '0') continue;
      n++;
      num.textContent = String(n);
    }
  }

  var savingOrder = false;

  // True when the server took the list order. A failure is toasted here.
  async function saveCurrentOrder() {
    if (savingOrder) return false;
    var ids = movableStops().map(function (el) {
      return parseInt(el.getAttribute('data-daily-order-id') || '0', 10);
    }).filter(function (id) { return id > 0; });
    if (ids.length < 2) return true;
    savingOrder = true;
    document.body.classList.add('route-prep-saving');
    try {
      var data = await post('reorder_route', { order_ids: ids.join(',') });
      // complete_delivery.php answers a refused change with HTTP 200 and success: false.
      if (!data || !data.ok || data.success === false) {
        toast((data && data.error) || t('route_order_error', 'Could not update the route.'));
        return false;
      }
      (data.stops || []).forEach(function (row) {
        var el = document.querySelector('#routePrepList .route-prep-stop[data-daily-order-id="' + row.daily_order_id + '"]');
        if (!el) return;
        el.setAttribute('data-route-order', String(row.route_order));
      });
      paintMoveButtons();
      if (window.DriverRouteMap && typeof window.DriverRouteMap.refresh === 'function') {
        window.DriverRouteMap.refresh();
      }
    } catch (err) {
      toast((err && err.message) || t('route_order_error', 'Could not update the route.'));
      return false;
    } finally {
      savingOrder = false;
      document.body.classList.remove('route-prep-saving');
    }
    return true;
  }

  // Put the list back the way the server still has it after a refused save.
  function restoreOrder(list, children) {
    children.forEach(function (el) {
      list.appendChild(el);
    });
    paintMoveButtons();
  }

  async function moveStop(stopEl, direction) {
    var list = document.getElementById('routePrepList');
    if (!list || !stopEl) return;
    var stops = movableStops();
    var index = stops.indexOf(stopEl);
    var swapWith = direction === 'up' ? stops[index - 1] : stops[index + 1];
    if (!swapWith) return;
    var before = Array.prototype.slice.call(list.children);
    if (direction === 'up') {
      list.insertBefore(stopEl, swapWith);
    } else {
      list.insertBefore(swapWith, stopEl);
    }
    paintMoveButtons();
    if (await saveCurrentOrder()) {
      toast(t('route_order_saved', 'Route updated.'));
    } else {
      restoreOrder(list, before);
    }
  }

  // Go next on the map's stop sheet: this stop becomes the first of the route.
  // Resolves false when the save failed; the failure is already toasted.
  async function moveToFront(dailyOrderId) {
    var list = document.getElementById('routePrepList');
    var stops = movableStops();
    var stopEl = null;
    stops.forEach(function (el) {
      if (parseInt(el.getAttribute('data-daily-order-id') || '0', 10) === dailyOrderId) stopEl = el;
    });
    if (!list || !stopEl) {
      throw new Error(t('route_order_error', 'Could not update the route.'));
    }
    if (stops[0] === stopEl) return true;
    var before = Array.prototype.slice.call(list.children);
    list.insertBefore(stopEl, stops[0]);
    paintMoveButtons();
    if (await saveCurrentOrder()) {
      toast(t('route_order_saved', 'Route updated.'));
      return true;
    }
    restoreOrder(list, before);
    return false;
  }

  async function removeStop(stopEl) {
    var name = stopEl.getAttribute('data-customer-name') || '';
    var confirmText = t('prep_remove_confirm', 'Remove :name from your route? The order stays so packing can still fill it.', { name: name });
    if (!window.confirm(confirmText)) return;
    try {
      var data = await post('plan_remove_stop', {
        daily_order_id: stopEl.getAttribute('data-daily-order-id') || '0'
      });
      if (!data || !data.ok || data.success === false) {
        toast((data && data.error) || t('route_order_error', 'Could not update the route.'));
        return;
      }
      toast(data.message || t('prep_removed', 'Stop removed from your route.'));
      markRouteDirty();
      if (stopEl.parentNode) stopEl.parentNode.removeChild(stopEl);
      prepListChanged();
    } catch (err) {
      toast(err.message || t('route_order_error', 'Could not update the route.'));
    }
  }

  function openSheet() {
    var sheet = document.getElementById('routePrepSheet');
    if (!sheet) return;
    sheet.hidden = false;
    document.body.classList.add('route-prep-sheet-open');
    var input = document.getElementById('routePrepSearch');
    if (input) {
      input.value = '';
      window.setTimeout(function () { input.focus(); }, 50);
    }
    loadCandidates('');
  }

  function closeSheet() {
    var sheet = document.getElementById('routePrepSheet');
    if (sheet) sheet.hidden = true;
    document.body.classList.remove('route-prep-sheet-open');
  }

  function escapeHtml(value) {
    return window.BakeryUI.escapeHtml(value);
  }

  function candidateButton(row, approval) {
    if (row.state === 'mine') {
      return '<span class="route-prep-candidate-state">' + escapeHtml(t('prep_already', 'Already on your route', { name: row.customer_name })) + '</span>';
    }
    if (row.state === 'other') {
      var takeLabel = approval && approval.required
        ? t('prep_ask_manager', 'Ask manager')
        : t('prep_take', 'Take');
      return '<button type="button" class="route-prep-candidate-btn" data-take="1">' + escapeHtml(takeLabel) + '</button>';
    }
    return '<button type="button" class="route-prep-candidate-btn">' + escapeHtml(t('prep_add_this', 'Add')) + '</button>';
  }

  function renderCandidate(row, approval) {
    var meta = [];
    if (row.zone) meta.push(row.zone);
    if (row.pieces > 0) meta.push(t('prep_pieces', ':count pcs', { count: row.pieces, COUNT: row.pieces }));
    if (row.state === 'other' && row.assigned_driver_name) {
      meta.push(t('prep_on_other', ':name is on :driver\'s route', {
        name: row.customer_name,
        driver: row.assigned_driver_name
      }));
    }
    return '<article class="route-prep-candidate" data-customer-id="' + String(row.customer_id) + '" data-customer-name="' + escapeHtml(row.customer_name) + '" data-other-driver="' + escapeHtml(row.assigned_driver_name || '') + '">'
      + '<div><strong>' + escapeHtml(row.customer_name) + '</strong>'
      + '<p>' + escapeHtml(row.customer_address || '') + '</p>'
      + (meta.length ? '<p class="route-prep-candidate-meta">' + escapeHtml(meta.join(' · ')) + '</p>' : '')
      + '</div>' + candidateButton(row, approval) + '</article>';
  }

  function renderGroup(title, rows, approval) {
    if (!rows || !rows.length) return '';
    var html = '<section class="route-prep-group"><h3>' + escapeHtml(title) + '</h3>';
    rows.forEach(function (row) {
      html += renderCandidate(row, approval);
    });
    return html + '</section>';
  }

  function renderOtherRoutes(groups, approval) {
    var count = 0;
    (groups || []).forEach(function (group) {
      count += (group.stops || []).length;
    });
    if (!count) return '';
    var html = '<details class="route-prep-other-routes">'
      + '<summary><span>' + escapeHtml(t('prep_other_routes', 'On other drivers’ routes')) + '</span>'
      + '<span class="route-prep-other-routes-count">' + escapeHtml(t('prep_other_routes_count', ':count stops on other routes', { count: count, COUNT: count })) + '</span></summary>';
    (groups || []).forEach(function (group) {
      if (!group.stops || !group.stops.length) return;
      html += '<section class="route-prep-group"><h3>' + escapeHtml(group.driver_name || '') + '</h3>';
      group.stops.forEach(function (row) {
        html += renderCandidate(row, approval);
      });
      html += '</section>';
    });
    return html + '</details>';
  }

  var searchTimer = 0;
  var searchSeq = 0;

  async function loadCandidates(query) {
    var box = document.getElementById('routePrepResults');
    if (!box) return;
    var seq = ++searchSeq;
    box.innerHTML = '<p class="route-prep-results-status">' + escapeHtml((window.__BAKERY_I18N__ && window.__BAKERY_I18N__.loading) || '…') + '</p>';
    try {
      var data = await post('plan_search', { q: query || '' });
      if (seq !== searchSeq) return;
      if (!data || !data.ok) {
        box.innerHTML = '<p class="route-prep-results-status">' + escapeHtml((data && data.error) || t('route_order_error', 'Could not update the route.')) + '</p>';
        return;
      }
      var approval = data.take_approval || { required: false, mode: 'immediate' };
      var html = '';
      html += renderGroup(t('prep_unassigned', 'Needs a driver'), data.unassigned || [], approval);
      html += renderGroup(t('prep_usual', 'Usually on your route'), data.usual || [], approval);
      html += renderOtherRoutes(data.other_routes || [], approval);
      html += renderGroup(t('prep_matches', 'Matching stores'), data.matches || [], approval);
      if (!html) {
        html = '<p class="route-prep-results-status">' + escapeHtml(
          query ? t('prep_no_matches', 'No stores match that search.') : t('prep_no_suggestions', 'Search for a store to add it to this route.')
        ) + '</p>';
      }
      box.innerHTML = html;
    } catch (err) {
      if (seq !== searchSeq) return;
      box.innerHTML = '<p class="route-prep-results-status">' + escapeHtml(err.message || t('route_order_error', 'Could not update the route.')) + '</p>';
    }
  }

  async function addCandidate(card, take) {
    var customerId = card.getAttribute('data-customer-id') || '0';
    var name = card.getAttribute('data-customer-name') || '';
    var other = card.getAttribute('data-other-driver') || '';
    if (take) {
      var ok = window.confirm(t('prep_take_confirm', ':name is on :driver\'s route. Take this stop?', {
        name: name,
        driver: other
      }));
      if (!ok) return;
    }
    try {
      var data = await post('plan_add_stop', {
        customer_id: customerId,
        take: take ? '1' : '0'
      });
      if (!data || !data.ok) {
        toast((data && data.error) || t('route_order_error', 'Could not update the route.'));
        return;
      }
      if (!data.success && data.code === 'take_needs_approval') {
        toast(data.message || t('prep_take_needs_approval', 'A manager has to approve moving this stop.'));
        return;
      }
      if (!data.success && data.code === 'on_other_route') {
        var confirmed = window.confirm(t('prep_take_confirm', ':name is on :driver\'s route. Take this stop?', {
          name: data.customer_name || name,
          driver: data.other_driver_name || other
        }));
        if (!confirmed) return;
        data = await post('plan_add_stop', { customer_id: customerId, take: '1' });
        if (!data || !data.ok) {
          toast((data && data.error) || t('route_order_error', 'Could not update the route.'));
          return;
        }
      }
      if (!data.success) {
        toast(data.error || data.message || t('route_order_error', 'Could not update the route.'));
        return;
      }
      toast(data.message || t('prep_added', 'Added :name', { name: name }));
      markRouteDirty();
      appendAddedStop(card, data);
      prepListChanged();
    } catch (err) {
      toast(err.message || t('route_order_error', 'Could not update the route.'));
    }
  }

  function prepStopCount() {
    return document.querySelectorAll('#routePrepList .route-prep-stop').length;
  }

  function prepListChanged() {
    var list = document.getElementById('routePrepList');
    var empty = document.getElementById('routePrepEmpty');
    var count = prepStopCount();
    if (empty) empty.hidden = count > 0;
    var counts = document.querySelector('.route-prep-counts strong');
    if (counts) counts.textContent = t('prep_stops', ':count stops', { count: count, COUNT: count });
    if (list) paintMoveButtons();
    if (window.DriverRouteMap && typeof window.DriverRouteMap.refresh === 'function') {
      window.DriverRouteMap.refresh();
    }
  }

  function appendAddedStop(card, data) {
    var list = document.getElementById('routePrepList');
    var orderId = parseInt(String((data && data.daily_order_id) || 0), 10);
    if (!list || !card || orderId <= 0) return;
    if (list.querySelector('.route-prep-stop[data-daily-order-id="' + orderId + '"]')) return;
    var name = (data && data.customer_name) || card.getAttribute('data-customer-name') || '';
    var addressEl = card.querySelector('p');
    var address = addressEl ? addressEl.textContent : '';
    var metaEl = card.querySelector('.route-prep-candidate-meta');
    var meta = metaEl ? metaEl.textContent : '';
    var stop = document.createElement('article');
    stop.className = 'route-prep-stop route-prep-stop--added';
    stop.setAttribute('data-daily-order-id', String(orderId));
    stop.setAttribute('data-customer-id', card.getAttribute('data-customer-id') || '0');
    stop.setAttribute('data-customer-name', name);
    stop.setAttribute('data-status', 'pending');
    stop.setAttribute('data-route-order', String(prepStopCount() + 1));
    stop.innerHTML = '<div class="route-prep-stop-top">'
      + '<span class="route-prep-stop-num" aria-hidden="true"></span>'
      + '<div class="route-prep-stop-body">'
      + '<strong class="route-prep-stop-name">' + escapeHtml(name) + '</strong>'
      + '<p class="route-prep-stop-address">' + escapeHtml(address) + '</p>'
      + (meta ? '<p class="route-prep-stop-meta"><span>' + escapeHtml(meta) + '</span></p>' : '')
      + '</div>'
      + '<div class="route-prep-move">'
      + '<button type="button" class="route-prep-move-btn route-prep-move-up" aria-label="' + escapeHtml(t('prep_move_up', 'Move up')) + '">&#9650;</button>'
      + '<button type="button" class="route-prep-move-btn route-prep-move-down" aria-label="' + escapeHtml(t('prep_move_down', 'Move down')) + '">&#9660;</button>'
      + '</div></div>'
      + '<div class="route-prep-stop-actions">'
      + '<button type="button" class="route-prep-action route-prep-action--danger route-prep-remove" data-daily-order-id="' + orderId + '" data-customer-name="' + escapeHtml(name) + '">' + escapeHtml(t('prep_remove', 'Remove')) + '</button>'
      + '</div>';
    list.appendChild(stop);
    var button = card.querySelector('.route-prep-candidate-btn');
    if (button) {
      var state = document.createElement('span');
      state.className = 'route-prep-candidate-state';
      state.textContent = t('prep_already', 'Already on your route', { name: name });
      button.parentNode.replaceChild(state, button);
    }
  }

  window.DriverRoutePrep = { listChanged: prepListChanged, moveToFront: moveToFront };

  function bind() {
    if (!root()) return;
    paintMoveButtons();

    document.addEventListener('click', function (e) {
      if (e.target.closest('.js-route-prep-add')) {
        openSheet();
        return;
      }
      if (e.target.closest('#routePrepSheetClose')) {
        closeSheet();
        return;
      }
      var up = e.target.closest('.route-prep-move-up');
      if (up) {
        moveStop(up.closest('.route-prep-stop'), 'up');
        return;
      }
      var down = e.target.closest('.route-prep-move-down');
      if (down) {
        moveStop(down.closest('.route-prep-stop'), 'down');
        return;
      }
      var remove = e.target.closest('.route-prep-remove');
      if (remove) {
        var stopEl = remove.closest('.route-prep-stop');
        if (stopEl) removeStop(stopEl);
        return;
      }
      var addBtn = e.target.closest('.route-prep-candidate-btn');
      if (addBtn) {
        var card = addBtn.closest('.route-prep-candidate');
        if (card) addCandidate(card, addBtn.getAttribute('data-take') === '1');
      }
    });

    var search = document.getElementById('routePrepSearch');
    if (search) {
      search.addEventListener('input', function () {
        window.clearTimeout(searchTimer);
        var value = search.value;
        searchTimer = window.setTimeout(function () {
          loadCandidates(value);
        }, 220);
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }
})();
