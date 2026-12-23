<?php
/**
 * Customer delivery issue / service resolution workflow.
 *
 * Issues are claims tied to a delivery — they do not overwrite fulfillment records.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/customer_delivery.php';
require_once __DIR__ . '/operational_timeline.php';
require_once __DIR__ . '/customer_notifications.php';

/** Ensure issue table exists (idempotent). */
function bakery_delivery_issues_ensure_schema(PDO $db) {
    static $done = false;
    if ($done) {
        return;
    }
    if (!function_exists('bakery_runtime_schema_ddl_allowed') || !bakery_runtime_schema_ddl_allowed()) {
        $done = true;
        return;
    }
    if (!table_exists($db, 'customer_delivery_issues')) {
        $path = dirname(__DIR__) . '/database/schema/026_customer_delivery_issues.sql';
        if (is_readable($path) && function_exists('bakery_run_sql_file')) {
            bakery_run_sql_file($db, $path);
        } elseif (is_readable($path)) {
            $sql = file_get_contents($path);
            if ($sql !== false) {
                foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', $sql))) as $statement) {
                    if ($statement !== '') {
                        try {
                            $db->exec($statement);
                        } catch (Throwable $e) {
                            // Idempotent.
                        }
                    }
                }
            }
        }
    }
    $done = true;
}

/** @return array<string, array{label_key:string,needs_product:bool}> */
function bakery_delivery_issue_categories() {
    return [
        'missing_quantity' => ['label_key' => 'issue.cat_missing_quantity', 'needs_product' => true],
        'wrong_product' => ['label_key' => 'issue.cat_wrong_product', 'needs_product' => true],
        'damaged' => ['label_key' => 'issue.cat_damaged', 'needs_product' => true],
        'quality' => ['label_key' => 'issue.cat_quality', 'needs_product' => true],
        'delivery_problem' => ['label_key' => 'issue.cat_delivery_problem', 'needs_product' => false],
        'billing' => ['label_key' => 'issue.cat_billing', 'needs_product' => false],
        'other' => ['label_key' => 'issue.cat_other', 'needs_product' => false],
    ];
}

function bakery_delivery_issue_category_label($category) {
    $cats = bakery_delivery_issue_categories();
    if (!isset($cats[$category])) {
        return ucfirst(str_replace('_', ' ', (string)$category));
    }
    return bakery_t($cats[$category]['label_key']);
}

/** @return array<string, array{label_key:string,tone:string}> */
function bakery_delivery_issue_status_meta() {
    return [
        'submitted' => ['label_key' => 'issue.status_submitted', 'tone' => 'info'],
        'under_review' => ['label_key' => 'issue.status_under_review', 'tone' => 'warn'],
        'resolved' => ['label_key' => 'issue.status_resolved', 'tone' => 'ok'],
        'closed' => ['label_key' => 'issue.status_closed', 'tone' => 'muted'],
    ];
}

function bakery_delivery_issue_status_label($status) {
    $meta = bakery_delivery_issue_status_meta();
    return bakery_t($meta[$status]['label_key'] ?? 'issue.status_submitted');
}

function bakery_delivery_issue_assert_ownership(PDO $db, int $customerId, int $issueId) {
    bakery_delivery_issues_ensure_schema($db);
    if ($customerId <= 0 || $issueId <= 0) {
        throw new InvalidArgumentException('Invalid issue reference');
    }
    $stmt = $db->prepare(
        'SELECT ci.*, p.name AS product_name, c.name AS customer_name
         FROM customer_delivery_issues ci
         JOIN customers c ON c.id = ci.customer_id
         LEFT JOIN products p ON p.id = ci.product_id
         WHERE ci.id = ? AND ci.customer_id = ?
         LIMIT 1'
    );
    $stmt->execute([$issueId, $customerId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Issue not found');
    }
    return $row;
}

/** Issues for one delivery (customer-scoped). */
function bakery_delivery_issues_for_delivery(PDO $db, int $customerId, int $dailyOrderId) {
    bakery_delivery_issues_ensure_schema($db);
    if (!table_exists($db, 'customer_delivery_issues')) {
        return [];
    }
    bakery_customer_delivery_assert_ownership($db, $customerId, $dailyOrderId);
    $stmt = $db->prepare(
        'SELECT ci.*, p.name AS product_name
         FROM customer_delivery_issues ci
         LEFT JOIN products p ON p.id = ci.product_id
         WHERE ci.customer_id = ? AND ci.daily_order_id = ?
         ORDER BY ci.created_at DESC'
    );
    $stmt->execute([$customerId, $dailyOrderId]);
    return array_map('bakery_delivery_issue_format_row', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function bakery_delivery_issue_format_row(array $row) {
    $status = (string)($row['status'] ?? 'submitted');
    $meta = bakery_delivery_issue_status_meta();
    return [
        'id' => (int)$row['id'],
        'customer_id' => (int)$row['customer_id'],
        'daily_order_id' => (int)$row['daily_order_id'],
        'order_date' => (string)$row['order_date'],
        'product_id' => $row['product_id'] !== null ? (int)$row['product_id'] : null,
        'product_name' => $row['product_name'] ?? null,
        'category' => (string)$row['category'],
        'category_label' => bakery_delivery_issue_category_label((string)$row['category']),
        'ordered_quantity' => $row['ordered_quantity'] !== null ? (int)$row['ordered_quantity'] : null,
        'driver_delivered_quantity' => $row['driver_delivered_quantity'] !== null ? (int)$row['driver_delivered_quantity'] : null,
        'customer_reported_quantity' => $row['customer_reported_quantity'] !== null ? (int)$row['customer_reported_quantity'] : null,
        'description' => (string)$row['description'],
        'status' => $status,
        'status_label' => bakery_delivery_issue_status_label($status),
        'status_tone' => $meta[$status]['tone'] ?? 'info',
        'credit_recommendation' => (string)($row['credit_recommendation'] ?? 'none'),
        'credit_pieces' => $row['credit_pieces'] !== null ? (int)$row['credit_pieces'] : null,
        'resolution_note' => $row['resolution_note'] ?? null,
        'created_at' => (string)$row['created_at'],
        'created_at_label' => format_date($row['created_at'], 'M j, Y g:i A'),
        'resolved_at' => $row['resolved_at'] ?? null,
        'resolved_at_label' => !empty($row['resolved_at']) ? format_date($row['resolved_at'], 'M j, Y g:i A') : null,
    ];
}

/**
 * Submit a delivery issue from the customer portal.
 *
 * @param array<string, mixed> $customer
 * @return array<string, mixed>
 */
function bakery_delivery_issue_submit(PDO $db, array $customer, int $dailyOrderId, array $input) {
    bakery_delivery_issues_ensure_schema($db);
    $customerId = (int)$customer['id'];
    $order = bakery_customer_delivery_assert_ownership($db, $customerId, $dailyOrderId);

    if (empty($order['delivery_confirmed_at'])) {
        throw new InvalidArgumentException(bakery_t('issue.error_not_delivered'));
    }

    $category = trim((string)($input['category'] ?? ''));
    $cats = bakery_delivery_issue_categories();
    if (!isset($cats[$category])) {
        throw new InvalidArgumentException(bakery_t('issue.error_invalid_category'));
    }

    $description = trim((string)($input['description'] ?? ''));
    if ($description === '') {
        throw new InvalidArgumentException(bakery_t('issue.error_description_required'));
    }
    if (strlen($description) > 2000) {
        throw new InvalidArgumentException(bakery_t('issue.error_description_too_long'));
    }

    $productId = isset($input['product_id']) ? (int)$input['product_id'] : null;
    $orderedQty = null;
    $driverQty = null;
    $reportedQty = isset($input['customer_reported_quantity']) && $input['customer_reported_quantity'] !== ''
        ? (int)$input['customer_reported_quantity']
        : null;

    if ($cats[$category]['needs_product'] || $productId > 0) {
        if ($productId <= 0) {
            throw new InvalidArgumentException(bakery_t('issue.error_product_required'));
        }
        $items = bakery_customer_delivery_items($db, $dailyOrderId);
        $matched = null;
        foreach ($items as $item) {
            if ((int)$item['product_id'] === $productId) {
                $matched = $item;
                break;
            }
        }
        if (!$matched) {
            throw new InvalidArgumentException(bakery_t('issue.error_product_not_on_delivery'));
        }
        $orderedQty = (int)$matched['quantity'];
        $driverQty = $matched['delivered_quantity'] !== null ? (int)$matched['delivered_quantity'] : null;
    }

    if ($reportedQty !== null && $reportedQty < 0) {
        throw new InvalidArgumentException(bakery_t('issue.error_invalid_quantity'));
    }

    $creditRequested = !empty($input['credit_requested']);
    $creditRecommendation = $creditRequested ? 'requested' : 'none';
    $creditPieces = null;
    if ($creditRequested && $reportedQty !== null && $driverQty !== null && $driverQty > $reportedQty) {
        $creditPieces = $driverQty - $reportedQty;
    }

    $stmt = $db->prepare(
        'INSERT INTO customer_delivery_issues
            (customer_id, daily_order_id, order_date, product_id, category,
             ordered_quantity, driver_delivered_quantity, customer_reported_quantity,
             description, status, credit_recommendation, credit_pieces)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $customerId,
        $dailyOrderId,
        (string)$order['order_date'],
        $productId > 0 ? $productId : null,
        $category,
        $orderedQty,
        $driverQty,
        $reportedQty,
        $description,
        'submitted',
        $creditRecommendation,
        $creditPieces,
    ]);
    $issueId = (int)$db->lastInsertId();

    $productName = '';
    if ($productId > 0) {
        $pStmt = $db->prepare('SELECT name FROM products WHERE id = ? LIMIT 1');
        $pStmt->execute([$productId]);
        $productName = (string)($pStmt->fetchColumn() ?: '');
    }

    $summary = $customer['name'] . ' reported a delivery issue (' . bakery_delivery_issue_category_label($category) . ')';
    bakery_record_operational_event($db, BAKERY_OP_PORTAL_ISSUE_SUBMITTED, $summary, [
        'actor_role' => 'customer_portal',
        'customer_id' => $customerId,
        'daily_order_id' => $dailyOrderId,
        'operational_date' => (string)$order['order_date'],
        'metadata' => [
            'issue_id' => $issueId,
            'category' => $category,
            'product_id' => $productId > 0 ? $productId : null,
            'product_name' => $productName !== '' ? $productName : null,
            'ordered_quantity' => $orderedQty,
            'driver_delivered_quantity' => $driverQty,
            'customer_reported_quantity' => $reportedQty,
            'credit_recommendation' => $creditRecommendation,
            'credit_pieces' => $creditPieces,
        ],
    ]);

    if (function_exists('bakery_customer_notify_issue_submitted')) {
        bakery_customer_notify_issue_submitted($db, $customer, $issueId, (string)$order['order_date']);
    }

    $issue = bakery_delivery_issue_assert_ownership($db, $customerId, $issueId);
    return bakery_delivery_issue_format_row($issue);
}

/**
 * Staff/recovery handoff into the Service Issues queue. Does not require
 * delivery_confirmed_at (failed stops never confirmed). Never mutates invoices.
 *
 * @param array<string,mixed> $case delivery_recovery_cases row (+ optional customer_id)
 * @param array<string,mixed> $input category, description, credit_requested
 * @return array<string,mixed>
 */
function bakery_delivery_issue_submit_from_recovery(PDO $db, array $case, array $input = []): array
{
    bakery_delivery_issues_ensure_schema($db);
    $dailyOrderId = (int)($case['daily_order_id'] ?? 0);
    if ($dailyOrderId <= 0) {
        throw new InvalidArgumentException('Recovery case is missing a daily order');
    }
    $customerId = (int)($case['customer_id'] ?? 0);
    $orderDate = (string)($case['delivery_date'] ?? '');
    $orderStmt = $db->prepare(
        'SELECT id, customer_id, order_date, delivery_confirmed_at FROM daily_orders WHERE id = ? LIMIT 1'
    );
    $orderStmt->execute([$dailyOrderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new InvalidArgumentException('Daily order not found for recovery credit');
    }
    if ($customerId <= 0) {
        $customerId = (int)$order['customer_id'];
    }
    if ($orderDate === '') {
        $orderDate = (string)$order['order_date'];
    }
    $custStmt = $db->prepare('SELECT id, name FROM customers WHERE id = ? LIMIT 1');
    $custStmt->execute([$customerId]);
    $customer = $custStmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new InvalidArgumentException('Customer not found for recovery credit');
    }

    $category = trim((string)($input['category'] ?? 'delivery_problem'));
    $cats = bakery_delivery_issue_categories();
    if (!isset($cats[$category])) {
        $category = 'delivery_problem';
    }
    $description = trim((string)($input['description'] ?? ''));
    if ($description === '') {
        $reason = (string)($case['failure_reason'] ?? 'delivery_problem');
        $note = trim((string)($input['manager_note'] ?? $case['manager_note'] ?? ''));
        $description = 'Failed-stop recovery credit review (' . str_replace('_', ' ', $reason) . ')'
            . ($note !== '' ? ': ' . $note : '');
    }
    if (strlen($description) > 2000) {
        $description = substr($description, 0, 2000);
    }

    $stmt = $db->prepare(
        'INSERT INTO customer_delivery_issues
            (customer_id, daily_order_id, order_date, product_id, category,
             ordered_quantity, driver_delivered_quantity, customer_reported_quantity,
             description, status, credit_recommendation, credit_pieces)
         VALUES (?, ?, ?, NULL, ?, NULL, NULL, NULL, ?, ?, ?, NULL)'
    );
    $stmt->execute([
        $customerId,
        $dailyOrderId,
        $orderDate,
        $category,
        $description,
        'submitted',
        !empty($input['credit_requested']) ? 'requested' : 'requested',
    ]);
    $issueId = (int)$db->lastInsertId();

    $summary = $customer['name'] . ' recovery credit queued (' . bakery_delivery_issue_category_label($category) . ')';
    bakery_record_operational_event($db, BAKERY_OP_PORTAL_ISSUE_SUBMITTED, $summary, [
        'actor_role' => function_exists('bakery_current_user')
            ? (string)(bakery_current_user()['role_slug'] ?? 'manager')
            : 'manager',
        'customer_id' => $customerId,
        'daily_order_id' => $dailyOrderId,
        'operational_date' => $orderDate,
        'metadata' => [
            'issue_id' => $issueId,
            'category' => $category,
            'credit_recommendation' => 'requested',
            'recovery_case_id' => (int)($case['id'] ?? 0) ?: null,
            'source' => 'delivery_recovery',
        ],
    ]);

    if (function_exists('bakery_delivery_issue_get_manager')) {
        return bakery_delivery_issue_get_manager($db, $issueId);
    }
    return [
        'id' => $issueId,
        'customer_id' => $customerId,
        'daily_order_id' => $dailyOrderId,
        'order_date' => $orderDate,
        'category' => $category,
        'status' => 'submitted',
        'credit_recommendation' => 'requested',
    ];
}

/** Manager queue: open issues. */
function bakery_delivery_issues_manager_queue(PDO $db, array $filters = []) {
    bakery_delivery_issues_ensure_schema($db);
    if (!table_exists($db, 'customer_delivery_issues')) {
        return [];
    }

    $status = trim((string)($filters['status'] ?? 'open'));
    $limit = max(1, min(200, (int)($filters['limit'] ?? 50)));
    $customerId = max(0, (int)($filters['customer_id'] ?? 0));

    $where = ['1=1'];
    $params = [];

    if ($status === 'open') {
        $where[] = "ci.status IN ('submitted', 'under_review')";
    } elseif ($status !== 'all') {
        $where[] = 'ci.status = ?';
        $params[] = $status;
    }

    if ($customerId > 0) {
        $where[] = 'ci.customer_id = ?';
        $params[] = $customerId;
    }

    $sql = 'SELECT ci.*, c.name AS customer_name, p.name AS product_name,
                   do.delivery_confirmed_at, do.delivered_pieces, do.credits_taken_back
            FROM customer_delivery_issues ci
            JOIN customers c ON c.id = ci.customer_id
            JOIN daily_orders do ON do.id = ci.daily_order_id
            LEFT JOIN products p ON p.id = ci.product_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY
                CASE ci.status WHEN \'submitted\' THEN 0 WHEN \'under_review\' THEN 1 ELSE 2 END,
                ci.created_at ASC
            LIMIT ' . $limit;

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $results = [];
    foreach ($rows as $row) {
        $formatted = bakery_delivery_issue_format_row($row);
        $formatted['customer_name'] = (string)$row['customer_name'];
        $formatted['invoice_number'] = function_exists('bakery_billing_invoice_number')
            ? bakery_billing_invoice_number((int)$row['daily_order_id'], (string)$row['order_date'])
            : null;
        $formatted['delivery_url'] = BASE_URL . 'complete_delivery.php?order_id=' . (int)$row['daily_order_id'];
        $formatted['customer_url'] = BASE_URL . 'customer_record.php?customer_id=' . (int)$row['customer_id'];
        $formatted['invoice_url'] = BASE_URL . 'billing_center.php?panel=invoices&invoice_id=' . (int)$row['daily_order_id'];
        $formatted['timeline_url'] = BASE_URL . 'operational_timeline.php?daily_order_id=' . (int)$row['daily_order_id'];
        $results[] = $formatted;
    }
    return $results;
}

function bakery_delivery_issues_open_count(PDO $db) {
    bakery_delivery_issues_ensure_schema($db);
    if (!table_exists($db, 'customer_delivery_issues')) {
        return 0;
    }
    $stmt = $db->query(
        "SELECT COUNT(*) FROM customer_delivery_issues WHERE status IN ('submitted', 'under_review')"
    );
    return (int)$stmt->fetchColumn();
}

function bakery_delivery_issue_get_manager(PDO $db, int $issueId) {
    bakery_delivery_issues_ensure_schema($db);
    $stmt = $db->prepare(
        'SELECT ci.*, c.name AS customer_name, p.name AS product_name,
                do.delivery_confirmed_at, do.delivered_pieces, do.credits_taken_back,
                do.delivery_order_total
         FROM customer_delivery_issues ci
         JOIN customers c ON c.id = ci.customer_id
         JOIN daily_orders do ON do.id = ci.daily_order_id
         LEFT JOIN products p ON p.id = ci.product_id
         WHERE ci.id = ?
         LIMIT 1'
    );
    $stmt->execute([$issueId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Issue not found');
    }
    $formatted = bakery_delivery_issue_format_row($row);
    $formatted['customer_name'] = (string)$row['customer_name'];
    $formatted['internal_note'] = $row['internal_note'] ?? null;
    $formatted['invoice_number'] = function_exists('bakery_billing_invoice_number')
        ? bakery_billing_invoice_number((int)$row['daily_order_id'], (string)$row['order_date'])
        : null;
    $formatted['delivery_confirmed_at'] = $row['delivery_confirmed_at'] ?? null;
    $formatted['delivery_order_total'] = $row['delivery_order_total'] ?? null;
    $formatted['delivery_url'] = BASE_URL . 'complete_delivery.php?order_id=' . (int)$row['daily_order_id'];
    $formatted['customer_url'] = BASE_URL . 'customer_record.php?customer_id=' . (int)$row['customer_id'];
    $formatted['invoice_url'] = BASE_URL . 'billing_center.php?panel=invoices&invoice_id=' . (int)$row['daily_order_id'];
    $formatted['timeline_url'] = BASE_URL . 'operational_timeline.php?daily_order_id=' . (int)$row['daily_order_id'];
    return $formatted;
}

/** Manager marks issue under review. */
function bakery_delivery_issue_start_review(PDO $db, int $issueId, ?int $userId = null) {
    bakery_delivery_issues_ensure_schema($db);
    $issue = bakery_delivery_issue_get_manager($db, $issueId);
    if ($issue['status'] !== 'submitted') {
        return $issue;
    }

    $stmt = $db->prepare(
        "UPDATE customer_delivery_issues
         SET status = 'under_review', assigned_to_user_id = COALESCE(?, assigned_to_user_id)
         WHERE id = ? AND status = 'submitted'"
    );
    $stmt->execute([$userId, $issueId]);

    bakery_record_operational_event($db, BAKERY_OP_PORTAL_ISSUE_REVIEW_STARTED,
        'Issue #' . $issueId . ' under review',
        [
            'customer_id' => (int)$issue['customer_id'],
            'daily_order_id' => (int)$issue['daily_order_id'],
            'operational_date' => (string)$issue['order_date'],
            'metadata' => ['issue_id' => $issueId],
        ]
    );

    return bakery_delivery_issue_get_manager($db, $issueId);
}

/**
 * Resolve a delivery issue. Does not modify delivery/invoice records.
 *
 * @param array<string, mixed> $input
 */
function bakery_delivery_issue_resolve(PDO $db, int $issueId, array $input, ?int $userId = null) {
    bakery_delivery_issues_ensure_schema($db);
    $issue = bakery_delivery_issue_get_manager($db, $issueId);

    $status = trim((string)($input['status'] ?? 'resolved'));
    if (!in_array($status, ['resolved', 'closed'], true)) {
        throw new InvalidArgumentException('Invalid resolution status');
    }

    $resolutionNote = trim((string)($input['resolution_note'] ?? ''));
    if ($resolutionNote === '') {
        throw new InvalidArgumentException(bakery_t('issue.error_resolution_required'));
    }

    $internalNote = trim((string)($input['internal_note'] ?? ''));
    $creditRec = trim((string)($input['credit_recommendation'] ?? $issue['credit_recommendation']));
    if (!in_array($creditRec, ['none', 'requested', 'recommended'], true)) {
        $creditRec = 'none';
    }
    $creditPieces = isset($input['credit_pieces']) && $input['credit_pieces'] !== ''
        ? max(0, (int)$input['credit_pieces'])
        : ($issue['credit_pieces'] ?? null);

    $stmt = $db->prepare(
        'UPDATE customer_delivery_issues
         SET status = ?, resolution_note = ?, internal_note = ?,
             credit_recommendation = ?, credit_pieces = ?,
             resolved_by_user_id = ?, resolved_at = NOW()
         WHERE id = ?'
    );
    $stmt->execute([
        $status,
        $resolutionNote,
        $internalNote !== '' ? $internalNote : null,
        $creditRec,
        $creditPieces,
        $userId,
        $issueId,
    ]);

    bakery_record_operational_event($db, BAKERY_OP_PORTAL_ISSUE_RESOLVED,
        'Issue #' . $issueId . ' ' . $status,
        [
            'customer_id' => (int)$issue['customer_id'],
            'daily_order_id' => (int)$issue['daily_order_id'],
            'operational_date' => (string)$issue['order_date'],
            'metadata' => [
                'issue_id' => $issueId,
                'status' => $status,
                'credit_recommendation' => $creditRec,
                'credit_pieces' => $creditPieces,
                'billing_note' => $creditRec !== 'none'
                    ? 'Credit adjustment requires manual billing action. Delivery record unchanged.'
                    : null,
            ],
        ]
    );

    if (function_exists('bakery_customer_notify_issue_resolved')) {
        $custStmt = $db->prepare('SELECT id, name FROM customers WHERE id = ? LIMIT 1');
        $custStmt->execute([(int)$issue['customer_id']]);
        $customer = $custStmt->fetch(PDO::FETCH_ASSOC);
        if ($customer) {
            bakery_customer_notify_issue_resolved($db, $customer, $issueId, $resolutionNote, (string)$issue['order_date']);
        }
    }

    return bakery_delivery_issue_get_manager($db, $issueId);
}

/**
 * Customer change requests for the Service Issues screen.
 * Open (pending) rows come first, then newest first.
 *
 * @param array{status?:string,limit?:int,customer_id?:int} $filters
 * @return list<array<string,mixed>>
 */
function bakery_change_requests_manager_list(PDO $db, array $filters = []): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'customer_change_requests')) {
        return [];
    }

    $status = trim((string)($filters['status'] ?? 'open'));
    $limit = max(1, min(200, (int)($filters['limit'] ?? 100)));
    $customerId = max(0, (int)($filters['customer_id'] ?? 0));

    $where = ['1=1'];
    $params = [];
    if ($status === 'open') {
        $where[] = "r.status = 'pending'";
    } elseif ($status !== 'all' && in_array($status, ['pending', 'resolved', 'declined'], true)) {
        $where[] = 'r.status = ?';
        $params[] = $status;
    }
    if ($customerId > 0) {
        $where[] = 'r.customer_id = ?';
        $params[] = $customerId;
    }

    $sql = 'SELECT r.*, c.name AS customer_name
            FROM customer_change_requests r
            JOIN customers c ON c.id = r.customer_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY
                CASE r.status WHEN \'pending\' THEN 0 ELSE 1 END,
                r.created_at DESC,
                r.id DESC
            LIMIT ' . $limit;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    return array_map('bakery_change_request_format_row', $rows);
}

function bakery_change_requests_open_count(PDO $db): int
{
    if (!function_exists('table_exists') || !table_exists($db, 'customer_change_requests')) {
        return 0;
    }
    $stmt = $db->query("SELECT COUNT(*) FROM customer_change_requests WHERE status = 'pending'");
    return (int)$stmt->fetchColumn();
}

/**
 * @return array<string,mixed>
 */
function bakery_change_request_get_manager(PDO $db, int $requestId): array
{
    if ($requestId <= 0 || !function_exists('table_exists') || !table_exists($db, 'customer_change_requests')) {
        throw new RuntimeException(bakery_service_issues_text('issue.request_not_found', [], 'Request not found.', 'No se encontró la solicitud.'));
    }
    $stmt = $db->prepare(
        'SELECT r.*, c.name AS customer_name
         FROM customer_change_requests r
         JOIN customers c ON c.id = r.customer_id
         WHERE r.id = ?
         LIMIT 1'
    );
    $stmt->execute([$requestId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException(bakery_service_issues_text('issue.request_not_found', [], 'Request not found.', 'No se encontró la solicitud.'));
    }
    return bakery_change_request_format_row($row);
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function bakery_change_request_format_row(array $row): array
{
    $status = (string)($row['status'] ?? 'pending');
    $meta = [];
    if (!empty($row['metadata'])) {
        $decoded = json_decode((string)$row['metadata'], true);
        if (is_array($decoded)) {
            $meta = $decoded;
        }
    }
    $type = (string)($row['request_type'] ?? 'delivery_change');
    $typeKey = $type === 'account_change' ? 'issue.request_type_account' : 'issue.request_type_delivery';
    $statusKey = [
        'pending' => 'issue.request_status_pending',
        'resolved' => 'issue.request_status_done',
        'declined' => 'issue.request_status_declined',
    ][$status] ?? 'issue.request_status_pending';

    return [
        'id' => (int)$row['id'],
        'customer_id' => (int)$row['customer_id'],
        'customer_name' => (string)($row['customer_name'] ?? ''),
        'order_date' => (string)$row['order_date'],
        'daily_order_id' => $row['daily_order_id'] !== null ? (int)$row['daily_order_id'] : null,
        'request_type' => $type,
        'request_type_label' => bakery_service_issues_text(
            $typeKey,
            [],
            $type === 'account_change' ? 'Account change' : 'Delivery change',
            $type === 'account_change' ? 'Cambio de cuenta' : 'Cambio de entrega'
        ),
        'message' => (string)$row['message'],
        'status' => $status,
        'status_label' => bakery_service_issues_text(
            $statusKey,
            [],
            $status === 'resolved' ? 'Done' : ($status === 'declined' ? "Can't do it" : 'Open'),
            $status === 'resolved' ? 'Hecha' : ($status === 'declined' ? 'No se puede' : 'Abierta')
        ),
        'is_open' => $status === 'pending',
        'staff_note' => isset($meta['staff_note']) ? (string)$meta['staff_note'] : '',
        'created_at' => (string)$row['created_at'],
        'created_at_label' => bakery_service_issues_datetime_label((string)$row['created_at']),
        'resolved_at' => $row['resolved_at'] ?? null,
        'customer_url' => 'customer_record.php?customer_id=' . (int)$row['customer_id'],
        'metadata' => $meta,
    ];
}

/**
 * Close a pending change request and write one customer notice.
 * $outcome is "done" (resolved) or "declined" (can't do it).
 *
 * @return array<string,mixed>
 */
function bakery_change_request_close(PDO $db, int $requestId, string $outcome, string $note = '', ?int $userId = null): array
{
    $request = bakery_change_request_get_manager($db, $requestId);
    if (!$request['is_open']) {
        throw new RuntimeException(bakery_service_issues_text('issue.request_already_closed', [], 'This request is already closed.', 'Esta solicitud ya está cerrada.'));
    }

    $outcome = $outcome === 'declined' ? 'declined' : 'done';
    $note = trim($note);
    if ($outcome === 'declined' && $note === '') {
        throw new InvalidArgumentException(bakery_service_issues_text('issue.request_reason_required', [], 'Please say why you cannot do it.', 'Di por qué no se puede.'));
    }
    if (strlen($note) > 500) {
        throw new InvalidArgumentException(bakery_service_issues_text('issue.request_note_too_long', [], 'That note is too long.', 'Esa nota es demasiado larga.'));
    }

    $status = $outcome === 'declined' ? 'declined' : 'resolved';
    $meta = $request['metadata'];
    $meta['staff_note'] = $note !== '' ? $note : null;
    $meta['closed_as'] = $outcome;
    $meta['closed_by_user_id'] = $userId;
    $meta['closed_at'] = date('c');

    $stmt = $db->prepare(
        'UPDATE customer_change_requests
         SET status = ?, metadata = ?, resolved_at = NOW()
         WHERE id = ? AND status = \'pending\''
    );
    $stmt->execute([
        $status,
        json_encode($meta, JSON_UNESCAPED_UNICODE),
        $requestId,
    ]);
    if ($stmt->rowCount() === 0) {
        throw new RuntimeException(bakery_service_issues_text('issue.request_already_closed', [], 'This request is already closed.', 'Esta solicitud ya está cerrada.'));
    }

    bakery_change_request_notify_customer($db, $request, $outcome, $note);

    if (function_exists('bakery_record_operational_event')) {
        bakery_record_operational_event(
            $db,
            defined('BAKERY_OP_PORTAL_CHANGE_REQUESTED') ? BAKERY_OP_PORTAL_CHANGE_REQUESTED : 'portal_change_requested',
            'Change request #' . $requestId . ' ' . $status,
            [
                'customer_id' => (int)$request['customer_id'],
                'daily_order_id' => $request['daily_order_id'],
                'operational_date' => (string)$request['order_date'],
                'metadata' => [
                    'request_id' => $requestId,
                    'status' => $status,
                    'staff_note' => $note !== '' ? $note : null,
                ],
            ]
        );
    }

    return bakery_change_request_get_manager($db, $requestId);
}

/**
 * Translate a loop 05 string. bakery_t returns the key when the catalog
 * has no entry, so a short fallback is used only in that case.
 *
 * @param array<string, scalar|null> $params
 */
function bakery_service_issues_text(string $key, array $params = [], string $english = '', string $spanish = ''): string
{
    if (function_exists('bakery_t') && bakery_t($key) !== $key) {
        return bakery_t($key, $params);
    }
    $fallback = $english !== '' ? $english : $key;
    if ($spanish !== '' && function_exists('bakery_locale') && bakery_locale() === 'es') {
        $fallback = $spanish;
    }
    foreach ($params as $name => $value) {
        $token = ltrim((string)$name, ':');
        if ($token === '') {
            continue;
        }
        $fallback = str_replace(':' . $token, (string)$value, $fallback);
    }
    return $fallback;
}

/** Echo a loop 05 string, escaped, with the same missing-key fallback. */
function bakery_service_issues_te(string $key, string $english, string $spanish = '', array $params = []): void
{
    echo htmlspecialchars(bakery_service_issues_text($key, $params, $english, $spanish), ENT_QUOTES, 'UTF-8');
}

/** Localized calendar label for a Y-m-d or datetime value. */
function bakery_service_issues_date_label(string $value, bool $withWeekday = false, bool $withYear = false): string
{
    $raw = substr(trim($value), 0, 10);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
    if (!$dt || !function_exists('bakery_localized_date_label')) {
        return $value;
    }
    return bakery_localized_date_label($dt, $withYear, $withWeekday);
}

/** Localized date plus the clock time already stored on the row. */
function bakery_service_issues_datetime_label(string $value): string
{
    $date = bakery_service_issues_date_label($value, false, true);
    $time = function_exists('format_date') ? format_date($value, 'g:i A') : '';
    return $time !== '' ? $date . ' ' . $time : $date;
}

/**
 * One in-app notice through the public notify helper on main.
 * Title and message are built in the store's language when loop 04's helper exists.
 *
 * @param array<string,mixed> $request
 */
function bakery_change_request_notify_customer(PDO $db, array $request, string $outcome, string $note): ?int
{
    if (!function_exists('bakery_customer_notify')) {
        require_once __DIR__ . '/customer_notifications.php';
    }
    if (!function_exists('bakery_customer_notify')) {
        return null;
    }

    $build = static function () use ($request, $outcome, $note): array {
        $dateLabel = bakery_service_issues_date_label((string)$request['order_date'], true, false);
        if ($outcome === 'declined') {
            return [
                bakery_service_issues_text(
                    'portal.notify_change_declined_title',
                    ['date' => $dateLabel],
                    'We could not make the change for :date',
                    'No pudimos hacer el cambio del :date'
                ),
                bakery_service_issues_text(
                    'portal.notify_change_declined_message',
                    ['reason' => $note],
                    'The bakery could not do this: :reason',
                    'La panadería no pudo hacerlo: :reason'
                ),
                'change_request_declined:' . (int)$request['id'],
            ];
        }
        $message = $note !== ''
            ? bakery_service_issues_text(
                'portal.notify_change_done_message_note',
                ['note' => $note],
                'The bakery took care of your request. :note',
                'La panadería atendió su solicitud. :note'
            )
            : bakery_service_issues_text(
                'portal.notify_change_done_message',
                [],
                'The bakery took care of your request.',
                'La panadería atendió su solicitud.'
            );
        return [
            bakery_service_issues_text(
                'portal.notify_change_done_title',
                ['date' => $dateLabel],
                'Your request for :date is done',
                'Ya atendimos su solicitud del :date'
            ),
            $message,
            'change_request_done:' . (int)$request['id'],
        ];
    };

    if (function_exists('bakery_customer_notification_with_locale')) {
        [$title, $message, $dedupe] = bakery_customer_notification_with_locale(
            $db,
            (int)$request['customer_id'],
            $build
        );
    } else {
        [$title, $message, $dedupe] = $build();
    }

    $event = defined('BAKERY_CN_SERVICE_CHANGE_REQUESTED')
        ? BAKERY_CN_SERVICE_CHANGE_REQUESTED
        : 'service_change_requested';

    return bakery_customer_notify(
        $db,
        (int)$request['customer_id'],
        $event,
        $title,
        $message,
        [
            'always_in_app' => true,
            'dedupe_key' => $dedupe,
            'link_url' => 'customer_portal_notifications.php',
            'related_entity_type' => 'change_request',
            'related_entity_id' => (int)$request['id'],
        ]
    );
}

/**
 * A pending request alerts when its delivery date is yesterday or later.
 * When loop 01's cut-off helper exists, the request must also have been
 * created after that cut-off. Otherwise every recent open request alerts.
 *
 * @param array<string,mixed> $row
 */
function bakery_change_request_needs_staff_alert(array $row, ?string $today = null): bool
{
    if (((string)($row['status'] ?? 'pending')) !== 'pending') {
        return false;
    }
    $today = $today ?: date('Y-m-d');
    $orderDate = substr((string)($row['order_date'] ?? ''), 0, 10);
    $from = date('Y-m-d', strtotime($today . ' -1 day'));
    if ($orderDate === '' || $orderDate < $from) {
        return false;
    }
    if (!function_exists('bakery_portal_order_cutoff')) {
        return true;
    }
    try {
        $cutoff = bakery_portal_order_cutoff($orderDate);
        $created = new DateTimeImmutable((string)($row['created_at'] ?? 'now'));
        return $created > $cutoff;
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * Portal skips and pauses whose date still has an open route stop.
 * One SELECT. Runtime-tolerant when a table is missing.
 *
 * @return list<array<string,mixed>>
 */
function bakery_portal_skip_stops_still_on_route(PDO $db, ?string $today = null): array
{
    if (!function_exists('table_exists') || !table_exists($db, 'daily_order_assignments')) {
        return [];
    }

    $today = $today ?: date('Y-m-d');
    $from = date('Y-m-d', strtotime($today . ' -1 day'));
    $to = date('Y-m-d', strtotime($today . ' +14 days'));
    $parts = [];
    $params = [];

    $openStop = "a.delivery_status NOT IN ('delivered', 'cancelled')";

    if (table_exists($db, 'customer_delivery_skips')) {
        $parts[] = "SELECT 'skip' AS kind, c.id AS customer_id, c.name AS customer_name,
                           s.skip_date AS delivery_date, o.id AS daily_order_id,
                           d.name AS driver_name, a.id AS assignment_id
                    FROM customer_delivery_skips s
                    JOIN customers c ON c.id = s.customer_id
                    JOIN daily_orders o ON o.customer_id = s.customer_id AND o.order_date = s.skip_date
                    JOIN daily_order_assignments a ON a.daily_order_id = o.id AND {$openStop}
                    JOIN drivers d ON d.id = a.driver_id
                    WHERE s.skip_date BETWEEN ? AND ?";
        $params[] = $from;
        $params[] = $to;
    }
    if (table_exists($db, 'customer_delivery_pauses')) {
        $parts[] = "SELECT 'pause' AS kind, c.id AS customer_id, c.name AS customer_name,
                           a.delivery_date AS delivery_date, o.id AS daily_order_id,
                           d.name AS driver_name, a.id AS assignment_id
                    FROM customer_delivery_pauses p
                    JOIN customers c ON c.id = p.customer_id
                    JOIN daily_orders o ON o.customer_id = p.customer_id
                      AND o.order_date BETWEEN p.pause_start AND p.pause_end
                    JOIN daily_order_assignments a ON a.daily_order_id = o.id AND {$openStop}
                    JOIN drivers d ON d.id = a.driver_id
                    WHERE p.pause_end >= ? AND p.pause_start <= ?
                      AND a.delivery_date BETWEEN ? AND ?";
        $params[] = $from;
        $params[] = $to;
        $params[] = $from;
        $params[] = $to;
    }
    if (table_exists($db, 'standing_order_pauses')) {
        $parts[] = "SELECT 'pause' AS kind, c.id AS customer_id, c.name AS customer_name,
                           a.delivery_date AS delivery_date, o.id AS daily_order_id,
                           d.name AS driver_name, a.id AS assignment_id
                    FROM standing_order_pauses w
                    JOIN customers c ON c.id = w.customer_id
                    JOIN daily_orders o ON o.customer_id = w.customer_id
                      AND o.order_date BETWEEN w.week_start AND DATE_ADD(w.week_start, INTERVAL 6 DAY)
                    JOIN daily_order_assignments a ON a.daily_order_id = o.id AND {$openStop}
                    JOIN drivers d ON d.id = a.driver_id
                    WHERE a.delivery_date BETWEEN ? AND ?";
        $params[] = $from;
        $params[] = $to;
    }

    if ($parts === []) {
        return [];
    }

    $sql = implode(' UNION ALL ', $parts) . ' ORDER BY delivery_date, customer_name, daily_order_id';
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('portal skip stops: ' . $e->getMessage());
        return [];
    }

    $seen = [];
    $out = [];
    foreach ($rows as $row) {
        $orderId = (int)$row['daily_order_id'];
        if ($orderId <= 0 || isset($seen[$orderId])) {
            continue;
        }
        $seen[$orderId] = true;
        $out[] = [
            'kind' => (string)$row['kind'],
            'customer_id' => (int)$row['customer_id'],
            'customer_name' => (string)$row['customer_name'],
            'delivery_date' => (string)$row['delivery_date'],
            'daily_order_id' => $orderId,
            'driver_name' => (string)$row['driver_name'],
            'assignment_id' => (int)$row['assignment_id'],
        ];
    }
    return $out;
}

/**
 * Manager tap: take one leftover stop off the route through the shared skip helper.
 */
function bakery_portal_skip_remove_stop(PDO $db, int $dailyOrderId): void
{
    if ($dailyOrderId <= 0) {
        throw new InvalidArgumentException(bakery_service_issues_text('issue.skip_stop_missing', [], 'That stop could not be found.', 'No se encontró esa parada.'));
    }

    $stillOpen = false;
    foreach (bakery_portal_skip_stops_still_on_route($db) as $row) {
        if ((int)$row['daily_order_id'] === $dailyOrderId) {
            $stillOpen = true;
            break;
        }
    }
    if (!$stillOpen) {
        throw new RuntimeException(bakery_service_issues_text('issue.skip_stop_already_gone', [], 'That stop is no longer waiting on a route.', 'Esa parada ya no está esperando en una ruta.'));
    }

    require_once __DIR__ . '/delivery_skip.php';
    try {
        bakery_skip_delivery_stop(
            $db,
            $dailyOrderId,
            bakery_service_issues_text('issue.skip_stop_reason', [], 'Store asked to skip this delivery', 'La tienda pidió saltar esta entrega')
        );
    } catch (Throwable $e) {
        throw new RuntimeException($e->getMessage() !== '' ? $e->getMessage() : bakery_service_issues_text('issue.skip_stop_failed', [], 'Could not remove that stop.', 'No se pudo quitar esa parada.'));
    }
}
