<?php
/**
 * Dowera API v1 — Profile
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

// Authenticate Token
$user = validateApiToken($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $profilePhoto = (string)($user['profile_photo'] ?? '');
    apiJson(200, 'Profile retrieved', [
        'user' => [
            'id'            => (int)$user['id'],
            'username'      => (string)($user['username'] ?? ''),
            'name'          => (string)($user['name'] ?? ''),
            'email'         => (string)($user['email'] ?? ''),
            'phone'         => (string)($user['phone'] ?? ''),
            'role'          => (string)($user['role_slug'] ?? ''),
            'role_name'     => (string)($user['role_name'] ?? ''),
            'profile_photo' => $profilePhoto !== '' ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : ''
        ]
    ], 200);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get input (Handles both JSON and Form Data for file upload)
    $input = json_decode(file_get_contents("php://input"), true) ?: $_POST;
    
    $name = sanitize($input['name'] ?? $user['name']);
    $email = sanitize($input['email'] ?? $user['email']);
    $phone = sanitize($input['phone'] ?? $user['phone']);
    $newPassword = $input['new_password'] ?? '';
    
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

        $sql .= " WHERE id = ?";
        $params[] = $user['id'];

        $pdo->prepare($sql)->execute($params);

        apiJson(200, 'Profile updated successfully', [
            'user' => [
                'id'            => (int)$user['id'],
                'username'      => (string)($user['username'] ?? ''),
                'name'          => (string)$name,
                'email'         => (string)$email,
                'phone'         => (string)$phone,
                'role'          => (string)($user['role_slug'] ?? ''),
                'role_name'     => (string)($user['role_name'] ?? ''),
                'profile_photo' => $profilePhoto ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : ''
            ]
        ], 200);
    } catch (Exception $e) {
        apiJson(400, $e->getMessage(), new stdClass(), 400);
    }
    exit;
}
