<?php
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
require_once 'c:/xampp/htdocs/php-Dowera-Systems/config/db.php';
$roles = $pdo->query("SELECT role_slug FROM roles")->fetchAll(PDO::FETCH_COLUMN);
echo "ROLES_LIST: " . implode(',', $roles) . "\n";
$user_cols = $pdo->query("DESCRIBE users")->fetchAll(PDO::FETCH_COLUMN);
echo "USER_COLS: " . implode(',', $user_cols) . "\n";
