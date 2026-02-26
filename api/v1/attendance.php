<?php
/**
 * Dowera API v1 — Attendance (Punch In/Out)
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 * 
 * POST Params:
 *   - action: 'punch_in' or 'punch_out'
 *   - latitude: Current location latitude
 *   - longitude: Current location longitude
 *   - photo: Base64 encoded photo (optional but recommended)
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

// Authenticate Token
$user = validateApiToken($pdo);
$today = date('Y-m-d');

// GET: Get today's attendance status
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $punchInTime = (string)($user['punch_in_time'] ?? '09:00:00');
    $punchOutTime = (string)($user['punch_out_time'] ?? '18:00:00');
    $lastPunchDate = $user['last_punch_date'] ?? null;
    
    $hasPunchedIn = !empty($user['punch_in_datetime']) && $lastPunchDate === $today;
    $hasPunchedOut = !empty($user['punch_out_datetime']) && $lastPunchDate === $today;
    
    apiJson(200, 'Attendance status', [
        'attendance_required' => ($lastPunchDate !== $today),
        'status' => $hasPunchedOut ? 'completed' : ($hasPunchedIn ? 'punched_in' : 'not_started'),
        'punch_in_time' => $punchInTime,
        'punch_out_time' => $punchOutTime,
        'has_punched_in' => $hasPunchedIn,
        'has_punched_out' => $hasPunchedOut,
        'punch_in_datetime' => $user['punch_in_datetime'] ?? null,
        'punch_out_datetime' => $user['punch_out_datetime'] ?? null,
        'punch_in_photo' => !empty($user['punch_in_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $user['punch_in_photo'] : null,
        'punch_out_photo' => !empty($user['punch_out_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $user['punch_out_photo'] : null,
        'current_time' => date('H:i:s')
    ], 200);
}

// POST: Punch In or Punch Out
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = apiRequestData();
    
    $action = sanitize($input['action'] ?? '');
    $latitude = (float)($input['latitude'] ?? 0);
    $longitude = (float)($input['longitude'] ?? 0);
    $photoBase64 = $input['photo'] ?? '';
    
    if (empty($action) || !in_array($action, ['punch_in', 'punch_out'])) {
        apiJson(400, 'Invalid action. Use "punch_in" or "punch_out"', null, 400);
    }
    
    // Get current punch status
    $lastPunchDate = $user['last_punch_date'] ?? null;
    $hasPunchedIn = !empty($user['punch_in_datetime']) && $lastPunchDate === $today;
    $hasPunchedOut = !empty($user['punch_out_datetime']) && $lastPunchDate === $today;
    
    // Validate actions
    if ($action === 'punch_in' && $hasPunchedIn) {
        apiJson(400, 'Already punched in today', null, 400);
    }
    
    if ($action === 'punch_out' && !$hasPunchedIn) {
        apiJson(400, 'Please punch in first before punching out', null, 400);
    }
    
    if ($action === 'punch_out' && $hasPunchedOut) {
        apiJson(400, 'Already punched out today', null, 400);
    }
    
    try {
        // Handle photo upload
        $photoPath = null;
        if (!empty($photoBase64)) {
            $photoPath = saveAttendancePhoto($photoBase64, $user['id'], $action);
        }
        
        // Update user's attendance
        $now = date('Y-m-d H:i:s');
        $currentTime = date('H:i:s');
        
        if ($action === 'punch_in') {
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
            
            $punchInTime = (string)($user['punch_in_time'] ?? '09:00:00');
            $status = 'on_time';
            if ($currentTime > $punchInTime) {
                // Calculate lateness
                $diff = strtotime($currentTime) - strtotime($punchInTime);
                $minutesLate = round($diff / 60);
                $status = 'late_by_' . $minutesLate . '_minutes';
            }
            
            apiJson(200, 'Punched in successfully', [
                'action' => 'punch_in',
                'datetime' => $now,
                'status' => $status,
                'photo' => $photoPath ? BASE_URL . 'assets/uploads/attendance/' . $photoPath : null,
                'location' => [
                    'latitude' => $latitude,
                    'longitude' => $longitude
                ]
            ], 200);
            
        } else { // punch_out
            $stmt = $pdo->prepare("
                UPDATE users SET 
                    punch_out_datetime = ?,
                    punch_out_latitude = ?,
                    punch_out_longitude = ?,
                    punch_out_photo = ?
                WHERE id = ?
            ");
            $stmt->execute([$now, $latitude, $longitude, $photoPath, $user['id']]);
            
            // Calculate work duration
            $punchInDt = new DateTime($user['punch_in_datetime']);
            $punchOutDt = new DateTime($now);
            $interval = $punchInDt->diff($punchOutDt);
            $workDuration = $interval->format('%H:%i');
            
            apiJson(200, 'Punched out successfully', [
                'action' => 'punch_out',
                'datetime' => $now,
                'work_duration' => $workDuration,
                'photo' => $photoPath ? BASE_URL . 'assets/uploads/attendance/' . $photoPath : null,
                'location' => [
                    'latitude' => $latitude,
                    'longitude' => $longitude
                ]
            ], 200);
        }
        
    } catch (Exception $e) {
        apiJson(500, 'Error: ' . $e->getMessage(), null, 500);
    }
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
