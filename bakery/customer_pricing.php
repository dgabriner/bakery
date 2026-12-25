<?php
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_portal.php';
require_once __DIR__ . '/includes/audit_log.php';
bakery_ensure_portal_schema($db);

$page_title = bakery_t('page.customer_pricing');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_prices') {
    header('Content-Type: application/json');
    $customerId = (int)($_POST['customer_id'] ?? 0);
    $prices = json_decode($_POST['prices'] ?? '[]', true);
    if ($customerId <= 0 || !is_array($prices)) {
        echo json_encode(['success' => false, 'error' => bakery_t('customer_pricing.invalid')]);
        exit;
    }

    bakery_save_customer_custom_prices($db, $customerId, $prices);

    echo json_encode(['success' => true]);
    exit;
}

$customers = $db->query(
    "SELECT id, name, pricing_tier FROM customers WHERE is_active = 1 ORDER BY name"
)->fetchAll();

$selectedId = (int)($_GET['customer_id'] ?? ($customers[0]['id'] ?? 0));
$selectedCustomer = null;
foreach ($customers as $c) {
    if ((int)$c['id'] === $selectedId) {
        $selectedCustomer = $c;
        break;
    }
}

$separateProducts = bakery_counted_separately_products($db);

$products = $db->query(
    'SELECT p.id, p.name, p.price, pl.name AS product_line_name
     FROM products p
     LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
     LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
     ORDER BY pl.name, p.name'
)->fetchAll();

$customPrices = [];
if ($selectedId > 0) {
    $cp = $db->prepare('SELECT product_id, unit_price FROM customer_product_prices WHERE customer_id = ?');
    $cp->execute([$selectedId]);
    foreach ($cp->fetchAll() as $row) {
        $customPrices[(int)$row['product_id']] = $row['unit_price'];
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
?>

<div class="container cp-page" style="max-width:960px;margin:0 auto;padding:20px;">
  <h1><?php echo htmlspecialchars(bakery_t('page.customer_pricing'), ENT_QUOTES, 'UTF-8'); ?></h1>
  <p style="color:#716458;margin-bottom:20px;"><?php echo htmlspecialchars(bakery_t('customer_pricing.intro'), ENT_QUOTES, 'UTF-8'); ?></p>
  <?php if ($separateProducts): ?>
    <p style="background:#f3f6ee;border:1px solid #cfdcbc;border-radius:8px;padding:12px;margin-bottom:16px;">
      <strong><?php echo htmlspecialchars(implode(', ', array_column($separateProducts, 'name'))); ?></strong>
      <?php echo htmlspecialchars(bakery_t('customer_pricing.counted_apart_note'), ENT_QUOTES, 'UTF-8'); ?>
    </p>
  <?php endif; ?>

  <div style="margin-bottom:20px;">
    <label for="customerSelect" style="font-weight:600;display:block;margin-bottom:6px;"><?php echo htmlspecialchars(bakery_t('customer_pricing.customer'), ENT_QUOTES, 'UTF-8'); ?></label>
    <select id="customerSelect" style="min-width:0;width:100%;max-width:420px;min-height:44px;padding:8px;font-size:16px;">
      <?php foreach ($customers as $c): ?>
        <option value="<?php echo (int)$c['id']; ?>" <?php echo (int)$c['id'] === $selectedId ? 'selected' : ''; ?>>
          <?php echo htmlspecialchars($c['name']); ?> (<?php echo htmlspecialchars(in_array((string)($c['pricing_tier'] ?? 'retail'), ['retail', 'wholesale', 'custom'], true) ? bakery_t('customer_record.tier_' . (string)($c['pricing_tier'] ?? 'retail')) : bakery_pricing_tier_label($c['pricing_tier'] ?? 'retail')); ?>)
        </option>
      <?php endforeach; ?>
    </select>
  </div>


  <table style="width:100%;border-collapse:collapse;background:#fff;">
    <thead>
      <tr style="background:#faf5f2;text-align:left;">
        <th style="padding:10px;border-bottom:1px solid #eddcd0;"><?php echo htmlspecialchars(bakery_t('customer_pricing.col_product'), ENT_QUOTES, 'UTF-8'); ?></th>
        <th style="padding:10px;border-bottom:1px solid #eddcd0;"><?php echo htmlspecialchars(bakery_t('customer_pricing.col_retail'), ENT_QUOTES, 'UTF-8'); ?></th>
        <th style="padding:10px;border-bottom:1px solid #eddcd0;"><?php echo htmlspecialchars(bakery_t('customer_pricing.col_custom'), ENT_QUOTES, 'UTF-8'); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($products as $product): ?>
        <tr data-product-id="<?php echo (int)$product['id']; ?>">
          <td style="padding:10px;border-bottom:1px solid #f3eee2;">
            <?php if ($product['product_line_name']): ?>
              <small style="color:#958578;"><?php echo htmlspecialchars($product['product_line_name']); ?></small><br>
            <?php endif; ?>
            <?php echo htmlspecialchars($product['name']); ?>
            <?php if (isset($separateProducts[(int)$product['id']])): ?>
              <small style="color:#3f5a24;font-weight:700;"><?php echo htmlspecialchars(bakery_t('customer_pricing.counted_apart'), ENT_QUOTES, 'UTF-8'); ?></small>
            <?php endif; ?>
          </td>
          <td style="padding:10px;border-bottom:1px solid #f3eee2;">$<?php echo number_format((float)$product['price'], 2); ?></td>
          <td style="padding:10px;border-bottom:1px solid #f3eee2;">
            <input type="number" class="custom-price" step="0.01" min="0" style="width:100px;padding:6px;"
                   value="<?php echo isset($customPrices[(int)$product['id']]) ? htmlspecialchars($customPrices[(int)$product['id']]) : ''; ?>"
 placeholder="-">
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <div class="cp-save-bar">
    <button type="button" id="saveBtn" class="btn-primary" style="padding:10px 20px;min-height:44px;"><?php echo htmlspecialchars(bakery_t('customer_pricing.save'), ENT_QUOTES, 'UTF-8'); ?></button>
    <span id="saveStatus" role="status" aria-live="polite" style="margin-left:12px;color:#716458;"></span>
  </div>
</div>

<style>
.cp-save-bar {
  margin-top: 18px;
  position: -webkit-sticky;
  position: sticky;
  bottom: 0;
  z-index: 5;
  background: #fff;
  padding: 10px 12px;
  border-top: 1px solid #eddcd0;
  box-shadow: 0 -4px 12px rgba(0,0,0,0.06);
}
@media (max-width: 480px) {
  .cp-page { padding: 12px !important; }
  .cp-page table td, .cp-page table th { padding: 8px 6px !important; }
  .cp-page .custom-price { width: 88px !important; min-height: 40px; font-size: 16px; }
}
</style>

<script>
(function () {
  var cpText = <?php echo json_encode([
    'saving' => bakery_t('customer_pricing.saving'),
    'saved' => bakery_t('customer_pricing.saved'),
    'failed' => bakery_t('customer_pricing.failed'),
    'network' => bakery_t('customer_pricing.network_error'),
  ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
  // Keep the sticky Save bar above a bottom-fixed phone nav.
  var saveBar = document.querySelector('.cp-save-bar');
  function placeSaveBar() {
    if (!saveBar) return;
    var offset = 0;
    var nav = document.querySelector('.bakery-nav');
    if (nav && window.getComputedStyle(nav).position === 'fixed') {
      var rect = nav.getBoundingClientRect();
      if (rect.top > window.innerHeight / 2) {
        offset = Math.max(0, Math.round(window.innerHeight - rect.top));
      }
    }
    saveBar.style.bottom = offset + 'px';
  }
  placeSaveBar();
  window.addEventListener('resize', placeSaveBar);
  window.addEventListener('load', placeSaveBar);

  var customerSelect = document.getElementById('customerSelect');
  var saveBtn = document.getElementById('saveBtn');
  var saveStatus = document.getElementById('saveStatus');

  customerSelect.addEventListener('change', function () {
    window.location.href = 'customer_pricing.php?customer_id=' + encodeURIComponent(customerSelect.value);
  });

  saveBtn.addEventListener('click', function () {
    var prices = [];
    document.querySelectorAll('tbody tr[data-product-id]').forEach(function (row) {
      prices.push({
        product_id: row.getAttribute('data-product-id'),
        unit_price: row.querySelector('.custom-price').value.trim()
      });
    });
    saveStatus.textContent = cpText.saving;
    var body = new URLSearchParams({
      action: 'save_prices',
      customer_id: customerSelect.value,
      prices: JSON.stringify(prices)
    });
    fetch('customer_pricing.php', { method: 'POST', body: body })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        saveStatus.textContent = res.success ? cpText.saved : (res.error || cpText.failed);
      })
      .catch(function () { saveStatus.textContent = cpText.network; });
  });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
