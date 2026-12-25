/*
 * Delivery Manager (delivery_manager.php).
 * Every control works without this file: arrows and forms post to the server.
 * With it, stops reorder in place (drag, or the arrows) until "Save order",
 * confirms ask first, the date picker opens its day, and the rule form shows
 * only the fields a rule needs.
 */
(function () {
  'use strict';

  var dirtyForms = 0;
  var submitting = false;

  function closest(el, selector) {
    while (el && el.nodeType === 1) {
      if (el.matches ? el.matches(selector) : el.msMatchesSelector(selector)) {
        return el;
      }
      el = el.parentNode;
    }
    return null;
  }

  function stopsOf(list) {
    return Array.prototype.filter.call(list.children, function (child) {
      return child.hasAttribute && child.hasAttribute('data-dm-stop');
    });
  }

  function renumber(list) {
    var stops = stopsOf(list);
    stops.forEach(function (stop, index) {
      var num = stop.querySelector('[data-dm-num]');
      if (num) {
        num.textContent = String(index + 1);
      }
      var up = stop.querySelector('[data-dm-move="-1"]');
      var down = stop.querySelector('[data-dm-move="1"]');
      if (up) {
        up.disabled = index === 0;
      }
      if (down) {
        down.disabled = index === stops.length - 1;
      }
    });
  }

  function markDirty(form) {
    if (!form.classList.contains('is-dirty')) {
      form.classList.add('is-dirty');
      dirtyForms++;
    }
  }

  function setupSortable(form) {
    var list = form.querySelector('ol');
    if (!list) {
      return;
    }
    var dragging = null;

    form.addEventListener('click', function (event) {
      var button = closest(event.target, '[data-dm-move]');
      if (!button || button.disabled) {
        return;
      }
      event.preventDefault();
      var stop = closest(button, '[data-dm-stop]');
      if (!stop) {
        return;
      }
      if (button.getAttribute('data-dm-move') === '-1') {
        var previous = stop.previousElementSibling;
        if (previous) {
          list.insertBefore(stop, previous);
        }
      } else {
        var next = stop.nextElementSibling;
        if (next) {
          list.insertBefore(next, stop);
        }
      }
      renumber(list);
      markDirty(form);
      var same = stop.querySelector('[data-dm-move="' + button.getAttribute('data-dm-move') + '"]');
      if (same && !same.disabled) {
        same.focus();
      }
    });

    list.addEventListener('dragstart', function (event) {
      var stop = closest(event.target, '[data-dm-stop]');
      if (!stop) {
        return;
      }
      dragging = stop;
      stop.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        try {
          event.dataTransfer.setData('text/plain', '');
        } catch (ignore) {
          /* Some browsers refuse setData on drag start; dragging still works. */
        }
      }
    });

    list.addEventListener('dragover', function (event) {
      if (!dragging) {
        return;
      }
      var over = closest(event.target, '[data-dm-stop]');
      if (!over || over === dragging || over.parentNode !== list) {
        return;
      }
      event.preventDefault();
      var rect = over.getBoundingClientRect();
      var after = event.clientY > rect.top + rect.height / 2;
      stopsOf(list).forEach(function (stop) {
        stop.classList.remove('is-drop-before', 'is-drop-after');
      });
      over.classList.add(after ? 'is-drop-after' : 'is-drop-before');
    });

    list.addEventListener('drop', function (event) {
      if (!dragging) {
        return;
      }
      event.preventDefault();
      var over = closest(event.target, '[data-dm-stop]');
      if (over && over !== dragging && over.parentNode === list) {
        var rect = over.getBoundingClientRect();
        if (event.clientY > rect.top + rect.height / 2) {
          list.insertBefore(dragging, over.nextElementSibling);
        } else {
          list.insertBefore(dragging, over);
        }
        renumber(list);
        markDirty(form);
      }
    });

    list.addEventListener('dragend', function () {
      if (dragging) {
        dragging.classList.remove('is-dragging');
      }
      dragging = null;
      stopsOf(list).forEach(function (stop) {
        stop.classList.remove('is-drop-before', 'is-drop-after');
      });
    });

    form.addEventListener('submit', function () {
      submitting = true;
    });
  }

  function setupRuleForm(form) {
    var select = form.querySelector('[data-dm-rule-type]');
    var needs = {};
    try {
      needs = JSON.parse(form.getAttribute('data-dm-needs') || '{}') || {};
    } catch (ignore) {
      needs = {};
    }
    if (!select) {
      return;
    }
    function apply() {
      var wanted = needs[select.value] || [];
      Array.prototype.forEach.call(form.querySelectorAll('[data-dm-field]'), function (field) {
        var name = field.getAttribute('data-dm-field');
        var show;
        if (name === 'note') {
          show = true;
        } else if (name === 'day') {
          show = select.value !== 'route_start';
        } else {
          show = wanted.indexOf(name) !== -1;
        }
        field.hidden = !show;
        Array.prototype.forEach.call(field.querySelectorAll('input, select'), function (input) {
          input.disabled = !show;
        });
      });
    }
    select.addEventListener('change', apply);
    apply();
  }

  function init() {
    var page = document.querySelector('.dm-page');
    if (!page) {
      return;
    }

    Array.prototype.forEach.call(page.querySelectorAll('[data-dm-sortable]'), setupSortable);
    Array.prototype.forEach.call(page.querySelectorAll('[data-dm-rule-form]'), setupRuleForm);

    Array.prototype.forEach.call(page.querySelectorAll('[data-dm-autosubmit]'), function (input) {
      input.addEventListener('change', function () {
        if (input.form && input.value) {
          input.form.submit();
        }
      });
    });

    page.addEventListener('click', function (event) {
      var button = closest(event.target, '[data-dm-confirm]');
      if (!button) {
        return;
      }
      var message = button.getAttribute('data-dm-confirm') || '';
      if (message !== '' && !window.confirm(message)) {
        event.preventDefault();
        event.stopPropagation();
      }
    });

    page.addEventListener('submit', function () {
      submitting = true;
    });

    window.addEventListener('beforeunload', function (event) {
      if (dirtyForms > 0 && !submitting) {
        event.preventDefault();
        event.returnValue = '';
      }
    });

    setupTodayLive(page);
  }

  function setupTodayLive(page) {
    var board = page.querySelector('[data-dm-dispatch]');
    if (!board) {
      // Suggestions shows "Refreshing suggestions…" too, with no dispatch board.
      if (page.querySelector('[data-dm-refreshing]')) {
        refreshInBackground(page, '');
      }
      return;
    }
    var jsonUrl = board.getAttribute('data-dm-json') || '';
    var csrf = board.getAttribute('data-dm-csrf') || '';
    var stamp = page.querySelector('[data-dm-updated]');
    var fetchedAt = Date.now();
    var pollTimer = null;
    var ageTimer = null;

    function copyText(text) {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        return navigator.clipboard.writeText(text);
      }
      return Promise.reject();
    }

    page.addEventListener('click', function (event) {
      var update = closest(event.target, '[data-dm-apply-update]');
      if (update) {
        window.location.reload();
        return;
      }
      var button = closest(event.target, '[data-dm-copy]');
      if (!button) {
        return;
      }
      var text = button.getAttribute('data-dm-copy') || '';
      copyText(text).then(function () {
        if (window.BakeryUI && typeof window.BakeryUI.toast === 'function') {
          window.BakeryUI.toast(button.getAttribute('data-dm-copied') || button.textContent);
        }
      }).catch(function () {
        window.prompt('', text);
      });
    });

    function showAge() {
      if (!stamp) {
        return;
      }
      var seconds = Math.max(0, Math.round((Date.now() - fetchedAt) / 1000));
      var template = stamp.getAttribute('data-dm-age') || stamp.textContent || '';
      if (template.indexOf(':sec') !== -1) {
        stamp.textContent = template.replace(':sec', String(seconds));
      }
    }

    function applyCounts(payload) {
      if (!payload || !payload.counts) {
        return;
      }
      var keys = ['unassigned', 'over_limit', 'archived', 'not_started', 'silent', 'late_risk'];
      var changed = false;
      keys.forEach(function (key) {
        var next = String(payload.counts[key] == null ? '' : payload.counts[key]);
        var prev = board.getAttribute('data-count-' + key.replace('_', '-')) || board.getAttribute('data-count-' + key);
        if (key === 'over_limit') {
          prev = board.getAttribute('data-count-over-limit');
        } else if (key === 'not_started') {
          prev = board.getAttribute('data-count-not-started');
        } else if (key === 'late_risk') {
          prev = board.getAttribute('data-count-late-risk');
        } else {
          prev = board.getAttribute('data-count-' + key);
        }
        if (prev !== null && next !== '' && prev !== next) {
          changed = true;
        }
      });
      fetchedAt = Date.now();
      if (stamp && payload.updated_at) {
        stamp.setAttribute('data-dm-updated-at', payload.updated_at);
      }
      showAge();
      var keysNow = keys.map(function (key) {
        return String(payload.counts[key] == null ? '' : payload.counts[key]);
      }).join('|');
      board.setAttribute('data-dm-live-counts', keysNow);
      if (changed) {
        var notice = page.querySelector('[data-dm-changed]');
        if (notice) {
          notice.hidden = false;
        }
      }
    }

    function poll() {
      if (document.hidden || jsonUrl === '') {
        return;
      }
      fetch(jsonUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (response) { return response.json(); })
        .then(applyCounts)
        .catch(function () { /* Keep the last good board if a poll fails. */ });
    }

    function startPoll() {
      if (pollTimer) {
        return;
      }
      pollTimer = window.setInterval(poll, 60000);
      if (!ageTimer) {
        ageTimer = window.setInterval(showAge, 1000);
      }
    }

    function stopPoll() {
      if (pollTimer) {
        window.clearInterval(pollTimer);
        pollTimer = null;
      }
    }

    document.addEventListener('visibilitychange', function () {
      if (document.hidden) {
        stopPoll();
      } else {
        poll();
        startPoll();
      }
    });

    if (board.getAttribute('data-dm-needs-refresh') === '1') {
      refreshInBackground(page, csrf);
    }

    if (!document.hidden) {
      startPoll();
    }
  }

  /* Refresh suggestions once after the page opens. "Refreshing suggestions…"
     always clears: when another refresh holds the lock it says so, and when
     the call fails the Refresh button still works. */
  function refreshInBackground(page, csrf) {
    var refreshing = page.querySelector('[data-dm-refreshing]');
    if (!csrf) {
      var field = page.querySelector('input[name="csrf_token"]');
      csrf = field ? field.value : '';
    }
    if (!csrf || typeof window.fetch !== 'function' || typeof window.FormData !== 'function') {
      if (refreshing) {
        refreshing.hidden = true;
      }
      return;
    }
    var body = new FormData();
    body.append('csrf_token', csrf);
    body.append('action', 'refresh_background');
    body.append('view', 'today');
    fetch(window.location.pathname, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-CSRF-Token': csrf },
      body: body
    }).then(function (response) { return response.json(); })
      .then(function (payload) {
        if (refreshing) {
          var lockedText = refreshing.getAttribute('data-dm-locked-text') || '';
          if (payload && payload.locked && lockedText !== '') {
            refreshing.textContent = lockedText;
          } else {
            refreshing.hidden = true;
          }
        }
        if (payload && payload.ok && typeof payload.open === 'number') {
          var badge = page.querySelector('.dm-tab__count');
          if (badge) {
            badge.textContent = String(payload.open);
            badge.hidden = payload.open <= 0;
          }
        }
      })
      .catch(function () {
        /* The Refresh button still works. */
        if (refreshing) {
          refreshing.hidden = true;
        }
      });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
