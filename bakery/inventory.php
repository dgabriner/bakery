<?php
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/product_inventory.php';
require_once 'includes/finished_goods_shelf.php';
require_once 'includes/operational_exceptions.php';
require_once 'includes/ui.php';

$selectedDate = $_GET['date'] ?? $_POST['delivery_date'] ?? date('Y-m-d', strtotime('+1 day'));
try {
    $selectedDate = bakery_inventory_validate_date((string)$selectedDate);
} catch (Throwable $e) {
    $selectedDate = date('Y-m-d', strtotime('+1 day'));
}
$attentionShortfall = (string)($_GET['attention'] ?? '') === 'shortfall';
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$attentionLabel = $attentionShortfall ? bakery_finished_goods_text('inventory.attention_shortfall') : '';
$notice = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string)($_POST['action'] ?? ''), ['set_count', 'count_shelf'], true)) {
    try {
        if (!bakery_inventory_ready($db)) {
            throw new RuntimeException(bakery_finished_goods_text('inventory.count_unavailable'));
        }
        $productId = (int)($_POST['product_id'] ?? 0);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        if ($productId <= 0 || $quantity === false || $quantity < 0) {
            throw new RuntimeException(bakery_finished_goods_text('inventory.count_invalid'));
        }
        $db->beginTransaction();
        $note = trim((string)($_POST['notes'] ?? ''));
        if ((string)($_POST['action'] ?? '') === 'count_shelf') {
            bakery_finished_goods_shelf_count($db, $selectedDate, $productId, (int)$quantity, $note !== '' ? $note : null);
        } else {
            bakery_inventory_set_count(
                $db,
                $selectedDate,
                $productId,
                (int)$quantity,
                $note !== '' ? $note : bakery_finished_goods_text('inventory.admin_count_note')
            );
        }
        $db->commit();
        $notice = bakery_finished_goods_text('inventory.count_saved');
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $error = $e instanceof RuntimeException || $e instanceof InvalidArgumentException
            ? $e->getMessage()
            : bakery_finished_goods_text('inventory.count_failed');
    }
}

$page_title = bakery_t('page.inventory');
require_once 'includes/header.php';
require_once 'includes/nav.php';

$shelf = [];
$recent = [];
$shelfReady = function_exists('bakery_production_make_ahead_ready') && bakery_production_make_ahead_ready($db);
$hasMakeAhead = $shelfReady && bakery_production_make_ahead_days_map($db) !== [];
if (bakery_inventory_ready($db)) {
    $shelf = bakery_finished_goods_shelf($db, $selectedDate);
    $recent = bakery_finished_goods_recent_products($db, $selectedDate);
} else {
    $error = $error ?: bakery_finished_goods_text('inventory.count_unavailable');
}

$dayLabel = bakery_finished_goods_day_label($selectedDate);
?>
<main class="inventory-page">
    <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
    <header class="inventory-heading">
        <h1><?php bakery_finished_goods_te('inventory.title'); ?></h1>
        <p><?php bakery_finished_goods_te('inventory.lead'); ?></p>
        <a class="btn btn-primary inventory-pickup" href="driver_load.php?date=<?php echo bakery_ui_h($selectedDate); ?>"><?php bakery_finished_goods_te('inventory.pickup_link'); ?></a>
    </header>
    <?php if ($notice): ?><div class="inventory-notice success" role="status"><?php echo bakery_ui_h($notice); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="inventory-notice error" role="alert"><?php echo bakery_ui_h($error); ?></div><?php endif; ?>

    <form method="get" class="inventory-date">
        <label><?php bakery_finished_goods_te('inventory.date_label'); ?>
            <input type="date" name="date" value="<?php echo bakery_ui_h($selectedDate); ?>">
        </label>
        <button class="btn btn-outline" type="submit"><?php bakery_finished_goods_te('inventory.view_day'); ?></button>
    </form>
    <p class="inventory-day"><?php echo bakery_ui_h($dayLabel); ?></p>

    <section class="inventory-shelf" aria-labelledby="inventory-shelf-heading">
        <h2 id="inventory-shelf-heading"><?php bakery_finished_goods_te('inventory.shelf_heading'); ?></h2>
        <?php if (!$hasMakeAhead): ?>
            <p class="inventory-empty"><?php bakery_finished_goods_te('inventory.shelf_empty'); ?>
                <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('products.php')): ?>
                <a href="products.php"><?php bakery_finished_goods_te('inventory.shelf_empty_link'); ?></a>
                <?php endif; ?>
            </p>
        <?php elseif (!$shelf): ?>
            <p class="inventory-empty"><?php bakery_finished_goods_te('inventory.shelf_none_today'); ?></p>
        <?php else: ?>
            <?php foreach ($shelf as $row):
                $through = bakery_finished_goods_day_label((string)$row['covers_through']);
                $madeLabel = !empty($row['made_is_planned']) ? bakery_finished_goods_text('inventory.made_planned') : bakery_finished_goods_text('inventory.made');
                $countValue = $row['last_count'] === null ? (int)$row['available_quantity'] : (int)$row['last_count'];
                ?>
                <article class="inventory-card">
                    <h3><?php echo bakery_ui_h((string)$row['name']); ?></h3>
                    <dl class="inventory-stats">
                        <div><dt><?php echo bakery_ui_h($madeLabel); ?></dt><dd><?php echo bakery_ui_h(number_format((int)$row['made'])); ?></dd></div>
                        <div><dt><?php bakery_finished_goods_te('inventory.delivered'); ?></dt><dd><?php echo bakery_ui_h(number_format((int)$row['delivered_so_far'])); ?></dd></div>
                        <div><dt><?php bakery_finished_goods_te('inventory.today_orders'); ?></dt><dd><?php echo bakery_ui_h(number_format((int)$row['today_orders'])); ?></dd></div>
                        <div><dt><?php bakery_finished_goods_te('inventory.left_after_today'); ?></dt><dd class="inventory-left"><?php echo bakery_ui_h(number_format((int)$row['left_after_today'])); ?></dd></div>
                    </dl>
                    <p class="inventory-covers"><?php echo bakery_ui_h(bakery_finished_goods_text('inventory.covers_through', ['day' => $through])); ?></p>
                    <?php if ($row['last_count'] !== null): ?>
                        <p class="inventory-last-count"><?php echo bakery_ui_h(bakery_finished_goods_text('inventory.last_count', [
                            'qty' => (string)(int)$row['last_count'],
                            'who' => $row['last_count_who'] !== '' ? (string)$row['last_count_who'] : bakery_finished_goods_text('inventory.last_count_someone'),
                            'when' => bakery_finished_goods_when_label((string)$row['last_count_when']),
                        ])); ?></p>
                    <?php else: ?>
                        <p class="inventory-last-count"><?php bakery_finished_goods_te('inventory.last_count_none'); ?></p>
                    <?php endif; ?>
                    <form method="post" class="count-form">
                        <?php echo bakery_csrf_field(); ?>
                        <input type="hidden" name="action" value="count_shelf">
                        <input type="hidden" name="delivery_date" value="<?php echo bakery_ui_h($selectedDate); ?>">
                        <input type="hidden" name="product_id" value="<?php echo (int)$row['product_id']; ?>">
                        <label><?php bakery_finished_goods_te('inventory.count_shelf'); ?>
                            <input type="number" min="0" step="1" inputmode="numeric" name="quantity" value="<?php echo (int)$countValue; ?>" aria-label="<?php echo bakery_ui_h(bakery_finished_goods_text('inventory.count_shelf_for', ['product' => (string)$row['name']])); ?>">
                        </label>
                        <button class="btn btn-primary" type="submit"><?php bakery_finished_goods_te('inventory.count_save'); ?></button>
                    </form>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="inventory-recent" aria-labelledby="inventory-recent-heading">
        <h2 id="inventory-recent-heading"><?php bakery_finished_goods_te('inventory.other_heading'); ?></h2>
        <?php if (!$recent): ?>
            <p class="inventory-empty"><?php bakery_finished_goods_te('inventory.other_empty'); ?></p>
        <?php else: ?>
            <?php foreach ($recent as $product):
                if ($attentionShortfall && (int)$product['gap'] === 0) {
                    continue;
                }
                $countValue = $product['counted_quantity'] === null ? (int)$product['available_quantity'] : (int)$product['counted_quantity'];
                ?>
                <article class="inventory-card">
                    <h3><?php echo bakery_ui_h((string)$product['name']); ?></h3>
                    <dl class="inventory-stats">
                        <div><dt><?php bakery_finished_goods_te('inventory.orders'); ?></dt><dd><?php echo bakery_ui_h(number_format((int)$product['ordered_quantity'])); ?></dd></div>
                        <div><dt><?php bakery_finished_goods_te('inventory.produced'); ?></dt><dd><?php echo bakery_ui_h(number_format((int)$product['produced_quantity'])); ?></dd></div>
                        <div><dt><?php bakery_finished_goods_te('inventory.loaded'); ?></dt><dd><?php echo bakery_ui_h(number_format((int)$product['loaded_quantity'])); ?></dd></div>
                        <div><dt><?php bakery_finished_goods_te('inventory.available'); ?></dt><dd><?php echo bakery_ui_h(number_format((int)$product['available_quantity'])); ?></dd></div>
                    </dl>
                    <p class="<?php echo (int)$product['gap'] ? 'coverage-gap' : 'coverage-good'; ?>">
                        <?php echo (int)$product['gap']
                            ? bakery_ui_h(bakery_finished_goods_text('inventory.short', ['qty' => (string)(int)$product['gap']]))
                            : bakery_ui_h(bakery_finished_goods_text('inventory.covered')); ?>
                    </p>
                    <?php if ($product['last_count'] !== null): ?>
                        <p class="inventory-last-count"><?php echo bakery_ui_h(bakery_finished_goods_text('inventory.last_count', [
                            'qty' => (string)(int)$product['last_count'],
                            'who' => $product['last_count_who'] !== '' ? (string)$product['last_count_who'] : bakery_finished_goods_text('inventory.last_count_someone'),
                            'when' => bakery_finished_goods_when_label((string)$product['last_count_when']),
                        ])); ?></p>
                    <?php endif; ?>
                    <form method="post" class="count-form">
                        <?php echo bakery_csrf_field(); ?>
                        <input type="hidden" name="action" value="set_count">
                        <input type="hidden" name="delivery_date" value="<?php echo bakery_ui_h($selectedDate); ?>">
                        <input type="hidden" name="product_id" value="<?php echo (int)$product['product_id']; ?>">
                        <label><?php bakery_finished_goods_te('inventory.set_available'); ?>
                            <input type="number" min="0" step="1" inputmode="numeric" name="quantity" value="<?php echo (int)$countValue; ?>" aria-label="<?php echo bakery_ui_h(bakery_finished_goods_text('inventory.count_for', ['product' => (string)$product['name']])); ?>">
                        </label>
                        <button class="btn btn-outline" type="submit"><?php bakery_finished_goods_te('inventory.count_save'); ?></button>
                    </form>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</main>
<style>
.inventory-page{max-width:720px;margin:0 auto;padding:12px 14px 32px}
.inventory-heading{display:flex;flex-direction:column;gap:10px;margin:12px 0 16px}
.inventory-heading h1{margin:0;font-size:1.45rem}
.inventory-heading p{margin:0;color:var(--sf-text-secondary,#574234)}
.inventory-pickup,.inventory-date .btn,.count-form .btn{min-height:44px;padding:10px 16px;font-size:16px}
.inventory-date{display:flex;flex-wrap:wrap;align-items:end;gap:10px;margin:12px 0}
.inventory-date label,.count-form label{display:flex;flex-direction:column;gap:6px;font-weight:600}
.inventory-date input,.count-form input[type=number]{min-height:44px;font-size:16px;padding:8px 10px;border:1px solid #d7d1cb;border-radius:8px;width:100%;max-width:220px}
.inventory-day{margin:0 0 16px;font-weight:700}
.inventory-shelf,.inventory-recent{margin:0 0 24px}
.inventory-shelf h2,.inventory-recent h2{margin:0 0 10px;font-size:1.15rem}
.inventory-card{background:var(--sf-surface,#fffefb);border:1px solid #eee5d5;border-radius:12px;padding:14px;margin:0 0 12px}
.inventory-card h3{margin:0 0 10px;font-size:1.1rem}
.inventory-stats{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:0 0 10px}
.inventory-stats div{background:var(--sf-surface-muted,#f5ecd8);border-radius:8px;padding:8px 10px}
.inventory-stats dt{margin:0;color:var(--sf-text-muted,#715c4d);font-size:.85rem}
.inventory-stats dd{margin:2px 0 0;font-size:1.25rem;font-weight:700}
.inventory-left{color:#1d653e}
.inventory-covers,.inventory-last-count{margin:0 0 8px;color:var(--sf-text-secondary,#574234)}
.count-form{display:flex;flex-wrap:wrap;align-items:end;gap:10px;margin-top:8px}
.inventory-empty{padding:12px;background:#faf7f2;border-radius:8px}
.inventory-notice{padding:11px 14px;border-radius:8px;margin:12px 0}
.inventory-notice.success{background:#e6f5ed;color:#1d653e}
.inventory-notice.error{background:#fdeceb;color:#962d24}
.coverage-good{color:#217146;font-weight:700}
.coverage-gap{color:#ad352a;font-weight:700}
@media(min-width:900px){
  .inventory-page{max-width:980px}
  .inventory-heading{flex-direction:row;flex-wrap:wrap;align-items:center;justify-content:space-between}
  .inventory-heading p{flex:1 1 100%}
}
</style>
<?php echo bakery_ui_script_tag(); ?>
<script>
(function () {
  var saving = <?php echo json_encode(bakery_finished_goods_text('inventory.saving'), JSON_UNESCAPED_UNICODE); ?>;
  document.querySelectorAll('form.count-form').forEach(function (form) {
    form.addEventListener('submit', function () {
      if (form.getAttribute('data-saving') === '1') {
        return;
      }
      form.setAttribute('data-saving', '1');
      var button = form.querySelector('button[type="submit"]');
      if (button) {
        button.disabled = true;
        button.textContent = saving;
      }
    });
  });
}());
</script>
<?php require_once 'includes/footer.php'; ?>
