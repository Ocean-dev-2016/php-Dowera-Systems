<?php
// Mock $_SERVER for CLI
if (php_sapi_name() === 'cli') {
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SERVER_ADDR'] = '127.0.0.1';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

require_once 'config/db.php';
require_once 'includes/functions.php';

try {
    // Get dealer role ID
    $stmt = $pdo->prepare("SELECT id FROM roles WHERE role_slug = 'dealer' LIMIT 1");
    $stmt->execute();
    $dealerRoleId = $stmt->fetchColumn();

    if (!$dealerRoleId) {
        echo "Dealer role not found. Creating it...\n";
        $insRole = $pdo->prepare("INSERT INTO roles (role_name, role_slug, is_active) VALUES ('Dealer', 'dealer', 1)");
        $insRole->execute();
        $dealerRoleId = $pdo->lastInsertId();
    }

    // List of permissions for Dealer
    $dealerPerms = [
        ['dashboard', 'view'],
        ['inquiries', 'view'],
        ['inquiries', 'add'],
        ['inquiries', 'edit'],
        ['followups', 'view'],
        ['followups', 'add'],
        ['followups', 'edit'],
        ['customers', 'view'],
        ['customers', 'add'],
        ['architects', 'view'],
        ['architects', 'add'],
    ];

    echo "Assigning permissions to Dealer role (ID: $dealerRoleId)...\n";

    foreach ($dealerPerms as $p) {
        $module = $p[0];
        $key = $p[1];

        // Get permission ID
        $st = $pdo->prepare("SELECT id FROM permissions WHERE module = ? AND permission_key = ? LIMIT 1");
        $st->execute([$module, $key]);
        $pId = $st->fetchColumn();

        if ($pId) {
            // Assign to role
            $ins = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            $ins->execute([$dealerRoleId, $pId]);
            echo "Assigned $module.$key\n";
        } else {
            echo "Permission $module.$key not found in master table.\n";
            // Create permission if it doesn't exist
            $insPm = $pdo->prepare("INSERT INTO permissions (module, permission_key, label) VALUES (?, ?, ?)");
            $insPm->execute([$module, $key, ucfirst($module) . ' ' . ucfirst($key)]);
            $newPId = $pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            $ins->execute([$dealerRoleId, $newPId]);
            echo "Created and Assigned $module.$key\n";
        }
    }

    echo "Done.\n";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
