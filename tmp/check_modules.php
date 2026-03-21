<?php
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
require_once 'c:\xampp\htdocs\php-Dowera-Systems\config\db.php';
$stmt = $pdo->query("SELECT DISTINCT module FROM permissions ORDER BY module");
$modules = $stmt->fetchAll(PDO::FETCH_COLUMN);
echo json_encode($modules, JSON_PRETTY_PRINT);
