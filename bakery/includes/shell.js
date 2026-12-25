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
  //
  // The entry is only added right after a tap or a key press: Chrome skips,
  // on Back, an entry a page added without one, and Back would leave the page.
  var overlayEntry = false;
  var overlayToken = 0;
  var overlayTimer = 0;
  var overlayClosing = false;
  var overlayOpen = [];
  var overlayOpener = null;
  var pendingSubmit = null;
  var pendingReplace = null;

  // Set once this page is on its way out (a link, a form, a script
  // navigation). Closing an overlay must not call history.back() then: that
  // would cancel the navigation the same tap started.
  var leaving = false;
  var leavingTimer = 0;
  function markLeaving() {
    leaving = true;
    window.clearTimeout(leavingTimer);
    // A download or an empty answer never unloads the page: forget it after 5 s.
    leavingTimer = window.setTimeout(function () { leaving = false; }, 5000);
  }
  window.addEventListener('beforeunload', markLeaving);

  function shown(el) {
    if (!el || el.hidden || el.getAttribute('aria-hidden') === 'true') return false;
    return el.getClientRects().length > 0;
  }

  // Driver mode keeps its own Back handling (the driver train, #136) on the
  // route page (driver.php, which a manager also opens with Open route). Only
  // that page loads driver_route.js. The other pages under the driver bar
  // (survey, Call HQ, time clock, pack list, stops, QR) are handled here, so
  // Back closes their More sheet instead of leaving the page.
  function driverMode() {
    return !!document.getElementById('driverRouteRoot');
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

  // A tap or key press happened a moment ago (or the browser cannot say).
  function hasGesture() {
    var ua = navigator.userActivation;
    return !ua || ua.isActive;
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
    // Only a newly opened overlay adds the entry, and only after a tap or a
    // key press. One that would not close on Back must never add it again,
    // or Back could not leave the page.
    if (opened.length && !overlayEntry && !leaving && hasGesture()) {
      overlayEntry = true;
      overlayToken = Date.now();
      window.history.pushState({ sfOverlay: overlayToken }, '');
    } else if (!now.length && overlayEntry && !overlayClosing && !leaving) {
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

  // Old Safari (iOS 12 to 15.3) and Chrome before 81 have no event.submitter,
  // so remember the submit button a click last pressed.
  var lastSubmit = null;
  document.addEventListener('click', function (event) {
    var b = event.target && event.target.closest ? event.target.closest('button, input[type="submit"], input[type="image"]') : null;
    if (!b || !b.form) return;
    var type = (b.getAttribute('type') || 'submit').toLowerCase();
    if (type === 'submit' || type === 'image') lastSubmit = b;
  }, true);

  function submitterFor(event, form) {
    if (event.submitter) return event.submitter;
    return lastSubmit && lastSubmit.form === form ? lastSubmit : null;
  }

  // Escape closes the top data-sf-overlay that its own page script left open,
  // or, when nothing else was open, a sheet that is its own page.
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    var hadOverlay = openOverlays().length > 0;
    window.setTimeout(function () {
      if (event.defaultPrevented) return;
      var open = openOverlays().filter(function (el) { return el.hasAttribute('data-sf-overlay'); });
      if (open.length) {
        closeOverlay(open[open.length - 1]);
        return;
      }
      var closer = document.querySelector('[data-sf-page-sheet] [data-sf-sheet-close][href]');
      if (closer && !hadOverlay) closePageSheet(closer.href);
    }, 0);
  }, true);

  document.addEventListener('toggle', overlaySchedule, true);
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

  // A link tapped while an overlay is open (inside it, or a bottom-bar tab
  // outside it) replaces the overlay's history entry: Back from the next page
  // comes straight here, closed, and closing the overlay cannot cancel the
  // navigation.
  document.addEventListener('click', function (event) {
    if (!overlayEntry || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var a = event.target && event.target.closest ? event.target.closest('a[href]') : null;
    if (!a) return;
    if ((a.target && a.target !== '_self') || a.hasAttribute('download')) return;
    var url;
    try { url = new URL(a.href, window.location.href); } catch (e) { return; }
    if (!/^https?:$/.test(url.protocol)) return;
    if (url.hash && url.pathname === window.location.pathname && url.search === window.location.search) return;
    event.preventDefault();
    markLeaving();
    if (a.hasAttribute('data-sf-replace') || sameScreenTab(a)) {
      // Another view of this same screen: take the overlay entry off first,
      // then swap this page for the link.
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

  // form.submit() ignores the pressed button: carry its name, value and its
  // own formaction, formmethod, formenctype and formtarget over by hand.
  function applySubmitter(form, submitter) {
    if (!submitter) return;
    ['action', 'method', 'enctype', 'target'].forEach(function (k) {
      var v = submitter.getAttribute('form' + k);
      if (v !== null) form.setAttribute(k, v);
    });
    if (submitter.name) {
      var hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = submitter.name;
      hidden.value = submitter.value;
      form.appendChild(hidden);
    }
  }

  function submitLater(job) {
    applySubmitter(job.form, job.submitter);
    if (job.method === 'post') lockForm(job.form, job.submitter);
    HTMLFormElement.prototype.submit.call(job.form);
  }

  // ---- Sheets that are their own page (Bakery Manager ?sheet=) ------------
  // A [data-sf-page-sheet] opens as an ordinary page from a
  // [data-sf-sheet-open] link, so the phone's Back goes to the page under it,
  // and no history entry is added without a tap. Close, the backdrop and
  // Escape ([data-sf-sheet-close]) go back to that page when the sheet was
  // opened from it, and replace the sheet page otherwise. A save posts in the
  // background and lands on the result, so the sheet is not left in history.
  var SHEET_FROM = 'sfSheetFrom';
  var ARRIVE = 'sfArrive';

  function absUrl(href) {
    try { return new URL(href, window.location.href).href; } catch (e) { return ''; }
  }

  function remember(key, value) {
    try {
      if (value === null) window.sessionStorage.removeItem(key);
      else window.sessionStorage.setItem(key, JSON.stringify(value));
    } catch (e) { /* private mode: fall back to replacing the page */ }
  }

  function recall(key) {
    try { return JSON.parse(window.sessionStorage.getItem(key) || 'null'); } catch (e) { return null; }
  }

  // Where this sheet page was opened from, when that page is the entry just
  // under it in history; otherwise null.
  function openedFromUnderPage() {
    var o = recall(SHEET_FROM);
    if (!o || o.sheet !== window.location.href || window.history.length < 2) return null;
    if (document.referrer && absUrl(document.referrer) !== o.from) return null;
    return o;
  }

  document.addEventListener('click', function (event) {
    var a = event.target && event.target.closest ? event.target.closest('a[data-sf-sheet-open][href]') : null;
    if (a) remember(SHEET_FROM, { sheet: absUrl(a.href), from: window.location.href });
  }, true);

  // Leave the sheet page: back to the page under it when it is there (and,
  // after a save, on to the result from there), or replace the sheet page.
  function leaveSheet(href, arrive) {
    markLeaving();
    var o = openedFromUnderPage();
    if (!o) {
      window.location.replace(href);
      return;
    }
    remember(SHEET_FROM, null);
    if (arrive && absUrl(href) !== o.from) remember(ARRIVE, { at: o.from, go: absUrl(href), t: Date.now() });
    var gone = false;
    window.addEventListener('pagehide', function () { gone = true; });
    window.setTimeout(function () { if (!gone) window.location.replace(href); }, 1500);
    window.history.back();
  }

  function closePageSheet(href) {
    leaveSheet(href, false);
  }

  // Back on the page under a sheet after a save: go on to the save's result,
  // replacing this entry, so Back from the result leaves the screen.
  function arriveIfAsked() {
    var a = recall(ARRIVE);
    if (!a) return;
    if (Date.now() - (a.t || 0) > 60000) {
      remember(ARRIVE, null);
      return;
    }
    if (a.at === window.location.href) {
      remember(ARRIVE, null);
      markLeaving();
      window.location.replace(a.go);
    }
  }
  arriveIfAsked();

  document.addEventListener('click', function (event) {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    var a = event.target && event.target.closest ? event.target.closest('a[data-sf-sheet-close][href]') : null;
    if (!a) return;
    event.preventDefault();
    closePageSheet(a.href);
  });

  document.addEventListener('DOMContentLoaded', function () {
    var sheet = document.querySelector('[data-sf-page-sheet]');
    if (!sheet || sheet.contains(document.activeElement)) return;
    if (!sheet.hasAttribute('tabindex')) sheet.setAttribute('tabindex', '-1');
    try { sheet.focus({ preventScroll: true }); } catch (e) { sheet.focus(); }
  });

  // A save from a sheet page: post it in the background, then land on the
  // result. An answer that is not a redirect is shown as it came.
  function saveFromSheet(form, submitter) {
    var data = new FormData(form);
    if (submitter && submitter.name) data.append(submitter.name, submitter.value);
    lockForm(form, submitter);
    window.fetch(formUrl(form), { method: 'POST', body: data, credentials: 'same-origin' }).then(function (res) {
      if (res.redirected) {
        leaveSheet(res.url, true);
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
  // After a POST form really submits (no page script took it over), its
  // submit buttons lock and a thin bar runs along the top of the screen, so a
  // slow phone cannot send the same save twice. GET forms (filters, exports)
  // and <form method="dialog"> are not locked. data-sf-no-lock opts a form out.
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

  // A form marked data-sf-confirm asks first (the bar's clock-out). This runs
  // in the capture phase, before the lock below and any page script.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || form.tagName !== 'FORM') return;
    var question = form.getAttribute('data-sf-confirm');
    if (!question) return;
    if (!window.confirm(question)) {
      event.preventDefault();
      event.stopPropagation();
    }
  }, true);

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || form.tagName !== 'FORM' || form.hasAttribute('data-sf-no-lock')) return;
    var submitter = submitterFor(event, form);
    lastSubmit = null;
    var target = (submitter && submitter.getAttribute('formtarget')) || form.getAttribute('target');
    if (target && target !== '_self') return;
    var method = ((submitter && submitter.getAttribute('formmethod')) || form.getAttribute('method') || 'get').toLowerCase();
    // A <form method="dialog"> only closes its dialog: nothing loads.
    if (method === 'dialog') return;
    if (form.dataset.sfBusy) {
      event.preventDefault();
      return;
    }
    var sheet = form.closest && form.closest('[data-sf-page-sheet]');
    if (sheet && !event.defaultPrevented) {
      event.preventDefault();
      if (method === 'post' && window.fetch && window.FormData) {
        saveFromSheet(form, submitter);
      } else if (method === 'get' && window.URLSearchParams) {
        // A search inside a sheet page swaps the page in place.
        var url = new URL(formUrl(form));
        url.search = new URLSearchParams(new FormData(form)).toString();
        markLeaving();
        window.location.replace(url.href);
      } else {
        applySubmitter(form, submitter);
        markLeaving();
        HTMLFormElement.prototype.submit.call(form);
      }
      return;
    }
    if (overlayEntry && !event.defaultPrevented) {
      // An overlay's entry is on top (a dialog that just closed, a sheet the
      // form sits in): take it off first, then send the form, so the Back
      // that takes it off cannot cancel the send.
      event.preventDefault();
      markLeaving();
      pendingSubmit = { form: form, submitter: submitter, method: method };
      pendingSubmit.timer = window.setTimeout(function () {
        if (!pendingSubmit) return;
        var job = pendingSubmit;
        pendingSubmit = null;
        overlayEntry = false;
        submitLater(job);
      }, 600);
      window.history.back();
      return;
    }
    window.setTimeout(function () {
      if (event.defaultPrevented) return;
      markLeaving();
      if (method === 'post') lockForm(form, submitter);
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

  // On a phone the mode pills and the mode's shortcut row scroll sideways inside
  // the top bar. Start each one with the current mode / screen in view.
  function revealActiveNavItems() {
    var rows = document.querySelectorAll('.bakery-nav--ops .bakery-nav__mode, .bakery-nav--ops .bakery-nav__mode-shortcuts');
    Array.prototype.forEach.call(rows, function (row) {
      if (row.scrollWidth <= row.clientWidth + 1) return;
      var active = row.querySelector('[aria-current="page"], [aria-pressed="true"]');
      if (!active) return;
      var r = active.getBoundingClientRect();
      var box = row.getBoundingClientRect();
      if (r.left >= box.left && r.right <= box.right) return;
      row.scrollLeft += (r.left - box.left) - (box.width - r.width) / 2;
    });
  }
  document.addEventListener('DOMContentLoaded', revealActiveNavItems);
  // Web fonts can widen the row after first paint.
  window.addEventListener('load', revealActiveNavItems);
  // A rotation or a bigger font can push the active item off the row again.
  // Phones also fire resize when the URL bar or keyboard changes the height;
  // skip those so a row the user swiped sideways is not pulled back.
  var revealNavTimer = null;
  var revealNavWidth = window.innerWidth;
  window.addEventListener('resize', function () {
    if (window.innerWidth === revealNavWidth) return;
    revealNavWidth = window.innerWidth;
    clearTimeout(revealNavTimer);
    revealNavTimer = setTimeout(revealActiveNavItems, 150);
  });

  // Those rows hide their scrollbar, so fade the edge that has more items past
  // it: a shortcut that sits wholly off the row is otherwise impossible to guess.
  function markNavRowEdges(row) {
    var max = row.scrollWidth - row.clientWidth;
    row.classList.toggle('sf-row-more-end', max > 1 && row.scrollLeft < max - 1);
    row.classList.toggle('sf-row-more-start', max > 1 && row.scrollLeft > 1);
  }
  function markAllNavRowEdges() {
    var rows = document.querySelectorAll('.bakery-nav--ops .bakery-nav__mode, .bakery-nav--ops .bakery-nav__mode-shortcuts');
    Array.prototype.forEach.call(rows, function (row) {
      markNavRowEdges(row);
      if (row.getAttribute('data-sf-edges')) return;
      row.setAttribute('data-sf-edges', '1');
      row.addEventListener('scroll', function () { markNavRowEdges(row); }, false);
    });
  }
  document.addEventListener('DOMContentLoaded', markAllNavRowEdges);
  window.addEventListener('load', markAllNavRowEdges);
  window.addEventListener('resize', markAllNavRowEdges);
  if (document.fonts && document.fonts.ready && typeof document.fonts.ready.then === 'function') {
    document.fonts.ready.then(markAllNavRowEdges, function () {});
  }

  // ---- Coming back with the Back button -----------------------------------
  // A page restored from the back-forward cache must not show an open sheet,
  // a locked button or a progress bar from before it was left.
  window.addEventListener('pageshow', function (event) {
    if (!event.persisted) return;
    leaving = false;
    window.clearTimeout(leavingTimer);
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
    arriveIfAsked();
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
    markLeaving();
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
    renderShellToast(message);
  }

  function renderShellToast(message) {
    var routeToast = document.getElementById('routeSuccessToast');
    if (routeToast) {
      routeToast.textContent = message;
      if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
        window.BakeryUI.enhanceToast(routeToast);
      }
      routeToast.hidden = false;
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
    if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
      window.BakeryUI.enhanceToast(el);
    }
    // Keep it above a bottom tab bar on phones.
    var bottomBar = document.querySelector('.bakery-nav--focused');
    if (bottomBar && window.getComputedStyle(bottomBar).position === 'fixed') {
      el.style.bottom = (Math.round(bottomBar.getBoundingClientRect().height) + 12) + 'px';
    }
    el.style.opacity = '1';
    window.setTimeout(function () {
      el.style.opacity = '0';
    }, 3200);
  }

  // A punch from the bar comes back with ?clock=in|out (time_clock.php): say
  // it happened, then drop the flag so a reload does not say it again.
  document.addEventListener('DOMContentLoaded', function () {
    var done = document.querySelector('[data-sf-clock-done]');
    if (!done) return;
    renderShellToast(done.getAttribute('data-sf-clock-done') || '');
    if (window.history && window.history.replaceState) {
      var search = String(window.location.search || '')
        .replace(/([?&])clock=(in|out)(&|$)/, function (m, lead, v, tail) { return tail ? lead : ''; });
      try {
        window.history.replaceState(window.history.state, '', window.location.pathname + search + window.location.hash);
      } catch (e) { /* the toast was the point */ }
    }
  });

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

  /** A URL without its query, so a third-party key or token never reaches the log. */
  function urlWithoutQuery(url) {
    return String(url || '').split('#')[0].split('?')[0].slice(0, 300);
  }

  /** True when the stack names at least one frame (Chrome "at ...", Safari/Firefox "fn@file"). */
  function stackHasFrames(stack) {
    return /\n\s*at |@\S+:\d+/.test(String(stack || ''));
  }

  function handleRejectionEvent(event) {
    var reason = event && event.reason;
    var message = 'unhandledrejection';
    var stack = '';
    if (reason && typeof reason === 'object') {
      message = String(reason.message || reason.error || message);
      stack = String(reason.stack || '');
      // Safari's DOMExceptions (UnknownError, AbortError ...) carry no stack;
      // their name is the only hint of what failed.
      var name = reason.name ? String(reason.name) : '';
      if (name && message.indexOf(name) !== 0) {
        message = name + ': ' + message;
      }
    } else if (reason != null) {
      message = 'non-Error rejection (' + typeof reason + '): ' + String(reason);
    }
    sendClientErrorBeacon('unhandledrejection', message, stack);
    showShellToast(somethingFailedMessage());
  }

  function handleErrorEvent(event) {
    var target = event && event.target;
    // A <script> or stylesheet that failed to load. These reach window only in
    // the capture phase, and they mean "did not load", not "did not parse".
    if (target && target !== window && target.tagName) {
      var tag = String(target.tagName).toLowerCase();
      var isStylesheet = tag === 'link' && /stylesheet/i.test(String(target.rel || ''));
      // Offline, every load fails and none of it is a bug worth a report.
      if ((tag === 'script' || isStylesheet) && navigator.onLine !== false) {
        sendClientErrorBeacon('resource', tag + ' failed to load: ' + urlWithoutQuery(target.src || target.href), '');
      }
      return;
    }
    var message = (event && event.message) ? String(event.message) : 'error';
    var stack = (event && event.error && event.error.stack) ? String(event.error.stack) : '';
    // "Script error." with no file is a cross-origin script (Google Maps); the
    // browser hides its details, and the driver could do nothing about it.
    if (/^script error\.?$/i.test(message) && !(event && event.filename)) {
      sendClientErrorBeacon('third_party', message, stack);
      return;
    }
    // A parse error has no stack frames; the file, line and column are the only
    // place it can be found.
    if (event && event.filename && !stackHasFrames(stack)) {
      stack = (stack ? stack + '\n' : '') + '@ ' + urlWithoutQuery(event.filename)
        + ':' + (event.lineno || 0) + ':' + (event.colno || 0);
    }
    sendClientErrorBeacon('error', message, stack);
    showShellToast(somethingFailedMessage());
  }

  // Errors raised before this deferred script ran were queued by the inline
  // listener at the top of <head> (includes/header.php). Report those, then
  // stop that queue so nothing is reported twice.
  var early = window.__sfErrQ;
  window.__sfErrQ = null;
  window.addEventListener('unhandledrejection', handleRejectionEvent);
  window.addEventListener('error', handleErrorEvent, true);
  if (Object.prototype.toString.call(early) === '[object Array]') {
    for (var q = 0; q < early.length; q++) {
      var item = early[q];
      if (!item || !item.e) continue;
      if (item.t === 'rejection') {
        handleRejectionEvent(item.e);
      } else {
        handleErrorEvent(item.e);
      }
    }
  }
})();
