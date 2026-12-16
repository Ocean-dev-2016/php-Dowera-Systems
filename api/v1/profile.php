<?php
/**
 * Dowera API v1 — Profile (Master)
 * Methods: GET, POST
 * Requires: Authorization: Bearer <token>
 * 
 * GET actions:
 * - action=get (default) : Get current user profile
 * - action=list : Get all user profiles (admin/super_admin)
 * 
 * POST actions:
 * - action=update : Update profile details
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

// Authenticate Token
$user = validateApiToken($pdo);

/**
 * Standardize user profile row response
 */
function profileRow(array $u, string $today): array {
    $profilePhoto = (string)($u['profile_photo'] ?? '');
    $punchInTime = (string)($u['punch_in_time'] ?? '09:00:00');
    $punchOutTime = (string)($u['punch_out_time'] ?? '18:00:00');
    
    $lastPunchDate = $u['last_punch_date'] ?? null;
    $hasPunchedIn = !empty($u['punch_in_datetime']) && $lastPunchDate === $today;
    $hasPunchedOut = !empty($u['punch_out_datetime']) && $lastPunchDate === $today;
    
    // Determine attendance status
    $attendanceStatus = 'absent';
    if ($hasPunchedIn && $hasPunchedOut) {
        $attendanceStatus = 'completed';
    } elseif ($hasPunchedIn) {
        $attendanceStatus = 'punched_in';
    }
    
    // Check if attendance is required (force punch if not done)
    $attendanceRequired = ($lastPunchDate !== $today);
    
    return [
        'user' => [
            'id'            => (int)$u['id'],
            'username'      => (string)($u['username'] ?? ''),
            'name'          => (string)($u['name'] ?? ''),
            'email'         => (string)($u['email'] ?? ''),
            'phone'         => (string)($u['phone'] ?? ''),
            'role'          => (string)($u['role_slug'] ?? ''),
            'role_name'     => (string)($u['role_name'] ?? ''),
            'profile_photo' => $profilePhoto !== '' ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : '',
            'punch_in_time' => $punchInTime,
            'punch_out_time' => $punchOutTime
        ],
        'attendance' => [
            'attendance_required' => $attendanceRequired,
            'status' => $attendanceStatus,
            'punch_in_time' => $punchInTime,
            'punch_out_time' => $punchOutTime,
            'has_punched_in' => $hasPunchedIn,
            'has_punched_out' => $hasPunchedOut,
            'punch_in_datetime' => $u['punch_in_datetime'] ?? null,
            'punch_out_datetime' => $u['punch_out_datetime'] ?? null,
            'punch_in_photo' => !empty($u['punch_in_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $u['punch_in_photo'] : null,
            'punch_out_photo' => !empty($u['punch_out_photo']) ? BASE_URL . 'assets/uploads/attendance/' . $u['punch_out_photo'] : null
        ]
    ];
}

$input = apiRequestData();
$action = (string)($input['action'] ?? ($_GET['action'] ?? 'list'));
$today = date('Y-m-d');

try {
    // GET: List all profiles
    if ($action === 'list') {
        apiRequireMethod('POST');
        // Optional: Add admin permission check here if necessary
        
        $page = max(1, (int)($input['page'] ?? $_GET['page'] ?? 1));
        $perPage = (int)($input['per_page'] ?? $_GET['per_page'] ?? 20);
        $q = trim((string)($input['q'] ?? $_GET['q'] ?? ''));
        $reqId = (int)($input['id'] ?? ($_GET['id'] ?? 0));
        $roleSlug = (string)($user['role_slug'] ?? '');
        $userId = (int)($user['id'] ?? 0);

        if ($perPage < 1) $perPage = 20;
        if ($perPage > 50) $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $where = "u.is_active = 1";
        $params = [];

        // Determine target ID: from request, or default to current login
        $targetId = ($reqId > 0) ? $reqId : $userId;

        // If not admin, you can only see yourself
        if ($roleSlug !== 'super_admin' && $roleSlug !== 'admin') {
            $targetId = $userId;
        }

        $where .= " AND u.id = ?";
        $params[] = $targetId;
        
        if ($q !== '') {
            $where .= " AND (u.name LIKE ? OR u.username LIKE ?)";
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE $where");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        
        $sql = "
            SELECT u.*, r.role_slug, r.role_name 
            FROM users u
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE $where 
            ORDER BY u.name ASC 
            LIMIT $perPage OFFSET $offset
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) === 0) {
            apiJson(404, 'Profile not found', new stdClass(), 404);
        }

        $final = profileRow($rows[0], $today);
        apiJson(200, 'Profile retrieved', $final, 200);
    }

    // GET: Get single profile (defaults to self)
    if ($action === 'get') {
        apiRequireMethod('GET');
        apiJson(200, 'Profile retrieved', profileRow($user, $today), 200);
    }

    // POST: Update profile
    if ($action === 'update') {
        apiRequireMethod('POST');
        
        $name = sanitize($input['name'] ?? $user['name']);
        $email = sanitize($input['email'] ?? $user['email']);
        $phone = sanitize($input['phone'] ?? $user['phone']);
        $newPassword = $input['new_password'] ?? '';
        $confirmPassword = $input['confirm_password'] ?? '';
        
        $punchInTime = $input['punch_in_time'] ?? null;
        $punchOutTime = $input['punch_out_time'] ?? null;

        if (!empty($newPassword) && $newPassword !== $confirmPassword) {
            throw new Exception("New password and confirmation do not match");
        }
        
        if ($punchInTime && !preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/', $punchInTime)) {
            $punchInTime = null;
        }
        if ($punchOutTime && !preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9](:[0-5][0-9])?$/', $punchOutTime)) {
            $punchOutTime = null;
        }
        
        if (empty($name)) throw new Exception("Name is required");

        $profilePhoto = $user['profile_photo'];
        
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $fileExtension = strtolower(pathinfo($_FILES['profile_photo']['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg', 'jpeg', 'png', 'gif'];
            
            if (in_array($fileExtension, $allowed)) {
                $newFileName = 'profile_' . $user['id'] . '_' . time() . '.' . $fileExtension;
                $uploadDir = __DIR__ . '/../../assets/uploads/profiles/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
                if (!file_exists($uploadDir . 'index.html')) file_put_contents($uploadDir . 'index.html', '');
                
                if (move_uploaded_file($_FILES['profile_photo']['tmp_name'], $uploadDir . $newFileName)) {
                    if ($profilePhoto && file_exists($uploadDir . $profilePhoto)) unlink($uploadDir . $profilePhoto);
                    $profilePhoto = $newFileName;
                }
            }
        }

        $sql = "UPDATE users SET name = ?, email = ?, phone = ?, profile_photo = ?";
        $params = [$name, $email, $phone, $profilePhoto];

        if (!empty($newPassword)) {
            $sql .= ", password = ?, raw_password = ?";
            $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
            $params[] = $newPassword;
        }
        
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

        // Fetch updated user data to return exact same structure
        $st = $pdo->prepare("
            SELECT u.*, r.role_slug, r.role_name 
            FROM users u
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE u.id = ?
        ");
        $st->execute([$user['id']]);
        $updatedUser = $st->fetch(PDO::FETCH_ASSOC);

        $final = profileRow($updatedUser, $today);
        apiJson(200, 'Profile updated successfully', $final, 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Exception $e) {
    apiJson(400, $e->getMessage(), new stdClass(), 400);
}
