<?php
/**
 * Users List API
 * Returns a list of active users (id, name) for "Assigned To" dropdowns.
 */

require_once __DIR__ . '/_bootstrap.php';

// Authenticate via token
$token = apiBearerToken();
if (!$token) {
    apiJson(401, 'Unauthorized', new stdClass(), 401);
}

$user = validateApiToken($pdo);
if (!$user) {
    apiJson(401, 'Invalid or expired token', new stdClass(), 401);
}

// Logic to fetch users
try {
    $stmt = $pdo->query("SELECT id, name FROM users WHERE is_active = 1 ORDER BY name ASC");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Normalize output
    $result = array_map(function($u) {
        return [
            'id'   => (int)$u['id'],
            'name' => (string)($u['name'] ?? '')
        ];
    }, $users);

    apiJson(200, 'Users fetched successfully', $result, 200);

} catch (PDOException $e) {
    apiJson(500, 'Database error: ' . $e->getMessage(), new stdClass(), 500);
}
