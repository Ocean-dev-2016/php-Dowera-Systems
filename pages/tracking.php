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
        'date' => date('d M Y', strtotime($att['check_in_time'])),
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
            'date' => date('d M Y', strtotime($v['visit_start_date'])),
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
            'date' => date('d M Y', strtotime($v['visit_stop_date'])),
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
        'date' => date('d M Y', strtotime($l['created_at'])),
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
        'date' => date('d M Y', strtotime($att['check_out_time'])),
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
<!-- AntPath for Animated Flow Route -->
<script src="https://unpkg.com/leaflet-ant-path@1.3.0/dist/leaflet-ant-path.js"></script>

<div class="row mb-4">
    <div class="col-md-8">
        <h4 class="mb-0 text-primary-dark fw-bold">Live Visit Tracking & Route</h4>
        <p class="text-muted small">Sequential travel route with animated direction indicators</p>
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
                            $iconColor = 'primary';
                            if($pt['type'] === 'punch_in') $iconColor = 'success';
                            if($pt['type'] === 'punch_out') $iconColor = 'danger';
                            if($pt['type'] === 'visit_start') $iconColor = 'primary';
                            if($pt['type'] === 'visit_stop') $iconColor = 'info';
                            if($pt['type'] === 'live_point') $iconColor = 'warning';
                        ?>
                        <div class="timeline-item pb-3 mb-3 border-bottom border-light">
                            <div class="d-flex flex-column mb-1">
                                <span class="text-muted x-small"><?= $pt['date'] ?></span>
                                <span class="fw-bold small"><?= $pt['time'] ?></span>
                            </div>
                            <div class="text-dark small fw-bold mb-1"><?= htmlspecialchars($pt['title']) ?></div>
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

/* Pulse animation for the live marker */
@keyframes marker-pulse {
    0% { transform: scale(1); opacity: 1; box-shadow: 0 0 0 0 rgba(255, 193, 7, 0.7); }
    70% { transform: scale(1.3); opacity: 0.5; box-shadow: 0 0 0 10px rgba(255, 193, 7, 0); }
    100% { transform: scale(1); opacity: 1; box-shadow: 0 0 0 0 rgba(255, 193, 7, 0); }
}
.live-marker-pulse {
    animation: marker-pulse 2s infinite ease-out;
    background: #FFC107;
    border-radius: 50%;
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const trackingPoints = <?= json_encode($trackingPoints) ?>;
    
    if (trackingPoints.length === 0) {
        const defaultMap = L.map('trackingMap').setView([20.5937, 78.9629], 5);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(defaultMap);
        return;
    }

    const map = L.map('trackingMap');
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OpenStreetMap' }).addTo(map);

    const latlngs = [];
    const iconColors = {
        'punch_in': '#198754',
        'punch_out': '#dc3545',
        'visit_start': '#0d6efd',
        'visit_stop': '#6c757d',
        'live_point': '#ffc107'
    };

    trackingPoints.forEach((pt, index) => {
        const latlng = [pt.lat, pt.lng];
        latlngs.push(latlng);

        // Define which points deserve a visual marker
        const isMainEvent = ['punch_in', 'punch_out', 'visit_start', 'visit_stop'].includes(pt.type);
        const isLastPoint = (index === trackingPoints.length - 1);

        if (isMainEvent || isLastPoint) {
            const color = iconColors[pt.type] || '#666';
            const size = isMainEvent ? 18 : 12;
            const isPulsing = isLastPoint && pt.type === 'live_point';

            const markerIcon = L.divIcon({
                className: isPulsing ? 'live-marker-pulse' : '',
                html: `<div style="background-color:${color}; width:${size}px; height:${size}px; border:2px solid #fff; border-radius:50%; box-shadow:0 0 10px rgba(0,0,0,0.4); display:block;"></div>`,
                iconSize: [size, size],
                iconAnchor: [size/2, size/2]
            });

            L.marker(latlng, { icon: markerIcon })
                .addTo(map)
                .bindPopup(`
                    <div style="min-width:140px; padding:2px;">
                        <div class="fw-bold mb-1" style="color:${color}">${pt.title}</div>
                        <div class="small"><b>Date:</b> ${pt.date}</div>
                        <div class="small"><b>Time:</b> ${pt.time}</div>
                        ${pt.info ? `<div class="mt-1 x-small border-top pt-1 text-muted">${pt.info}</div>` : ''}
                    </div>
                `);
        }
    });

    // Draw Animated Route (Snake/AntPath effect)
    if (latlngs.length > 1) {
        const path = L.polyline.antPath(latlngs, {
            delay: 1200,
            dashArray: [10, 20],
            weight: 5,
            color: '#3498db',
            pulseColor: '#ffffff',
            paused: false,
            reverse: false,
            hardwareAcceleration: true
        }).addTo(map);

        map.fitBounds(path.getBounds().pad(0.3));
    } else if (latlngs.length === 1) {
        map.setView(latlngs[0], 16);
    }
});
</script>

<?php include '../includes/footer.php'; ?>
