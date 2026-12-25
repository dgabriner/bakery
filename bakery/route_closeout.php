<?php
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/product_inventory.php';
require_once 'includes/operational_timeline.php';
require_once 'includes/operational_exceptions.php';
require_once 'includes/route_summary.php';

$selectedDate = $_GET['date'] ?? $_POST['delivery_date'] ?? date('Y-m-d');
try {
    $selectedDate = bakery_inventory_validate_date((string)$selectedDate);
} catch (Throwable $e) {
    $selectedDate = date('Y-m-d');
}

$focusDriverId = (int)($_GET['driver_id'] ?? $_POST['driver_id'] ?? 0);
$attentionOpen = (string)($_GET['attention'] ?? '') === 'open';
$returnTarget = bakery_ops_return_resolve($_GET['return'] ?? null, $selectedDate);
$attentionLabel = $attentionOpen ? bakery_t('closeout.attention_label') : '';
$notice = '';
$error = '';

$currentUser = function_exists('bakery_current_user') ? bakery_current_user() : null;
$isDriverOnly = $currentUser && bakery_is_driver_route_role($currentUser['role_slug'] ?? '');
$driverScopedId = 0;
if ($isDriverOnly) {
    // Only the account's own route identity. The remembered-driver cookie is a
    // UI preference the browser sets, so it never names whose load this is.
    $driverScopedId = bakery_route_worker_driver_id($db, $currentUser, $selectedDate);
    if ($driverScopedId > 0) {
        $focusDriverId = $driverScopedId;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $postDriverId = (int)($_POST['driver_id'] ?? 0);
    $returnToDriver = (string)($_POST['return'] ?? '') === 'driver';
    try {
        if ($isDriverOnly) {
            if ($driverScopedId <= 0 || ($postDriverId > 0 && $postDriverId !== $driverScopedId)) {
                throw new RuntimeException(bakery_t('driver.closeout_own_route'));
            }
            $postDriverId = $driverScopedId;
        }
        if (!bakery_inventory_closeout_ready($db)) {
            throw new RuntimeException('Route closeout is not installed. Run the database migrations first.');
        }
        if ($action === 'close_route') {
            $rawLines = $_POST['line'] ?? [];
            if (!is_array($rawLines)) {
                $rawLines = [];
            }
            $lines = [];
            foreach ($rawLines as $productId => $vals) {
                if (!is_array($vals)) {
                    continue;
                }
                $lines[(int)$productId] = [
                    'returned' => $vals['returned'] ?? 0,
                    'wasted' => $vals['wasted'] ?? 0,
                ];
            }
            bakery_inventory_reconcile_driver_load(
                $db,
                $selectedDate,
                $postDriverId,
                $lines,
                trim((string)($_POST['notes'] ?? '')),
                $isDriverOnly && (string)($_POST['confirm_open_stops'] ?? '') === '1'
            );
            if ($returnToDriver) {
                $dest = (defined('BASE_URL') ? BASE_URL : '') . 'driver.php?' . http_build_query([
                    'date' => $selectedDate,
                    'closeout' => '1',
                    'notice' => bakery_t('driver.closeout_saved'),
                ]);
                header('Location: ' . $dest);
                exit;
            }
            $returnKey = trim((string)($_POST['return'] ?? $_GET['return'] ?? ''));
            if ($returnKey === 'manager' && empty($_POST['stay'])) {
                $dest = (defined('BASE_URL') ? BASE_URL : '') . 'manager.php?date=' . rawurlencode($selectedDate) . '&view=routes';
                header('Location: ' . $dest);
                exit;
            }
            $notice = bakery_t('closeout.notice_closed');
            $focusDriverId = $postDriverId;
        } elseif ($action === 'reopen_route') {
            require_once __DIR__ . '/includes/driver_route_control.php';
            if ($isDriverOnly) {
                bakery_driver_route_control_reopen($db, $selectedDate, (string)($_POST['confirm_reopen'] ?? ''));
                $postDriverId = $driverScopedId;
            } else {
                bakery_inventory_reopen_driver_closeout($db, $selectedDate, $postDriverId);
                bakery_driver_route_control_log(
                    $db,
                    'driver_route_reopened',
                    'Manager reopened a route closeout',
                    $selectedDate,
                    $postDriverId,
                    ['status' => 'reconciled'],
                    ['status' => 'loaded']
                );
            }
            if ($returnToDriver) {
                $dest = (defined('BASE_URL') ? BASE_URL : '') . 'driver.php?' . http_build_query([
                    'date' => $selectedDate,
                    'closeout' => '1',
                    'notice' => bakery_t('driver.reopen_done'),
                ]);
                header('Location: ' . $dest);
                exit;
            }
            $notice = bakery_t('closeout.notice_reopened');
            $focusDriverId = $postDriverId;
        }
    } catch (Throwable $e) {
        if ($returnToDriver) {
            $dest = (defined('BASE_URL') ? BASE_URL : '') . 'driver.php?' . http_build_query([
                'date' => $selectedDate,
                'closeout' => '1',
                'closeout_error' => $e->getMessage(),
            ]);
            header('Location: ' . $dest);
            exit;
        }
        $error = $e->getMessage();
        $focusDriverId = $postDriverId > 0 ? $postDriverId : $focusDriverId;
    }
}

$inventoryReady = bakery_inventory_ready($db);
$closeoutReady = bakery_inventory_closeout_ready($db);
$board = ($inventoryReady && $closeoutReady)
    ? bakery_inventory_closeout_board($db, $selectedDate)
    : [];

if ($isDriverOnly) {
    // A driver sees only their own route; with no linked driver, none.
    $board = array_values(array_filter($board, static function ($row) use ($driverScopedId) {
        return (int)$row['driver_id'] === $driverScopedId;
    }));
}

if ($attentionOpen) {
    $board = array_values(array_filter($board, static function ($row) {
        return !empty($row['needs_closeout']);
    }));
}

$stats = [
    'open' => 0,
    'closed' => 0,
    'drivers' => count($board),
];
foreach ($board as $row) {
    if (!empty($row['is_reconciled'])) {
        $stats['closed']++;
    } elseif (!empty($row['needs_closeout'])) {
        $stats['open']++;
    }
}

$page_title = bakery_t('page.route_closeout');
require_once 'includes/header.php';
require_once 'includes/nav.php';
// The Today → Routes pointer is for managers and Full Admin. Driver Manager
// mode sends closeout here on purpose, and drivers close from My Route.
$showManagerHint = (function_exists('bakery_user_has_role') && bakery_user_has_role(['manager']))
    || (function_exists('bakery_admin_workspace_mode') && bakery_admin_workspace_mode_is_admin() && bakery_admin_workspace_mode() === 'full');
// "Thursday, Dec 24" in English, "Jueves 24 de diciembre" in Spanish.
$closeoutDay = new DateTimeImmutable($selectedDate);
if (function_exists('bakery_locale') && bakery_locale() === 'es') {
    $closeoutDayLabel = bakery_localized_date_label($closeoutDay, false, true);
    $closeoutDayLabel = function_exists('mb_strtoupper')
        ? mb_strtoupper(mb_substr($closeoutDayLabel, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($closeoutDayLabel, 1, null, 'UTF-8')
        : ucfirst($closeoutDayLabel);
} else {
    $closeoutDayLabel = $closeoutDay->format('l, M j');
}
?>
<?php if ($showManagerHint): ?>
<p class="manager-desktop-only-hint"><?php bakery_te('manager_phone.desktop_use_manager'); ?>
  <a href="<?php echo htmlspecialchars((defined('BASE_URL') ? BASE_URL : '') . 'manager.php?date=' . rawurlencode($selectedDate) . '&view=routes', ENT_QUOTES, 'UTF-8'); ?>"><?php bakery_te('nav.manager_today'); ?></a>
</p>
<?php endif; ?>
<main class="closeout-page container">
    <?php echo bakery_ops_render_return_banner($returnTarget, $attentionLabel); ?>
    <div class="closeout-heading">
        <div>
            <h1><?php bakery_te('page.route_closeout'); ?></h1>
            <p><?php bakery_te('closeout.lead'); ?></p>
        </div>
        <div class="closeout-heading-actions">
            <a class="btn btn-outline" href="driver_load.php?date=<?php echo urlencode($selectedDate); ?>"><?php bakery_te('closeout.pickup_loads'); ?></a>
            <a class="btn btn-outline" href="daily_run.php?date=<?php echo urlencode($selectedDate); ?>#deliver"><?php bakery_te('closeout.daily_run'); ?></a>
        </div>
    </div>

    <?php if ($notice): ?><div class="closeout-notice success"><?php echo htmlspecialchars($notice); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="closeout-notice error"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

    <form method="get" class="closeout-selector">
        <label><?php bakery_te('closeout.operating_date'); ?>
            <input type="date" name="date" value="<?php echo htmlspecialchars($selectedDate); ?>">
        </label>
        <?php if (!$isDriverOnly): ?>
        <label><?php bakery_te('closeout.driver'); ?>
            <select name="driver_id">
                <option value="0"><?php bakery_te('closeout.all_drivers'); ?></option>
                <?php foreach ($board as $row): ?>
                    <option value="<?php echo (int)$row['driver_id']; ?>" <?php echo $focusDriverId === (int)$row['driver_id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($row['driver_name']); ?>
                        <?php echo !empty($row['is_reconciled']) ? ' ' . htmlspecialchars(bakery_t('closeout.option_closed')) : (!empty($row['needs_closeout']) ? ' ' . htmlspecialchars(bakery_t('closeout.option_open')) : ''); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="closeout-check">
            <input type="checkbox" name="attention" value="open" <?php echo $attentionOpen ? 'checked' : ''; ?>>
            <?php bakery_te('closeout.open_routes'); ?>
        </label>
        <?php endif; ?>
        <?php if ($returnTarget): ?>
            <input type="hidden" name="return" value="<?php echo htmlspecialchars($returnTarget['key']); ?>">
        <?php endif; ?>
        <button class="btn btn-outline" type="submit"><?php bakery_te('closeout.view'); ?></button>
    </form>

    <?php if (!$inventoryReady): ?>
        <div class="closeout-notice error"><?php bakery_te('closeout.inventory_unavailable'); ?></div>
    <?php elseif (!$closeoutReady): ?>
        <div class="closeout-notice error"><?php bakery_te('closeout.not_installed'); ?></div>
    <?php else: ?>
        <div class="closeout-day-summary">
            <div class="closeout-day-summary-main">
                <strong><?php echo htmlspecialchars($closeoutDayLabel); ?></strong>
                <span><?php bakery_te('closeout.summary'); ?></span>
            </div>
            <div class="closeout-day-pills">
                <span class="closeout-pill"><?php echo htmlspecialchars(bakery_t_count('closeout.conductor_count_one', 'closeout.conductor_count_many', (int)$stats['drivers'])); ?></span>
                <span class="closeout-pill open"><?php echo htmlspecialchars(bakery_t_count('closeout.open_count_one', 'closeout.open_count', (int)$stats['open'])); ?></span>
                <span class="closeout-pill closed"><?php echo htmlspecialchars(bakery_t_count('closeout.closed_count_one', 'closeout.closed_count', (int)$stats['closed'])); ?></span>
            </div>
        </div>

        <?php
        $shown = 0;
        foreach ($board as $sheet):
            $driverId = (int)$sheet['driver_id'];
            if ($focusDriverId > 0 && $driverId !== $focusDriverId) {
                continue;
            }
            $shown++;
            $lines = bakery_inventory_closeout_lines($db, $selectedDate, $driverId);
            $isClosed = !empty($sheet['is_reconciled']);
            $openStops = (int)$sheet['open_stops'];
            $hasLoad = !empty($sheet['load_id']);
            $hasShortLoad = false;
            foreach ($lines as $lineCheck) {
                $checkDelivered = (int)$lineCheck['delivered_quantity'];
                $checkCredits = (int)($lineCheck['credits_quantity'] ?? 0);
                if ((int)$lineCheck['loaded_quantity'] < ($checkDelivered + $checkCredits)) {
                    $hasShortLoad = true;
                    break;
                }
            }
            $canClose = !$isClosed && $hasLoad && $openStops === 0 && $lines !== [] && !$hasShortLoad;
            $statusKey = $isClosed ? 'closed' : ($openStops > 0 ? 'in_progress' : (!empty($sheet['needs_closeout']) ? 'open' : 'idle'));
            $statusLabel = bakery_t('closeout.status_' . $statusKey);
        ?>
        <section class="closeout-driver" id="driver-<?php echo $driverId; ?>">
            <div class="closeout-driver-head">
                <div class="closeout-driver-title">
                    <h2><?php echo htmlspecialchars($sheet['driver_name']); ?></h2>
                    <span class="closeout-ready closeout-ready-<?php echo htmlspecialchars($statusKey); ?>"><?php echo htmlspecialchars($statusLabel); ?></span>
                </div>
                <div class="closeout-driver-meta">
                    <span><?php echo htmlspecialchars(bakery_t_count('closeout.stops_one', 'closeout.stops_many', (int)$sheet['stop_count'])); ?></span>
                    <span><?php echo htmlspecialchars(bakery_t_count('closeout.delivered_one', 'closeout.delivered_many', (int)$sheet['delivered_stops'])); ?></span>
                    <?php
                    $closeoutProofStops = bakery_route_closeout_stops($db, $selectedDate, $driverId);
                    $closeoutProof = bakery_stop_proof_report_counts($closeoutProofStops);
                    ?>
                    <span><?php echo htmlspecialchars(bakery_t('driver_reports.proof_tally', [
                        'after' => (int)$closeoutProof['after'],
                        'arrival' => (int)$closeoutProof['arrival_only'],
                        'none' => (int)$closeoutProof['none'],
                    ])); ?></span>
                    <?php if ($openStops > 0): ?>
                        <span class="closeout-meta-warn"><?php echo htmlspecialchars(bakery_t_count('closeout.still_open_one', 'closeout.still_open_many', $openStops)); ?></span>
                    <?php endif; ?>
                    <?php if ((int)$sheet['failed_stops'] > 0): ?>
                        <span class="closeout-meta-warn"><?php echo htmlspecialchars(bakery_t_count('closeout.failed_one', 'closeout.failed_many', (int)$sheet['failed_stops'])); ?></span>
                    <?php endif; ?>
                    <span><?php echo htmlspecialchars(bakery_t((int)$sheet['loaded_units'] === 1 ? 'closeout.loaded_units_one' : 'closeout.loaded_units_many', ['count' => number_format((int)$sheet['loaded_units'])])); ?></span>
                </div>
            </div>

            <?php
            $closeoutStops = bakery_route_closeout_stops($db, $selectedDate, $driverId);
            $closeoutPhotoKeys = [
                'pod' => 'closeout.photo_pod',
                'arrival_only' => 'closeout.photo_arrival_only',
                'arrival' => 'closeout.photo_arrival',
                'none' => 'closeout.photo_none',
            ];
            ?>
            <section class="closeout-stops" aria-label="<?php echo htmlspecialchars(bakery_t('closeout.stops_heading'), ENT_QUOTES, 'UTF-8'); ?>">
                <h3><?php bakery_te('closeout.stops_heading'); ?></h3>
                <?php if ($closeoutStops === []): ?>
                    <p class="closeout-stops-empty"><?php bakery_te('closeout.no_stops'); ?></p>
                <?php else: ?>
                    <ol class="closeout-stop-list">
                        <?php foreach ($closeoutStops as $stop):
                            $photoStatus = (string)($stop['photo_status'] ?? 'none');
                            $photoKey = $closeoutPhotoKeys[$photoStatus] ?? 'closeout.photo_none';
                        ?>
                        <li class="closeout-stop closeout-stop--<?php echo htmlspecialchars($photoStatus, ENT_QUOTES, 'UTF-8'); ?>">
                            <span class="closeout-stop-order">#<?php echo (int)$stop['route_order']; ?></span>
                            <span class="closeout-stop-name"><?php echo htmlspecialchars((string)$stop['customer_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <span class="closeout-stop-delivery"><?php bakery_te(bakery_route_summary_status_key((string)$stop['delivery_status'])); ?></span>
                            <span class="closeout-stop-photo"><?php bakery_te($photoKey); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </section>

            <div class="manager-desktop-only">
            <?php if (!$hasLoad): ?>
                <div class="closeout-empty-inline">
                    <?php bakery_te('closeout.conductor_no_load'); ?>
                    <a href="driver_load.php?date=<?php echo urlencode($selectedDate); ?>&amp;driver_id=<?php echo $driverId; ?>"><?php bakery_te('closeout.save_load'); ?></a>
                </div>
            <?php elseif ($lines === []): ?>
                <div class="closeout-empty-inline"><?php bakery_te('closeout.no_lines'); ?></div>
            <?php else: ?>
                <form method="post" class="closeout-sheet">
                    <?php echo function_exists('bakery_csrf_field') ? bakery_csrf_field() : ''; ?>
                    <input type="hidden" name="delivery_date" value="<?php echo htmlspecialchars($selectedDate); ?>">
                    <input type="hidden" name="driver_id" value="<?php echo $driverId; ?>">
                    <?php if ($returnTarget): ?>
                        <input type="hidden" name="return" value="<?php echo htmlspecialchars($returnTarget['key']); ?>">
                    <?php endif; ?>

                    <div class="closeout-table-wrap">
                        <table class="closeout-table">
                            <thead>
                                <tr>
                                    <th><?php bakery_te('route_manager.col_product'); ?></th>
                                    <th><?php bakery_te('manager_phone.closeout_loaded'); ?></th>
                                    <th><?php bakery_te('manager_phone.closeout_delivered'); ?></th>
                                    <th><?php bakery_te('closeout.door_credits'); ?></th>
                                    <th><?php bakery_te('manager_phone.closeout_returned'); ?></th>
                                    <th><?php bakery_te('manager_phone.closeout_waste'); ?></th>
                                    <th><?php bakery_te('manager_phone.closeout_balance'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($lines as $line):
                                $pid = (int)$line['product_id'];
                                $loaded = (int)$line['loaded_quantity'];
                                $delivered = (int)$line['delivered_quantity'];
                                $credits = (int)($line['credits_quantity'] ?? 0);
                                $returned = (int)$line['returned_quantity'];
                                $wasted = (int)$line['wasted_quantity'];
                                $balance = $loaded - $delivered - $credits - $returned - $wasted;
                                $shortLoaded = $loaded < ($delivered + $credits);
                            ?>
                                <tr data-closeout-row
                                    data-loaded="<?php echo $loaded; ?>"
                                    data-delivered="<?php echo $delivered; ?>"
                                    data-credits="<?php echo $credits; ?>"
                                    class="<?php echo $shortLoaded ? 'is-short' : ''; ?>">
                                    <td>
                                        <strong><?php echo htmlspecialchars($line['product_name']); ?></strong>
                                        <?php if ($shortLoaded && !$isClosed): ?>
                                            <div class="closeout-line-warn"><?php bakery_te('closeout.delivered_exceeds'); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo number_format($loaded); ?></td>
                                    <td><?php echo number_format($delivered); ?></td>
                                    <td><?php echo number_format($credits); ?></td>
                                    <td>
                                        <?php if ($isClosed || $shortLoaded): ?>
                                            <?php echo number_format($returned); ?>
                                        <?php else: ?>
                                            <input type="number" min="0" step="1" inputmode="numeric"
                                                   name="line[<?php echo $pid; ?>][returned]"
                                                   value="<?php echo $returned; ?>"
                                                   data-returned
                                                   aria-label="<?php echo htmlspecialchars(bakery_t('manager_phone.closeout_returned') . ' ' . $line['product_name']); ?>">
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isClosed || $shortLoaded): ?>
                                            <?php echo number_format($wasted); ?>
                                        <?php else: ?>
                                            <input type="number" min="0" step="1" inputmode="numeric"
                                                   name="line[<?php echo $pid; ?>][wasted]"
                                                   value="<?php echo $wasted; ?>"
                                                   data-wasted
                                                   aria-label="<?php echo htmlspecialchars(bakery_t('manager_phone.closeout_waste') . ' ' . $line['product_name']); ?>">
                                        <?php endif; ?>
                                    </td>
                                    <td data-balance class="<?php echo $balance === 0 ? 'is-ok' : 'is-bad'; ?>">
                                        <?php echo $balance; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <p class="closeout-help">
                        <?php bakery_te('closeout.balance_help'); ?>
                    </p>

                    <?php if (!$isClosed): ?>
                        <label class="closeout-notes"><?php bakery_te('closeout.note_label'); ?>
                            <input name="notes" maxlength="500" placeholder="<?php bakery_te('closeout.note_placeholder'); ?>">
                        </label>
                        <div class="closeout-submit-row">
                            <button class="btn btn-success" type="submit" name="action" value="close_route"
                                <?php echo $canClose ? '' : 'disabled'; ?>>
                                <?php bakery_te('closeout.close_route'); ?>
                            </button>
                            <?php if ($openStops > 0): ?>
                                <span class="closeout-submit-help"><?php bakery_te('closeout.finish_open'); ?></span>
                            <?php elseif (!$canClose): ?>
                                <span class="closeout-submit-help"><?php bakery_te('closeout.nothing_to_close'); ?></span>
                            <?php else: ?>
                                <span class="closeout-submit-help"><?php bakery_te('closeout.close_help'); ?></span>
                            <?php endif; ?>
                        </div>
                    <?php elseif (!$isDriverOnly): ?>
                        <div class="closeout-submit-row">
                            <button class="btn btn-outline" type="submit" name="action" value="reopen_route"
                                    onclick="return confirm(<?php echo htmlspecialchars(json_encode(bakery_t('closeout.reopen_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>);">
                                <?php bakery_te('closeout.reopen'); ?>
                            </button>
                        </div>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>

        <?php if ($shown === 0): ?>
            <div class="closeout-empty"><?php bakery_te('closeout.no_conductors_for_date'); ?></div>
        <?php endif; ?>
    <?php endif; ?>
</main>
<style>
.manager-desktop-only-hint{display:none}
@media(max-width:720px){.manager-desktop-only-hint{display:block;margin:.75rem .75rem 0;padding:.85rem 1rem;border-radius:12px;background:#fff8de;border:1px solid #f0d7a3;color:#6b4735;font-weight:650}.manager-desktop-only-hint a{display:flex;align-items:center;width:-webkit-fit-content;width:fit-content;min-height:44px;font-weight:750}}
.closeout-page{--ink:var(--sf-text,#3f291f);--muted:var(--sf-text-muted,#76695d);--line:var(--sf-border,#e8dcc6);--bg:var(--sf-bg,#f9f6f0);--ok:var(--sf-success,#1f6a42);--warn:var(--sf-warning,#a04c15);--bad:var(--sf-danger,#962d24);margin-bottom:40px}
.closeout-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin:24px 0 14px}
.closeout-heading h1{margin:0;color:var(--ink)}
.closeout-heading p,.closeout-help,.closeout-submit-help{color:var(--muted);margin:6px 0 0;line-height:1.45}
.closeout-heading-actions{display:flex;gap:8px;flex-wrap:wrap}
.closeout-selector{display:flex;gap:10px;align-items:end;flex-wrap:wrap;padding:14px;background:var(--bg);border-radius:8px;border:1px solid var(--line)}
.closeout-selector label,.closeout-notes{display:flex;flex-direction:column;gap:5px;font-weight:600;color:var(--ink)}
.closeout-selector input,.closeout-selector select,.closeout-notes input,.closeout-table input{padding:8px;border:1px solid #d7d1cb;border-radius:5px;font:inherit}
.closeout-check{flex-direction:row!important;align-items:center;gap:8px!important;font-weight:600}
.closeout-day-summary{display:flex;justify-content:space-between;gap:14px;flex-wrap:wrap;align-items:center;margin:16px 0 8px;padding:12px 14px;background:linear-gradient(135deg,#ebf7f0,#f5fbf7);border-left:4px solid #2e7c53;border-radius:0 8px 8px 0}
.closeout-day-summary-main{display:flex;flex-direction:column;gap:2px}
.closeout-day-pills{display:flex;gap:8px;flex-wrap:wrap}
.closeout-pill{display:inline-flex;align-items:center;padding:4px 10px;border-radius:999px;font-size:.86rem;font-weight:700;background:#fff;border:1px solid var(--line)}
.closeout-pill.open{color:var(--warn);border-color:#efd7a8;background:#fff8da}
.closeout-pill.closed{color:var(--ok);border-color:#b6e0c9;background:#e6f5ed}
.closeout-driver{margin:0 0 22px;padding:16px;border:1px solid var(--line);border-radius:10px;background:#fff}
.closeout-driver-title{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.closeout-driver-title h2{margin:0;font-size:1.35rem;color:var(--ink)}
.closeout-ready{display:inline-flex;align-items:center;padding:3px 10px;border-radius:999px;font-size:.8rem;font-weight:800;letter-spacing:.02em;text-transform:uppercase}
.closeout-ready-closed{background:#e6f5ed;color:var(--ok)}
.closeout-ready-open{background:#fff8da;color:var(--warn)}
.closeout-ready-in_progress{background:#e6f4ff;color:#274660}
.closeout-ready-idle{background:#f5efe5;color:#6e6156}
.closeout-driver-meta{display:flex;flex-wrap:wrap;gap:12px;margin-top:8px;color:var(--muted);font-size:.95rem}
.closeout-meta-warn{color:var(--warn);font-weight:700}
.closeout-table-wrap{overflow-x:auto;margin:12px 0}
.closeout-table{width:100%;border-collapse:collapse;min-width:560px}
.closeout-table th,.closeout-table td{padding:10px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}
.closeout-table th{font-size:.78rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.closeout-table input{width:88px}
.closeout-table td[data-balance]{font-weight:800}
.closeout-table td[data-balance].is-ok{color:var(--ok)}
.closeout-table td[data-balance].is-bad{color:var(--bad)}
.closeout-table tr.is-short{background:#fff8f8}
.closeout-line-warn{margin-top:4px;color:var(--bad);font-size:.85rem;font-weight:600}
.closeout-notes{max-width:640px;margin:12px 0}
.closeout-submit-row{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:8px}
.closeout-notice{padding:11px 14px;border-radius:6px;margin:12px 0}
.closeout-notice.success{background:#e6f5ed;color:#1d653e}
.closeout-notice.error{background:#fdeceb;color:#962d24}
.closeout-empty,.closeout-empty-inline{padding:18px;background:var(--bg);border-radius:8px;color:var(--muted)}
.closeout-stops{margin:12px 0 4px}
.closeout-stops h3{margin:0 0 8px;font-size:1rem;color:var(--ink)}
.closeout-stops-empty{margin:0;color:var(--muted)}
.closeout-stop-list{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.closeout-stop{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:2px 10px;align-items:center;padding:10px 12px;border:1px solid var(--line);border-radius:8px;background:var(--bg)}
.closeout-stop-order{font-weight:800;color:var(--muted)}
.closeout-stop-name{font-weight:700;color:var(--ink)}
.closeout-stop-delivery{grid-column:2;color:var(--muted);font-size:.85rem}
.closeout-stop-photo{grid-column:3;grid-row:1 / span 2;justify-self:end;padding:3px 8px;border-radius:999px;font-size:.78rem;font-weight:800;background:#f5efe5;color:#6e6156}
.closeout-stop--pod .closeout-stop-photo{background:#e6f5ed;color:var(--ok)}
.closeout-stop--arrival_only .closeout-stop-photo{background:#eef8f2;color:#1f6540}
@media(max-width:820px){
    .closeout-heading{flex-direction:column}
    .closeout-heading-actions .btn{width:100%;text-align:center}
    .closeout-stop{grid-template-columns:auto minmax(0,1fr)}
    .closeout-stop-photo{grid-column:1 / -1;grid-row:auto;justify-self:start}
}
</style>
<script>
(function () {
    function refreshRow(row) {
        var loaded = parseInt(row.getAttribute('data-loaded') || '0', 10) || 0;
        var delivered = parseInt(row.getAttribute('data-delivered') || '0', 10) || 0;
        var credits = parseInt(row.getAttribute('data-credits') || '0', 10) || 0;
        var returnedInput = row.querySelector('[data-returned]');
        var wastedInput = row.querySelector('[data-wasted]');
        if (!returnedInput || !wastedInput) return;
        var returned = parseInt(returnedInput.value || '0', 10);
        var wasted = parseInt(wastedInput.value || '0', 10);
        if (isNaN(returned)) returned = 0;
        if (isNaN(wasted)) wasted = 0;
        var balance = loaded - delivered - credits - returned - wasted;
        var cell = row.querySelector('[data-balance]');
        if (!cell) return;
        cell.textContent = String(balance);
        cell.classList.toggle('is-ok', balance === 0);
        cell.classList.toggle('is-bad', balance !== 0);
    }
    document.querySelectorAll('[data-closeout-row]').forEach(function (row) {
        row.querySelectorAll('input').forEach(function (input) {
            input.addEventListener('input', function () { refreshRow(row); });
        });
        refreshRow(row);
    });
})();
</script>
<?php require_once 'includes/footer.php'; ?>
