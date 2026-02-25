<?php
/**
 * Dowera API v1 — Permissions (User-wise)
 * Method: GET
 * Requires: Authorization: Bearer <token>
 *
 * Returns allowed permissions for current user based on role_permissions.
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET');

$user = validateApiToken($pdo);

try {
    $permissions = apiUserPermissionsStructured($pdo, $user);

    apiJson(200, 'Data fetched', [
        'user' => [
            'id' => (int)($user['id'] ?? 0),
            'role_id' => (int)($user['role_id'] ?? 0),
            'role_name' => (string)($user['role_name'] ?? ''),
        ],
        'permissions' => $permissions
    ], 200);
} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
