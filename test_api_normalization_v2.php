<?php
define('BASEPATH', true);
require_once __DIR__ . '/api/v1/_bootstrap.php';

// Find a user with a non-super-admin role
$stmt = $pdo->query("SELECT u.*, r.role_slug FROM users u JOIN roles r ON u.role_id = r.id WHERE r.role_slug != 'super_admin' LIMIT 1");
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    echo "No non-super-admin user found for testing.\n";
    exit;
}

echo "Testing for user: " . $user['name'] . " (Role: " . $user['role_slug'] . ")\n";

$permissions = apiUserPermissions($pdo, $user);

echo json_encode($permissions, JSON_PRETTY_PRINT);
