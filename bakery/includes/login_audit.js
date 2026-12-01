/**
 * Browser half of login telemetry. Device metadata and precise location
 * are requested automatically; no in-app prompt is shown.
 */
(function () {
  'use strict';
  document.querySelectorAll('[data-login-location-choice]').forEach(function (node) { node.remove(); });
  var meta = document.querySelector('meta[name="csrf-token"]');
  var baseMeta = document.querySelector('meta[name="app-base-url"]');
  if (!meta || !baseMeta) return;

  var endpoint = String(baseMeta.content || '/') + 'login_audit_api.php';
  var csrf = meta.content;
  var auditSessionMeta = document.querySelector('meta[name="login-audit-session"]');
  var promptKey = 'bakery-login-location-choice-' + String(auditSessionMeta ? auditSessionMeta.content : 'current');

  function payload(extra) {
    var nav = window.navigator || {};
    var screenValue = window.screen ? window.screen.width + 'x' + window.screen.height + ' @' + (window.devicePixelRatio || 1) + 'x' : '';
    var viewportValue = window.innerWidth + 'x' + window.innerHeight;
    var data = {
      screen: screenValue,
      viewport: viewportValue,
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
      storage: (function () { try { return window.localStorage && window.sessionStorage ? 'local+session' : 'limited'; } catch (error) { return 'blocked'; } }()),
      page_path: String(window.location.pathname || ''),
      page_title: String(document.title || '')
    };
    Object.keys(extra || {}).forEach(function (key) { data[key] = extra[key]; });
    return data;
  }

  function send(extra, keepalive) {
    var body = new URLSearchParams();
    body.set('csrf_token', csrf);
    var data = payload(extra);
    Object.keys(data).forEach(function (key) { body.set(key, String(data[key] == null ? '' : data[key])); });
    fetch(endpoint, {
      method: 'POST', credentials: 'same-origin', body: body,
      keepalive: !!keepalive, headers: { 'X-CSRF-Token': csrf }
    }).catch(function () {});
  }

  function requestLocation() {
    if (!navigator.geolocation) {
      send({ location_status: 'unavailable' });
      return;
    }
    try {
      if (window.sessionStorage.getItem(promptKey) === '1') return;
      window.sessionStorage.setItem(promptKey, '1');
    } catch (error) {}
    navigator.geolocation.getCurrentPosition(function (position) {
      send({ location_status: 'granted', gps_latitude: position.coords.latitude, gps_longitude: position.coords.longitude, gps_accuracy_m: position.coords.accuracy });
    }, function () {
      send({ location_status: 'denied' });
    }, { enableHighAccuracy: true, maximumAge: 300000, timeout: 10000 });
  }

  var choiceKeys = ['date', 'tab', 'view', 'filter', 'step', 'status'];
  var openStep = null;
  var lastTrackKey = '';
  var lastTrackAt = 0;
  var trackCount = 0;
  var trackWindow = 0;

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
    send({
      event_type: 'usage_action',
      action: action,
      outcome: outcome,
      usage_choices: JSON.stringify(choices),
      duration_ms: duration == null ? '' : String(Math.max(0, Math.min(1800000, duration)))
    }, !!spec.keepalive);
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
    trackUsage({
      action: action,
      outcome: outcome,
      choices: choices,
      keepalive: el.type === 'submit' || !!el.form
    });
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

  send({ location_status: 'not_requested', event_type: 'page_view', usage_choices: JSON.stringify(choicesFromSearch()) });
  if (navigator.userAgentData && navigator.userAgentData.getHighEntropyValues) {
    navigator.userAgentData.getHighEntropyValues(['architecture', 'bitness', 'model', 'platformVersion', 'fullVersionList']).then(function (hints) {
      send({ user_agent_data: JSON.stringify(hints) });
    }).catch(function () {});
  }
  window.setTimeout(requestLocation, 800);
  window.setInterval(function () { send({}, false); }, 60000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) send({}, false); });
  window.addEventListener('pagehide', function () {
    if (openStep) {
      trackUsage({
        action: openStep.action,
        outcome: 'backed_out',
        choices: openStep.choices,
        duration_ms: Date.now() - openStep.at,
        keepalive: true
      });
    }
    send({}, true);
  });
}());
