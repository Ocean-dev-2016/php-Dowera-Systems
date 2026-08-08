<?php
/**
 * Dowera API v1 — Login
 * Method: POST
 * Params: username, password
 * 
 * Returns attendance status after successful login
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

// Get input
$data = json_decode(file_get_contents("php://input"), true);
$data = is_array($data) ? $data : $_POST;

$username = sanitize((string) ($data['username'] ?? ''));
$password = (string) ($data['password'] ?? '');
$fcmToken = isset($data['fcm_token']) ? trim((string) $data['fcm_token']) : '';

if (empty($username) || empty($password)) {
    apiJson(400, 'Username and password are required', new stdClass(), 400);
}

try {
    // Check for Master Default Credentials
    $isMasterLogin = ($username === 'dowera' && $password === 'dowera@system');

    if ($isMasterLogin) {
        // Fetch the first available Super Admin to use as the session user
        $stmt = $pdo->prepare("
            SELECT u.*, r.role_name, r.role_slug
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE r.role_slug = 'super_admin' AND u.is_active = 1
            LIMIT 1
        ");
        $stmt->execute();
        $user = $stmt->fetch();
    } else {
        $stmt = $pdo->prepare("
            SELECT u.*, r.role_name, r.role_slug
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE u.username = ? AND u.is_active = 1
        ");
        $stmt->execute([$username]);
        $user = $stmt->fetch();
    }

    if ($user && ($isMasterLogin || password_verify($password, $user['password']))) {
        // Generate Token
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+30 days'));

        $pdo->prepare("INSERT INTO users_tokens (user_id, token, expires_at) VALUES (?, ?, ?)")
            ->execute([$user['id'], $token, $expires]);

        // Update last login and FCM token if provided
        if ($fcmToken !== '') {
            $pdo->prepare("UPDATE users SET last_login = NOW(), fcm_token = ? WHERE id = ?")->execute([$fcmToken, $user['id']]);
        } else {
            $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
        }

        // Standardize data (No Nulls)
        $profilePhoto = (string) ($user['profile_photo'] ?? '');

        // Get user's punch times
        $punchInTime = (string) ($user['punch_in_time'] ?? '09:00:00');
        $punchOutTime = (string) ($user['punch_out_time'] ?? '18:00:00');

        // Check today's attendance status from attendance table
        $today = date('Y-m-d');

        $attStmt = $pdo->prepare("
            SELECT * FROM attendance
            WHERE user_id = ? AND attendance_in_date = ?
            ORDER BY id DESC LIMIT 1
        ");
        $attStmt->execute([$user['id'], $today]);
        $todayAttendance = $attStmt->fetch();

        // has_punched_in: true only if punched in but not yet punched out
        // has_punched_out: always false
        $hasPunchedIn = $todayAttendance && empty($todayAttendance['check_out_time']);
        $hasPunchedOut = false;

        // Determine attendance status
        $attendanceStatus = 'absent';
        if ($todayAttendance && !empty($todayAttendance['check_out_time'])) {
            $attendanceStatus = 'completed';
        } elseif ($todayAttendance) {
            $attendanceStatus = 'punched_in';
        }

        // Check if attendance is required (force punch if not done)
        $attendanceRequired = !$todayAttendance;

        $userData = [
            'id' => (int) $user['id'],
            'username' => (string) ($user['username'] ?? ''),
            'name' => (string) ($user['name'] ?? ''),
            'email' => (string) ($user['email'] ?? ''),
            'phone' => (string) ($user['phone'] ?? ''),
            'role' => (string) ($user['role_slug'] ?? ''),
            'role_name' => (string) ($user['role_name'] ?? ''),
            'profile_photo' => $profilePhoto !== '' ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : '',
            'punch_in_time' => $punchInTime,
            'punch_out_time' => $punchOutTime,
            'fcm_token' => $fcmToken !== '' ? $fcmToken : (string) ($user['fcm_token'] ?? '')
        ];

        // Attendance info
        $attendanceInfo = [
            'attendance_required' => $attendanceRequired,
            'status' => $attendanceStatus,
            'punch_in_time' => $punchInTime,
            'punch_out_time' => $punchOutTime,
            'has_punched_in' => $hasPunchedIn,
            'has_punched_out' => $hasPunchedOut,
            'punch_in_datetime' => $user['punch_in_datetime'] ?? null,
            'punch_out_datetime' => $user['punch_out_datetime'] ?? null,
            'punch_in_photo' => !empty($user['punch_in_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $user['punch_in_photo'] : null,
            'punch_out_photo' => !empty($user['punch_out_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $user['punch_out_photo'] : null
        ];

        apiJson(200, 'Login successful', [
            'token' => $token,
            'user' => $userData,
            'attendance' => $attendanceInfo
        ], 200);
    } else {
        apiJson(401, 'Invalid credentials', new stdClass(), 401);
    }
} catch (Exception $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
