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
