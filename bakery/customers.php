<?php
// Security check
define('ACCESS_ALLOWED', true);

// Load includes
require_once 'includes/config.php';
require_once 'includes/database.php';
require_once 'includes/zones_catalog.php';
require_once 'includes/customer_portal.php';
require_once 'includes/sf_baker.php';
require_once 'includes/billing_aging.php';
require_once 'includes/audit_log.php';
require_once 'includes/payment_terms.php';
require_once 'includes/customer_hub_create.php';
bakery_ensure_portal_schema($db);
bakery_ensure_sfb_schema($db);

$salesReadOnly = function_exists('bakery_user_is_sales') && bakery_user_is_sales();

// Set page title
$page_title = bakery_t('page.customers');

if ($salesReadOnly && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo bakery_t('customers.sales_forbidden') . "\n";
    exit;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'create':
                try {
                    $newId = bakery_customer_hub_create($db, $_POST);
                    header('Location: customer_record.php?customer_id=' . $newId . '&created=1');
                    exit;
                } catch (Exception $e) {
                    $error = bakery_t('customers.error_create', ['error' => bakery_error_message_for_user($e)]);
                }
                break;

            case 'update':
                try {
                    $zoneName = empty($_POST['zone']) ? null : $_POST['zone'];
                    $zoneId = bakery_zone_id_for_name($db, $zoneName);
                    $customerId = (int)($_POST['id'] ?? 0);
                    $oldTierStmt = $db->prepare('SELECT pricing_tier FROM customers WHERE id = ?');
                    $oldTierStmt->execute([$customerId]);
                    $oldTier = $oldTierStmt->fetchColumn();
                    $newTier = in_array($_POST['pricing_tier'] ?? '', ['retail', 'wholesale', 'custom'], true) ? $_POST['pricing_tier'] : 'retail';
                    $pay = bakery_customer_payment_terms_from_post($_POST);
                    $paySet = 'payment_collection = ?';
                    $payParams = [$pay['payment_collection']];
                    if (column_exists($db, 'customers', 'payment_terms')) {
                        $paySet .= ', payment_terms = ?';
                        $payParams[] = $pay['payment_terms'];
                    }
                    $payParams[] = $customerId;
                    $oldPortalStmt = $db->prepare('SELECT portal_code, portal_enabled FROM customers WHERE id = ?');
                    $oldPortalStmt->execute([$customerId]);
                    $oldPortal = $oldPortalStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $stmt = $db->prepare("UPDATE customers SET name = ?, email = ?, phone = ?, address = ?, zone = ?, zone_id = ?, deliver_by = ?, deliver_after = ?, default_pan_dulce_price = ?, portal_phone = ?, portal_code = ?, portal_enabled = ?, sf_baker_enabled = ?, pricing_tier = ?, {$paySet} WHERE id = ?");
                    $portalCode = bakery_normalize_login_code($_POST['portal_code'] ?? '');
                    $stmt->execute(array_merge([
                        $_POST['name'],
                        $_POST['email'],
                        $_POST['phone'],
                        $_POST['address'],
                        $zoneName,
                        $zoneId,
                        empty($_POST['deliver_by']) ? null : $_POST['deliver_by'],
                        empty($_POST['deliver_after']) ? null : $_POST['deliver_after'],
                        empty($_POST['default_pan_dulce_price']) ? null : $_POST['default_pan_dulce_price'],
                        empty($_POST['portal_phone']) ? null : $_POST['portal_phone'],
                        $portalCode !== '' ? $portalCode : null,
                        !empty($_POST['portal_enabled']) ? 1 : 0,
                        !empty($_POST['sf_baker_enabled']) ? 1 : 0,
                        $newTier,
                    ], $payParams));
                    bakery_audit_pricing_tier($db, $customerId, $oldTier === false ? null : $oldTier, $newTier);
                    // A new code or turned-off access ends remembered store phones.
                    $codeChanged = (string)($oldPortal['portal_code'] ?? '') !== ($portalCode !== '' ? $portalCode : '');
                    if ($codeChanged || empty($_POST['portal_enabled'])) {
                        require_once __DIR__ . '/includes/customer_portal_trust.php';
                        bakery_portal_revoke_customer_trusted_devices($db, (int)$customerId);
                    }
                    header("Location: customers.php?success=updated");
                    exit;
                } catch (Exception $e) {
                    $error = bakery_t('customers.error_update', ['error' => bakery_error_message_for_user($e)]);
                }
                break;

            case 'delete':
                try {
                    $stmt = $db->prepare("DELETE FROM customers WHERE id = ?");
                    $stmt->execute([$_POST['id']]);
                    header("Location: customers.php?success=deleted");
                    exit;
                } catch (Exception $e) {
                    $error = bakery_t('customers.error_delete', ['error' => bakery_error_message_for_user($e)]);
                }
                break;

            case 'bulk_create':
                try {
                    $names = json_decode($_POST['names'], true);
                    $stmt = $db->prepare("INSERT INTO customers (name, email, phone, address) VALUES (?, ?, ?, ?)");
                    foreach ($names as $name) {
                        $stmt->execute([
                            $name,
                            '',
                            '',
                            ''
                        ]);
                    }
                    header("Location: customers.php?success=bulk_created");
                    exit;
                } catch (Exception $e) {
                    $error = bakery_t('customers.error_bulk_create', ['error' => bakery_error_message_for_user($e)]);
                }
                break;

            case 'quick_edit':
                try {
                    $field = $_POST['field'];
                    $value = $_POST['value'];
                    $id = $_POST['id'];
                    
                    // Validate field name for security
                    $allowed_fields = ['name', 'email', 'phone', 'address', 'zone', 'deliver_by', 'deliver_after', 'default_pan_dulce_price', 'portal_phone', 'portal_code', 'portal_enabled', 'sf_baker_enabled', 'pricing_tier', 'payment_collection'];
                    if (!in_array($field, $allowed_fields)) {
                        throw new Exception("Invalid field");
                    }

                    $oldTier = null;
                    if ($field === 'pricing_tier') {
                        $oldTierStmt = $db->prepare('SELECT pricing_tier FROM customers WHERE id = ?');
                        $oldTierStmt->execute([(int)$id]);
                        $oldTier = $oldTierStmt->fetchColumn();
                    }
                    
                    if ($field === 'zone') {
                        $zoneName = empty($value) ? null : $value;
                        $zoneId = bakery_zone_id_for_name($db, $zoneName);
                        $stmt = $db->prepare("UPDATE customers SET zone = ?, zone_id = ? WHERE id = ?");
                        $stmt->execute([$zoneName, $zoneId, $id]);
                    } else {
                        $stmt = $db->prepare("UPDATE customers SET $field = ? WHERE id = ?");
                        $stmt->execute([empty($value) ? null : $value, $id]);
                    }
                    if ($field === 'pricing_tier') {
                        bakery_audit_pricing_tier($db, (int)$id, $oldTier === false ? null : $oldTier, empty($value) ? null : $value);
                    }
                    if ($field === 'portal_code' || ($field === 'portal_enabled' && empty($value))) {
                        require_once __DIR__ . '/includes/customer_portal_trust.php';
                        bakery_portal_revoke_customer_trusted_devices($db, (int)$id);
                    }
                    
                    echo json_encode(['success' => true]);
                    exit;
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'error' => bakery_error_message_for_user($e)]);
                    exit;
                }
                break;
        }
    }
}

// Include header
require_once 'includes/header.php';

// Include navigation
require_once 'includes/nav.php';

// Get success message if any
$success_message = '';
if (isset($_GET['success'])) {
    switch ($_GET['success']) {
        case 'created':
            $success_message = bakery_t('customers.msg_created');
            break;
        case 'updated':
            $success_message = bakery_t('customers.msg_updated');
            break;
        case 'deleted':
            $success_message = bakery_t('customers.msg_deleted');
            break;
        case 'bulk_created':
            $success_message = bakery_t('customers.msg_bulk_created');
            break;
    }
}

// Load zones from DB (fallback to legacy hardcoded list if empty)
$zonesCatalog = bakery_zones_catalog($db);
$zones = array_column($zonesCatalog, 'name');

$customersUi = [];
foreach ([
    'filters', 'active', 'inactive', 'archived', 'cod', 'balance', 'name', 'email', 'phone',
    'address', 'zone', 'deliver_by', 'deliver_after', 'price', 'actions',
    'sort_name', 'sort_email', 'sort_phone', 'sort_address', 'sort_zone',
    'sort_deliver_by', 'sort_deliver_after', 'sort_price', 'empty',
    'hint_idle', 'hint_one', 'hint_many',
] as $customersListKey) {
    $customersUi[$customersListKey] = bakery_t('customers_list.' . $customersListKey);
}
if ($salesReadOnly) {
    unset($customersUi['balance'], $customersUi['price'], $customersUi['sort_price']);
}

// Archived customers stay out of the list unless the Archived chip is on.
// A link that highlights an archived customer opens with that chip on.
$customersArchiveReady = column_exists($db, 'customers', 'archived_at');
$customersArchivedChipOn = false;
if ($customersArchiveReady && (int)($_GET['highlight'] ?? 0) > 0) {
    $archivedHighlightStmt = $db->prepare('SELECT archived_at IS NOT NULL FROM customers WHERE id = ?');
    $archivedHighlightStmt->execute([(int)$_GET['highlight']]);
    $customersArchivedChipOn = (bool)$archivedHighlightStmt->fetchColumn();
}

$customerBalances = [];
if (!$salesReadOnly) {
    try {
        $customerBalances = bakery_billing_customer_balances($db);
    } catch (Throwable $e) {
        error_log('customers.php balance chips: ' . $e->getMessage());
    }
}
?>

<div class="container container--wide customers-page">
    <h1>👥 <?php echo htmlspecialchars(bakery_t('page.customers'), ENT_QUOTES, 'UTF-8'); ?></h1>
    <?php if ($salesReadOnly): ?>
        <p><?php echo htmlspecialchars(bakery_t('customers.sales_readonly'), ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    
    <?php if (isset($error)): ?>
        <div class="error">
            <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <?php if ($success_message): ?>
        <div class="success-message">
            <?php echo htmlspecialchars($success_message); ?>
        </div>
    <?php endif; ?>

    <!-- Action Bar -->
    <div class="action-bar">
        <?php if (!$salesReadOnly): ?>
        <button class="btn-primary" onclick="showCustomerForm()">
            <i class="icon">➕</i> <?php echo htmlspecialchars(bakery_t('customers.add_new'), ENT_QUOTES, 'UTF-8'); ?>
        </button>
        <button class="btn-secondary" onclick="showBulkAddModal()">
            <i class="icon">📋</i> <?php echo htmlspecialchars(bakery_t('customers.add_many'), ENT_QUOTES, 'UTF-8'); ?>
        </button>
        <button class="btn-info" onclick="toggleEditMode()">
            <i class="icon">✏️</i> <span id="editModeText"><?php echo htmlspecialchars(bakery_t('customers.quick_edit_on'), ENT_QUOTES, 'UTF-8'); ?></span>
        </button>
        <?php if (!function_exists('bakery_admin_workspace_mode_allows_href') || bakery_admin_workspace_mode_allows_href('account_health.php')): ?>
        <a class="btn-secondary" href="account_health.php"><?php echo htmlspecialchars(bakery_t('account_health.link'), ENT_QUOTES, 'UTF-8'); ?></a>
        <?php endif; ?>
        <?php endif; ?>
        <input type="search" id="customerSearch" class="customer-search"
               placeholder="<?php echo htmlspecialchars(bakery_t('customers.search_placeholder'), ENT_QUOTES, 'UTF-8'); ?>"
               autocomplete="off"
               autofocus
               value="<?php echo htmlspecialchars(trim((string)($_GET['q'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>"
               aria-label="<?php echo htmlspecialchars(bakery_t('customers.search_aria'), ENT_QUOTES, 'UTF-8'); ?>">
        <span id="customerSearchHint" class="customer-search-hint"><?php echo htmlspecialchars($customersUi['hint_idle'], ENT_QUOTES, 'UTF-8'); ?></span>
    </div>

    <div class="customers-filters" role="group" aria-label="<?php echo htmlspecialchars($customersUi['filters'], ENT_QUOTES, 'UTF-8'); ?>">
        <span class="customers-filters-label"><?php echo htmlspecialchars($customersUi['filters'], ENT_QUOTES, 'UTF-8'); ?></span>
        <button type="button" class="customers-chip" data-filter="active" aria-pressed="false"><?php echo htmlspecialchars($customersUi['active'], ENT_QUOTES, 'UTF-8'); ?></button>
        <button type="button" class="customers-chip" data-filter="inactive" aria-pressed="false"><?php echo htmlspecialchars($customersUi['inactive'], ENT_QUOTES, 'UTF-8'); ?></button>
        <?php if ($customersArchiveReady): ?>
        <button type="button" class="customers-chip" data-filter="archived" aria-pressed="<?php echo $customersArchivedChipOn ? 'true' : 'false'; ?>"><?php echo htmlspecialchars($customersUi['archived'], ENT_QUOTES, 'UTF-8'); ?></button>
        <?php endif; ?>
        <button type="button" class="customers-chip" data-filter="cod" aria-pressed="false"><?php echo htmlspecialchars($customersUi['cod'], ENT_QUOTES, 'UTF-8'); ?></button>
        <?php if (!$salesReadOnly): ?>
        <button type="button" class="customers-chip" data-filter="balance" aria-pressed="false"><?php echo htmlspecialchars($customersUi['balance'], ENT_QUOTES, 'UTF-8'); ?></button>
        <?php endif; ?>
    </div>
    <p id="customersListEmpty" class="customers-empty" hidden><?php echo htmlspecialchars($customersUi['empty'], ENT_QUOTES, 'UTF-8'); ?></p>

    <?php if (!$salesReadOnly): ?>
    <!-- Add/Edit Customer Form (Hidden by default) -->
    <div id="customerForm" class="modal" style="display: none;">
        <div class="modal-content">
            <button type="button" class="close" onclick="hideCustomerForm()" aria-label="<?php bakery_te('common.close'); ?>">&times;</button>
            <h2 id="formTitle"><?php bakery_te('customers.add_new'); ?></h2>
            <form id="customerFormElement" method="POST" onsubmit="return validateForm()">
                <?php echo bakery_csrf_field(); ?>
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="id" value="">
                
                <div class="form-row">
                    <div class="form-group">
                        <label for="name"><?php bakery_te('customers.form_name_required'); ?></label>
                        <input type="text" id="name" name="name" required>
                    </div>

                    <div class="form-group">
                        <label for="email"><?php bakery_te('customers_list.email'); ?></label>
                        <input type="email" id="email" name="email">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="phone"><?php bakery_te('customers_list.phone'); ?></label>
                        <input type="tel" id="phone" name="phone">
                    </div>

                    <div class="form-group">
                        <label for="zone">🗺️ <?php bakery_te('customers_list.zone'); ?></label>
                        <select id="zone" name="zone">
                            <option value=""><?php bakery_te('customers.form_select_zone'); ?></option>
                            <?php foreach ($zones as $zone): ?>
                                <option value="<?php echo htmlspecialchars($zone); ?>"><?php echo htmlspecialchars($zone); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="address"><?php bakery_te('customers_list.address'); ?></label>
                        <textarea id="address" name="address" rows="2"></textarea>
                    </div>
                </div>

                <div class="delivery-constraints">
                    <h3>⏰ <?php bakery_te('customers.form_time_heading'); ?></h3>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="deliver_by">📅 <?php bakery_te('customers.form_deliver_by'); ?></label>
                            <input type="time" id="deliver_by" name="deliver_by">
                            <small class="help-text"><?php bakery_te('customers.form_deliver_by_help'); ?></small>
                        </div>

                        <div class="form-group">
                            <label for="deliver_after">🕐 <?php bakery_te('customers.form_deliver_after'); ?></label>
                            <input type="time" id="deliver_after" name="deliver_after">
                            <small class="help-text"><?php bakery_te('customers.form_deliver_after_help'); ?></small>
                        </div>
                    </div>
                </div>

                <div class="pricing-constraints">
                    <h3><?php bakery_te('customers.form_portal_heading'); ?></h3>
                    <p class="help-text"><?php echo str_replace(':link', '<a href="' . htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') . 'customer_login.php" target="_blank" rel="noopener">' . htmlspecialchars(bakery_t('customers.form_portal_link'), ENT_QUOTES, 'UTF-8') . '</a>', htmlspecialchars(bakery_t('customers.form_portal_help'), ENT_QUOTES, 'UTF-8')); ?></p>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="portal_phone"><?php bakery_te('customers.form_portal_phone'); ?></label>
                            <input type="tel" id="portal_phone" name="portal_phone" placeholder="<?php bakery_te('customers.form_portal_phone_placeholder'); ?>">
                            <small class="help-text"><?php bakery_te('customers.form_portal_phone_help'); ?></small>
                        </div>
                        <div class="form-group">
                            <label for="portal_code"><?php bakery_te('customers.form_portal_code'); ?></label>
                            <input type="tel" id="portal_code" name="portal_code" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="1234">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="pricing_tier"><?php bakery_te('customers.form_pricing_tier'); ?></label>
                            <select id="pricing_tier" name="pricing_tier">
                                <option value="retail"><?php bakery_te('customers.form_tier_retail'); ?></option>
                                <option value="wholesale"><?php bakery_te('customers.form_tier_wholesale'); ?></option>
                                <option value="custom"><?php bakery_te('customers.form_tier_custom'); ?></option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="payment_terms"><?php echo htmlspecialchars(bakery_t('customers.payment_terms')); ?></label>
                            <select id="payment_terms" name="payment_terms">
                                <option value="cod" selected><?php echo htmlspecialchars(bakery_t('customers.payment_terms_cod')); ?></option>
                                <option value="invoice"><?php echo htmlspecialchars(bakery_t('customers.payment_terms_invoice')); ?></option>
                                <option value="check"><?php echo htmlspecialchars(bakery_t('customers.payment_terms_check')); ?></option>
                            </select>
                            <small class="help-text"><?php echo htmlspecialchars(bakery_t('customers.payment_terms_help')); ?></small>
                        </div>
                        <div class="form-group" style="display:flex;flex-direction:column;justify-content:flex-end;align-items:flex-start;">
                            <label style="display:flex;align-items:center;gap:8px;margin:0;min-height:44px;">
                                <input type="checkbox" id="portal_enabled" name="portal_enabled" value="1" style="width:22px;height:22px;flex:0 0 auto;margin:0;">
                                <?php bakery_te('customers.form_portal_enabled'); ?>
                            </label>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group" style="display:flex;flex-direction:column;justify-content:flex-end;align-items:flex-start;">
                            <label style="display:flex;align-items:center;gap:8px;margin:0;min-height:44px;">
                                <input type="checkbox" id="sf_baker_enabled" name="sf_baker_enabled" value="1" style="width:22px;height:22px;flex:0 0 auto;margin:0;">
                                <?php bakery_te('customers.form_sf_baker_enabled'); ?>
                            </label>
                            <small class="help-text"><?php bakery_te('customers.form_sf_baker_help'); ?></small>
                        </div>
                    </div>
                </div>

                <div class="pricing-constraints">
                    <h3>💰 <?php bakery_te('customers.form_pan_dulce_heading'); ?></h3>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="default_pan_dulce_price">🍞 <?php bakery_te('customers.form_pan_dulce_price'); ?></label>
                            <input type="number" id="default_pan_dulce_price" name="default_pan_dulce_price" step="0.01" min="0" max="99.99">
                            <small class="help-text"><?php bakery_te('customers.form_pan_dulce_help'); ?></small>
                        </div>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn btn-secondary" onclick="hideCustomerForm()"><?php bakery_te('common.cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php bakery_te('customers.form_save'); ?></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Bulk Add Modal -->
    <div id="bulkAddModal" class="modal" style="display: none;">
        <div class="modal-content">
            <button type="button" class="close" onclick="hideBulkAddModal()" aria-label="<?php bakery_te('common.close'); ?>">&times;</button>
            <h2><?php bakery_te('customers.bulk_title'); ?></h2>
            <p class="help-text"><?php bakery_te('customers.bulk_help'); ?></p>
            <form id="bulkAddForm" method="POST" onsubmit="return submitBulkAdd(event)">
                <?php echo bakery_csrf_field(); ?>
                <input type="hidden" name="action" value="bulk_create">
                
                <div class="form-group">
                    <label for="bulkNames"><?php bakery_te('customers.bulk_names_label'); ?></label>
                    <textarea id="bulkNames" name="bulkNames" rows="10" required 
                        placeholder="<?php echo str_replace("\n", '&#10;', htmlspecialchars(bakery_t('customers.bulk_names_placeholder'), ENT_QUOTES, 'UTF-8')); ?>"></textarea>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn btn-secondary" onclick="hideBulkAddModal()"><?php bakery_te('common.cancel'); ?></button>
                    <button type="submit" class="btn btn-primary"><?php bakery_te('customers.bulk_submit'); ?></button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Customers Table -->
    <div class="table-responsive customers-table-wrap">
        <div class="mobile-table-header">
            <div class="mobile-scroll-hint"><?php echo htmlspecialchars(bakery_t('customers.scroll_hint'), ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        <table class="table-hover" id="customersTable">
            <thead>
                <tr>
                    <th scope="col" class="customers-colhead" data-sort-key="name" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="name" aria-label="<?php echo htmlspecialchars($customersUi['sort_name'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customersUi['name'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <th scope="col" class="customers-colhead" data-sort-key="email" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="email" aria-label="<?php echo htmlspecialchars($customersUi['sort_email'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customersUi['email'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <th scope="col" class="customers-colhead" data-sort-key="phone" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="phone" aria-label="<?php echo htmlspecialchars($customersUi['sort_phone'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customersUi['phone'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <th scope="col" class="customers-colhead" data-sort-key="address" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="address" aria-label="<?php echo htmlspecialchars($customersUi['sort_address'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customersUi['address'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <th scope="col" class="customers-colhead" data-sort-key="zone" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="zone" aria-label="<?php echo htmlspecialchars($customersUi['sort_zone'], ENT_QUOTES, 'UTF-8'); ?>">🗺️ <?php echo htmlspecialchars($customersUi['zone'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <th scope="col" class="customers-colhead" data-sort-key="deliver_by" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="deliver_by" aria-label="<?php echo htmlspecialchars($customersUi['sort_deliver_by'], ENT_QUOTES, 'UTF-8'); ?>">📅 <?php echo htmlspecialchars($customersUi['deliver_by'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <th scope="col" class="customers-colhead" data-sort-key="deliver_after" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="deliver_after" aria-label="<?php echo htmlspecialchars($customersUi['sort_deliver_after'], ENT_QUOTES, 'UTF-8'); ?>">🕐 <?php echo htmlspecialchars($customersUi['deliver_after'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <?php if (!$salesReadOnly): ?>
                    <th scope="col" class="customers-colhead" data-sort-key="price" aria-sort="none"><button type="button" class="customers-sort" data-sort-key="price" aria-label="<?php echo htmlspecialchars($customersUi['sort_price'], ENT_QUOTES, 'UTF-8'); ?>">💰 <?php echo htmlspecialchars($customersUi['price'], ENT_QUOTES, 'UTF-8'); ?></button></th>
                    <?php endif; ?>
                    <th scope="col"><?php echo htmlspecialchars($salesReadOnly ? bakery_t('customers.sales_view') : $customersUi['actions'], ENT_QUOTES, 'UTF-8'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php
                try {
                    $customers = $db->query("SELECT * FROM customers ORDER BY zone, name")->fetchAll();
                    $highlightId = max(0, (int)($_GET['highlight'] ?? 0));
                    foreach ($customers as $customer):
                        $phoneDigits = preg_replace('/\D+/', '', (string)($customer['phone'] ?? '') . (string)($customer['portal_phone'] ?? ''));
                        $searchBlob = strtolower(trim(implode(' ', array_filter([
                            (string)($customer['name'] ?? ''),
                            (string)($customer['email'] ?? ''),
                            (string)($customer['phone'] ?? ''),
                            (string)($customer['portal_phone'] ?? ''),
                            $phoneDigits,
                            (string)($customer['address'] ?? ''),
                            (string)($customer['zone'] ?? ''),
                        ]))));
                        $rowClass = ((int)$customer['id'] === $highlightId) ? ' is-highlighted' : '';
                        $isActive = (int)($customer['is_active'] ?? 1) === 1;
                        $isArchived = !empty($customer['archived_at']);
                        $isCod = bakery_payment_terms_is_cod($customer['payment_terms'] ?? $customer['payment_collection'] ?? 'cod');
                        $balanceRow = $customerBalances[(int)$customer['id']] ?? null;
                        $outstanding = is_array($balanceRow) ? (float)($balanceRow['outstanding_total'] ?? 0) : 0.0;
                        $hasBalance = $outstanding > 0.005;
                        $sortName = strtolower((string)($customer['name'] ?? ''));
                        $sortEmail = strtolower((string)($customer['email'] ?? ''));
                        $sortPhone = strtolower((string)($customer['phone'] ?? ''));
                        $sortAddress = strtolower((string)($customer['address'] ?? ''));
                        $sortZone = strtolower((string)($customer['zone'] ?? ''));
                        $sortBy = (string)($customer['deliver_by'] ?? '');
                        $sortAfter = (string)($customer['deliver_after'] ?? '');
                        $sortPrice = ($customer['default_pan_dulce_price'] ?? '') === '' || $customer['default_pan_dulce_price'] === null
                            ? ''
                            : number_format((float)$customer['default_pan_dulce_price'], 2, '.', '');
                ?>
                    <tr class="<?php echo trim($rowClass); ?>" data-customer-id="<?php echo (int)$customer['id']; ?>" data-search="<?php echo htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8'); ?>" data-active="<?php echo $isActive ? '1' : '0'; ?>" data-archived="<?php echo $isArchived ? '1' : '0'; ?>"<?php echo $isArchived !== $customersArchivedChipOn ? ' hidden' : ''; ?> data-cod="<?php echo $isCod ? '1' : '0'; ?>" data-has-balance="<?php echo $salesReadOnly ? '0' : ($hasBalance ? '1' : '0'); ?>">
                        <td class="<?php echo $salesReadOnly ? '' : 'editable'; ?>" data-field="name" data-label="<?php echo htmlspecialchars($customersUi['name'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortName, ENT_QUOTES, 'UTF-8'); ?>"><a class="customer-name-link" href="customer_record.php?customer_id=<?php echo (int)$customer['id']; ?>"><?php echo htmlspecialchars($customer['name']); ?></a></td>
                        <td class="<?php echo $salesReadOnly ? '' : 'editable'; ?><?php echo trim((string)($customer['email'] ?? '')) === '' ? ' is-empty' : ''; ?>" data-field="email" data-label="<?php echo htmlspecialchars($customersUi['email'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortEmail, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customer['email'] ?? ''); ?></td>
                        <td class="<?php echo $salesReadOnly ? '' : 'editable'; ?><?php echo trim((string)($customer['phone'] ?? '')) === '' ? ' is-empty' : ''; ?>" data-field="phone" data-label="<?php echo htmlspecialchars($customersUi['phone'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortPhone, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customer['phone'] ?? ''); ?></td>
                        <td class="<?php echo $salesReadOnly ? '' : 'editable'; ?><?php echo trim((string)($customer['address'] ?? '')) === '' ? ' is-empty' : ''; ?>" data-field="address" data-label="<?php echo htmlspecialchars($customersUi['address'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortAddress, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($customer['address'] ?? ''); ?></td>
                        <td class="<?php echo $salesReadOnly ? '' : 'editable'; ?> zone-field" data-field="zone" data-label="<?php echo htmlspecialchars($customersUi['zone'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortZone, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php if ($customer['zone']): ?>
                                <span class="zone-badge zone-<?php echo strtolower(str_replace([' ', '/'], ['-', '-'], $customer['zone'])); ?>">
                                    <?php echo htmlspecialchars($customer['zone']); ?>
                                </span>
                            <?php else: ?>
                                <span class="text-muted"><?php echo htmlspecialchars(bakery_t('customers.no_zone'), ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="<?php echo $salesReadOnly ? '' : 'editable'; ?> time-field<?php echo empty($customer['deliver_by']) ? ' is-empty' : ''; ?>" data-field="deliver_by" data-label="<?php echo htmlspecialchars($customersUi['deliver_by'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortBy, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php 
                            if ($customer['deliver_by']) {
                                $time = new DateTime($customer['deliver_by']);
                                echo '<span class="time-display">' . htmlspecialchars(bakery_locale_time($time), ENT_QUOTES, 'UTF-8') . '</span>';
                                if (!$salesReadOnly) {
                                    echo '<input type="time" class="time-input" style="display:none;" value="' . $customer['deliver_by'] . '">';
                                }
                            } else {
                                echo '<span class="time-display text-muted">' . htmlspecialchars(bakery_t('customers.no_constraint'), ENT_QUOTES, 'UTF-8') . '</span>';
                                if (!$salesReadOnly) {
                                    echo '<input type="time" class="time-input" style="display:none;" value="">';
                                }
                            }
                            ?>
                        </td>
                        <td class="<?php echo $salesReadOnly ? '' : 'editable'; ?> time-field<?php echo empty($customer['deliver_after']) ? ' is-empty' : ''; ?>" data-field="deliver_after" data-label="<?php echo htmlspecialchars($customersUi['deliver_after'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortAfter, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php 
                            if ($customer['deliver_after']) {
                                $time = new DateTime($customer['deliver_after']);
                                echo '<span class="time-display">' . htmlspecialchars(bakery_locale_time($time), ENT_QUOTES, 'UTF-8') . '</span>';
                                if (!$salesReadOnly) {
                                    echo '<input type="time" class="time-input" style="display:none;" value="' . $customer['deliver_after'] . '">';
                                }
                            } else {
                                echo '<span class="time-display text-muted">' . htmlspecialchars(bakery_t('customers.no_constraint'), ENT_QUOTES, 'UTF-8') . '</span>';
                                if (!$salesReadOnly) {
                                    echo '<input type="time" class="time-input" style="display:none;" value="">';
                                }
                            }
                            ?>
                        </td>
                        <?php if (!$salesReadOnly): ?>
                        <td class="editable price-field" data-field="default_pan_dulce_price" data-label="<?php echo htmlspecialchars($customersUi['price'], ENT_QUOTES, 'UTF-8'); ?>" data-sort="<?php echo htmlspecialchars($sortPrice, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php 
                            if ($customer['default_pan_dulce_price']) {
                                echo '<span class="price-display">$' . number_format($customer['default_pan_dulce_price'], 2) . '</span>';
                                echo '<input type="number" class="price-input" style="display:none;" step="0.01" min="0" max="99.99" value="' . $customer['default_pan_dulce_price'] . '">';
                            } else {
                                echo '<span class="price-display text-muted">' . htmlspecialchars(bakery_t('customers.standard_pricing'), ENT_QUOTES, 'UTF-8') . '</span>';
                                echo '<input type="number" class="price-input" style="display:none;" step="0.01" min="0" max="99.99" value="">';
                            }
                            ?>
                        </td>
                        <?php endif; ?>
                        <td class="actions" data-label="<?php echo htmlspecialchars($salesReadOnly ? bakery_t('customers.sales_view') : $customersUi['actions'], ENT_QUOTES, 'UTF-8'); ?>">
                            <a class="btn-icon" href="customer_record.php?customer_id=<?php echo (int)$customer['id']; ?>" title="<?php echo htmlspecialchars(bakery_t('customers.sales_view'), ENT_QUOTES, 'UTF-8'); ?>">👤</a>
                            <?php if (!$salesReadOnly): ?>
                            <button type="button" class="btn-icon" data-open-store-photo data-customer-id="<?php echo (int)$customer['id']; ?>" data-customer-name="<?php echo htmlspecialchars($customer['name'], ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars(bakery_t('store_photo.take_for_store', ['store' => $customer['name']]), ENT_QUOTES, 'UTF-8'); ?>">&#128247;</button>
                            <button class="btn-icon" onclick="editCustomer(<?php echo htmlspecialchars(json_encode($customer)); ?>)" title="<?php echo htmlspecialchars(bakery_t('customers.edit_title'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars(bakery_t('customers.edit_title'), ENT_QUOTES, 'UTF-8'); ?>">
                                ✏️
                            </button>
                            <button class="btn-icon" onclick="copyCustomer(<?php echo htmlspecialchars(json_encode($customer)); ?>)" title="<?php echo htmlspecialchars(bakery_t('customers.copy_title'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars(bakery_t('customers.copy_title'), ENT_QUOTES, 'UTF-8'); ?>">
                                📋
                            </button>
                            <button class="btn-icon" onclick="deleteCustomer(<?php echo (int)$customer['id']; ?>, <?php echo bakery_json_for_attr($customer['name']); ?>)" title="<?php echo htmlspecialchars(bakery_t('customers.delete_title'), ENT_QUOTES, 'UTF-8'); ?>" aria-label="<?php echo htmlspecialchars(bakery_t('customers.delete_title'), ENT_QUOTES, 'UTF-8'); ?>">
                                🗑️
                            </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php
                    endforeach;
                } catch (Exception $e) {
                    echo '<tr><td colspan="8" class="error">Error loading customers: ' . htmlspecialchars(bakery_error_message_for_user($e)) . '</td></tr>';
                }
                ?>
            </tbody>
        </table>
    </div>

    <?php if (!$salesReadOnly): ?>
    <!-- Delete Confirmation Modal -->
    <div id="deleteModal" class="modal" style="display: none;">
        <div class="modal-content">
            <h2><?php bakery_te('customers.delete_confirm_title'); ?></h2>
            <p><?php bakery_te('customers.delete_confirm_before'); ?> <strong id="deleteCustomerName"></strong><?php bakery_te('customers.delete_confirm_after'); ?></p>
            <form method="POST">
                <?php echo bakery_csrf_field(); ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" id="deleteCustomerId">
                <div class="form-actions">
                    <button type="button" class="btn btn-secondary" onclick="hideDeleteModal()"><?php bakery_te('common.cancel'); ?></button>
                    <button type="submit" class="btn btn-danger"><?php bakery_te('customers.delete_submit'); ?></button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php require_once 'includes/ui.php'; echo bakery_ui_script_tag(); ?>
    <script>
        let editMode = false;
        const zones = <?php echo json_encode($zones); ?>;
        var customersText = <?php echo json_encode([
            'noZone' => bakery_t('customers.no_zone'),
            'noConstraint' => bakery_t('customers.no_constraint'),
            'standardPricing' => bakery_t('customers.standard_pricing'),
            'quickEditOn' => bakery_t('customers.quick_edit_on'),
            'quickEditOff' => bakery_t('customers.quick_edit_off'),
            'quickEditEnabled' => bakery_t('customers.quick_edit_enabled_msg'),
            'quickEditDisabled' => bakery_t('customers.quick_edit_disabled_msg'),
            'zoneSaved' => bakery_t('customers.zone_saved'),
            'zoneFailed' => bakery_t('customers.zone_failed'),
            'timeSaved' => bakery_t('customers.time_saved'),
            'timeFailed' => bakery_t('customers.time_failed'),
            'fieldSaved' => bakery_t('customers.field_saved'),
            'fieldFailed' => bakery_t('customers.field_failed'),
            'priceSaved' => bakery_t('customers.price_saved'),
            'priceFailed' => bakery_t('customers.price_failed'),
            'formAdd' => bakery_t('customers.add_new'),
            'formEdit' => bakery_t('customers.form_edit_title'),
            'formCopy' => bakery_t('customers.form_copy_title'),
            'copySuffix' => bakery_t('customers.form_copy_suffix'),
            'nameMissing' => bakery_t('customers.form_name_missing'),
            'timeOrder' => bakery_t('customers.form_time_order'),
            'bulkEmpty' => bakery_t('customers.bulk_empty'),
            'bulkFailed' => bakery_t('customers.bulk_failed'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const customersListText = <?php echo json_encode($customersUi, JSON_UNESCAPED_UNICODE); ?>;

        (function () {
            const search = document.getElementById('customerSearch');
            const table = document.getElementById('customersTable');
            if (!search || !table) return;
            const tbody = table.querySelector('tbody');
            const rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr[data-customer-id]'));
            const hint = document.getElementById('customerSearchHint');
            const empty = document.getElementById('customersListEmpty');
            const chips = Array.prototype.slice.call(document.querySelectorAll('.customers-chip'));
            let sortKey = '';
            let sortDir = 'asc';

            rows.forEach(function (row, index) {
                row.dataset.originalIndex = String(index);
            });

            function textOf(key) {
                return customersListText && customersListText[key] ? customersListText[key] : '';
            }

            function chipOn(name) {
                const chip = document.querySelector('.customers-chip[data-filter="' + name + '"]');
                return !!(chip && chip.getAttribute('aria-pressed') === 'true');
            }

            function filtersActive() {
                return chipOn('active') || chipOn('inactive') || chipOn('archived') || chipOn('cod') || chipOn('balance');
            }

            function rowMatches(row, query) {
                const blob = ((row.getAttribute('data-search') || '') + ' ' + (row.textContent || '')).toLowerCase();
                if (query !== '' && blob.indexOf(query) === -1) return false;
                if ((row.getAttribute('data-archived') === '1') !== chipOn('archived')) return false;
                if (chipOn('active') && row.getAttribute('data-active') !== '1') return false;
                if (chipOn('inactive') && row.getAttribute('data-active') !== '0') return false;
                if (chipOn('cod') && row.getAttribute('data-cod') !== '1') return false;
                if (chipOn('balance') && row.getAttribute('data-has-balance') !== '1') return false;
                return true;
            }

            function visibleRows() {
                return rows.filter(function (row) {
                    return !row.hidden;
                });
            }

            function sortValue(row) {
                const cell = row.querySelector('[data-field="' + (sortKey === 'price' ? 'default_pan_dulce_price' : sortKey) + '"]');
                if (!cell) return '';
                return (cell.getAttribute('data-sort') || '').trim();
            }

            function sortRows() {
                const sorted = rows.slice().sort(function (a, b) {
                    const aIndex = Number(a.dataset.originalIndex);
                    const bIndex = Number(b.dataset.originalIndex);
                    if (!sortKey) return aIndex - bIndex;
                    const av = sortValue(a);
                    const bv = sortValue(b);
                    if (av === '' && bv === '') return aIndex - bIndex;
                    if (av === '') return 1;
                    if (bv === '') return -1;
                    let cmp = 0;
                    if (sortKey === 'price') {
                        cmp = Number(av) - Number(bv);
                        if (isNaN(cmp)) cmp = 0;
                    } else {
                        cmp = av.localeCompare(bv, undefined, { numeric: true, sensitivity: 'base' });
                    }
                    if (cmp === 0) cmp = aIndex - bIndex;
                    return sortDir === 'desc' ? -cmp : cmp;
                });
                sorted.forEach(function (row) {
                    tbody.appendChild(row);
                });
            }

            function applyList() {
                const query = search.value.trim().toLowerCase();
                let shown = 0;
                rows.forEach(function (row) {
                    const match = rowMatches(row, query);
                    row.hidden = !match;
                    if (match) shown++;
                });
                sortRows();
                const filtering = query !== '' || filtersActive();
                if (hint) {
                    if (!filtering) {
                        hint.textContent = textOf('hint_idle');
                    } else if (shown === 0) {
                        hint.textContent = textOf('empty');
                    } else if (shown === 1) {
                        hint.textContent = textOf('hint_one');
                    } else {
                        hint.textContent = textOf('hint_many').replace(':count', String(shown));
                    }
                }
                if (empty) {
                    empty.hidden = shown !== 0;
                }
            }

            function syncStickyTop() {
                let stickyBottom = 0;
                document.querySelectorAll('.local-env-banner, .bakery-nav').forEach(function (el) {
                    if (!el || el.hidden) return;
                    const style = window.getComputedStyle(el);
                    if (style.position !== 'sticky' && style.position !== 'fixed') return;
                    const top = parseFloat(style.top) || 0;
                    stickyBottom = Math.max(stickyBottom, top + el.offsetHeight);
                });
                if (stickyBottom > 0) {
                    document.documentElement.style.setProperty('--customers-sticky-top', Math.ceil(stickyBottom) + 'px');
                }
            }

            search.addEventListener('input', applyList);
            search.addEventListener('keydown', function (event) {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                const first = visibleRows()[0];
                if (!first) return;
                const link = first.querySelector('a.customer-name-link');
                if (link && link.href) {
                    window.location.href = link.href;
                }
            });

            chips.forEach(function (chip) {
                chip.addEventListener('click', function () {
                    const turningOn = chip.getAttribute('aria-pressed') !== 'true';
                    const key = chip.getAttribute('data-filter');
                    const statusKeys = ['active', 'inactive', 'archived'];
                    if (turningOn && statusKeys.indexOf(key) !== -1) {
                        chips.forEach(function (other) {
                            const otherKey = other.getAttribute('data-filter');
                            if (statusKeys.indexOf(otherKey) !== -1) {
                                other.setAttribute('aria-pressed', 'false');
                            }
                        });
                    }
                    chip.setAttribute('aria-pressed', turningOn ? 'true' : 'false');
                    applyList();
                });
            });

            table.querySelectorAll('.customers-sort').forEach(function (button) {
                button.addEventListener('click', function () {
                    const key = button.getAttribute('data-sort-key') || '';
                    if (sortKey === key) {
                        sortDir = sortDir === 'asc' ? 'desc' : 'asc';
                    } else {
                        sortKey = key;
                        sortDir = 'asc';
                    }
                    table.querySelectorAll('thead th[data-sort-key]').forEach(function (th) {
                        const thKey = th.getAttribute('data-sort-key');
                        th.setAttribute('aria-sort', thKey === sortKey ? (sortDir === 'desc' ? 'descending' : 'ascending') : 'none');
                    });
                    applyList();
                });
            });

            syncStickyTop();
            window.addEventListener('resize', syncStickyTop);
            applyList();

            const highlighted = table.querySelector('tbody tr.is-highlighted');
            if (highlighted && !highlighted.hidden) {
                highlighted.scrollIntoView({ block: 'center', behavior: 'smooth' });
            }
        })();

        function showCustomerForm() {
            document.getElementById('customerForm').style.display = 'block';
            document.getElementById('formTitle').textContent = customersText.formAdd;
            document.getElementById('customerFormElement').reset();
            document.getElementById('customerFormElement').action.value = 'create';
            document.getElementById('name').focus();
        }

        function hideCustomerForm() {
            document.getElementById('customerForm').style.display = 'none';
        }

        function editCustomer(customer) {
            document.getElementById('formTitle').textContent = customersText.formEdit;
            document.getElementById('customerFormElement').action.value = 'update';
            document.getElementById('customerFormElement').id.value = customer.id;
            document.getElementById('name').value = customer.name || '';
            document.getElementById('email').value = customer.email || '';
            document.getElementById('phone').value = customer.phone || '';
            document.getElementById('address').value = customer.address || '';
            document.getElementById('zone').value = customer.zone || '';
            document.getElementById('deliver_by').value = customer.deliver_by || '';
            document.getElementById('deliver_after').value = customer.deliver_after || '';
            document.getElementById('default_pan_dulce_price').value = customer.default_pan_dulce_price || '';
            document.getElementById('portal_phone').value = customer.portal_phone || '';
            document.getElementById('portal_code').value = customer.portal_code || '';
            document.getElementById('portal_enabled').checked = customer.portal_enabled == 1;
            document.getElementById('sf_baker_enabled').checked = customer.sf_baker_enabled == 1;
            document.getElementById('pricing_tier').value = customer.pricing_tier || 'retail';
            document.getElementById('payment_terms').value = customer.payment_terms || (customer.payment_collection === 'cod' ? 'cod' : 'invoice');
            document.getElementById('customerForm').style.display = 'block';
            document.getElementById('name').focus();
        }

        function copyCustomer(customer) {
            document.getElementById('formTitle').textContent = customersText.formCopy;
            document.getElementById('customerFormElement').action.value = 'create';
            document.getElementById('customerFormElement').id.value = '';
            document.getElementById('name').value = customer.name + customersText.copySuffix;
            document.getElementById('email').value = customer.email || '';
            document.getElementById('phone').value = customer.phone || '';
            document.getElementById('address').value = customer.address || '';
            document.getElementById('zone').value = customer.zone || '';
            document.getElementById('deliver_by').value = customer.deliver_by || '';
            document.getElementById('deliver_after').value = customer.deliver_after || '';
            document.getElementById('default_pan_dulce_price').value = customer.default_pan_dulce_price || '';
            document.getElementById('portal_phone').value = '';
            document.getElementById('portal_code').value = '';
            document.getElementById('portal_enabled').checked = false;
            document.getElementById('sf_baker_enabled').checked = false;
            document.getElementById('pricing_tier').value = customer.pricing_tier || 'retail';
            document.getElementById('payment_terms').value = customer.payment_terms || (customer.payment_collection === 'cod' ? 'cod' : 'invoice');
            document.getElementById('customerForm').style.display = 'block';
            document.getElementById('name').focus();
            document.getElementById('name').select();
        }

        function deleteCustomer(id, name) {
            document.getElementById('deleteCustomerId').value = id;
            document.getElementById('deleteCustomerName').textContent = name;
            document.getElementById('deleteModal').style.display = 'block';
        }

        function hideDeleteModal() {
            document.getElementById('deleteModal').style.display = 'none';
        }

        function validateForm() {
            const name = document.getElementById('name').value.trim();
            const deliverBy = document.getElementById('deliver_by').value;
            const deliverAfter = document.getElementById('deliver_after').value;
            
            if (!name) {
                showMessage(customersText.nameMissing, 'error');
                return false;
            }

            // Validate time constraints
            if (deliverBy && deliverAfter) {
                if (deliverAfter >= deliverBy) {
                    showMessage(customersText.timeOrder, 'error');
                    return false;
                }
            }
            
            return true;
        }

        function toggleEditMode() {
            editMode = !editMode;
            const editModeText = document.getElementById('editModeText');
            const table = document.getElementById('customersTable');
            
            if (editMode) {
                editModeText.textContent = customersText.quickEditOff;
                table.classList.add('edit-mode');
                showMessage(customersText.quickEditEnabled, 'success');
                enableQuickEdit();
            } else {
                editModeText.textContent = customersText.quickEditOn;
                table.classList.remove('edit-mode');
                showMessage(customersText.quickEditDisabled, 'info');
                disableQuickEdit();
            }
        }

        function enableQuickEdit() {
            const editableCells = document.querySelectorAll('.editable');
            editableCells.forEach(cell => {
                cell.addEventListener('click', handleCellClick);
                cell.style.cursor = 'pointer';
            });
        }

        function disableQuickEdit() {
            const editableCells = document.querySelectorAll('.editable');
            editableCells.forEach(cell => {
                cell.removeEventListener('click', handleCellClick);
                cell.style.cursor = 'default';
                // Reset any active editing
                resetCellEdit(cell);
            });
        }

        function handleCellClick(event) {
            if (!editMode) return;
            
            const cell = event.target.closest('.editable');
            if (!cell) return;
            
            const field = cell.dataset.field;
            const customerId = cell.closest('tr').dataset.customerId;
            
            // Don't edit if already editing this cell
            if (cell.classList.contains('editing')) return;
            
            startCellEdit(cell, customerId, field);
        }

        function startCellEdit(cell, customerId, field) {
            cell.classList.add('editing');
            
            if (field === 'zone') {
                // Handle zone field with dropdown
                const currentValue = cell.textContent.trim();
                const select = document.createElement('select');
                select.style.width = '100%';
                select.style.border = '2px solid #007bff';
                select.style.borderRadius = '4px';
                select.style.padding = '4px';
                select.style.fontFamily = 'inherit';
                select.style.fontSize = 'inherit';
                
                // Add empty option
                const emptyOption = document.createElement('option');
                emptyOption.value = '';
                emptyOption.textContent = customersText.noZone;
                select.appendChild(emptyOption);
                
                // Add zone options
                zones.forEach(zone => {
                    const option = document.createElement('option');
                    option.value = zone;
                    option.textContent = zone;
                    if (zone === currentValue || (currentValue === customersText.noZone && zone === '')) {
                        option.selected = true;
                    }
                    select.appendChild(option);
                });
                
                cell.innerHTML = '';
                cell.appendChild(select);
                select.focus();
                
                select.addEventListener('blur', function() {
                    finishZoneEdit(cell, customerId, field, select.value, currentValue);
                });
                
                select.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter') {
                        select.blur();
                    } else if (e.key === 'Escape') {
                        cancelCellEdit(cell, currentValue);
                    }
                });
                
            } else if (field === 'deliver_by' || field === 'deliver_after') {
                // Handle time fields
                const timeInput = cell.querySelector('.time-input');
                const timeDisplay = cell.querySelector('.time-display');
                
                if (timeInput && timeDisplay) {
                    timeDisplay.style.display = 'none';
                    timeInput.style.display = 'block';
                    timeInput.style.border = '2px solid #007bff';
                    timeInput.focus();
                    
                    const originalValue = timeInput.value;
                    
                    timeInput.addEventListener('blur', function() {
                        finishTimeEdit(cell, customerId, field, timeInput.value, originalValue);
                    });
                    
                    timeInput.addEventListener('keydown', function(e) {
                        if (e.key === 'Enter') {
                            timeInput.blur();
                        } else if (e.key === 'Escape') {
                            cancelTimeEdit(cell, originalValue);
                        }
                    });
                }
            } else if (field === 'default_pan_dulce_price') {
                // Handle price field
                const priceInput = cell.querySelector('.price-input');
                const priceDisplay = cell.querySelector('.price-display');
                
                if (priceInput && priceDisplay) {
                    priceDisplay.style.display = 'none';
                    priceInput.style.display = 'block';
                    priceInput.style.border = '2px solid #007bff';
                    priceInput.focus();
                    priceInput.select();
                    
                    const originalValue = priceInput.value;
                    
                    priceInput.addEventListener('blur', function() {
                        finishPriceEdit(cell, customerId, field, priceInput.value, originalValue);
                    });
                    
                    priceInput.addEventListener('keydown', function(e) {
                        if (e.key === 'Enter') {
                            priceInput.blur();
                        } else if (e.key === 'Escape') {
                            cancelPriceEdit(cell, originalValue);
                        }
                    });
                }
            } else {
                // Handle text fields
                const originalText = cell.textContent.trim();
                
                if (field === 'address') {
                    const textarea = document.createElement('textarea');
                    textarea.value = originalText;
                    textarea.style.width = '100%';
                    textarea.style.height = '60px';
                    textarea.style.border = '2px solid #007bff';
                    textarea.style.borderRadius = '4px';
                    textarea.style.padding = '4px';
                    textarea.style.fontFamily = 'inherit';
                    textarea.style.fontSize = 'inherit';
                    
                    cell.innerHTML = '';
                    cell.appendChild(textarea);
                    textarea.focus();
                    
                    textarea.addEventListener('blur', function() {
                        finishTextEdit(cell, customerId, field, textarea.value, originalText);
                    });
                    
                    textarea.addEventListener('keydown', function(e) {
                        if (e.key === 'Enter' && e.ctrlKey) {
                            textarea.blur();
                        } else if (e.key === 'Escape') {
                            cancelCellEdit(cell, originalText);
                        }
                    });
                } else {
                    const input = document.createElement('input');
                    input.type = field === 'email' ? 'email' : 'text';
                    input.value = originalText;
                    input.style.width = '100%';
                    input.style.border = '2px solid #007bff';
                    input.style.borderRadius = '4px';
                    input.style.padding = '4px';
                    input.style.fontFamily = 'inherit';
                    input.style.fontSize = 'inherit';
                    
                    cell.innerHTML = '';
                    cell.appendChild(input);
                    input.focus();
                    input.select();
                    
                    input.addEventListener('blur', function() {
                        finishTextEdit(cell, customerId, field, input.value, originalText);
                    });
                    
                    input.addEventListener('keydown', function(e) {
                        if (e.key === 'Enter') {
                            input.blur();
                        } else if (e.key === 'Escape') {
                            cancelCellEdit(cell, originalText);
                        }
                    });
                }
            }
        }

        function finishZoneEdit(cell, customerId, field, newValue, originalValue) {
            if (newValue !== originalValue && newValue !== (originalValue === customersText.noZone ? '' : originalValue)) {
                // Save to database
                saveFieldValue(customerId, field, newValue)
                    .then(success => {
                        if (success) {
                            updateZoneDisplay(cell, newValue);
                            showMessage(customersText.zoneSaved, 'success');
                        } else {
                            cancelCellEdit(cell, originalValue);
                            showMessage(customersText.zoneFailed, 'error');
                        }
                    });
            } else {
                updateZoneDisplay(cell, newValue);
            }
            
            cell.classList.remove('editing');
        }

        function customersRememberSort(cell, value) {
            if (!cell) return;
            cell.setAttribute('data-sort', String(value == null ? '' : value).trim().toLowerCase());
        }

        function updateZoneDisplay(cell, value) {
            customersRememberSort(cell, value);
            if (value) {
                const zoneClass = 'zone-' + value.toLowerCase().replace(/[\s\/]/g, '-');
                cell.innerHTML = `<span class="zone-badge ${zoneClass}">${value}</span>`;
            } else {
                cell.innerHTML = '';
                var noZoneSpan = document.createElement('span');
                noZoneSpan.className = 'text-muted';
                noZoneSpan.textContent = customersText.noZone;
                cell.appendChild(noZoneSpan);
            }
        }

        function finishTimeEdit(cell, customerId, field, newValue, originalValue) {
            const timeDisplay = cell.querySelector('.time-display');
            const timeInput = cell.querySelector('.time-input');
            
            if (newValue !== originalValue) {
                // Save to database
                saveFieldValue(customerId, field, newValue)
                    .then(success => {
                        if (success) {
                            timeInput.value = newValue;
                            customersRememberSort(cell, newValue);
                            cell.classList.toggle('is-empty', !newValue);
                            updateTimeDisplay(timeDisplay, newValue);
                            showMessage(customersText.timeSaved, 'success');
                        } else {
                            timeInput.value = originalValue;
                            updateTimeDisplay(timeDisplay, originalValue);
                            showMessage(customersText.timeFailed, 'error');
                        }
                    });
            } else {
                updateTimeDisplay(timeDisplay, newValue);
            }
            
            timeDisplay.style.display = 'block';
            timeInput.style.display = 'none';
            cell.classList.remove('editing');
        }

        function updateTimeDisplay(timeDisplay, value) {
            if (value) {
                const time = new Date('1970-01-01T' + value);
                timeDisplay.textContent = window.bakeryLocaleTime ? window.bakeryLocaleTime(time) : time.toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'});
                timeDisplay.className = 'time-display';
            } else {
                timeDisplay.textContent = customersText.noConstraint;
                timeDisplay.className = 'time-display text-muted';
            }
        }

        function finishTextEdit(cell, customerId, field, newValue, originalValue) {
            if (newValue !== originalValue) {
                // Save to database
                saveFieldValue(customerId, field, newValue)
                    .then(success => {
                        if (success) {
                            cell.textContent = newValue || (field === 'email' ? '' : '');
                            customersRememberSort(cell, newValue);
                            cell.classList.toggle('is-empty', !String(newValue || '').trim());
                            showMessage(customersText.fieldSaved, 'success');
                        } else {
                            cell.textContent = originalValue;
                            showMessage(customersText.fieldFailed, 'error');
                        }
                    });
            } else {
                cell.textContent = newValue;
            }
            
            cell.classList.remove('editing');
        }

        function cancelTimeEdit(cell, originalValue) {
            const timeDisplay = cell.querySelector('.time-display');
            const timeInput = cell.querySelector('.time-input');
            
            timeInput.value = originalValue;
            updateTimeDisplay(timeDisplay, originalValue);
            timeDisplay.style.display = 'block';
            timeInput.style.display = 'none';
            cell.classList.remove('editing');
        }

        function finishPriceEdit(cell, customerId, field, newValue, originalValue) {
            const priceDisplay = cell.querySelector('.price-display');
            const priceInput = cell.querySelector('.price-input');
            
            if (newValue !== originalValue) {
                // Save to database
                saveFieldValue(customerId, field, newValue)
                    .then(success => {
                        if (success) {
                            priceInput.value = newValue;
                            customersRememberSort(cell, newValue);
                            updatePriceDisplay(priceDisplay, newValue);
                            showMessage(customersText.priceSaved, 'success');
                        } else {
                            priceInput.value = originalValue;
                            updatePriceDisplay(priceDisplay, originalValue);
                            showMessage(customersText.priceFailed, 'error');
                        }
                    });
            } else {
                updatePriceDisplay(priceDisplay, newValue);
            }
            
            priceDisplay.style.display = 'block';
            priceInput.style.display = 'none';
            cell.classList.remove('editing');
        }

        function updatePriceDisplay(priceDisplay, value) {
            if (value && value !== '') {
                const price = parseFloat(value);
                if (!isNaN(price)) {
                    priceDisplay.textContent = '$' + price.toFixed(2);
                    priceDisplay.className = 'price-display';
                } else {
                    priceDisplay.textContent = customersText.standardPricing;
                    priceDisplay.className = 'price-display text-muted';
                }
            } else {
                priceDisplay.textContent = customersText.standardPricing;
                priceDisplay.className = 'price-display text-muted';
            }
        }

        function cancelPriceEdit(cell, originalValue) {
            const priceDisplay = cell.querySelector('.price-display');
            const priceInput = cell.querySelector('.price-input');
            
            priceInput.value = originalValue;
            updatePriceDisplay(priceDisplay, originalValue);
            priceDisplay.style.display = 'block';
            priceInput.style.display = 'none';
            cell.classList.remove('editing');
        }

        function cancelCellEdit(cell, originalValue) {
            cell.textContent = originalValue;
            cell.classList.remove('editing');
        }

        function resetCellEdit(cell) {
            cell.classList.remove('editing');
            const timeDisplay = cell.querySelector('.time-display');
            const timeInput = cell.querySelector('.time-input');
            const priceDisplay = cell.querySelector('.price-display');
            const priceInput = cell.querySelector('.price-input');
            
            if (timeDisplay && timeInput) {
                timeDisplay.style.display = 'block';
                timeInput.style.display = 'none';
            }
            
            if (priceDisplay && priceInput) {
                priceDisplay.style.display = 'block';
                priceInput.style.display = 'none';
            }
        }

        async function saveFieldValue(customerId, field, value) {
            try {
                const formData = new FormData();
                formData.append('action', 'quick_edit');
                formData.append('id', customerId);
                formData.append('field', field);
                formData.append('value', value);
                
                const response = await fetch('customers.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                return result.success;
            } catch (error) {
                console.error('Error saving field:', error);
                return false;
            }
        }

        function showBulkAddModal() {
            document.getElementById('bulkAddModal').style.display = 'block';
            document.getElementById('bulkNames').focus();
        }

        function hideBulkAddModal() {
            document.getElementById('bulkAddModal').style.display = 'none';
        }

        function submitBulkAdd(event) {
            event.preventDefault();
            const names = document.getElementById('bulkNames').value.trim().split('\n').filter(name => name.trim());
            
            if (names.length === 0) {
                // The page message sits behind this modal, so say it on the box itself.
                const bulkBox = document.getElementById('bulkNames');
                if (bulkBox.setCustomValidity && bulkBox.reportValidity) {
                    bulkBox.setCustomValidity(customersText.bulkEmpty);
                    bulkBox.reportValidity();
                    bulkBox.oninput = function () { bulkBox.setCustomValidity(''); };
                } else {
                    showMessage(customersText.bulkEmpty, 'error');
                }
                return false;
            }
            
            const formData = new FormData();
            formData.append('action', 'bulk_create');
            formData.append('names', JSON.stringify(names));
            
            fetch('customers.php', {
                method: 'POST',
                body: formData
            }).then(() => {
                window.location.reload();
            }).catch(error => {
                showMessage(customersText.bulkFailed.replace(':error', function () { return error.message; }), 'error');
            });
            
            return false;
        }

        function showMessage(message, type) {
            // Create or update message display
            let messageDiv = document.querySelector('.temp-message');
            if (!messageDiv) {
                messageDiv = document.createElement('div');
                messageDiv.className = 'temp-message';
                document.querySelector('.container').insertBefore(messageDiv, document.querySelector('.action-bar'));
            }
            
            messageDiv.className = `temp-message ${type}`;
            messageDiv.textContent = message;
            messageDiv.style.display = 'block';
            if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
                window.BakeryUI.enhanceToast(messageDiv);
            }
            
            // Auto-hide after 3 seconds
            setTimeout(() => {
                messageDiv.style.display = 'none';
            }, 3000);
        }

        // Close modals when clicking outside
        window.onclick = function(event) {
            const customerForm = document.getElementById('customerForm');
            const deleteModal = document.getElementById('deleteModal');
            const bulkAddModal = document.getElementById('bulkAddModal');
            
            if (event.target === customerForm) {
                hideCustomerForm();
            } else if (event.target === deleteModal) {
                hideDeleteModal();
            } else if (event.target === bulkAddModal) {
                hideBulkAddModal();
            }
        }

        // Hide mobile scroll hint after user starts scrolling
        document.addEventListener('DOMContentLoaded', function() {
            const tableContainer = document.querySelector('.table-responsive');
            const scrollHint = document.querySelector('.mobile-scroll-hint');
            
            if (tableContainer && scrollHint) {
                let hasScrolled = false;
                
                tableContainer.addEventListener('scroll', function() {
                    if (!hasScrolled) {
                        hasScrolled = true;
                        scrollHint.style.opacity = '0';
                        setTimeout(() => {
                            scrollHint.parentElement.style.display = 'none';
                        }, 300);
                    }
                });
            }
        });
    </script>

    <style>
        /* Shared layout, buttons, alerts: css/base.css */

        /* Action Bar */
        .action-bar {
            display: flex;
            gap: 15px;
            margin-bottom: 25px;
            flex-wrap: wrap;
            align-items: center;
        }

        .customer-search {
            flex: 1;
            min-width: 220px;
            max-width: 380px;
            padding: 10px 14px;
            border: 1px solid #d9d3ce;
            border-radius: 8px;
            font-size: 15px;
        }

        .customer-search-hint {
            font-size: 0.82rem;
            color: #7f7064;
            white-space: nowrap;
        }

        .customer-name-link {
            color: inherit;
            font-weight: 600;
            text-decoration: none;
        }

        .customer-name-link:hover {
            color: #275f8c;
            text-decoration: underline;
        }

        #customersTable tbody tr.is-highlighted {
            outline: 2px solid #3084c8;
            outline-offset: -2px;
            background: #eef8ff;
        }

        .btn-icon {
            background: none;
            border: none;
            font-size: 18px;
            cursor: pointer;
            padding: 8px;
            margin: 2px;
            border-radius: 4px;
            transition: background-color 0.3s ease;
        }

        .btn-icon:hover {
            background-color: #fbf8f4;
        }

        /* Header buttons: phone-size touch targets */
        .action-bar .btn-primary,
        .action-bar .btn-secondary,
        .action-bar .btn-info {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: 10px 16px;
            font-size: 1rem;
            box-sizing: border-box;
        }

        .action-bar .icon {
            margin-right: 6px;
            font-style: normal;
        }

        /* Phone cards: icons wrap instead of pushing the page sideways,
           and empty contact/time rows are hidden (shown again in Quick Edit). */
        @media (max-width: 480px) {
            #customersTable tbody td.actions {
                flex-wrap: wrap;
            }
            #customersTable:not(.edit-mode) tbody td.is-empty {
                display: none;
            }
        }
        @container customers-table (width < 40rem) {
            #customersTable tbody td.actions {
                flex-wrap: wrap;
            }
            #customersTable:not(.edit-mode) tbody td.is-empty {
                display: none;
            }
        }

        /* Modal Styles */
        .modal {
            display: none;
            position: fixed;
            /* Above the sticky phone nav (1100), below its More sheet (1200). */
            z-index: 1150;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0,0,0,0.5);
            backdrop-filter: blur(3px);
        }

        .modal-content {
            background-color: white;
            margin: 5% auto;
            padding: 30px;
            border-radius: 12px;
            width: 90%;
            max-width: 600px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.3);
            position: relative;
            max-height: 80vh;
            overflow-y: auto;
        }

        .close {
            color: #b3a99f;
            font-size: 28px;
            font-weight: bold;
            line-height: 1;
            cursor: pointer;
            position: absolute;
            right: 8px;
            top: 8px;
            width: 44px;
            height: 44px;
            min-width: var(--sf-touch-min, 44px);
            min-height: var(--sf-touch-min, 44px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            margin: 0;
            border: 0;
            border-radius: 8px;
            background: transparent;
            font-family: inherit;
        }

        .modal-content > h2 {
            padding-right: 44px;
        }

        .modal .form-actions .btn {
            white-space: normal;
            text-align: center;
        }

        .close:hover {
            color: #000;
        }

        /* Form Styles */
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 20px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group label {
            font-weight: 600;
            margin-bottom: 8px;
            color: #584e45;
            font-size: 14px;
        }

        .form-group input, .form-group textarea, .form-group select {
            width: 100%;
            padding: 10px;
            border: 2px solid #e8dcc5;
            border-radius: 4px;
            font-family: inherit;
            font-size: inherit;
            transition: border-color 0.3s ease;
        }

        .form-group input:focus, .form-group textarea:focus, .form-group select:focus {
            outline: none;
            border-color: #0081ea;
            box-shadow: 0 0 0 3px rgba(0, 129, 234, 0.1);
        }

        .delivery-constraints, .pricing-constraints {
            background: #fbf8f4;
            border: 1px solid #eae0cd;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
        }

        .delivery-constraints h3, .pricing-constraints h3 {
            margin: 0 0 15px 0;
            color: #584e45;
            font-size: 18px;
        }

        .help-text {
            color: #807165;
            font-size: 0.85em;
            margin-top: 5px;
            line-height: 1.4;
        }

        .form-actions {
            display: flex;
            gap: 15px;
            justify-content: flex-end;
            margin-top: 25px;
            padding-top: 20px;
            border-top: 1px solid #eae0cd;
        }

        /* Table Styles */
        .table-responsive {
            margin-top: 20px;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }

        #customersTable {
            width: 100%;
            border-collapse: collapse;
            background: white;
        }

        #customersTable th {
            background: #0081ea;
            color: white;
            padding: 15px 10px;
            text-align: left;
            font-weight: bold;
            border-bottom: 2px solid #005aa3;
        }

        #customersTable td {
            padding: 12px 10px;
            border-bottom: 1px solid #eae0cd;
            vertical-align: middle;
        }

        #customersTable tr:hover {
            background-color: #fbf8f4;
        }

        /* Zone Badge Styles */
        .zone-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .zone-centro {
            background: #0081ea;
            color: white;
        }

        .zone-mission {
            background: #da3b2c;
            color: white;
        }

        .zone-ruta-sour-flour {
            background: #28a562;
            color: white;
        }

        .zone-daly-city-san-mateo {
            background: #fd7e28;
            color: white;
        }

        .zone-north-bay {
            background: #8a4f28;
            color: white;
        }

        .zone-east-bay {
            background: #20cb70;
            color: white;
        }

        /* Quick Edit Mode */
        #customersTable.edit-mode .editable {
            background-color: #fff4c6;
            border: 1px dashed #ffc043;
            position: relative;
        }

        #customersTable.edit-mode .editable:hover {
            background-color: #ffea98;
            border-color: #ffb07c;
        }

        .text-muted {
            color: #807165 !important;
            font-style: italic;
        }

        /* Responsive Design */
        @media (max-width: 768px) {
            .form-row {
                grid-template-columns: 1fr;
                gap: 15px;
            }
            
            .action-bar {
                flex-direction: column;
                align-items: stretch;
            }

            /* Large system fonts: labels and the search hint wrap inside the
               screen instead of widening the bar. */
            .action-bar > * {
                min-width: 0;
                max-width: 100%;
            }

            .action-bar .btn-primary,
            .action-bar .btn-secondary,
            .action-bar .btn-info {
                white-space: normal;
                text-align: center;
            }

            .customer-search {
                min-width: 0;
                max-width: none;
            }

            .customer-search-hint {
                white-space: normal;
            }
            
            .btn-primary, .btn-secondary, .btn-info {
                justify-content: center;
            }
            
            .modal-content {
                margin: 2% auto;
                width: 95%;
                padding: 20px;
            }
            
            .form-actions {
                flex-direction: column;
            }
        }

        @media (max-width: 768px) {
            /* Mobile table layout */
            .table-responsive {
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
            }
            
            #customersTable {
                min-width: 800px; /* Ensure all columns are visible */
            }
            
            #customersTable th,
            #customersTable td {
                padding: 8px 6px;
                font-size: 14px;
                white-space: nowrap;
            }
            
            /* Make actions column wider for touch */
            #customersTable .actions {
                min-width: 120px;
            }
            
            /* Adjust zone badges for mobile */
            .zone-badge {
                padding: 3px 8px;
                font-size: 11px;
                white-space: nowrap;
            }
            
            /* Make price display more compact */
            .price-display {
                font-size: 13px;
                white-space: nowrap;
            }
            
            /* Adjust time display for mobile */
            .time-display {
                font-size: 13px;
                white-space: nowrap;
            }
        }

        @media (max-width: 480px) {
            .container {
                padding: 10px;
            }
            
            h1 {
                font-size: 1.8rem;
            }
            
            /* Even more compact for very small screens */
            #customersTable th,
            #customersTable td {
                padding: 6px 4px;
                font-size: 12px;
            }
            
            .zone-badge {
                padding: 2px 6px;
                font-size: 10px;
            }
            
            .price-display, .time-display {
                font-size: 12px;
            }
            
            /* Make buttons more touch-friendly */
            .btn-icon {
                padding: 10px;
                font-size: 16px;
                min-width: 44px;
                min-height: 44px;
            }
            
            /* Adjust modal for very small screens */
            .modal-content {
                margin: 1% auto;
                width: 98%;
                padding: 15px;
            }
        }

        /* Add horizontal scroll indicator */
        .table-responsive::after {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            bottom: 0;
            width: 20px;
            background: linear-gradient(to right, transparent, rgba(255,255,255,0.8));
            pointer-events: none;
            opacity: 0;
            transition: opacity 0.3s;
        }

        .table-responsive:hover::after {
            opacity: 1;
        }

        /* Mobile table header */
        .mobile-table-header {
            display: none;
            background: #fbf8f4;
            padding: 10px;
            text-align: center;
            border-bottom: 1px solid #eae0cd;
        }

        .mobile-scroll-hint {
            color: #807165;
            font-size: 14px;
            font-weight: 500;
        }

        /* Improve touch targets */
        @media (max-width: 768px) {
            .mobile-table-header {
                display: block;
            }
            
            .editable {
                min-height: 44px;
                display: flex;
                align-items: center;
            }
            
            /* Make sure text doesn't wrap in cells */
            #customersTable td {
                vertical-align: middle;
            }
        }
    </style>
    <link rel="stylesheet" href="<?php echo bakery_asset_href('css/customers-list.css'); ?>">
</div>

<?php require_once 'includes/footer.php'; ?> 
