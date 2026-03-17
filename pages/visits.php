<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('visits', 'view');

$pageTitle = 'Visits Management';
$activeNav = 'visits';

$fromDate = $_GET['from_date'] ?? date('Y-m-01');
$toDate = $_GET['to_date'] ?? date('Y-m-d');
$typeFilter = $_GET['type'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$userIdFilter = isset($_GET['user_id']) ? (int)$_GET['user_id'] : null;

// Build Query
$sql = "
    SELECT v.*, u.name as staff_name, u.profile_photo,
           i.inquiry_no, 
           COALESCE(c.customer_name, i.basic_customer_name) as client_name,
           c.phone as customer_phone,
           i.basic_mobile as inquiry_phone
    FROM visits v
    JOIN users u ON v.created_by = u.id
    LEFT JOIN inquiries i ON v.inquiry_id = i.id
    LEFT JOIN customers c ON v.customer_id = c.id
    WHERE DATE(v.visit_start_date) BETWEEN ? AND ?
";
$params = [$fromDate, $toDate];

$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');
$userId    = (int)$_SESSION['user_id'];
$dealerId  = $_SESSION['dealer_id'] ?? null;

if ($roleSlug === 'dealer' && $dealerId) {
    $sql .= " AND (v.created_by = ? OR u.dealer_id = ?)";
    $params[] = $userId;
    $params[] = (int)$dealerId;
} elseif (!$isManager) {
    $sql .= " AND v.created_by = ?";
    $params[] = $userId;
} elseif ($userIdFilter) {
    $sql .= " AND v.created_by = ?";
    $params[] = $userIdFilter;
}

if ($typeFilter) {
    $sql .= " AND v.type = ?";
    $params[] = $typeFilter;
}

if ($statusFilter) {
    $sql .= " AND v.status = ?";
    $params[] = $statusFilter;
}

$sql .= " ORDER BY v.visit_start_date DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$visits = $stmt->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <div>
        <h4 class="mb-0 text-primary-dark fw-bold">Visits Registry</h4>
        <p class="text-muted small mb-0">List of all customer and inquiry visits</p>
    </div>
    
    <form method="GET" class="d-flex gap-2 flex-wrap align-items-end">
        <?php if (can('visits', 'view_all')): ?>
        <div>
            <label class="form-label small fw-bold opacity-50 mb-1">Staff</label>
            <select name="user_id" class="form-select form-select-sm" style="min-width: 140px;">
                <option value="">All Staff</option>
                <?php 
                $staffSql = "SELECT id, name FROM users WHERE is_active=1";
                $staffParams = [];
                if ($roleSlug === 'dealer' && $dealerId) {
                    $staffSql .= " AND (id = ? OR dealer_id = ?)";
                    $staffParams = [$userId, (int)$dealerId];
                }
                $staffSql .= " ORDER BY name";
                $staffStmt = $pdo->prepare($staffSql);
                $staffStmt->execute($staffParams);
                $staffList = $staffStmt->fetchAll();
                foreach($staffList as $s): ?>
                    <option value="<?= $s['id'] ?>" <?= ($userIdFilter == $s['id']) ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div>
            <label class="form-label small fw-bold opacity-50 mb-1">Type</label>
            <select name="type" class="form-select form-select-sm">
                <option value="">All Types</option>
                <option value="inquiry" <?= $typeFilter === 'inquiry' ? 'selected' : '' ?>>Inquiry</option>
                <option value="customer" <?= $typeFilter === 'customer' ? 'selected' : '' ?>>Customer</option>
            </select>
        </div>
        <div>
            <label class="form-label small fw-bold opacity-50 mb-1">From</label>
            <input type="date" name="from_date" class="form-control form-control-sm" value="<?= $fromDate ?>">
        </div>
        <div>
            <label class="form-label small fw-bold opacity-50 mb-1">To</label>
            <input type="date" name="to_date" class="form-control form-control-sm" value="<?= $toDate ?>">
        </div>
        <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
        <a href="visits.php" class="btn btn-outline-secondary btn-sm">Reset</a>
    </form>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary small text-uppercase">
                    <tr>
                        <th class="ps-4">Visit Info</th>
                        <th>Client / Lead</th>
                        <th>Staff</th>
                        <th>Start Details</th>
                        <th>End Details</th>
                        <th>Status</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody class="small">
                    <?php if (empty($visits)): ?>
                    <tr><td colspan="7" class="text-center py-5 text-muted">No visit records found.</td></tr>
                    <?php endif; ?>

                    <?php foreach ($visits as $v): 
                        $isCustomer = ($v['type'] === 'customer');
                        $clientPhone = $isCustomer ? $v['customer_phone'] : $v['inquiry_phone'];
                    ?>
                    <tr>
                        <td class="ps-4">
                            <div class="fw-bold">#<?= $v['id'] ?></div>
                            <span class="badge <?= $isCustomer ? 'bg-soft-info text-info' : 'bg-soft-primary text-primary' ?> border-0 mt-1" style="font-size: 0.65rem;">
                                <?= ucfirst($v['type']) ?>
                            </span>
                        </td>
                        <td>
                            <div class="fw-bold text-dark"><?= htmlspecialchars($v['client_name'] ?: 'Direct Visit') ?></div>
                            <div class="text-muted d-flex align-items-center gap-1" style="font-size: 0.7rem;">
                                <i class="bi bi-telephone"></i> <?= $clientPhone ?: '-' ?>
                                <?php if($v['inquiry_no']): ?>
                                    <span class="ms-2 badge bg-light text-secondary border">INQ: <?= $v['inquiry_no'] ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <div class="d-flex align-items-center">
                                <div class="rounded-circle bg-light d-flex align-items-center justify-content-center me-2" style="width: 28px; height: 28px; overflow: hidden; border: 1px solid #eee;">
                                    <?php if ($v['profile_photo']): ?>
                                        <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= $v['profile_photo'] ?>" class="w-100 h-100 object-fit-cover">
                                    <?php else: ?>
                                        <span class="text-primary fw-bold" style="font-size: 0.7rem;"><?= strtoupper(substr($v['staff_name'], 0, 1)) ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="fw-medium"><?= htmlspecialchars($v['staff_name']) ?></div>
                            </div>
                        </td>
                        <td>
                            <div class="fw-bold"><?= date('d M, h:i A', strtotime($v['visit_start_date'])) ?></div>
                            <div class="text-muted truncate-text" style="max-width: 150px; font-size: 0.7rem;" title="<?= htmlspecialchars($v['visit_start_address']) ?>">
                                <i class="bi bi-geo-alt"></i> <?= htmlspecialchars($v['visit_start_address']) ?>
                            </div>
                        </td>
                        <td>
                            <?php if ($v['visit_stop_date']): ?>
                                <div class="fw-bold"><?= date('d M, h:i A', strtotime($v['visit_stop_date'])) ?></div>
                                <div class="text-muted truncate-text" style="max-width: 150px; font-size: 0.7rem;" title="<?= htmlspecialchars($v['visit_stop_address']) ?>">
                                    <i class="bi bi-geo-alt"></i> <?= htmlspecialchars($v['visit_stop_address']) ?>
                                </div>
                            <?php else: ?>
                                <span class="text-warning fw-medium">Active...</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($v['status'] === 'Completed'): ?>
                                <span class="badge bg-soft-success text-success border-0">Completed</span>
                            <?php else: ?>
                                <span class="badge bg-soft-warning text-warning border-0">In Progress</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end pe-4">
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-outline-primary" onclick="viewVisitDetails(<?= htmlspecialchars(json_encode($v)) ?>)">
                                    <i class="bi bi-eye"></i>
                                </button>
                                <?php if(!empty($v['visit_start_latitude'])): ?>
                                <a href="tracking.php?user_id=<?= $v['created_by'] ?>&date=<?= date('Y-m-d', strtotime($v['visit_start_date'])) ?>" class="btn btn-outline-info" title="Track on Route">
                                    <i class="bi bi-geo-fill"></i>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Visit Details Modal -->
<div class="modal fade" id="visitDetailsModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold">Visit Details #<span id="det_id"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-4">
                    <div class="col-md-6">
                        <div class="p-3 bg-light rounded-3 h-100">
                            <h6 class="fw-bold text-success mb-3"><i class="bi bi-box-arrow-in-right me-2"></i>Start Information</h6>
                            <div class="mb-2"><strong>Date/Time:</strong> <span id="det_start_time"></span></div>
                            <div class="mb-2"><strong>Location:</strong> <div class="small text-muted" id="det_start_loc"></div></div>
                            <div class="mb-3"><strong>Remarks:</strong> <div class="small" id="det_start_remark"></div></div>
                            <div id="det_start_img_container" class="text-center">
                                <img id="det_start_img" src="" class="img-fluid rounded-3 shadow-sm d-none" style="max-height: 200px;">
                                <div id="det_start_no_img" class="bg-white py-4 rounded-3 text-muted small border">No Start Photo</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 bg-light rounded-3 h-100">
                            <h6 class="fw-bold text-danger mb-3"><i class="bi bi-box-arrow-left me-2"></i>End Information</h6>
                            <div id="det_end_section">
                                <div class="mb-2"><strong>Date/Time:</strong> <span id="det_stop_time"></span></div>
                                <div class="mb-2"><strong>Location:</strong> <div class="small text-muted" id="det_stop_loc"></div></div>
                                <div class="mb-3"><strong>Remarks:</strong> <div class="small" id="det_stop_remark"></div></div>
                                <div id="det_stop_img_container" class="text-center">
                                    <img id="det_stop_img" src="" class="img-fluid rounded-3 shadow-sm d-none" style="max-height: 200px;">
                                    <div id="det_stop_no_img" class="bg-white py-4 rounded-3 text-muted small border">No End Photo</div>
                                </div>
                            </div>
                            <div id="det_not_ended" class="d-none text-center py-5 text-warning fw-bold">
                                <i class="bi bi-clock-history display-4 d-block mb-3"></i>
                                Visit still in progress...
                            </div>
                        </div>
                    </div>
                </div>
                
                <hr class="my-4 opacity-10">
                
                <div class="p-3 bg-white border rounded-3">
                    <h6 class="fw-bold mb-3">Contact Person at Site</h6>
                    <div class="row">
                        <div class="col-6"><strong>Name:</strong> <span id="det_contact"></span></div>
                        <div class="col-6"><strong>General Remarks:</strong> <span id="det_remarks"></span></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<style>
.bg-soft-primary { background-color: rgba(13, 110, 253, 0.1); }
.bg-soft-info { background-color: rgba(13, 202, 240, 0.1); }
.bg-soft-success { background-color: rgba(25, 135, 84, 0.1); }
.bg-soft-warning { background-color: rgba(255, 193, 7, 0.1); }
.truncate-text { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: inline-block; }
</style>

<script>
function viewVisitDetails(v) {
    document.getElementById('det_id').innerText = v.id;
    document.getElementById('det_start_time').innerText = v.visit_start_date;
    document.getElementById('det_start_loc').innerText = v.visit_start_address || 'Not Recorded';
    document.getElementById('det_start_remark').innerText = v.visit_start_remark || '-';
    document.getElementById('det_contact').innerText = v.visit_contact_person || '-';
    document.getElementById('det_remarks').innerText = v.remarks || '-';

    // Start Image
    const startImg = document.getElementById('det_start_img');
    const startNoImg = document.getElementById('det_start_no_img');
    if (v.start_image) {
        startImg.src = '<?= BASE_URL ?>assets/uploads/visits/' + v.start_image;
        startImg.classList.remove('d-none');
        startNoImg.classList.add('d-none');
    } else {
        startImg.classList.add('d-none');
        startNoImg.classList.remove('d-none');
    }

    const endSection = document.getElementById('det_end_section');
    const notEndedMsg = document.getElementById('det_not_ended');

    if (v.status === 'Completed' || v.visit_stop_date) {
        endSection.classList.remove('d-none');
        notEndedMsg.classList.add('d-none');
        document.getElementById('det_stop_time').innerText = v.visit_stop_date;
        document.getElementById('det_stop_loc').innerText = v.visit_stop_address || 'Not Recorded';
        document.getElementById('det_stop_remark').innerText = v.visit_stop_remark || '-';

        const stopImg = document.getElementById('det_stop_img');
        const stopNoImg = document.getElementById('det_stop_no_img');
        if (v.stop_image) {
            stopImg.src = '<?= BASE_URL ?>assets/uploads/visits/' + v.stop_image;
            stopImg.classList.remove('d-none');
            stopNoImg.classList.add('d-none');
        } else {
            stopImg.classList.add('d-none');
            stopNoImg.classList.remove('d-none');
        }
    } else {
        endSection.classList.add('d-none');
        notEndedMsg.classList.remove('d-none');
    }

    new bootstrap.Modal(document.getElementById('visitDetailsModal')).show();
}
</script>

<?php include '../includes/footer.php'; ?>
