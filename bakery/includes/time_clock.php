<?php
/**
 * Staff time clock. Cashiers and drivers punch themselves. Managers read
 * who is in and the punches for this operating day. One open punch per person.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_time_clock_ready(PDO $db): bool
{
    if (!function_exists('table_exists')) {
        return false;
    }
    return table_exists($db, 'time_clock_punches');
}

function bakery_time_clock_stamp(): string
{
    return date('Y-m-d H:i:s');
}

/** Owner decision: a shift this long is long, and an open punch this old is stale. */
const BAKERY_TIME_CLOCK_LONG_SHIFT_HOURS = 12;

function bakery_time_clock_long_shift_seconds(): int
{
    return BAKERY_TIME_CLOCK_LONG_SHIFT_HOURS * 3600;
}

/** A closed shift is long only when it runs past 12 hours. Exactly 12 hours is not long. */
function bakery_time_clock_shift_is_long(int $seconds): bool
{
    return $seconds > bakery_time_clock_long_shift_seconds();
}

/**
 * Translate a clock string. New keys stay out of lang/* until merge, so a
 * missing catalog entry uses the English or Spanish fallback instead of the key.
 *
 * @param array<string, scalar|null> $params
 */
function bakery_time_clock_t(string $key, array $params = []): string
{
    $text = function_exists('bakery_t') ? bakery_t($key, $params) : $key;
    if ($text !== $key) {
        return $text;
    }
    $locale = function_exists('bakery_locale') ? bakery_locale() : 'en';
    $fallbacks = bakery_time_clock_fallback_strings();
    $pack = $fallbacks[$locale] ?? $fallbacks['en'];
    $text = $pack[$key] ?? ($fallbacks['en'][$key] ?? $key);
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $text = str_replace(':' . $token, (string)$value, $text);
    }
    return $text;
}

/**
 * @return array{en: array<string, string>, es: array<string, string>}
 */
function bakery_time_clock_fallback_strings(): array
{
    return [
        'en' => [
            'time_clock.when_left' => 'When did you leave?',
            'time_clock.leave_help' => 'This clock-in is from an earlier day, or has been open more than 12 hours. Enter the time you left. A manager will review it.',
            'time_clock.leave_save' => 'Save leave time',
            'time_clock.leave_saved' => 'Leave time saved. A manager still needs to review it.',
            'time_clock.leave_required' => 'Enter the time you left. This punch cannot close at the current time.',
            'time_clock.export_csv' => 'Download weekly payroll',
            'time_clock.csv_person' => 'Person',
            'time_clock.csv_role' => 'Role',
            'time_clock.csv_day' => 'Day',
            'time_clock.csv_in' => 'In',
            'time_clock.csv_out' => 'Out',
            'time_clock.csv_hours' => 'Hours',
            'time_clock.csv_flags' => 'Flags',
            'time_clock.csv_total' => 'Total hours',
            'time_clock.csv_unreviewed' => 'Unreviewed estimates',
            'time_clock.flag_estimated' => 'estimated',
            'time_clock.review_help_held' => 'Open punches left from another day, shifts over 12 hours, shifts that end the next morning, and estimated clock-outs. Close shift is for a punch open more than 14 hours. It uses the last delivery or photo plus 15 minutes, otherwise 8 hours after clock in, and never more than 12. Keep or edit the times. Estimated hours wait until a manager saves that row.',
        ],
        'es' => [
            'time_clock.when_left' => '¿A qué hora saliste?',
            'time_clock.leave_help' => 'Esta entrada es de otro día, o lleva más de 12 horas abierta. Escribe la hora en que saliste. Un gerente la va a revisar.',
            'time_clock.leave_save' => 'Guardar hora de salida',
            'time_clock.leave_saved' => 'Hora de salida guardada. Un gerente todavía tiene que revisarla.',
            'time_clock.leave_required' => 'Escribe la hora en que saliste. Esta marca no se puede cerrar con la hora actual.',
            'time_clock.export_csv' => 'Descargar nómina de la semana',
            'time_clock.csv_person' => 'Persona',
            'time_clock.csv_role' => 'Rol',
            'time_clock.csv_day' => 'Día',
            'time_clock.csv_in' => 'Entrada',
            'time_clock.csv_out' => 'Salida',
            'time_clock.csv_hours' => 'Horas',
            'time_clock.csv_flags' => 'Marcas',
            'time_clock.csv_total' => 'Horas totales',
            'time_clock.csv_unreviewed' => 'Estimados sin revisar',
            'time_clock.flag_estimated' => 'estimado',
            'time_clock.review_help_held' => 'Marcas abiertas de otro día, turnos de más de 12 horas, turnos que terminan a la mañana siguiente y salidas estimadas. Cerrar turno es para una marca abierta más de 14 horas. Usa la última entrega o foto más 15 minutos; si no hay, 8 horas después de la entrada, y nunca más de 12. Deja o corrige la hora. Las horas estimadas esperan a que un gerente guarde esa fila.',
        ],
    ];
}

/**
 * Same-origin return path after a successful punch.
 * Empty when the candidate is off this app or not a page this role may open.
 */
function bakery_time_clock_safe_return(string $candidate): string
{
    $candidate = trim($candidate);
    if ($candidate === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $candidate)) {
        return '';
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $candidate) || str_starts_with($candidate, '//')) {
        return '';
    }
    if (!str_starts_with($candidate, '/') || str_contains($candidate, '..')) {
        return '';
    }
    $parts = parse_url($candidate);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host'])) {
        return '';
    }
    $path = (string)($parts['path'] ?? '');
    $base = basename($path);
    if (!preg_match('/^[A-Za-z0-9_-]+\.php$/', $base)) {
        return '';
    }
    $role = '';
    if (function_exists('bakery_current_user')) {
        $user = bakery_current_user();
        $role = strtolower(trim((string)($user['role_slug'] ?? '')));
    }
    if ($role === '' || !function_exists('bakery_navigation_scripts_for_role')) {
        return '';
    }
    if (!in_array($base, bakery_navigation_scripts_for_role($role), true)) {
        return '';
    }
    $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
    return $path . $query;
}

function bakery_time_clock_format_time(string $stamp): string
{
    $ts = strtotime($stamp);
    if ($ts === false) {
        return $stamp;
    }
    $clock = function_exists('bakery_locale_time')
        ? bakery_locale_time($ts)
        : bakery_locale_time($ts);
    if (function_exists('bakery_locale') && bakery_locale() === 'es') {
        $clock = str_replace(' ', "\u{00A0}", $clock);
    }
    if (date('Y-m-d', $ts) === date('Y-m-d')) {
        return $clock;
    }
    $day = (function_exists('bakery_locale') && bakery_locale() === 'es')
        ? date('j/n', $ts)
        : date('n/j', $ts);
    return $day . ' ' . $clock;
}

/**
 * An open punch from an earlier operating day. A clock-in at 6 PM or later
 * belongs to the next morning, so a 10 PM punch is still this shift at 2 AM.
 */
function bakery_time_clock_is_earlier_open(array $punch, ?int $now = null): bool
{
    $now = $now ?? time();
    $inTs = strtotime((string)($punch['clock_in_at'] ?? ''));
    if ($inTs === false) {
        return false;
    }
    return bakery_time_clock_operating_day($inTs) < date('Y-m-d', $now);
}

/**
 * Clocking out must ask when they left: the punch is from an earlier
 * operating day, or it has been open more than 12 hours.
 */
function bakery_time_clock_needs_leave_time(array $punch, ?int $now = null): bool
{
    $now = $now ?? time();
    $outRaw = $punch['clock_out_at'] ?? null;
    if ($outRaw !== null && $outRaw !== '') {
        return false;
    }
    $inTs = strtotime((string)($punch['clock_in_at'] ?? ''));
    if ($inTs === false) {
        return false;
    }
    if (bakery_time_clock_is_earlier_open($punch, $now)) {
        return true;
    }
    return ($now - $inTs) > bakery_time_clock_long_shift_seconds();
}

/**
 * One sentence for an open punch. An earlier day is not "clocked in since".
 */
function bakery_time_clock_open_label(array $punch, ?int $now = null): string
{
    if (bakery_time_clock_is_earlier_open($punch, $now) || bakery_time_clock_needs_leave_time($punch, $now)) {
        $inTs = strtotime((string)($punch['clock_in_at'] ?? ''));
        $date = ($inTs !== false && function_exists('bakery_locale') && bakery_locale() === 'es')
            ? date('j/n', $inTs)
            : ($inTs !== false ? date('n/j', $inTs) : '');
        return bakery_t('time_clock.still_open', ['date' => $date]);
    }
    return bakery_t('time_clock.status_in', [
        'time' => bakery_time_clock_format_time((string)($punch['clock_in_at'] ?? '')),
    ]);
}

/** Nav and More button: clock in, clock out, or the earlier-day sentence. */
function bakery_time_clock_nav_label(?array $punch, ?int $now = null): string
{
    if (!is_array($punch) || trim((string)($punch['clock_in_at'] ?? '')) === '') {
        return bakery_t('time_clock.clock_in');
    }
    if (bakery_time_clock_needs_leave_time($punch, $now)) {
        return bakery_time_clock_open_label($punch, $now);
    }
    return bakery_t('time_clock.nav_out', [
        'time' => bakery_time_clock_format_time((string)$punch['clock_in_at']),
    ]);
}

/** @return array<string, mixed>|null */
function bakery_time_clock_open_punch(PDO $db, int $userId): ?array
{
    if ($userId <= 0 || !bakery_time_clock_ready($db)) {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT id, user_id, clock_in_at, clock_out_at
         FROM time_clock_punches
         WHERE user_id = ? AND clock_out_at IS NULL
         ORDER BY id DESC
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function bakery_time_clock_system_note(): string
{
    return 'system: Auto-closed: no clock out';
}

function bakery_time_clock_staff_leave_note(): string
{
    return 'staff: Leave time, needs review';
}

function bakery_time_clock_zone(): DateTimeZone
{
    static $zone = null;
    if (!$zone instanceof DateTimeZone) {
        $zone = new DateTimeZone('America/Los_Angeles');
    }
    return $zone;
}

function bakery_time_clock_pt(int $ts): DateTimeImmutable
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(bakery_time_clock_zone());
}

function bakery_time_clock_stamp_from(int $ts): string
{
    return bakery_time_clock_pt($ts)->format('Y-m-d H:i:s');
}

/**
 * Auto-close still waits until 14 hours so a night baker who is a little
 * late is not closed while they are still on shift. Clock-out of a punch
 * open more than 12 hours asks when they left.
 */
function bakery_time_clock_punch_is_stale(int $inTs, int $now): bool
{
    return ($now - $inTs) > 14 * 3600;
}

/**
 * Latest driver photo or delivery time on the clock-in day, at or after clock in.
 */
function bakery_time_clock_last_activity_ts(PDO $db, int $userId, int $inTs): ?int
{
    if ($userId <= 0 || !function_exists('column_exists') || !column_exists($db, 'users', 'driver_id')) {
        return null;
    }
    $driverStmt = $db->prepare('SELECT driver_id FROM users WHERE id = ? LIMIT 1');
    $driverStmt->execute([$userId]);
    $driverId = (int)$driverStmt->fetchColumn();
    if ($driverId <= 0) {
        return null;
    }
    $day = bakery_time_clock_pt($inTs)->format('Y-m-d');
    $start = $day . ' 00:00:00';
    $end = bakery_time_clock_pt($inTs)->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    $best = null;
    $consider = static function (?int $ts) use (&$best, $inTs): void {
        if ($ts === null || $ts < $inTs) {
            return;
        }
        if ($best === null || $ts > $best) {
            $best = $ts;
        }
    };
    if (function_exists('table_exists') && table_exists($db, 'driver_photos') && column_exists($db, 'driver_photos', 'created_at')) {
        $photo = $db->prepare(
            'SELECT created_at FROM driver_photos
             WHERE driver_id = ? AND created_at >= ? AND created_at < ?
             ORDER BY created_at DESC
             LIMIT 1'
        );
        $photo->execute([$driverId, $start, $end]);
        $raw = $photo->fetchColumn();
        $photoTs = is_string($raw) && $raw !== '' ? strtotime($raw) : false;
        $consider($photoTs === false ? null : $photoTs);
    }
    if (function_exists('table_exists') && table_exists($db, 'daily_order_assignments') && column_exists($db, 'daily_order_assignments', 'actual_delivery_time')) {
        $stops = $db->prepare(
            'SELECT actual_delivery_time FROM daily_order_assignments
             WHERE driver_id = ? AND delivery_date = ? AND actual_delivery_time IS NOT NULL'
        );
        $stops->execute([$driverId, $day]);
        foreach ($stops->fetchAll(PDO::FETCH_COLUMN) as $time) {
            $time = trim((string)$time);
            if ($time === '') {
                continue;
            }
            $stopTs = strtotime($day . ' ' . $time);
            $consider($stopTs === false ? null : $stopTs);
        }
    }
    if (function_exists('table_exists')
        && table_exists($db, 'daily_orders')
        && table_exists($db, 'daily_order_assignments')
        && column_exists($db, 'daily_orders', 'delivery_confirmed_at')
    ) {
        $confirmed = $db->prepare(
            'SELECT do.delivery_confirmed_at
             FROM daily_order_assignments doa
             JOIN daily_orders do ON do.id = doa.daily_order_id
             WHERE doa.driver_id = ? AND doa.delivery_date = ?
               AND do.delivery_confirmed_at IS NOT NULL'
        );
        $confirmed->execute([$driverId, $day]);
        foreach ($confirmed->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $confirmedTs = strtotime((string)$raw);
            if ($confirmedTs === false) {
                continue;
            }
            if (bakery_time_clock_pt($confirmedTs)->format('Y-m-d') !== $day) {
                continue;
            }
            $consider($confirmedTs);
        }
    }
    return $best;
}

/**
 * Activity plus 15 minutes, otherwise clock in plus 8 hours. Nothing is ever
 * later than clock in plus 12 hours, or later than now.
 */
function bakery_time_clock_autoclose_out_ts(int $inTs, ?int $activityTs, int $now): int
{
    $cap = min($inTs + 12 * 3600, $now);
    $eight = $inTs + 8 * 3600;
    $out = $activityTs !== null ? $activityTs + 15 * 60 : $eight;
    if ($out > $cap) {
        $out = $cap;
    }
    if ($out <= $inTs) {
        $out = $eight > $cap ? $cap : $eight;
    }
    return $out;
}

/**
 * Close forgotten punches. Punches older than 7 days are only reported
 * unless $backfill is true. A second call does not change a closed punch.
 * Callers are clock in (POST), the nightly scheduler, and the demand self-heal.
 * Page reads must not call this.
 *
 * @return array{closed: list<array{id: int, user_id: int, clock_out_at: string}>, reported: list<array{id: int, user_id: int, clock_in_at: string}>}
 */
function bakery_time_clock_autoclose_stale(PDO $db, ?int $now = null, bool $backfill = false): array
{
    $empty = ['closed' => [], 'reported' => []];
    if (!bakery_time_clock_ready($db) || !bakery_time_clock_overrides_ready($db)) {
        return $empty;
    }
    $now = $now ?? time();
    $stmt = $db->query(
        'SELECT id, user_id, clock_in_at
         FROM time_clock_punches
         WHERE clock_out_at IS NULL
         ORDER BY id ASC'
    );
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    if (!is_array($rows)) {
        return $empty;
    }
    $update = $db->prepare(
        'UPDATE time_clock_punches
         SET clock_out_at = ?,
             original_clock_in_at = COALESCE(original_clock_in_at, clock_in_at),
             override_note = ?,
             overridden_by_user_id = NULL,
             overridden_at = ?
         WHERE id = ? AND user_id = ? AND clock_out_at IS NULL'
    );
    $stamp = bakery_time_clock_stamp_from($now);
    $note = bakery_time_clock_system_note();
    $closed = [];
    $reported = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $inTs = strtotime((string)($row['clock_in_at'] ?? ''));
        if ($inTs === false || !bakery_time_clock_punch_is_stale($inTs, $now)) {
            continue;
        }
        $id = (int)$row['id'];
        $userId = (int)$row['user_id'];
        if (($now - $inTs) > 7 * 86400 && !$backfill) {
            $reported[] = [
                'id' => $id,
                'user_id' => $userId,
                'clock_in_at' => (string)$row['clock_in_at'],
            ];
            continue;
        }
        $activity = bakery_time_clock_last_activity_ts($db, $userId, $inTs);
        $outAt = bakery_time_clock_stamp_from(bakery_time_clock_autoclose_out_ts($inTs, $activity, $now));
        $update->execute([$outAt, $note, $stamp, $id, $userId]);
        if ($update->rowCount() !== 1) {
            continue;
        }
        $closed[] = [
            'id' => $id,
            'user_id' => $userId,
            'clock_out_at' => $outAt,
        ];
    }
    return ['closed' => $closed, 'reported' => $reported];
}

/** @return array{ok: bool, error?: string, punch?: array<string, mixed>} */
function bakery_time_clock_in(PDO $db, int $userId): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'invalid_user'];
    }
    if (!bakery_time_clock_ready($db)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    bakery_time_clock_autoclose_stale($db);
    if (bakery_time_clock_open_punch($db, $userId) !== null) {
        return ['ok' => false, 'error' => 'already_in'];
    }
    try {
        $stmt = $db->prepare('INSERT INTO time_clock_punches (user_id, clock_in_at) VALUES (?, ?)');
        $stmt->execute([$userId, bakery_time_clock_stamp()]);
    } catch (Throwable $e) {
        if (stripos($e->getMessage(), 'Duplicate') !== false) {
            return ['ok' => false, 'error' => 'already_in'];
        }
        error_log('time clock in failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'save_failed'];
    }
    $punch = bakery_time_clock_open_punch($db, $userId);
    return $punch ? ['ok' => true, 'punch' => $punch] : ['ok' => false, 'error' => 'save_failed'];
}

/**
 * Suggested clock-out for a stale punch: last activity plus 15 minutes,
 * otherwise 8 hours after clock in, never past 12 hours or now.
 */
function bakery_time_clock_leave_estimate(PDO $db, array $punch, ?int $now = null): string
{
    $now = $now ?? time();
    $inTs = strtotime((string)($punch['clock_in_at'] ?? ''));
    if ($inTs === false) {
        return bakery_time_clock_stamp_from($now);
    }
    $activity = bakery_time_clock_last_activity_ts($db, (int)($punch['user_id'] ?? 0), $inTs);
    return bakery_time_clock_stamp_from(bakery_time_clock_autoclose_out_ts($inTs, $activity, $now));
}

/**
 * Clock out. A normal shift records now. A stale punch (earlier operating
 * day, or open more than 12 hours) never records now: it needs the leave
 * time the person typed, and that time is marked needs review.
 *
 * @return array{ok: bool, error?: string, punch?: array<string, mixed>}
 */
function bakery_time_clock_out(PDO $db, int $userId, ?string $leaveAt = null, ?int $now = null): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'invalid_user'];
    }
    if (!bakery_time_clock_ready($db)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    $now = $now ?? time();
    $open = bakery_time_clock_open_punch($db, $userId);
    if ($open === null) {
        return ['ok' => false, 'error' => 'not_in'];
    }
    $needsLeave = bakery_time_clock_needs_leave_time($open, $now);
    $leaveAt = $leaveAt !== null ? trim($leaveAt) : '';
    if ($needsLeave && $leaveAt === '') {
        return ['ok' => false, 'error' => 'leave_time_required'];
    }
    $outAt = bakery_time_clock_stamp_from($now);
    $markReview = false;
    if ($needsLeave) {
        $parsed = bakery_time_clock_parse_leave_time($leaveAt);
        if ($parsed === null) {
            return ['ok' => false, 'error' => 'bad_time'];
        }
        $inTs = strtotime((string)$open['clock_in_at']);
        $outTs = strtotime($parsed);
        if ($inTs === false || $outTs === false) {
            return ['ok' => false, 'error' => 'bad_time'];
        }
        if ($outTs > $now + 60) {
            return ['ok' => false, 'error' => 'future'];
        }
        if ($outTs <= $inTs) {
            return ['ok' => false, 'error' => 'out_before_in'];
        }
        $outAt = $parsed;
        $markReview = true;
    }
    if ($markReview && !bakery_time_clock_overrides_ready($db)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    if ($markReview) {
        $stmt = $db->prepare(
            'UPDATE time_clock_punches
             SET clock_out_at = ?,
                 original_clock_in_at = COALESCE(original_clock_in_at, clock_in_at),
                 override_note = ?,
                 overridden_by_user_id = NULL,
                 overridden_at = ?
             WHERE id = ? AND user_id = ? AND clock_out_at IS NULL'
        );
        $stmt->execute([
            $outAt,
            bakery_time_clock_staff_leave_note(),
            bakery_time_clock_stamp_from($now),
            (int)$open['id'],
            $userId,
        ]);
    } else {
        $stmt = $db->prepare(
            'UPDATE time_clock_punches
             SET clock_out_at = ?
             WHERE id = ? AND user_id = ? AND clock_out_at IS NULL'
        );
        $stmt->execute([$outAt, (int)$open['id'], $userId]);
    }
    if ($stmt->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'not_in'];
    }
    return [
        'ok' => true,
        'punch' => [
            'id' => (int)$open['id'],
            'user_id' => $userId,
            'clock_in_at' => (string)$open['clock_in_at'],
            'clock_out_at' => $outAt,
        ],
    ];
}

function bakery_time_clock_parse_leave_time(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $local = bakery_time_clock_parse_local($value);
    if ($local !== null) {
        return $local;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);
    if ($dt && $dt->format('Y-m-d H:i:s') === $value) {
        return $value;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $value);
    if ($dt && $dt->format('Y-m-d H:i') === $value) {
        return $dt->format('Y-m-d H:i:s');
    }
    return null;
}

/** @return list<array<string, mixed>> */
function bakery_time_clock_who_is_in(PDO $db): array
{
    if (!bakery_time_clock_ready($db)) {
        return [];
    }
    $stmt = $db->query(
        'SELECT p.id, p.user_id, p.clock_in_at, u.display_name, r.slug AS role_slug
         FROM time_clock_punches p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN roles r ON r.id = u.role_id
         WHERE p.clock_out_at IS NULL
         ORDER BY p.clock_in_at ASC, u.display_name ASC'
    );
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    return is_array($rows) ? $rows : [];
}

/**
 * Split open punches into people who clocked in today and punches left open
 * from an earlier day (usually a missed clock out). Same "earlier day" test the
 * weekly correction cards use.
 *
 * @param list<array<string, mixed>> $openRows Rows from bakery_time_clock_who_is_in()
 * @return array{now: list<array<string, mixed>>, earlier: list<array<string, mixed>>}
 */
function bakery_time_clock_split_open(array $openRows, ?int $now = null): array
{
    $now = $now ?? time();
    $split = ['now' => [], 'earlier' => []];
    foreach ($openRows as $row) {
        $inTs = strtotime((string)($row['clock_in_at'] ?? ''));
        if ($inTs !== false && bakery_time_clock_is_earlier_open($row, $now)) {
            $row['week_monday'] = bakery_time_clock_week_monday(bakery_time_clock_operating_day($inTs));
            $split['earlier'][] = $row;
        } else {
            $split['now'][] = $row;
        }
    }
    return $split;
}

/** @return list<array<string, mixed>> */
function bakery_time_clock_punches_for_day(PDO $db, string $date): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date . ' 00:00:00') === false) {
        return [];
    }
    if (!bakery_time_clock_ready($db)) {
        return [];
    }
    $start = $date . ' 00:00:00';
    $end = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
    $stmt = $db->prepare(
        'SELECT p.id, p.user_id, p.clock_in_at, p.clock_out_at, u.display_name, r.slug AS role_slug
         FROM time_clock_punches p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN roles r ON r.id = u.role_id
         WHERE p.clock_in_at >= ? AND p.clock_in_at < ?
         ORDER BY p.clock_in_at ASC, u.display_name ASC'
    );
    $stmt->execute([$start, $end]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return is_array($rows) ? $rows : [];
}

function bakery_time_clock_overrides_ready(PDO $db): bool
{
    if (!bakery_time_clock_ready($db)) {
        return false;
    }
    try {
        $stmt = $db->query("SHOW COLUMNS FROM time_clock_punches LIKE 'override_note'");
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        return is_array($row);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Monday of the week that contains $date, on the bakery clock (Pacific).
 * An empty date uses $now. Sunday night Pacific stays in the week that is
 * ending, even when the server clock has already rolled to Monday UTC.
 */
function bakery_time_clock_week_monday(?string $date = null, ?int $now = null): string
{
    $date = trim((string)$date);
    $day = null;
    if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, bakery_time_clock_zone());
        $errors = DateTimeImmutable::getLastErrors();
        $bad = !$parsed instanceof DateTimeImmutable
            || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
            || $parsed->format('Y-m-d') !== $date;
        if (!$bad) {
            $day = $parsed->setTime(12, 0);
        }
    }
    if (!$day instanceof DateTimeImmutable) {
        $day = bakery_time_clock_pt($now ?? time())->setTime(12, 0);
    }
    $offset = (int)$day->format('N') - 1;
    if ($offset === 0) {
        return $day->format('Y-m-d');
    }
    return $day->modify('-' . $offset . ' days')->format('Y-m-d');
}

/**
 * this: the week that contains now.
 * previous: the week just before that.
 * range: any older week, shown as its dates.
 */
function bakery_time_clock_week_kind(string $monday, ?int $now = null): string
{
    $current = bakery_time_clock_week_monday(null, $now);
    if ($monday === $current) {
        return 'this';
    }
    $currentDay = DateTimeImmutable::createFromFormat('!Y-m-d', $current, bakery_time_clock_zone());
    if ($currentDay instanceof DateTimeImmutable) {
        $previous = $currentDay->setTime(12, 0)->modify('-7 days')->format('Y-m-d');
        if ($monday === $previous) {
            return 'previous';
        }
    }
    return 'range';
}

/** @return array{start: string, end: string} */
function bakery_time_clock_week_range_parts(string $monday): array
{
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $monday, bakery_time_clock_zone());
    $errors = DateTimeImmutable::getLastErrors();
    $bad = !$start instanceof DateTimeImmutable
        || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
        || $start->format('Y-m-d') !== $monday;
    if ($bad) {
        return ['start' => $monday, 'end' => $monday];
    }
    $start = $start->setTime(12, 0);
    $end = $start->modify('+6 days');
    return ['start' => $start->format('n/j'), 'end' => $end->format('n/j')];
}

/** Heading for the week on screen: This week, Previous week, or the dates. */
function bakery_time_clock_week_label(string $monday, ?int $now = null): string
{
    $parts = bakery_time_clock_week_range_parts($monday);
    $range = $parts['start'] . ' to ' . $parts['end'];
    if (function_exists('bakery_t')) {
        $range = bakery_t('time_clock.week_title', $parts);
    }
    $kind = bakery_time_clock_week_kind($monday, $now);
    if ($kind === 'this' && function_exists('bakery_t')) {
        return bakery_t('time_clock.this_week');
    }
    if ($kind === 'previous' && function_exists('bakery_t')) {
        return bakery_t('time_clock.prev_week');
    }
    return $range;
}

function bakery_time_clock_minutes(?string $in, ?string $out, ?int $now = null): int
{
    $inTs = $in !== null && $in !== '' ? strtotime($in) : false;
    if ($inTs === false) {
        return 0;
    }
    if ($out === null || $out === '') {
        $outTs = $now ?? time();
    } else {
        $outTs = strtotime($out);
    }
    if ($outTs === false || $outTs < $inTs) {
        return 0;
    }
    return (int)round(($outTs - $inTs) / 60);
}

function bakery_time_clock_format_duration(int $minutes): string
{
    if ($minutes < 0) {
        $minutes = 0;
    }
    return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
}

/**
 * The working day a clock-in belongs to. A clock-in at 6 PM or later is a
 * night shift for the next morning, so a 10 PM punch is not "from an earlier
 * day" at 2 AM.
 */
function bakery_time_clock_operating_day(int $inTs): string
{
    $day = date('Y-m-d', $inTs);
    if ((int)date('G', $inTs) >= 18) {
        $next = strtotime($day . ' 12:00:00 +1 day');
        if ($next !== false) {
            $day = date('Y-m-d', $next);
        }
    }
    return $day;
}

/**
 * The operating day the manager board is on. After 6 PM that is tomorrow
 * morning, so tonight's night bakers stay on today's punches.
 */
function bakery_time_clock_board_day(?int $now = null): string
{
    return bakery_time_clock_operating_day($now ?? time());
}

/**
 * @param array<string, mixed> $punch
 * @return list<string>
 */
function bakery_time_clock_flags(array $punch, ?int $now = null): array
{
    $now = $now ?? time();
    $inTs = strtotime((string)($punch['clock_in_at'] ?? ''));
    if ($inTs === false) {
        return [];
    }
    $outRaw = $punch['clock_out_at'] ?? null;
    $outTs = ($outRaw !== null && $outRaw !== '') ? strtotime((string)$outRaw) : null;
    $flags = [];
    if ($outTs === null || $outTs === false) {
        if (bakery_time_clock_operating_day($inTs) < date('Y-m-d', $now) || ($now - $inTs) > bakery_time_clock_long_shift_seconds()) {
            $flags[] = 'no_out';
        }
    } else {
        if (bakery_time_clock_shift_is_long($outTs - $inTs)) {
            $flags[] = 'long';
        }
        if (date('Y-m-d', $inTs) !== date('Y-m-d', $outTs)) {
            $flags[] = 'next_day';
        }
    }
    $note = (string)($punch['override_note'] ?? '');
    if ($note !== '' && strpos($note, 'Auto-closed: no clock out') !== false) {
        $flags[] = 'auto_closed';
    }
    if ($note !== '' && strpos($note, 'Leave time, needs review') !== false && !bakery_time_clock_manager_decided($punch)) {
        $flags[] = 'estimated';
    }
    return $flags;
}

function bakery_time_clock_is_estimated(array $punch): bool
{
    $flags = isset($punch['flags']) && is_array($punch['flags'])
        ? $punch['flags']
        : bakery_time_clock_flags($punch);
    return in_array('auto_closed', $flags, true) || in_array('estimated', $flags, true);
}

/**
 * A manager decided this punch only when it is closed and the manager saved
 * it at or after the clock out. An edit made while the person was still on
 * shift does not decide the clock out they make later. The minute of grace
 * matches the minute ahead of the server clock that a correction may type.
 */
function bakery_time_clock_manager_decided(array $punch): bool
{
    $manager = $punch['overridden_by_user_id'] ?? null;
    if ($manager === null || $manager === '' || (int)$manager <= 0) {
        return false;
    }
    $outRaw = $punch['clock_out_at'] ?? null;
    $savedRaw = $punch['overridden_at'] ?? null;
    if ($outRaw === null || $outRaw === '' || $savedRaw === null || $savedRaw === '') {
        return false;
    }
    $outTs = strtotime((string)$outRaw);
    $savedTs = strtotime((string)$savedRaw);
    if ($outTs === false || $savedTs === false) {
        return false;
    }
    return $savedTs + 60 >= $outTs;
}

/**
 * Payroll may add these minutes only after a normal clock-out, or after a
 * manager taps Keep or edits. Auto-closed estimates and staff leave times
 * wait for that decision. A long punch, a stale open punch, or a
 * next-morning clock-out does not count until a manager saves that row.
 */
function bakery_time_clock_counts_for_payroll(array $punch, ?int $now = null): bool
{
    if (bakery_time_clock_manager_decided($punch)) {
        return true;
    }
    $flags = isset($punch['flags']) && is_array($punch['flags'])
        ? $punch['flags']
        : bakery_time_clock_flags($punch, $now);
    if (in_array('long', $flags, true) || in_array('no_out', $flags, true)) {
        return false;
    }
    if (in_array('next_day', $flags, true)) {
        return false;
    }
    if (in_array('auto_closed', $flags, true) || in_array('estimated', $flags, true)) {
        return false;
    }
    return true;
}

/**
 * Daily review rows: stale open punches, shifts over 12 hours, shifts
 * that end the next morning, and estimates that still need a manager.
 * A manager save takes a closed row off the list.
 */
function bakery_time_clock_review_includes(array $punch, ?int $now = null): bool
{
    $flags = isset($punch['flags']) && is_array($punch['flags'])
        ? $punch['flags']
        : bakery_time_clock_flags($punch, $now);
    $outRaw = $punch['clock_out_at'] ?? null;
    $open = $outRaw === null || $outRaw === '';
    if ($open) {
        return in_array('no_out', $flags, true);
    }
    if (bakery_time_clock_manager_decided($punch)) {
        return false;
    }
    return in_array('long', $flags, true)
        || in_array('next_day', $flags, true)
        || in_array('auto_closed', $flags, true)
        || in_array('estimated', $flags, true);
}

/**
 * Open problem punches of any age, plus closed problem punches from this
 * week and the previous week. One query. Does not close anything.
 *
 * @return list<array<string, mixed>>
 */
function bakery_time_clock_review(PDO $db, ?int $now = null): array
{
    if (!bakery_time_clock_ready($db)) {
        return [];
    }
    $now = $now ?? time();
    $currentMonday = bakery_time_clock_week_monday(null, $now);
    $current = DateTimeImmutable::createFromFormat('!Y-m-d', $currentMonday, bakery_time_clock_zone());
    $since = $current instanceof DateTimeImmutable
        ? $current->setTime(12, 0)->modify('-7 days')->format('Y-m-d') . ' 00:00:00'
        : $currentMonday . ' 00:00:00';
    $extra = '';
    $editorJoin = '';
    if (bakery_time_clock_overrides_ready($db)) {
        $extra = ', p.original_clock_in_at, p.original_clock_out_at, p.override_note, p.overridden_by_user_id, p.overridden_at, editor.display_name AS editor_name';
        $editorJoin = ' LEFT JOIN users editor ON editor.id = p.overridden_by_user_id';
    }
    $stmt = $db->prepare(
        'SELECT p.id, p.user_id, p.clock_in_at, p.clock_out_at, u.display_name, r.slug AS role_slug'
        . $extra . '
         FROM time_clock_punches p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN roles r ON r.id = u.role_id'
        . $editorJoin . '
         WHERE p.clock_out_at IS NULL
            OR p.clock_in_at >= ?
            OR p.clock_out_at >= ?
         ORDER BY (p.clock_out_at IS NULL) DESC, p.clock_in_at ASC, u.display_name ASC'
    );
    $stmt->execute([$since, $since]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows)) {
        return [];
    }
    $listed = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $row['flags'] = bakery_time_clock_flags($row, $now);
        if (!bakery_time_clock_review_includes($row, $now)) {
            continue;
        }
        $listed[] = $row;
    }
    return $listed;
}

function bakery_time_clock_review_note(): string
{
    return 'Closed from punch review';
}

function bakery_time_clock_keep_note(): string
{
    return 'Kept as recorded';
}

function bakery_time_clock_changed_by_label(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    if (!function_exists('bakery_t')) {
        return $name;
    }
    $label = bakery_t('time_clock.changed_by', ['name' => $name]);
    if ($label === 'time_clock.changed_by' || !str_contains($label, $name)) {
        return $name;
    }
    return $label;
}

function bakery_time_clock_local_input(?string $stamp): string
{
    if ($stamp === null || $stamp === '') {
        return '';
    }
    $ts = strtotime($stamp);
    if ($ts === false) {
        return '';
    }
    return date('Y-m-d\TH:i', $ts);
}

function bakery_time_clock_parse_local(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $value);
    if (!$dt || $dt->format('Y-m-d\TH:i') !== $value) {
        return null;
    }
    return $dt->format('Y-m-d H:i:s');
}

/**
 * Punches that start this Monday–Sunday, plus anyone still open from earlier.
 *
 * @return array{monday: string, days: list<string>, people: list<array<string, mixed>>}
 */
function bakery_time_clock_week(PDO $db, string $monday, ?int $now = null): array
{
    $monday = bakery_time_clock_week_monday($monday);
    $now = $now ?? time();
    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $days[] = date('Y-m-d', strtotime($monday . ' +' . $i . ' days'));
    }
    $empty = ['monday' => $monday, 'days' => $days, 'people' => []];
    if (!bakery_time_clock_ready($db)) {
        return $empty;
    }
    $sunday = $days[6];
    $start = date('Y-m-d', strtotime($monday . ' -1 day')) . ' 18:00:00';
    $end = date('Y-m-d', strtotime($sunday . ' +1 day')) . ' 18:00:00';
    $extra = '';
    $editorJoin = '';
    if (bakery_time_clock_overrides_ready($db)) {
        $extra = ', p.original_clock_in_at, p.original_clock_out_at, p.override_note, p.overridden_at, p.overridden_by_user_id, editor.display_name AS editor_name';
        $editorJoin = ' LEFT JOIN users editor ON editor.id = p.overridden_by_user_id';
    }
    $stmt = $db->prepare(
        'SELECT p.id, p.user_id, p.clock_in_at, p.clock_out_at, u.display_name, r.slug AS role_slug'
        . $extra . '
         FROM time_clock_punches p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN roles r ON r.id = u.role_id'
        . $editorJoin . '
         WHERE (p.clock_in_at >= ? AND p.clock_in_at < ?)
            OR (p.clock_out_at IS NULL AND p.clock_in_at < ?)
         ORDER BY u.display_name ASC, p.clock_in_at ASC'
    );
    $stmt->execute([$start, $end, $end]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows)) {
        return $empty;
    }
    $people = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $userId = (int)$row['user_id'];
        $inTs = strtotime((string)$row['clock_in_at']);
        $inDay = $inTs !== false ? bakery_time_clock_operating_day($inTs) : date('Y-m-d', strtotime((string)$row['clock_in_at']));
        $inThisWeek = $inDay >= $days[0] && $inDay <= $days[6];
        if ($inDay > $days[6]) {
            continue;
        }
        if (!isset($people[$userId])) {
            $people[$userId] = [
                'user_id' => $userId,
                'display_name' => (string)$row['display_name'],
                'role_slug' => (string)($row['role_slug'] ?? ''),
                'minutes' => 0,
                'days' => array_fill_keys($days, 0),
                'days_review' => [],
                'needs_review' => false,
                'earlier' => [],
                'flagged' => [],
                'other' => [],
            ];
        }
        $row['flags'] = bakery_time_clock_flags($row, $now);
        $counted = bakery_time_clock_counts_for_payroll($row, $now);
        $row['minutes'] = ($inThisWeek && $counted)
            ? bakery_time_clock_minutes((string)$row['clock_in_at'], $row['clock_out_at'] !== null ? (string)$row['clock_out_at'] : null, $now)
            : 0;
        if (!$inThisWeek) {
            $people[$userId]['earlier'][] = $row;
            if (!$counted) {
                $people[$userId]['needs_review'] = true;
            }
            continue;
        }
        if ($counted) {
            $people[$userId]['minutes'] += $row['minutes'];
            $people[$userId]['days'][$inDay] += $row['minutes'];
        } else {
            $people[$userId]['needs_review'] = true;
            $people[$userId]['days_review'][$inDay] = true;
        }
        if ($row['flags'] !== []) {
            $people[$userId]['flagged'][] = $row;
        } else {
            $people[$userId]['other'][] = $row;
        }
    }
    return ['monday' => $monday, 'days' => $days, 'people' => array_values($people)];
}

/**
 * The one audited write for every manager change on the time clock.
 * Stamps are Y-m-d H:i:s. The first change copies the original punch.
 *
 * edit:  save $inAt and $outAt as typed.
 * close: save them only while the punch is still open, checked in the same
 *        write, so a real clock out that just happened is never replaced.
 * keep:  save the punch's own times again, unchanged, read in the same write.
 *
 * Every mode refuses a time that overlaps another punch for the same person.
 *
 * @return array{ok: bool, error?: string}
 */
function bakery_time_clock_save_punch(PDO $db, int $editorId, string $editorRole, int $punchId, ?string $inAt, ?string $outAt, string $note, string $mode = 'edit'): array
{
    if (!in_array($editorRole, ['administrator', 'manager'], true) || $editorId <= 0) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    if (!bakery_time_clock_overrides_ready($db)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    if (!in_array($mode, ['edit', 'close', 'keep'], true)) {
        return ['ok' => false, 'error' => 'save_failed'];
    }
    $note = trim($note);
    if ($note === '') {
        return ['ok' => false, 'error' => 'note_required'];
    }
    if (strlen($note) > 255) {
        $note = substr($note, 0, 255);
    }
    $ownTx = !$db->inTransaction();
    $fail = static function (string $error) use ($db, $ownTx): array {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'error' => $error];
    };
    try {
        if ($ownTx) {
            $db->beginTransaction();
        }
        $stmt = $db->prepare(
            'SELECT id, user_id, clock_in_at, clock_out_at, original_clock_in_at, original_clock_out_at
             FROM time_clock_punches WHERE id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$punchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return $fail('not_found');
        }
        $isOpen = $row['clock_out_at'] === null || $row['clock_out_at'] === '';
        if ($mode === 'close' && !$isOpen) {
            return $fail('not_open');
        }
        if ($mode === 'keep') {
            if ($isOpen) {
                return $fail('not_open');
            }
            $inAt = (string)$row['clock_in_at'];
            $outAt = (string)$row['clock_out_at'];
        }
        $inTs = $inAt !== null && $inAt !== '' ? strtotime($inAt) : false;
        if ($inTs === false) {
            return $fail('bad_time');
        }
        $outTs = null;
        if ($outAt !== null && $outAt !== '') {
            $outTs = strtotime($outAt);
            if ($outTs === false) {
                return $fail('bad_time');
            }
        } else {
            $outAt = null;
        }
        if ($outAt === null && !$isOpen) {
            return $fail('bad_time');
        }
        $now = time();
        if ($inTs > $now + 60 || ($outTs !== null && $outTs > $now + 60)) {
            return $fail('future');
        }
        if ($outTs !== null && $outTs <= $inTs) {
            return $fail('out_before_in');
        }
        $overlap = $db->prepare(
            'SELECT id FROM time_clock_punches
             WHERE user_id = ? AND id <> ?
               AND clock_in_at < ?
               AND (clock_out_at IS NULL OR clock_out_at > ?)
             LIMIT 1'
        );
        $overlap->execute([(int)$row['user_id'], $punchId, $outAt ?? '9999-12-31 23:59:59', $inAt]);
        if ($overlap->fetchColumn() !== false) {
            return $fail('overlap');
        }
        $already = $row['original_clock_in_at'] !== null && $row['original_clock_in_at'] !== '';
        $origIn = $already ? (string)$row['original_clock_in_at'] : (string)$row['clock_in_at'];
        $origOut = $already ? $row['original_clock_out_at'] : $row['clock_out_at'];
        $update = $db->prepare(
            'UPDATE time_clock_punches
             SET clock_in_at = ?, clock_out_at = ?, original_clock_in_at = ?, original_clock_out_at = ?,
                 override_note = ?, overridden_by_user_id = ?, overridden_at = ?
             WHERE id = ?' . ($mode === 'close' ? ' AND clock_out_at IS NULL' : '')
        );
        $update->execute([$inAt, $outAt, $origIn, $origOut, $note, $editorId, bakery_time_clock_stamp(), $punchId]);
        if ($mode === 'close' && $update->rowCount() !== 1) {
            return $fail('not_open');
        }
        if ($ownTx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        if (stripos($e->getMessage(), 'Duplicate') !== false) {
            return ['ok' => false, 'error' => 'already_in'];
        }
        error_log('time clock override failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'save_failed'];
    }
    return ['ok' => true];
}

/**
 * Replace the working times from the correction form (minutes, Pacific).
 *
 * @return array{ok: bool, error?: string}
 */
function bakery_time_clock_override(PDO $db, int $editorId, string $editorRole, int $punchId, string $inLocal, string $outLocal, string $note): array
{
    if (!in_array($editorRole, ['administrator', 'manager'], true) || $editorId <= 0) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    if (!bakery_time_clock_overrides_ready($db)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    if (trim($note) === '') {
        return ['ok' => false, 'error' => 'note_required'];
    }
    $inAt = bakery_time_clock_parse_local($inLocal);
    if ($inAt === null) {
        return ['ok' => false, 'error' => 'bad_time'];
    }
    $outAt = null;
    if (trim($outLocal) !== '') {
        $outAt = bakery_time_clock_parse_local($outLocal);
        if ($outAt === null) {
            return ['ok' => false, 'error' => 'bad_time'];
        }
    }
    return bakery_time_clock_save_punch($db, $editorId, $editorRole, $punchId, $inAt, $outAt, $note, 'edit');
}

/**
 * One-tap close for an open punch on the review list. The out time is the
 * same estimate as auto-close (last activity plus 15 minutes, otherwise
 * 8 hours, never past 12 hours or now). The clock in keeps its seconds.
 * The manager is recorded, and the original open punch is kept. If the
 * person clocks out first, the close is refused. Page reads do not call this.
 *
 * @return array{ok: bool, error?: string}
 */
function bakery_time_clock_review_close(PDO $db, int $editorId, string $editorRole, int $punchId, ?int $now = null): array
{
    if (!in_array($editorRole, ['administrator', 'manager'], true) || $editorId <= 0) {
        return ['ok' => false, 'error' => 'forbidden'];
    }
    if (!bakery_time_clock_overrides_ready($db)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    $stmt = $db->prepare(
        'SELECT id, user_id, clock_in_at, clock_out_at
         FROM time_clock_punches WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$punchId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $outRaw = $row['clock_out_at'] ?? null;
    if ($outRaw !== null && $outRaw !== '') {
        return ['ok' => false, 'error' => 'not_open'];
    }
    $inAt = (string)$row['clock_in_at'];
    $inTs = strtotime($inAt);
    if ($inTs === false) {
        return ['ok' => false, 'error' => 'bad_time'];
    }
    $now = $now ?? time();
    if (!bakery_time_clock_punch_is_stale($inTs, $now)) {
        return ['ok' => false, 'error' => 'not_stale'];
    }
    $activity = bakery_time_clock_last_activity_ts($db, (int)$row['user_id'], $inTs);
    $outTs = bakery_time_clock_autoclose_out_ts($inTs, $activity, $now);
    return bakery_time_clock_save_punch(
        $db,
        $editorId,
        $editorRole,
        $punchId,
        $inAt,
        date('Y-m-d H:i:s', $outTs),
        bakery_time_clock_review_note(),
        'close'
    );
}

/**
 * One-tap "Keep these times" for a closed review row. The times stay exactly
 * as recorded. The manager and the time of the decision are recorded with a
 * fixed note, through the same audited write as a typed correction.
 *
 * @return array{ok: bool, error?: string}
 */
function bakery_time_clock_review_keep(PDO $db, int $editorId, string $editorRole, int $punchId): array
{
    return bakery_time_clock_save_punch($db, $editorId, $editorRole, $punchId, null, null, bakery_time_clock_keep_note(), 'keep');
}

/**
 * Punches whose operating day is $date. A 10 PM clock-in belongs to the
 * next morning. One query, with a window that covers the evening before.
 *
 * @return list<array<string, mixed>>
 */
function bakery_time_clock_punches_for_operating_day(PDO $db, string $date): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date . ' 00:00:00') === false) {
        return [];
    }
    if (!bakery_time_clock_ready($db)) {
        return [];
    }
    $start = date('Y-m-d', strtotime($date . ' -1 day')) . ' 18:00:00';
    $end = $date . ' 18:00:00';
    $extra = '';
    $editorJoin = '';
    if (bakery_time_clock_overrides_ready($db)) {
        $extra = ', p.original_clock_in_at, p.original_clock_out_at, p.override_note, p.overridden_by_user_id, p.overridden_at, editor.display_name AS editor_name';
        $editorJoin = ' LEFT JOIN users editor ON editor.id = p.overridden_by_user_id';
    }
    $stmt = $db->prepare(
        'SELECT p.id, p.user_id, p.clock_in_at, p.clock_out_at, u.display_name, r.slug AS role_slug'
        . $extra . '
         FROM time_clock_punches p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN roles r ON r.id = u.role_id'
        . $editorJoin . '
         WHERE p.clock_in_at >= ? AND p.clock_in_at < ?
         ORDER BY p.clock_in_at ASC, u.display_name ASC'
    );
    $stmt->execute([$start, $end]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows)) {
        return [];
    }
    $kept = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $inTs = strtotime((string)($row['clock_in_at'] ?? ''));
        if ($inTs === false || bakery_time_clock_operating_day($inTs) !== $date) {
            continue;
        }
        $kept[] = $row;
    }
    return $kept;
}

function bakery_time_clock_csv_cell(string $value): string
{
    if ($value !== '' && preg_match('/^[=+\-@]/', $value) === 1) {
        $value = "'" . $value;
    }
    if (str_contains($value, '"') || str_contains($value, ',') || str_contains($value, "\n") || str_contains($value, "\r")) {
        return '"' . str_replace('"', '""', $value) . '"';
    }
    return $value;
}

/**
 * Weekly payroll CSV. Managers and administrators only.
 * Unreviewed estimates are listed and left out of the hours total.
 *
 * @return array{status: int, body: string, filename: string}
 */
function bakery_time_clock_payroll_csv(PDO $db, string $role, string $week, ?int $now = null): array
{
    if (!in_array($role, ['administrator', 'manager'], true)) {
        return ['status' => 403, 'body' => '', 'filename' => ''];
    }
    $monday = bakery_time_clock_week_monday($week, $now);
    $sunday = date('Y-m-d', strtotime($monday . ' +6 days'));
    $filename = 'payroll-' . $monday . '.csv';
    $header = [
        bakery_time_clock_t('time_clock.csv_person'),
        bakery_time_clock_t('time_clock.csv_role'),
        bakery_time_clock_t('time_clock.csv_day'),
        bakery_time_clock_t('time_clock.csv_in'),
        bakery_time_clock_t('time_clock.csv_out'),
        bakery_time_clock_t('time_clock.csv_hours'),
        bakery_time_clock_t('time_clock.csv_flags'),
    ];
    $lines = [implode(',', array_map('bakery_time_clock_csv_cell', $header))];
    if (!bakery_time_clock_ready($db)) {
        $lines[] = implode(',', array_map('bakery_time_clock_csv_cell', [
            bakery_time_clock_t('time_clock.csv_total'),
            '',
            '',
            '',
            '',
            '0.00',
            '',
        ]));
        return ['status' => 200, 'body' => implode("\n", $lines) . "\n", 'filename' => $filename];
    }
    $now = $now ?? time();
    $start = date('Y-m-d', strtotime($monday . ' -1 day')) . ' 18:00:00';
    $end = date('Y-m-d', strtotime($sunday . ' +1 day')) . ' 18:00:00';
    $extra = '';
    $editorJoin = '';
    if (bakery_time_clock_overrides_ready($db)) {
        $extra = ', p.override_note, p.overridden_by_user_id, p.overridden_at, editor.display_name AS editor_name';
        $editorJoin = ' LEFT JOIN users editor ON editor.id = p.overridden_by_user_id';
    }
    $stmt = $db->prepare(
        'SELECT p.id, p.user_id, p.clock_in_at, p.clock_out_at, u.display_name, r.slug AS role_slug'
        . $extra . '
         FROM time_clock_punches p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN roles r ON r.id = u.role_id'
        . $editorJoin . '
         WHERE p.clock_in_at >= ? AND p.clock_in_at < ?
         ORDER BY u.display_name ASC, p.clock_in_at ASC'
    );
    $stmt->execute([$start, $end]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $totalMinutes = 0;
    $unreviewed = 0;
    foreach (is_array($rows) ? $rows : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $inTs = strtotime((string)($row['clock_in_at'] ?? ''));
        if ($inTs === false) {
            continue;
        }
        $day = bakery_time_clock_operating_day($inTs);
        if ($day < $monday || $day > $sunday) {
            continue;
        }
        $row['flags'] = bakery_time_clock_flags($row, $now);
        $outRaw = $row['clock_out_at'] ?? null;
        $open = $outRaw === null || $outRaw === '';
        $counted = !$open && bakery_time_clock_counts_for_payroll($row, $now);
        $minutes = bakery_time_clock_minutes(
            (string)$row['clock_in_at'],
            $open ? null : (string)$outRaw,
            $now
        );
        $hours = $counted ? number_format($minutes / 60, 2, '.', '') : '';
        if ($counted) {
            $totalMinutes += $minutes;
        } else {
            $unreviewed++;
        }
        $flagBits = [];
        if ($open) {
            $flagBits[] = bakery_t('time_clock.still_in');
        }
        if (!$counted) {
            $flagBits[] = bakery_t('time_clock.needs_review');
        }
        if (bakery_time_clock_is_estimated($row) && !bakery_time_clock_manager_decided($row)) {
            $flagBits[] = bakery_time_clock_t('time_clock.flag_estimated');
        }
        $editor = trim((string)($row['editor_name'] ?? ''));
        if ($editor !== '') {
            $flagBits[] = bakery_time_clock_changed_by_label($editor);
        }
        $roleSlug = (string)($row['role_slug'] ?? '');
        $roleLabel = function_exists('bakery_navigation_role_label')
            ? bakery_navigation_role_label($roleSlug)
            : $roleSlug;
        $lines[] = implode(',', array_map('bakery_time_clock_csv_cell', [
            (string)($row['display_name'] ?? ''),
            $roleLabel,
            $day,
            (string)$row['clock_in_at'],
            $outRaw !== null && $outRaw !== '' ? (string)$outRaw : '',
            $hours,
            implode('; ', $flagBits),
        ]));
    }
    $lines[] = implode(',', array_map('bakery_time_clock_csv_cell', [
        bakery_time_clock_t('time_clock.csv_total'),
        '',
        '',
        '',
        '',
        number_format($totalMinutes / 60, 2, '.', ''),
        '',
    ]));
    $lines[] = implode(',', array_map('bakery_time_clock_csv_cell', [
        bakery_time_clock_t('time_clock.csv_unreviewed'),
        '',
        '',
        '',
        '',
        (string)$unreviewed,
        '',
    ]));
    return ['status' => 200, 'body' => implode("\n", $lines) . "\n", 'filename' => $filename];
}
