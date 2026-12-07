/**
 * Sour Flour OS — lightweight shell interactions (no business logic).
 * Also: global browser error / unhandledrejection beacon (mission 36).
 */
(function () {
  'use strict';

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('form[data-sf-loading]').forEach(function (form) {
      form.addEventListener('submit', function () {
        form.classList.add('sf-is-loading');
        var submitter = form.querySelector('[type="submit"]');
        if (submitter && !submitter.dataset.sfOriginalText) {
          submitter.dataset.sfOriginalText = submitter.textContent || '';
          submitter.textContent = submitter.dataset.sfLoadingText || (window.__BAKERY_I18N__ && window.__BAKERY_I18N__.saving) || 'Saving…';
          submitter.disabled = true;
        }
      });
    });
  });

  // Focused-nav More sheets (driver, manager, baker, cashier) are <details>.
  // Mark the body while one is open so nav.css can lift it above the route
  // docks, and close it on an outside tap or Escape. The outside tap only
  // closes the sheet: it must not also press a button that sat behind it.
  function openMoreSheets() {
    return document.querySelectorAll('details.bakery-nav__more[open]');
  }

  function syncMoreSheetState() {
    if (!document.body) return;
    document.body.classList.toggle('bakery-nav-more-open', openMoreSheets().length > 0);
  }

  function closeMoreSheets(except) {
    Array.prototype.forEach.call(openMoreSheets(), function (sheet) {
      if (sheet !== except) sheet.removeAttribute('open');
    });
    syncMoreSheetState();
  }

  document.addEventListener('toggle', function (event) {
    var target = event.target;
    if (target && target.classList && target.classList.contains('bakery-nav__more')) {
      syncMoreSheetState();
    }
  }, true);

  document.addEventListener('click', function (event) {
    var open = openMoreSheets();
    if (!open.length) return;
    var target = event.target;
    var inside = false;
    Array.prototype.forEach.call(open, function (sheet) {
      if (sheet.contains(target)) inside = true;
    });
    if (inside) return;
    closeMoreSheets();
    // A tap on another bottom-bar tab still goes through.
    if (target && target.closest && target.closest('.bakery-nav')) return;
    event.preventDefault();
    event.stopPropagation();
  }, true);

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && openMoreSheets().length) {
      closeMoreSheets();
    }
  });

  // ---- Overlays: menus, sheets, drawers and dialogs -----------------------
  // One history entry stands for "something is open", so the phone's Back
  // button closes it instead of leaving the page. Closing it any other way
  // (its own button, an outside tap, Escape) takes that entry back off, so
  // Back never has to be pressed twice. Focus moves into an overlay when it
  // opens and back to what opened it when it closes.
  //
  // An overlay is a More sheet, the staff menu drawer, an open <dialog>, or
  // any element marked data-sf-overlay while it is shown. A data-sf-overlay
  // shows and hides with the hidden attribute, a class or aria-hidden (not an
  // inline style, which is not watched). Back closes it by pressing its
  // [data-sf-overlay-close] button, or by sending it an 'sf:overlay-close' event.
  var overlayEntry = false;
  var overlayToken = 0;
  var overlayTimer = 0;
  var overlayClosing = false;
  var overlayOpen = [];
  var overlayOpener = null;
  var pendingSubmit = null;
  var pendingReplace = null;

  function shown(el) {
    if (!el || el.hidden || el.getAttribute('aria-hidden') === 'true') return false;
    return el.getClientRects().length > 0;
  }

  // Driver mode keeps its own Back handling (the driver train, #136), so this
  // stays out of the way there and a driver never has to press Back twice.
  function driverMode() {
    return !!document.querySelector('.bakery-nav--driver');
  }

  function openOverlays() {
    var list = [];
    if (driverMode()) return list;
    Array.prototype.forEach.call(document.querySelectorAll('details.bakery-nav__more[open], dialog[open]'), function (el) {
      list.push(el);
    });
    Array.prototype.forEach.call(document.querySelectorAll('.bakery-nav--menu-open'), function (nav) {
      list.push(nav.querySelector('.bakery-nav__drawer') || nav);
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-sf-overlay]'), function (el) {
      if (shown(el)) list.push(el);
    });
    return list;
  }

  function closeOverlay(el) {
    if (el.tagName === 'DETAILS') {
      el.removeAttribute('open');
      syncMoreSheetState();
      return;
    }
    if (el.tagName === 'DIALOG') {
      if (typeof el.close === 'function') el.close(); else el.removeAttribute('open');
      return;
    }
    var nav = el.closest && el.closest('.bakery-nav--menu-open');
    if (nav) {
      var toggle = nav.querySelector('.bakery-nav__menu-toggle');
      if (toggle) toggle.click();
      return;
    }
    var closer = el.querySelector('[data-sf-overlay-close]');
    if (closer) {
      closer.click();
      return;
    }
    var evt;
    try {
      evt = new CustomEvent('sf:overlay-close', { bubbles: true });
    } catch (e) {
      evt = document.createEvent('CustomEvent');
      evt.initCustomEvent('sf:overlay-close', true, false, null);
    }
    el.dispatchEvent(evt);
  }

  function closeAllOverlays() {
    overlayClosing = true;
    openOverlays().reverse().forEach(closeOverlay);
    overlayClosing = false;
  }

  function focusTargetFor(el) {
    if (el.tagName === 'DETAILS') {
      return el.querySelector('.bakery-nav__more-sheet') || el;
    }
    return el;
  }

  function overlayReconcile() {
    overlayTimer = 0;
    var now = openOverlays();
    var opened = now.filter(function (el) { return overlayOpen.indexOf(el) === -1; });
    var closed = overlayOpen.filter(function (el) { return now.indexOf(el) === -1; });
    overlayOpen = now;

    opened.forEach(function (el) {
      // Dialogs focus themselves. A sheet takes focus on its panel, not its
      // first field, so a phone keyboard does not jump up.
      if (el.tagName === 'DIALOG' || el.contains(document.activeElement)) return;
      var target = focusTargetFor(el);
      if (!target.hasAttribute('tabindex')) target.setAttribute('tabindex', '-1');
      try { target.focus({ preventScroll: true }); } catch (e) { target.focus(); }
    });
    if (closed.length && overlayOpener && !now.length) {
      var active = document.activeElement;
      var lost = !active || active === document.body || closed.some(function (el) { return el.contains(active); });
      if (lost && document.contains(overlayOpener)) {
        try { overlayOpener.focus({ preventScroll: true }); } catch (e2) { overlayOpener.focus(); }
      }
      overlayOpener = null;
    }

    if (!window.history || !window.history.pushState) return;
    // Only a newly opened overlay adds the entry. One that would not close on
    // Back must never add it again, or Back could not leave the page.
    if (opened.length && !overlayEntry) {
      overlayEntry = true;
      overlayToken = Date.now();
      window.history.pushState({ sfOverlay: overlayToken }, '');
    } else if (!now.length && overlayEntry && !overlayClosing) {
      overlayEntry = false;
      // Another script may have added its own entry on top: leave that one.
      if (window.history.state && window.history.state.sfOverlay === overlayToken) window.history.back();
    }
  }

  function overlaySchedule() {
    if (!overlayTimer) overlayTimer = window.setTimeout(overlayReconcile, 0);
  }

  document.addEventListener('click', function (event) {
    var el = event.target && event.target.closest ? event.target.closest('button, a, summary, [role="button"], [tabindex]') : null;
    if (el && !overlayOpen.some(function (o) { return o.contains(el); })) overlayOpener = el;
  }, true);

  // Escape closes the top data-sf-overlay that its own page script left open.
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape' || event.defaultPrevented) return;
    window.setTimeout(function () {
      var open = openOverlays().filter(function (el) { return el.hasAttribute('data-sf-overlay'); });
      if (open.length) closeOverlay(open[open.length - 1]);
    }, 0);
  });

  document.addEventListener('toggle', overlaySchedule, true);
  // A sheet the server rendered open (a ?sheet= page) counts from the start.
  document.addEventListener('DOMContentLoaded', overlaySchedule);
  document.addEventListener('close', overlaySchedule, true);

  if (window.MutationObserver) {
    // Cheap tag checks only: the driver map changes attributes constantly.
    new MutationObserver(function (records) {
      for (var i = 0; i < records.length; i++) {
        var t = records[i].target;
        if (t.nodeType === 1 && (t.tagName === 'DETAILS' || t.tagName === 'DIALOG' || t.tagName === 'NAV' || t.hasAttribute('data-sf-overlay'))) {
          overlaySchedule();
          return;
        }
      }
    }).observe(document.documentElement, {
      subtree: true,
      attributes: true,
      attributeFilter: ['open', 'class', 'hidden', 'aria-hidden']
    });
  }

  window.addEventListener('popstate', function (event) {
    if (overlayEntry) {
      overlayEntry = false;
      // The overlay's entry is off: now send the form or open the link that
      // was waiting for it. The page is leaving, so nothing needs closing.
      if (pendingSubmit) {
        var job = pendingSubmit;
        pendingSubmit = null;
        window.clearTimeout(job.timer);
        submitLater(job);
        return;
      }
      if (pendingReplace) {
        var go = pendingReplace;
        pendingReplace = null;
        window.clearTimeout(go.timer);
        window.location.replace(go.href);
        return;
      }
      // Back while something is open: close it and stay on the page. The next
      // reconcile sees what closed and hands focus back to what opened it.
      closeAllOverlays();
      return;
    }
    // A forward step onto an entry whose overlay is gone: skip past it.
    if (event.state && event.state.sfOverlay && !openOverlays().length) {
      window.history.back();
    }
  });

  // A link tapped inside an open overlay replaces the overlay's history entry,
  // so Back from the next page comes straight here, closed.
  document.addEventListener('click', function (event) {
    if (!overlayEntry || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
    if (!a || !overlayOpen.some(function (o) { return o.contains(a); })) return;
    if ((a.target && a.target !== '_self') || a.hasAttribute('download')) return;
    var url;
    try { url = new URL(a.href, window.location.href); } catch (e) { return; }
    if (!/^https?:$/.test(url.protocol)) return;
    if (url.hash && url.pathname === window.location.pathname && url.search === window.location.search) return;
    event.preventDefault();
    if (a.hasAttribute('data-sf-replace')) {
      // A sheet that is its own page (a ?sheet= URL): take the overlay entry
      // off, then swap the sheet page for the link, so the sheet leaves no
      // entry of its own behind.
      pendingReplace = { href: url.href };
      pendingReplace.timer = window.setTimeout(function () {
        if (!pendingReplace) return;
        var go = pendingReplace;
        pendingReplace = null;
        overlayEntry = false;
        window.location.replace(go.href);
      }, 600);
      window.history.back();
      return;
    }
    overlayEntry = false;
    window.location.replace(url.href);
  });

  // A form's own URL, read from the attribute: a field named "action" or
  // "id" (common here) shadows the form's action and id properties.
  function formUrl(form) {
    return new URL(form.getAttribute('action') || window.location.href, window.location.href).href;
  }

  function submitLater(job) {
    var form = job.form;
    var sheet = form.closest && form.closest('[data-sf-overlay-replace]');
    var method = (form.getAttribute('method') || 'get').toLowerCase();
    if (sheet && method === 'get' && window.URLSearchParams) {
      // A search inside a sheet page swaps the page too.
      var url = new URL(formUrl(form));
      url.search = new URLSearchParams(new FormData(form)).toString();
      window.location.replace(url.href);
      return;
    }
    if (sheet && window.fetch && window.FormData && method === 'post') {
      sendReplacing(form, job.submitter);
      return;
    }
    if (job.submitter && job.submitter.name) {
      var hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = job.submitter.name;
      hidden.value = job.submitter.value;
      form.appendChild(hidden);
    }
    lockForm(form, job.submitter);
    HTMLFormElement.prototype.submit.call(form);
  }

  // A save from a sheet that is its own page: post it in the background, then
  // swap the sheet page for the result, so Back from the result does not
  // reopen the sheet. An answer that is not a redirect is shown as it came.
  function sendReplacing(form, submitter) {
    var data = new FormData(form);
    if (submitter && submitter.name) data.append(submitter.name, submitter.value);
    lockForm(form, submitter);
    window.fetch(formUrl(form), { method: 'POST', body: data, credentials: 'same-origin' }).then(function (res) {
      if (res.redirected) {
        window.location.replace(res.url);
        return null;
      }
      return res.text().then(function (html) {
        document.open();
        document.write(html);
        document.close();
      });
    }).catch(function () {
      // Not sent again by itself: the save may have reached the server.
      unlockForm(form);
      var note = form.querySelector('.sf-form-error');
      if (!note) {
        note = document.createElement('p');
        note.className = 'sf-form-error';
        note.setAttribute('role', 'alert');
        form.insertBefore(note, form.firstChild);
      }
      note.textContent = somethingFailedMessage();
    });
  }

  // ---- Forms: one submit at a time, with progress -------------------------
  // After a form really submits (no page script took it over), its submit
  // buttons lock and a thin bar runs along the top of the screen, so a slow
  // phone cannot send the same save twice. data-sf-no-lock opts a form out.
  function progressBar(on) {
    var bar = document.getElementById('sf-progress');
    if (!bar && !on) return;
    if (!bar) {
      bar = document.createElement('div');
      bar.id = 'sf-progress';
      bar.setAttribute('aria-hidden', 'true');
      document.body.appendChild(bar);
    }
    bar.hidden = !on;
  }

  function formButtons(form) {
    var list = Array.prototype.slice.call(form.querySelectorAll('button:not([type]), button[type="submit"], input[type="submit"], input[type="image"]'));
    var formId = form.getAttribute('id');
    if (formId) {
      Array.prototype.forEach.call(document.querySelectorAll('[form="' + formId.replace(/"/g, '') + '"]'), function (b) {
        if (b.matches('button:not([type]), button[type="submit"], input[type="submit"]')) list.push(b);
      });
    }
    return list;
  }

  function unlockForm(form) {
    window.clearTimeout(form._sfUnlock);
    delete form.dataset.sfBusy;
    form.removeAttribute('aria-busy');
    formButtons(form).forEach(function (b) {
      if (b.dataset.sfLocked) {
        b.disabled = false;
        delete b.dataset.sfLocked;
      }
      b.classList.remove('sf-is-busy');
    });
    if (!document.querySelector('form[data-sf-busy]')) progressBar(false);
  }

  function lockForm(form, submitter) {
    form.dataset.sfBusy = '1';
    form.setAttribute('aria-busy', 'true');
    formButtons(form).forEach(function (b) {
      if (!b.disabled) {
        b.disabled = true;
        b.dataset.sfLocked = '1';
      }
    });
    if (submitter && submitter.classList) submitter.classList.add('sf-is-busy');
    progressBar(true);
    window.clearTimeout(form._sfUnlock);
    // A download or a server that never answers must not leave it locked.
    form._sfUnlock = window.setTimeout(function () { unlockForm(form); }, 20000);
  }

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || form.tagName !== 'FORM' || form.hasAttribute('data-sf-no-lock')) return;
    var target = form.getAttribute('target');
    if (target && target !== '_self') return;
    if (form.dataset.sfBusy) {
      event.preventDefault();
      return;
    }
    var submitter = event.submitter || null;
    if (overlayEntry && !event.defaultPrevented && overlayOpen.some(function (o) { return o.contains(form); })) {
      // Take the overlay's history entry off first, then send the form,
      // so Back from the result does not land on a dead entry.
      event.preventDefault();
      pendingSubmit = { form: form, submitter: submitter };
      pendingSubmit.timer = window.setTimeout(function () {
        if (!pendingSubmit) return;
        var job = pendingSubmit;
        pendingSubmit = null;
        submitLater(job);
      }, 600);
      window.history.back();
      return;
    }
    window.setTimeout(function () {
      if (!event.defaultPrevented) lockForm(form, submitter);
    }, 0);
  });

  // The staff top bar's height, so sticky table headers sit just below it.
  function setNavHeight() {
    var nav = document.querySelector('.bakery-nav--ops');
    if (!nav || !document.documentElement.style.setProperty) return;
    var pos = window.getComputedStyle(nav).position;
    var h = (pos === 'sticky' || pos === 'fixed') ? nav.getBoundingClientRect().height : 0;
    document.documentElement.style.setProperty('--sf-nav-h', Math.round(h) + 'px');
  }
  document.addEventListener('DOMContentLoaded', setNavHeight);
  window.addEventListener('resize', setNavHeight);

  // ---- Coming back with the Back button -----------------------------------
  // A page restored from the back-forward cache must not show an open sheet,
  // a locked button or a progress bar from before it was left.
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    Array.prototype.forEach.call(document.querySelectorAll('form[data-sf-busy]'), unlockForm);
    Array.prototype.forEach.call(document.querySelectorAll('form.sf-is-loading'), function (form) {
      form.classList.remove('sf-is-loading');
      Array.prototype.forEach.call(form.querySelectorAll('[data-sf-original-text]'), function (b) {
        b.textContent = b.dataset.sfOriginalText;
        delete b.dataset.sfOriginalText;
        b.disabled = false;
      });
    });
    progressBar(false);
    var hadOverlay = overlayEntry || (window.history.state && window.history.state.sfOverlay);
    overlayEntry = false;
    closeAllOverlays();
    if (hadOverlay && window.history.state && window.history.state.sfOverlay) window.history.back();
    var evt;
    try {
      evt = new CustomEvent('sf:restored');
      window.dispatchEvent(evt);
    } catch (e) { /* old browsers: pages simply reload their own state */ }
  });

  // A reload while an overlay was open lands on its entry: make it a plain one.
  if (window.history && window.history.state && window.history.state.sfOverlay && window.history.replaceState) {
    window.history.replaceState(null, '');
  }

  // Tabs and lenses marked data-sf-replace swap the page in place, so Back
  // leaves the page instead of stepping through every tab. A bottom-bar tab
  // that opens another view of this same screen (Bakery Manager's Today,
  // Routes, Kitchen and Missed; Baker Day's stages) does the same. Driver mode
  // keeps its own Back handling.
  function sameScreenTab(a) {
    if (!a.closest('.bakery-nav--focused') || a.closest('.bakery-nav--driver')) return false;
    var u;
    try { u = new URL(a.href, window.location.href); } catch (e) { return false; }
    return u.origin === window.location.origin && u.pathname === window.location.pathname && u.search !== window.location.search;
  }

  document.addEventListener('click', function (event) {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
    if (!a || !(a.hasAttribute('data-sf-replace') || sameScreenTab(a))) return;
    if ((a.target && a.target !== '_self') || overlayEntry) return;
    event.preventDefault();
    window.location.replace(a.href);
  });

  function somethingFailedMessage() {
    return (window.__BAKERY_I18N__ && window.__BAKERY_I18N__.something_failed)
      || 'Something went wrong. Please try again.';
  }

  function isOpsWorkspace() {
    var body = document.body;
    if (!body || !body.className) return false;
    return /\bworkspace-(driver|baker|cashier)\b/.test(body.className);
  }

  function showShellToast(message) {
    if (!message || !isOpsWorkspace()) return;
    var routeToast = document.getElementById('routeSuccessToast');
    if (routeToast) {
      routeToast.hidden = false;
      routeToast.textContent = message;
      routeToast.classList.add('is-visible');
      window.setTimeout(function () {
        routeToast.classList.remove('is-visible');
      }, 3200);
      return;
    }
    var el = document.getElementById('sf-shell-toast');
    if (!el) {
      el = document.createElement('div');
      el.id = 'sf-shell-toast';
      el.setAttribute('role', 'status');
      el.setAttribute('aria-live', 'polite');
      el.style.cssText = 'position:fixed;left:50%;bottom:1.25rem;transform:translateX(-50%);z-index:9999;max-width:90vw;padding:.65rem 1rem;background:#1c1917;color:#fafaf9;border-radius:6px;font:600 0.9rem/1.35 system-ui,sans-serif;box-shadow:0 8px 24px rgba(0,0,0,.25);opacity:0;transition:opacity .2s ease;pointer-events:none;';
      document.body.appendChild(el);
    }
    el.textContent = message;
    el.style.opacity = '1';
    window.setTimeout(function () {
      el.style.opacity = '0';
    }, 3200);
  }

  function beaconPayload(kind, message, stack, reference) {
    var buildMeta = document.querySelector('meta[name="app-build"]');
    var body = new URLSearchParams();
    body.set('kind', kind || 'error');
    body.set('message', String(message || '').slice(0, 500));
    body.set('stack_head', String(stack || '').slice(0, 2000));
    body.set('page', String(window.location.pathname || '').slice(0, 1024));
    body.set('href', String(window.location.href || '').slice(0, 1024));
    body.set('build', buildMeta ? String(buildMeta.content || '') : '');
    if (reference) body.set('reference', String(reference).slice(0, 8));
    return body;
  }

  function sendClientErrorBeacon(kind, message, stack, reference) {
    var baseMeta = document.querySelector('meta[name="app-base-url"]');
    if (!baseMeta) return;
    var url = String(baseMeta.content || '/') + 'client_error_api.php';
    var body = beaconPayload(kind, message, stack, reference);
    try {
      if (navigator.sendBeacon) {
        navigator.sendBeacon(url, body);
        return;
      }
    } catch (ignore) {}
    try {
      fetch(url, {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        keepalive: true
      }).catch(function () {});
    } catch (ignore2) {}
  }

  window.bakeryReportClientError = function (kind, message, stack, reference) {
    sendClientErrorBeacon(kind, message, stack, reference);
  };

  window.addEventListener('unhandledrejection', function (event) {
    var reason = event && event.reason;
    var message = 'unhandledrejection';
    var stack = '';
    if (reason && typeof reason === 'object') {
      message = String(reason.message || reason.error || message);
      stack = String(reason.stack || '');
    } else if (reason != null) {
      message = String(reason);
    }
    sendClientErrorBeacon('unhandledrejection', message, stack);
    showShellToast(somethingFailedMessage());
  });

  window.addEventListener('error', function (event) {
    var message = (event && event.message) ? String(event.message) : 'error';
    var stack = (event && event.error && event.error.stack) ? String(event.error.stack) : '';
    sendClientErrorBeacon('error', message, stack);
    showShellToast(somethingFailedMessage());
  });
})();
