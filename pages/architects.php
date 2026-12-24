<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('architects', 'view');

$pageTitle = 'Architects';
$activeNav = 'architects';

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
    'country'    => "ALTER TABLE architects ADD COLUMN country VARCHAR(100) NULL",
    'country_id' => "ALTER TABLE architects ADD COLUMN country_id INT(11) NULL",
    'state_id'   => "ALTER TABLE architects ADD COLUMN state_id INT(11) NULL",
    'city_id'    => "ALTER TABLE architects ADD COLUMN city_id INT(11) NULL",
    'institute'  => "ALTER TABLE architects ADD COLUMN institute VARCHAR(255) NULL",
] as $col => $ddl) {
    try { $pdo->query("SELECT $col FROM architects LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec($ddl); } catch (Throwable $e2) {} }
}

$countries = $pdo->query("SELECT id, country_name FROM countries WHERE is_active=1 ORDER BY country_name")->fetchAll(PDO::FETCH_ASSOC);

// Conversion data
$convInq = null;
if (isset($_GET['convert_inq'])) {
    $cId = (int)$_GET['convert_inq'];
    $stmt = $pdo->prepare("SELECT i.*, s.source_name FROM inquiries i LEFT JOIN inquiry_sources s ON i.source_id = s.id WHERE i.id = ?");
    $stmt->execute([$cId]);
    $convInq = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Define user context for auto-assignment
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin');
$userId = (int)$_SESSION['user_id'];
$currentUser = getCurrentUser($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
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
            requirePermission('architects', 'add');
            $architectCodeRaw = trim((string)($_POST['architect_code'] ?? ''));
            $stmt = $pdo->prepare("
                INSERT INTO architects
                    (architect_code, architect_name, institute, firm_name, contact_person, phone, alternate_phone, email, address,
                     country, country_id, state_id, city_id, city, state, pincode,
                     assigned_to, remarks, is_active, created_by)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $instituteValues = isset($_POST['institute']) ? implode(',', $_POST['institute']) : '';
            $stmt->execute([
                $architectCodeRaw === '' ? null : sanitize($architectCodeRaw),
                sanitize($_POST['architect_name'] ?? ''),
                sanitize($instituteValues),
                sanitize($_POST['firm_name'] ?? ''),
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
                ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : (($roleSlug === 'dealer' || !$isManager) ? $userId : null),
                sanitize($_POST['remarks'] ?? ''),
                isset($_POST['is_active']) ? 1 : 0,
                (int)($_SESSION['user_id'] ?? 0),
            ]);
            
            $newArchId = $pdo->lastInsertId();
            // If converted from inquiry, update inquiry
            if (!empty($_POST['converted_from_inq_id'])) {
                $inqId = (int)$_POST['converted_from_inq_id'];
                $up = $pdo->prepare("UPDATE inquiries SET lead_type='Architect', architect_id=? WHERE id=?");
                $up->execute([$newArchId, $inqId]);
            }

            setFlash('success', 'Architect added successfully!');
        } elseif ($_POST['action'] === 'edit') {
            requirePermission('architects', 'edit');
            $id = (int)($_POST['id'] ?? 0);
            $architectCodeRaw = trim((string)($_POST['architect_code'] ?? ''));
            $stmt = $pdo->prepare("
                UPDATE architects SET
                    architect_code=?,
                    architect_name=?,
                    institute=?,
                    firm_name=?,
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
                    assigned_to=?,
                    remarks=?,
                    is_active=?
                WHERE id=?
            ");
            $instituteValues = isset($_POST['institute']) ? implode(',', $_POST['institute']) : '';
            $stmt->execute([
                $architectCodeRaw === '' ? null : sanitize($architectCodeRaw),
                sanitize($_POST['architect_name'] ?? ''),
                sanitize($instituteValues),
                sanitize($_POST['firm_name'] ?? ''),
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
                ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : null,
                sanitize($_POST['remarks'] ?? ''),
                isset($_POST['is_active']) ? 1 : 0,
                $id,
            ]);
            setFlash('success', 'Architect updated successfully!');
        } elseif ($_POST['action'] === 'delete') {
            requirePermission('architects', 'delete');
            $stmt = $pdo->prepare("DELETE FROM architects WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'Architect deleted successfully!');
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('pages/architects.php');
}

if ($isManager) {
    $architects = $pdo->query("
        SELECT a.*, u.name AS created_by_name
        FROM architects a
        LEFT JOIN users u ON u.id = a.created_by
        ORDER BY a.id DESC
    ")->fetchAll();
} else {
    // Both dealers and employees see what is assigned to them or created by them
    $stmt = $pdo->prepare("
        SELECT a.*, u.name AS created_by_name
        FROM architects a
        LEFT JOIN users u ON u.id = a.created_by
        WHERE a.assigned_to = ? OR a.created_by = ?
        ORDER BY a.id DESC
    ");
    $stmt->execute([$userId, $userId]);
    $architects = $stmt->fetchAll();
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
    <h4 class="mb-0 text-primary-dark fw-bold">Architect Master</h4>
    <?php if (can('architects','add')): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#architectModal" onclick="resetArchitectForm()">
            <i class="bi bi-plus-lg me-2"></i>Add Architect
        </button>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive" style="min-height: 420px;">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Architect</th>
                        <th>Phone</th>
                        <th>City</th>
                        <th>Status</th>
                        <th>Created By</th>
                        <?php if (can('architects','edit') || can('architects','delete')): ?>
                        <th class="text-end pe-4">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($architects as $a): ?>
                    <tr>
                        <td class="ps-4">
                            <div class="fw-semibold text-dark">
                                <?= htmlspecialchars($a['architect_name']); ?>
                                <?php if (!empty($a['institute'])): ?>
                                    <span class="ms-1 badge bg-info-subtle border border-info-subtle" style="font-size: 0.7rem; font-weight: 600; color: #0891b2;">
                                        <?= htmlspecialchars($a['institute']); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div class="small text-muted">
                                <?= htmlspecialchars($a['architect_code'] ?: '-'); ?>
                                <?php if (!empty($a['firm_name'])): ?> · <?= htmlspecialchars($a['firm_name']); ?><?php endif; ?>
                            </div>
                        </td>
                        <td><?= htmlspecialchars($a['phone'] ?: '-'); ?></td>
                        <td><?= htmlspecialchars($a['city'] ?: '-'); ?></td>
                        <td>
                            <?php if ((int)$a['is_active'] === 1): ?>
                                <span class="badge bg-success">Active</span>
                            <?php else: ?>
                                <span class="badge bg-danger">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($a['created_by_name'] ?: '-'); ?></div>
                            <div class="text-muted"><?= !empty($a['created_at']) ? date('d M Y', strtotime($a['created_at'])) : '-'; ?></div>
                        </td>
                        <?php if (can('architects','edit') || can('architects','delete')): ?>
                        <td class="text-end pe-4">
                            <?php if (can('architects','edit')): ?>
                                <button class="btn btn-sm btn-outline-primary me-1" onclick='editArchitect(<?= json_encode($a, JSON_UNESCAPED_SLASHES); ?>)'>
                                    <i class="bi bi-pencil"></i>
                                </button>
                            <?php endif; ?>
                            <?php if (can('architects','delete')): ?>
                                <form method="POST" class="d-inline"
                                      data-confirm="Delete this architect?"
                                      data-confirm-title="Delete Architect"
                                      data-confirm-ok="Yes, Delete"
                                      data-confirm-cancel="Cancel">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$a['id']; ?>">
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
<div class="modal fade" id="architectModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="architectModalTitle">Add Architect</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="architectAction" value="add">
                <input type="hidden" name="id" id="architectId" value="">
                <input type="hidden" name="converted_from_inq_id" id="converted_from_inq_id" value="">

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Architect Code</label>
                        <input type="text" name="architect_code" id="architect_code" class="form-control" placeholder="Optional">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Status</label>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" name="is_active" id="architect_is_active" value="1" checked>
                            <label class="form-check-label" for="architect_is_active">Active</label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Architect Name <span class="text-danger">*</span></label>
                        <input type="text" name="architect_name" id="architect_name" class="form-control" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Institute</label>
                        <div class="d-flex gap-3 mt-2">
                             <div class="form-check">
                                 <input class="form-check-input inst-check" type="checkbox" name="institute[]" id="inst_iiid" value="IIID">
                                 <label class="form-check-label" for="inst_iiid">IIID</label>
                             </div>
                             <div class="form-check">
                                 <input class="form-check-input inst-check" type="checkbox" name="institute[]" id="inst_iia" value="IIA">
                                 <label class="form-check-label" for="inst_iia">IIA</label>
                             </div>
                             <div class="form-check">
                                 <input class="form-check-input inst-check" type="checkbox" name="institute[]" id="inst_other" value="Other">
                                 <label class="form-check-label" for="inst_other">Other</label>
                             </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Phone <span class="text-danger">*</span></label>
                        <input type="text" name="phone" id="phone" class="form-control" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Alternate Phone</label>
                        <input type="text" name="alternate_phone" id="alternate_phone" class="form-control">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Firm Name</label>
                        <input type="text" name="firm_name" id="firm_name" class="form-control">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Contact Person</label>
                        <input type="text" name="contact_person" id="contact_person" class="form-control">
                    </div>
                </div>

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
                        <label class="form-label text-muted small fw-bold d-flex align-items-center justify-content-between">Country <a href="#" class="text-primary small fw-normal ms-1" onclick="openQuickAddLocation('country',null,null,'country_id','state_id','city_id');return false;"><i class="bi bi-plus-circle"></i> Add</a></label>
                        <select name="country_id" id="country_id" class="form-select">
                            <option value="">-- Select Country --</option>
                            <?php foreach ($countries as $ct): ?>
                                <option value="<?= (int)$ct['id']; ?>"><?= htmlspecialchars($ct['country_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold d-flex align-items-center justify-content-between">State <a href="#" class="text-primary small fw-normal ms-1" onclick="openQuickAddLocation('state',null,document.getElementById('country_id').value,'','state_id','city_id');return false;"><i class="bi bi-plus-circle"></i> Add</a></label>
                        <select name="state_id" id="state_id" class="form-select" disabled>
                            <option value="">-- Select State --</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold d-flex align-items-center justify-content-between">City <a href="#" class="text-primary small fw-normal ms-1" onclick="openQuickAddLocation('city',document.getElementById('state_id').value,document.getElementById('country_id').value,'','','city_id');return false;"><i class="bi bi-plus-circle"></i> Add</a></label>
                        <select name="city_id" id="city_id" class="form-select" disabled>
                            <option value="">-- Select City --</option>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Pincode</label>
                        <input type="text" name="pincode" id="pincode" class="form-control">
                    </div>
                    <div class="col-md-8 mb-3">
                        <label class="form-label text-muted small fw-bold">Address</label>
                        <input type="text" name="address" id="address" class="form-control">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Remarks</label>
                    <textarea name="remarks" id="remarks" class="form-control" rows="2"></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Architect</button>
            </div>
        </form>
    </div>
</div>

<!-- Quick-Add Location Mini-Modal -->
<div class="modal fade" id="quickAddLocationModal" tabindex="-1" style="z-index:1060;">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold" id="quickAddLocationTitle">Add</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="text" id="quickAddLocationInput" class="form-control" placeholder="Enter name">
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

function resetArchitectForm() {
    document.getElementById('architectModalTitle').innerText = 'Add Architect';
    document.getElementById('architectAction').value = 'add';
    document.getElementById('architectId').value = '';
    ['architect_code','architect_name','firm_name','contact_person','phone','alternate_phone','email','address','pincode','remarks'].forEach(function(id){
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
    document.getElementById('architect_is_active').checked = true;
    document.querySelectorAll('.inst-check').forEach(function(ck){ ck.checked = false; });
    if (document.getElementById('converted_from_inq_id')) {
        document.getElementById('converted_from_inq_id').value = '';
    }
}

function editArchitect(a) {
    document.getElementById('architectModalTitle').innerText = 'Edit Architect';
    document.getElementById('architectAction').value = 'edit';
    document.getElementById('architectId').value = a.id || '';
    document.getElementById('architect_code').value = a.architect_code || '';
    document.getElementById('architect_name').value = a.architect_name || '';
    document.getElementById('firm_name').value = a.firm_name || '';

    document.getElementById('contact_person').value = a.contact_person || '';
    document.getElementById('phone').value = a.phone || '';
    document.getElementById('alternate_phone').value = a.alternate_phone || '';
    document.getElementById('email').value = a.email || '';
    document.getElementById('address').value = a.address || '';
    document.getElementById('pincode').value = a.pincode || '';
    document.getElementById('assigned_to').value = (a.assigned_to === null || typeof a.assigned_to === 'undefined') ? '' : String(a.assigned_to);
    document.getElementById('remarks').value = a.remarks || '';
    document.getElementById('architect_is_active').checked = String(a.is_active) === '1';

    // Handle Institute checkboxes
    document.querySelectorAll('.inst-check').forEach(function(ck){ ck.checked = false; });
    if (a.institute) {
        var values = a.institute.split(',');
        values.forEach(function(val){
            var ck = document.querySelector('.inst-check[value=\"' + val.trim() + '\"]');
            if (ck) ck.checked = true;
        });
    }

    var country = document.getElementById('country_id');
    var state   = document.getElementById('state_id');
    var city    = document.getElementById('city_id');
    if (country) country.value = (a.country_id === null || typeof a.country_id === 'undefined') ? '' : String(a.country_id);
    if (state) { state.innerHTML = '<option value=\"\">-- Select State --</option>'; state.disabled = true; }
    if (city)  { city.innerHTML  = '<option value=\"\">-- Select City --</option>'; city.disabled = true; }
    if (a.country_id) {
        loadStates(String(a.country_id), a.state_id ? String(a.state_id) : '').then(function () {
            if (a.state_id) return loadCities(String(a.state_id), a.city_id ? String(a.city_id) : '');
        });
    }

    new bootstrap.Modal(document.getElementById('architectModal')).show();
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
    _qlType = type; _qlStateId = stateId || null; _qlCountryId = countryId || null;
    _qlCountrySel = countrySelId ? document.getElementById(countrySelId) : null;
    _qlStateSel   = stateSelId   ? document.getElementById(stateSelId)   : null;
    _qlCitySel    = citySelId    ? document.getElementById(citySelId)     : null;
    var titles = { country:'Add New Country', state:'Add New State', city:'Add New City' };
    document.getElementById('quickAddLocationTitle').innerText = titles[type] || 'Add';
    var inp = document.getElementById('quickAddLocationInput');
    inp.value = ''; inp.placeholder = type === 'country' ? 'Country name' : type === 'state' ? 'State name' : 'City name';
    document.getElementById('quickAddLocationError').style.display = 'none';
    new bootstrap.Modal(document.getElementById('quickAddLocationModal')).show();
    setTimeout(function(){ inp.focus(); }, 400);
}
document.getElementById('quickAddLocationSaveBtn').addEventListener('click', function() {
    var inp = document.getElementById('quickAddLocationInput'), err = document.getElementById('quickAddLocationError');
    var name = inp.value.trim();
    if (!name) { err.textContent = 'Name cannot be empty.'; err.style.display = ''; return; }
    var body = new FormData();
    body.append('action', 'add_' + _qlType);
    if (_qlType === 'country') body.append('country_name', name);
    if (_qlType === 'state')   { body.append('state_name', name); body.append('country_id', _qlCountryId || ''); }
    if (_qlType === 'city')    { body.append('city_name',  name); body.append('state_id',   _qlStateId   || ''); }
    fetch(_qlApiPath, { method:'POST', body: body }).then(function(r){ return r.json(); }).then(function(d) {
        if (!d.ok) { err.textContent = d.msg || 'Error.'; err.style.display = ''; return; }
        bootstrap.Modal.getInstance(document.getElementById('quickAddLocationModal')).hide();
        var o = document.createElement('option'); o.value = String(d.id); o.textContent = d.name;
        if (_qlType === 'country' && _qlCountrySel) { _qlCountrySel.appendChild(o); _qlCountrySel.value = String(d.id); _qlCountrySel.dispatchEvent(new Event('change')); }
        else if (_qlType === 'state' && _qlStateSel) { _qlStateSel.disabled = false; _qlStateSel.appendChild(o); _qlStateSel.value = String(d.id); _qlStateSel.dispatchEvent(new Event('change')); }
        else if (_qlType === 'city' && _qlCitySel) { _qlCitySel.disabled = false; _qlCitySel.appendChild(o); _qlCitySel.value = String(d.id); }
    }).catch(function(){ err.textContent = 'Network error.'; err.style.display = ''; });
});
document.getElementById('quickAddLocationInput').addEventListener('keydown', function(e){ if (e.key==='Enter'){e.preventDefault();document.getElementById('quickAddLocationSaveBtn').click();} });

<?php if ($convInq): ?>
document.addEventListener('DOMContentLoaded', function() {
    const cid = <?= json_encode($convInq) ?>;
    resetArchitectForm();
    document.getElementById('architectModalTitle').innerText = 'Convert Inquiry to Architect';
    document.getElementById('converted_from_inq_id').value = cid.id;
    document.getElementById('architect_name').value = cid.basic_customer_name || '';
    document.getElementById('contact_person').value = cid.basic_contact_person || '';
    document.getElementById('phone').value = cid.basic_mobile || '';
    if (document.getElementById('alternate_phone')) document.getElementById('alternate_phone').value = cid.basic_alt_mobile || '';
    document.getElementById('email').value = cid.basic_email || '';
    document.getElementById('address').value = cid.basic_address || '';
    if (document.getElementById('pincode')) document.getElementById('pincode').value = cid.basic_pincode || '';
    document.getElementById('remarks').value = (cid.notes || cid.remarks || '') + (cid.inquiry_no ? '\nConverted from Inquiry ' + cid.inquiry_no : '') + (cid.source_name ? '\nSource: ' + cid.source_name : '');
    document.getElementById('assigned_to').value = cid.assigned_to || '';

    // Load locations
    if (cid.basic_country_id) {
        document.getElementById('country_id').value = cid.basic_country_id;
        loadStates(String(cid.basic_country_id), cid.basic_state_id ? String(cid.basic_state_id) : '').then(function () {
            if (cid.basic_state_id) return loadCities(String(cid.basic_state_id), cid.basic_city_id ? String(cid.basic_city_id) : '');
        });
    }
    
    new bootstrap.Modal(document.getElementById('architectModal')).show();
});
<?php endif; ?>
</script>

<?php include '../includes/footer.php'; ?>
