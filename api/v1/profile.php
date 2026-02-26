<?php
/**
 * Dowera API v1 — Profile
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 * 
 * GET: Get user profile with punch times
 * POST: Update profile including punch times (for admin/super_admin)
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

// Authenticate Token
$user = validateApiToken($pdo);

// GET: Return profile with attendance info
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $profilePhoto = (string)($user['profile_photo'] ?? '');
    $punchInTime = (string)($user['punch_in_time'] ?? '09:00:00');
    $punchOutTime = (string)($user['punch_out_time'] ?? '18:00:00');
    
    // Check today's attendance
    $today = date('Y-m-d');
    $lastPunchDate = $user['last_punch_date'] ?? null;
    $hasPunchedIn = !empty($user['punch_in_datetime']) && $lastPunchDate === $today;
    $hasPunchedOut = !empty($user['punch_out_datetime']) && $lastPunchDate === $today;
    
    apiJson(200, 'Profile retrieved', [
        'user' => [
            'id'            => (int)$user['id'],
            'username'      => (string)($user['username'] ?? ''),
            'name'          => (string)($user['name'] ?? ''),
            'email'         => (string)($user['email'] ?? ''),
            'phone'         => (string)($user['phone'] ?? ''),
            'role'          => (string)($user['role_slug'] ?? ''),
            'role_name'     => (string)($user['role_name'] ?? ''),
            'profile_photo' => $profilePhoto !== '' ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : '',
            'punch_in_time' => $punchInTime,
            'punch_out_time' => $punchOutTime
        ],
        'attendance_today' => [
            'has_punched_in' => $hasPunchedIn,
            'has_punched_out' => $hasPunchedOut,
            'punch_in_datetime' => $user['punch_in_datetime'] ?? null,
            'punch_out_datetime' => $user['punch_out_datetime'] ?? null
        ]
    ], 200);
}

// POST: Update profile
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get input (Handles both JSON and Form Data for file upload)
    $input = json_decode(file_get_contents("php://input"), true) ?: $_POST;
    
    $name = sanitize($input['name'] ?? $user['name']);
    $email = sanitize($input['email'] ?? $user['email']);
    $phone = sanitize($input['phone'] ?? $user['phone']);
    $newPassword = $input['new_password'] ?? '';
    
    // Punch times (optional - can be updated by user or admin)
    $punchInTime = $input['punch_in_time'] ?? null;
    $punchOutTime = $input['punch_out_time'] ?? null;
    
    // Validate punch times format (HH:MM:SS)
    if ($punchInTime && !preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/', $punchInTime)) {
        $punchInTime = null;
    }
    if ($punchOutTime && !preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/', $punchOutTime)) {
        $punchOutTime = null;
    }
    
    try {
        if (empty($name)) throw new Exception("Name is required");

        $profilePhoto = $user['profile_photo'];
        
        // Handle Profile Photo (if sent via multipart/form-data)
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $fileExtension = strtolower(pathinfo($_FILES['profile_photo']['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg', 'jpeg', 'png', 'gif'];
            
            if (in_array($fileExtension, $allowed)) {
                $newFileName = 'profile_' . $user['id'] . '_' . time() . '.' . $fileExtension;
                $uploadDir = __DIR__ . '/../../assets/uploads/profiles/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                if (!file_exists($uploadDir . 'index.html')) {
                    file_put_contents($uploadDir . 'index.html', '');
                }
                
                if (move_uploaded_file($_FILES['profile_photo']['tmp_name'], $uploadDir . $newFileName)) {
                    // Delete old photo
                    if ($profilePhoto && file_exists($uploadDir . $profilePhoto)) {
                        unlink($uploadDir . $profilePhoto);
                    }
                    $profilePhoto = $newFileName;
                }
            }
        }

        $sql = "UPDATE users SET name = ?, email = ?, phone = ?, profile_photo = ?";
        $params = [$name, $email, $phone, $profilePhoto];

        if (!empty($newPassword)) {
            $sql .= ", password = ?";
            $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
        }
        
        // Update punch times if provided
        if ($punchInTime) {
            $sql .= ", punch_in_time = ?";
            $params[] = $punchInTime;
        }
        if ($punchOutTime) {
            $sql .= ", punch_out_time = ?";
            $params[] = $punchOutTime;
        }

        $sql .= " WHERE id = ?";
        $params[] = $user['id'];

        $pdo->prepare($sql)->execute($params);

        // Get updated values
        $updatedPunchIn = $punchInTime ?? (string)($user['punch_in_time'] ?? '09:00:00');
        $updatedPunchOut = $punchOutTime ?? (string)($user['punch_out_time'] ?? '18:00:00');

        apiJson(200, 'Profile updated successfully', [
            'user' => [
                'id'            => (int)$user['id'],
                'username'      => (string)($user['username'] ?? ''),
                'name'          => (string)$name,
                'email'         => (string)$email,
                'phone'         => (string)$phone,
                'role'          => (string)($user['role_slug'] ?? ''),
                'role_name'     => (string)($user['role_name'] ?? ''),
                'profile_photo' => $profilePhoto ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : '',
                'punch_in_time' => $updatedPunchIn,
                'punch_out_time' => $updatedPunchOut
            ]
        ], 200);
    } catch (Exception $e) {
        apiJson(400, $e->getMessage(), new stdClass(), 400);
    }
    exit;
}
