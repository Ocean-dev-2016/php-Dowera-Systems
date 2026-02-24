<?php
/**
 * Dowera API v1 — Profile
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 */

// Allow CORS
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

define('BASEPATH', true);
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/functions.php';

// Authenticate Token
$user = validateApiToken($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode([
        'success' => true,
        'user' => [
            'id'            => $user['id'],
            'username'      => $user['username'],
            'name'          => $user['name'],
            'email'         => $user['email'],
            'phone'         => $user['phone'],
            'role'          => $user['role_slug'],
            'role_name'     => $user['role_name'],
            'profile_photo' => $user['profile_photo'] ? BASE_URL . 'assets/uploads/profiles/' . $user['profile_photo'] : null
        ]
    ]);
    exit;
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

        echo json_encode([
            'success' => true,
            'message' => 'Profile updated successfully',
            'user' => [
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'profile_photo' => $profilePhoto ? BASE_URL . 'assets/uploads/profiles/' . $profilePhoto : null
            ]
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}
