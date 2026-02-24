<?php
/**
 * Dowera API v1 — Logout
 * Method: POST
 * Requires: Authorization: Bearer <token>
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

// Validate token (returns 401 JSON + exits if invalid)
validateApiToken($pdo);

$token = apiBearerToken();
if ($token === null) {
    apiJson(401, 'Unauthorized', new stdClass(), 401);
}

// Delete token from database
$stmt = $pdo->prepare("DELETE FROM users_tokens WHERE token = ?");
$stmt->execute([$token]);

apiJson(200, 'Logout successful', new stdClass(), 200);
