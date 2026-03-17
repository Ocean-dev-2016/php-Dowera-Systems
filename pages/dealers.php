<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('dealers', 'view');

$pageTitle = 'Dealers';
$activeNav = 'dealers';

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

// Add new columns to dealers if missing (keeps old city/state columns for compatibility).
foreach ([
    'country'    => "ALTER TABLE dealers ADD COLUMN country VARCHAR(100) NULL",
    'country_id' => "ALTER TABLE dealers ADD COLUMN country_id INT(11) NULL",
    'state_id'   => "ALTER TABLE dealers ADD COLUMN state_id INT(11) NULL",
    'city_id'    => "ALTER TABLE dealers ADD COLUMN city_id INT(11) NULL",
] as $col => $ddl) {
    try { $pdo->query("SELECT $col FROM dealers LIMIT 1"); }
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
            requirePermission('dealers', 'add');
            $dealerCodeRaw = trim((string)($_POST['dealer_code'] ?? ''));
            $stmt = $pdo->prepare("
                INSERT INTO dealers
                    (dealer_code, dealer_name, contact_person, phone, alternate_phone, email, address,
                     country, country_id, state_id, city_id, city, state, pincode,
                     gst_no, territory, assigned_to, remarks, is_active, created_by)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $dealerCodeRaw === '' ? null : sanitize($dealerCodeRaw),
                sanitize($_POST['dealer_name'] ?? ''),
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
                sanitize($_POST['territory'] ?? ''),
                ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : null,
                sanitize($_POST['remarks'] ?? ''),
                isset($_POST['is_active']) ? 1 : 0,
                (int)($_SESSION['user_id'] ?? 0),
            ]);
            
            $newDealerId = $pdo->lastInsertId();
            // If converted from inquiry, update inquiry
            if (!empty($_POST['converted_from_inq_id'])) {
                $inqId = (int)$_POST['converted_from_inq_id'];
                $up = $pdo->prepare("UPDATE inquiries SET lead_type='Dealer', dealer_id=? WHERE id=?");
                $up->execute([$newDealerId, $inqId]);
            }

            setFlash('success', 'Dealer added successfully!');
        } elseif ($_POST['action'] === 'edit') {
            requirePermission('dealers', 'edit');
            $id = (int)($_POST['id'] ?? 0);
            $dealerCodeRaw = trim((string)($_POST['dealer_code'] ?? ''));
            $stmt = $pdo->prepare("
                UPDATE dealers SET
                    dealer_code=?,
                    dealer_name=?,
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
                    territory=?,
                    assigned_to=?,
                    remarks=?,
                    is_active=?
                WHERE id=?
            ");
            $stmt->execute([
                $dealerCodeRaw === '' ? null : sanitize($dealerCodeRaw),
                sanitize($_POST['dealer_name'] ?? ''),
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
                sanitize($_POST['territory'] ?? ''),
                ($_POST['assigned_to'] ?? '') !== '' ? (int)$_POST['assigned_to'] : null,
                sanitize($_POST['remarks'] ?? ''),
                isset($_POST['is_active']) ? 1 : 0,
                $id,
            ]);
            setFlash('success', 'Dealer updated successfully!');
        } elseif ($_POST['action'] === 'delete') {
            requirePermission('dealers', 'delete');
            $stmt = $pdo->prepare("DELETE FROM dealers WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'Dealer deleted successfully!');
        } elseif ($_POST['action'] === 'create_dealer_login') {
            requirePermission('users', 'add');
            $dealerId = (int)$_POST['dealer_id'];
            $name     = sanitize($_POST['user_name']);
            $username = sanitize($_POST['username']);
            $email    = sanitize($_POST['user_email']);
            $phone    = sanitize($_POST['user_phone']);
            $password = $_POST['password'];

            // Check if username/email exists
            $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? OR (email <> '' AND email = ?)");
            $chk->execute([$username, $email]);
            if ((int)$chk->fetchColumn() > 0) throw new Exception('Username or Email already exists.');

            // Get dealer role ID
            $dr = $pdo->prepare("SELECT id FROM roles WHERE role_slug = 'dealer' LIMIT 1");
            $dr->execute();
            $dRoleId = $dr->fetchColumn();
            if (!$dRoleId) throw new Exception('Dealer role not found.');

            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $ins = $pdo->prepare("INSERT INTO users (name, username, email, phone, password, role_id, dealer_id, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 1, NOW())");
            $ins->execute([$name, $username, $email, $phone, $hashed, $dRoleId, $dealerId]);
            
            setFlash('success', "Login created for $username!");
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('pages/dealers.php');
}

$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');
$userId    = (int)$_SESSION['user_id'];
$dealerId  = $_SESSION['dealer_id'] ?? null;

if ($isManager) {
    $dealers = $pdo->query("SELECT * FROM dealers ORDER BY id DESC")->fetchAll();
} elseif ($roleSlug === 'dealer' && $dealerId) {
    // Dealer sees themselves
    $stmt = $pdo->prepare("SELECT * FROM dealers WHERE id = ? ORDER BY id DESC");
    $stmt->execute([(int)$dealerId]);
    $dealers = $stmt->fetchAll();
} else {
    // Other users see what's assigned to them
    $stmt = $pdo->prepare("SELECT * FROM dealers WHERE assigned_to = ? ORDER BY id DESC");
    $stmt->execute([$userId]);
    $dealers = $stmt->fetchAll();
}
try {
    if (can('users', 'view')) {
        $users = $pdo->query("SELECT id, name FROM users WHERE is_active = 1 ORDER BY name")->fetchAll();
    }
} catch (Throwable $e) {
    $users = [];
}

// Fetch dealers already having a login
$dealerUsers = $pdo->query("SELECT dealer_id, username FROM users WHERE dealer_id IS NOT NULL AND is_active = 1")->fetchAll(PDO::FETCH_KEY_PAIR);

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Dealer Master</h4>
    <?php if (can('dealers','add')): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#dealerModal" onclick="resetDealerForm()">
            <i class="bi bi-plus-lg me-2"></i>Add Dealer
        </button>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive" style="min-height: 420px;">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Dealer</th>
                        <th>Phone</th>
                        <th>City</th>
                        <th>Login Account</th>
                        <th>Status</th>
                        <th>Created</th>
                        <?php if (can('dealers','edit') || can('dealers','delete')): ?>
                        <th class="text-end pe-4">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dealers as $d): ?>
                    <tr>
                        <td class="ps-4">
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($d['dealer_name']); ?></div>
                            <div class="small text-muted"><?= htmlspecialchars($d['dealer_code'] ?: '-'); ?><?php if (!empty($d['contact_person'])): ?> · <?= htmlspecialchars($d['contact_person']); ?><?php endif; ?></div>
                        </td>
                        <td><?= htmlspecialchars($d['phone'] ?: '-'); ?></td>
                        <td><?= htmlspecialchars($d['city'] ?: '-'); ?></td>
                        <td>
                            <?php if (isset($dealerUsers[$d['id']])): ?>
                                <span class="badge bg-info-subtle text-info border border-info-subtle">
                                    <i class="bi bi-person-check-fill me-1"></i><?= htmlspecialchars($dealerUsers[$d['id']]); ?>
                                </span>
                            <?php else: ?>
                                <?php if (can('users','add')): ?>
                                    <button class="btn btn-xs btn-outline-success" onclick='openCreateLogin(<?= json_encode(['id'=>$d['id'], 'name'=>$d['dealer_name'], 'email'=>$d['email'], 'phone'=>$d['phone']], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?>)'>
                                        <i class="bi bi-person-plus-fill me-1"></i>Generate Login
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int)$d['is_active'] === 1): ?>
                                <span class="badge bg-success">Active</span>
                            <?php else: ?>
                                <span class="badge bg-danger">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-muted small"><?= !empty($d['created_at']) ? date('d M Y', strtotime($d['created_at'])) : '-'; ?></td>
                        <?php if (can('dealers','edit') || can('dealers','delete')): ?>
                        <td class="text-end pe-4">
                            <?php if (can('dealers','edit')): ?>
                                <button class="btn btn-sm btn-outline-primary me-1" onclick='editDealer(<?= json_encode($d, JSON_UNESCAPED_SLASHES); ?>)'>
                                    <i class="bi bi-pencil"></i>
                                </button>
                            <?php endif; ?>
                            <?php if (can('dealers','delete')): ?>
                                <form method="POST" class="d-inline"
                                      data-confirm="Delete this dealer?"
                                      data-confirm-title="Delete Dealer"
                                      data-confirm-ok="Yes, Delete"
                                      data-confirm-cancel="Cancel">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$d['id']; ?>">
                                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($dealers)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-5 text-muted">
                            <i class="bi bi-shop display-6 d-block mb-3"></i>
                            No dealers found. Add your first dealer.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Modal -->
<div class="modal fade" id="dealerModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="dealerModalTitle">Add Dealer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="dealerAction" value="add">
                <input type="hidden" name="id" id="dealerId" value="">
                <input type="hidden" name="converted_from_inq_id" id="converted_from_inq_id" value="">

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Dealer Code</label>
                        <input type="text" name="dealer_code" id="dealer_code" class="form-control" placeholder="Optional">
                    </div>
                    <div class="col-md-8 mb-3">
                        <label class="form-label text-muted small fw-bold">Status</label>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" name="is_active" id="dealer_is_active" value="1" checked>
                            <label class="form-check-label" for="dealer_is_active">Active</label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Dealer Name <span class="text-danger">*</span></label>
                        <input type="text" name="dealer_name" id="dealer_name" class="form-control" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label text-muted small fw-bold">Contact Person</label>
                        <input type="text" name="contact_person" id="contact_person" class="form-control">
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
                        <label class="form-label text-muted small fw-bold">Email</label>
                        <input type="email" name="email" id="email" class="form-control">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">GST No</label>
                        <input type="text" name="gst_no" id="gst_no" class="form-control" placeholder="Optional">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Territory</label>
                        <input type="text" name="territory" id="territory" class="form-control" placeholder="Optional">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Assigned To</label>
                        <select name="assigned_to" id="assigned_to" class="form-select">
                            <option value="">-- None --</option>
                            <?php foreach ($users as $u): ?>
                                <option value="<?= (int)$u['id']; ?>"><?= htmlspecialchars($u['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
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
                <button type="submit" class="btn btn-primary">Save Dealer</button>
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

<!-- Create Dealer Login Modal -->
<div class="modal fade" id="createLoginModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-person-plus-fill me-2"></i>Generate Dealer Login</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="create_dealer_login">
                <input type="hidden" name="dealer_id" id="loginDealerId">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted">Full Name</label>
                    <input type="text" name="user_name" id="loginFullName" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted">Email</label>
                    <input type="email" name="user_email" id="loginEmail" class="form-control">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted">Phone</label>
                    <input type="text" name="user_phone" id="loginPhone" class="form-control">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted">Username <span class="text-danger">*</span></label>
                    <input type="text" name="username" id="loginUsername" class="form-control" required>
                    <div class="form-text small">This will be used for login.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted">Password <span class="text-danger">*</span></label>
                    <input type="password" name="password" class="form-control" required value="123456">
                    <div class="form-text small">Default: 123456</div>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success px-4">Generate Login</button>
            </div>
        </form>
    </div>
</div>

<script>
const CURRENT_USER_ID = '<?= $_SESSION['user_id'] ?? ''; ?>';

function resetDealerForm() {
    document.getElementById('dealerModalTitle').innerText = 'Add Dealer';
    document.getElementById('dealerAction').value = 'add';
    document.getElementById('dealerId').value = '';
    ['dealer_code','dealer_name','contact_person','phone','alternate_phone','email','address','pincode','gst_no','territory','remarks'].forEach(function(id){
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
    document.getElementById('dealer_is_active').checked = true;
    document.getElementById('converted_from_inq_id').value = '';
}

function editDealer(d) {
    document.getElementById('dealerModalTitle').innerText = 'Edit Dealer';
    document.getElementById('dealerAction').value = 'edit';
    document.getElementById('dealerId').value = d.id || '';
    document.getElementById('dealer_code').value = d.dealer_code || '';
    document.getElementById('dealer_name').value = d.dealer_name || '';
    document.getElementById('contact_person').value = d.contact_person || '';
    document.getElementById('phone').value = d.phone || '';
    document.getElementById('alternate_phone').value = d.alternate_phone || '';
    document.getElementById('email').value = d.email || '';
    document.getElementById('address').value = d.address || '';
    document.getElementById('pincode').value = d.pincode || '';
    document.getElementById('gst_no').value = d.gst_no || '';
    document.getElementById('territory').value = d.territory || '';
    document.getElementById('assigned_to').value = (d.assigned_to === null || typeof d.assigned_to === 'undefined') ? '' : String(d.assigned_to);
    document.getElementById('remarks').value = d.remarks || '';
    document.getElementById('dealer_is_active').checked = String(d.is_active) === '1';

    // Location dropdowns
    var country = document.getElementById('country_id');
    var state   = document.getElementById('state_id');
    var city    = document.getElementById('city_id');
    if (country) country.value = (d.country_id === null || typeof d.country_id === 'undefined') ? '' : String(d.country_id);
    if (state) { state.innerHTML = '<option value=\"\">-- Select State --</option>'; state.disabled = true; }
    if (city)  { city.innerHTML  = '<option value=\"\">-- Select City --</option>'; city.disabled = true; }
    if (d.country_id) {
        loadStates(String(d.country_id), d.state_id ? String(d.state_id) : '').then(function () {
            if (d.state_id) return loadCities(String(d.state_id), d.city_id ? String(d.city_id) : '');
        });
    }

    new bootstrap.Modal(document.getElementById('dealerModal')).show();
}

function openCreateLogin(d) {
    document.getElementById('loginDealerId').value = d.id;
    document.getElementById('loginFullName').value = d.name;
    document.getElementById('loginEmail').value = d.email || '';
    document.getElementById('loginPhone').value = d.phone || '';
    
    // Generate a default username (normalized name)
    let suggested = d.name.toLowerCase().replace(/[^a-z0-9]/g, '');
    document.getElementById('loginUsername').value = suggested;
    
    new bootstrap.Modal(document.getElementById('createLoginModal')).show();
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
    resetDealerForm();
    document.getElementById('dealerModalTitle').innerText = 'Convert Inquiry to Dealer';
    document.getElementById('converted_from_inq_id').value = cid.id;
    document.getElementById('dealer_name').value = cid.basic_customer_name || '';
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
    
    new bootstrap.Modal(document.getElementById('dealerModal')).show();
});
<?php endif; ?>
</script>

<?php include '../includes/footer.php'; ?>
