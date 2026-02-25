<?php
// api/v1/attendance.php
require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);
$userId = (int)$user['id'];
$today = date('Y-m-d');
$now = date('Y-m-d H:i:s');

$stmt = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND atten_date = ? AND deleted_at IS NULL");
$stmt->execute([$userId, $today]);
$todayRecord = $stmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $historyStmt = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND deleted_at IS NULL ORDER BY atten_date DESC LIMIT 10");
    $historyStmt->execute([$userId]);
    apiJson(200, 'Attendance retrieved', [
        'today' => $todayRecord ?: null,
        'logs' => $historyStmt->fetchAll(),
        'shift' => [
            'in' => $user['shift_in_time'] ?? '09:00:00',
            'max_in' => $user['shift_max_in_time'] ?? '09:15:00',
            'out' => $user['shift_out_time'] ?? '18:00:00',
            'max_out' => $user['shift_max_out_time'] ?? '18:15:00',
            'work_hours' => (float)($user['working_hours'] ?? 8)
        ]
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents("php://input"), true) ?: $_POST;
    $action = $input['action'] ?? '';
    $lat = (float)($input['lat'] ?? 0);
    $lon = (float)($input['lon'] ?? 0);

    try {
        if ($action === 'clock_in') {
            if ($todayRecord) throw new Exception("Already clocked in.");
            $status = (date('H:i:s') > ($user['shift_max_in_time'] ?? '09:15:00')) ? 'Late' : 'Present';
            $stmt = $pdo->prepare("INSERT INTO attendance (user_id, atten_date, clock_in, lat_in, lon_in, status) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$userId, $today, $now, $lat, $lon, $status]);
            apiJson(200, 'Clocked in', ['status' => $status, 'time' => $now]);
        } elseif ($action === 'clock_out') {
            if (!$todayRecord || $todayRecord['clock_out']) throw new Exception("Not clocked in or already out.");
            $start = new DateTime($todayRecord['clock_in']);
            $end = new DateTime($now);
            $hours = round($start->diff($end)->h + ($start->diff($end)->i / 60), 2);
            $stmt = $pdo->prepare("UPDATE attendance SET clock_out = ?, lat_out = ?, lon_out = ?, total_hours = ? WHERE id = ?");
            $stmt->execute([$now, $lat, $lon, $hours, $todayRecord['id']]);
            apiJson(200, 'Clocked out', ['hours' => $hours, 'time' => $now]);
        }
    } catch (Exception $e) { apiJson(400, $e->getMessage()); }
}
