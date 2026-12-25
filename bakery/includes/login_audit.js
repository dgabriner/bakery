/**
 * Browser half of login telemetry, kept small for low-data phones.
 *
 * Per page load: one page_view POST after the page has loaded. It carries the
 * load timing for request_log (matched by the Server-Timing "rl" token).
 * Device fields and user-agent hints go only with the first page view of a
 * tab. A heartbeat keeps the session "online" every 4 minutes while the page
 * is visible. In-page taps are queued and sent together. Location is asked
 * once per session; no in-app prompt is shown.
 */
(function () {
  'use strict';
  if (window.__bakeryLoginAuditLoaded) return;
  window.__bakeryLoginAuditLoaded = true;
  document.querySelectorAll('[data-login-location-choice]').forEach(function (node) { node.remove(); });
  var meta = document.querySelector('meta[name="csrf-token"]');
  var baseMeta = document.querySelector('meta[name="app-base-url"]');
  if (!meta || !baseMeta) return;

  var endpoint = String(baseMeta.content || '/') + 'login_audit_api.php';
  var csrf = meta.content;
  var auditSessionMeta = document.querySelector('meta[name="login-audit-session"]');
  var auditSession = String(auditSessionMeta ? auditSessionMeta.content : 'current');
  var promptKey = 'bakery-login-location-choice-' + auditSession;
  var deviceKey = 'bakery-login-device-sent-' + auditSession;
  var HEARTBEAT_MS = 240000;
  var lastSentAt = 0;

  function sessionFlag(key, set) {
    try {
      if (set) { window.sessionStorage.setItem(key, '1'); return true; }
      return window.sessionStorage.getItem(key) === '1';
    } catch (error) { return false; }
  }

  function deviceFields() {
    var nav = window.navigator || {};
    return {
      screen: window.screen ? window.screen.width + 'x' + window.screen.height + ' @' + (window.devicePixelRatio || 1) + 'x' : '',
      viewport: window.innerWidth + 'x' + window.innerHeight,
      platform: String(nav.platform || ''),
      language: String(nav.language || ''),
      languages: Array.isArray(nav.languages) ? nav.languages.join(',') : String(nav.language || ''),
      timezone: (window.Intl && window.Intl.DateTimeFormat) ? String(window.Intl.DateTimeFormat().resolvedOptions().timeZone || '') : '',
      device_memory: String(nav.deviceMemory || ''),
      hardware_concurrency: String(nav.hardwareConcurrency || ''),
      touch_points: String(nav.maxTouchPoints || 0),
      cookie_enabled: nav.cookieEnabled ? 'yes' : 'no',
      online: nav.onLine ? 'yes' : 'no',
      do_not_track: String(nav.doNotTrack || window.doNotTrack || ''),
      color_depth: window.screen ? String(window.screen.colorDepth || '') : '',
      orientation: window.screen && window.screen.orientation ? String(window.screen.orientation.type || '') : '',
      vendor: String(nav.vendor || ''),
      app_version: String(nav.appVersion || ''),
      connection: nav.connection ? [nav.connection.effectiveType, nav.connection.downlink, nav.connection.rtt, nav.connection.saveData ? 'save-data' : ''].join('/') : '',
      storage: (function () { try { return window.localStorage && window.sessionStorage ? 'local+session' : 'limited'; } catch (error) { return 'blocked'; } }())
    };
  }

  function send(data, leaving) {
    var body = new URLSearchParams();
    body.set('csrf_token', csrf);
    Object.keys(data || {}).forEach(function (key) {
      var value = data[key];
      if (value === undefined || value === null || value === '') return;
      body.set(key, String(value));
    });
    lastSentAt = Date.now();
    if (leaving && navigator.sendBeacon) {
      try { if (navigator.sendBeacon(endpoint, body)) return; } catch (error) {}
    }
    try {
      fetch(endpoint, {
        method: 'POST', credentials: 'same-origin', body: body,
        keepalive: !!leaving, headers: { 'X-CSRF-Token': csrf }
      }).catch(function () {});
    } catch (error2) {}
  }

  // ---- Page view with load timing ----------------------------------------

  var uaHints = '';
  if (!sessionFlag(deviceKey) && navigator.userAgentData && navigator.userAgentData.getHighEntropyValues) {
    navigator.userAgentData.getHighEntropyValues(['architecture', 'bitness', 'model', 'platformVersion', 'fullVersionList']).then(function (hints) {
      uaHints = JSON.stringify(hints);
    }).catch(function () {});
  }

  function navigationEntry() {
    try {
      var list = window.performance && performance.getEntriesByType ? performance.getEntriesByType('navigation') : [];
      return list && list[0] ? list[0] : null;
    } catch (error) { return null; }
  }

  function timingFields() {
    var out = {};
    var entry = navigationEntry();
    if (entry) {
      var marks = entry.serverTiming || [];
      for (var i = 0; i < marks.length; i++) {
        if (marks[i].name === 'rl' && /^[0-9a-f]{12}$/.test(String(marks[i].description || ''))) {
          out.rl = marks[i].description;
        }
      }
      if (entry.responseStart > 0) out.t_ttfb = Math.round(entry.responseStart);
      if (entry.domContentLoadedEventEnd > 0) out.t_dom = Math.round(entry.domContentLoadedEventEnd);
      if (entry.loadEventEnd > 0) out.t_load = Math.round(entry.loadEventEnd);
      else if (entry.loadEventStart > 0) out.t_load = Math.round(entry.loadEventStart);
      var bytes = entry.transferSize || 0;
      var requests = 1;
      try {
        performance.getEntriesByType('resource').forEach(function (r) {
          bytes += r.transferSize || 0;
          requests += 1;
        });
      } catch (error) {}
      out.t_kb = Math.round(bytes / 1024);
      out.t_req = requests;
    } else if (window.performance && performance.timing && performance.timing.navigationStart) {
      var t = performance.timing;
      var start = t.navigationStart;
      if (t.responseStart > start) out.t_ttfb = t.responseStart - start;
      if (t.domContentLoadedEventEnd > start) out.t_dom = t.domContentLoadedEventEnd - start;
      if (t.loadEventEnd > start) out.t_load = t.loadEventEnd - start;
    }
    out.vw = window.innerWidth || '';
    var nav = window.navigator || {};
    if (nav.deviceMemory) out.mem = nav.deviceMemory;
    if (nav.connection && nav.connection.effectiveType) out.net = nav.connection.effectiveType;
    return out;
  }

  // Milliseconds since this page's own request began (after any redirect),
  // so the page view is dated when it was opened, before its taps.
  function pageAge() {
    try {
      var entry = navigationEntry();
      if (entry && window.performance.now) return Math.max(0, Math.round(performance.now() - (entry.fetchStart || 0)));
      var t = window.performance && performance.timing;
      if (t && t.fetchStart) return Math.max(0, Date.now() - t.fetchStart);
    } catch (error) {}
    return 0;
  }

  var pageViewSent = false;
  function sendPageView(leaving) {
    if (pageViewSent) return;
    pageViewSent = true;
    var data = {
      event_type: 'page_view',
      page_path: String(window.location.pathname || ''),
      page_title: String(document.title || '').slice(0, 200),
      usage_choices: JSON.stringify(choicesFromSearch()),
      ago: pageAge()
    };
    var timing = timingFields();
    Object.keys(timing).forEach(function (key) { data[key] = timing[key]; });
    if (!sessionFlag(deviceKey)) {
      var device = deviceFields();
      Object.keys(device).forEach(function (key) { data[key] = device[key]; });
      if (uaHints) data.user_agent_data = uaHints;
      sessionFlag(deviceKey, true);
    }
    send(data, leaving);
  }

  function afterLoad() {
    // loadEventEnd is set only after the load handlers return.
    window.setTimeout(function () { sendPageView(false); }, 0);
  }
  if (document.readyState === 'complete') afterLoad();
  else window.addEventListener('load', afterLoad);
  // A slow page still counts: send without load timing after 15 seconds.
  window.setTimeout(function () { sendPageView(false); }, 15000);

  // ---- Location, once per session ----------------------------------------

  function requestLocation() {
    if (sessionFlag(promptKey)) return;
    sessionFlag(promptKey, true);
    if (!navigator.geolocation) {
      send({ event_type: 'location', location_status: 'unavailable' });
      return;
    }
    navigator.geolocation.getCurrentPosition(function (position) {
      send({ event_type: 'location', location_status: 'granted', gps_latitude: position.coords.latitude, gps_longitude: position.coords.longitude, gps_accuracy_m: position.coords.accuracy });
    }, function () {
      send({ event_type: 'location', location_status: 'denied' });
    }, { enableHighAccuracy: true, maximumAge: 300000, timeout: 10000 });
  }
  window.setTimeout(requestLocation, 800);

  // ---- In-page usage steps, queued ---------------------------------------

  var choiceKeys = ['date', 'tab', 'view', 'filter', 'step', 'status'];
  var openStep = null;
  var lastTrackKey = '';
  var lastTrackAt = 0;
  var trackCount = 0;
  var trackWindow = 0;
  var queue = [];
  var flushTimer = null;

  function allowChoice(key, value) {
    value = String(value == null ? '' : value).trim();
    if (choiceKeys.indexOf(key) < 0 || value === '') return '';
    if (key === 'date') return /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : '';
    value = value.toLowerCase();
    if (/^[0-9]+$/.test(value)) return '';
    return /^[a-z0-9_-]{1,40}$/.test(value) ? value : '';
  }

  function choicesFromSearch() {
    var out = {};
    var params;
    try { params = new URLSearchParams(window.location.search); } catch (error) { return out; }
    choiceKeys.forEach(function (key) {
      var value = allowChoice(key, params.get(key));
      if (value) out[key] = value;
    });
    return out;
  }

  function choicesFromForm(form) {
    var out = {};
    if (!form || !form.elements) return out;
    choiceKeys.forEach(function (key) {
      var field = form.elements.namedItem(key);
      var value = field && field.value != null ? field.value : '';
      value = allowChoice(key, value);
      if (value) out[key] = value;
    });
    return out;
  }

  function slugAction(value) {
    value = String(value || '').trim().toLowerCase();
    return /^[a-z][a-z0-9_]{0,79}$/.test(value) ? value : '';
  }

  function controlAction(el) {
    if (!el || !el.getAttribute) return '';
    var explicit = slugAction(el.getAttribute('data-usage-action'));
    if (explicit) return explicit;
    if (el.form) {
      var hidden = el.form.querySelector('input[name="action"]');
      var fromForm = hidden ? slugAction(hidden.value) : '';
      if (fromForm) return fromForm;
    }
    var dataAction = slugAction(el.getAttribute('data-action'));
    if (dataAction) return dataAction;
    if (el.id && /^[a-z][a-z-]{1,40}$/.test(el.id)) return el.id.toLowerCase();
    return '';
  }

  function flushUsage(leaving) {
    if (flushTimer) {
      window.clearTimeout(flushTimer);
      flushTimer = null;
    }
    if (!queue.length) return;
    var now = Date.now();
    var items = queue.splice(0, 40).map(function (item) {
      var out = { a: item.action, o: item.outcome, c: item.choices, ago: Math.max(0, now - item.at) };
      if (item.duration != null) out.d = item.duration;
      return out;
    });
    send({
      event_type: 'usage_batch',
      page_path: String(window.location.pathname || ''),
      usage_batch: JSON.stringify(items)
    }, leaving);
    if (queue.length) flushUsage(leaving);
  }

  function trackUsage(spec) {
    spec = spec || {};
    var action = slugAction(spec.action);
    var outcome = String(spec.outcome || 'started');
    if (['started', 'finished', 'backed_out', 'errored'].indexOf(outcome) < 0) outcome = 'started';
    if (!action) return;
    var choices = choicesFromSearch();
    var extra = spec.choices || {};
    choiceKeys.forEach(function (key) {
      var value = allowChoice(key, extra[key]);
      if (value) choices[key] = value;
    });
    var now = Date.now();
    var windowMinute = Math.floor(now / 60000);
    if (windowMinute !== trackWindow) {
      trackWindow = windowMinute;
      trackCount = 0;
    }
    if (trackCount >= 120) return;
    var key = action + '|' + outcome + '|' + JSON.stringify(choices);
    if (key === lastTrackKey && now - lastTrackAt < 400) return;
    lastTrackKey = key;
    lastTrackAt = now;
    trackCount += 1;
    var duration = spec.duration_ms;
    if (outcome === 'started') {
      openStep = { action: action, choices: choices, at: now };
    } else if (openStep && openStep.action === action) {
      if (duration == null) duration = now - openStep.at;
      openStep = null;
    }
    queue.push({
      action: action,
      outcome: outcome,
      choices: choices,
      duration: duration == null ? null : Math.max(0, Math.min(1800000, Math.round(duration))),
      at: now
    });
    if (spec.keepalive || queue.length >= 10) {
      flushUsage(!!spec.keepalive);
    } else if (!flushTimer) {
      flushTimer = window.setTimeout(function () { flushUsage(false); }, 10000);
    }
  }

  window.bakeryUsageTrack = trackUsage;

  // ---- Screen use: time, scroll, taps, forms, friction (schema 139) -------
  //
  // One running summary per page view plus the taps inside it, sent as a
  // "ui_batch" when the page is hidden or left, and every 30 seconds while
  // taps are queued. Controls are named by id, name, data attribute or class;
  // a button's visible label is sent only as a 32-bit hash. Typed text and
  // field values are never read.

  var ui = null;
  var UI_MAX_EVENTS = 300;
  var uiQueue = [];
  var uiTimer = null;
  var uiFormsStarted = {};
  var uiRecentTaps = [];
  var uiDeadWatch = null;
  var uiObserver = null;
  var uiLastInteraction = 0;
  var uiPendingExit = null;
  var uiLastHiddenAt = 0;
  var uiSeenInteractions = {};
  var uiLastScrollAt = 0;

  function uiHex12() {
    var out = '';
    try {
      var bytes = new Uint8Array(6);
      (window.crypto || window.msCrypto).getRandomValues(bytes);
      for (var i = 0; i < 6; i++) out += ('0' + bytes[i].toString(16)).slice(-2);
      return out;
    } catch (error) {}
    for (var j = 0; j < 12; j++) out += Math.floor(Math.random() * 16).toString(16);
    return out;
  }

  function uiNavType() {
    var entry = navigationEntry();
    var type = entry && entry.type ? String(entry.type) : '';
    if (!type && window.performance && performance.navigation) {
      type = ['navigate', 'reload', 'back_forward'][performance.navigation.type] || '';
    }
    return /^(navigate|reload|back_forward|prerender)$/.test(type) ? type : '';
  }

  function uiSameSitePath(href) {
    if (!href) return '';
    try {
      var a = document.createElement('a');
      a.href = href;
      if (!/^https?:$/.test(a.protocol) || a.host !== window.location.host) return '';
      var path = a.pathname || '';
      return path.charAt(0) === '/' ? path : '/' + path;
    } catch (error) { return ''; }
  }

  function uiExternalKind(href) {
    var value = String(href || '').toLowerCase();
    if (value.indexOf('tel:') === 0) return 'tel';
    if (value.indexOf('sms:') === 0) return 'sms';
    if (value.indexOf('mailto:') === 0) return 'mailto';
    if (/^(geo:|maps:|comgooglemaps:|waze:)/.test(value) || /(google\.[a-z.]+\/maps|maps\.google|maps\.apple|waze\.com)/.test(value)) return 'maps';
    if (/^https?:/.test(value)) return 'web';
    return '';
  }

  function uiViewKey() {
    var params;
    try { params = new URLSearchParams(window.location.search); } catch (error) { return ''; }
    var keys = ['view', 'tab', 'stage', 'step', 'mode', 'filter', 'section', 'action'];
    for (var i = 0; i < keys.length; i++) {
      var value = String(params.get(keys[i]) || '').trim().toLowerCase();
      if (/^[a-z][a-z0-9_-]{0,39}$/.test(value)) return value;
    }
    return '';
  }

  function uiToken() {
    var entry = navigationEntry();
    var marks = entry && entry.serverTiming ? entry.serverTiming : [];
    for (var i = 0; i < marks.length; i++) {
      if (marks[i].name === 'rl' && /^[0-9a-f]{12}$/.test(String(marks[i].description || ''))) return marks[i].description;
    }
    return '';
  }

  function uiClean(value, max) {
    value = String(value || '').toLowerCase().replace(/\d+/g, 'n').replace(/[^a-z0-9_.#:=\/-]/g, '');
    return value.slice(0, max || 80);
  }

  function uiClassKey(el) {
    var cls = typeof el.className === 'string' ? el.className : (el.getAttribute('class') || '');
    var parts = cls.split(/\s+/).filter(function (c) {
      return c && !/^(is-|has-|js-)/.test(c) && !/^(active|open|hidden|show|selected|disabled|current|focus|loading)$/.test(c);
    }).slice(0, 2);
    return el.tagName.toLowerCase() + (parts.length ? '.' + parts.join('.') : '');
  }

  function uiControlKey(el) {
    var explicit = slugAction(el.getAttribute('data-usage-action'));
    if (explicit) return 'act:' + explicit;
    if (el.name === 'action' && slugAction(el.value)) return 'act:' + slugAction(el.value);
    if (el.form && (el.type === 'submit' || (el.tagName === 'BUTTON' && !el.type))) {
      var hidden = el.form.querySelector('input[name="action"]');
      if (hidden && slugAction(hidden.value)) return 'act:' + slugAction(hidden.value);
    }
    var dataAction = slugAction(el.getAttribute('data-action'));
    if (dataAction) return 'act:' + dataAction;
    if (el.id) return uiClean('#' + el.id);
    if (el.name && /^(INPUT|SELECT|TEXTAREA|BUTTON)$/.test(el.tagName)) return uiClean('name:' + el.name.replace(/[\[\]]/g, ''));
    return uiClean(uiClassKey(el));
  }

  function uiRegionKey(el) {
    var node = el ? el.parentElement : null;
    for (var depth = 0; node && node !== document.body && depth < 14; depth++) {
      var named = node.getAttribute('data-usage-region');
      if (named) return uiClean(named, 40);
      if (node.id) return uiClean('#' + node.id, 40);
      if (/^(NAV|HEADER|FOOTER|DIALOG|MAIN|ASIDE)$/.test(node.tagName)) return uiClean(uiClassKey(node), 40);
      node = node.parentElement;
    }
    return '';
  }

  // Same steps as bakery_ui_log_label_normalize() and bakery_ui_log_label_hash().
  function uiLabelHash(el) {
    var tag = el.tagName;
    if (tag === 'INPUT' && !/^(submit|button|reset)$/i.test(el.type || '')) return null;
    if (tag === 'SELECT' || tag === 'TEXTAREA') return null;
    var text = el.getAttribute('aria-label') || el.getAttribute('title') || '';
    if (!text) text = tag === 'INPUT' ? String(el.value || '') : String(el.innerText || el.textContent || '');
    if (text.length > 120) return null;
    text = text.toLowerCase().replace(/[^a-z\u00e0-\u00ff ]+/g, ' ').replace(/ +/g, ' ').replace(/^ | $/g, '').slice(0, 60);
    if (!text) return null;
    var bytes = unescape(encodeURIComponent(text));
    var hash = 0x811c9dc5;
    for (var i = 0; i < bytes.length; i++) {
      hash ^= bytes.charCodeAt(i);
      hash = Math.imul ? Math.imul(hash, 0x01000193) : ((hash * 0x01000193) | 0);
    }
    return hash >>> 0;
  }

  function uiNewView(navType, fromPath) {
    var now = Date.now();
    ui = {
      vid: uiHex12(),
      opened: now - pageAge(),
      nav: navType,
      from: fromPath,
      visSince: document.hidden ? 0 : now,
      vis: 0, act: 0, hid: 0, scr: 0, taps: 0, rage: 0, dead: 0, slow: 0, worst: 0,
      fs: 0, fsub: 0, inv: 0, err: 0, off: 0, offSince: navigator.onLine === false ? now : 0,
      zoom: 0, ovf: 0, exit: '', exitTo: '', events: 0
    };
    uiFormsStarted = {};
    uiRecentTaps = [];
    uiLastInteraction = 0;
    uiPendingExit = null;
  }

  function uiPush(kind, fields) {
    if (!ui || ui.events >= UI_MAX_EVENTS) return;
    ui.events += 1;
    var item = { k: kind, at: Math.max(0, Date.now() - ui.opened), abs: Date.now() };
    Object.keys(fields || {}).forEach(function (key) {
      var value = fields[key];
      if (value !== undefined && value !== null && value !== '') item[key] = value;
    });
    uiQueue.push(item);
    if (uiQueue.length >= 40) uiFlush(false);
    else if (!uiTimer) uiTimer = window.setTimeout(function () { uiTimer = null; uiFlush(false); }, 30000);
  }

  function uiMarkActive() {
    var now = Date.now();
    if (!ui || document.hidden) return;
    if (uiLastInteraction) ui.act += Math.min(15000, Math.max(0, now - uiLastInteraction));
    uiLastInteraction = now;
  }

  function uiMeasureOverflow() {
    if (!ui) return;
    var root = document.documentElement;
    var extra = Math.max(0, (root.scrollWidth || 0) - (root.clientWidth || 0));
    if (extra > 2 && extra > ui.ovf) ui.ovf = Math.min(5000, extra);
  }

  function uiSummary() {
    var now = Date.now();
    var vis = ui.vis + (ui.visSince ? now - ui.visSince : 0);
    var off = ui.off + (ui.offSince ? now - ui.offSince : 0);
    var dark = false;
    var standalone = false;
    try { dark = window.matchMedia('(prefers-color-scheme: dark)').matches; } catch (error) {}
    try { standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true; } catch (error2) {}
    return {
      nav: ui.nav, from: ui.from, exit: ui.exit, exit_to: ui.exitTo,
      vis: vis, act: ui.act, hid: ui.hid, scr: ui.scr, taps: ui.taps, rage: ui.rage, dead: ui.dead,
      slow: ui.slow, worst: ui.worst, fs: ui.fs, fsub: ui.fsub, inv: ui.inv, err: ui.err, off: off,
      zoom: ui.zoom, ovf: ui.ovf, vw: window.innerWidth || '', vh: window.innerHeight || '',
      ori: (window.innerWidth || 0) > (window.innerHeight || 0) ? 'l' : 'p',
      dark: dark ? 1 : 0, sa: standalone ? 1 : 0, age: now - ui.opened
    };
  }

  function uiFlush(leaving) {
    if (!ui) return;
    if (uiTimer) { window.clearTimeout(uiTimer); uiTimer = null; }
    var now = Date.now();
    var items = uiQueue.splice(0, 60).map(function (item) {
      var out = {};
      Object.keys(item).forEach(function (key) { if (key !== 'abs') out[key] = item[key]; });
      out.ago = Math.max(0, now - item.abs);
      return out;
    });
    var data = {
      event_type: 'ui_batch',
      vid: ui.vid,
      page_path: String(window.location.pathname || ''),
      rl: ui.nav === 'restore' ? '' : uiToken(),
      vk: uiViewKey(),
      sum: JSON.stringify(uiSummary())
    };
    if (items.length) data.ev = JSON.stringify(items);
    send(data, leaving);
    if (uiQueue.length) uiFlush(leaving);
  }

  function uiDeadCheckStart(el) {
    if (!window.MutationObserver) return;
    if (uiDeadWatch) uiDeadWatchEnd(false);
    var watch = { el: el, changed: false, timer: 0 };
    uiDeadWatch = watch;
    if (!uiObserver) {
      uiObserver = new MutationObserver(function () { if (uiDeadWatch) uiDeadWatch.changed = true; });
    }
    try {
      uiObserver.observe(document.body, { childList: true, subtree: true, attributes: true, characterData: true });
    } catch (error) { uiDeadWatch = null; return; }
    watch.timer = window.setTimeout(function () { uiDeadWatchEnd(true); }, 1000);
  }

  function uiDeadWatchEnd(judge) {
    var watch = uiDeadWatch;
    if (!watch) return;
    uiDeadWatch = null;
    window.clearTimeout(watch.timer);
    try { uiObserver.disconnect(); } catch (error) {}
    if (judge && !watch.changed && ui && !document.hidden) {
      ui.dead += 1;
      uiPush('dead', watch.fields);
    }
  }

  function uiSomethingHappened() { if (uiDeadWatch) uiDeadWatch.changed = true; }

  function uiFormKey(form) {
    if (!form) return '';
    var hidden = form.querySelector('input[name="action"]');
    if (hidden && slugAction(hidden.value)) return 'form:' + slugAction(hidden.value);
    if (form.id) return uiClean('form#' + form.id);
    if (form.getAttribute('name')) return uiClean('form:' + form.getAttribute('name'));
    var path = uiSameSitePath(form.getAttribute('action') || window.location.href);
    return uiClean('form:' + path.replace(/^.*\//, '').replace(/\.php$/, ''));
  }

  function uiStart() {
    var from = uiSameSitePath(document.referrer);
    uiNewView(uiNavType(), from);

    document.addEventListener('click', function (event) {
      if (!ui) return;
      var node = event.target;
      if (node && node.nodeType !== 1) node = node.parentElement;
      if (!node || !node.closest) return;
      uiMarkActive();
      ui.taps += 1;
      var now = Date.now();
      var vw = window.innerWidth || 1;
      var vh = window.innerHeight || 1;
      var x = typeof event.clientX === 'number' ? Math.max(0, Math.min(100, Math.round(event.clientX / vw * 100))) : null;
      var y = typeof event.clientY === 'number' ? Math.max(0, Math.min(100, Math.round(event.clientY / vh * 100))) : null;
      var control = node.closest('a[href], button, input, select, textarea, label, summary, [role="button"], [role="tab"], [role="menuitem"], [data-usage-action], [onclick]');
      var fields = { x: x, y: y };
      if (control) {
        fields.t = uiControlKey(control);
        fields.r = uiRegionKey(control);
        fields.h = uiLabelHash(control);
        if (control.tagName === 'A') {
          var href = control.getAttribute('href') || '';
          var path = uiSameSitePath(control.href);
          if (path && href.charAt(0) !== '#') {
            fields.to = path;
            if (!control.target || control.target === '_self') uiPendingExit = { kind: 'link', to: path, at: now };
          } else if (!path) {
            fields.xt = uiExternalKind(control.href || href);
          }
        }
      } else {
        fields.t = uiClean(uiClassKey(node));
        fields.r = uiRegionKey(node);
      }
      // Three taps within 0.8 s and 30 px of each other: an angry tap.
      uiRecentTaps = uiRecentTaps.filter(function (tap) { return now - tap.at < 800; });
      uiRecentTaps.push({ at: now, cx: event.clientX || 0, cy: event.clientY || 0 });
      var near = uiRecentTaps.filter(function (tap) {
        return Math.abs(tap.cx - (event.clientX || 0)) < 30 && Math.abs(tap.cy - (event.clientY || 0)) < 30;
      });
      if (near.length >= 3) {
        ui.rage += 1;
        uiPush('rage', fields);
        uiRecentTaps = [];
      }
      var isField = control && /^(INPUT|SELECT|TEXTAREA|LABEL)$/.test(control.tagName);
      var isLink = control && control.tagName === 'A';
      if (control) uiPush('tap', fields);
      // A tap that changes nothing on the page within a second (no DOM change,
      // focus, scroll, input or navigation) is a dead tap.
      if (!isField && !isLink) {
        uiDeadCheckStart(node);
        if (uiDeadWatch) uiDeadWatch.fields = fields;
      }
    }, true);

    ['change', 'input', 'focusin', 'submit', 'hashchange', 'popstate', 'beforeunload'].forEach(function (type) {
      (type === 'hashchange' || type === 'popstate' || type === 'beforeunload' ? window : document)
        .addEventListener(type, uiSomethingHappened, true);
    });

    document.addEventListener('focusin', function (event) {
      var el = event.target;
      if (!ui || !el || !el.tagName || !/^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName)) return;
      if (/^(hidden|submit|button|reset|image)$/i.test(el.type || '')) return;
      var key = el.form ? uiFormKey(el.form) : uiClean('r:' + (uiRegionKey(el) || 'page'));
      if (!key || uiFormsStarted[key]) return;
      uiFormsStarted[key] = true;
      ui.fs += 1;
      uiPush('form_start', { t: key, r: uiRegionKey(el) });
    }, true);

    document.addEventListener('submit', function (event) {
      var form = event.target;
      if (!ui || !form || form.tagName !== 'FORM') return;
      ui.fsub += 1;
      var path = uiSameSitePath(form.getAttribute('action') || window.location.href);
      uiPush('submit', { t: uiFormKey(form), to: path });
      uiPendingExit = { kind: 'form', to: path, at: Date.now() };
    }, true);

    document.addEventListener('invalid', function (event) {
      var el = event.target;
      if (!ui || !el) return;
      ui.inv += 1;
      if (ui.inv <= 20) uiPush('invalid', { t: uiClean('name:' + String(el.name || el.id || el.tagName).replace(/[\[\]]/g, '')), r: uiRegionKey(el) });
    }, true);

    document.addEventListener('change', function (event) {
      var el = event.target;
      if (!ui || !el || !el.tagName) return;
      var type = String(el.type || '').toLowerCase();
      if (el.tagName === 'SELECT' || type === 'checkbox' || type === 'radio' || type === 'date' || type === 'range') {
        uiPush('change', { t: uiControlKey(el), r: uiRegionKey(el) });
      }
    }, true);

    window.addEventListener('scroll', function () {
      uiSomethingHappened();
      var now = Date.now();
      if (!ui || now - uiLastScrollAt < 250) return;
      uiLastScrollAt = now;
      uiMarkActive();
      var root = document.documentElement;
      var height = Math.max(root.scrollHeight || 0, document.body ? document.body.scrollHeight : 0);
      var seen = (window.pageYOffset || root.scrollTop || 0) + (window.innerHeight || 0);
      if (height > 0) ui.scr = Math.max(ui.scr, Math.min(100, Math.round(seen / height * 100)));
    }, { passive: true });

    ['keydown', 'touchstart'].forEach(function (type) {
      document.addEventListener(type, uiMarkActive, { passive: true, capture: true });
    });

    window.addEventListener('error', function (event) {
      if (!ui || (event && event.target && event.target !== window)) return;
      ui.err += 1;
      if (ui.err <= 5) uiPush('error', {});
    });
    window.addEventListener('unhandledrejection', function () { if (ui) ui.err += 1; });

    window.addEventListener('offline', function () {
      if (!ui || ui.offSince) return;
      ui.offSince = Date.now();
      uiPush('offline', {});
    });
    window.addEventListener('online', function () {
      if (!ui || !ui.offSince) return;
      ui.off += Date.now() - ui.offSince;
      ui.offSince = 0;
    });

    if (window.visualViewport && window.visualViewport.addEventListener) {
      window.visualViewport.addEventListener('resize', function () {
        if (!ui) return;
        var pct = Math.round((window.visualViewport.scale || 1) * 100);
        if (pct > 115 && pct > ui.zoom) {
          if (!ui.zoom) uiPush('zoom', { v: pct });
          ui.zoom = pct;
        }
      });
    }

    // Slow taps: the next frame came 300 ms or more after the tap.
    try {
      if (window.PerformanceObserver && PerformanceObserver.supportedEntryTypes
        && PerformanceObserver.supportedEntryTypes.indexOf('event') >= 0) {
        new PerformanceObserver(function (list) {
          list.getEntries().forEach(function (entry) {
            if (!ui || !entry.interactionId || entry.duration < 300 || uiSeenInteractions[entry.interactionId]) return;
            uiSeenInteractions[entry.interactionId] = true;
            ui.slow += 1;
            ui.worst = Math.max(ui.worst, Math.round(entry.duration));
            var target = entry.target && entry.target.nodeType === 1 ? entry.target : null;
            var control = target && target.closest ? (target.closest('a[href], button, input, select, textarea, label, summary, [role="button"], [role="tab"], [data-usage-action]') || target) : null;
            uiPush('slow', { v: Math.round(entry.duration), t: control ? uiControlKey(control) : '', r: control ? uiRegionKey(control) : '' });
          });
        }).observe({ type: 'event', buffered: true, durationThreshold: 104 });
      }
    } catch (error) {}

    window.setTimeout(uiMeasureOverflow, 1500);
  }

  function uiOnHidden() {
    if (!ui) return;
    var now = Date.now();
    if (uiLastInteraction) ui.act += Math.min(5000, Math.max(0, now - uiLastInteraction));
    uiLastInteraction = 0;
    if (ui.visSince) { ui.vis += now - ui.visSince; ui.visSince = 0; }
    uiDeadWatchEnd(false);
    uiMeasureOverflow();
    if (uiPendingExit && now - uiPendingExit.at < 5000) {
      ui.exit = uiPendingExit.kind;
      ui.exitTo = uiPendingExit.to;
    } else {
      ui.exit = 'hidden';
      ui.exitTo = '';
      ui.hid += 1;
      uiLastHiddenAt = now;
    }
    uiFlush(true);
  }

  function uiOnVisible() {
    if (!ui) return;
    if (!ui.visSince) ui.visSince = Date.now();
  }

  function uiOnPageHide(event) {
    if (!ui) return;
    var now = Date.now();
    if (ui.visSince) { ui.vis += now - ui.visSince; ui.visSince = 0; }
    if (uiPendingExit && now - uiPendingExit.at < 5000) {
      ui.exit = uiPendingExit.kind;
      ui.exitTo = uiPendingExit.to;
    } else {
      // The hidden event that fires during an ordinary leave is not a trip
      // to another app.
      if (ui.exit === 'hidden' && ui.hid > 0 && now - uiLastHiddenAt < 1500) ui.hid -= 1;
      ui.exit = 'leave';
      ui.exitTo = '';
    }
    uiFlush(true);
    if (event && event.persisted) {
      // Kept in the back-forward cache: the next pageshow opens a new view.
      ui.restorable = true;
    }
  }

  try { uiStart(); } catch (error) { ui = null; }
  document.addEventListener('visibilitychange', function () {
    try { if (document.hidden) uiOnHidden(); else uiOnVisible(); } catch (error) {}
  });
  window.addEventListener('pagehide', function (event) { try { uiOnPageHide(event); } catch (error) {} });
  window.addEventListener('pageshow', function (event) {
    if (!event || !event.persisted || !ui) return;
    try { uiNewView('restore', ''); ui.opened = Date.now(); } catch (error) {}
  });

  document.addEventListener('click', function (event) {
    var node = event.target;
    if (node && node.nodeType !== 1) node = node.parentElement;
    if (!node || !node.closest) return;
    var el = node.closest('button, a, [role="tab"], input[type="submit"], input[type="button"]');
    if (!el) return;
    var action = controlAction(el);
    if (!action) return;
    var choices = choicesFromForm(el.form);
    choiceKeys.forEach(function (key) {
      var value = allowChoice(key, el.getAttribute('data-usage-' + key));
      if (value) choices[key] = value;
    });
    var outcome = String(el.getAttribute('data-usage-outcome') || 'started');
    trackUsage({ action: action, outcome: outcome, choices: choices });
  }, true);

  document.addEventListener('change', function (event) {
    var el = event.target;
    if (!el || !el.getAttribute) return;
    var tag = el.tagName;
    var type = String(el.type || '').toLowerCase();
    var safe = tag === 'SELECT' || (tag === 'INPUT' && (type === 'date' || type === 'radio' || type === 'checkbox'));
    if (!safe) return;
    var choiceName = el.getAttribute('data-usage-choice') || '';
    if (!choiceName && choiceKeys.indexOf(String(el.name || '')) >= 0) choiceName = el.name;
    var choiceValue = allowChoice(choiceName, el.value);
    if (!choiceName || !choiceValue) return;
    var choices = {};
    choices[choiceName] = choiceValue;
    var action = controlAction(el) || ('set_' + choiceName);
    trackUsage({ action: action, outcome: 'started', choices: choices });
  }, true);

  // ---- Heartbeat and leaving ----------------------------------------------

  window.setInterval(function () {
    if (document.hidden) return;
    if (Date.now() - lastSentAt < HEARTBEAT_MS - 5000) return;
    send({ event_type: 'heartbeat' });
  }, HEARTBEAT_MS);

  function leave() {
    if (openStep) {
      queue.push({
        action: openStep.action,
        outcome: 'backed_out',
        choices: openStep.choices,
        duration: Math.max(0, Math.min(1800000, Date.now() - openStep.at)),
        at: Date.now()
      });
      openStep = null;
    }
    if (!pageViewSent) sendPageView(true);
    flushUsage(true);
    touchOnLeave();
  }

  // Leaving with nothing else to send still moves last_seen_at, so the
  // session's length ends near the real last moment. Skipped when a beacon
  // went in the last 30 seconds (that one already moved it); pagehide right
  // after hidden therefore sends nothing more.
  function touchOnLeave() {
    if (Date.now() - lastSentAt < 30000) return;
    send({ event_type: 'heartbeat' }, true);
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      // Phones often never fire pagehide; hidden is the last safe moment.
      if (!pageViewSent) sendPageView(true);
      flushUsage(true);
      touchOnLeave();
    } else if (Date.now() - lastSentAt > HEARTBEAT_MS / 2) {
      send({ event_type: 'heartbeat' });
    }
  });
  window.addEventListener('pagehide', leave);
}());
