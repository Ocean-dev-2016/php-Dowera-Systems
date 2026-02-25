<?php
// pages/attendance.php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';

requireAuth();

// --- Schema Check & Auto-Migration ---
try {
    $cols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
    $migrations = [
        'shift_in_time' => "ALTER TABLE users ADD COLUMN shift_in_time TIME DEFAULT '09:00:00'",
        'shift_max_in_time' => "ALTER TABLE users ADD COLUMN shift_max_in_time TIME DEFAULT '09:15:00'",
        'shift_out_time' => "ALTER TABLE users ADD COLUMN shift_out_time TIME DEFAULT '18:00:00'",
        'shift_max_out_time' => "ALTER TABLE users ADD COLUMN shift_max_out_time TIME DEFAULT '18:15:00'",
        'working_hours' => "ALTER TABLE users ADD COLUMN working_hours DECIMAL(4,2) DEFAULT 8.00"
    ];
    foreach ($migrations as $col => $sql) {
        if (!in_array($col, $cols)) $pdo->exec($sql);
    }
} catch (PDOException $e) {}

$pageTitle = 'My Attendance';
$activeNav = 'attendance';
$userId = $_SESSION['user_id'];
$today = date('Y-m-d');
$now = date('Y-m-d H:i:s');

// Fetch today's record
$stmt = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND atten_date = ? AND deleted_at IS NULL");
$stmt->execute([$userId, $today]);
$todayRecord = $stmt->fetch();

// Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $lat = (float)($_POST['lat'] ?? 0);
    $lon = (float)($_POST['lon'] ?? 0);

    try {
        if ($action === 'clock_in') {
            if ($todayRecord) throw new Exception("Already clocked in for today.");
            
            $u = $pdo->prepare("SELECT shift_in_time, shift_max_in_time FROM users WHERE id = ?");
            $u->execute([$userId]);
            $userShift = $u->fetch();
            
            $status = 'Present';
            $currentTime = date('H:i:s');
            if ($userShift && $currentTime > $userShift['shift_max_in_time']) {
                $status = 'Late';
            }

            $stmt = $pdo->prepare("INSERT INTO attendance (user_id, atten_date, clock_in, lat_in, lon_in, status) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$userId, $today, $now, $lat, $lon, $status]);
            setFlash('success', 'Clocked in successfully at ' . date('h:i A'));
        } 
        elseif ($action === 'clock_out') {
            if (!$todayRecord) throw new Exception("Not clocked in today.");
            if ($todayRecord['clock_out']) throw new Exception("Already clocked out for today.");

            // Calculate hours
            $start = new DateTime($todayRecord['clock_in']);
            $end = new DateTime($now);
            $interval = $start->diff($end);
            $hours = round($interval->h + ($interval->i / 60), 2);

            $stmt = $pdo->prepare("UPDATE attendance SET clock_out = ?, lat_out = ?, lon_out = ?, total_hours = ? WHERE id = ?");
            $stmt->execute([$now, $lat, $lon, $hours, $todayRecord['id']]);
            setFlash('success', 'Clocked out successfully. Total session: ' . $hours . ' hrs');
        }
    } catch (Exception $e) {
        setFlash('danger', $e->getMessage());
    }
    redirect('pages/attendance.php');
}

// Fetch History
$history = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND deleted_at IS NULL ORDER BY atten_date DESC LIMIT 30");
$history->execute([$userId]);
$logs = $history->fetchAll();

include '../includes/header.php';
?>

<div class="row g-4">
    <div class="col-md-5">
        <div class="card border-0 shadow-sm overflow-hidden" style="border-radius: 20px;">
            <div class="card-header bg-primary text-white p-4 text-center border-0" style="background: linear-gradient(135deg, #CC0000, #990000) !important;">
                <h5 class="mb-0 fw-bold">Clock System</h5>
                <p class="mb-0 opacity-75 small"><?= date('l, d M Y') ?></p>
            </div>
            <div class="card-body p-4 text-center">
                <div class="display-4 fw-bold mb-4" id="digitalClock"><?= date('h:i:s A') ?></div>
                <div id="locationStatus" class="small text-muted mb-4"><i class="bi bi-geo-alt"></i> Checking location...</div>

                <form method="POST" id="attenForm">
                    <input type="hidden" name="lat" id="lat"><input type="hidden" name="lon" id="lon">
                    <?php if (!$todayRecord): ?>
                        <input type="hidden" name="action" value="clock_in">
                        <button type="submit" class="btn btn-lg btn-success rounded-pill px-5 py-3 shadow-sm fw-bold w-100 mb-3" id="btnClock">CLOCK IN</button>
                    <?php elseif (!$todayRecord['clock_out']): ?>
                        <div class="alert alert-light border mb-4 py-3 text-start">
                            <div class="text-success fw-bold">Active Session</div>
                            <div class="small">In: <?= date('h:i A', strtotime($todayRecord['clock_in'])) ?></div>
                            <div class="small">Status: <span class="badge bg-<?= $todayRecord['status'] === 'Late' ? 'warning' : 'success' ?>"><?= $todayRecord['status'] ?></span></div>
                        </div>
                        <input type="hidden" name="action" value="clock_out">
                        <button type="submit" class="btn btn-lg btn-danger rounded-pill px-5 py-3 shadow-sm fw-bold w-100" id="btnClock">CLOCK OUT</button>
                    <?php else: ?>
                        <div class="alert alert-success border-0 shadow-sm text-start" style="border-radius:15px;">
                            <div class="fw-bold">Work Day Complete!</div>
                            <div class="small">In: <?= date('h:i A', strtotime($todayRecord['clock_in'])) ?> | Out: <?= date('h:i A', strtotime($todayRecord['clock_out'])) ?></div>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card border-0 shadow-sm h-100" style="border-radius: 20px;">
            <div class="card-header bg-white border-0 p-4"><h5 class="mb-0 fw-bold">Recent Logs</h5></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                            <tr><th class="ps-4">Date</th><th>In</th><th>Out</th><th>Hours</th><th>Status</th><th class="pe-4 text-end">Loc</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="ps-4 fw-medium"><?= date('d M', strtotime($log['atten_date'])) ?></td>
                                <td><?= date('h:i A', strtotime($log['clock_in'])) ?></td>
                                <td><?= $log['clock_out'] ? date('h:i A', strtotime($log['clock_out'])) : '—' ?></td>
                                <td><?= $log['total_hours'] ?>h</td>
                                <td><span class="badge bg-<?= $log['status'] === 'Late' ? 'warning' : 'success' ?>"><?= $log['status'] ?></span></td>
                                <td class="pe-4 text-end">
                                    <a href="https://www.google.com/maps?q=<?= $log['lat_in'] ?>,<?= $log['lon_in'] ?>" target="_blank" class="btn btn-sm btn-light border text-primary"><i class="bi bi-geo-alt-fill"></i></a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function updateTime() {
    document.getElementById('digitalClock').textContent = new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true });
}
setInterval(updateTime, 1000);
if (navigator.geolocation) {
    navigator.geolocation.getCurrentPosition(
        (p) => { 
            document.getElementById('lat').value = p.coords.latitude; 
            document.getElementById('lon').value = p.coords.longitude; 
            document.getElementById('locationStatus').innerHTML = '<i class="bi bi-check2-circle text-success"></i> Location detected.';
        },
        () => { 
            document.getElementById('locationStatus').innerHTML = '<i class="bi bi-exclamation-circle text-danger"></i> Please enable location access.'; 
            if(document.getElementById('btnClock')) document.getElementById('btnClock').disabled = true;
        }
    );
}
</script>
<?php include '../includes/footer.php'; ?>
