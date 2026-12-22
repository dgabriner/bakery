(function () {
  var cfg = window.__BAKERY_DELIVERY__ || {};
  var i18n = window.__BAKERY_I18N__ || {};
  var toast = document.getElementById('toast');
  var toastTimer;
  var confirmPanel = document.getElementById('confirm-panel');
  var confirmTitle = document.getElementById('confirm-title');
  var confirmLines = document.getElementById('confirm-lines');
  var confirmUnchanged = document.getElementById('confirm-unchanged');
  var confirmDismiss = document.getElementById('confirm-dismiss');
  var SAVE_IDLE_MS = 800;

  function showToast(msg, isError) {
    if (!toast) return;
    toast.textContent = msg;
    toast.className = 'toast' + (isError ? ' error' : '');
    if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
      window.BakeryUI.enhanceToast(toast);
    }
    toast.style.display = 'block';
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toast.style.display = 'none'; }, 2800);
  }

  function hideConfirmation() {
    if (confirmPanel) confirmPanel.hidden = true;
  }

  function showConfirmation(conf) {
    if (!confirmPanel) {
      showToast(i18n.saved || 'Saved');
      return;
    }
    var title = (conf && conf.title) ? String(conf.title) : '';
    var lines = (conf && conf.lines) ? conf.lines.filter(function (line) { return line; }) : [];
    var unchanged = (conf && conf.unchanged) ? String(conf.unchanged) : '';
    if (!title && !lines.length && !unchanged) {
      showToast(i18n.saved || 'Saved');
      return;
    }
    if (confirmTitle) {
      confirmTitle.textContent = title;
      confirmTitle.hidden = !title;
    }
    if (confirmLines) {
      confirmLines.innerHTML = '';
      lines.forEach(function (line) {
        var li = document.createElement('li');
        li.textContent = line;
        confirmLines.appendChild(li);
      });
      confirmLines.hidden = !lines.length;
    }
    if (confirmUnchanged) {
      confirmUnchanged.textContent = unchanged;
      confirmUnchanged.hidden = !unchanged;
    }
    confirmPanel.hidden = false;
  }

  if (confirmDismiss) {
    confirmDismiss.addEventListener('click', hideConfirmation);
  }
  if (confirmPanel) {
    confirmPanel.addEventListener('click', function (e) {
      if (e.target === confirmPanel) hideConfirmation();
    });
  }

  function csrfToken() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  function postAction(action, extra) {
    var body = new URLSearchParams({ action: action, csrf_token: csrfToken(), date: cfg.date || '' });
    if (extra) {
      Object.keys(extra).forEach(function (k) { body.append(k, extra[k]); });
    }
    return fetch('customer_portal_api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
      body: body.toString()
    }).then(function (r) { return r.json(); });
  }

  function parseQty(inputEl) {
    var n = parseInt(inputEl.value, 10);
    return isNaN(n) ? 0 : Math.max(0, n);
  }

  if (cfg.editable) {
    document.querySelectorAll('.order-row[data-editable="1"]').forEach(function (row) {
      var productId = row.getAttribute('data-product-id');
      var inputEl = row.querySelector('.qty-input');
      if (!inputEl) return;

      var lastSaved = parseQty(inputEl);
      var timer = null;
      var saving = false;
      var pending = null;

      function commitQty(qty) {
        qty = Math.max(0, qty);
        inputEl.value = qty;
        if (qty === lastSaved) return;
        if (saving) {
          pending = qty;
          return;
        }
        saving = true;
        row.classList.add('qty-saving');
        showToast(i18n.saving || i18n.saved);
        postAction('save_daily_item', { product_id: productId, quantity: qty })
          .then(function (res) {
            if (res.success) {
              lastSaved = qty;
              if (res.confirmation) showConfirmation(res.confirmation);
              else showToast(i18n.saved);
            } else {
              inputEl.value = lastSaved;
              showToast(res.error || i18n.save_failed, true);
            }
          })
          .catch(function () {
            inputEl.value = lastSaved;
            showToast(i18n.network_error, true);
          })
          .finally(function () {
            saving = false;
            row.classList.remove('qty-saving');
            if (pending !== null && pending !== lastSaved) {
              var next = pending;
              pending = null;
              commitQty(next);
            } else {
              pending = null;
            }
          });
      }

      function scheduleSave() {
        clearTimeout(timer);
        timer = setTimeout(function () { commitQty(parseQty(inputEl)); }, SAVE_IDLE_MS);
      }

      row.querySelectorAll('.qty-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var delta = parseInt(btn.getAttribute('data-delta'), 10);
          inputEl.value = Math.max(0, parseQty(inputEl) + delta);
          scheduleSave();
        });
      });

      inputEl.addEventListener('input', scheduleSave);
      inputEl.addEventListener('blur', function () {
        clearTimeout(timer);
        if (inputEl.value.trim() === '') {
          inputEl.value = lastSaved;
          return;
        }
        commitQty(parseQty(inputEl));
      });
      inputEl.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          inputEl.blur();
        }
      });

      window.addEventListener('pagehide', function () {
        clearTimeout(timer);
        var qty = parseQty(inputEl);
        if (qty !== lastSaved) commitQty(qty);
      });
    });

    var addSel = document.getElementById('add-daily-product');
    if (addSel) {
      addSel.addEventListener('change', function () {
        var productId = addSel.value;
        if (!productId) return;
        addSel.disabled = true;
        postAction('save_daily_item', { product_id: productId, quantity: 1 })
          .then(function (res) {
            if (res.success) location.reload();
            else { showToast(res.error || i18n.save_failed, true); addSel.value = ''; addSel.disabled = false; }
          })
          .catch(function () { showToast(i18n.network_error, true); addSel.value = ''; addSel.disabled = false; });
      });
    }

    var btnSkip = document.getElementById('btn-skip');
    if (btnSkip) {
      btnSkip.addEventListener('click', function () {
        if (!confirm(i18n.skip_confirm || 'Skip this delivery? Your regular order will not change.')) return;
        btnSkip.disabled = true;
        postAction('skip_delivery')
          .then(function (res) {
            if (res.success) {
              if (res.confirmation) showConfirmation(res.confirmation);
              setTimeout(function () { location.reload(); }, 800);
            } else {
              showToast(res.error || i18n.save_failed, true);
              btnSkip.disabled = false;
            }
          })
          .catch(function () { showToast(i18n.network_error, true); btnSkip.disabled = false; });
      });
    }
  }

  var btnUnskip = document.getElementById('btn-unskip');
  if (btnUnskip) {
    btnUnskip.addEventListener('click', function () {
      btnUnskip.disabled = true;
      postAction('unskip_delivery')
        .then(function (res) {
          if (res.success) location.reload();
          else { showToast(res.error || i18n.save_failed, true); btnUnskip.disabled = false; }
        })
        .catch(function () { showToast(i18n.network_error, true); btnUnskip.disabled = false; });
    });
  }

  var reqForm = document.getElementById('request-change-form');
  if (reqForm) {
    reqForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = reqForm.querySelector('[name="message"]').value;
      var btn = reqForm.querySelector('button[type="submit"]');
      btn.disabled = true;
      postAction('request_change', { message: msg })
        .then(function (res) {
          if (res.success) {
            if (res.confirmation) showConfirmation(res.confirmation);
            reqForm.reset();
          } else {
            showToast(res.error || i18n.save_failed, true);
          }
          btn.disabled = false;
        })
        .catch(function () { showToast(i18n.network_error, true); btn.disabled = false; });
    });
  }

  var reorderBtn = document.getElementById('applyReorderBtn');
  if (reorderBtn) {
    reorderBtn.addEventListener('click', function () {
      reorderBtn.disabled = true;
      postAction('apply_reorder', {
        source_order_id: reorderBtn.getAttribute('data-source'),
        target_date: reorderBtn.getAttribute('data-date')
      }).then(function (res) {
        if (res.success) {
          showToast(i18n.reorder_applied);
          window.location.href = 'customer_portal_delivery.php?date=' + encodeURIComponent(cfg.date || '');
        } else {
          showToast(res.error || i18n.reorder_failed, true);
          reorderBtn.disabled = false;
        }
      }).catch(function () {
        showToast(i18n.network_error, true);
        reorderBtn.disabled = false;
      });
    });
  }

  var issueForm = document.getElementById('issueForm');
  if (issueForm) {
    var categoryEl = document.getElementById('issueCategory');
    var productFields = document.getElementById('issueProductFields');
    var productEl = document.getElementById('issueProduct');
    var qtyFacts = document.getElementById('issueQtyFacts');
    var needsProduct = { missing_quantity: 1, wrong_product: 1, damaged: 1, quality: 1 };

    function syncIssueProductFields() {
      var cat = categoryEl.value;
      var show = !!needsProduct[cat];
      productFields.style.display = show ? 'block' : 'none';
      productEl.required = show;
    }

    function syncQtyFacts() {
      var opt = productEl.options[productEl.selectedIndex];
      if (!opt || !opt.value) {
        qtyFacts.style.display = 'none';
        return;
      }
      var ordered = opt.getAttribute('data-ordered');
      var delivered = opt.getAttribute('data-delivered');
      var template = i18n.issue_qty_facts || 'Ordered: :ordered · Driver recorded: :delivered';
      qtyFacts.textContent = template
        .split(':ordered').join(ordered)
        .split(':delivered').join(delivered !== '' ? delivered : '-');
      qtyFacts.style.display = 'block';
    }

    categoryEl.addEventListener('change', syncIssueProductFields);
    productEl.addEventListener('change', syncQtyFacts);
    syncIssueProductFields();

    issueForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = document.getElementById('issueSubmitBtn');
      btn.disabled = true;
      var payload = {
        daily_order_id: cfg.dailyOrderId || 0,
        category: categoryEl.value,
        description: document.getElementById('issueDescription').value
      };
      if (productFields.style.display !== 'none' && productEl.value) {
        payload.product_id = productEl.value;
        var rq = document.getElementById('issueReportedQty').value;
        if (rq !== '') payload.customer_reported_quantity = rq;
      }
      if (document.getElementById('issueCreditRequested').checked) {
        payload.credit_requested = '1';
      }
      postAction('submit_issue', payload).then(function (res) {
        if (res.success) {
          showToast(i18n.issue_submitted);
          window.location.reload();
        } else {
          showToast(res.error || i18n.issue_failed, true);
          btn.disabled = false;
        }
      }).catch(function () {
        showToast(i18n.network_error, true);
        btn.disabled = false;
      });
    });
  }
})();
