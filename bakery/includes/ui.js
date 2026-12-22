/**
 * Shared browser helpers for Sour Flour OS.
 * Load this file before any script that calls BakeryUI.
 */
(function (window, document) {
  'use strict';

  // bakery_ui_script_tag() prints a small inline stub first, so pages still
  // escape text if this file fails to load. Replace the stub, never the kit.
  if (window.BakeryUI && typeof window.BakeryUI.escapeHtml === 'function' && !window.BakeryUI.__stub) {
    return;
  }

  var ENTITY = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  };

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (ch) {
      return ENTITY[ch];
    });
  }

  function closeLabel() {
    if (window.__BAKERY_UI__ && window.__BAKERY_UI__.close) {
      return String(window.__BAKERY_UI__.close);
    }
    var lang = document && document.documentElement ? String(document.documentElement.lang || '') : '';
    return lang.indexOf('es') === 0 ? 'Cerrar' : 'Close';
  }

  function ensureDismiss(el, onDismiss) {
    if (!el || !document || typeof document.createElement !== 'function') {
      return;
    }
    if (el.querySelector && el.querySelector('[data-bakery-ui-dismiss]')) {
      return;
    }
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.setAttribute('data-bakery-ui-dismiss', '1');
    btn.setAttribute('aria-label', closeLabel());
    btn.textContent = '\u00d7';
    btn.style.minWidth = '44px';
    btn.style.minHeight = '44px';
    btn.style.marginLeft = '8px';
    btn.style.border = '0';
    btn.style.background = 'transparent';
    btn.style.color = 'inherit';
    btn.style.fontSize = '20px';
    btn.style.lineHeight = '1';
    btn.style.cursor = 'pointer';
    btn.addEventListener('click', function () {
      if (typeof onDismiss === 'function') {
        onDismiss();
        return;
      }
      hideToast(el);
    });
    el.appendChild(btn);
  }

  // Inline display is managed only on the toast this kit creates. A page's own
  // toast keeps its own show/hide code; setting display:none on it would hide
  // every later message, because those pages only clear `hidden`.
  function hideToast(el) {
    if (!el) {
      return;
    }
    el.hidden = true;
    if (el._bakeryUiOwned) {
      el.style.display = 'none';
    }
    if (el.classList) {
      el.classList.remove('is-visible');
    }
  }

  function showToastEl(el) {
    if (!el) {
      return;
    }
    el.hidden = false;
    if (el._bakeryUiOwned) {
      el.style.display = 'block';
    }
    if (el.classList) {
      el.classList.add('is-visible');
    }
  }

  /**
   * Adds role/aria-live. A close button is opt-in ({dismissible: true}) so
   * existing toasts keep their look and stay tap-through where they were.
   */
  function enhanceToast(el, options) {
    if (!el) {
      return el;
    }
    if (!el.getAttribute('role')) {
      el.setAttribute('role', 'status');
    }
    if (!el.getAttribute('aria-live')) {
      el.setAttribute('aria-live', 'polite');
    }
    if (options && options.dismissible) {
      ensureDismiss(el);
    }
    return el;
  }

  function fallbackToast() {
    var el = document.getElementById('bakery-ui-toast');
    if (el) {
      return el;
    }
    el = document.createElement('div');
    el.id = 'bakery-ui-toast';
    el._bakeryUiOwned = true;
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.style.cssText = 'position:fixed;left:50%;bottom:1.25rem;transform:translateX(-50%);z-index:10050;max-width:calc(100vw - 24px);padding:12px 14px;background:#1c1917;color:#fafaf9;border-radius:8px;font:600 16px/1.35 system-ui,sans-serif;box-shadow:0 8px 24px rgba(0,0,0,.25);display:none;';
    document.body.appendChild(el);
    return el;
  }

  function toast(message, options) {
    options = options || {};
    if (!document || message == null || message === '') {
      return null;
    }
    var el = options.target || null;
    if (typeof el === 'string') {
      el = document.getElementById(el);
    }
    if (!el) {
      el = fallbackToast();
    }
    enhanceToast(el, { dismissible: !!el._bakeryUiOwned });
    var text = el.querySelector ? el.querySelector('[data-bakery-ui-text]') : null;
    if (!text) {
      text = document.createElement('span');
      text.setAttribute('data-bakery-ui-text', '1');
      el.insertBefore(text, el.firstChild);
    }
    text.textContent = String(message);
    if (options.error) {
      el.classList.add('error');
    } else if (el.classList) {
      el.classList.remove('error');
    }
    showToastEl(el);
    var duration = options.duration;
    if (duration == null) {
      duration = 3200;
    }
    if (el._bakeryUiTimer) {
      window.clearTimeout(el._bakeryUiTimer);
      el._bakeryUiTimer = null;
    }
    if (duration > 0) {
      el._bakeryUiTimer = window.setTimeout(function () {
        hideToast(el);
      }, duration);
    }
    return el;
  }

  window.BakeryUI = {
    escapeHtml: escapeHtml,
    toast: toast,
    enhanceToast: enhanceToast
  };
})(window, document);
