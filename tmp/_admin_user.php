<?php
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
require __DIR__ . '/../config/db.php';
$rows = $pdo->query("
    SELECT u.id, u.username, u.name, u.is_active, r.role_slug, r.role_name
    FROM users u
    LEFT JOIN roles r ON r.id = u.role_id
    WHERE r.role_slug IN ('super_admin','admin') OR u.username LIKE '%admin%'
    ORDER BY u.id
")->fetchAll(PDO::FETCH_ASSOC);
print_r($rows);
