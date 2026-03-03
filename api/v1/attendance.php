<?php
/**
 * Dowera API v1 — Attendance (Punch In/Out)
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=punch-history (default) : Get today's attendance status
 *
 * POST actions:
 * - action=punch_in
 * - action=punch_out
 *
 * Params:
 * - latitude
 * - longitude
 * - photo (base64)
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);
$today = date('Y-m-d');

function attendanceInput(): array {
    return apiRequestData();
}

/**
 * Save base64 encoded attendance photo
 */
function saveAttendancePhoto($base64Data, $userId, $action) {
    if (empty($base64Data)) return null;
    
    $uploadDir = __DIR__ . '/../../assets/uploads/attendance/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    // Create index.html if not exists
    if (!file_exists($uploadDir . 'index.html')) {
        file_put_contents($uploadDir . 'index.html', '');
    }
    
    // Handle base64 image
    if (preg_match('/^data:image\/(\w+);base64,/', $base64Data, $matches)) {
        $extension = $matches[1];
        // Validate extension
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
        if (!in_array(strtolower($extension), $allowedExtensions)) {
            return null;
        }
        
        $photoData = substr($base64Data, strpos($base64Data, ',') + 1);
        $photoData = base64_decode($photoData);
        
        if ($photoData === false) return null;
        
        $fileName = $action . '_' . $userId . '_' . date('YmdHis') . '.' . $extension;
        $filePath = $uploadDir . $fileName;
        
        if (file_put_contents($filePath, $photoData)) {
            return $fileName;
        }
    }
    
    return null;
}

$input = attendanceInput();
$action = (string)($input['action'] ?? ($_GET['action'] ?? 'punch-history'));

try {
    // Current punch status
    // Detect latest state from attendance table for today (Strict sequence logic)
    $stState = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND attendance_in_date = ? ORDER BY id DESC LIMIT 1");
    $stState->execute([$user['id'], $today]);
    $lastRecord = $stState->fetch();

    $hasPunchedIn = $lastRecord && empty($lastRecord['check_out_time']);
    $hasPunchedOut = $lastRecord && !empty($lastRecord['check_out_time']);

    if ($action === 'punch-history') {
        $stmt = $pdo->prepare("
            SELECT * FROM attendance 
            WHERE user_id = ? 
            ORDER BY attendance_in_date DESC, id DESC
        ");
        $stmt->execute([$user['id']]);
        $rows = $stmt->fetchAll();
        
        $history = [];
        foreach ($rows as $r) {
            $history[] = [
                'id'                 => (int)$r['id'],
                'attendance_in_date' => trim($r['attendance_in_date'] . ' ' . ($r['check_in_time'] ?? '')),
                'attendance_out_date'=> !empty($r['attendance_out_date']) ? trim($r['attendance_out_date'] . ' ' . ($r['check_out_time'] ?? '')) : null,
                'check_in_time'      => (string)$r['check_in_time'],
                'check_out_time'     => (string)($r['check_out_time'] ?? ''),
                'check_in_lat'       => (float)$r['check_in_lat'],
                'check_in_lng'       => (float)$r['check_in_lng'],
                'check_out_lat'      => (float)($r['check_out_lat'] ?? 0),
                'check_out_lng'      => (float)($r['check_out_lng'] ?? 0),
                'check_in_photo'     => !empty($r['check_in_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $r['check_in_photo'] : null,
                'check_out_photo'    => !empty($r['check_out_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $r['check_out_photo'] : null,
                'status'             => (string)$r['status'],
            ];
        }

        $punchInTimeConfig = (string)($user['punch_in_time'] ?? '09:00:00');
        $punchOutTimeConfig = (string)($user['punch_out_time'] ?? '18:00:00');
        
        apiJson(200, 'Attendance history', [
            'attendance_required' => !$hasPunchedIn, // Basic hint for UI
            'current_day_status'  => $hasPunchedIn ? 'punched_in' : ($lastRecord ? 'punched_out' : 'not_started'),
            'config_in_time'      => $punchInTimeConfig,
            'config_out_time'     => $punchOutTimeConfig,
            'current_time'        => date('Y-m-d H:i:s'),
            'history'             => $history
        ], 200);
    }

    if ($action === 'punch-in-out') {
        apiRequireMethod('POST');

        $type        = (string)($input['type'] ?? '');
        $latitude    = (float)($input['latitude'] ?? 0);
        $longitude   = (float)($input['longitude'] ?? 0);
        $photoBase64 = $input['photo'] ?? '';

        if (!in_array($type, ['punch_in', 'punch_out'])) {
            apiJson(400, 'Invalid type. Use "punch_in" or "punch_out"', new stdClass(), 400);
        }
       
        if ($type === 'punch_in') {
            if ($hasPunchedIn) {
                // Formatting date and time for natural sentence structure
                $punchDate = date('Y-m-d', strtotime($lastRecord['attendance_in_date']));
                $punchTime = date('h:i A', strtotime($lastRecord['check_in_time']));
                apiJson(400, "Already punched in at $punchDate at $punchTime. Please punch out first.", new stdClass(), 400);
            }

            $photoPath = saveAttendancePhoto($photoBase64, $user['id'], 'punch_in');
            $now = date('Y-m-d H:i:s');
            $currentTime = date('H:i:s');
            
            // Calculate lateness for response/remarks
            $punchInTimeConfig = (string)($user['punch_in_time'] ?? '09:00:00');
            $latenessStatus = 'on_time';
            if ($currentTime > $punchInTimeConfig) {
                $diff = strtotime($currentTime) - strtotime($punchInTimeConfig);
                $minutesLate = round($diff / 60);
                $latenessStatus = 'late_by_' . $minutesLate . '_minutes';
            }

            // 1. Update Users Table (Current Status)
            $stmt = $pdo->prepare("
                UPDATE users SET 
                    punch_in_datetime = ?,
                    punch_in_latitude = ?,
                    punch_in_longitude = ?,
                    punch_in_photo = ?,
                    last_punch_date = ?
                WHERE id = ?
            ");
            $stmt->execute([$now, $latitude, $longitude, $photoPath, $today, $user['id']]);
            
            // 2. Insert into Attendance Table (History Record)
            // Note: status must be one of 'Present','Absent','Half Day','Leave','Holiday'
            $stmtAtt = $pdo->prepare("
                INSERT INTO attendance (
                    user_id, attendance_in_date, check_in_time, 
                    check_in_lat, check_in_lng, check_in_photo, 
                    status, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtAtt->execute([
                $user['id'], $today, $currentTime, 
                $latitude, $longitude, $photoPath, 
                'Present', $now
            ]);
            
            apiJson(200, 'Punched in successfully', [
                'type' => 'punch_in',
                'datetime' => $now,
                'status' => $latenessStatus,
                'photo' => $photoPath ? BASE_URL . 'assets/uploads/attendance/' . $photoPath : null,
                'location' => [
                    'latitude' => $latitude,
                    'longitude' => $longitude
                ]
            ], 200);
        } else { // type === 'punch_out'
            if (!$hasPunchedIn) {
                apiJson(400, 'Please punch in first before punching out', new stdClass(), 400);
            }
            if ($hasPunchedOut) {
                apiJson(400, 'Already punched out today', new stdClass(), 400);
            }

            $photoPath = saveAttendancePhoto($photoBase64, $user['id'], 'punch_out');
            $now = date('Y-m-d H:i:s');
            $currentTime = date('H:i:s');
            
            // 1. Update Users Table (Current Status)
            $stmt = $pdo->prepare("
                UPDATE users SET 
                    punch_out_datetime = ?,
                    punch_out_latitude = ?,
                    punch_out_longitude = ?,
                    punch_out_photo = ?
                WHERE id = ?
            ");
            $stmt->execute([$now, $latitude, $longitude, $photoPath, $user['id']]);
            
            $punchInDt = new DateTime($user['punch_in_datetime']);
            $punchOutDt = new DateTime($now);
            $interval = $punchInDt->diff($punchOutDt);
            $workDuration = $interval->format('%H:%i');
            $remarksLine = 'Work Duration: ' . $workDuration;

            // 2. Update Attendance Table (History Record)
            $stmtAtt = $pdo->prepare("
                UPDATE attendance SET 
                    attendance_out_date = ?,
                    check_out_time = ?,
                    check_out_lat = ?,
                    check_out_lng = ?,
                    check_out_photo = ?,
                    updated_at = ?
                WHERE user_id = ? AND attendance_in_date = ?
                ORDER BY id DESC LIMIT 1
            ");
            $stmtAtt->execute([
                $today, $currentTime, $latitude, $longitude, 
                $photoPath, $now, 
                $user['id'], $today
            ]);
            
            apiJson(200, 'Punched out successfully', [
                'type' => 'punch_out',
                'datetime' => $now,
                'work_duration' => $workDuration,
                'photo' => $photoPath ? BASE_URL . 'assets/uploads/attendance/' . $photoPath : null,
                'location' => [
                    'latitude' => $latitude,
                    'longitude' => $longitude
                ]
            ], 200);
        }
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', ['error' => $e->getMessage()], 500);
}
