<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('customers', 'view');

$pageTitle = 'Customers';
$activeNav = 'customers';

// Location masters (Country -> State -> City). Safe if already exists.
$pdo->exec("
CREATE TABLE IF NOT EXISTS `countries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `country_name` varchar(100) NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `country_name` (`country_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
$pdo->exec("
CREATE TABLE IF NOT EXISTS `states` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `country_id` int(11) NOT NULL,
  `state_name` varchar(120) NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `country_state` (`country_id`,`state_name`),
  FOREIGN KEY (`country_id`) REFERENCES `countries`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
$pdo->exec("
CREATE TABLE IF NOT EXISTS `cities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `state_id` int(11) NOT NULL,
  `city_name` varchar(120) NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `state_city` (`state_id`,`city_name`),
  FOREIGN KEY (`state_id`) REFERENCES `states`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

foreach ([
    'country'    => "ALTER TABLE customers ADD COLUMN country VARCHAR(100) NULL",
    'country_id' => "ALTER TABLE customers ADD COLUMN country_id INT(11) NULL",
    'state_id'   => "ALTER TABLE customers ADD COLUMN state_id INT(11) NULL",
    'city_id'    => "ALTER TABLE customers ADD COLUMN city_id INT(11) NULL",
] as $col => $ddl) {
    try { $pdo->query("SELECT $col FROM customers LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec($ddl); } catch (Throwable $e2) {} }
}

$countries = $pdo->query("SELECT id, country_name FROM countries WHERE is_active=1 ORDER BY country_name")->fetchAll(PDO::FETCH_ASSOC);

function inquiryCanConvertToCustomer(PDO $pdo, int $inqId): bool {
    if ($inqId <= 0 || !can('inquiries', 'edit') || !can('customers', 'add')) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT status, lead_type, customer_id, is_active FROM inquiries WHERE id = ?");
    $stmt->execute([$inqId]);
    $inq = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inq || (int) ($inq['is_active'] ?? 0) !== 1 || !empty($inq['customer_id'])) {
        return false;
    }
    if (($inq['status'] ?? '') !== 'Won') {
        return false;
    }
    $leadType = trim((string) ($inq['lead_type'] ?? ''));
    return $leadType === '' || strcasecmp($leadType, 'Other') === 0;
}

// Conversion data
$convInq = null;
if (isset($_GET['convert_inq'])) {
    $cId = (int)$_GET['convert_inq'];
    if (!inquiryCanConvertToCustomer($pdo, $cId)) {
        setFlash('danger', 'Convert to Customer is allowed only for Won inquiries.');
        redirect('pages/inquiries.php');
    }
    $stmt = $pdo->prepare("SELECT i.*, s.source_name FROM inquiries i LEFT JOIN inquiry_sources s ON i.source_id = s.id WHERE i.id = ?");
    $stmt->execute([$cId]);
    $convInq = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Optional column support (auto-create if missing)
$hasReferenceName = false;
try {
    $pdo->query("SELECT reference_name FROM customers LIMIT 1");
    $hasReferenceName = true;
} catch (PDOException $e) {
    try {
        // Keep it nullable so existing rows don't break.
        $pdo->exec("ALTER TABLE customers ADD COLUMN reference_name VARCHAR(150) NULL AFTER customer_name");
        $hasReferenceName = true;
    } catch (Throwable $e2) {
        $hasReferenceName = false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // Define user context for auto-assignment
    $roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
    $isManager = ($roleSlug === 'super_admin');
    $userId = (int)$_SESSION['user_id'];
    
    try {
        $countryId = (int)($_POST['country_id'] ?? 0) ?: null;
        $stateId   = (int)($_POST['state_id'] ?? 0) ?: null;
        $cityId    = (int)($_POST['city_id'] ?? 0) ?: null;

        $countryName = '';
        $stateName   = '';
        $cityName    = '';
        if ($countryId) {
            $stmt = $pdo->prepare("SELECT country_name FROM countries WHERE id=?");
            $stmt->execute([$countryId]);
            $countryName = (string)($stmt->fetchColumn() ?: '');
        }
        if ($stateId) {
            $stmt = $pdo->prepare("SELECT state_name FROM states WHERE id=?");
            $stmt->execute([$stateId]);
            $stateName = (string)($stmt->fetchColumn() ?: '');
        }
        if ($cityId) {
            $stmt = $pdo->prepare("SELECT city_name FROM cities WHERE id=?");
            $stmt->execute([$cityId]);
            $cityName = (string)($stmt->fetchColumn() ?: '');
        }

        if ($_POST['action'] === 'add') {
            requirePermission('customers', 'add');
            if (!empty($_POST['converted_from_inq_id']) && !inquiryCanConvertToCustomer($pdo, (int)$_POST['converted_from_inq_id'])) {
                setFlash('danger', 'Convert to Customer is allowed only for Won inquiries.');
                redirect('pages/inquiries.php');
            }
            // Store plain text (no htmlspecialchars) so "&" does not become "&amp;" in DB
            $customerCodeRaw = mb_strtoupper(trim(html_entity_decode((string) ($_POST['customer_code'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
            $customerNamePlain = mb_strtoupper(trim(html_entity_decode((string) ($_POST['customer_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
            if ($hasReferenceName) {
                $stmt = $pdo->prepare("
                    INSERT INTO customers
                        (customer_code, customer_name, reference_name, contact_person, phone, alternate_phone, email, address,
                         country, country_id, state_id, city_id, city, state, pincode,
                         gst_no, assigned_to, remarks, is_active, created_by)
                    VALUES
                        (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $customerCodeRaw === '' ? null : $customerCodeRaw,
                    $customerNamePlain,
                    sanitize($_POST['reference_name'] ?? ''),
                    sanitize($_POST['contact_person'] ?? ''),
                    sanitize($_POST['phone'] ?? ''),
                    sanitize($_POST['alternate_phone'] ?? ''),
                    sanitize($_POST['email'] ?? ''),
                    sanitize($_POST['address'] ?? ''),
                    sanitize($countryName),
                    $countryId,
                    $stateId,
                    $cityId,
                    sanitize($cityName ?: ($_POST['city'] ?? '')),
                    sanitize($stateName ?: ($_POST['state'] ?? '')),
                    sanitize($_POST['pincode'] ?? ''),
                    sanitize($_POST['gst_no'] ?? ''),
                    ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : (($roleSlug === 'dealer' || !$isManager) ? $userId : null),
                    sanitize($_POST['remarks'] ?? ''),
                    isset($_POST['is_active']) ? 1 : 0,
                    (int)($_SESSION['user_id'] ?? 0),
                ]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO customers
                        (customer_code, customer_name, contact_person, phone, alternate_phone, email, address,
                         country, country_id, state_id, city_id, city, state, pincode,
                         gst_no, assigned_to, remarks, is_active, created_by)
                    VALUES
                        (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $customerCodeRaw === '' ? null : $customerCodeRaw,
                    $customerNamePlain,
                    sanitize($_POST['contact_person'] ?? ''),
                    sanitize($_POST['phone'] ?? ''),
                    sanitize($_POST['alternate_phone'] ?? ''),
                    sanitize($_POST['email'] ?? ''),
                    sanitize($_POST['address'] ?? ''),
                    sanitize($countryName),
                    $countryId,
                    $stateId,
                    $cityId,
                    sanitize($cityName ?: ($_POST['city'] ?? '')),
                    sanitize($stateName ?: ($_POST['state'] ?? '')),
                    sanitize($_POST['pincode'] ?? ''),
                    sanitize($_POST['gst_no'] ?? ''),
                    ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : (($roleSlug === 'dealer' || !$isManager) ? $userId : null),
                    sanitize($_POST['remarks'] ?? ''),
                    isset($_POST['is_active']) ? 1 : 0,
                    (int)($_SESSION['user_id'] ?? 0),
                ]);
            }
            $newCustId = $pdo->lastInsertId();
            
            // If converted from inquiry, update inquiry
            if (!empty($_POST['converted_from_inq_id'])) {
                $inqId = (int)$_POST['converted_from_inq_id'];
                $up = $pdo->prepare("UPDATE inquiries SET lead_type='Customer', customer_id=? WHERE id=? AND status='Won' AND (customer_id IS NULL OR customer_id=0)");
                $up->execute([$newCustId, $inqId]);
            }

            setFlash('success', 'Customer added successfully!');
        } elseif ($_POST['action'] === 'edit') {
            requirePermission('customers', 'edit');
            $id = (int)($_POST['id'] ?? 0);
            $customerCodeRaw = mb_strtoupper(trim(html_entity_decode((string) ($_POST['customer_code'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
            $customerNamePlain = mb_strtoupper(trim(html_entity_decode((string) ($_POST['customer_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
            if ($hasReferenceName) {
                $stmt = $pdo->prepare("
                    UPDATE customers SET
                        customer_code=?,
                        customer_name=?,
                        reference_name=?,
                        contact_person=?,
                        phone=?,
                        alternate_phone=?,
                        email=?,
                        address=?,
                        country=?,
                        country_id=?,
                        state_id=?,
                        city_id=?,
                        city=?,
                        state=?,
                        pincode=?,
                        gst_no=?,
                        assigned_to=?,
                        remarks=?,
                        is_active=?
                    WHERE id=?
                ");
                $stmt->execute([
                    $customerCodeRaw === '' ? null : $customerCodeRaw,
                    $customerNamePlain,
                    sanitize($_POST['reference_name'] ?? ''),
                    sanitize($_POST['contact_person'] ?? ''),
                    sanitize($_POST['phone'] ?? ''),
                    sanitize($_POST['alternate_phone'] ?? ''),
                    sanitize($_POST['email'] ?? ''),
                    sanitize($_POST['address'] ?? ''),
                    sanitize($countryName),
                    $countryId,
                    $stateId,
                    $cityId,
                    sanitize($cityName ?: ($_POST['city'] ?? '')),
                    sanitize($stateName ?: ($_POST['state'] ?? '')),
                    sanitize($_POST['pincode'] ?? ''),
                    sanitize($_POST['gst_no'] ?? ''),
                    ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : null,
                    sanitize($_POST['remarks'] ?? ''),
                    isset($_POST['is_active']) ? 1 : 0,
                    $id,
                ]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE customers SET
                        customer_code=?,
                        customer_name=?,
                        contact_person=?,
                        phone=?,
                        alternate_phone=?,
                        email=?,
                        address=?,
                        country=?,
                        country_id=?,
                        state_id=?,
                        city_id=?,
                        city=?,
                        state=?,
                        pincode=?,
                        gst_no=?,
                        assigned_to=?,
                        remarks=?,
                        is_active=?
                    WHERE id=?
                ");
                $stmt->execute([
                    $customerCodeRaw === '' ? null : $customerCodeRaw,
                    $customerNamePlain,
                    sanitize($_POST['contact_person'] ?? ''),
                    sanitize($_POST['phone'] ?? ''),
                    sanitize($_POST['alternate_phone'] ?? ''),
                    sanitize($_POST['email'] ?? ''),
                    sanitize($_POST['address'] ?? ''),
                    sanitize($countryName),
                    $countryId,
                    $stateId,
                    $cityId,
                    sanitize($cityName ?: ($_POST['city'] ?? '')),
                    sanitize($stateName ?: ($_POST['state'] ?? '')),
                    sanitize($_POST['pincode'] ?? ''),
                    sanitize($_POST['gst_no'] ?? ''),
                    ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : null,
                    sanitize($_POST['remarks'] ?? ''),
                    isset($_POST['is_active']) ? 1 : 0,
                    $id,
                ]);
            }
            setFlash('success', 'Customer updated successfully!');
        } elseif ($_POST['action'] === 'delete') {
            requirePermission('customers', 'delete');
            $stmt = $pdo->prepare("DELETE FROM customers WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'Customer deleted successfully!');
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('pages/customers.php');
}

$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin');
$userId = (int)$_SESSION['user_id'];
$currentUser = getCurrentUser($pdo);
$canViewAllCustomers = $isManager
    || $roleSlug === 'admin'
    || can('customers', 'view_all');

if ($canViewAllCustomers) {
    $customers = $pdo->query("
        SELECT c.*, u.name AS created_by_name
        FROM customers c
        LEFT JOIN users u ON u.id = c.created_by
        ORDER BY c.id DESC
    ")->fetchAll();
} else {
    $stmt = $pdo->prepare("
        SELECT c.*, u.name AS created_by_name
        FROM customers c
        LEFT JOIN users u ON u.id = c.created_by
        WHERE (c.assigned_to = ? OR c.created_by = ?)
        ORDER BY c.id DESC
    ");
    $stmt->execute([$userId, $userId]);
    $customers = $stmt->fetchAll();
}
$users = [];
try {
    if (can('users', 'view')) {
        $users = $pdo->query("SELECT id, name FROM users WHERE is_active = 1 ORDER BY name")->fetchAll();
    }
} catch (Throwable $e) {
    $users = [];
}

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Customer Master</h4>
    <?php if (can('customers','add')): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#customerModal" onclick="resetCustomerForm()">
            <i class="bi bi-plus-lg me-2"></i>Add Customer
        </button>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive" style="min-height: 420px;">
            <table class="table table-hover align-middle mb-0" data-dt-page-length="100">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Customer</th>
                        <th>Phone</th>
                        <th>City</th>
                        <th>Status</th>
                        <th>Created By</th>
                        <?php if (can('customers','edit') || can('customers','delete')): ?>
                        <th class="text-end pe-4">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($customers as $c): ?>
                    <tr>
                        <td class="ps-4">
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($c['customer_name']); ?></div>
                            <div class="small text-muted">
                                <?= htmlspecialchars($c['customer_code'] ?: '-'); ?>
                                <?php if (!empty($c['gst_no'])): ?> · <?= htmlspecialchars($c['gst_no']); ?><?php endif; ?>
                                <?php if ($hasReferenceName && !empty($c['reference_name'])): ?> · Ref: <?= htmlspecialchars($c['reference_name']); ?><?php endif; ?>
                            </div>
                        </td>
                        <td><?= htmlspecialchars($c['phone'] ?: '-'); ?></td>
                        <td><?= htmlspecialchars($c['city'] ?: '-'); ?></td>
                        <td>
                            <?php if ((int)$c['is_active'] === 1): ?>
                                <span class="badge bg-success">Active</span>
                            <?php else: ?>
                                <span class="badge bg-danger">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($c['created_by_name'] ?: '-'); ?></div>
                            <div class="text-muted"><?= !empty($c['created_at']) ? date('d M Y', strtotime($c['created_at'])) : '-'; ?></div>
                        </td>
                        <?php if (can('customers','edit') || can('customers','delete')): ?>
                        <td class="text-end pe-4">
                            <?php if (can('customers','edit')): ?>
                                <button class="btn btn-sm btn-outline-primary me-1" onclick='editCustomer(<?= json_encode($c, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                    <i class="bi bi-pencil"></i>
                                </button>
                            <?php endif; ?>
                            <?php if (can('customers','delete')): ?>
                                <form method="POST" class="d-inline"
                                      data-confirm="Delete this customer?"
                                      data-confirm-title="Delete Customer"
                                      data-confirm-ok="Yes, Delete"
                                      data-confirm-cancel="Cancel">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$c['id']; ?>">
                                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Modal -->
<div class="modal fade" id="customerModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="customerModalTitle">Add Customer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="customerAction" value="add">
                <input type="hidden" name="id" id="customerId" value="">
                <input type="hidden" name="converted_from_inq_id" id="converted_from_inq_id" value="">

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Customer Code <span class="text-danger">*</span></label>
                        <input type="text" name="customer_code" id="customer_code" class="form-control text-uppercase" style="text-transform:uppercase;" autocomplete="off" required>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">GST No / PAN No</label>
                        <input type="text" name="gst_no" id="gst_no" class="form-control" placeholder="Optional">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Status</label>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" name="is_active" id="customer_is_active" value="1" checked>
                            <label class="form-check-label" for="customer_is_active">Active</label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Customer Name <span class="text-danger">*</span></label>
                        <input type="text" name="customer_name" id="customer_name" class="form-control text-uppercase" style="text-transform:uppercase;" autocomplete="off" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Contact Person</label>
                        <input type="text" name="contact_person" id="contact_person" class="form-control">
                    </div>
                </div>

                <?php if ($hasReferenceName): ?>
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Reference Name</label>
                    <input type="text" name="reference_name" id="reference_name" class="form-control" placeholder="Optional">
                </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <?php if ($isManager): ?>
                            <label class="form-label text-muted small fw-bold">Assigned To</label>
                            <select name="assigned_to" id="assigned_to" class="form-select">
                                <option value="">-- None --</option>
                                <?php foreach ($users as $u): ?>
                                    <option value="<?= (int)$u['id']; ?>"><?= htmlspecialchars($u['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="hidden" name="assigned_to" id="assigned_to" value="<?= (int)$userId; ?>">
                            <label class="form-label text-muted small fw-bold">Assigned To</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars((string)($currentUser['name'] ?? 'Assigned')); ?>" readonly>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Email</label>
                        <input type="email" name="email" id="email" class="form-control">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Phone <span class="text-danger">*</span></label>
                        <input type="text" name="phone" id="phone" class="form-control" required>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Alternate Phone</label>
                        <input type="text" name="alternate_phone" id="alternate_phone" class="form-control">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Pincode</label>
                        <input type="text" name="pincode" id="pincode" class="form-control">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold d-flex align-items-center justify-content-between">Country <a href="#" class="text-primary small fw-normal ms-1" onclick="openQuickAddLocation('country',null,null,'country_id','state_id','city_id');return false;"><i class="bi bi-plus-circle"></i> Add</a></label>
                        <select name="country_id" id="country_id" class="form-select">
                            <option value="">-- Select Country --</option>
                            <?php foreach ($countries as $ct): ?>
                                <option value="<?= (int)$ct['id']; ?>"><?= htmlspecialchars($ct['country_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold d-flex align-items-center justify-content-between">State <a href="#" class="text-primary small fw-normal ms-1" id="addStateLinkCust" onclick="openQuickAddLocation('state',null,document.getElementById('country_id').value,'','state_id','city_id');return false;"><i class="bi bi-plus-circle"></i> Add</a></label>
                        <select name="state_id" id="state_id" class="form-select" disabled>
                            <option value="">-- Select State --</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold d-flex align-items-center justify-content-between">City <a href="#" class="text-primary small fw-normal ms-1" id="addCityLinkCust" onclick="openQuickAddLocation('city',document.getElementById('state_id').value,document.getElementById('country_id').value,'','','city_id');return false;"><i class="bi bi-plus-circle"></i> Add</a></label>
                        <select name="city_id" id="city_id" class="form-select" disabled>
                            <option value="">-- Select City --</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Address</label>
                    <input type="text" name="address" id="address" class="form-control">
                </div>

                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Remarks</label>
                    <textarea name="remarks" id="remarks" class="form-control" rows="2"></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Customer</button>
            </div>
        </form>
    </div>
</div>

<!-- Quick-Add Location Mini-Modal -->
<div class="modal fade" id="quickAddLocationModal" tabindex="-1" style="z-index:1060;">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold" id="quickAddLocationTitle">Add Country</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="text" id="quickAddLocationInput" class="form-control" placeholder="Enter name" autofocus>
                <div id="quickAddLocationError" class="text-danger small mt-1" style="display:none;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="quickAddLocationSaveBtn">Save Location</button>
            </div>
        </div>
    </div>
</div>

<script>
const CURRENT_USER_ID = '<?= $_SESSION['user_id'] ?? ''; ?>';

// Customer Code + Customer Name — always UPPERCASE while typing
['customer_code', 'customer_name'].forEach(function (id) {
    var el = document.getElementById(id);
    if (!el) return;
    el.addEventListener('input', function () {
        var start = el.selectionStart, end = el.selectionEnd;
        el.value = String(el.value || '').toUpperCase();
        try { el.setSelectionRange(start, end); } catch (e) {}
    });
});

function resetCustomerForm() {
    document.getElementById('customerModalTitle').innerText = 'Add Customer';
    document.getElementById('customerAction').value = 'add';
    document.getElementById('customerId').value = '';
    ['customer_code','customer_name','reference_name','contact_person','phone','alternate_phone','email','address','pincode','gst_no','remarks'].forEach(function(id){
        var el = document.getElementById(id);
        if (el) el.value = '';
    });
    var country = document.getElementById('country_id');
    var state   = document.getElementById('state_id');
    var city    = document.getElementById('city_id');
    if (country) country.value = '';
    if (state) { state.innerHTML = '<option value=\"\">-- Select State --</option>'; state.disabled = true; }
    if (city)  { city.innerHTML  = '<option value=\"\">-- Select City --</option>'; city.disabled = true; }
    document.getElementById('assigned_to').value = CURRENT_USER_ID;
    document.getElementById('customer_is_active').checked = true;
    document.getElementById('converted_from_inq_id').value = '';
    var remarksEl = document.getElementById('remarks');
    if (remarksEl) remarksEl.rows = 2;
}

function editCustomer(c) {
    document.getElementById('customerModalTitle').innerText = 'Edit Customer';
    document.getElementById('customerAction').value = 'edit';
    document.getElementById('customerId').value = c.id || '';
    document.getElementById('customer_code').value = c.customer_code || '';
    document.getElementById('customer_name').value = c.customer_name || '';
    if (document.getElementById('reference_name')) document.getElementById('reference_name').value = c.reference_name || '';
    document.getElementById('contact_person').value = c.contact_person || '';
    document.getElementById('phone').value = c.phone || '';
    document.getElementById('alternate_phone').value = c.alternate_phone || '';
    document.getElementById('email').value = c.email || '';
    document.getElementById('address').value = c.address || '';
    document.getElementById('pincode').value = c.pincode || '';
    document.getElementById('gst_no').value = c.gst_no || '';
    document.getElementById('assigned_to').value = (c.assigned_to === null || typeof c.assigned_to === 'undefined') ? '' : String(c.assigned_to);
    document.getElementById('remarks').value = c.remarks || '';
    document.getElementById('remarks').rows = 2;
    document.getElementById('customer_is_active').checked = String(c.is_active) === '1';

    var country = document.getElementById('country_id');
    var state   = document.getElementById('state_id');
    var city    = document.getElementById('city_id');
    if (country) country.value = (c.country_id === null || typeof c.country_id === 'undefined') ? '' : String(c.country_id);
    if (state) { state.innerHTML = '<option value=\"\">-- Select State --</option>'; state.disabled = true; }
    if (city)  { city.innerHTML  = '<option value=\"\">-- Select City --</option>'; city.disabled = true; }
    if (c.country_id) {
        loadStates(String(c.country_id), c.state_id ? String(c.state_id) : '').then(function () {
            if (c.state_id) return loadCities(String(c.state_id), c.city_id ? String(c.city_id) : '');
        });
    }

    new bootstrap.Modal(document.getElementById('customerModal')).show();
}

function resetSelect(el, placeholder) {
    if (!el) return;
    el.innerHTML = '';
    var opt = document.createElement('option');
    opt.value = '';
    opt.textContent = placeholder;
    el.appendChild(opt);
}
function fillSelect(el, rows, placeholder) {
    resetSelect(el, placeholder);
    if (!el) return;
    rows.forEach(function (r) {
        var opt = document.createElement('option');
        opt.value = String(r.id);
        opt.textContent = r.name;
        el.appendChild(opt);
    });
}
function loadStates(countryId, selectedStateId) {
    var st = document.getElementById('state_id');
    var ct = document.getElementById('city_id');
    if (ct) { ct.disabled = true; fillSelect(ct, [], '-- Select City --'); }
    if (!countryId) {
        if (st) { st.disabled = true; fillSelect(st, [], '-- Select State --'); }
        return Promise.resolve();
    }
    return fetch('<?= BASE_URL ?>pages/api/locations.php?action=states&country_id=' + encodeURIComponent(countryId))
        .then(function (r) { return r.json(); })
        .then(function (d) {
            var rows = (d && d.rows) ? d.rows : [];
            fillSelect(st, rows, '-- Select State --');
            if (st) {
                st.disabled = false;
                if (selectedStateId) st.value = String(selectedStateId);
            }
        })
        .catch(function () {
            if (st) { st.disabled = true; fillSelect(st, [], '-- Select State --'); }
        });
}
function loadCities(stateId, selectedCityId) {
    var ct = document.getElementById('city_id');
    if (!stateId) {
        if (ct) { ct.disabled = true; fillSelect(ct, [], '-- Select City --'); }
        return Promise.resolve();
    }
    return fetch('<?= BASE_URL ?>pages/api/locations.php?action=cities&state_id=' + encodeURIComponent(stateId))
        .then(function (r) { return r.json(); })
        .then(function (d) {
            var rows = (d && d.rows) ? d.rows : [];
            fillSelect(ct, rows, '-- Select City --');
            if (ct) {
                ct.disabled = false;
                if (selectedCityId) ct.value = String(selectedCityId);
            }
        })
        .catch(function () {
            if (ct) { ct.disabled = true; fillSelect(ct, [], '-- Select City --'); }
        });
}

var countrySel = document.getElementById('country_id');
if (countrySel) countrySel.addEventListener('change', function () {
    loadStates(this.value);
});
var stateSel = document.getElementById('state_id');
if (stateSel) stateSel.addEventListener('change', function () {
    loadCities(this.value);
});


// ── Quick-Add Country / State / City ──────────────────────────────────────
var _qlApiPath = '<?= BASE_URL ?>pages/api/locations.php';
var _qlType = '', _qlStateId = null, _qlCountryId = null;
var _qlCountrySel = null, _qlStateSel = null, _qlCitySel = null;

function openQuickAddLocation(type, stateId, countryId, countrySelId, stateSelId, citySelId) {
    _qlType      = type;
    _qlStateId   = stateId   || null;
    _qlCountryId = countryId || null;
    _qlCountrySel = countrySelId ? document.getElementById(countrySelId) : null;
    _qlStateSel   = stateSelId   ? document.getElementById(stateSelId)   : null;
    _qlCitySel    = citySelId    ? document.getElementById(citySelId)     : null;
    var titles = { country:'Add New Country', state:'Add New State', city:'Add New City' };
    var placeholders = { country:'Country name', state:'State name', city:'City name' };
    document.getElementById('quickAddLocationTitle').innerText = titles[type] || 'Add';
    var inp = document.getElementById('quickAddLocationInput');
    inp.value = '';
    inp.placeholder = placeholders[type] || 'Enter name';
    document.getElementById('quickAddLocationError').style.display = 'none';
    new bootstrap.Modal(document.getElementById('quickAddLocationModal')).show();
    setTimeout(function(){ inp.focus(); }, 400);
}
document.getElementById('quickAddLocationSaveBtn').addEventListener('click', function() {
    var inp  = document.getElementById('quickAddLocationInput');
    var err  = document.getElementById('quickAddLocationError');
    var name = inp.value.trim();
    if (!name) { err.textContent = 'Name cannot be empty.'; err.style.display = ''; return; }
    var body = new FormData();
    body.append('action', 'add_' + _qlType);
    if (_qlType === 'country') body.append('country_name', name);
    if (_qlType === 'state')   { body.append('state_name', name); body.append('country_id', _qlCountryId || ''); }
    if (_qlType === 'city')    { body.append('city_name',  name); body.append('state_id',   _qlStateId   || ''); }
    fetch(_qlApiPath, { method:'POST', body: body })
        .then(function(r){ return r.json(); })
        .then(function(d) {
            if (!d.ok) { err.textContent = d.msg || 'Error saving.'; err.style.display = ''; return; }
            bootstrap.Modal.getInstance(document.getElementById('quickAddLocationModal')).hide();
            var newOpt = document.createElement('option');
            newOpt.value = String(d.id); newOpt.textContent = d.name;
            if (_qlType === 'country' && _qlCountrySel) {
                _qlCountrySel.appendChild(newOpt); _qlCountrySel.value = String(d.id);
                _qlCountrySel.dispatchEvent(new Event('change'));
            } else if (_qlType === 'state' && _qlStateSel) {
                _qlStateSel.disabled = false; _qlStateSel.appendChild(newOpt); _qlStateSel.value = String(d.id);
                _qlStateSel.dispatchEvent(new Event('change'));
            } else if (_qlType === 'city' && _qlCitySel) {
                _qlCitySel.disabled = false; _qlCitySel.appendChild(newOpt); _qlCitySel.value = String(d.id);
            }
        })
        .catch(function(){ err.textContent = 'Network error. Please try again.'; err.style.display = ''; });
});
document.getElementById('quickAddLocationInput').addEventListener('keydown', function(e){
    if (e.key === 'Enter') { e.preventDefault(); document.getElementById('quickAddLocationSaveBtn').click(); }
});

<?php if ($convInq): ?>
document.addEventListener('DOMContentLoaded', function() {
    const cid = <?= json_encode($convInq) ?>;
    resetCustomerForm();
    document.getElementById('customerModalTitle').innerText = 'Convert Inquiry to Customer';
    document.getElementById('converted_from_inq_id').value = cid.id;
    document.getElementById('customer_name').value = cid.client_name || cid.basic_customer_name || '';
    document.getElementById('contact_person').value = cid.basic_contact_person || '';
    document.getElementById('phone').value = cid.client_mobile_no || cid.basic_mobile || '';
    if (document.getElementById('alternate_phone')) document.getElementById('alternate_phone').value = cid.basic_alt_mobile || '';
    document.getElementById('email').value = cid.basic_email || '';
    document.getElementById('address').value = cid.basic_address || '';
    if (document.getElementById('pincode')) document.getElementById('pincode').value = cid.basic_pincode || '';
    document.getElementById('remarks').value = (cid.notes || cid.remarks || '') + (cid.inquiry_no ? '\nConverted from Inquiry ' + cid.inquiry_no : '') + (cid.source_name ? '\nSource: ' + cid.source_name : '');
    document.getElementById('remarks').rows = 4;
    document.getElementById('assigned_to').value = cid.assigned_to || '';

    // Load locations
    if (cid.basic_country_id) {
        document.getElementById('country_id').value = cid.basic_country_id;
        loadStates(String(cid.basic_country_id), cid.basic_state_id ? String(cid.basic_state_id) : '').then(function () {
            if (cid.basic_state_id) return loadCities(String(cid.basic_state_id), cid.basic_city_id ? String(cid.basic_city_id) : '');
        });
    }
    
    new bootstrap.Modal(document.getElementById('customerModal')).show();
});
<?php endif; ?>
</script>

<?php include '../includes/footer.php'; ?>
