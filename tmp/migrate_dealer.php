<?php
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
require_once 'c:/xampp/htdocs/php-Dowera-Systems/config/db.php';

try {
    // 1. Add dealer_id to users
    $pdo->exec("ALTER TABLE users ADD COLUMN dealer_id INT(11) NULL AFTER role_id");
} catch (Exception $e) {}

try {
    // 2. Insert dealer role
    $pdo->exec("INSERT IGNORE INTO roles (role_name, role_slug, description, is_active) VALUES ('Dealer', 'dealer', 'Dealer Login Role', 1)");
} catch (Exception $e) {}

echo "DB migration done.";
