<?php
/**
 * COD cash turn-in: one canonical amount per driver per operating day.
 * Collected cash still lives on daily_orders.amount_collected; this table
 * only records what HQ received from the driver.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

function bakery_cod_turnins_ready(PDO $db): bool
{
    return function_exists('table_exists') && table_exists($db, 'cod_turnins');
}

/**
 * Upsert turned-in amount for a driver/day. Returns the row id.
 */
function bakery_cod_turnin_record(PDO $db, int $driverId, string $date, float $amount, int $userId, array $context = []): int
{
    if ($driverId <= 0) {
        throw new InvalidArgumentException('Driver is required for COD turn-in');
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Turn-in date must be Y-m-d');
    }
    if ($amount < 0) {
        throw new InvalidArgumentException('Turn-in amount cannot be negative');
    }
    if (!bakery_cod_turnins_ready($db)) {
        throw new RuntimeException('COD turn-in table is not installed. Run migration 080.');
    }
    $previous = bakery_cod_turnin_get($db, $driverId, $date);
    $amount = round($amount, 2);
    $userId = $userId > 0 ? $userId : null;
    $stmt = $db->prepare(
        'INSERT INTO cod_turnins (driver_id, turnin_date, amount, recorded_by_user_id)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           amount = VALUES(amount),
           recorded_by_user_id = VALUES(recorded_by_user_id),
           recorded_at = CURRENT_TIMESTAMP'
    );
    $stmt->execute([$driverId, $date, $amount, $userId]);
    $idStmt = $db->prepare('SELECT id FROM cod_turnins WHERE driver_id = ? AND turnin_date = ? LIMIT 1');
    $idStmt->execute([$driverId, $date]);
    $id = (int)$idStmt->fetchColumn();
    if ($id <= 0) {
        throw new RuntimeException('COD turn-in did not persist');
    }
    if (function_exists('bakery_record_operational_event')) {
        bakery_record_operational_event($db, 'cod_turnin_recorded', 'COD turn-in $' . number_format($amount, 2), [
            'operational_date' => $date,
            'driver_id' => $driverId,
            'actor_user_id' => $userId,
            'metadata' => array_merge([
                'cod_turnin_id' => $id,
                'amount' => $amount,
                'before' => ['amount' => $previous],
                'after' => ['amount' => $amount],
            ], $context),
        ]);
    }
    return $id;
}

/** @return float|null */
function bakery_cod_turnin_get(PDO $db, int $driverId, string $date): ?float
{
    if ($driverId <= 0 || !bakery_cod_turnins_ready($db)) {
        return null;
    }
    $stmt = $db->prepare('SELECT amount FROM cod_turnins WHERE driver_id = ? AND turnin_date = ? LIMIT 1');
    $stmt->execute([$driverId, $date]);
    $raw = $stmt->fetchColumn();
    if ($raw === false || $raw === null) {
        return null;
    }
    return round((float)$raw, 2);
}

/**
 * @return array<int,float> driver_id => amount
 */
function bakery_cod_turnins_for_date(PDO $db, string $date): array
{
    if (!bakery_cod_turnins_ready($db)) {
        return [];
    }
    $stmt = $db->prepare('SELECT driver_id, amount FROM cod_turnins WHERE turnin_date = ?');
    $stmt->execute([$date]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['driver_id']] = round((float)$row['amount'], 2);
    }
    return $out;
}

/**
 * One turn-in row, with the recorder's name and role. Read only.
 *
 * @return array{id:int,driver_id:int,turnin_date:string,amount:float,recorded_by_user_id:?int,recorded_at:string,recorded_by_name:string,recorded_by_role:string,driver_name:string}|null
 */
function bakery_cod_turnin_get_with_recorder(PDO $db, int $driverId, string $date): ?array
{
    if ($driverId <= 0 || !bakery_cod_turnins_ready($db)) {
        return null;
    }
    $rows = bakery_cod_turnin_recorder_rows($db, $date, $driverId);
    return $rows[$driverId] ?? null;
}

/**
 * Every turn-in for a date, with the recorder's name and role. One query.
 *
 * @return array<int, array{id:int,driver_id:int,turnin_date:string,amount:float,recorded_by_user_id:?int,recorded_at:string,recorded_by_name:string,recorded_by_role:string,driver_name:string}>
 */
function bakery_cod_turnins_with_recorder_for_date(PDO $db, string $date): array
{
    if (!bakery_cod_turnins_ready($db)) {
        return [];
    }
    return bakery_cod_turnin_recorder_rows($db, $date, 0);
}

/**
 * @return array<int, array{id:int,driver_id:int,turnin_date:string,amount:float,recorded_by_user_id:?int,recorded_at:string,recorded_by_name:string,recorded_by_role:string,driver_name:string}>
 */
function bakery_cod_turnin_recorder_rows(PDO $db, string $date, int $driverId): array
{
    $usersReady = function_exists('table_exists') && table_exists($db, 'users') && table_exists($db, 'roles');
    $driversReady = function_exists('table_exists') && table_exists($db, 'drivers');
    $nameSql = $usersReady ? "COALESCE(u.display_name, '')" : "''";
    $roleSql = $usersReady ? "COALESCE(r.slug, '')" : "''";
    $driverSql = $driversReady ? "COALESCE(d.name, '')" : "''";
    $joinSql = $usersReady
        ? 'LEFT JOIN users u ON u.id = ct.recorded_by_user_id LEFT JOIN roles r ON r.id = u.role_id'
        : '';
    if ($driversReady) {
        $joinSql .= ' LEFT JOIN drivers d ON d.id = ct.driver_id';
    }
    $sql = "SELECT ct.id, ct.driver_id, ct.turnin_date, ct.amount, ct.recorded_by_user_id, ct.recorded_at,
                   {$nameSql} AS recorded_by_name, {$roleSql} AS recorded_by_role, {$driverSql} AS driver_name
            FROM cod_turnins ct
            {$joinSql}
            WHERE ct.turnin_date = ?";
    $params = [$date];
    if ($driverId > 0) {
        $sql .= ' AND ct.driver_id = ?';
        $params[] = $driverId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['driver_id'];
        $userId = $row['recorded_by_user_id'];
        $out[$id] = [
            'id' => (int)$row['id'],
            'driver_id' => $id,
            'turnin_date' => (string)$row['turnin_date'],
            'amount' => round((float)$row['amount'], 2),
            'recorded_by_user_id' => ($userId === null || $userId === '') ? null : (int)$userId,
            'recorded_at' => (string)($row['recorded_at'] ?? ''),
            'recorded_by_name' => (string)($row['recorded_by_name'] ?? ''),
            'recorded_by_role' => (string)($row['recorded_by_role'] ?? ''),
            'driver_name' => (string)($row['driver_name'] ?? ''),
        ];
    }
    return $out;
}
