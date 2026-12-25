<?php
/**
 * Customer portal catalog (#231). Big photos, one search box, one row of
 * chips (All, My regular order, then each product line). Tapping a product
 * opens a sheet to add it to an upcoming delivery or to the regular order.
 * Only products the portal offers are listed (no store credit, no shelf
 * items) and product descriptions are not shown: some hold kitchen notes.
 */
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/portal_command_center.php';

$customer = bakery_portal_require_customer($db);
$customerId = (int)$customer['id'];
$tierLabel = bakery_pricing_tier_label($customer['pricing_tier'] ?? 'retail');

$catalogProducts = bakery_portal_catalog_products($db, $customer);
$upcomingDeliveries = array_slice(bakery_portal_upcoming_deliveries($db, $customerId, $customer), 0, 8);
$standingDays = bakery_portal_standing_order_days($db, $customerId);

$productLines = [];
foreach ($catalogProducts as $product) {
    $line = (string)($product['product_line_name'] ?: '');
    if ($line !== '' && !isset($productLines[$line])) {
        $productLines[$line] = (int)$product['product_line_sort'];
    }
}
asort($productLines);
$hasRegulars = false;
foreach ($catalogProducts as $product) {
    if (($product['discovery'] ?? '') === 'current') {
        $hasRegulars = true;
        break;
    }
}

$page_title = bakery_t('page.customer_catalog');
$currentLocale = bakery_locale();
$portalActivePage = 'catalog';
$portalCustomerName = $customer['name'];

$catalogI18n = [
    'price_contact' => bakery_t('portal.price_contact'),
    'unit_piece' => bakery_t('portal.unit_piece'),
    'unit_each' => bakery_t('portal.unit_each'),
    'add_to_delivery' => bakery_t('portal.add_to_delivery'),
    'add_to_standing' => bakery_t('portal.add_to_standing'),
    'add_to_delivery_heading' => bakery_t('portal.add_to_delivery_heading'),
    'add_to_standing_heading' => bakery_t('portal.add_to_standing_heading'),
    'no_deliveries' => bakery_t('portal.no_deliveries'),
    'no_standing_days' => bakery_t('portal.no_standing_days'),
    'add_failed' => bakery_t('portal.add_failed'),
    'network_error' => bakery_t('portal.network_error'),
    'no_photo' => bakery_t('portal.no_photo'),
    'quantity' => bakery_t('portal.quantity'),
    'regular_badge' => bakery_t('portal.cat_regular_badge'),
    'on_regular' => bakery_t('portal.cat_on_regular'),
    'history_line' => bakery_t('portal.cat_history_line'),
    'history_none' => bakery_t('portal.cat_history_none'),
    'history_link' => bakery_t('portal.catalog_complete_history'),
    'saved_delivery' => bakery_t('portal.catalog_saved_delivery'),
    'add_preview' => bakery_portal_text('portal.catalog_add_preview', [], ':from → :to', ':from → :to'),
    'saved_standing' => bakery_t('portal.catalog_saved_standing'),
    'less' => bakery_t('portal.decrease'),
    'more' => bakery_t('portal.increase'),
    'close' => bakery_t('portal.detail_close'),
];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($currentLocale, ENT_QUOTES, 'UTF-8'); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="csrf-token" content="<?php echo htmlspecialchars(bakery_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
  <title><?php echo htmlspecialchars($page_title); ?></title>
  <?php require __DIR__ . '/includes/portal_styles.php'; ?>
  <style>
    .cat-head { margin: 4px 0 12px; }
    .cat-head h1 { font-family: Georgia, serif; font-size: 1.6rem; margin: 0 0 10px; }
    .cat-search { background: #fff; border: 1px solid var(--border); border-radius: 12px; font-size: 1rem; min-height: 48px; padding: 12px 14px; width: 100%; }
    .cat-chips { display: flex; gap: 8px; margin: 10px -16px 6px; overflow-x: auto; padding: 0 16px 4px; scrollbar-width: none; }
    .cat-chips::-webkit-scrollbar { display: none; }
    .cat-chip { background: #fff; border: 1px solid var(--border); border-radius: 999px; color: var(--ink); cursor: pointer; flex: 0 0 auto; font: inherit; font-size: .9rem; min-height: 44px; padding: 8px 16px; white-space: nowrap; }
    .cat-chip.is-on { background: var(--ink); border-color: var(--ink); color: #fff; }
    .cat-note { color: var(--muted); font-size: .8rem; margin: 2px 0 14px; }
    .cat-waiting { background: #f0fdf6; border-left: 4px solid var(--green); border-radius: 10px; font-size: .9rem; margin: 0 0 14px; padding: 12px 14px; }
    .cat-line { font-family: Georgia, serif; font-size: 1.2rem; margin: 18px 0 10px; }
    .cat-grid { display: grid; gap: 12px; grid-template-columns: repeat(2, minmax(0, 1fr)); }
    @media (min-width: 640px) { .cat-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
    @media (min-width: 900px) { .cat-grid { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
    .cat-card { background: #fff; border: 1px solid var(--border); border-radius: 14px; color: inherit; cursor: pointer; display: flex; flex-direction: column; font: inherit; overflow: hidden; padding: 0; position: relative; text-align: left; width: 100%; }
    .cat-card:focus-visible { outline: 2px solid var(--terracotta); outline-offset: 2px; }
    .cat-photo { aspect-ratio: 1 / 1; background: #f5ece5; display: block; height: auto; object-fit: cover; width: 100%; }
    .cat-nophoto { align-items: center; aspect-ratio: 1 / 1; background: #f5ece5; color: var(--muted); display: flex; font-size: .8rem; justify-content: center; }
    .cat-badge { background: var(--green); border-radius: 999px; color: #fff; font-size: .7rem; font-weight: 700; left: 8px; padding: 4px 8px; position: absolute; top: 8px; }
    .cat-body { padding: 10px 10px 12px; }
    .cat-name { display: block; font-size: .98rem; font-weight: 700; line-height: 1.2; margin-bottom: 4px; }
    .cat-price { color: var(--terracotta); font-size: .88rem; font-weight: 600; }
    .cat-empty { color: var(--muted); padding: 30px 0; text-align: center; }
    .sheet-backdrop { align-items: flex-end; background: rgba(55, 36, 27, .5); display: none; top: 0; right: 0; bottom: 0; left: 0; inset: 0; justify-content: center; position: fixed; z-index: 60; }
    .sheet-backdrop.is-open { display: flex; }
    .sheet { background: #fff; border-radius: 18px 18px 0 0; max-height: 94vh; overflow: auto; padding-bottom: calc(18px + var(--safe-b)); width: 100%; }
    .sheet-photo { aspect-ratio: 4 / 3; background: #f5ece5; display: block; object-fit: cover; width: 100%; }
    .sheet-inner { padding: 16px 18px 0; }
    .sheet-close { background: rgba(255,255,255,.92); border: 0; border-radius: 999px; cursor: pointer; font: inherit; font-weight: 600; min-height: 44px; padding: 0 16px; position: absolute; right: 12px; top: 12px; }
    .sheet-top { position: relative; }
    .sheet-name { font-family: Georgia, serif; font-size: 1.45rem; margin: 0 0 4px; }
    .sheet-price { color: var(--terracotta); font-size: 1.1rem; font-weight: 600; margin: 0 0 8px; }
    .sheet-facts { color: var(--muted); font-size: .88rem; line-height: 1.45; margin: 0 0 14px; }
    .sheet-facts a { color: var(--terracotta); font-weight: 600; }
    .sheet-block { border-top: 1px solid var(--border); padding: 14px 0 6px; }
    .sheet-block h3 { font-size: 1rem; margin: 0 0 10px; }
    .pick-row { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px; }
    .pick { background: #fff; border: 1px solid var(--border); border-radius: 10px; cursor: pointer; font: inherit; font-size: .9rem; min-height: 44px; padding: 8px 12px; }
    .pick.is-on { background: var(--ink); border-color: var(--ink); color: #fff; }
    .add-row { align-items: center; display: grid; gap: 10px; grid-template-columns: auto 1fr; }
    .stepper { align-items: center; display: flex; gap: 6px; }
    .stepper .qty-input { width: 72px; }
    .sheet-hint { color: var(--muted); font-size: .88rem; margin: 0 0 10px; }
    .btn-regular { background: var(--ink); }
    @media (min-width: 640px) {
      .sheet-backdrop { align-items: center; padding: 24px; }
      .sheet { border-radius: 18px; max-width: 520px; }
    }
  </style>
</head>
<body>
  <?php require __DIR__ . '/includes/portal_header.php'; ?>

  <main class="container container--wide" data-portal-catalog="1">
    <div class="cat-head">
      <h1><?php bakery_te('portal.product_catalog'); ?></h1>
      <input type="search" class="cat-search" id="catSearch" placeholder="<?php echo htmlspecialchars(bakery_t('portal.search_products')); ?>" autocomplete="off" enterkeyhint="search" aria-label="<?php echo htmlspecialchars(bakery_t('portal.search_products')); ?>">
      <div class="cat-chips" id="catChips" role="toolbar">
        <button type="button" class="cat-chip is-on" data-chip=""><?php bakery_te('portal.section_all'); ?></button>
        <?php if ($hasRegulars): ?>
          <button type="button" class="cat-chip" data-chip="regular"><?php bakery_te('portal.cat_my_regular'); ?></button>
        <?php endif; ?>
        <?php foreach (array_keys($productLines) as $lineName): ?>
          <button type="button" class="cat-chip" data-chip="line:<?php echo htmlspecialchars($lineName, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($lineName); ?></button>
        <?php endforeach; ?>
      </div>
      <p class="cat-note"><?php echo htmlspecialchars(bakery_t('portal.pricing_tier_note', ['tier' => $tierLabel])); ?></p>
    </div>
    <?php if ($upcomingDeliveries === [] && $standingDays === []): ?>
      <p class="cat-waiting" data-cat-waiting="1"><?php bakery_te('portal.cat_waiting_note'); ?></p>
    <?php endif; ?>
    <div id="catSections"></div>
    <p class="cat-empty" id="catEmpty" hidden><?php bakery_te('portal.no_results'); ?></p>
  </main>

  <div class="sheet-backdrop" id="sheetBackdrop" aria-hidden="true">
    <div class="sheet" role="dialog" aria-modal="true" aria-labelledby="sheetName" id="sheet"></div>
  </div>
  <div class="toast" id="toast" role="status"></div>

  <script>
    window.__CATALOG__ = <?php echo json_encode([
        'products' => $catalogProducts,
        'deliveries' => $upcomingDeliveries,
        'standingDays' => $standingDays,
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    window.__BAKERY_I18N__ = <?php echo json_encode($catalogI18n, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
  </script>
  <?php require_once __DIR__ . '/includes/ui.php'; echo bakery_ui_script_tag(); ?>
  <script>
  (function () {
    var data = window.__CATALOG__ || {};
    var t = window.__BAKERY_I18N__ || {};
    var products = data.products || [];
    var deliveries = data.deliveries || [];
    var standingDays = data.standingDays || [];
    var sections = document.getElementById('catSections');
    var empty = document.getElementById('catEmpty');
    var search = document.getElementById('catSearch');
    var backdrop = document.getElementById('sheetBackdrop');
    var sheet = document.getElementById('sheet');
    var toast = document.getElementById('toast');
    var chip = '';
    var current = null;
    var lastFocus = null;
    var toastTimer;

    function esc(s) {
      return window.BakeryUI.escapeHtml(s);
    }
    function fill(text, params) {
      Object.keys(params).forEach(function (k) { text = text.split(':' + k).join(params[k]); });
      return text;
    }
    function price(p) {
      if (!p.price_reliable) return t.price_contact;
      return '$' + Number(p.unit_price).toFixed(2) + ' / ' + (p.ordering_unit === 'piece' ? t.unit_piece : t.unit_each);
    }
    function niceDate(value) {
      var d = new Date(String(value) + 'T12:00:00');
      if (isNaN(d.getTime())) return String(value || '');
      return new Intl.DateTimeFormat(document.documentElement.lang || 'en', { month: 'short', day: 'numeric' }).format(d);
    }
    function showToast(msg, isError) {
      toast.textContent = msg;
      toast.className = 'toast' + (isError ? ' error' : '');
      if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
        window.BakeryUI.enhanceToast(toast);
      }
      toast.style.display = 'block';
      clearTimeout(toastTimer);
      toastTimer = setTimeout(function () { toast.style.display = 'none'; }, 3400);
    }
    function matches(p) {
      var q = (search.value || '').trim().toLowerCase();
      if (q && (p.name + ' ' + (p.product_line_name || '')).toLowerCase().indexOf(q) === -1) return false;
      if (chip === 'regular') return p.discovery === 'current';
      if (chip.indexOf('line:') === 0) return (p.product_line_name || '') === chip.slice(5);
      return true;
    }
    function card(p) {
      var photo = p.image_url
        ? '<img class="cat-photo" src="' + esc(p.image_url) + '" alt="" loading="lazy" decoding="async" width="400" height="400">'
        : '<span class="cat-nophoto">' + esc(t.no_photo) + '</span>';
      var badge = p.discovery === 'current' ? '<span class="cat-badge">' + esc(t.regular_badge) + '</span>' : '';
      return '<button type="button" class="cat-card" data-id="' + p.id + '">' + photo + badge +
        '<span class="cat-body"><span class="cat-name">' + esc(p.name) + '</span><span class="cat-price">' + esc(price(p)) + '</span></span></button>';
    }
    function render() {
      var list = products.filter(matches);
      empty.hidden = list.length > 0;
      var groups = [];
      var byLine = {};
      list.forEach(function (p) {
        var line = p.product_line_name || '';
        if (!byLine[line]) { byLine[line] = []; groups.push(line); }
        byLine[line].push(p);
      });
      var oneGroup = chip !== '' || (search.value || '').trim() !== '';
      sections.innerHTML = groups.map(function (line) {
        return (oneGroup || !line ? '' : '<h2 class="cat-line">' + esc(line) + '</h2>') +
          '<div class="cat-grid">' + byLine[line].map(card).join('') + '</div>';
      }).join(oneGroup ? '<div style="height:12px"></div>' : '');
      sections.querySelectorAll('.cat-photo').forEach(function (img) {
        img.addEventListener('error', function () {
          var tile = document.createElement('span');
          tile.className = 'cat-nophoto';
          tile.textContent = t.no_photo;
          img.replaceWith(tile);
        });
      });
    }
    function stepper(id, value) {
      return '<div class="stepper"><button type="button" class="qty-btn" data-step="-1" data-for="' + id + '" aria-label="' + esc(t.less) + '">\u2212</button>' +
        '<input class="qty-input" id="' + id + '" type="number" min="1" max="999" step="1" inputmode="numeric" value="' + Math.max(1, value || 1) + '" aria-label="' + esc(t.quantity) + '">' +
        '<button type="button" class="qty-btn" data-step="1" data-for="' + id + '" aria-label="' + esc(t.more) + '">+</button></div>';
    }
    function openSheet(id) {
      current = products.find(function (p) { return p.id === id; });
      if (!current) return;
      var p = current;
      var regular = (p.standing_orders || []).map(function (row) { return esc(row.day_label) + ' ' + esc(row.quantity); }).join(', ');
      var facts = [];
      if (regular) facts.push(esc(fill(t.on_regular, { days: regular })));
      facts.push(p.history_order_count
        ? esc(fill(t.history_line, { count: p.history_order_count, date: niceDate(p.history_last_ordered) }))
        : esc(t.history_none));
      var photo = p.image_url
        ? '<img class="sheet-photo" src="' + esc(p.image_url) + '" alt="">'
        : '<span class="cat-nophoto" style="aspect-ratio:4/3">' + esc(t.no_photo) + '</span>';
      var deliveryBlock = '<section class="sheet-block"><h3>' + esc(t.add_to_delivery_heading) + '</h3>' + (deliveries.length
        ? '<div class="pick-row" data-pick="date">' + deliveries.map(function (d, i) {
            return '<button type="button" class="pick' + (i === 0 ? ' is-on' : '') + '" data-value="' + esc(d.date) + '">' + esc(d.day_label + ' ' + niceDate(d.date)) + '</button>';
          }).join('') + '</div><div class="add-row">' + stepper('qtyDelivery', p.default_quantity) +
          '<button type="button" class="btn" data-add="delivery">' + esc(t.add_to_delivery) + '</button></div>' +
          '<p class="sheet-hint" id="deliveryAddPreview"></p>'
        : '<p class="sheet-hint">' + esc(t.no_deliveries) + '</p>') + '</section>';
      var regularBlock = '<section class="sheet-block"><h3>' + esc(t.add_to_standing_heading) + '</h3>' + (standingDays.length
        ? '<div class="pick-row" data-pick="day">' + standingDays.map(function (d, i) {
            return '<button type="button" class="pick' + (i === 0 ? ' is-on' : '') + '" data-value="' + d.day_of_week + '">' + esc(d.day_label) + '</button>';
          }).join('') + '</div><div class="add-row">' + stepper('qtyRegular', p.default_quantity) +
          '<button type="button" class="btn btn-regular" data-add="regular">' + esc(fill(t.add_to_standing, { day: standingDays[0].day_label })) + '</button></div>'
        : '<p class="sheet-hint">' + esc(t.no_standing_days) + '</p>') + '</section>';
      sheet.innerHTML = '<div class="sheet-top">' + photo + '<button type="button" class="sheet-close" data-close>' + esc(t.close) + '</button></div>' +
        '<div class="sheet-inner"><h2 class="sheet-name" id="sheetName">' + esc(p.name) + '</h2>' +
        '<p class="sheet-price">' + esc(price(p)) + '</p>' +
        '<p class="sheet-facts">' + facts.join('<br>') + ' <a href="customer_portal_history.php?product_id=' + encodeURIComponent(p.id) + '">' + esc(t.history_link) + '</a></p>' +
        deliveryBlock + regularBlock + '</div>';
      lastFocus = document.activeElement;
      backdrop.classList.add('is-open');
      backdrop.setAttribute('aria-hidden', 'false');
      document.body.style.overflow = 'hidden';
      var close = sheet.querySelector('[data-close]');
      if (close) close.focus();
      updateAddPreview();
      var qtyDelivery = document.getElementById('qtyDelivery');
      if (qtyDelivery) qtyDelivery.addEventListener('input', updateAddPreview);
    }
    function currentExistingQty() {
      if (!current) return 0;
      var dateRow = deliveries.find(function (d) { return d.date === picked('date'); });
      return dateRow && dateRow.quantities ? (parseInt(dateRow.quantities[current.id], 10) || 0) : 0;
    }
    function updateAddPreview() {
      var preview = document.getElementById('deliveryAddPreview');
      var input = document.getElementById('qtyDelivery');
      if (!preview || !input || !current) return;
      var existing = currentExistingQty();
      var addQty = Math.max(0, parseInt(input.value, 10) || 0);
      var next = existing + addQty;
      var label = fill(t.add_preview || ':from → :to', { from: existing, to: next });
      if (!label || label.indexOf('catalog_add_preview') !== -1) {
        label = existing + ' → ' + next;
      }
      preview.textContent = label;
    }
    function closeSheet() {
      backdrop.classList.remove('is-open');
      backdrop.setAttribute('aria-hidden', 'true');
      document.body.style.overflow = '';
      current = null;
      if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    function picked(kind) {
      var on = sheet.querySelector('[data-pick="' + kind + '"] .pick.is-on');
      return on ? on.getAttribute('data-value') : '';
    }
    function post(action, fields) {
      var body = new URLSearchParams({ action: action, csrf_token: (document.querySelector('meta[name="csrf-token"]') || {}).content || '' });
      Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
      return fetch('customer_portal_api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
        body: body.toString()
      }).then(function (r) { return r.json(); });
    }
    sheet.addEventListener('click', function (e) {
      if (e.target.closest('[data-close]')) { closeSheet(); return; }
      var pick = e.target.closest('.pick');
      if (pick) {
        pick.parentElement.querySelectorAll('.pick').forEach(function (b) { b.classList.toggle('is-on', b === pick); });
        if (pick.parentElement.getAttribute('data-pick') === 'day') {
          var btn = sheet.querySelector('[data-add="regular"]');
          if (btn) btn.textContent = fill(t.add_to_standing, { day: pick.textContent });
        }
        updateAddPreview();
        return;
      }
      var step = e.target.closest('[data-step]');
      if (step) {
        var input = document.getElementById(step.getAttribute('data-for'));
        input.value = Math.min(999, Math.max(1, (parseInt(input.value, 10) || 0) + parseInt(step.getAttribute('data-step'), 10)));
        updateAddPreview();
        return;
      }
      var add = e.target.closest('[data-add]');
      if (!add || !current) return;
      var product = current;
      var kind = add.getAttribute('data-add');
      var addQty = parseInt(document.getElementById(kind === 'delivery' ? 'qtyDelivery' : 'qtyRegular').value, 10) || 0;
      var existing = 0;
      if (kind === 'delivery') {
        var dateRow = deliveries.find(function (d) { return d.date === picked('date'); });
        existing = dateRow && dateRow.quantities ? (parseInt(dateRow.quantities[product.id], 10) || 0) : 0;
      } else {
        var standing = (product.standing_orders || []).find(function (row) {
          return String(row.day_of_week) === String(picked('day'));
        });
        existing = standing ? (parseInt(standing.quantity, 10) || 0) : 0;
      }
      var qty = existing + Math.max(0, addQty);
      add.disabled = true;
      var request = kind === 'delivery'
        ? post('save_daily_item', { date: picked('date'), product_id: product.id, quantity: qty })
        : post('save_standing', { day_of_week: picked('day'), product_id: product.id, quantity: qty });
      request.then(function (res) {
        if (!res.success) { showToast(res.error || t.add_failed, true); add.disabled = false; return; }
        var r = res.result || {};
        if (kind === 'delivery') {
          var savedDate = deliveries.find(function (d) { return d.date === picked('date'); });
          if (savedDate) {
            savedDate.quantities = savedDate.quantities || {};
            savedDate.quantities[product.id] = qty;
          }
          showToast(fill(t.saved_delivery, { product: product.name, quantity: qty, date: niceDate(picked('date')) }));
        } else {
          var day = sheet.querySelector('[data-pick="day"] .pick.is-on');
          var label = day ? day.textContent : '';
          showToast(fill(t.saved_standing, { product: product.name, quantity: qty, day: label }));
          product.discovery = 'current';
          var rows = (product.standing_orders || []).filter(function (row) { return String(row.day_of_week) !== String(picked('day')); });
          rows.push({ day_of_week: parseInt(picked('day'), 10), day_label: label, quantity: parseInt(qty, 10) });
          product.standing_orders = rows;
          render();
        }
        closeSheet();
      }).catch(function () { showToast(t.network_error, true); add.disabled = false; });
    });
    backdrop.addEventListener('click', function (e) { if (e.target === backdrop) closeSheet(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && current) closeSheet(); });
    sections.addEventListener('click', function (e) {
      var c = e.target.closest('.cat-card');
      if (c) openSheet(parseInt(c.getAttribute('data-id'), 10));
    });
    document.getElementById('catChips').addEventListener('click', function (e) {
      var c = e.target.closest('.cat-chip');
      if (!c) return;
      chip = c.getAttribute('data-chip') || '';
      this.querySelectorAll('.cat-chip').forEach(function (b) { b.classList.toggle('is-on', b === c); });
      render();
    });
    search.addEventListener('input', render);
    render();
  }());
  </script>
  <?php require __DIR__ . '/includes/portal_nav.php'; ?>
</body>
</html>
