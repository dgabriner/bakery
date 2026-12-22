/**
 * Staff navigation menus: keep every open menu inside the screen, and find a page by name.
 *
 * - A dropdown panel or More sheet ([data-nav-popover]) gets --nav-pop-max (the room left
 *   between it and the screen edge) and --nav-pop-shift (a sideways nudge so it never runs
 *   off the left or right). nav.css turns those into max-height + scrolling.
 * - The operations menu has a "Find a page" box ([data-nav-find]) that lists matching pages
 *   from the menu itself. "/" focuses it on a computer.
 * - --sf-nav-top / --sf-nav-bottom on <html> are where the operations bar starts and ends, so
 *   the floating Photo button can ride in the bar's first row on a computer and sit just below
 *   the bar on a phone, instead of on top of Log out or Menu.
 */
(function () {
  'use strict';

  var EDGE = 8;

  function popoverAnchor(el) {
    var parent = el.parentElement;
    if (!parent) {
      return null;
    }
    var summary = parent.querySelector(':scope > summary');
    if (summary) {
      return summary;
    }
    return parent.querySelector('[data-nav-find-input]');
  }

  // The Staging / Local banner stays pinned over everything at the top of the screen.
  function stickyBannerBottom() {
    var bottom = 0;
    document.querySelectorAll('.local-env-banner').forEach(function (banner) {
      if (banner.hidden) {
        return;
      }
      var rect = banner.getBoundingClientRect();
      if (rect.height > 0 && rect.top <= 1 && rect.bottom > bottom) {
        bottom = rect.bottom;
      }
    });
    return bottom;
  }

  function fitPopover(el) {
    if (!el || el.hidden) {
      return;
    }
    var style = window.getComputedStyle(el);
    if (style.display === 'none' || style.position !== 'absolute') {
      // Inside the phone drawer the panels sit in the page flow and the drawer scrolls.
      el.style.removeProperty('--nav-pop-shift');
      el.style.removeProperty('--nav-pop-max');
      return;
    }
    el.style.setProperty('--nav-pop-shift', '0px');
    var rect = el.getBoundingClientRect();
    var viewWidth = document.documentElement.clientWidth || window.innerWidth;
    var viewHeight = window.innerHeight;
    var shift = 0;
    if (rect.left < EDGE || rect.width > viewWidth - EDGE * 2) {
      shift = EDGE - rect.left;
    } else if (rect.right > viewWidth - EDGE) {
      shift = viewWidth - EDGE - rect.right;
    }
    el.style.setProperty('--nav-pop-shift', Math.round(shift) + 'px');

    var anchor = popoverAnchor(el);
    var anchorRect = anchor ? anchor.getBoundingClientRect() : null;
    var opensUp = anchorRect && rect.bottom <= anchorRect.top + 1;
    var room = opensUp
      ? anchorRect.top - EDGE * 2 - stickyBannerBottom()
      : viewHeight - Math.max(rect.top, 0) - EDGE * 2;
    el.style.setProperty('--nav-pop-max', Math.max(160, Math.floor(room)) + 'px');
  }

  function fitOpenPopovers() {
    document.querySelectorAll('details[open] > [data-nav-popover], [data-nav-find-results]:not([hidden])').forEach(fitPopover);
  }

  function fold(value) {
    var text = String(value || '').toLowerCase();
    if (typeof text.normalize === 'function') {
      text = text.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }
    return text.replace(/\s+/g, ' ').trim();
  }

  function childText(root, selector) {
    var node = root.querySelector(selector);
    return node ? node.textContent.trim() : '';
  }

  function buildIndex(nav) {
    var groups = Array.prototype.slice.call(nav.querySelectorAll('.bakery-nav__group'));
    // The Today group repeats the bar's pills; list a page under its real group first.
    groups.sort(function (a, b) {
      var aFocus = a.classList.contains('bakery-nav__group--mode_focus') ? 1 : 0;
      var bFocus = b.classList.contains('bakery-nav__group--mode_focus') ? 1 : 0;
      return aFocus - bFocus;
    });
    var seen = {};
    var index = [];
    groups.forEach(function (group) {
      var summary = group.querySelector(':scope > summary');
      var groupLabel = summary ? summary.textContent.trim() : '';
      group.querySelectorAll('a.bakery-nav__item').forEach(function (link) {
        var href = link.getAttribute('href') || '';
        if (href === '' || seen[href]) {
          return;
        }
        seen[href] = true;
        var label = childText(link, '.bakery-nav__item-label') || link.textContent.trim();
        var description = childText(link, '.bakery-nav__item-description');
        index.push({
          href: href,
          label: label,
          group: groupLabel,
          usage: link.getAttribute('data-usage') || '',
          active: link.classList.contains('bakery-nav__item--active'),
          order: index.length,
          foldedLabel: fold(label),
          foldedRest: fold(description + ' ' + groupLabel)
        });
      });
    });
    return index;
  }

  function rank(entry, query, words) {
    var label = entry.foldedLabel;
    if (label.indexOf(query) === 0) {
      return 0;
    }
    if ((' ' + label).indexOf(' ' + query) !== -1) {
      return 1;
    }
    if (label.indexOf(query) !== -1) {
      return 2;
    }
    var all = label + ' ' + entry.foldedRest;
    var inLabel = true;
    for (var i = 0; i < words.length; i += 1) {
      if (all.indexOf(words[i]) === -1) {
        return -1;
      }
      if (label.indexOf(words[i]) === -1) {
        inLabel = false;
      }
    }
    return inLabel ? 3 : 4;
  }

  function setupFind(nav) {
    var box = nav.querySelector('[data-nav-find]');
    if (!box) {
      return;
    }
    var input = box.querySelector('[data-nav-find-input]');
    var results = box.querySelector('[data-nav-find-results]');
    if (!input || !results) {
      return;
    }
    var index = null;

    function links() {
      return Array.prototype.slice.call(results.querySelectorAll('a'));
    }

    function hide() {
      results.hidden = true;
      input.setAttribute('aria-expanded', 'false');
    }

    function render() {
      var query = fold(input.value);
      nav.classList.toggle('bakery-nav--finding', query !== '');
      results.textContent = '';
      if (query === '') {
        hide();
        return;
      }
      if (index === null) {
        index = buildIndex(nav);
      }
      var words = query.split(' ');
      var matches = [];
      index.forEach(function (entry) {
        var score = rank(entry, query, words);
        if (score >= 0) {
          matches.push({ entry: entry, score: score });
        }
      });
      matches.sort(function (a, b) {
        return a.score - b.score || a.entry.order - b.entry.order;
      });
      if (matches.length === 0) {
        var empty = document.createElement('p');
        empty.className = 'bakery-nav__find-empty';
        empty.textContent = results.getAttribute('data-empty') || '';
        results.appendChild(empty);
      }
      matches.slice(0, 30).forEach(function (match) {
        var entry = match.entry;
        var link = document.createElement('a');
        link.className = 'bakery-nav__find-result' + (entry.usage ? ' bakery-nav__find-result--' + entry.usage : '');
        link.href = entry.href;
        if (entry.active) {
          link.setAttribute('aria-current', 'page');
        }
        var label = document.createElement('span');
        label.className = 'bakery-nav__find-label';
        label.textContent = entry.label;
        var where = document.createElement('span');
        where.className = 'bakery-nav__find-where';
        where.textContent = entry.group;
        link.appendChild(label);
        link.appendChild(where);
        results.appendChild(link);
      });
      results.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      results.scrollTop = 0;
      fitPopover(results);
    }

    input.addEventListener('input', render);
    input.addEventListener('focus', function () {
      if (input.value.trim() !== '') {
        render();
      }
    });

    input.addEventListener('keydown', function (event) {
      var found = links();
      if (event.key === 'Enter') {
        if (found.length) {
          event.preventDefault();
          window.location.href = found[0].href;
        }
      } else if (event.key === 'ArrowDown') {
        if (found.length) {
          event.preventDefault();
          found[0].focus();
        }
      } else if (event.key === 'Escape') {
        if (input.value !== '') {
          event.preventDefault();
          event.stopPropagation();
          input.value = '';
          render();
        } else {
          input.blur();
        }
      }
    });

    results.addEventListener('keydown', function (event) {
      var found = links();
      var at = found.indexOf(document.activeElement);
      if (event.key === 'ArrowDown' && at > -1 && at < found.length - 1) {
        event.preventDefault();
        found[at + 1].focus();
      } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (at > 0) {
          found[at - 1].focus();
        } else {
          input.focus();
        }
      } else if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        input.focus();
      }
    });

    document.addEventListener('click', function (event) {
      if (!box.contains(event.target) && window.getComputedStyle(results).position === 'absolute') {
        hide();
      }
    });

    // A closed drawer starts fresh next time.
    var toggle = nav.querySelector('.bakery-nav__menu-toggle');
    if (toggle) {
      toggle.addEventListener('click', function () {
        if (!nav.classList.contains('bakery-nav--menu-open') && input.value !== '') {
          input.value = '';
          render();
        }
      });
    }

    document.addEventListener('keydown', function (event) {
      if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) {
        return;
      }
      var target = event.target;
      if (target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName))) {
        return;
      }
      if (input.offsetParent === null) {
        return;
      }
      event.preventDefault();
      input.focus();
      input.select();
    });
  }

  function trackNavBottom() {
    var nav = document.querySelector('.bakery-nav--ops');
    if (!nav) {
      return;
    }
    var last = '';
    function update() {
      var rect = nav.getBoundingClientRect();
      var top = Math.max(0, Math.round(rect.top));
      var bottom = Math.max(0, Math.round(rect.bottom));
      if (top + ':' + bottom !== last) {
        last = top + ':' + bottom;
        document.documentElement.style.setProperty('--sf-nav-top', top + 'px');
        document.documentElement.style.setProperty('--sf-nav-bottom', bottom + 'px');
      }
    }
    update();
    window.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update);
    window.addEventListener('load', update);
  }

  function init() {
    document.addEventListener('toggle', function (event) {
      var details = event.target;
      if (!details || details.tagName !== 'DETAILS' || !details.open) {
        return;
      }
      var popover = details.querySelector(':scope > [data-nav-popover]');
      if (popover) {
        fitPopover(popover);
      }
    }, true);
    window.addEventListener('resize', fitOpenPopovers);
    window.addEventListener('scroll', fitOpenPopovers, { passive: true });

    document.querySelectorAll('.bakery-nav--ops').forEach(setupFind);
    trackNavBottom();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
}());
