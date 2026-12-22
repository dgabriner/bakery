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
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
