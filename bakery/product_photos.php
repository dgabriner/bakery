<?php
define('ACCESS_ALLOWED', true);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/customer_portal.php';
require_once __DIR__ . '/includes/product_photo_handler.php';

$page_title = bakery_t('page.product_photos');
$photosEnabled = table_exists($db, 'product_images');
$uploadBase = BASE_URL . 'uploads/product_photos/';
$photoUploadRoot = dirname(__FILE__) . '/uploads/product_photos/';

$catalog = [];
$stats = ['total' => 0, 'with_photo' => 0];
$needsReal = ['need' => 0, 'total' => 0, 'products' => []];

if ($photosEnabled) {
    $rows = $db->query(
        'SELECT p.id, p.name,
                dt.id AS dough_type_id, dt.name AS dough_type_name,
                pl.id AS product_line_id, pl.name AS product_line_name,
                pl.color_code AS product_line_color, pl.sort_order AS product_line_sort,
                thumb.file_path AS thumb_path, thumb.is_primary AS thumb_is_primary
         FROM products p
         LEFT JOIN dough_types dt ON dt.id = p.dough_type_id
         LEFT JOIN product_lines pl ON pl.id = dt.product_line_id
         LEFT JOIN product_images thumb ON thumb.id = (
             SELECT pi.id FROM product_images pi
             WHERE pi.product_id = p.id
             ORDER BY pi.is_primary DESC, pi.sort_order, pi.id
             LIMIT 1
         )
         ORDER BY COALESCE(pl.sort_order, 9999), pl.name, dt.name, p.name'
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $stats['total']++;
        $hasPhoto = !empty($row['thumb_path']);
        if ($hasPhoto) {
            $stats['with_photo']++;
        }
        $thumbDisplay = $hasPhoto
            ? bakery_product_photo_display_relative($row['thumb_path'], $photoUploadRoot, true)
            : null;

        $lineKey = $row['product_line_id'] ? (string)$row['product_line_id'] : 'unassigned';
        $classKey = $row['dough_type_id'] ? (string)$row['dough_type_id'] : 'no_class';

        if (!isset($catalog[$lineKey])) {
            $catalog[$lineKey] = [
                'id' => $row['product_line_id'] ? (int)$row['product_line_id'] : null,
                'name' => $row['product_line_name'] ?: 'Unassigned type',
                'color' => $row['product_line_color'] ?: '#b75c3f',
                'sort' => $row['product_line_sort'] ?? 9999,
                'classes' => [],
            ];
        }

        if (!isset($catalog[$lineKey]['classes'][$classKey])) {
            $catalog[$lineKey]['classes'][$classKey] = [
                'id' => $row['dough_type_id'] ? (int)$row['dough_type_id'] : null,
                'name' => $row['dough_type_name'] ?: 'No class',
                'products' => [],
            ];
        }

        $catalog[$lineKey]['classes'][$classKey]['products'][] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'has_photo' => $hasPhoto,
            'is_primary' => (int)($row['thumb_is_primary'] ?? 0) === 1,
            'image_url' => $thumbDisplay ? ($uploadBase . ltrim($thumbDisplay, '/')) : null,
            'file_path' => $hasPhoto ? (string)$row['thumb_path'] : '',
            'line_name' => (string)($row['product_line_name'] ?? ''),
        ];
    }

    uasort($catalog, static function ($a, $b) {
        return ($a['sort'] <=> $b['sort']) ?: strcasecmp($a['name'], $b['name']);
    });
}

if ($photosEnabled) {
    $needsRows = [];
    foreach ($catalog as $type) {
        foreach ($type['classes'] as $class) {
            foreach ($class['products'] as $product) {
                $needsRows[] = $product;
            }
        }
    }
    $needsReal = bakery_product_photo_needs_from_rows($needsRows, $photoUploadRoot, $uploadBase);
}

$selectedId = (int)($_GET['product_id'] ?? 0);
$selectedProduct = null;
$selectedMeta = ['type' => '', 'class' => ''];
$images = [];
$photoUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
$photoRole = (string)($photoUser['role_slug'] ?? '');
$canQuickAddProduct = in_array($photoRole, ['cashier', 'manager', 'administrator'], true);
$photoUploadFailed = !empty($_GET['photo_error']);


if ($photosEnabled && $selectedId > 0) {
    $handler = new ProductPhotoHandler();
    $images = $handler->listImages($db, $selectedId);

    foreach ($catalog as $type) {
        foreach ($type['classes'] as $class) {
            foreach ($class['products'] as $product) {
                if ($product['id'] === $selectedId) {
                    $selectedProduct = $product;
                    $selectedMeta = [
                        'type' => $type['name'],
                        'class' => $class['name'],
                        'color' => $type['color'],
                    ];
                    break 3;
                }
            }
        }
    }
}

$captureMode = $selectedId > 0 && $selectedProduct;
$missingCount = $stats['total'] - $stats['with_photo'];

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/nav.php';
?>

<div class="photo-app">
  <?php if (!$photosEnabled): ?>
    <div class="photo-app__notice">Run <code>php scripts/run_migrations.php</code> to enable product photos.</div>
  <?php elseif ($captureMode): ?>
    <header class="photo-app__bar">
      <a class="photo-app__back" href="product_photos.php" aria-label="<?php echo htmlspecialchars(bakery_t('product_photos.back_all'), ENT_QUOTES, 'UTF-8'); ?>">&larr; <?php echo htmlspecialchars(bakery_t('product_photos.back_all'), ENT_QUOTES, 'UTF-8'); ?></a>
    </header>

    <section class="photo-capture">
      <p class="photo-capture__crumb">
        <span class="photo-capture__type-dot" style="background:<?php echo htmlspecialchars($selectedMeta['color']); ?>"></span>
        <?php echo htmlspecialchars($selectedMeta['type']); ?>
        <span aria-hidden="true">›</span>
        <?php echo htmlspecialchars($selectedMeta['class']); ?>
      </p>
      <h1 class="photo-capture__title"><?php echo htmlspecialchars($selectedProduct['name']); ?></h1>
      <?php if ($photoUploadFailed): ?>
        <p class="photo-app__notice photo-app__notice--warn" role="status">
          <?php echo htmlspecialchars(bakery_t('cashier_add.photo_upload_failed'), ENT_QUOTES, 'UTF-8'); ?>
        </p>
      <?php endif; ?>

      <div class="photo-capture__hero">
        <?php if ($selectedProduct['image_url']): ?>
          <img src="<?php echo htmlspecialchars($selectedProduct['image_url']); ?>" alt="">
        <?php else: ?>
          <div class="photo-capture__placeholder"><?php echo htmlspecialchars(bakery_t('product_photos.reason_missing'), ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
      </div>

      <div class="photo-capture__actions">
        <div class="photo-capture__sources" role="group" aria-label="<?php echo htmlspecialchars(bakery_t('product_photos.take_photo'), ENT_QUOTES, 'UTF-8'); ?>">
          <label class="photo-capture__camera-btn">
            <span aria-hidden="true">📷</span>
            <?php echo htmlspecialchars(bakery_t('product_photos.take_photo'), ENT_QUOTES, 'UTF-8'); ?>
            <input type="file" id="photoCameraInput" accept="image/*" capture="environment" hidden>
          </label>
          <label class="photo-capture__camera-btn photo-capture__camera-btn--library">
            <span aria-hidden="true">🖼</span>
            <?php echo htmlspecialchars(bakery_t('cashier_add.photo_library'), ENT_QUOTES, 'UTF-8'); ?>
            <input type="file" id="photoLibraryInput" accept="image/*" hidden>
          </label>
        </div>
        <label class="photo-capture__option">
          <input type="checkbox" id="setPrimary" checked>
          <?php echo htmlspecialchars(bakery_t('product_photos.set_primary'), ENT_QUOTES, 'UTF-8'); ?>
        </label>
        <p id="uploadStatus" class="photo-capture__status" role="status"></p>
      </div>

      <h2 class="photo-capture__gallery-title"><?php echo htmlspecialchars(bakery_t('product_photos.gallery'), ENT_QUOTES, 'UTF-8'); ?></h2>
      <div id="gallery" class="photo-gallery">
        <?php if (!$images): ?>
          <p class="photo-gallery__empty"><?php echo htmlspecialchars(bakery_t('product_photos.gallery_empty'), ENT_QUOTES, 'UTF-8'); ?></p>
        <?php else: ?>
          <?php foreach ($images as $img): ?>
            <article class="photo-gallery__item gallery-item" data-image-id="<?php echo (int)$img['id']; ?>">
              <img src="<?php echo htmlspecialchars($img['url']); ?>" alt="">
              <div class="photo-gallery__item-actions">
                <?php if ($img['is_primary']): ?>
                  <span class="photo-badge photo-badge--primary"><?php echo htmlspecialchars(bakery_t('product_photos.primary'), ENT_QUOTES, 'UTF-8'); ?></span>
                <?php else: ?>
                  <button type="button" class="photo-btn photo-btn--ghost btn-set-primary"><?php echo htmlspecialchars(bakery_t('product_photos.make_primary'), ENT_QUOTES, 'UTF-8'); ?></button>
                <?php endif; ?>
                <button type="button" class="photo-btn photo-btn--danger btn-delete"><?php echo htmlspecialchars(bakery_t('common.delete'), ENT_QUOTES, 'UTF-8'); ?></button>
              </div>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </section>

    <input type="hidden" id="selectedProductId" value="<?php echo (int)$selectedId; ?>">

  <?php else: ?>
    <section class="photo-needs" id="photoNeeds">
      <h1 class="photo-app__title"><?php echo htmlspecialchars(bakery_t('product_photos.needs_title'), ENT_QUOTES, 'UTF-8'); ?></h1>
      <p class="photo-needs__count">
        <?php
          $needsCountText = bakery_t('product_photos.needs_count', [
              'need' => (int)$needsReal['need'],
              'total' => (int)$needsReal['total'],
          ]);
          if ($needsCountText === 'product_photos.needs_count') {
              $needsCountText = (int)$needsReal['need'] . ' / ' . (int)$needsReal['total'];
          }
          echo htmlspecialchars($needsCountText, ENT_QUOTES, 'UTF-8');
        ?>
      </p>
      <?php if (!$needsReal['products']): ?>
        <p class="photo-needs__empty"><?php echo htmlspecialchars(bakery_t('product_photos.needs_none'), ENT_QUOTES, 'UTF-8'); ?></p>
      <?php else: ?>
        <ul class="photo-needs__list">
          <?php foreach ($needsReal['products'] as $needProduct): ?>
            <li class="photo-needs__item">
              <div class="photo-needs__thumb">
                <?php if (!empty($needProduct['image_url'])): ?>
                  <img src="<?php echo htmlspecialchars($needProduct['image_url']); ?>" alt="" loading="lazy">
                <?php else: ?>
                  <span class="photo-product__no-img" aria-hidden="true">📷</span>
                <?php endif; ?>
              </div>
              <div class="photo-needs__meta">
                <strong class="photo-needs__name"><?php echo htmlspecialchars($needProduct['name']); ?></strong>
                <span class="photo-needs__reason"><?php
                  $reasonKey = 'product_photos.reason_' . $needProduct['reason'];
                  echo htmlspecialchars(bakery_t($reasonKey), ENT_QUOTES, 'UTF-8');
                ?></span>
              </div>
              <a class="photo-needs__take" href="product_photos.php?product_id=<?php echo (int)$needProduct['id']; ?>">
                <?php echo htmlspecialchars(bakery_t('product_photos.take_photo'), ENT_QUOTES, 'UTF-8'); ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <header class="photo-app__hero-header">
      <h2 class="photo-app__title"><?php echo htmlspecialchars(bakery_t('page.product_photos'), ENT_QUOTES, 'UTF-8'); ?></h2>
      <p class="photo-app__subtitle"><?php echo htmlspecialchars(bakery_t('product_photos.browse_lead'), ENT_QUOTES, 'UTF-8'); ?></p>
      <?php if ($canQuickAddProduct): ?>
        <p class="photo-app__add-wrap">
          <a class="photo-app__add" href="<?php echo htmlspecialchars(BASE_URL . 'cashier_add_product.php', ENT_QUOTES, 'UTF-8'); ?>">
            <?php echo htmlspecialchars(bakery_t('cashier_add.add_cta'), ENT_QUOTES, 'UTF-8'); ?>
          </a>
        </p>
      <?php endif; ?>
      <div class="photo-app__stats">
        <span><strong><?php echo (int)$stats['with_photo']; ?></strong> <?php echo htmlspecialchars(bakery_t('product_photos.with_photos'), ENT_QUOTES, 'UTF-8'); ?></span>
        <span><strong><?php echo (int)$needsReal['need']; ?></strong> <?php echo htmlspecialchars(bakery_t('product_photos.need_real'), ENT_QUOTES, 'UTF-8'); ?></span>
      </div>
    </header>

    <div class="photo-app__search-wrap">
      <input type="search" id="productSearch" class="photo-app__search" placeholder="<?php echo htmlspecialchars(bakery_t('product_photos.search'), ENT_QUOTES, 'UTF-8'); ?>" autocomplete="off" enterkeyhint="search">
    </div>

    <div class="photo-app__filters" id="photoFilters">
      <button type="button" class="photo-filter is-active" data-filter="all"><?php echo htmlspecialchars(bakery_t('product_photos.filter_all'), ENT_QUOTES, 'UTF-8'); ?></button>
      <button type="button" class="photo-filter" data-filter="missing"><?php echo htmlspecialchars(bakery_t('product_photos.filter_missing'), ENT_QUOTES, 'UTF-8'); ?></button>
      <button type="button" class="photo-filter" data-filter="done"><?php echo htmlspecialchars(bakery_t('product_photos.filter_done'), ENT_QUOTES, 'UTF-8'); ?></button>
    </div>

    <div class="photo-catalog" id="photoCatalog">
      <?php if (!$catalog): ?>
        <p class="photo-catalog__empty"><?php echo htmlspecialchars(bakery_t('product_photos.none_found'), ENT_QUOTES, 'UTF-8'); ?></p>
      <?php endif; ?>

      <?php foreach ($catalog as $typeKey => $type): ?>
        <section class="photo-type" data-type-key="<?php echo htmlspecialchars($typeKey); ?>">
          <header class="photo-type__header" style="--type-color: <?php echo htmlspecialchars($type['color']); ?>">
            <span class="photo-type__dot"></span>
            <h2 class="photo-type__name"><?php echo htmlspecialchars($type['name']); ?></h2>
            <span class="photo-type__count"><?php
              $typeTotal = 0;
              $typePhotos = 0;
              foreach ($type['classes'] as $class) {
                  $typeTotal += count($class['products']);
                  foreach ($class['products'] as $p) {
                      if ($p['has_photo']) {
                          $typePhotos++;
                      }
                  }
              }
              echo (int)$typePhotos . '/' . (int)$typeTotal;
            ?></span>
          </header>

          <?php foreach ($type['classes'] as $classKey => $class): ?>
            <div class="photo-class" data-class-key="<?php echo htmlspecialchars($classKey); ?>">
              <h3 class="photo-class__name"><?php echo htmlspecialchars($class['name']); ?></h3>
              <div class="photo-class__grid">
                <?php foreach ($class['products'] as $product): ?>
                  <a href="product_photos.php?product_id=<?php echo (int)$product['id']; ?>"
                     class="photo-product <?php echo $product['has_photo'] ? 'has-photo' : 'needs-photo'; ?>"
                     data-name="<?php echo htmlspecialchars(strtolower($product['name'])); ?>"
                     data-has-photo="<?php echo $product['has_photo'] ? '1' : '0'; ?>">
                    <div class="photo-product__thumb">
                      <?php if ($product['image_url']): ?>
                        <img src="<?php echo htmlspecialchars($product['image_url']); ?>" alt="" loading="lazy">
                      <?php else: ?>
                        <span class="photo-product__no-img" aria-hidden="true">📷</span>
                      <?php endif; ?>
                      <?php if (!$product['has_photo']): ?>
                        <span class="photo-product__badge photo-product__badge--missing"><?php echo htmlspecialchars(bakery_t('product_photos.filter_missing'), ENT_QUOTES, 'UTF-8'); ?></span>
                      <?php endif; ?>
                    </div>
                    <span class="photo-product__name"><?php echo htmlspecialchars($product['name']); ?></span>
                  </a>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
    </div>

    <p id="noResults" class="photo-catalog__empty" hidden><?php echo htmlspecialchars(bakery_t('product_photos.no_match'), ENT_QUOTES, 'UTF-8'); ?></p>
  <?php endif; ?>
</div>

<div id="photoCropOverlay" class="photo-crop" data-sf-overlay hidden>
  <div class="photo-crop__panel" role="dialog" aria-modal="true" aria-labelledby="photoCropTitle">
    <h2 id="photoCropTitle" class="photo-crop__title"><?php echo htmlspecialchars(bakery_t('product_photos.crop_title'), ENT_QUOTES, 'UTF-8'); ?></h2>
    <p class="photo-crop__hint"><?php echo htmlspecialchars(bakery_t('product_photos.crop_hint'), ENT_QUOTES, 'UTF-8'); ?></p>
    <div class="photo-crop__stage" id="photoCropStage">
      <canvas id="photoCropCanvas" class="photo-crop__canvas"></canvas>
      <button type="button" class="photo-crop__handle" id="photoCropHandle" aria-label="<?php echo htmlspecialchars(bakery_t('product_photos.crop_handle'), ENT_QUOTES, 'UTF-8'); ?>"></button>
    </div>
    <div class="photo-crop__actions">
      <button type="button" class="photo-crop__cancel" id="photoCropCancel" data-sf-overlay-close><?php echo htmlspecialchars(bakery_t('common.cancel'), ENT_QUOTES, 'UTF-8'); ?></button>
      <button type="button" class="photo-crop__use" id="photoCropUse"><?php echo htmlspecialchars(bakery_t('product_photos.crop_use'), ENT_QUOTES, 'UTF-8'); ?></button>
    </div>
  </div>
</div>

<style>
.photo-app {
  --ink: #37241b;
  --cream: #fffef8;
  --terracotta: #c84d42;
  --muted: #786b5e;
  --border: #eddcd0;
  --green: #2d6a4a;
  --amber: #be830b;
  max-width: 920px;
  margin: 0 auto;
  padding: 12px 14px calc(120px + env(safe-area-inset-bottom));
  color: var(--ink);
  font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
}

.photo-app__notice,
.photo-catalog__empty {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 12px;
  color: var(--muted);
  padding: 16px;
  text-align: center;
}

.photo-needs {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 16px;
  margin-bottom: 18px;
  padding: 14px;
}
.photo-needs__count {
  color: var(--ink);
  font-size: 1.05rem;
  font-weight: 700;
  margin: 0 0 12px;
}
.photo-needs__empty { color: var(--muted); margin: 0; }
.photo-needs__list {
  display: grid;
  gap: 10px;
  list-style: none;
  margin: 0;
  padding: 0;
}
.photo-needs__item {
  align-items: center;
  background: #fffaf4;
  border: 1px solid #f0d8a9;
  border-radius: 14px;
  display: grid;
  gap: 10px;
  grid-template-columns: 64px 1fr;
  padding: 10px;
}
.photo-needs__thumb {
  aspect-ratio: 1;
  background: #f5ece5;
  border-radius: 10px;
  overflow: hidden;
}
.photo-needs__thumb img {
  height: 100%;
  object-fit: cover;
  width: 100%;
}
.photo-needs__meta { min-width: 0; }
.photo-needs__name {
  display: block;
  font-size: 1rem;
  line-height: 1.3;
}
.photo-needs__reason {
  color: var(--muted);
  display: block;
  font-size: .82rem;
  margin-top: 2px;
}
.photo-needs__take {
  align-items: center;
  background: var(--terracotta);
  border-radius: 12px;
  color: #fff;
  display: flex;
  font-size: 1.05rem;
  font-weight: 700;
  grid-column: 1 / -1;
  justify-content: center;
  min-height: 48px;
  text-decoration: none;
}
.photo-app__hero-header { margin-bottom: 14px; }
.photo-app__title {
  font-family: Georgia, 'Times New Roman', serif;
  font-size: 1.5rem;
  font-weight: normal;
  margin: 0 0 6px;
}
.photo-app__subtitle { color: var(--muted); font-size: .92rem; margin: 0 0 12px; }
.photo-app__add-wrap { margin: 0 0 12px; }
.photo-app__add {
  display: inline-block;
  background: #30714e;
  color: #fff;
  font-weight: 700;
  text-decoration: none;
  border-radius: 999px;
  padding: 10px 16px;
  font-size: .95rem;
}
.photo-app__notice--warn {
  background: #fff4ec;
  border: 1px solid #f0c36b;
  color: #774f00;
  border-radius: 12px;
  padding: 12px 14px;
  margin: 0 0 12px;
}
.photo-app__stats {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}
.photo-app__stats span {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 999px;
  font-size: .82rem;
  padding: 6px 12px;
}

.photo-app__search-wrap { margin-bottom: 10px; }
.photo-app__search {
  border: 1px solid var(--border);
  border-radius: 12px;
  font-size: 16px;
  padding: 12px 14px;
  width: 100%;
}

.photo-app__filters {
  display: flex;
  gap: 8px;
  margin-bottom: 16px;
  overflow-x: auto;
  padding-bottom: 4px;
  -webkit-overflow-scrolling: touch;
}
.photo-filter {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 999px;
  color: var(--ink);
  cursor: pointer;
  flex-shrink: 0;
  font-size: .88rem;
  min-height: 44px;
  padding: 0 16px;
}
.photo-filter.is-active {
  background: var(--terracotta);
  border-color: var(--terracotta);
  color: #fff;
}

.photo-type { margin-bottom: 22px; }
.photo-type__header {
  align-items: center;
  display: flex;
  gap: 10px;
  margin-bottom: 10px;
  padding: 4px 0;
  position: sticky;
  top: 0;
  background: var(--cream);
  z-index: 2;
}
.photo-type__dot {
  background: var(--type-color, var(--terracotta));
  border-radius: 50%;
  flex-shrink: 0;
  height: 12px;
  width: 12px;
}
.photo-type__name {
  font-family: Georgia, serif;
  font-size: 1.08rem;
  font-weight: normal;
  margin: 0;
  flex: 1;
}
.photo-type__count {
  color: var(--muted);
  font-size: .78rem;
}

.photo-class { margin-bottom: 14px; }
.photo-class__name {
  color: var(--muted);
  font-size: .78rem;
  font-weight: 600;
  letter-spacing: .06em;
  margin: 0 0 8px;
  text-transform: uppercase;
}

.photo-class__grid {
  display: grid;
  gap: 10px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.photo-product {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 14px;
  color: inherit;
  display: flex;
  flex-direction: column;
  min-height: 100%;
  overflow: hidden;
  text-decoration: none;
  -webkit-tap-highlight-color: transparent;
  transition: transform .12s ease, box-shadow .12s ease;
}
.photo-product:active { transform: scale(.98); }
.photo-product.needs-photo { border-color: #f0d8a9; }
.photo-product__thumb {
  aspect-ratio: 1;
  background: #f5ece5;
  overflow: hidden;
  position: relative;
}
.photo-product__thumb img {
  height: 100%;
  object-fit: cover;
  width: 100%;
}
.photo-product__no-img {
  align-items: center;
  color: #d7af95;
  display: flex;
  font-size: 2rem;
  height: 100%;
  justify-content: center;
  width: 100%;
}
.photo-product__badge {
  border-radius: 999px;
  bottom: 8px;
  font-size: .65rem;
  font-weight: 600;
  left: 8px;
  padding: 4px 8px;
  position: absolute;
}
.photo-product__badge--missing {
  background: #fff4c6;
  color: #8e6004;
}
.photo-product__name {
  font-size: .88rem;
  line-height: 1.3;
  padding: 10px 10px 12px;
}

.photo-app__bar {
  margin-bottom: 8px;
  padding-top: env(safe-area-inset-top);
}
.photo-app__back {
  align-items: center;
  color: var(--terracotta);
  display: inline-flex;
  font-size: .95rem;
  min-height: 44px;
  text-decoration: none;
}

.photo-capture__crumb {
  align-items: center;
  color: var(--muted);
  display: flex;
  flex-wrap: wrap;
  font-size: .82rem;
  gap: 6px;
  margin: 0 0 6px;
}
.photo-capture__type-dot {
  border-radius: 50%;
  display: inline-block;
  height: 8px;
  width: 8px;
}
.photo-capture__title {
  font-family: Georgia, serif;
  font-size: 1.45rem;
  font-weight: normal;
  margin: 0 0 14px;
}
.photo-capture__hero {
  aspect-ratio: 4/3;
  background: #f5ece5;
  border-radius: 16px;
  margin-bottom: 16px;
  overflow: hidden;
}
.photo-capture__hero img {
  height: 100%;
  object-fit: cover;
  width: 100%;
}
.photo-capture__placeholder {
  align-items: center;
  color: var(--muted);
  display: flex;
  height: 100%;
  justify-content: center;
}
.photo-capture__actions {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 16px;
  margin-bottom: 20px;
  padding: 16px;
}
.photo-capture__camera-btn {
  align-items: center;
  background: var(--terracotta);
  border-radius: 14px;
  color: #fff;
  cursor: pointer;
  display: flex;
  font-size: 1.15rem;
  font-weight: 700;
  gap: 10px;
  justify-content: center;
  margin-bottom: 12px;
  min-height: 56px;
  width: 100%;
}
.photo-capture__camera-btn--library {
  background: #fff;
  border: 1px solid var(--border);
  color: var(--ink);
  font-size: 1.05rem;
  font-weight: 600;
}
.photo-capture__sources {
  display: grid;
  gap: 12px;
  margin-bottom: 12px;
}
@media (min-width: 520px) {
  .photo-capture__sources {
    grid-template-columns: 1fr 1fr;
  }
}
.photo-capture__option {
  align-items: center;
  color: var(--muted);
  display: flex;
  font-size: .9rem;
  gap: 8px;
  justify-content: center;
}
.photo-capture__status {
  color: var(--muted);
  font-size: .88rem;
  margin: 10px 0 0;
  min-height: 1.2em;
  text-align: center;
}
.photo-capture__gallery-title {
  font-size: 1rem;
  margin: 0 0 10px;
}

.photo-gallery {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.photo-gallery__empty {
  color: var(--muted);
  grid-column: 1 / -1;
  margin: 0;
  text-align: center;
}
.photo-gallery__item {
  background: #fff;
  border: 1px solid var(--border);
  border-radius: 12px;
  overflow: hidden;
}
.photo-gallery__item img {
  aspect-ratio: 1;
  object-fit: cover;
  width: 100%;
}
.photo-gallery__item-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  padding: 8px;
}
.photo-badge {
  border-radius: 999px;
  font-size: .72rem;
  padding: 4px 8px;
}
.photo-badge--primary {
  background: #e8f5ee;
  color: var(--green);
}
.photo-btn {
  border: 0;
  border-radius: 8px;
  cursor: pointer;
  font-size: .85rem;
  min-height: 44px;
  padding: 8px 12px;
}
.photo-btn--ghost {
  background: #faf5f2;
  color: var(--ink);
}
.photo-btn--danger {
  background: #fde8e7;
  color: #9a352c;
}

@media (min-width: 640px) {
  .photo-class__grid,
  .photo-gallery {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
  .photo-app { padding-left: 20px; padding-right: 20px; }
}

@media (min-width: 640px) {
  .photo-needs__item {
    grid-template-columns: 72px 1fr auto;
  }
  .photo-needs__take {
    grid-column: auto;
    min-width: 140px;
    padding: 0 16px;
  }
}

@media (min-width: 900px) {
  .photo-class__grid {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

.photo-crop {
  --ink: #37241b;
  --cream: #fffef8;
  --terracotta: #c84d42;
  --muted: #786b5e;
  --border: #eddcd0;
  align-items: flex-end;
  background: rgba(55, 36, 27, .55);
  bottom: 0;
  display: flex;
  justify-content: center;
  left: 0;
  position: fixed;
  right: 0;
  top: 0;
  z-index: 1300;
}
.photo-crop[hidden] { display: none !important; }
.photo-crop__panel {
  background: #fffef8;
  border-radius: 18px 18px 0 0;
  max-height: 100dvh;
  max-width: 520px;
  overflow: auto;
  padding: 16px 14px calc(16px + env(safe-area-inset-bottom));
  width: 100%;
}
.photo-crop__title {
  font-family: Georgia, serif;
  font-size: 1.25rem;
  font-weight: normal;
  margin: 0 0 6px;
}
.photo-crop__hint {
  color: var(--muted);
  font-size: .9rem;
  margin: 0 0 12px;
}
.photo-crop__stage {
  background: #2a1c16;
  border-radius: 12px;
  margin: 0 auto 14px;
  max-width: 100%;
  position: relative;
  touch-action: none;
  width: min(100%, 420px);
}
.photo-crop__canvas {
  display: block;
  height: auto;
  width: 100%;
}
.photo-crop__handle {
  background: #fff;
  border: 3px solid #c84d42;
  border-radius: 50%;
  bottom: 8px;
  cursor: pointer;
  height: 44px;
  padding: 0;
  position: absolute;
  right: 8px;
  width: 44px;
}
.photo-crop__actions {
  background: #fffef8;
  bottom: 0;
  display: grid;
  gap: 10px;
  grid-template-columns: 1fr 1fr;
  padding-top: 4px;
  position: sticky;
}
.photo-crop__cancel,
.photo-crop__use {
  border: 0;
  border-radius: 12px;
  font-size: 1rem;
  font-weight: 700;
  min-height: 48px;
}
.photo-crop__cancel {
  background: #faf5f2;
  color: var(--ink);
}
.photo-crop__use {
  background: #c84d42;
  color: #fff;
}
.photo-crop.is-saving .photo-crop__use,
.photo-crop.is-saving .photo-crop__cancel {
  opacity: .6;
  pointer-events: none;
}
</style>

<script>
(function () {
  var searchInput = document.getElementById('productSearch');
  var filters = document.getElementById('photoFilters');
  var noResults = document.getElementById('noResults');
  var activeFilter = 'all';

  function applyBrowseFilters() {
    if (!searchInput) return;
    var q = searchInput.value.trim().toLowerCase();
    var visible = 0;

    document.querySelectorAll('.photo-product').forEach(function (card) {
      var nameMatch = !q || (card.getAttribute('data-name') || '').indexOf(q) !== -1;
      var hasPhoto = card.getAttribute('data-has-photo') === '1';
      var filterMatch = activeFilter === 'all'
        || (activeFilter === 'missing' && !hasPhoto)
        || (activeFilter === 'done' && hasPhoto);
      var show = nameMatch && filterMatch;
      card.hidden = !show;
      if (show) visible++;
    });

    document.querySelectorAll('.photo-class').forEach(function (section) {
      section.hidden = !section.querySelector('.photo-product:not([hidden])');
    });

    document.querySelectorAll('.photo-type').forEach(function (section) {
      section.hidden = !section.querySelector('.photo-product:not([hidden])');
    });

    if (noResults) {
      noResults.hidden = visible > 0;
    }
  }

  if (searchInput) {
    searchInput.addEventListener('input', applyBrowseFilters);
  }

  if (filters) {
    filters.addEventListener('click', function (e) {
      var btn = e.target.closest('.photo-filter');
      if (!btn) return;
      activeFilter = btn.getAttribute('data-filter') || 'all';
      filters.querySelectorAll('.photo-filter').forEach(function (b) {
        b.classList.toggle('is-active', b === btn);
      });
      applyBrowseFilters();
    });
  }

  var photoCameraInput = document.getElementById('photoCameraInput');
  var photoLibraryInput = document.getElementById('photoLibraryInput');
  var setPrimary = document.getElementById('setPrimary');
  var uploadStatus = document.getElementById('uploadStatus');
  var gallery = document.getElementById('gallery');
  var productIdEl = document.getElementById('selectedProductId');

  if ((!photoCameraInput && !photoLibraryInput) || !productIdEl) return;

  var cropOverlay = document.getElementById('photoCropOverlay');
  var cropCanvas = document.getElementById('photoCropCanvas');
  var cropStage = document.getElementById('photoCropStage');
  var cropHandle = document.getElementById('photoCropHandle');
  var cropUse = document.getElementById('photoCropUse');
  var cropCancel = document.getElementById('photoCropCancel');
  var cropState = {
    image: null,
    scale: 1,
    minScale: 1,
    offsetX: 0,
    offsetY: 0,
    dragging: false,
    resizing: false,
    lastX: 0,
    lastY: 0,
    startScale: 1,
    startDist: 0,
    saving: false,
    viewSize: 280,
    file: null
  };

  function csrfToken() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  function setSaving(on) {
    cropState.saving = !!on;
    if (cropOverlay) cropOverlay.classList.toggle('is-saving', cropState.saving);
    if (photoCameraInput) photoCameraInput.disabled = cropState.saving;
    if (photoLibraryInput) photoLibraryInput.disabled = cropState.saving;
    if (cropUse) cropUse.disabled = cropState.saving;
    if (cropCancel) cropCancel.disabled = cropState.saving;
  }

  function closeCrop() {
    if (cropOverlay) cropOverlay.hidden = true;
    cropState.image = null;
    cropState.file = null;
    if (photoCameraInput) photoCameraInput.value = '';
    if (photoLibraryInput) photoLibraryInput.value = '';
  }

  function cropViewSize() {
    var size = cropStage ? cropStage.clientWidth : 280;
    return Math.max(240, size);
  }

  function drawCrop() {
    if (!cropCanvas || !cropState.image) return;
    var size = cropState.viewSize || cropViewSize();
    cropCanvas.width = size;
    cropCanvas.height = size;
    var ctx = cropCanvas.getContext('2d');
    if (!ctx) return;
    ctx.fillStyle = '#2a1c16';
    ctx.fillRect(0, 0, size, size);
    var img = cropState.image;
    var drawW = img.width * cropState.scale;
    var drawH = img.height * cropState.scale;
    ctx.drawImage(img, cropState.offsetX, cropState.offsetY, drawW, drawH);
    ctx.strokeStyle = 'rgba(255,255,255,.9)';
    ctx.lineWidth = 2;
    ctx.strokeRect(1, 1, size - 2, size - 2);
  }

  function clampCrop() {
    if (!cropState.image) return;
    var size = cropState.viewSize || cropViewSize();
    var drawW = cropState.image.width * cropState.scale;
    var drawH = cropState.image.height * cropState.scale;
    if (cropState.offsetX > 0) cropState.offsetX = 0;
    if (cropState.offsetY > 0) cropState.offsetY = 0;
    if (cropState.offsetX + drawW < size) cropState.offsetX = size - drawW;
    if (cropState.offsetY + drawH < size) cropState.offsetY = size - drawH;
  }

  function uploadOriginalOrReject(file) {
    if (!file) return;
    if (file.size > 10 * 1024 * 1024) {
      uploadStatus.textContent = <?php echo json_encode(bakery_t('product_photos.file_too_large')); ?>;
      return;
    }
    uploadFile(file);
  }

  function openCrop(file) {
    if (!file) return;
    cropState.file = file;
    if (file.size > 10 * 1024 * 1024) {
      uploadStatus.textContent = <?php echo json_encode(bakery_t('product_photos.file_too_large')); ?>;
      return;
    }
    if (!cropOverlay || !cropCanvas) {
      uploadOriginalOrReject(file);
      return;
    }
    try {
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () {
        URL.revokeObjectURL(url);
        try {
          cropState.image = img;
          cropOverlay.hidden = false;
          window.requestAnimationFrame(function () {
            try {
              var size = cropViewSize();
              cropState.viewSize = size;
              cropState.minScale = Math.max(size / img.width, size / img.height);
              cropState.scale = cropState.minScale;
              cropState.offsetX = (size - img.width * cropState.scale) / 2;
              cropState.offsetY = (size - img.height * cropState.scale) / 2;
              clampCrop();
              drawCrop();
            } catch (drawErr) {
              closeCrop();
              uploadOriginalOrReject(file);
            }
          });
        } catch (openErr) {
          closeCrop();
          uploadOriginalOrReject(file);
        }
      };
      img.onerror = function () {
        URL.revokeObjectURL(url);
        uploadOriginalOrReject(file);
      };
      img.src = url;
    } catch (cropErr) {
      uploadOriginalOrReject(file);
    }
  }

  function croppedBlob(done) {
    try {
      if (!cropState.image) {
        done(null);
        return;
      }
      var size = cropState.viewSize || cropViewSize();
      var sx = -cropState.offsetX / cropState.scale;
      var sy = -cropState.offsetY / cropState.scale;
      var sSide = size / cropState.scale;
      var out = document.createElement('canvas');
      var outSide = Math.max(1, Math.round(Math.min(1200, sSide)));
      out.width = outSide;
      out.height = outSide;
      var ctx = out.getContext('2d');
      if (!ctx) {
        done(null);
        return;
      }
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, outSide, outSide);
      ctx.drawImage(cropState.image, sx, sy, sSide, sSide, 0, 0, outSide, outSide);
      if (out.toBlob) {
        out.toBlob(function (blob) { done(blob); }, 'image/jpeg', 0.85);
      } else {
        done(null);
      }
    } catch (cropErr) {
      done(null);
    }
  }

  function uploadFile(file) {
    var productId = productIdEl.value;
    setSaving(true);
    uploadStatus.textContent = <?php echo json_encode(bakery_t('product_photos.uploading')); ?>;
    var form = new FormData();
    form.append('action', 'upload');
    form.append('product_id', productId);
    form.append('set_primary', setPrimary.checked ? '1' : '0');
    form.append('photo', file, 'product.jpg');
    form.append('csrf_token', csrfToken());
    fetch('upload_product_photo.php', {
      method: 'POST',
      headers: { 'Accept': 'application/json' },
      body: form
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res.success) {
          uploadStatus.textContent = <?php echo json_encode(bakery_t('product_photos.saved')); ?>;
          setTimeout(function () { window.location.reload(); }, 400);
        } else {
          setSaving(false);
          uploadStatus.textContent = res.error || <?php echo json_encode(bakery_t('product_photos.upload_failed')); ?>;
        }
      })
      .catch(function () {
        setSaving(false);
        uploadStatus.textContent = <?php echo json_encode(bakery_t('product_photos.network_error')); ?>;
      });
  }

  if (cropStage) {
    cropStage.addEventListener('pointerdown', function (e) {
      if (!cropState.image || cropState.saving) return;
      cropStage.setPointerCapture(e.pointerId);
      cropState.dragging = true;
      cropState.lastX = e.clientX;
      cropState.lastY = e.clientY;
    });
    cropStage.addEventListener('pointermove', function (e) {
      if (!cropState.dragging || !cropState.image) return;
      cropState.offsetX += e.clientX - cropState.lastX;
      cropState.offsetY += e.clientY - cropState.lastY;
      cropState.lastX = e.clientX;
      cropState.lastY = e.clientY;
      clampCrop();
      drawCrop();
    });
    cropStage.addEventListener('pointerup', function () { cropState.dragging = false; });
    cropStage.addEventListener('pointercancel', function () { cropState.dragging = false; });
  }

  if (cropHandle) {
    cropHandle.addEventListener('pointerdown', function (e) {
      if (!cropState.image || cropState.saving) return;
      e.preventDefault();
      e.stopPropagation();
      cropHandle.setPointerCapture(e.pointerId);
      cropState.resizing = true;
      cropState.lastX = e.clientX;
      cropState.lastY = e.clientY;
      cropState.startScale = cropState.scale;
    });
    cropHandle.addEventListener('pointermove', function (e) {
      if (!cropState.resizing || !cropState.image) return;
      var delta = (e.clientX - cropState.lastX + e.clientY - cropState.lastY) / 180;
      var next = cropState.startScale * (1 + delta);
      if (next < cropState.minScale) next = cropState.minScale;
      if (next > cropState.minScale * 4) next = cropState.minScale * 4;
      var size = cropState.viewSize || cropViewSize();
      var cx = size / 2;
      var cy = size / 2;
      var imgX = (cx - cropState.offsetX) / cropState.scale;
      var imgY = (cy - cropState.offsetY) / cropState.scale;
      cropState.scale = next;
      cropState.offsetX = cx - imgX * cropState.scale;
      cropState.offsetY = cy - imgY * cropState.scale;
      clampCrop();
      drawCrop();
    });
    cropHandle.addEventListener('pointerup', function () { cropState.resizing = false; });
    cropHandle.addEventListener('pointercancel', function () { cropState.resizing = false; });
  }

  if (cropUse) {
    cropUse.addEventListener('click', function () {
      if (cropState.saving) return;
      croppedBlob(function (blob) {
        var original = cropState.file;
        closeCrop();
        if (blob) {
          uploadFile(blob);
          return;
        }
        uploadOriginalOrReject(original);
      });
    });
  }
  if (cropCancel) {
    cropCancel.addEventListener('click', function () {
      if (!cropState.saving) closeCrop();
    });
  }
  if (cropOverlay) {
    cropOverlay.addEventListener('sf:overlay-close', function () {
      if (!cropState.saving) closeCrop();
    });
  }

  if (photoCameraInput) {
    photoCameraInput.addEventListener('change', function () {
      if (photoCameraInput.files && photoCameraInput.files[0]) {
        openCrop(photoCameraInput.files[0]);
      }
    });
  }
  if (photoLibraryInput) {
    photoLibraryInput.addEventListener('change', function () {
      if (photoLibraryInput.files && photoLibraryInput.files[0]) {
        openCrop(photoLibraryInput.files[0]);
      }
    });
  }

  if (gallery) {
    gallery.addEventListener('click', function (e) {
      var item = e.target.closest('.gallery-item');
      if (!item) return;
      var imageId = item.getAttribute('data-image-id');
      var productId = productIdEl.value;
      var headers = {
        'Content-Type': 'application/x-www-form-urlencoded',
        'Accept': 'application/json'
      };

      if (e.target.classList.contains('btn-set-primary')) {
        var body = new URLSearchParams({
          action: 'set_primary',
          product_id: productId,
          image_id: imageId,
          csrf_token: csrfToken()
        });
        fetch('upload_product_photo.php', { method: 'POST', headers: headers, body: body.toString() })
          .then(function () { window.location.reload(); });
      }

      if (e.target.classList.contains('btn-delete')) {
        if (!confirm(<?php echo json_encode(bakery_t('product_photos.delete_confirm')); ?>)) return;
        var delBody = new URLSearchParams({
          action: 'delete',
          product_id: productId,
          image_id: imageId,
          csrf_token: csrfToken()
        });
        fetch('upload_product_photo.php', { method: 'POST', headers: headers, body: delBody.toString() })
          .then(function () { window.location.reload(); });
      }
    });
  }
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
