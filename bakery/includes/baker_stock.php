<?php
/**
 * Baker Day Inventario tab: count, receive, and mark out.
 * Loaded only through the three baker_day.php inventory-tab hooks.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/ingredient_stock.php';
require_once __DIR__ . '/ui.php';

function bakery_baker_stock_tab_open(): bool
{
    return (string)($_GET['stage'] ?? $_POST['stage'] ?? '') === 'inventory';
}

function bakery_baker_stock_href(string $date): string
{
    return 'baker_day.php?' . http_build_query(['stage' => 'inventory', 'date' => $date]);
}

function bakery_baker_stock_render_tab_button(string $date): void
{
    $open = bakery_baker_stock_tab_open();
    $href = bakery_baker_stock_href($date);
    echo '<a class="bd-stages__link' . ($open ? ' is-active' : '') . '" href="'
        . bakery_ui_h($href) . '"'
        . ($open ? ' aria-current="page"' : '')
        . '><span>' . bakery_ui_h(bakery_t('baker_stock.tab')) . '</span></a>';
}

/**
 * @param list<int>|null $bakerLineIds
 */
function bakery_baker_stock_render_panel(PDO $db, ?array $user, $bakerLineIds, string $date): void
{
    $open = bakery_baker_stock_tab_open();
    if (!$open) {
        return;
    }
    $css = function_exists('bakery_asset_href') ? bakery_asset_href('css/baker_stock.css') : 'css/baker_stock.css';
    echo '<link rel="stylesheet" href="' . bakery_ui_h($css) . '">';

    $userId = (int)($user['id'] ?? 0);
    $rows = bakery_ingredient_stock_list($db, [
        'baker_product_ids' => is_array($bakerLineIds) ? $bakerLineIds : null,
        'date' => $date,
    ]);
    $soon = bakery_ingredient_stock_soon_list($rows);
    $csrf = function_exists('bakery_csrf_token') ? bakery_csrf_token() : '';
    $strings = [
        'saved' => bakery_t('baker_stock.saved'),
        'saving' => bakery_t('common.saving'),
        'error' => bakery_t('baker_stock.error_save'),
        'received' => bakery_t('baker_stock.received_ok'),
        'out' => bakery_t('baker_stock.out_ok'),
        'receive' => bakery_t('baker_stock.receive'),
        'packs' => bakery_t('baker_stock.packs'),
        'price' => bakery_t('baker_stock.price_optional'),
        'save' => bakery_t('common.save'),
        'cancel' => bakery_t('common.cancel'),
        'not_counted' => bakery_t('ingredient_stock.not_counted'),
    ];

    echo '<section class="bs-panel" id="bakerStockPanel" data-csrf="' . bakery_ui_h($csrf) . '" data-date="' . bakery_ui_h($date) . '">';
    echo '<h2 class="bs-title">' . bakery_ui_h(bakery_t('baker_stock.tab')) . '</h2>';
    echo '<p class="bs-lead">' . bakery_ui_h(bakery_t('baker_stock.lead')) . '</p>';

    // Never-counted items are not "running low": they get one summary line,
    // so the box only lists what is out, low, or counted long ago.
    $soonListed = [];
    $neverCounted = 0;
    foreach ($soon as $item) {
        if (empty($item['out']) && empty($item['low']) && trim((string)($item['counted_at'] ?? '')) === '') {
            $neverCounted++;
            continue;
        }
        $soonListed[] = $item;
    }
    $soonVisible = 5;
    if ($soonListed !== [] || $neverCounted === 0) {
        echo '<div class="bs-soon" role="status">';
        echo '<h3>' . bakery_ui_h(bakery_t('baker_stock.soon_title')) . '</h3>';
        if ($soonListed === []) {
            echo '<p class="bs-soon__empty">' . bakery_ui_h(bakery_t('baker_stock.soon_empty')) . '</p>';
        } else {
            echo '<ul class="bs-soon__list">';
            foreach (array_slice($soonListed, 0, $soonVisible) as $item) {
                bakery_baker_stock_render_soon_item($item);
            }
            echo '</ul>';
            $soonRest = array_slice($soonListed, $soonVisible);
            if ($soonRest !== []) {
                echo '<details class="bs-soon__more"><summary>'
                    . bakery_ui_h(bakery_t('planning_console.show_more', ['count' => count($soonRest)]))
                    . '</summary><ul class="bs-soon__list">';
                foreach ($soonRest as $item) {
                    bakery_baker_stock_render_soon_item($item);
                }
                echo '</ul></details>';
            }
        }
        echo '</div>';
    }
    if ($neverCounted > 0) {
        echo '<p class="bs-never">' . bakery_ui_h(bakery_t_count(
            'baker_stock.never_counted_one',
            'baker_stock.never_counted_many',
            $neverCounted
        )) . '</p>';
    }

    if ($rows === []) {
        echo '<p class="bs-empty">' . bakery_ui_h(bakery_t('baker_stock.empty')) . '</p>';
    } else {
        $currentGroup = '';
        foreach ($rows as $item) {
            $group = (string)$item['group'];
            if ($group !== $currentGroup) {
                $currentGroup = $group;
                $labelKey = $group === 'packaging'
                    ? 'baker_stock.group_packaging'
                    : ($group === 'mine' ? 'baker_stock.group_mine' : 'baker_stock.group_rest');
                echo '<h3 class="bs-group">' . bakery_ui_h(bakery_t($labelKey)) . '</h3>';
            }
            bakery_baker_stock_render_item($item);
        }
    }

    echo '<div class="bs-receive" id="bakerStockReceive" data-sf-overlay hidden>';
    echo '<div class="bs-receive__card">';
    echo '<h3>' . bakery_ui_h(bakery_t('baker_stock.receive')) . '</h3>';
    echo '<p class="bs-receive__name" id="bakerStockReceiveName"></p>';
    echo '<label>' . bakery_ui_h(bakery_t('baker_stock.packs'));
    echo '<input type="number" id="bakerStockReceivePacks" min="0.001" step="0.001" inputmode="decimal" value="1">';
    echo '</label>';
    echo '<label>' . bakery_ui_h(bakery_t('baker_stock.price_optional'));
    echo '<input type="number" id="bakerStockReceivePrice" min="0" step="0.01" inputmode="decimal">';
    echo '</label>';
    echo '<div class="bs-receive__actions">';
    echo '<button type="button" class="bs-btn" data-sf-overlay-close id="bakerStockReceiveCancel">' . bakery_ui_h(bakery_t('common.cancel')) . '</button>';
    echo '<button type="button" class="bs-btn bs-btn--primary" id="bakerStockReceiveSave">' . bakery_ui_h(bakery_t('common.save')) . '</button>';
    echo '</div></div></div>';

    echo '<p class="bs-status" id="bakerStockStatus" role="status"></p>';
    echo '</section>';

    echo bakery_ui_script_tag();
    echo '<script>window.__BAKER_STOCK__=' . bakery_json_for_html($strings) . ';</script>';
    $js = function_exists('bakery_asset_href') ? bakery_asset_href('includes/baker_stock.js') : 'includes/baker_stock.js';
    echo '<script src="' . bakery_ui_h($js) . '"></script>';
    unset($userId);
}

/**
 * @param array<string, mixed> $item
 */
function bakery_baker_stock_render_soon_item(array $item): void
{
    $reason = !empty($item['out'])
        ? bakery_t('baker_stock.reason_out')
        : (!empty($item['low']) ? bakery_t('baker_stock.reason_low') : bakery_t('baker_stock.reason_stale'));
    echo '<li class="bs-soon__item' . (!empty($item['out']) ? ' is-out' : '') . '">';
    echo '<strong>' . bakery_ui_h($item['display_name']) . '</strong> ';
    echo '<span>' . bakery_ui_h($reason) . '</span>';
    echo '</li>';
}

/**
 * @param array<string, mixed> $item
 */
function bakery_baker_stock_render_item(array $item): void
{
    $id = (int)$item['id'];
    $qty = $item['quantity_on_hand'];
    $qtyValue = $qty === null ? '' : bakery_ingredient_stock_format_qty($qty);
    $step = (float)$item['step'];
    $classes = 'bs-item';
    if (!empty($item['out'])) {
        $classes .= ' is-out';
    } elseif (!empty($item['low'])) {
        $classes .= ' is-low';
    }
    echo '<article class="' . $classes . '" data-id="' . $id . '" data-step="' . bakery_ui_h((string)$step) . '" data-saved="' . bakery_ui_h($qtyValue) . '">';
    echo '<div class="bs-item__head">';
    echo '<h4>' . bakery_ui_h($item['display_name']) . '</h4>';
    if (!empty($item['out'])) {
        echo '<span class="bs-badge">' . bakery_ui_h(bakery_t('baker_stock.reason_out')) . '</span>';
    } elseif (!empty($item['low'])) {
        echo '<span class="bs-badge">' . bakery_ui_h(bakery_t('baker_stock.reason_low')) . '</span>';
    }
    echo '</div>';
    echo '<p class="bs-meta">';
    echo '<span class="bs-counted">';
    if ($item['counted_label'] !== '') {
        echo bakery_ui_h($item['counted_label']);
    } else {
        echo bakery_ui_h(bakery_t('ingredient_stock.not_counted'));
    }
    echo '</span>';
    if (!empty($item['package_label'])) {
        echo ' · ' . bakery_ui_h((string)$item['package_label']);
    }
    if (!empty($item['volume'])) {
        echo ' · ' . bakery_ui_h(bakery_t('ingredient_stock.volume_note'));
    }
    if (!empty($item['runs_out_label'])) {
        echo ' · ' . bakery_ui_h($item['runs_out_label']);
        echo ' <em>' . bakery_ui_h(bakery_t('ingredient_stock.estimate')) . '</em>';
    }
    echo '</p>';
    echo '<div class="bs-stepper">';
    echo '<button type="button" class="bs-step" data-dir="-1" aria-label="' . bakery_ui_h(bakery_t('baker_stock.minus')) . '">−</button>';
    echo '<input class="bs-qty" type="number" inputmode="decimal" min="0" step="0.001" value="' . bakery_ui_h($qtyValue) . '" aria-label="' . bakery_ui_h(bakery_t('baker_stock.qty_for', ['name' => $item['display_name']])) . '">';
    echo '<button type="button" class="bs-step" data-dir="1" aria-label="' . bakery_ui_h(bakery_t('baker_stock.plus')) . '">+</button>';
    echo '<span class="bs-unit">' . bakery_ui_h((string)$item['unit']) . '</span>';
    echo '</div>';
    echo '<div class="bs-actions">';
    echo '<button type="button" class="bs-btn bs-btn--receive" data-receive="' . $id . '">' . bakery_ui_h(bakery_t('baker_stock.receive')) . '</button>';
    echo '<button type="button" class="bs-btn bs-btn--out" data-out="' . $id . '">' . bakery_ui_h(bakery_t('baker_stock.ran_out')) . '</button>';
    echo '</div>';
    echo '</article>';
}

function bakery_baker_stock_handle_post(PDO $db, ?array $user, bool $wantsJson): void
{
    $role = (string)($user['role_slug'] ?? '');
    if ($role !== 'baker' && $role !== 'administrator') {
        http_response_code(403);
        if ($wantsJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => bakery_t('baker_day.forbidden')]);
            exit;
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo bakery_t('baker_day.forbidden');
        exit;
    }
    $userId = (int)($user['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $ingredientId = (int)($_POST['ingredient_id'] ?? 0);
    try {
        if ($action === 'ingredient_stock_count') {
            $raw = $_POST['quantity'] ?? '';
            if ($raw === '' || !is_numeric($raw)) {
                throw new InvalidArgumentException(bakery_t('ingredient_stock.error_qty'));
            }
            $result = bakery_ingredient_stock_count($db, $ingredientId, (float)$raw, $userId);
            $payload = [
                'ok' => true,
                'changed' => !empty($result['changed']),
                'quantity_on_hand' => $result['quantity_on_hand'],
                'counted_label' => bakery_ingredient_stock_counted_label(
                    array_merge($result['row'], [
                        'counted_by_name' => bakery_ingredient_stock_user_name($db, $userId),
                    ])
                ),
                'message' => bakery_t('baker_stock.saved'),
            ];
        } elseif ($action === 'ingredient_stock_receive') {
            $packs = $_POST['packs'] ?? '';
            if ($packs === '' || !is_numeric($packs)) {
                throw new InvalidArgumentException(bakery_t('ingredient_stock.error_packs'));
            }
            $priceRaw = $_POST['price_per_pack'] ?? '';
            $price = ($priceRaw === '' || $priceRaw === null) ? null : (float)$priceRaw;
            $result = bakery_ingredient_stock_receive($db, $ingredientId, (float)$packs, $userId, $price);
            $payload = [
                'ok' => true,
                'quantity_on_hand' => $result['quantity_on_hand'],
                'added' => $result['added'],
                'message' => bakery_t('baker_stock.received_ok'),
            ];
        } elseif ($action === 'ingredient_stock_out') {
            $result = bakery_ingredient_stock_mark_out($db, $ingredientId, $userId);
            $payload = [
                'ok' => true,
                'quantity_on_hand' => 0,
                'message' => bakery_t('baker_stock.out_ok'),
            ];
        } else {
            throw new InvalidArgumentException(bakery_t('baker_stock.error_save'));
        }
    } catch (Throwable $e) {
        $message = ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)
            ? $e->getMessage()
            : bakery_t('baker_stock.error_save');
        if ($wantsJson) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $message]);
            exit;
        }
        throw ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)
            ? $e
            : new RuntimeException($message);
    }

    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload);
        exit;
    }
    $date = (string)($_POST['date'] ?? date('Y-m-d'));
    header('Location: ' . BASE_URL . 'baker_day.php?' . http_build_query(['stage' => 'inventory', 'date' => $date]));
    exit;
}
