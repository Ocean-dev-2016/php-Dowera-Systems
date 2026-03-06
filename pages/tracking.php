<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('visits', 'view');

$pageTitle = 'Visit Tracking';
$activeNav = 'tracking';

$today = date('Y-m-d');
$dateFilter = $_GET['date'] ?? $today;
$userIdFilter = isset($_GET['user_id']) ? (int)$_GET['user_id'] : $_SESSION['user_id'];

// If not admin, can only see own tracking
if (!can('visits', 'view_all') && !can('reports', 'view')) {
    $userIdFilter = $_SESSION['user_id'];
}

// 1. Fetch Attendance Start/End
$stmtAtt = $pdo->prepare("
    SELECT check_in_time, check_out_time, check_in_lat, check_in_lng, check_out_lat, check_out_lng, attendance_in_date, attendance_out_date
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
    SELECT * FROM user_locations 
    WHERE user_id = ? AND DATE(created_at) = ?
    ORDER BY created_at ASC
");
$stmtLocs->execute([$userIdFilter, $dateFilter]);
$locs = $stmtLocs->fetchAll();

// 4. Prepare Tracking Data for Map
$trackingPoints = [];

// Add Punch In
if ($att && !empty($att['check_in_lat']) && !empty($att['check_in_lng'])) {
    $trackingPoints[] = [
        'type' => 'punch_in',
        'lat' => (float)$att['check_in_lat'],
        'lng' => (float)$att['check_in_lng'],
        'raw_time' => $att['check_in_time'],
        'time' => date('h:i A', strtotime($att['check_in_time'])),
        'title' => 'Day Started (Punch In)'
    ];
}

// Add Visits
foreach ($visits as $v) {
    if (!empty($v['visit_start_latitude'])) {
        $trackingPoints[] = [
            'type' => 'visit_start',
            'lat' => (float)$v['visit_start_latitude'],
            'lng' => (float)$v['visit_start_longitude'],
            'raw_time' => $v['visit_start_date'],
            'time' => date('h:i A', strtotime($v['visit_start_date'])),
            'title' => 'Visit Start: ' . ($v['client_name'] ?: 'Unknown'),
            'info' => $v['visit_start_remark']
        ];
    }
    if (!empty($v['visit_stop_latitude'])) {
        $trackingPoints[] = [
            'type' => 'visit_stop',
            'lat' => (float)$v['visit_stop_latitude'],
            'lng' => (float)$v['visit_stop_longitude'],
            'raw_time' => $v['visit_stop_date'],
            'time' => date('h:i A', strtotime($v['visit_stop_date'])),
            'title' => 'Visit End: ' . ($v['client_name'] ?: 'Unknown'),
            'info' => $v['visit_stop_remark']
        ];
    }
}

// Add Live Tracking Points
foreach ($locs as $l) {
    $trackingPoints[] = [
        'type' => 'live_point',
        'lat' => (float)$l['latitude'],
        'lng' => (float)$l['longitude'],
        'raw_time' => $l['created_at'],
        'time' => date('h:i A', strtotime($l['created_at'])),
        'title' => 'Live Location'
    ];
}

// Add Punch Out
if ($att && !empty($att['check_out_time']) && !empty($att['check_out_lat'])) {
    $trackingPoints[] = [
        'type' => 'punch_out',
        'lat' => (float)$att['check_out_lat'],
        'lng' => (float)$att['check_out_lng'],
        'raw_time' => $att['check_out_time'],
        'time' => date('h:i A', strtotime($att['check_out_time'])),
        'title' => 'Day Ended (Punch Out)'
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

<div class="row mb-4">
    <div class="col-md-8">
        <h4 class="mb-0 text-primary-dark fw-bold">Live Visit Tracking & Route</h4>
        <p class="text-muted small">Daily travel route including Punch-In, Visits, and Live Locations</p>
    </div>
    <div class="col-md-4">
        <form class="d-flex gap-2 justify-content-md-end">
            <?php if (can('visits', 'view_all')): ?>
            <select name="user_id" class="form-select form-select-sm" onchange="this.form.submit()">
                <?php 
                $staff = $pdo->query("SELECT id, name FROM users WHERE is_active=1 ORDER BY name ASC")->fetchAll();
                foreach($staff as $s): ?>
                    <option value="<?= $s['id'] ?>" <?= ($userIdFilter == $s['id']) ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <input type="date" name="date" class="form-control form-control-sm" value="<?= $dateFilter ?>" onchange="this.form.submit()">
        </form>
    </div>
</div>

<div class="row">
    <!-- Map Section -->
    <div class="col-lg-9 mb-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body p-0 overflow-hidden rounded-3">
                <div id="trackingMap" style="height: 600px; width: 100%;"></div>
            </div>
        </div>
    </div>
    
    <!-- Timeline Section -->
    <div class="col-lg-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 py-3">
                <h6 class="mb-0 fw-bold">Timeline</h6>
            </div>
            <div class="card-body p-3 overflow-auto" style="max-height: 530px;">
                <?php if (empty($trackingPoints)): ?>
                    <div class="text-center py-5 text-muted small">
                        <i class="bi bi-geo-alt opacity-25 display-4 d-block mb-3"></i>
                        No tracking data for this day.
                    </div>
                <?php else: ?>
                    <div class="tracking-timeline">
                        <?php foreach($trackingPoints as $pt): 
                            $iconColor = 'primary';
                            if($pt['type'] === 'punch_in') $iconColor = 'success';
                            if($pt['type'] === 'punch_out') $iconColor = 'danger';
                            if($pt['type'] === 'visit_start') $iconColor = 'info';
                            if($pt['type'] === 'visit_stop') $iconColor = 'secondary';
                            if($pt['type'] === 'live_point') $iconColor = 'warning';
                        ?>
                        <div class="timeline-item pb-3 mb-3 border-bottom border-light">
                            <div class="d-flex gap-2 align-items-center mb-1">
                                <span class="badge bg-<?= $iconColor ?> rounded-circle p-1" style="width:10px; height:10px; display:inline-block;"></span>
                                <span class="fw-bold small"><?= $pt['time'] ?></span>
                            </div>
                            <div class="text-dark small fw-bold"><?= htmlspecialchars($pt['title']) ?></div>
                            <?php if(!empty($pt['info'])): ?>
                                <div class="text-muted x-small"><?= htmlspecialchars($pt['info']) ?></div>
                            <?php endif; ?>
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
        <h6 class="mb-0 fw-bold">Daily Visit Summary</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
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
.bg-soft-success { background-color: rgba(25, 135, 84, 0.1); }
.bg-soft-warning { background-color: rgba(255, 193, 7, 0.1); }
.timeline-item:last-child { border-bottom: none !important; }
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const trackingPoints = <?= json_encode($trackingPoints) ?>;
    
    if (trackingPoints.length === 0) {
        // Default center if no data (India)
        const defaultMap = L.map('trackingMap').setView([20.5937, 78.9629], 5);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(defaultMap);
        return;
    }

    const map = L.map('trackingMap');
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(map);

    const latlngs = [];
    
    const iconColors = {
        'punch_in': '#198754',    // Success green
        'punch_out': '#dc3545',   // Danger red
        'visit_start': '#0d6efd',  // Primary blue
        'visit_stop': '#6c757d',   // Secondary grey
        'live_point': '#ffc107'    // Warning yellow
    };

    trackingPoints.forEach((pt, index) => {
        const latlng = [pt.lat, pt.lng];
        latlngs.push(latlng);

        // Only show markers for significant events or first/last live points
        const isSignificant = ['punch_in', 'punch_out', 'visit_start', 'visit_stop'].includes(pt.type);
        
        if (isSignificant || pt.type === 'live_point') {
            const color = iconColors[pt.type] || '#6c757d';
            const size = isSignificant ? 16 : 10;
            const border = isSignificant ? 3 : 2;

            const marker = L.marker(latlng, {
                icon: L.divIcon({
                    className: 'custom-pin',
                    html: `<div style="background-color:${color}; width:${size}px; height:${size}px; border:${border}px solid #fff; border-radius:50%; box-shadow:0 0 10px rgba(0,0,0,0.3);"></div>`,
                    iconSize: [size, size],
                    iconAnchor: [size/2, size/2]
                })
            }).addTo(map);

            marker.bindPopup(`
                <div style="font-family:sans-serif; min-width:150px;">
                    <div style="font-weight:bold; color:${color}; margin-bottom:5px;">${pt.title}</div>
                    <div style="font-size:0.85rem"><b>Time:</b> ${pt.time}</div>
                    ${pt.info ? `<div style="font-size:0.75rem; color:#666; margin-top:5px; border-top:1px solid #eee; padding-top:5px;">${pt.info}</div>` : ''}
                    <div style="font-size:0.7rem; color:#999; margin-top:5px;">${pt.lat.toFixed(6)}, ${pt.lng.toFixed(6)}</div>
                </div>
            `);
        }
    });

    // Draw Route Polyline
    if (latlngs.length > 1) {
        const polyline = L.polyline(latlngs, {
            color: '#3b82f6', // Elegant blue
            weight: 4,
            opacity: 0.8,
            lineJoin: 'round'
        }).addTo(map);

        // Zoom map to fit route
        map.fitBounds(polyline.getBounds().pad(0.2));
    } else if (latlngs.length === 1) {
        map.setView(latlngs[0], 16);
    }
});
</script>

<?php include '../includes/footer.php'; ?>
