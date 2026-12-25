<?php
/** Route Analysis -- photo-timed route review for a driver and day. */
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';

$user = bakery_current_user();
if ($user && bakery_is_driver_route_role($user['role_slug'] ?? '')) {
    header('Location: ' . BASE_URL . 'driver.php');
    exit;
}

$page_title = bakery_t('route_analysis.title');
$today = date('Y-m-d');
$dateRaw = (string)($_GET['date'] ?? $today);
$dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw);
$selectedDate = ($dateObject && $dateObject->format('Y-m-d') === $dateRaw) ? $dateRaw : $today;
$flash = null;
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        bakery_require_csrf();
        if ((string)($_POST['action'] ?? '') !== 'update_default_time') {
            throw new RuntimeException('Unknown route analysis action.');
        }
        $postDate = (string)($_POST['date'] ?? $selectedDate);
        $postDriverId = max(0, (int)($_POST['driver_id'] ?? 0));
        $customerId = max(0, (int)($_POST['customer_id'] ?? 0));
        $minutes = max(0, (int)($_POST['delivery_time'] ?? 0));
        if ($customerId < 1 || $minutes < 1 || $minutes > 120) {
            throw new RuntimeException(bakery_t('route_analysis.time_range'));
        }
        $stmt = $db->prepare('UPDATE customers SET delivery_time = ? WHERE id = ?');
        $stmt->execute([$minutes, $customerId]);
        $flash = bakery_t('route_analysis.time_saved');
        $selectedDate = $postDate;
        $_GET['driver_id'] = $postDriverId;
    } catch (Throwable $e) {
        $flashType = 'danger';
        $flash = $e->getMessage();
    }
}

$driverStmt = $db->prepare("SELECT DISTINCT d.id, d.name
    FROM daily_order_assignments doa JOIN drivers d ON d.id = doa.driver_id
    WHERE doa.delivery_date = ? ORDER BY d.name");
$driverStmt->execute([$selectedDate]);
$drivers = $driverStmt->fetchAll(PDO::FETCH_ASSOC);
$driverIds = array_map(static fn($driver) => (int)$driver['id'], $drivers);
$requestedDriverId = max(0, (int)($_GET['driver_id'] ?? 0));
$selectedDriverId = in_array($requestedDriverId, $driverIds, true) ? $requestedDriverId : (int)($driverIds[0] ?? 0);
$stops = [];
$photoTimesByCustomer = [];
$photosAvailable = table_exists($db, 'driver_photos');

if ($selectedDriverId > 0) {
    $stopStmt = $db->prepare("SELECT doa.route_order, doa.delivery_status, doa.actual_delivery_time,
            c.id AS customer_id, c.name AS customer_name, c.zone, c.delivery_time AS default_minutes
        FROM daily_order_assignments doa
        JOIN daily_orders daily_order ON daily_order.id = doa.daily_order_id
        JOIN customers c ON c.id = daily_order.customer_id
        WHERE doa.delivery_date = ? AND doa.driver_id = ?
        ORDER BY COALESCE(doa.route_order, 9999), c.name");
    $stopStmt->execute([$selectedDate, $selectedDriverId]);
    $stops = $stopStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($photosAvailable) {
        $photoStmt = $db->prepare("SELECT customer_id, created_at, photo_type FROM driver_photos
            WHERE driver_id = ? AND delivery_date = ? AND customer_id IS NOT NULL
            ORDER BY customer_id, created_at, id");
        $photoStmt->execute([$selectedDriverId, $selectedDate]);
        foreach ($photoStmt->fetchAll(PDO::FETCH_ASSOC) as $photo) {
            $photoTimesByCustomer[(int)$photo['customer_id']][] = $photo;
        }
    }
}

function route_analysis_minutes_between(?string $start, ?string $end): ?int {
    if (!$start || !$end) return null;
    try {
        $startAt = new DateTimeImmutable($start);
        $endAt = new DateTimeImmutable($end);
        if ($endAt < $startAt) return null;
        return (int)round(($endAt->getTimestamp() - $startAt->getTimestamp()) / 60);
    } catch (Throwable $e) {
        return null;
    }
}
function route_analysis_datetime(?string $time): string {
    return $time ? bakery_locale_time(strtotime($time)) : '-';
}

$stats = ['stops' => count($stops), 'completed' => 0, 'timed_total' => 0, 'timed_count' => 0, 'second_photo_count' => 0];
foreach ($stops as &$stop) {
    $times = $photoTimesByCustomer[(int)$stop['customer_id']] ?? [];
    $stop['first_photo_at'] = $times[0]['created_at'] ?? null;
    $stop['second_photo_at'] = $times[1]['created_at'] ?? null;
    $stop['first_photo_type'] = $times[0]['photo_type'] ?? null;
    $stop['second_photo_type'] = $times[1]['photo_type'] ?? null;
    $stop['photo_count'] = count($times);
    $stop['load_minutes'] = route_analysis_minutes_between($stop['first_photo_at'], $stop['second_photo_at']);
    if ($stop['delivery_status'] === 'delivered') $stats['completed']++;
    if ($stop['second_photo_at']) $stats['second_photo_count']++;
    if ($stop['load_minutes'] !== null) {
        $stats['timed_total'] += $stop['load_minutes'];
        $stats['timed_count']++;
    }
}
unset($stop);
$avgLoad = $stats['timed_count'] ? (int)round($stats['timed_total'] / $stats['timed_count']) : null;
$selectedDriverName = '';
foreach ($drivers as $driver) if ((int)$driver['id'] === $selectedDriverId) $selectedDriverName = $driver['name'];
$minutesLabel = static function (int $minutes): string {
    return bakery_t('route_analysis.minutes', ['count' => $minutes]);
};
// "Thursday, December 24, 2026" in English, "Jueves 24 de diciembre de 2026" in Spanish.
$selectedDay = new DateTimeImmutable($selectedDate);
if (function_exists('bakery_locale') && bakery_locale() === 'es') {
    $selectedDayLabel = bakery_localized_date_label($selectedDay, true, true);
    $selectedDayLabel = function_exists('mb_strtoupper')
        ? mb_strtoupper(mb_substr($selectedDayLabel, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($selectedDayLabel, 1, null, 'UTF-8')
        : ucfirst($selectedDayLabel);
} else {
    $selectedDayLabel = $selectedDay->format('l, F j, Y');
}

require_once 'includes/header.php';
require_once 'includes/nav.php';
?>
<link rel="stylesheet" href="<?php echo bakery_asset_href('css/route_analysis.css'); ?>">
<main class="route-analysis">
  <header class="ra-header">
    <div><p class="ra-eyebrow"><?php bakery_te('route_analysis.eyebrow'); ?></p><h1><?php bakery_te('route_analysis.title'); ?></h1><p><?php bakery_te('route_analysis.lead'); ?></p></div>
    <form class="ra-filter" method="get" action="">
      <label><span><?php bakery_te('common.date'); ?></span><input type="date" name="date" value="<?php echo htmlspecialchars($selectedDate); ?>"></label>
      <label><span><?php bakery_te('route_health.col_driver'); ?></span><select name="driver_id"<?php echo $drivers ? '' : ' disabled'; ?>><?php foreach ($drivers as $driver): ?><option value="<?php echo (int)$driver['id']; ?>"<?php echo (int)$driver['id'] === $selectedDriverId ? ' selected' : ''; ?>><?php echo htmlspecialchars($driver['name']); ?></option><?php endforeach; ?></select></label>
      <button type="submit"><?php bakery_te('route_analysis.view_route'); ?></button>
    </form>
  </header>
  <?php if ($flash): ?><div class="ra-alert ra-alert--<?php echo $flashType; ?>" role="alert"><?php echo htmlspecialchars($flash); ?></div><?php endif; ?>
  <?php if (!$drivers): ?>
    <section class="ra-empty"><h2><?php bakery_te('route_analysis.empty_title'); ?></h2><p><?php bakery_te('route_analysis.empty_body'); ?></p></section>
  <?php else: ?>
    <section class="ra-context" aria-label="<?php bakery_te('route_analysis.context_label'); ?>"><strong><?php echo htmlspecialchars($selectedDriverName); ?></strong><span><?php echo htmlspecialchars($selectedDayLabel); ?></span><span><?php echo htmlspecialchars(bakery_t_count('route_analysis.planned_one', 'route_analysis.planned_many', (int)$stats['stops'])); ?></span></section>
    <section class="ra-summary" aria-label="<?php bakery_te('route_analysis.summary_label'); ?>">
      <div><span><?php bakery_te('route_analysis.completed'); ?></span><strong><?php echo $stats['completed']; ?>/<?php echo $stats['stops']; ?></strong><small><?php bakery_te('route_analysis.completed_help'); ?></small></div>
      <div><span><?php bakery_te('route_analysis.avg_load'); ?></span><strong><?php echo $avgLoad !== null ? htmlspecialchars($minutesLabel($avgLoad)) : '-'; ?></strong><small><?php bakery_te('route_analysis.avg_load_help'); ?></small></div>
      <div><span><?php bakery_te('route_analysis.timed'); ?></span><strong><?php echo $stats['timed_count']; ?>/<?php echo $stats['stops']; ?></strong><small><?php bakery_te('route_analysis.timed_help'); ?></small></div>
      <div><span><?php bakery_te('route_analysis.need_second'); ?></span><strong><?php echo max(0, $stats['stops'] - $stats['second_photo_count']); ?></strong><small><?php bakery_te('route_analysis.need_second_help'); ?></small></div>
    </section>
    <?php if (!$photosAvailable): ?><div class="ra-note"><?php bakery_te('route_analysis.no_photo_table'); ?></div>
    <?php elseif ($stats['timed_count'] === 0): ?><div class="ra-note"><?php bakery_te('route_analysis.no_pairs'); ?></div><?php endif; ?>
    <section class="ra-section">
      <div class="ra-section-head"><div><p class="ra-eyebrow"><?php bakery_te('route_analysis.replay_eyebrow'); ?></p><h2><?php bakery_te('route_analysis.replay_title'); ?></h2></div><p><?php bakery_te('route_analysis.replay_help'); ?></p></div>
      <div class="ra-table-wrap"><table class="ra-table">
        <thead><tr><th><?php bakery_te('route_analysis.col_stop'); ?></th><th><?php bakery_te('route_analysis.col_first'); ?></th><th><?php bakery_te('route_analysis.col_second'); ?></th><th><?php bakery_te('route_analysis.col_load'); ?></th><th><?php bakery_te('route_analysis.col_default'); ?></th></tr></thead>
        <tbody><?php foreach ($stops as $stop):
          // At least 5: two photos 0 minutes apart would offer "Use 0 min", and the save takes only 1-120.
          $suggested = $stop['load_minutes'] !== null ? min(120, max(5, (int)(ceil($stop['load_minutes'] / 5) * 5))) : null;
          $shouldSuggest = $suggested !== null && $suggested !== (int)$stop['default_minutes'];
        ?><tr>
          <td><span class="ra-stop-num">#<?php echo (int)$stop['route_order']; ?></span><strong><?php echo htmlspecialchars($stop['customer_name']); ?></strong><?php if ($stop['zone']): ?><small><?php echo htmlspecialchars($stop['zone']); ?></small><?php endif; ?></td>
          <td><strong><?php echo route_analysis_datetime($stop['first_photo_at']); ?></strong><small><?php echo htmlspecialchars($stop['first_photo_at'] ? bakery_t('route_analysis.photo_first', ['type' => (string)$stop['first_photo_type'], 'count' => (int)$stop['photo_count']]) : bakery_t('route_analysis.not_taken')); ?></small></td>
          <td><strong><?php echo route_analysis_datetime($stop['second_photo_at']); ?></strong><small><?php echo htmlspecialchars($stop['second_photo_at'] ? bakery_t('route_analysis.photo_second', ['type' => (string)$stop['second_photo_type']]) : bakery_t('route_analysis.not_taken')); ?></small></td>
          <td><strong><?php echo $stop['load_minutes'] !== null ? htmlspecialchars($minutesLabel((int)$stop['load_minutes'])) : '-'; ?></strong><small><?php bakery_te($stop['load_minutes'] !== null ? 'route_analysis.between_photos' : 'route_analysis.needs_two'); ?></small></td>
          <td><div class="ra-default"><strong><?php echo htmlspecialchars($minutesLabel((int)$stop['default_minutes'])); ?></strong><?php if ($shouldSuggest): ?><span><?php bakery_te('route_analysis.observed', ['count' => $suggested]); ?></span><form method="post" action=""><input type="hidden" name="action" value="update_default_time"><?php echo bakery_csrf_field(); ?><input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate); ?>"><input type="hidden" name="driver_id" value="<?php echo $selectedDriverId; ?>"><input type="hidden" name="customer_id" value="<?php echo (int)$stop['customer_id']; ?>"><input type="hidden" name="delivery_time" value="<?php echo $suggested; ?>"><button type="submit"><?php bakery_te('route_analysis.use_minutes', ['count' => $suggested]); ?></button></form><?php else: ?><small><?php bakery_te($suggested !== null ? 'route_analysis.matches' : 'route_analysis.no_change'); ?></small><?php endif; ?></div></td>
        </tr><?php endforeach; ?></tbody>
      </table></div>
    </section>
  <?php endif; ?>
</main>
<?php require_once 'includes/footer.php'; ?>
