(function () {
  'use strict';

  var panel = document.getElementById('bakerStockPanel');
  if (!panel) {
    return;
  }

  var strings = window.__BAKER_STOCK__ || {};
  var csrf = panel.getAttribute('data-csrf') || '';
  var dateVal = panel.getAttribute('data-date') || '';
  var statusEl = document.getElementById('bakerStockStatus');
  var timers = {};
  var pending = {};
  var receiveId = 0;
  var receiveBox = document.getElementById('bakerStockReceive');

  function toast(message, isError) {
    if (window.BakeryUI && typeof window.BakeryUI.toast === 'function') {
      window.BakeryUI.toast(message, { error: !!isError });
    }
    if (statusEl) {
      statusEl.textContent = message || '';
    }
  }

  function post(fields) {
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (key) {
      body.set(key, fields[key]);
    });
    body.set('csrf_token', csrf);
    body.set('date', dateVal);
    body.set('stage', 'inventory');
    return fetch('baker_day.php', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        'X-CSRF-TOKEN': csrf
      },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (res) {
      return res.json().then(function (data) {
        if (!res.ok || !data || !data.ok) {
          throw new Error((data && data.error) || strings.error || 'Save failed');
        }
        return data;
      });
    });
  }

  function itemById(id) {
    return panel.querySelector('.bs-item[data-id="' + id + '"]');
  }

  function setQty(item, value) {
    var input = item.querySelector('.bs-qty');
    if (!input) {
      return;
    }
    input.value = value;
  }

  function qtyText(item) {
    var input = item.querySelector('.bs-qty');
    return input ? String(input.value).trim() : '';
  }

  function sameQty(a, b) {
    if (a == null || b == null) {
      return false;
    }
    var x = parseFloat(String(a).replace(',', '.'));
    var y = parseFloat(String(b).replace(',', '.'));
    return !isNaN(x) && !isNaN(y) ? x === y : String(a) === String(b);
  }

  function saveCount(item) {
    var id = item.getAttribute('data-id');
    var raw = qtyText(item);
    if (!id || raw === '') {
      return;
    }
    if (sameQty(raw, item.getAttribute('data-saved'))) {
      return;
    }
    if (pending[id]) {
      return;
    }
    pending[id] = true;
    var sent = raw;
    item.classList.add('is-saving');
    toast(strings.saving || 'Saving…', false);
    post({
      action: 'ingredient_stock_count',
      ingredient_id: id,
      quantity: raw
    }).then(function (data) {
      var shown = data.quantity_on_hand == null ? '' : String(data.quantity_on_hand);
      item.setAttribute('data-saved', shown);
      if (data.counted_label) {
        var counted = item.querySelector('.bs-counted');
        if (counted) {
          counted.textContent = data.counted_label;
        }
      }
      toast(data.message || strings.saved || 'Saved', false);
    }).catch(function (err) {
      toast(err.message || strings.error || 'Save failed', true);
    }).finally(function () {
      pending[id] = false;
      item.classList.remove('is-saving');
      // Save again only if the baker typed something new while this save
      // was in flight. A failed save is not retried on its own.
      var now = qtyText(item);
      if (now !== '' && !sameQty(now, sent)) {
        saveCount(item);
      }
    });
  }

  function scheduleSave(item) {
    var id = item.getAttribute('data-id');
    if (!id) {
      return;
    }
    if (timers[id]) {
      window.clearTimeout(timers[id]);
    }
    timers[id] = window.setTimeout(function () {
      saveCount(item);
    }, 800);
  }

  panel.querySelectorAll('.bs-item').forEach(function (item) {
    var input = item.querySelector('.bs-qty');
    item.querySelectorAll('.bs-step').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var dir = parseFloat(btn.getAttribute('data-dir')) || 0;
        var step = parseFloat(item.getAttribute('data-step')) || 1;
        var current = input.value === '' ? 0 : parseFloat(input.value);
        if (isNaN(current)) {
          current = 0;
        }
        var next = Math.max(0, Math.round((current + dir * step) * 1000) / 1000);
        input.value = String(next);
        scheduleSave(item);
      });
    });
    if (input) {
      input.addEventListener('change', function () {
        saveCount(item);
      });
      input.addEventListener('blur', function () {
        saveCount(item);
      });
    }
  });

  function openReceive(id) {
    receiveId = id;
    var item = itemById(id);
    var name = item ? (item.querySelector('h4') || {}).textContent || '' : '';
    var nameEl = document.getElementById('bakerStockReceiveName');
    var packsEl = document.getElementById('bakerStockReceivePacks');
    var priceEl = document.getElementById('bakerStockReceivePrice');
    if (nameEl) {
      nameEl.textContent = name;
    }
    if (packsEl) {
      packsEl.value = '1';
    }
    if (priceEl) {
      priceEl.value = '';
    }
    if (receiveBox) {
      receiveBox.hidden = false;
    }
  }

  function closeReceive() {
    receiveId = 0;
    if (receiveBox) {
      receiveBox.hidden = true;
    }
  }

  panel.querySelectorAll('[data-receive]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      openReceive(btn.getAttribute('data-receive'));
    });
  });

  var cancelBtn = document.getElementById('bakerStockReceiveCancel');
  if (cancelBtn) {
    cancelBtn.addEventListener('click', closeReceive);
  }
  if (receiveBox) {
    receiveBox.addEventListener('sf:overlay-close', closeReceive);
  }

  var saveReceive = document.getElementById('bakerStockReceiveSave');
  if (saveReceive) {
    saveReceive.addEventListener('click', function () {
      if (!receiveId) {
        return;
      }
      var packsEl = document.getElementById('bakerStockReceivePacks');
      var priceEl = document.getElementById('bakerStockReceivePrice');
      var packs = packsEl ? String(packsEl.value).trim() : '';
      var price = priceEl ? String(priceEl.value).trim() : '';
      saveReceive.disabled = true;
      post({
        action: 'ingredient_stock_receive',
        ingredient_id: String(receiveId),
        packs: packs,
        price_per_pack: price
      }).then(function (data) {
        var item = itemById(receiveId);
        if (item) {
          var shown = data.quantity_on_hand == null ? '' : String(data.quantity_on_hand);
          setQty(item, shown);
          item.setAttribute('data-saved', shown);
        }
        closeReceive();
        toast(data.message || strings.received || 'Received', false);
      }).catch(function (err) {
        toast(err.message || strings.error || 'Save failed', true);
      }).finally(function () {
        saveReceive.disabled = false;
      });
    });
  }

  panel.querySelectorAll('[data-out]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.getAttribute('data-out');
      var item = itemById(id);
      btn.disabled = true;
      post({
        action: 'ingredient_stock_out',
        ingredient_id: id
      }).then(function (data) {
        if (item) {
          setQty(item, '0');
          item.setAttribute('data-saved', '0');
          item.classList.add('is-out');
        }
        toast(data.message || strings.out || 'Marked out', false);
      }).catch(function (err) {
        toast(err.message || strings.error || 'Save failed', true);
      }).finally(function () {
        btn.disabled = false;
      });
    });
  });
})();
