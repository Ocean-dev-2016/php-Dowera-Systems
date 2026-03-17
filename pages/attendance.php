<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('attendance', 'view');

$pageTitle = 'Attendance Management';
$activeNav = 'attendance';

$today = date('Y-m-d');
$fromDate = $_GET['from_date'] ?? date('Y-m-01'); // Start of current month
$toDate = $_GET['to_date'] ?? date('Y-m-d');

// Fetch Users for filtering (if super admin)
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');
$userId    = (int)$_SESSION['user_id'];
$dealerId  = $_SESSION['dealer_id'] ?? null;
$userIdFilter = isset($_GET['user_id']) ? (int)$_GET['user_id'] : null;

// Build Query
$sql = "
    SELECT a.*, u.name as user_name, u.profile_photo, u.punch_in_time as config_in_time, u.punch_out_time as config_out_time
    FROM attendance a
    JOIN users u ON a.user_id = u.id
    WHERE a.attendance_in_date BETWEEN ? AND ?
";
$params = [$fromDate, $toDate];

if ($roleSlug === 'dealer' && $dealerId) {
    $sql .= " AND (a.user_id = ? OR u.dealer_id = ?)";
    $params[] = $userId;
    $params[] = (int)$dealerId;
} elseif (!$isManager) {
    $sql .= " AND a.user_id = ?";
    $params[] = $userId;
} elseif ($userIdFilter) {
    $sql .= " AND a.user_id = ?";
    $params[] = $userIdFilter;
}

$sql .= " ORDER BY a.attendance_in_date DESC, a.check_in_time DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$attendance = $stmt->fetchAll();

// Summary stats
$totalPresent = count($attendance);

include '../includes/header.php';
?>

<!-- Leaflet.js for Maps -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
    <h4 class="mb-0 text-primary-dark fw-bold">Attendance Records</h4>
    
    <form method="GET" class="d-flex gap-2 flex-wrap align-items-end">
        <?php if ($isManager || ($roleSlug === 'dealer' && $dealerId)): ?>
        <div>
            <label class="form-label small fw-bold opacity-50 mb-1">Employee</label>
            <select name="user_id" class="form-select form-select-sm" style="min-width: 150px;">
                <option value="">All Employees</option>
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
                $usersList = $staffStmt->fetchAll();
                foreach($usersList as $u): ?>
                    <option value="<?= $u['id'] ?>" <?= ($userIdFilter == $u['id']) ? 'selected' : '' ?>><?= htmlspecialchars($u['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div>
            <label class="form-label small fw-bold opacity-50 mb-1">From Date</label>
            <input type="date" name="from_date" class="form-control form-control-sm" value="<?= $fromDate ?>">
        </div>
        <div>
            <label class="form-label small fw-bold opacity-50 mb-1">To Date</label>
            <input type="date" name="to_date" class="form-control form-control-sm" value="<?= $toDate ?>">
        </div>
        <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
        <a href="attendance.php" class="btn btn-outline-secondary btn-sm">Reset</a>
    </form>
</div>

<div class="row mb-4">
    <div class="col-md-3">
        <div class="card border-0 shadow-sm bg-primary text-white">
            <div class="card-body p-3 text-center">
                <div class="small opacity-75 fw-bold">Attendance Count</div>
                <div class="display-6 fw-bold"><?= $totalPresent ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm overflow-hidden">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="attendanceTable">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Employee</th>
                        <th>Date</th>
                        <th>Punch In</th>
                        <th>Punch Out</th>
                        <th>Working Hours</th>
                        <th>Status</th>
                        <th class="text-end pe-4">Maps</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($attendance)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">No attendance records found for this period.</td>
                    </tr>
                    <?php endif; ?>

                    <?php foreach ($attendance as $row): 
                        // Initial Calculation of Status
                        $configInTime = $row['config_in_time'] ?: '09:00:00';
                        $checkInTime = $row['check_in_time'];
                        $isLate = ($checkInTime > $configInTime);
                        
                        // Working Hours
                        $workingHours = '-';
                        if ($row['check_in_time'] && $row['check_out_time']) {
                            $inDate = $row['attendance_in_date'];
                            $outDate = $row['attendance_out_date'] ?: $inDate;
                            $inTime = new DateTime($inDate . ' ' . $row['check_in_time']);
                            $outTime = new DateTime($outDate . ' ' . $row['check_out_time']);
                            $interval = $inTime->diff($outTime);
                            $workingHours = $interval->format('%h h %i m');
                        }
                    ?>
                    <tr>
                        <td class="ps-4">
                            <div class="d-flex align-items-center">
                                <div class="rounded-circle bg-light d-flex align-items-center justify-content-center me-3" style="width: 34px; height: 34px; overflow: hidden; border: 1px solid #eee;">
                                    <?php if ($row['profile_photo']): ?>
                                        <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($row['profile_photo']) ?>" class="w-100 h-100 object-fit-cover">
                                    <?php else: ?>
                                        <span class="text-primary fw-bold" style="font-size: 0.8rem;"><?= strtoupper(substr($row['user_name'], 0, 1)) ?></span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <div class="fw-bold fs-7"><?= htmlspecialchars($row['user_name']) ?></div>
                                    <div class="text-muted small" style="font-size: 0.7rem;">Config: <?= $configInTime ?> - <?= $row['config_out_time'] ?: '18:00:00' ?></div>
                                </div>
                            </div>
                        </td>
                        <td class="small fw-medium"><?= date('d M Y', strtotime($row['attendance_in_date'])) ?></td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <span class="fw-bold <?= $isLate ? 'text-danger' : 'text-success' ?>">
                                    <?= date('h:i A', strtotime($row['check_in_time'])) ?>
                                </span>
                                <?php if ($row['check_in_photo']): ?>
                                    <button class="btn btn-link p-0 text-primary-dark" onclick="viewPhoto('<?= BASE_URL ?>assets/uploads/attendance/<?= $row['check_in_photo'] ?>', 'Punch In Photo')">
                                        <i class="bi bi-person-bounding-box" title="View In Photo"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                            <?php if ($row['check_in_address']): ?>
                                <div class="text-muted truncate-text" style="font-size: 0.65rem; max-width: 140px;" title="<?= htmlspecialchars($row['check_in_address']) ?>">
                                    <i class="bi bi-geo-alt"></i> <?= htmlspecialchars($row['check_in_address']) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['check_out_time']): ?>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="fw-bold"><?= date('h:i A', strtotime($row['check_out_time'])) ?></span>
                                    <?php if ($row['check_out_photo']): ?>
                                        <button class="btn btn-link p-0 text-primary-dark" onclick="viewPhoto('<?= BASE_URL ?>assets/uploads/attendance/<?= $row['check_out_photo'] ?>', 'Punch Out Photo')">
                                            <i class="bi bi-person-bounding-box" title="View Out Photo"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <?php if ($row['check_out_address']): ?>
                                    <div class="text-muted truncate-text" style="font-size: 0.65rem; max-width: 140px;" title="<?= htmlspecialchars($row['check_out_address']) ?>">
                                        <i class="bi bi-geo-alt"></i> <?= htmlspecialchars($row['check_out_address']) ?>
                                    </div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="badge bg-light text-muted">Awaiting Out</span>
                            <?php endif; ?>
                        </td>
                        <td class="fw-bold text-primary"><?= $workingHours ?></td>
                        <td>
                            <div class="d-flex flex-column gap-1">
                                <?php if ($isLate): ?>
                                    <span class="badge bg-soft-danger text-danger border-0">Late</span>
                                <?php else: ?>
                                    <span class="badge bg-soft-success text-success border-0">On-Time</span>
                                <?php endif; ?>
                                <span class="badge bg-soft-primary text-primary border-0" style="font-size: 0.65rem;"><?= $row['status'] ?></span>
                            </div>
                        </td>
                        <td class="text-end pe-4">
                            <?php 
                            $hasInLoc = (!empty($row['check_in_lat']) && !empty($row['check_in_lng']));
                            $hasOutLoc = (!empty($row['check_out_lat']) && !empty($row['check_out_lng']));
                            
                            if ($hasInLoc): 
                                $inTimeStr = date('h:i A', strtotime($row['check_in_time']));
                                $outTimeStr = $row['check_out_time'] ? date('h:i A', strtotime($row['check_out_time'])) : '';
                                $dateStr = date('d M Y', strtotime($row['attendance_in_date']));
                                $isAuto = ($row['check_out_address'] === 'Auto punch out' ? 1 : 0);
                            ?>
                                <button type="button" class="btn btn-sm btn-outline-primary" 
                                        onclick="showOnMap(<?= $row['check_in_lat'] ?>, <?= $row['check_in_lng'] ?>, <?= $hasOutLoc ? $row['check_out_lat'] : 'null' ?>, <?= $hasOutLoc ? $row['check_out_lng'] : 'null' ?>, '<?= htmlspecialchars($row['user_name']) ?>', '<?= $dateStr ?>', '<?= $inTimeStr ?>', '<?= $outTimeStr ?>', <?= $isAuto ?>)">
                                    <i class="bi bi-geo-fill me-1"></i> Maps
                                </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Photo Modal -->
<div class="modal fade" id="photoModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 bg-transparent shadow-none">
            <div class="modal-header border-0 pb-0">
                <h6 class="modal-title fw-bold text-white" id="photoModalTitle">Attendance Photo</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center p-0 pt-2">
                <img id="attendancePhotoImg" src="" class="img-fluid rounded-4 shadow" style="max-height: 80vh; border: 4px solid #fff;">
            </div>
        </div>
    </div>
</div>

<!-- Map Modal -->
<div class="modal fade" id="mapModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-map-fill text-primary me-2"></i> Attendance Locations</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div id="attendanceMap" style="height: 450px; width: 100%;"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="d-flex gap-3">
                    <span class="small"><i class="bi bi-geo-alt-fill text-success"></i> Punch In</span>
                    <span class="small"><i class="bi bi-geo-alt-fill text-danger"></i> Punch Out</span>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<style>
.bg-soft-danger { background-color: rgba(220, 53, 69, 0.12); }
.bg-soft-success { background-color: rgba(25, 135, 84, 0.12); }
.bg-soft-primary { background-color: rgba(204, 0, 0, 0.1); }
.truncate-text {
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    display: inline-block;
}
.fs-7 { font-size: 0.85rem; }
#attendanceTable thead th { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.5px; }

/* Map custom styles */
.leaflet-popup-content-wrapper { border-radius: 8px; }
.punch-popup { font-size: 0.8rem; line-height: 1.4; }
.punch-popup b { color: #CC0000; }
</style>

<script>
let map = null;
let markers = [];

function viewPhoto(src, title) {
    document.getElementById('attendancePhotoImg').src = src;
    document.getElementById('photoModalTitle').innerText = title;
    new bootstrap.Modal(document.getElementById('photoModal')).show();
}

function showOnMap(inLat, inLng, outLat, outLng, userName, date, inTime, outTime, isAuto) {
    const mapModal = new bootstrap.Modal(document.getElementById('mapModal'));
    mapModal.show();

    // Small delay to ensure modal is rendered before initialising map
    setTimeout(() => {
        if (map) {
            map.remove();
        }
        
        map = L.map('attendanceMap').setView([inLat, inLng], 14);
        
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '© OpenStreetMap'
        }).addTo(map);

        // Common icon options for clickability
        const createIcon = (color) => L.divIcon({
            className: 'custom-div-icon',
            html: `<div style='background-color:${color}; width:20px; height:20px; border:3px solid #fff; border-radius:50%; box-shadow: 0 0 10px rgba(0,0,0,0.5); font-size:0;'></div>`,
            iconSize: [20, 20],
            iconAnchor: [10, 10],
            popupAnchor: [0, -10]
        });

        // Punch In Marker (Green)
        L.marker([inLat, inLng], {
            icon: createIcon('#198754')
        }).addTo(map)
          .bindPopup(`
            <div class="punch-popup">
                <b class="text-primary">${userName}</b><br>
                <span class="badge bg-success mb-1">Punch In</span><br>
                <div class="small mt-1">
                    <b>Date:</b> ${date}<br>
                    <b>Time:</b> ${inTime}<br>
                    <hr class="my-1 opacity-25">
                    <code class="text-muted" style="font-size:0.7rem;">Lat: ${inLat}<br>Lng: ${inLng}</code>
                </div>
            </div>
          `)
          .openPopup();

        const group = [L.latLng(inLat, inLng)];

        // Punch Out Marker (Red)
        if (outLat && outLng) {
            const outTag = isAuto ? '<span class="badge bg-warning text-dark mb-1">Auto Punch Out</span>' : '<span class="badge bg-danger mb-1">Punch Out</span>';
            L.marker([outLat, outLng], {
                icon: createIcon('#CC0000')
            }).addTo(map)
              .bindPopup(`
                <div class="punch-popup">
                    <b class="text-primary">${userName}</b><br>
                    ${outTag}<br>
                    <div class="small mt-1">
                        <b>Date:</b> ${date}<br>
                        <b>Time:</b> ${outTime}<br>
                        <hr class="my-1 opacity-25">
                        <code class="text-muted" style="font-size:0.7rem;">Lat: ${outLat}<br>Lng: ${outLng}</code>
                    </div>
                </div>
              `);
            
            group.push(L.latLng(outLat, outLng));
        }

        // Fit map to markers
        if (group.length > 1) {
            map.fitBounds(L.latLngBounds(group).pad(0.35));
        }
    }, 450);
}

document.addEventListener('DOMContentLoaded', function() {
    // Tooltips
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[title]'))
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
      return new bootstrap.Tooltip(tooltipTriggerEl)
    })
});
</script>

<?php include '../includes/footer.php'; ?>
