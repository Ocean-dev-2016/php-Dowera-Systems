<?php
/**
 * Dowera API v1 — Update FCM Token
 * Method: POST
 * Requires: Authorization: Bearer <token>
 * Params: fcm_token
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

// Validate API Token
$user = validateApiToken($pdo);
$userId = (int)($user['id'] ?? 0);
if ($userId <= 0) {
    apiJson(401, 'Unauthorized', new stdClass(), 401);
}

// Get Input
$input = apiRequestData();
$fcmToken = isset($input['fcm_token']) ? trim((string)$input['fcm_token']) : '';

// Validation
if ($fcmToken === '') {
    apiJson(400, 'FCM token is required', new stdClass(), 400);
}

try {
    // Update token
    $stmt = $pdo->prepare("UPDATE users SET fcm_token = ? WHERE id = ?");
    $stmt->execute([$fcmToken, $userId]);

    apiJson(200, 'FCM Token updated successfully', [
        'user_id' => $userId,
        'fcm_token' => $fcmToken
    ], 200);
} catch (PDOException $e) {
    apiJson(500, 'Database error: ' . $e->getMessage(), new stdClass(), 500);
}
