/**
 * Planning Console: strip day switch, client filters, drawer, in-page actions
 * and the carry-tonight estimate.
 *
 * Reads window.__PLANNING_CONSOLE__ (see bakery_planning_bootstrap). The only
 * URLs used are the four in boot.urls. POSTs go only to the allowlisted
 * actions below; includes/csrf.js adds the X-CSRF-Token header.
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
    return fetch(selfUrl({ part: 'drawer', customer_id: customerId, on: on }), {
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
    if (!drawerEl) {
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
    if (!drawerEl || drawerEl.hidden) {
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

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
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

  function refreshAfterSave(customerId, date) {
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
      var body = drawerEl ? drawerEl.querySelector('[data-pc-drawer-body]') : null;
      if (body && body.getAttribute('data-customer') === String(customerId) && body.getAttribute('data-date') === String(date)) {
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
          toast(t.saved || '', 'ok');
          var item = btn.closest('[data-pc-insight]');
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

  /* ---------------- carry tonight ---------------- */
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
        if (json.ready !== true || !json.stops) {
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
          .split('%STOPS%').join(String(parseInt(json.stops, 10) || 0))
          .split('%PIECES%').join(String(parseInt(json.pieces, 10) || 0))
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

  // A drawer rendered on the server (deep link) is already bound by delegation.
  if (drawerEl && !drawerEl.hidden && drawerEl.querySelector('[data-pc-drawer-body]')) {
    focusDrawer();
  }
})();
