<?php
/**
 * Dowera API v1 — Attendance (Punch In/Out)
 * Supports: form-data file upload
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);
$today = date('Y-m-d');

/* ==========================================
   SAVE FILE (FORM-DATA ONLY)
========================================== */
function saveAttendancePhoto($fileKey, $userId, $action) {

    if (!isset($_FILES[$fileKey])) return null;
    if ($_FILES[$fileKey]['error'] !== UPLOAD_ERR_OK) return null;

    $uploadDir = __DIR__ . '/../../assets/uploads/attendance/';

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    if (!file_exists($uploadDir . 'index.html')) {
        file_put_contents($uploadDir . 'index.html', '');
    }

    $tmpName = $_FILES[$fileKey]['tmp_name'];
    $originalName = $_FILES[$fileKey]['name'];
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    $allowed = ['jpg','jpeg','png','gif','webp'];
    if (!in_array($extension, $allowed)) return null;

    $fileName = $action . '_' . $userId . '_' . time() . '.' . $extension;
    $filePath = $uploadDir . $fileName;

    if (move_uploaded_file($tmpName, $filePath)) {
        return $fileName;
    }

    return null;
}

$action = $_POST['action'] ?? $_GET['action'] ?? 'punch-history';

try {

    /* ==========================================
       CHECK TODAY STATE
    ========================================== */
    $stState = $pdo->prepare("
        SELECT * FROM attendance
        WHERE user_id = ? AND attendance_in_date = ?
        ORDER BY id DESC LIMIT 1
    ");
    $stState->execute([$user['id'], $today]);
    $lastRecord = $stState->fetch();

    $hasPunchedIn = $lastRecord && empty($lastRecord['check_out_time']);
    $hasPunchedOut = $lastRecord && !empty($lastRecord['check_out_time']);

    // Auto punch out if config time exceeded
    $punchOutTimeConfig = (string)($user['punch_out_time'] ?? '18:00:00');
    $currentTime = date('H:i:s');

    if ($hasPunchedIn && $currentTime >= $punchOutTimeConfig) {
        // Auto punch out
        $now = date('Y-m-d H:i:s');

        // Update users table
        $stmt = $pdo->prepare("
            UPDATE users SET
                punch_out_datetime = ?,
                punch_out_latitude = 0,
                punch_out_longitude = 0,
                punch_out_photo = NULL,
                punch_out_address = 'Auto punch out'
            WHERE id = ?
        ");
        $stmt->execute([$now, $user['id']]);

        // Update attendance record
        $stmtAtt = $pdo->prepare("
            UPDATE attendance SET
                attendance_out_date = ?,
                check_out_time = ?,
                check_out_lat = 0,
                check_out_lng = 0,
                check_out_photo = NULL,
                check_out_address = 'Auto punch out',
                updated_at = ?
            WHERE user_id = ? AND attendance_in_date = ?
            ORDER BY id DESC LIMIT 1
        ");
        $stmtAtt->execute([$today, $currentTime, $now, $user['id'], $today]);

        // Refresh last record after auto punch out
        $stState->execute([$user['id'], $today]);
        $lastRecord = $stState->fetch();
        $hasPunchedIn = false;
        $hasPunchedOut = true;
    }

    /* ==========================================
       PUNCH HISTORY
    ========================================== */
if ($action === 'punch-history') {

    $fromDate = $_GET['from_date'] ?? $_POST['from_date'] ?? '';
    $toDate   = $_GET['to_date'] ?? $_POST['to_date'] ?? '';

    $where = "WHERE user_id = ?";
    $params = [$user['id']];

    // Apply filter only if both dates provided
    if (!empty($fromDate) && !empty($toDate)) {

        // Validate format YYYY-MM-DD
        if (!preg_match("/^\d{4}-\d{2}-\d{2}$/", $fromDate) ||
            !preg_match("/^\d{4}-\d{2}-\d{2}$/", $toDate)) {
            apiJson(400, 'Invalid date format. Use YYYY-MM-DD', new stdClass(), 400);
        }

        $where .= " AND attendance_in_date BETWEEN ? AND ?";
        $params[] = $fromDate;
        $params[] = $toDate;
    }

    $stmt = $pdo->prepare("
        SELECT * FROM attendance
        $where
        ORDER BY attendance_in_date DESC, id DESC
    ");

    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $history = [];
    foreach ($rows as $r) {
        // Only include records where both punch in and punch out are completed
        // Skip incomplete records (where check_out_time or attendance_out_date is empty)
        if (!empty($r['check_out_time']) && !empty($r['attendance_out_date'])) {
            $history[] = [
                'id' => (int)$r['id'],
                'attendance_in_date' => $r['attendance_in_date'].' '.$r['check_in_time'],
                'attendance_out_date'=> !empty($r['attendance_out_date'])
                                        ? $r['attendance_out_date'].' '.$r['check_out_time']
                                        : null,
                'check_in_lat' => (float)$r['check_in_lat'],
                'check_in_lng' => (float)$r['check_in_lng'],
                'check_in_address' => $r['check_in_address'],
                'check_out_lat' => (float)$r['check_out_lat'],
                'check_out_lng' => (float)$r['check_out_lng'],
                'check_out_address' => $r['check_out_address'],
                'check_in_photo' => !empty($r['check_in_photo'])
                    ? BASE_URL.'assets/uploads/attendance/'.$r['check_in_photo']
                    : null,
                'check_out_photo' => !empty($r['check_out_photo'])
                    ? BASE_URL.'assets/uploads/attendance/'.$r['check_out_photo']
                    : null,
                'status' => $r['status']
            ];
        }
    }

    $punchInTimeConfig = (string)($user['punch_in_time'] ?? '09:00:00');
    $punchOutTimeConfig = (string)($user['punch_out_time'] ?? '18:00:00');

    // Only show attendance dates if user is currently punched in
    // If punched out, dates should be null (record is complete and in history)
    $curInDate = null;
    $curOutDate = null;

    if ($hasPunchedIn) {
        // User is currently punched in, show the dates
        $curInDate = $lastRecord ? $lastRecord['attendance_in_date'].' '.$lastRecord['check_in_time'] : null;
    }

    // Only show photos if user is currently punched in (incomplete record)
    // If punched out, photos should be null (record is complete and in history)
    $curCheckInPhoto = null;
    $curCheckOutPhoto = null;

    if ($hasPunchedIn) {
        // User is currently punched in, show the check_in_photo
        $curCheckInPhoto = ($lastRecord && !empty($lastRecord['check_in_photo']))
            ? BASE_URL.'assets/uploads/attendance/'.$lastRecord['check_in_photo']
            : null;
    }

    apiJson(200, 'Attendance history', [
        'attendance_required' => !$hasPunchedIn, // Basic hint for UI
        'current_day_status' => $hasPunchedIn ? 'punched_in' : ($lastRecord ? 'punched_out' : 'not_started'),
        'attendance_in_date' => $curInDate,
        'attendance_out_date' => $curOutDate,
        'check_in_photo' => $curCheckInPhoto,
        'check_out_photo' => $curCheckOutPhoto,
        'config_in_time' => $punchInTimeConfig,
        'config_out_time' => $punchOutTimeConfig,
        'current_time' => date('Y-m-d H:i:s'),
        'history' => $history
    ], 200);
}

    /* ==========================================
       PUNCH IN / OUT
    ========================================== */
    if ($action === 'punch-in-out') {

        apiRequireMethod('POST');

        $type = $_POST['type'] ?? '';
        $latitude = (float)($_POST['latitude'] ?? 0);
        $longitude = (float)($_POST['longitude'] ?? 0);
        $address = (string)($_POST['address'] ?? '');

        if (!in_array($type, ['punch_in', 'punch_out'])) {
            apiJson(400, 'Invalid type', new stdClass(), 400);
        }

        // Get config times
        $punchInTimeConfig = (string)($user['punch_in_time'] ?? '09:00:00');
        $punchOutTimeConfig = (string)($user['punch_out_time'] ?? '18:00:00');
        $currentTime = date('H:i:s');

        /* ================== PUNCH IN ================== */
        if ($type === 'punch_in') {

            // Check if current time is before punch in time
            if ($currentTime < $punchInTimeConfig) {
                apiJson(400, 'Cannot punch in before ' . $punchInTimeConfig, new stdClass(), 400);
            }

            if ($hasPunchedIn) {
                apiJson(400, 'Already punched in. Please punch out first.', new stdClass(), 400);
            }

            $photoPath = saveAttendancePhoto('photo', $user['id'], 'punch_in');
            $now = date('Y-m-d H:i:s');
            $currentTime = date('H:i:s');

            // Update users table
            $stmt = $pdo->prepare("
                UPDATE users SET 
                    punch_in_datetime = ?,
                    punch_in_latitude = ?,
                    punch_in_longitude = ?,
                    punch_in_photo = ?,
                    punch_in_address = ?,
                    last_punch_date = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $now,
                $latitude,
                $longitude,
                $photoPath,
                sanitize($address),
                $today,
                $user['id']
            ]);

            // Insert attendance record
            $stmtAtt = $pdo->prepare("
                INSERT INTO attendance (
                    user_id, attendance_in_date, check_in_time,
                    check_in_lat, check_in_lng,
                    check_in_photo, check_in_address,
                    status, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtAtt->execute([
                $user['id'],
                $today,
                $currentTime,
                $latitude,
                $longitude,
                $photoPath,
                sanitize($address),
                'Present',
                $now
            ]);

            apiJson(200, 'Punched in successfully', [
                'datetime' => $now,
                'photo' => $photoPath
                    ? BASE_URL.'assets/uploads/attendance/'.$photoPath
                    : null
            ], 200);
        }

        /* ================== PUNCH OUT ================== */
        if ($type === 'punch_out') {

            // Check if current time is before punch out time
            if ($currentTime < $punchOutTimeConfig) {
                apiJson(400, 'Cannot punch out before ' . $punchOutTimeConfig, new stdClass(), 400);
            }

            if (!$hasPunchedIn) {
                apiJson(400, 'Please punch in first', new stdClass(), 400);
            }

            if ($hasPunchedOut) {
                apiJson(400, 'Already punched out', new stdClass(), 400);
            }

            $photoPath = saveAttendancePhoto('photo', $user['id'], 'punch_out');
            $now = date('Y-m-d H:i:s');
            $currentTime = date('H:i:s');

            // Update users table
            $stmt = $pdo->prepare("
                UPDATE users SET 
                    punch_out_datetime = ?,
                    punch_out_latitude = ?,
                    punch_out_longitude = ?,
                    punch_out_photo = ?,
                    punch_out_address = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $now,
                $latitude,
                $longitude,
                $photoPath,
                sanitize($address),
                $user['id']
            ]);

            // Update attendance record
            $stmtAtt = $pdo->prepare("
                UPDATE attendance SET
                    attendance_out_date = ?,
                    check_out_time = ?,
                    check_out_lat = ?,
                    check_out_lng = ?,
                    check_out_photo = ?,
                    check_out_address = ?,
                    updated_at = ?
                WHERE user_id = ? AND attendance_in_date = ?
                ORDER BY id DESC LIMIT 1
            ");
            $stmtAtt->execute([
                $today,
                $currentTime,
                $latitude,
                $longitude,
                $photoPath,
                sanitize($address),
                $now,
                $user['id'],
                $today
            ]);

            apiJson(200, 'Punched out successfully', [
                'datetime' => $now,
                'photo' => $photoPath
                    ? BASE_URL.'assets/uploads/attendance/'.$photoPath
                    : null
            ], 200);
        }
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', ['error'=>$e->getMessage()], 500);
}