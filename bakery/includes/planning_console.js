/**
 * Planning Console: strip day switch, client filters, drawer, in-page actions
 * and the carry-tonight estimate.
 *
 * Reads window.__PLANNING_CONSOLE__ (see bakery_planning_bootstrap). The only
 * URLs used are the four in boot.urls. POSTs go only to the allowlisted
 * actions below; includes/csrf.js adds the X-CSRF-Token header.
 *
 * Drawer quantities are saved as one batch per column: every changed line is
 * posted in turn to the same writer a single line would use, then the drawer is
 * refreshed once. Unsaved inputs are never thrown away without asking.
 */
(function () {
  'use strict';

  var boot = window.__PLANNING_CONSOLE__;
  var root = document.querySelector('[data-pc-root]');
  if (!boot || !root || !boot.urls) {
    return;
  }
  var urls = boot.urls;
  var t = boot.i18n || {};
  var dates = boot.dates || [];

  // Fixed action allowlist: action name -> endpoint key in boot.urls.
  var ACTIONS = {
    set_dated_quantity: 'daily',
    apply_standing_to_dated: 'daily',
    create_dated_order: 'daily',
    skip_dated_day: 'daily',
    undo_skip_dated_day: 'daily',
    save_order: 'som',
    save_route: 'routes'
  };

  var STORE_KEY = 'pc.state';
  var phoneMq = window.matchMedia ? window.matchMedia('(max-width: 767px)') : null;
  var midMq = window.matchMedia ? window.matchMedia('(max-width: 1023px)') : null;

  function isPhone() {
    return !!(phoneMq && phoneMq.matches);
  }

  function cssEscape(value) {
    if (window.CSS && typeof window.CSS.escape === 'function') {
      return window.CSS.escape(String(value));
    }
    return String(value).replace(/["\\\]\[]/g, '\\$&');
  }

  function selfUrl(params) {
    var u = new URL(urls.self, window.location.href);
    Object.keys(params).forEach(function (k) {
      u.searchParams.set(k, params[k]);
    });
    return u.toString();
  }

  /* ---------------- toast ---------------- */
  var toastEl = root.querySelector('[data-pc-toast]');
  var toastTimer = null;
  function toast(text, kind) {
    if (!toastEl) {
      return;
    }
    toastEl.textContent = text;
    toastEl.className = 'pc-toast' + (kind ? ' pc-toast--' + kind : '');
    if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
      window.BakeryUI.enhanceToast(toastEl);
    }
    toastEl.hidden = false;
    if (toastTimer) {
      window.clearTimeout(toastTimer);
    }
    if (kind !== 'busy') {
      toastTimer = window.setTimeout(function () {
        toastEl.hidden = true;
      }, kind === 'error' ? 6000 : 2500);
    }
  }
  function failText(message) {
    var base = t.save_failed || ':error';
    return base.split(':error').join(message ? String(message) : '');
  }

  /* ---------------- strip: day switch ---------------- */
  function setActiveDate(date) {
    root.querySelectorAll('[data-pc-col].is-active').forEach(function (el) {
      el.classList.remove('is-active');
    });
    root.querySelectorAll('[data-pc-col="' + cssEscape(date) + '"]').forEach(function (el) {
      el.classList.add('is-active');
    });
    root.querySelectorAll('[data-pc-day].is-active').forEach(function (el) {
      el.classList.remove('is-active');
    });
    var day = root.querySelector('[data-pc-day="' + cssEscape(date) + '"]');
    if (day) {
      day.classList.add('is-active');
    }
  }

  function scrollToColumn(date) {
    var wrap = root.querySelector('[data-pc-matrix]');
    var head = wrap ? wrap.querySelector('th[data-pc-col="' + cssEscape(date) + '"]') : null;
    if (!wrap || !head) {
      return;
    }
    var corner = wrap.querySelector('.pc-corner');
    var offset = corner ? corner.offsetWidth : 0;
    wrap.scrollTo({ left: Math.max(0, head.offsetLeft - offset), behavior: 'smooth' });
    var cells = root.querySelectorAll('[data-pc-col="' + cssEscape(date) + '"]');
    cells.forEach(function (el) {
      el.classList.add('is-highlight');
    });
    window.setTimeout(function () {
      cells.forEach(function (el) {
        el.classList.remove('is-highlight');
      });
    }, 1600);
  }

  root.addEventListener('click', function (ev) {
    var link = ev.target.closest('[data-pc-strip]');
    if (!link || !root.querySelector('[data-pc-matrix]')) {
      return;
    }
    var date = link.getAttribute('data-pc-strip');
    if (dates.indexOf(date) === -1) {
      return; // other dates follow the link
    }
    ev.preventDefault();
    setActiveDate(date);
    if (!isPhone()) {
      scrollToColumn(date);
    } else {
      var wrap = root.querySelector('[data-pc-matrix]');
      if (wrap) {
        wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }
  });

  /* ---------------- filters ---------------- */
  var searchInput = root.querySelector('[data-pc-search]');
  var currentState = '';
  var allowedStates = ['', 'attention', 'unrouted', 'missing', 'changed', 'carry', 'route_empty', 'not_recorded'];

  function readStoredState() {
    try {
      var v = window.localStorage.getItem(STORE_KEY);
      return allowedStates.indexOf(v) !== -1 ? v : '';
    } catch (e) {
      return '';
    }
  }
  function storeState(v) {
    try {
      window.localStorage.setItem(STORE_KEY, v);
    } catch (e) {
      // storage blocked: the filter still works for this view
    }
  }

  function rowMatchesState(row, state) {
    if (state === '') {
      return true;
    }
    if (state === 'attention') {
      return row.getAttribute('data-attention') === '1';
    }
    return !!row.querySelector('[data-pc-cell][data-state="' + cssEscape(state) + '"]');
  }

  function applyFilters() {
    var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
    var anyVisible = false;
    root.querySelectorAll('[data-pc-row]').forEach(function (row) {
      var name = row.getAttribute('data-name') || '';
      var show = (q === '' || name.indexOf(q) !== -1) && rowMatchesState(row, currentState);
      row.hidden = !show;
      anyVisible = anyVisible || show;
    });
    root.querySelectorAll('[data-pc-zone]').forEach(function (zone) {
      zone.hidden = !zone.querySelector('[data-pc-row]:not([hidden])');
    });
    var empty = root.querySelector('[data-pc-empty]');
    if (empty) {
      empty.hidden = anyVisible || !root.querySelector('[data-pc-row]');
    }
    root.querySelectorAll('[data-pc-filter]').forEach(function (chip) {
      var on = chip.getAttribute('data-pc-filter') === currentState;
      chip.classList.toggle('is-on', on);
      chip.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }

  root.addEventListener('click', function (ev) {
    var chip = ev.target.closest('[data-pc-filter]');
    if (!chip) {
      return;
    }
    var v = chip.getAttribute('data-pc-filter') || '';
    currentState = allowedStates.indexOf(v) !== -1 ? v : '';
    storeState(currentState);
    applyFilters();
  });
  if (searchInput) {
    searchInput.addEventListener('input', applyFilters);
  }

  /* ---------------- drawer ---------------- */
  var drawerEl = root.querySelector('[data-pc-drawer]');
  var lastTrigger = null;
  var drawerSeq = 0;

  function setDrawerUrl(customerId, on) {
    if (!window.history || !window.history.replaceState) {
      return;
    }
    var u = new URL(window.location.href);
    if (customerId) {
      u.searchParams.set('customer_id', customerId);
      u.searchParams.set('on', on);
    } else {
      u.searchParams.delete('customer_id');
      u.searchParams.delete('on');
    }
    window.history.replaceState(null, '', u.toString());
  }

  function fetchDrawer(customerId, on) {
    // lens and date ride along so the drawer's links come back to this view.
    return fetch(selfUrl({ part: 'drawer', customer_id: customerId, on: on, lens: boot.lens || 'today', date: boot.date || '' }), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (res) {
      return res.json().catch(function () {
        return null;
      }).then(function (json) {
        return { res: res, json: json };
      });
    });
  }

  function focusDrawer() {
    var target = drawerEl.querySelector('[data-pc-close]') || drawerEl;
    if (target === drawerEl) {
      drawerEl.setAttribute('tabindex', '-1');
    }
    target.focus();
  }

  function openDrawer(customerId, on, trigger) {
    if (!drawerEl || batchRunning) {
      return;
    }
    if (!drawerEl.hidden && !confirmLeave()) {
      return;
    }
    lastTrigger = trigger || null;
    var seq = ++drawerSeq;
    drawerEl.hidden = false;
    drawerEl.setAttribute('aria-busy', 'true');
    drawerEl.innerHTML = '<p class="pc-drawer__loading">' + escapeHtml(t.loading || '') + '</p>';
    fetchDrawer(customerId, on).then(function (r) {
      if (seq !== drawerSeq) {
        return;
      }
      drawerEl.removeAttribute('aria-busy');
      if (r.res.status === 401 || r.res.status === 403) {
        drawerEl.innerHTML = '<p class="pc-drawer__loading">' + escapeHtml(t.session_expired || '') + '</p>';
        return;
      }
      if (!r.res.ok || !r.json || r.json.ok !== true) {
        drawerEl.innerHTML = '<p class="pc-drawer__loading">' + escapeHtml(failText(r.json && r.json.error)) + '</p>';
        return;
      }
      drawerEl.innerHTML = r.json.html;
      setDrawerUrl(customerId, on);
      focusDrawer();
    }).catch(function () {
      if (seq !== drawerSeq) {
        return;
      }
      drawerEl.removeAttribute('aria-busy');
      drawerEl.innerHTML = '<p class="pc-drawer__loading">' + escapeHtml(t.network_error || '') + '</p>';
    });
  }

  function closeDrawer() {
    if (!drawerEl || drawerEl.hidden || batchRunning) {
      return;
    }
    if (!confirmLeave()) {
      return;
    }
    drawerSeq++;
    drawerEl.hidden = true;
    drawerEl.innerHTML = '';
    setDrawerUrl(null, null);
    if (lastTrigger && document.body.contains(lastTrigger)) {
      lastTrigger.focus();
    }
    lastTrigger = null;
  }

  /* ---------------- drawer inputs: dirty state ---------------- */
  var batchRunning = false;

  function drawerBody() {
    return drawerEl ? drawerEl.querySelector('[data-pc-drawer-body]') : null;
  }

  function lineInputs(field) {
    var body = drawerBody();
    if (!body) {
      return [];
    }
    return Array.prototype.slice.call(body.querySelectorAll('input[data-pc-line][data-pc-field="' + cssEscape(field) + '"]'));
  }

  function isDirtyInput(input) {
    return String(input.value).trim() !== String(input.getAttribute('data-orig'));
  }

  function dirtyInputs(field) {
    return lineInputs(field).filter(isDirtyInput);
  }

  function drawerDirty() {
    return dirtyInputs('standing').length > 0 || dirtyInputs('dated').length > 0;
  }

  function bodyText(attr) {
    var body = drawerBody();
    return (body && body.getAttribute(attr)) || '';
  }

  // True when nothing is unsaved, or the user agrees to drop it.
  function confirmLeave() {
    if (!drawerDirty()) {
      return true;
    }
    return window.confirm(bodyText('data-pc-dirty-text'));
  }

  function markDirty(input) {
    input.classList.toggle('is-dirty', isDirtyInput(input));
  }

  root.addEventListener('input', function (ev) {
    var input = ev.target.closest ? ev.target.closest('input[data-pc-line]') : null;
    if (input) {
      markDirty(input);
    }
  });

  window.addEventListener('beforeunload', function (ev) {
    if (drawerEl && !drawerEl.hidden && drawerDirty()) {
      ev.preventDefault();
      ev.returnValue = '';
    }
  });

  function escapeHtml(s) {
    return window.BakeryUI.escapeHtml(s);
  }

  root.addEventListener('click', function (ev) {
    var cell = ev.target.closest('[data-pc-cell]');
    if (cell) {
      ev.preventDefault();
      openDrawer(cell.getAttribute('data-customer'), cell.getAttribute('data-date'), cell);
      return;
    }
    var opener = ev.target.closest('[data-pc-open-drawer]');
    if (opener) {
      ev.preventDefault();
      openDrawer(opener.getAttribute('data-customer'), opener.getAttribute('data-date'), opener);
      return;
    }
    if (ev.target.closest('[data-pc-close]')) {
      ev.preventDefault();
      closeDrawer();
    }
  });

  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && drawerEl && !drawerEl.hidden) {
      closeDrawer();
    }
  });

  /* ---------------- refresh after a save ---------------- */
  function findCell(customerId, date) {
    return root.querySelector('[data-pc-cell][data-customer="' + cssEscape(customerId) + '"][data-date="' + cssEscape(date) + '"]');
  }

  function markRowStale(customerId) {
    var row = root.querySelector('[data-pc-row][data-customer="' + cssEscape(customerId) + '"]');
    if (row) {
      row.classList.add('pc-row--stale');
      row.setAttribute('title', t.row_stale || '');
    }
  }

  // keepDrawer: refresh only the matrix cell, so unsaved inputs in the drawer survive.
  function refreshAfterSave(customerId, date, keepDrawer) {
    if (!customerId || !date) {
      return Promise.resolve();
    }
    markRowStale(customerId);
    return fetchDrawer(customerId, date).then(function (r) {
      if (!r.res.ok || !r.json || r.json.ok !== true) {
        return;
      }
      var cell = findCell(customerId, date);
      if (cell && r.json.cell_html) {
        cell.outerHTML = r.json.cell_html;
      }
      var body = drawerBody();
      if (!keepDrawer && body && body.getAttribute('data-customer') === String(customerId) && body.getAttribute('data-date') === String(date)) {
        drawerEl.innerHTML = r.json.html;
      }
    }).catch(function () {
      // the save went through; the row is already marked stale
    });
  }

  /* ---------------- actions ---------------- */
  function buildPayload(btn, name) {
    var payload;
    try {
      payload = JSON.parse(btn.getAttribute('data-pc-payload') || '{}');
    } catch (e) {
      return null;
    }
    if (!payload || typeof payload !== 'object') {
      return null;
    }
    payload.action = name;
    var inputId = btn.getAttribute('data-pc-input');
    if (inputId) {
      var input = document.getElementById(inputId);
      if (!input) {
        return null;
      }
      var field = btn.getAttribute('data-pc-input-field') || 'quantity';
      var raw = String(input.value).trim();
      if (!/^\d+$/.test(raw)) {
        return null;
      }
      payload[field] = parseInt(raw, 10);
    }
    return payload;
  }

  root.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-pc-action]');
    if (!btn || btn.disabled) {
      return;
    }
    ev.preventDefault();
    var name = btn.getAttribute('data-pc-action');
    if (!Object.prototype.hasOwnProperty.call(ACTIONS, name)) {
      return;
    }
    var endpointKey = ACTIONS[name];
    if (btn.getAttribute('data-pc-endpoint') !== endpointKey || !urls[endpointKey]) {
      return;
    }
    var payload = buildPayload(btn, name);
    if (!payload) {
      toast(failText(''), 'error');
      return;
    }
    if (batchRunning) {
      return;
    }
    // A single action refreshes the whole drawer afterwards: ask before dropping typed quantities.
    if (drawerEl && drawerEl.contains(btn) && !confirmLeave()) {
      return;
    }
    var confirmText = btn.getAttribute('data-confirm');
    if (confirmText && !window.confirm(confirmText)) {
      return;
    }
    var scope = btn.closest('[data-customer][data-date]');
    var customerId = payload.customer_id || (scope ? scope.getAttribute('data-customer') : '');
    var date = payload.date || (scope ? scope.getAttribute('data-date') : '');
    var body = new URLSearchParams();
    Object.keys(payload).forEach(function (k) {
      body.append(k, payload[k]);
    });
    btn.disabled = true;
    toast(t.saving || '', 'busy');
    fetch(urls[endpointKey], {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      body: body
    }).then(function (res) {
      return res.json().catch(function () {
        return null;
      }).then(function (json) {
        if (res.status === 401 || res.status === 403) {
          toast(t.session_expired || '', 'error');
          btn.disabled = false;
          return;
        }
        if (res.ok && json && json.success === true) {
          var noneText = btn.getAttribute('data-pc-none-text');
          toast(noneText && json.added === 0 ? noneText : (t.saved || ''), 'ok');
          var item = btn.closest('[data-pc-insight]') || btn.closest('.pc-gaps__row');
          if (item) {
            item.classList.add('pc-ins--done');
          } else {
            btn.disabled = false;
          }
          return refreshAfterSave(customerId, date);
        }
        btn.disabled = false;
        toast(failText((json && (json.error || json.message)) || res.status), 'error');
      });
    }).catch(function () {
      btn.disabled = false;
      toast(t.network_error || '', 'error');
    });
  });

  /* ---------------- drawer batch saves ---------------- */
  function formatCount(n) {
    try {
      return Number(n).toLocaleString('en-US');
    } catch (e) {
      return String(n);
    }
  }

  function setBatchLock(on) {
    batchRunning = on;
    var body = drawerBody();
    if (!body) {
      return;
    }
    body.querySelectorAll('input[data-pc-line], [data-pc-batch], [data-pc-zero], [data-pc-restore], [data-pc-action], [data-pc-close]').forEach(function (el) {
      el.disabled = on;
    });
    if (on) {
      body.setAttribute('aria-busy', 'true');
    } else {
      body.removeAttribute('aria-busy');
    }
  }

  function productName(input) {
    var row = input.closest('tr');
    return (row && row.getAttribute('data-pc-product')) || '';
  }

  function postOne(name, payload) {
    var endpointKey = ACTIONS[name];
    var body = new URLSearchParams();
    Object.keys(payload).forEach(function (k) {
      body.append(k, payload[k]);
    });
    return fetch(urls[endpointKey], {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      body: body
    }).then(function (res) {
      return res.json().catch(function () {
        return null;
      }).then(function (json) {
        return { res: res, json: json };
      });
    });
  }

  // field: 'standing' (save_order, every future weekday) or 'dated' (set_dated_quantity, this day).
  function runBatch(field) {
    if (batchRunning) {
      return;
    }
    var body = drawerBody();
    if (!body) {
      return;
    }
    var name = field === 'standing' ? 'save_order' : 'set_dated_quantity';
    var endpointKey = ACTIONS[name];
    if (!urls[endpointKey]) {
      return;
    }
    var inputs = dirtyInputs(field);
    if (!inputs.length) {
      toast(bodyText('data-pc-none-text'), 'ok');
      return;
    }
    var jobs = [];
    for (var i = 0; i < inputs.length; i++) {
      var input = inputs[i];
      var raw = String(input.value).trim();
      var payload = null;
      try {
        payload = JSON.parse(input.getAttribute('data-pc-payload') || '{}');
      } catch (e) {
        payload = null;
      }
      if (!/^\d+$/.test(raw) || !payload || payload.action !== name
        || input.getAttribute('data-pc-line-action') !== name || input.getAttribute('data-pc-line-endpoint') !== endpointKey) {
        toast(failText(productName(input)), 'error');
        input.focus();
        return;
      }
      payload.quantity = parseInt(raw, 10);
      jobs.push({ input: input, payload: payload });
    }
    if (field === 'standing') {
      var btn = body.querySelector('[data-pc-batch="standing"]');
      var text = jobs.length === 1
        ? (btn && btn.getAttribute('data-confirm-one'))
        : (btn && btn.getAttribute('data-confirm-many') || '').split('%COUNT%').join(formatCount(jobs.length));
      if (text && !window.confirm(text)) {
        return;
      }
    }
    var customerId = body.getAttribute('data-customer');
    var date = body.getAttribute('data-date');
    var other = field === 'standing' ? 'dated' : 'standing';
    var saved = 0;
    body.querySelectorAll('tr.is-failed').forEach(function (row) {
      row.classList.remove('is-failed');
    });
    setBatchLock(true);
    toast(t.saving || '', 'busy');
    var chain = Promise.resolve(true);
    jobs.forEach(function (job) {
      chain = chain.then(function (ok) {
        if (!ok) {
          return false;
        }
        return postOne(name, job.payload).then(function (r) {
          if (r.res.status === 401 || r.res.status === 403) {
            toast(t.session_expired || '', 'error');
            return false;
          }
          if (r.res.ok && r.json && r.json.success === true) {
            // Saved: this line is no longer dirty, so a retry never posts it twice.
            job.input.setAttribute('data-orig', String(job.payload.quantity));
            markDirty(job.input);
            saved++;
            return true;
          }
          var row = job.input.closest('tr');
          if (row) {
            row.classList.add('is-failed');
          }
          toast(failText(productName(job.input) + ': ' + ((r.json && (r.json.error || r.json.message)) || r.res.status)), 'error');
          return false;
        }, function () {
          var row = job.input.closest('tr');
          if (row) {
            row.classList.add('is-failed');
          }
          toast(t.network_error || '', 'error');
          return false;
        });
      });
    });
    chain.then(function (allOk) {
      setBatchLock(false);
      if (!allOk) {
        // Keep every unsaved input. Lines that did save still refresh the matrix cell.
        if (saved > 0) {
          refreshAfterSave(customerId, date, true);
        }
        return;
      }
      if (dirtyInputs(other).length > 0) {
        toast(bodyText('data-pc-other-dirty-text'), 'ok');
        return refreshAfterSave(customerId, date, true);
      }
      toast(t.saved || '', 'ok');
      return refreshAfterSave(customerId, date, false);
    });
  }

  root.addEventListener('click', function (ev) {
    var batch = ev.target.closest('[data-pc-batch]');
    if (batch) {
      ev.preventDefault();
      runBatch(batch.getAttribute('data-pc-batch') === 'standing' ? 'standing' : 'dated');
      return;
    }
    // Fill every standing input with 0. Nothing is posted until the standing batch runs.
    if (ev.target.closest('[data-pc-zero]')) {
      ev.preventDefault();
      lineInputs('standing').forEach(function (input) {
        input.value = '0';
        markDirty(input);
      });
      var first = lineInputs('standing')[0];
      if (first) {
        first.focus();
      }
      return;
    }
    // Put standing back: every differing line of this day goes back to its standing quantity.
    if (ev.target.closest('[data-pc-restore]')) {
      ev.preventDefault();
      if (dirtyInputs('dated').length > 0 && !confirmLeave()) {
        return;
      }
      lineInputs('dated').forEach(function (input) {
        input.value = String(parseInt(input.getAttribute('data-standing') || '0', 10) || 0);
        markDirty(input);
      });
      runBatch('dated');
    }
  });

  /* ---------------- Drop standing for a driver with no order ---------------- */
  root.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-pc-drop]');
    if (!btn || btn.disabled) {
      return;
    }
    ev.preventDefault();
    if (btn.getAttribute('data-pc-endpoint') !== 'som' || !urls.som) {
      return;
    }
    var payloads;
    try {
      payloads = JSON.parse(btn.getAttribute('data-pc-drop') || '[]');
    } catch (e) {
      payloads = null;
    }
    if (!Array.isArray(payloads) || payloads.length === 0) {
      toast(failText(''), 'error');
      return;
    }
    var confirmText = btn.getAttribute('data-confirm');
    if (confirmText && !window.confirm(confirmText)) {
      return;
    }
    var scope = btn.closest('[data-customer][data-date]');
    var customerId = scope ? scope.getAttribute('data-customer') : '';
    var date = scope ? scope.getAttribute('data-date') : '';
    btn.disabled = true;
    toast(t.saving || '', 'busy');
    var chain = Promise.resolve(true);
    payloads.forEach(function (payload) {
      chain = chain.then(function (ok) {
        if (!ok) {
          return false;
        }
        if (!payload || payload.action !== 'save_order') {
          return false;
        }
        return postOne('save_order', payload).then(function (r) {
          if (r.res.status === 401 || r.res.status === 403) {
            toast(t.session_expired || '', 'error');
            return false;
          }
          if (r.res.ok && r.json && r.json.success === true) {
            return true;
          }
          toast(failText((r.json && (r.json.error || r.json.message)) || r.res.status), 'error');
          return false;
        }, function () {
          toast(t.network_error || '', 'error');
          return false;
        });
      });
    });
    chain.then(function (allOk) {
      var row = btn.closest('.pc-gaps__row');
      if (!allOk) {
        btn.disabled = false;
        // Some products may already be 0. Refresh so the row shows what was saved.
        return refreshAfterSave(customerId, date);
      }
      toast(t.saved || '', 'ok');
      if (row) {
        row.classList.add('pc-ins--done');
      }
      return refreshAfterSave(customerId, date);
    });
  });

  /* ---------------- carry tonight ---------------- */
  function countPhrase(btn, kind, value) {
    var n = parseInt(value, 10) || 0;
    var tpl = btn.getAttribute('data-tpl-' + kind + (n === 1 ? '-one' : '-many')) || '%N%';
    return tpl.split('%N%').join(formatCount(n));
  }

  root.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-pc-carry]');
    if (!btn || btn.disabled) {
      return;
    }
    ev.preventDefault();
    var box = btn.parentNode;
    var out = box ? box.querySelector('[data-pc-carry-out]') : null;
    if (!out) {
      return;
    }
    btn.disabled = true;
    out.textContent = t.loading || '';
    fetch(selfUrl({ part: 'carry', date: btn.getAttribute('data-pc-carry') }), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    }).then(function (res) {
      return res.json().catch(function () {
        return null;
      }).then(function (json) {
        btn.disabled = false;
        if (res.status === 401 || res.status === 403) {
          out.textContent = t.session_expired || '';
          return;
        }
        if (!res.ok || !json || json.ok !== true) {
          out.textContent = failText(json && json.error);
          return;
        }
        if (json.ready !== true) {
          out.textContent = btn.getAttribute('data-tpl-unavailable') || '';
          return;
        }
        var note = box.querySelector('[data-pc-carry-note]');
        if (note) {
          if (json.real_miss_note) {
            note.textContent = String(json.real_miss_note);
            note.hidden = false;
          } else {
            note.textContent = '';
            note.hidden = true;
          }
        }
        if (!json.stops) {
          out.textContent = btn.getAttribute('data-tpl-none') || '';
          return;
        }
        var when = String(json.target_date || '');
        try {
          var parts = when.split('-');
          var d = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
          when = d.toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'short', month: 'long', day: 'numeric' });
        } catch (e) {
          // keep the plain date
        }
        out.textContent = (btn.getAttribute('data-tpl-some') || '')
          .split('%STOPS%').join(countPhrase(btn, 'stops', json.stops))
          .split('%PIECES%').join(countPhrase(btn, 'pieces', json.pieces))
          .split('%DATE%').join(when);
      });
    }).catch(function () {
      btn.disabled = false;
      out.textContent = t.network_error || '';
    });
  });

  /* ---------------- start ---------------- */
  currentState = allowedStates.indexOf(boot.state) !== -1 && boot.state !== '' ? boot.state : readStoredState();
  if (searchInput && boot.q && !searchInput.value) {
    searchInput.value = boot.q;
  }
  applyFilters();

  // Under 1024px the rail sits on top of the matrix, every group collapsed.
  if (midMq && midMq.matches) {
    root.querySelectorAll('[data-pc-rail-group][open]').forEach(function (d) {
      d.removeAttribute('open');
    });
  }

  function openQualityHash() {
    var id = String(window.location.hash || '').replace(/^#/, '');
    if (!/^pc-dq-[a-z-]+$/.test(id)) {
      return;
    }
    var block = document.getElementById(id);
    if (block && block.tagName === 'DETAILS') {
      block.open = true;
    }
  }
  openQualityHash();
  window.addEventListener('hashchange', openQualityHash);

  // A drawer rendered on the server (deep link) is already bound by delegation.
  if (drawerEl && !drawerEl.hidden && drawerEl.querySelector('[data-pc-drawer-body]')) {
    focusDrawer();
  }
})();
