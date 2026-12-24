<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
if (!empty($_SESSION['user_id'])) {
    loadUserPermissions($pdo, (int) $_SESSION['user_id']);
}
requirePermission('visits', 'view');

$pageTitle = 'Visit Tracking';
$activeNav = 'tracking';

$today = date('Y-m-d');
$dateFilter = $_GET['date'] ?? $today;
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin' || can('visits', 'view_all'));
$userId    = (int)$_SESSION['user_id'];
$dealerId  = $_SESSION['dealer_id'] ?? null;

$userIdFilter = isset($_GET['user_id']) ? (int)$_GET['user_id'] : $userId;

// If not manager or dealer, can only see own tracking
if (!$isManager && !($roleSlug === 'dealer' && $dealerId)) {
    $userIdFilter = $userId;
} else if ($roleSlug === 'dealer' && $dealerId) {
    // If dealer, ensure their choice is one of their own or their staff
    $stmtCh = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ? AND (id = ? OR dealer_id = ?)");
    $stmtCh->execute([$userIdFilter, $userId, (int)$dealerId]);
    if ((int)$stmtCh->fetchColumn() === 0) {
        $userIdFilter = $userId;
    }
}

// Fetch user info for the map marker
$stmtUser = $pdo->prepare("SELECT name, profile_photo FROM users WHERE id = ?");
$stmtUser->execute([$userIdFilter]);
$trackingUser = $stmtUser->fetch();

$staffName = $trackingUser['name'] ?? 'Staff';
$staffPhoto = (!empty($trackingUser['profile_photo'])) ? BASE_URL . 'assets/uploads/profiles/' . $trackingUser['profile_photo'] : null;
$staffInitial = strtoupper(substr($staffName, 0, 1));

// 1. Fetch Attendance Start/End
$stmtAtt = $pdo->prepare("
    SELECT check_in_time, check_out_time, check_in_lat, check_in_lng, check_out_lat, check_out_lng, 
           attendance_in_date, attendance_out_date, check_in_photo, check_out_photo, check_in_address, check_out_address
    FROM attendance 
    WHERE user_id = ? AND attendance_in_date = ?
");
$stmtAtt->execute([$userIdFilter, $dateFilter]);
$att = $stmtAtt->fetch();

// 2. Fetch Visits for the day
$stmtVisits = $pdo->prepare("
    SELECT v.*, 
           i.inquiry_no, 
           COALESCE(c.customer_name, i.basic_customer_name) as client_name
    FROM visits v
    LEFT JOIN inquiries i ON v.inquiry_id = i.id
    LEFT JOIN customers c ON v.customer_id = c.id
    WHERE v.created_by = ? AND DATE(v.visit_start_date) = ?
    ORDER BY v.visit_start_date ASC
");
$stmtVisits->execute([$userIdFilter, $dateFilter]);
$visits = $stmtVisits->fetchAll();

// 3. Fetch Live Tracking History
$stmtLocs = $pdo->prepare("
    SELECT *, COALESCE(address, '') as address, COALESCE(platform, 'web') as platform 
    FROM user_locations 
    WHERE user_id = ? AND DATE(created_at) = ?
    ORDER BY created_at ASC
");
$stmtLocs->execute([$userIdFilter, $dateFilter]);
$locs = $stmtLocs->fetchAll();

// 4. Fetch Activity Dates for the Picker (last 6 months)
$activityDates = [];
if ($userIdFilter) {
    try {
        $stmtAct = $pdo->prepare("
            SELECT DISTINCT DATE(attendance_in_date) as d FROM attendance WHERE user_id = ? AND attendance_in_date > DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
            UNION
            SELECT DISTINCT DATE(visit_start_date) as d FROM visits WHERE created_by = ? AND visit_start_date > DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
            UNION
            SELECT DISTINCT DATE(created_at) as d FROM user_locations WHERE user_id = ? AND created_at > DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
        ");
        $stmtAct->execute([$userIdFilter, $userIdFilter, $userIdFilter]);
        $activityDates = $stmtAct->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {}
}

// 5. Prepare Tracking Data for Map
$trackingPoints = [];

// Add Punch In
if ($att && (float)$att['check_in_lat'] != 0 && (float)$att['check_in_lng'] != 0) {
    $trackingPoints[] = [
        'type' => 'punch_in',
        'lat' => (float)$att['check_in_lat'],
        'lng' => (float)$att['check_in_lng'],
        'raw_time' => $att['check_in_time'],
        'date' => date('d M Y', strtotime($att['check_in_time'])),
        'time' => date('h:i A', strtotime($att['check_in_time'])),
        'title' => 'Day Started (Punch In)',
        'address' => $att['check_in_address'] ? rtrim(trim($att['check_in_address']), ',') : null,
        'info' => null,
        'photo' => $att['check_in_photo'] ? 'assets/uploads/attendance/' . $att['check_in_photo'] : null
    ];
}

// Add Visits
foreach ($visits as $v) {
    if ((float)$v['visit_start_latitude'] != 0) {
        $trackingPoints[] = [
            'type' => 'visit_start',
            'lat' => (float)$v['visit_start_latitude'],
            'lng' => (float)$v['visit_start_longitude'],
            'raw_time' => $v['visit_start_date'],
            'date' => date('d M Y', strtotime($v['visit_start_date'])),
            'time' => date('h:i A', strtotime($v['visit_start_date'])),
            'title' => 'Visit Start: ' . ($v['client_name'] ?: 'Unknown'),
            'address' => $v['visit_start_address'] ? rtrim(trim($v['visit_start_address']), ',') : null,
            'info' => $v['visit_start_remark'],
            'photo' => $v['start_image'] ? 'assets/uploads/visits/' . $v['start_image'] : null
        ];
    }
    if ((float)$v['visit_stop_latitude'] != 0) {
        $trackingPoints[] = [
            'type' => 'visit_stop',
            'lat' => (float)$v['visit_stop_latitude'],
            'lng' => (float)$v['visit_stop_longitude'],
            'raw_time' => $v['visit_stop_date'],
            'date' => date('d M Y', strtotime($v['visit_stop_date'])),
            'time' => date('h:i A', strtotime($v['visit_stop_date'])),
            'title' => 'Visit End: ' . ($v['client_name'] ?: 'Unknown'),
            'address' => $v['visit_stop_address'] ? rtrim(trim($v['visit_stop_address']), ',') : null,
            'info' => $v['visit_stop_remark'],
            'photo' => $v['stop_image'] ? 'assets/uploads/visits/' . $v['stop_image'] : null
        ];
    }
}

// Add Live Tracking Points
foreach ($locs as $l) {
    $trackingPoints[] = [
        'type'     => 'live_point',
        'lat'      => (float)$l['latitude'],
        'lng'      => (float)$l['longitude'],
        'raw_time' => $l['created_at'],
        'date'     => date('d M Y', strtotime($l['created_at'])),
        'time'     => date('h:i A', strtotime($l['created_at'])),
        'title'    => 'Live Location',
        'address'  => $l['address'] ? rtrim(trim($l['address']), ',') : null,
        'info'     => null,
        'platform' => $l['platform'] ?? 'web'
    ];
}

// Add Punch Out
if ($att && (float)$att['check_out_lat'] != 0 && (float)$att['check_out_lng'] != 0) {
    $trackingPoints[] = [
        'type' => 'punch_out',
        'lat' => (float)$att['check_out_lat'],
        'lng' => (float)$att['check_out_lng'],
        'raw_time' => $att['check_out_time'],
        'date' => date('d M Y', strtotime($att['check_out_time'])),
        'time' => date('h:i A', strtotime($att['check_out_time'])),
        'title' => 'Day Ended (Punch Out)',
        'address' => $att['check_out_address'] ? rtrim(trim($att['check_out_address']), ',') : null,
        'info' => null,
        'photo' => $att['check_out_photo'] ? 'assets/uploads/attendance/' . $att['check_out_photo'] : null
    ];
}

// Sort all points by time to draw a perfect route
usort($trackingPoints, function($a, $b) {
    return strtotime($a['raw_time']) <=> strtotime($b['raw_time']);
});

include '../includes/header.php';
?>

<!-- Leaflet.js -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<!-- AntPath for Animated Flow Route -->
<script src="https://unpkg.com/leaflet-ant-path@1.3.0/dist/leaflet-ant-path.js"></script>
<!-- PolylineDecorator for Directional Arrows -->
<script src="https://unpkg.com/leaflet-polyline-decorator@1.6.0/dist/leaflet.polylineDecorator.js"></script>

<!-- Flatpickr for Advanced Datepicker -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>

<div class="row mb-4">
    <div class="col-md-8">
        <h4 class="mb-0 text-primary-dark fw-bold">Live Visit Tracking & Route</h4>
        <p class="text-muted small">Sequential travel route with animated direction indicators</p>
    </div>
    <div class="col-md-4">
        <form class="d-flex gap-2 justify-content-md-end">
            <?php if ($isManager || ($roleSlug === 'dealer' && $dealerId)): ?>
            <select name="user_id" class="form-select form-select-sm" onchange="this.form.submit()">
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
            <?php endif; ?>
            <div class="input-group input-group-sm" id="trackDatePickerGroup" style="max-width: 180px;">
                <span class="input-group-text bg-white border-end-0" data-toggle><i class="bi bi-calendar3 text-primary"></i></span>
                <input type="text" id="trackDatePicker" name="date" class="form-control border-start-0" value="<?= $dateFilter ?>" placeholder="Select Date" data-input readonly>
            </div>
        </form>
    </div>
</div>

<div class="row">
    <!-- Map Section -->
    <div class="col-lg-9 mb-4">
        <div class="card border-0 shadow-sm overflow-hidden" style="height: 600px; border-radius: 12px;">
            <div id="trackingMap" style="height: 100%; width: 100%;"></div>
        </div>
    </div>
    
    <!-- Timeline Section -->
    <div class="col-lg-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 py-3">
                <h6 class="mb-0 fw-bold">Daily Timeline</h6>
            </div>
            <div class="card-body p-3 overflow-auto" style="max-height: 530px;">
                <?php if (empty($trackingPoints)): ?>
                    <div class="text-center py-5 text-muted small">
                        <i class="bi bi-geo-alt opacity-25 display-4 d-block mb-3"></i>
                        No tracking data found for this date.
                    </div>
                <?php else: ?>
                    <div class="tracking-timeline">
                        <?php foreach($trackingPoints as $pt): 
                            $badgeClass = 'bg-primary';
                            $label = 'Location';
                            if($pt['type'] === 'punch_in') { $badgeClass = 'bg-success'; $label = 'Punch In'; }
                            if($pt['type'] === 'punch_out') { $badgeClass = 'bg-danger'; $label = 'Punch Out'; }
                            if($pt['type'] === 'visit_start') { $badgeClass = 'bg-primary'; $label = 'Visit Start'; }
                            if($pt['type'] === 'visit_stop') { $badgeClass = 'bg-info'; $label = 'Visit End'; }
                            if($pt['type'] === 'live_point') { $badgeClass = 'bg-warning text-dark'; $label = 'Live'; }
                        ?>
                        <div class="timeline-item pb-3 mb-3 border-bottom border-light">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <span class="badge <?= $badgeClass ?> border-0 x-small px-2 py-1"><?= $label ?></span>
                                <span class="text-muted x-small"><?= $pt['time'] ?></span>
                            </div>
                            <div class="text-dark small fw-bold mb-1 ps-1"><?= htmlspecialchars($pt['title']) ?></div>
                            <?php if (!empty($pt['address'])): ?>
                                <div class="text-muted x-small ps-1 mb-1 lh-sm"><i class="bi bi-geo-alt me-1 text-primary"></i><?= htmlspecialchars($pt['address']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($pt['info'])): ?>
                                <div class="text-muted x-small ps-1 mb-1 lh-sm fst-italic border-start border-2 border-primary ms-1 ps-2"><i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($pt['info']) ?></div>
                            <?php endif; ?>
                            <div class="text-muted ps-1" style="font-size:0.65rem;"><?= $pt['date'] ?></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Visit History List -->
<div class="card border-0 shadow-sm mt-4">
    <div class="card-header bg-white border-0 py-3 d-flex justify-content-between align-items-center">
        <h6 class="mb-0 fw-bold">Visit Summary</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 no-datatable">
                <thead class="bg-light text-secondary small text-uppercase">
                    <tr>
                        <th class="ps-4">Client / Inquiry</th>
                        <th>Start Location</th>
                        <th>End Location</th>
                        <th>Duration</th>
                        <th class="text-end pe-4">Status</th>
                    </tr>
                </thead>
                <tbody class="small">
                    <?php if (empty($visits)): ?>
                        <tr><td colspan="5" class="text-center py-4 text-muted">No visits recorded.</td></tr>
                    <?php endif; ?>
                    <?php foreach($visits as $v): 
                        $duration = '-';
                        if ($v['visit_start_date'] && $v['visit_stop_date']) {
                            $start = new DateTime($v['visit_start_date']);
                            $end = new DateTime($v['visit_stop_date']);
                            $interval = $start->diff($end);
                            $duration = $interval->format('%h h %i m');
                        }
                    ?>
                    <tr>
                        <td class="ps-4">
                            <div class="fw-bold text-dark"><?= htmlspecialchars($v['client_name'] ?: 'Direct Visit') ?></div>
                            <div class="text-muted x-small"><?= $v['inquiry_no'] ? 'INQ: '.$v['inquiry_no'] : '' ?></div>
                        </td>
                        <td>
                            <div class="fw-medium"><?= date('h:i A', strtotime($v['visit_start_date'])) ?></div>
                            <div class="text-muted x-small truncate-text" style="max-width: 200px;"><?= htmlspecialchars($v['visit_start_address']) ?></div>
                        </td>
                        <td>
                            <?php if($v['visit_stop_date']): ?>
                                <div class="fw-medium"><?= date('h:i A', strtotime($v['visit_stop_date'])) ?></div>
                                <div class="text-muted x-small truncate-text" style="max-width: 200px;"><?= htmlspecialchars($v['visit_stop_address']) ?></div>
                            <?php else: ?>
                                <span class="text-warning">In Progress</span>
                            <?php endif; ?>
                        </td>
                        <td class="fw-bold"><?= $duration ?></td>
                        <td class="text-end pe-4">
                            <span class="badge <?= $v['status']==='Completed' ? 'bg-soft-success text-success' : 'bg-soft-warning text-warning' ?> border-0">
                                <?= $v['status'] ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<style>
.x-small { font-size: 0.75rem; }
.truncate-text { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.bg-soft-success { background-color: rgba(25,135,84,.1); }
.bg-soft-warning { background-color: rgba(255,193,7,.1); }
.timeline-item:last-child { border-bottom: none !important; }

/* Pulse for live marker */
@keyframes pulse-ring {
    0%   { transform: scale(0.8); opacity:1; }
    70%  { transform: scale(2.2); opacity:0; }
    100% { transform: scale(0.8); opacity:0; }
}
.pin-pulse-outer {
    position:absolute; width:100%; height:100%;
    border-radius:50%; background:rgba(255,193,7,.5);
    animation: pulse-ring 2s ease-out infinite;
}

/* Pagarbook-style drop pin shape */
.track-pin {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
}
.track-pin .pin-head {
    width: 38px; height: 38px;
    border-radius: 50% 50% 50% 0;
    transform: rotate(-45deg);
    display: flex; align-items: center; justify-content: center;
    box-shadow: 0 4px 14px rgba(0,0,0,.35);
    border: 3px solid #fff;
}
.track-pin .pin-head i {
    transform: rotate(45deg);
    font-size: 15px;
    color: #fff;
}
.track-pin .pin-seq {
    position:absolute;
    top: -10px; right: -10px;
    background: #1a1a2e; color:#fff;
    border-radius:50%; width:18px; height:18px;
    font-size:9px; font-weight:900;
    display:flex; align-items:center; justify-content:center;
    border:2px solid #fff;
    box-shadow:0 2px 5px rgba(0,0,0,.4);
}
.track-pin .pin-tail {
    width: 3px; height: 10px;
    background: rgba(0,0,0,.2);
    border-radius: 0 0 3px 3px;
}

/* Leaflet popup premium */
.leaflet-popup-content-wrapper {
    border-radius: 14px !important;
    box-shadow: 0 10px 40px rgba(0,0,0,.18) !important;
    padding: 0 !important;
    overflow: hidden;
}
.leaflet-popup-content { margin: 0 !important; width: auto !important; }
.leaflet-popup-tip { display:none; }

/* Flatpickr Custom Highlight: No Location/Activity Dates (Red) */
.fp-inactive-day {
    background-color: #ffeef0 !important;
    border: 1.5px solid #ff4d4f !important;
    color: #ff4d4f !important;
    border-radius: 6px !important;
}
.fp-inactive-day:hover {
    background-color: #dc3545 !important;
    color: white !important;
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const activityDates = <?= json_encode($activityDates) ?>;
    const trackingPoints = <?= json_encode($trackingPoints) ?>;
    const staffPhoto     = <?= json_encode($staffPhoto) ?>;
    const staffName      = <?= json_encode($staffName) ?>;
    const staffInitial   = <?= json_encode($staffInitial) ?>;
    const baseUrl        = <?= json_encode(BASE_URL) ?>;

    // --- Map init with OpenStreetMap (full POI, local language labels) ---
    function makeMap(id, center, zoom) {
        const m = L.map(id, { zoomControl: true, minZoom: 8 }).setView(center, zoom);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            maxZoom: 19
        }).addTo(m);
        return m;
    }

    // --- AUTO-REFRESH (Every 60 seconds) ---
    setTimeout(() => { window.location.reload(); }, 60000); 

    // --- Flatpickr Initialization ---
    flatpickr("#trackDatePickerGroup", {
        wrap: true,
        dateFormat: "Y-m-d",
        altInput: true,
        altFormat: "d/m/Y",
        defaultDate: "<?= $dateFilter ?>",
        maxDate: "today",
        onDayCreate: function(dObj, dStr, fp, dayElem) {
            const d = dayElem.dateObj;
            const y = d.getFullYear();
            const m = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            const dateStr = `${y}-${m}-${day}`;
            const today = new Date();
            today.setHours(0,0,0,0);
            if (d < today && !activityDates.includes(dateStr)) {
                dayElem.classList.add("fp-inactive-day");
                dayElem.setAttribute("title", "No Location/Activity Recorded");
            }
        },
        onChange: function(selectedDates, dateStr) {
            if (dateStr) { document.getElementById('trackDatePicker').form.submit(); }
        }
    });

    if (trackingPoints.length === 0) {
        makeMap('trackingMap', [20.5937, 78.9629], 5);
        return;
    }

    const map = makeMap('trackingMap', [20.5937, 78.9629], 13);

    // Pin config per type (Pagarbook style)
    const pinConfig = {
        'punch_in'   : { color: '#2ecc71', icon: 'bi-geo-alt-fill',   label: 'Punch In'   },
        'punch_out'  : { color: '#e74c3c', icon: 'bi-door-open-fill',  label: 'Punch Out'  },
        'visit_start': { color: '#1a73e8', icon: 'bi-person-check-fill',label: 'Visit Start'},
        'visit_stop' : { color: '#8e44ad', icon: 'bi-patch-check-fill', label: 'Visit End'  },
        'live_point' : { color: '#f39c12', icon: 'bi-circle-fill',     label: 'Live Loc'   }
    };

    const latlngs = [];
    let seq = 0;
    const mainTypes = ['punch_in','punch_out','visit_start','visit_stop'];

    trackingPoints.forEach((pt, index) => {
        const latlng = [pt.lat, pt.lng];
        latlngs.push(latlng);

        const isMain    = mainTypes.includes(pt.type);
        const isLast    = index === trackingPoints.length - 1;
        const cfg       = pinConfig[pt.type] || pinConfig['live_point'];

        // --- SHOW MARKER FOR EVERY POINT (Sequential flow) ---
        seq++;
        const seqNum = seq;
        const isLiveLast = isLast && pt.type === 'live_point';

        // Uniform size for all pins to ensure "Live" locations are clearly visible
        const pinHtml = `
            <div class="track-pin">
                <div class="pin-head" style="background:${cfg.color}; width:38px; height:38px;">
                    ${isLiveLast ? '<div class="pin-pulse-outer"></div>' : ''}
                    <i class="bi ${cfg.icon}" style="font-size:15px;"></i>
                </div>
                <div class="pin-seq" style="width:18px; height:18px; font-size:9px;">${seqNum}</div>
                <div class="pin-tail"></div>
            </div>`;

        const icon = L.divIcon({
            className: '',
            html: pinHtml,
            iconSize: [38, 52],
            iconAnchor: [19, 52]
        });

        // Use sequential zIndex so newer points are ALWAYS on top of older ones
        const marker = L.marker(latlng, { icon, zIndexOffset: index * 10 }).addTo(map);

        // Premium popup with Precise Coordinates
        const photoHtml = pt.photo
            ? `<img src="${baseUrl}${pt.photo}" style="width:100%;height:130px;object-fit:cover;display:block;">`
            : '';
        const addressHtml = pt.address
            ? `<div style="margin-top:4px;font-size:11px;color:#444;line-height:1.4;">
                <i class="bi bi-geo-alt me-1" style="color:${cfg.color};"></i>${pt.address}</div>` : '';
                
        const infoHtml = pt.info
            ? `<div style="margin-top:8px;padding:8px;background:#f8f9fa;border-radius:8px;font-size:12px;color:#555;border-left:3px solid ${cfg.color};">
                <i class="bi bi-chat-left-text me-1"></i>${pt.info}</div>` : '';

        const popupHtml = `
            <div style="width:260px;font-family:Inter,sans-serif;">
                ${photoHtml}
                <div style="padding:14px;">
                    <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                        <div style="width:36px;height:36px;border-radius:50%;background:${cfg.color};display:flex;align-items:center;justify-content:center;color:#fff;font-size:14px;flex-shrink:0;">
                            <i class="bi ${cfg.icon}"></i>
                        </div>
                        <div>
                            <div style="font-weight:800;font-size:13px;color:#1a1a2e;">${cfg.label}</div>
                            <div style="font-size:11px;color:#888;">#${seqNum} &mdash; ${staffName}</div>
                        </div>
                    </div>
                    <div style="font-weight:700;font-size:14px;color:#2c3e50;margin-bottom:6px;">${pt.title}</div>
                    <div style="font-size:12px;color:#666;line-height:1.8;">
                        <i class="bi bi-calendar3 me-1" style="color:${cfg.color};"></i>${pt.date}<br>
                        <i class="bi bi-clock me-1" style="color:${cfg.color};"></i>${pt.time}<br>
                        <i class="bi bi-crosshair me-1" style="color:${cfg.color};"></i><span style="font-size:11px; font-weight:600; color:#333;">${pt.lat.toFixed(7)}, ${pt.lng.toFixed(7)}</span>
                    </div>
                    ${addressHtml}
                    ${infoHtml}
                </div>
            </div>`;

        marker.bindPopup(popupHtml, { maxWidth: 280 });
    });

    if (latlngs.length > 1) {
        // --- 1. Draw INITIAL Straight path immediately (Safe Fallback) ---
        const mainPath = L.polyline.antPath(latlngs, {
            delay: 1200, dashArray: [12, 24], weight: 6,
            color: '#1a73e8', pulseColor: '#c2e0ff',
            hardwareAcceleration: true
        }).addTo(map);

        // Fit bounds immediately so map is not empty
        const initialBounds = L.latLngBounds(latlngs);
        map.fitBounds(initialBounds.pad(0.25), { maxZoom: 16 });

        // Add initial arrows if plugin is available
        let decorator = null;
        if (typeof L.polylineDecorator === 'function') {
            decorator = L.polylineDecorator(mainPath, {
                patterns: [{ offset: '5%', repeat: '150px', symbol: L.Symbol.arrowHead({
                    pixelSize: 10, polygon: false,
                    pathOptions: { stroke: true, color: '#fff', weight: 2, opacity: 0.8 }
                })}]
            }).addTo(map);
        }

        // --- 2. Moving Scooter Avatar ---
        const avatarHtml = `
            <div style="position:relative;width:50px;height:50px;">
                <div style="width:50px;height:50px;border-radius:50%;border:4px solid #1a73e8;overflow:hidden;background:#fff;box-shadow:0 0 16px rgba(26,115,232,.5);display:flex;align-items:center;justify-content:center;">
                    ${staffPhoto
                        ? `<img src="${staffPhoto}" style="width:100%;height:100%;object-fit:cover;">`
                        : `<span style="font-weight:900;color:#1a73e8;font-size:18px;">${staffInitial}</span>`}
                </div>
                <div style="position:absolute;top:-22px;left:50%;transform:translateX(-50%);background:#1a73e8;color:#fff;font-size:9px;padding:1px 8px;border-radius:12px;white-space:nowrap;border:2px solid #fff;font-weight:800;box-shadow:0 3px 8px rgba(0,0,0,.2);">
                    ${staffName}
                </div>
            </div>`;
        const avatarIcon = L.divIcon({ className:'', html: avatarHtml, iconSize:[50,50], iconAnchor:[25,25] });
        const mover = L.marker(latlngs[0], { icon: avatarIcon, zIndexOffset: 2000 }).addTo(map);

        // --- 3. Async Road-Snap (OSRM) ---
        async function updateToRoadPath() {
            if (latlngs.length > 50) return; // Skip road-snap if too many points (limit query length)
            
            try {
                const osrmQuery = latlngs.map(c => `${c[1]},${c[0]}`).join(';');
                const response = await fetch(`https://router.project-osrm.org/route/v1/driving/${osrmQuery}?overview=full&geometries=geojson`);
                const data = await response.json();
                
                if (data.code === 'Ok' && data.routes.length > 0) {
                    const roadPath = data.routes[0].geometry.coordinates.map(c => [c[1], c[0]]);
                    
                    // Update Polyline
                    mainPath.setLatLngs(roadPath);
                    if (decorator) {
                        decorator.setPaths([roadPath]);
                    }

                    // Update local reference for animation
                    animateRoadPath(roadPath);
                } else { animateRoadPath(latlngs); }
            } catch (e) { 
                console.error('OSRM Error:', e);
                animateRoadPath(latlngs);
            }
        }

        function animateRoadPath(pathData) {
            let currentPathIndex = 0;
            let currentStep = 0;
            const STEPS_PER_SEGMENT = 10;

            function move() {
                if (currentPathIndex >= pathData.length - 1) {
                    setTimeout(() => { currentPathIndex = 0; currentStep = 0; move(); }, 4000);
                    return;
                }
                const s = pathData[currentPathIndex];
                const e = pathData[currentPathIndex + 1];
                const t = currentStep / STEPS_PER_SEGMENT;
                mover.setLatLng([s[0] + (e[0] - s[0])*t, s[1] + (e[1] - s[1])*t]);
                currentStep++;
                if (currentStep > STEPS_PER_SEGMENT) { currentStep = 0; currentPathIndex++; }
                setTimeout(move, 40);
            }
            move();
        }

        // Trigger upgrade
        updateToRoadPath();

    } else if (latlngs.length === 1) {
        map.setView(latlngs[0], 16);
    }

});
</script>

<?php include '../includes/footer.php'; ?>
