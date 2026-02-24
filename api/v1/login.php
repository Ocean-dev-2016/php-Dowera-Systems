<?php
/**
 * Dowera API v1 — Login
 * Method: POST
 * Params: username, password
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

// Get input
$data = json_decode(file_get_contents("php://input"), true);
$data = is_array($data) ? $data : $_POST;

$username = sanitize((string)($data['username'] ?? ''));
$password = (string)($data['password'] ?? '');

if (empty($username) || empty($password)) {
    apiJson(400, 'Username and password are required', new stdClass(), 400);
}

try {
    $stmt = $pdo->prepare("
        SELECT u.*, r.role_name, r.role_slug
        FROM users u
        JOIN roles r ON u.role_id = r.id
        WHERE u.username = ? AND u.is_active = 1
    ");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password'])) {
        // Generate Token
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+30 days'));

        $pdo->prepare("INSERT INTO users_tokens (user_id, token, expires_at) VALUES (?, ?, ?)")
            ->execute([$user['id'], $token, $expires]);

        // Update last login
        $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);

        // Standardize data (No Nulls)
        $profilePhoto = (string)($user['profile_photo'] ?? '');
        $userData = [
            'id'            => (int)$user['id'],
            'username'      => (string)($user['username'] ?? ''),
            'name'          => (string)($user['name'] ?? ''),
            'role'          => (string)($user['role_slug'] ?? ''),
            'role_name'     => (string)($user['role_name'] ?? ''),
            'profile_photo' => $profilePhoto !== '' ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : ''
        ];

        $permMap = apiUserPermissions($pdo, $user);
        $permFlat = apiUserPermissionsFlat($permMap);

        apiJson(200, 'Login successful', [
            'token' => $token,
            'user'  => $userData,
            'permissions' => $permMap,
            'permissions_flat' => $permFlat,
        ], 200);
    } else {
        apiJson(401, 'Invalid credentials', new stdClass(), 401);
    }
} catch (Exception $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
