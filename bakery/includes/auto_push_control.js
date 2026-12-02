/**
 * Local admin controls: toggle auto-push to DreamHost + manual sync.
 */
(function () {
  var root = document.getElementById('auto-push-controls');
  if (!root) return;

  var base = root.getAttribute('data-base-url') || '/';
  var apiUrl = base + 'auto_push_api.php';
  var toggle = document.getElementById('auto-push-toggle');
  var syncBtn = document.getElementById('auto-push-sync');
  var statusEl = document.getElementById('auto-push-status');
  var busy = false;

  function copy(key) {
    if (key === 'unavailable') {
      return root.getAttribute('data-status-unavailable') || '';
    }
    return '';
  }

  function plainStatus(text) {
    var value = String(text == null ? '' : text);
    if (value.indexOf('<') !== -1 || value.indexOf('Warning:') !== -1) {
      return copy('unavailable');
    }
    return value;
  }

  function setStatus(text, kind) {
    if (!statusEl) return;
    statusEl.replaceChildren(document.createTextNode(plainStatus(text)));
    statusEl.className = 'auto-push-status' + (kind ? ' auto-push-status--' + kind : '');
  }

  function applyEnabled(enabled) {
    if (toggle) {
      toggle.checked = !!enabled;
      toggle.setAttribute('aria-checked', enabled ? 'true' : 'false');
    }
    root.classList.toggle('auto-push-on', !!enabled);
    root.classList.toggle('auto-push-off', !enabled);
    if (syncBtn) {
      syncBtn.classList.toggle('auto-push-sync-emphasis', !enabled);
    }
  }

  function api(action, extra) {
    extra = extra || {};
    var form = 'action=' + encodeURIComponent(action);
    Object.keys(extra).forEach(function (key) { form += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(extra[key]); });
    return fetch(apiUrl + '?action=' + encodeURIComponent(action), {
      method: action === 'status' ? 'GET' : 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
      },
      body: action === 'status' ? undefined : form,
      credentials: 'same-origin',
    }).then(function (res) {
      return res.text().then(function (text) {
        var data = null;
        var body = text ? String(text).replace(/^\uFEFF/, '').trim() : '';
        if (body.charAt(0) === '<' || body.indexOf('<br') !== -1 || body.indexOf('<b>') !== -1) {
          throw new Error(copy('unavailable'));
        }
        try {
          data = body ? JSON.parse(body) : null;
        } catch (parseErr) {
          throw new Error(copy('unavailable'));
        }
        if (!res.ok || (data && data.ok === false)) {
          var err =
            (data && (data.error || data.message)) ||
            ('HTTP ' + res.status);
          if (data && data.output && String(data.output).indexOf('<') === -1) {
            var tail = String(data.output).trim().split(/\r?\n/).slice(-4).join(' | ');
            if (tail) {
              err += (err ? ': ' : '') + tail;
            }
          }
          throw new Error(plainStatus(err));
        }
        return data || {};
      });
    });
  }

  function ago(iso) {
    var t = Date.parse(iso || '');
    if (!t) return '';
    var mins = Math.max(0, Math.round((Date.now() - t) / 60000));
    if (mins < 1) return 'just now';
    if (mins < 60) return mins + ' min ago';
    var hours = Math.round(mins / 60);
    if (hours < 48) return hours + ' h ago';
    return Math.round(hours / 24) + ' days ago';
  }

  function statusText(data) {
    if (!data.enabled) {
      return 'Auto-push OFF: local changes are not reaching Staging';
    }
    var result = data.result;
    if (result && !result.ok) {
      var why = result.summary || 'push failed';
      return 'Staging push FAILED ' + ago(result.at) + ': ' + why +
        (data.pending ? ' (will retry)' : '');
    }
    if (data.pending) {
      return 'Change queued for Staging…';
    }
    if (!data.watching) {
      return 'Auto-push on (starting file watcher…)';
    }
    if (result && result.ok) {
      return 'Staging up to date · last push ' + ago(result.at);
    }
    return 'Watching local files for Staging';
  }

  function statusKind(data) {
    if (!data.enabled) return 'warn';
    if (data.result && !data.result.ok) return 'error';
    if (data.pending || !data.watching) return 'busy';
    return 'ok';
  }

  function refresh() {
    return api('status').then(function (data) {
      applyEnabled(!!data.enabled);
      if (!busy) {
        setStatus(statusText(data), statusKind(data));
      }
      return data;
    });
  }

  // Keep the chip honest while the page stays open: a background push can
  // finish or fail long after the page loaded.
  setInterval(function () {
    if (document.hidden || busy) return;
    refresh().catch(function () {});
  }, 30000);

  if (toggle) {
    toggle.addEventListener('change', function () {
      if (busy) {
        toggle.checked = !toggle.checked;
        return;
      }
      busy = true;
      var wantOn = !!toggle.checked;
      setStatus(wantOn ? 'Enabling…' : 'Disabling…', 'busy');
      api(wantOn ? 'enable' : 'disable')
        .then(function (data) {
          applyEnabled(!!data.enabled);
          setStatus(data.message || statusText(data), data.enabled && data.watching ? 'ok' : (data.enabled ? 'warn' : 'warn'));
        })
        .catch(function (err) {
          applyEnabled(!wantOn);
          setStatus(err.message || 'Toggle failed', 'error');
        })
        .then(function () {
          busy = false;
        });
    });
  }

  if (syncBtn) {
    syncBtn.addEventListener('click', function () {
      if (busy) return;
      busy = true;
      syncBtn.disabled = true;
      setStatus('Syncing to staging…', 'busy');
      api('sync')
        .then(function (data) {
          applyEnabled(!!data.enabled);
          var msg = data.message || 'Sync finished';
          if (data.output && /Nothing to upload/i.test(data.output)) {
            msg = 'Already in sync: nothing new to upload';
          } else if (data.output && /Uploading\s+(\d+)/i.test(data.output)) {
            var m = data.output.match(/Uploading\s+(\d+)/i);
            msg = 'Uploaded ' + m[1] + ' file(s) to staging';
          }
          setStatus(msg, data.ok ? 'ok' : 'error');
        })
        .catch(function (err) {
          setStatus(err.message || 'Sync failed', 'error');
        })
        .then(function () {
          busy = false;
          syncBtn.disabled = false;
        });
    });
  }

  refresh().catch(function (err) {
    setStatus(err.message || 'Could not load sync status', 'error');
  });
})();
